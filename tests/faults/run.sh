#!/usr/bin/env bash
set -Eeuo pipefail

fault_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repository_directory=$(cd "$fault_directory/../.." && pwd)
compose_file="$fault_directory/docker-compose.yml"
results_directory="$fault_directory/results"
project_name=efficient-queues-faults
network_name="${project_name}_default"
compose=(docker compose --project-name "$project_name" --file "$compose_file")
assertion_log="$results_directory/assertions.log"
runtime_disconnected=0
supervised_since=
fault_scenarios=${FAULT_SCENARIOS:-all}
fault_retry_after=${FAULT_RETRY_AFTER:-10}

source "$fault_directory/cgroup.sh"

mkdir -p "$results_directory"
find "$results_directory" -maxdepth 1 -type f ! -name .gitkeep -delete
: > "$assertion_log"

record() {
    printf '%s\n' "$1" | tee -a "$assertion_log"
}

fail() {
    record "FAIL | $1"
    exit 1
}

pass() {
    record "PASS | $1"
}

if ! [[ "$fault_retry_after" =~ ^[1-9][0-9]*$ ]]; then
    fail "FAULT_RETRY_AFTER must be a positive integer."
fi

fault_retry_timeout=$((fault_retry_after + 20))

cleanup() {
    if [ -n "$supervised_since" ]; then
        capture_kernel_log "$supervised_since" cow-supervised-loss
    fi
    capture_pending_oom || true
    stop_oom_unit || record "FAIL | Could not stop the isolated allocator service."
    if [ "$runtime_disconnected" -eq 1 ]; then
        runtime_container=$("${compose[@]}" ps -q runtime 2>/dev/null || true)
        if [ -n "$runtime_container" ]; then
            docker network connect "$network_name" "$runtime_container" >/dev/null 2>&1 || true
        fi
    fi
    "${compose[@]}" --profile oom --profile supervision down --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

if ! command -v docker >/dev/null 2>&1; then
    fail "Docker is required."
fi

compose_exec() {
    local service=$1
    shift
    "${compose[@]}" exec -T "$service" "$@"
}

wait_for() {
    local description=$1
    local timeout_seconds=$2
    shift 2
    local deadline=$((SECONDS + timeout_seconds))

    while [ "$SECONDS" -lt "$deadline" ]; do
        if "$@" >/dev/null 2>&1; then
            return 0
        fi
        sleep 0.1
    done

    fail "$description did not become true within ${timeout_seconds} seconds."
}

assert_equal() {
    local expected=$1
    local actual=$2
    local description=$3
    if [ "$expected" != "$actual" ]; then
        fail "$description (expected $expected, observed $actual)."
    fi
    pass "$description ($actual)."
}

assert_not_equal() {
    local unexpected=$1
    local actual=$2
    local description=$3
    if [ "$unexpected" = "$actual" ]; then
        fail "$description (both values were $actual)."
    fi
    pass "$description ($unexpected -> $actual)."
}

assert_at_least() {
    local minimum=$1
    local actual=$2
    local description=$3
    if [ "$actual" -lt "$minimum" ]; then
        fail "$description (expected at least $minimum, observed $actual)."
    fi
    pass "$description ($actual >= $minimum)."
}

assert_at_most() {
    local maximum=$1
    local actual=$2
    local description=$3
    if [ "$actual" -gt "$maximum" ]; then
        fail "$description (expected at most $maximum, observed $actual)."
    fi
    pass "$description ($actual <= $maximum)."
}

process_alive() {
    local service=$1
    local pid=$2
    compose_exec "$service" sh -lc "test -r /proc/$pid/status"
}

process_absent() {
    local service=$1
    local pid=$2
    ! process_alive "$service" "$pid"
}

inspector() {
    local service=$1
    local mode=$2
    local pid=$3
    compose_exec "$service" bash /package/tests/faults/process-inspector.sh "$mode" "$pid"
}

word_count() {
    awk '{ for (field = 1; field <= NF; field++) count++ } END { print count + 0 }'
}

cow_worker_count() {
    local service=$1
    local master_pid=$2
    inspector "$service" worker-pids "$master_pid" | word_count
}

cow_observer_count() {
    local service=$1
    local master_pid=$2
    inspector "$service" observer-pids "$master_pid" | word_count
}

cow_layout_ready() {
    local service=$1
    local master_pid=$2
    local expected_workers=$3
    process_alive "$service" "$master_pid" &&
        [ "$(cow_worker_count "$service" "$master_pid")" -eq "$expected_workers" ] &&
        [ "$(cow_observer_count "$service" "$master_pid")" -eq 1 ]
}

no_child_zombies() {
    local service=$1
    local parent_pid=$2
    [ -z "$(inspector "$service" zombie-pids "$parent_pid")" ]
}

native_worker_count() {
    local service=$1
    local launcher_pid=$2
    inspector "$service" other-pids "$launcher_pid" | word_count
}

native_count_is() {
    local service=$1
    local launcher_pid=$2
    local expected=$3
    [ "$(native_worker_count "$service" "$launcher_pid")" -eq "$expected" ]
}

event_exists() {
    local identifier=$1
    local phase=$2
    local attempt=${3:-}
    [ -f "$results_directory/events.log" ] || return 1
    awk -F '|' -v identifier="$identifier" -v phase="$phase" -v attempt="$attempt" '
        $2 == identifier && $4 == phase && (attempt == "" || $5 == attempt) { found = 1 }
        END { exit found ? 0 : 1 }
    ' "$results_directory/events.log"
}

event_count() {
    local identifier=$1
    local phase=$2
    local attempt=${3:-}
    if [ ! -f "$results_directory/events.log" ]; then
        printf '0\n'
        return
    fi
    awk -F '|' -v identifier="$identifier" -v phase="$phase" -v attempt="$attempt" '
        $2 == identifier && $4 == phase && (attempt == "" || $5 == attempt) { count++ }
        END { print count + 0 }
    ' "$results_directory/events.log"
}

event_pid() {
    local identifier=$1
    local phase=$2
    local attempt=${3:-}
    awk -F '|' -v identifier="$identifier" -v phase="$phase" -v attempt="$attempt" '
        $2 == identifier && $4 == phase && (attempt == "" || $5 == attempt) { print $6; exit }
    ' "$results_directory/events.log"
}

queue_is_empty() {
    [ "$(compose_exec redis redis-cli EVAL "local keys = redis.call('keys', '*queues:faults*'); for _, key in ipairs(keys) do local kind = redis.call('type', key).ok; local size = 0; if kind == 'list' then size = redis.call('llen', key); elseif kind == 'zset' then size = redis.call('zcard', key); end; if size > 0 then return 0; end; end; return 1" 0)" -eq 1 ]
}

redis_is_healthy() {
    [ "$(compose_exec redis redis-cli ping 2>/dev/null)" = PONG ]
}

reset_fault_state() {
    compose_exec redis redis-cli FLUSHALL >/dev/null
    compose_exec runtime sh -lc 'rm -f /fault-results/events.log /fault-results/*.marker /fault-results/*.marker.armed'
}

enqueue_fault() {
    local mode=$1
    local identifier=$2
    local duration=${3:-0}
    compose_exec runtime php artisan fault:enqueue "$mode" "$identifier" \
        --duration="$duration" --queue=faults --no-interaction >/dev/null
}

start_cow() {
    local service=$1
    local prefix=$2
    local workers=$3
    compose_exec "$service" sh -lc "rm -f /fault-results/$prefix.pid; nohup setsid php artisan queue:cow-work redis --name=$prefix --queue=faults --workers=$workers --memory=1024 --sleep=1 --timeout=45 --tries=3 --json --no-interaction > /fault-results/$prefix.log 2>&1 < /dev/null & printf '%s\\n' \$! > /fault-results/$prefix.pid"
    wait_for "$prefix PID file" 5 test -s "$results_directory/$prefix.pid"
    tr -d '[:space:]' < "$results_directory/$prefix.pid"
}

stop_cow() {
    local service=$1
    local master_pid=$2
    if process_alive "$service" "$master_pid"; then
        compose_exec "$service" kill -TERM "$master_pid"
    fi
    wait_for "COW master $master_pid exit" 15 process_absent "$service" "$master_pid"
}

start_official() {
    local service=$1
    local prefix=$2
    local workers=$3
    compose_exec "$service" sh -lc "rm -f /fault-results/$prefix.pid; nohup setsid env OFFICIAL_WORKER_TRIES=3 OFFICIAL_WORKER_MEMORY=1024 OFFICIAL_WORKER_SLEEP=1 OFFICIAL_WORKER_LOG_DIRECTORY=/fault-results OFFICIAL_WORKER_LOG_PREFIX=$prefix-worker /package/benchmarks/scripts/launch-official.sh $workers faults 45 > /fault-results/$prefix-launcher.log 2>&1 < /dev/null & printf '%s\\n' \$! > /fault-results/$prefix.pid"
    wait_for "$prefix PID file" 5 test -s "$results_directory/$prefix.pid"
    tr -d '[:space:]' < "$results_directory/$prefix.pid"
}

stop_official() {
    local service=$1
    local launcher_pid=$2
    if process_alive "$service" "$launcher_pid"; then
        compose_exec "$service" kill -TERM "$launcher_pid"
    fi
    wait_for "official launcher $launcher_pid exit" 15 process_absent "$service" "$launcher_pid"
}

memory_event_value() {
    local service=$1
    local key=$2
    compose_exec "$service" awk -v key="$key" '$1 == key { print $2; exit }' /sys/fs/cgroup/memory.events
}

capture_cgroup_memory() {
    local service=$1
    local destination=$2
    compose_exec "$service" sh -lc 'cat /sys/fs/cgroup/memory.events; printf "memory.current "; cat /sys/fs/cgroup/memory.current; printf "memory.max "; cat /sys/fs/cgroup/memory.max; printf "memory.oom.group "; cat /sys/fs/cgroup/memory.oom.group' > "$destination"
}

capture_oom_checkpoint() {
    local service=$1
    local name=$2
    capture_cgroup_memory "$service" "$results_directory/$name-after-kill-cgroup.txt" || true
    compose_exec "$service" ps -eo pid,ppid,pgid,stat,rss,args > "$results_directory/$name-after-kill-processes.txt" || true
}

archive_events() {
    local name=$1
    if [ -f "$results_directory/events.log" ]; then
        cp "$results_directory/events.log" "$results_directory/$name-events.log"
    fi
}

scenario_enabled() {
    local name=$1
    [ "$fault_scenarios" = all ] || [[ ",$fault_scenarios," == *",$name,"* ]]
}

run_cow_runtime_faults() {
    record "SCENARIO | COW runtime supervision, connection loss, and broker crash"
    reset_fault_state
    local master_pid
    master_pid=$(start_cow runtime cow-runtime 3)
    sleep 1
    inspector runtime layout "$master_pid" > "$results_directory/cow-runtime-startup-layout.txt" || true
    record "OBSERVATION | COW startup master PID $master_pid; workers $(cow_worker_count runtime "$master_pid" 2>/dev/null || printf unknown); observers $(cow_observer_count runtime "$master_pid" 2>/dev/null || printf unknown)."
    wait_for "COW three-worker layout" 12 cow_layout_ready runtime "$master_pid" 3
    inspector runtime layout "$master_pid" > "$results_directory/cow-runtime-initial-layout.txt"
    pass "COW started one master, one observer, and three worker slots."

    local iteration victim replacement
    for iteration in 1 2 3; do
        victim=$(inspector runtime worker-pids "$master_pid" | awk '{ print $1 }')
        compose_exec runtime kill -KILL "$victim"
        wait_for "worker $victim reaping" 8 process_absent runtime "$victim"
        wait_for "worker replacement after iteration $iteration" 8 cow_layout_ready runtime "$master_pid" 3
        replacement=$(inspector runtime worker-pids "$master_pid" | awk '{ print $1 }')
        wait_for "zombie-free COW children" 3 no_child_zombies runtime "$master_pid"
        pass "COW reaped SIGKILL worker $victim and restored three slots on iteration $iteration (first current slot $replacement)."
    done

    local observer old_observer
    old_observer=$(inspector runtime observer-pids "$master_pid" | awk '{ print $1 }')
    compose_exec runtime kill -KILL "$old_observer"
    wait_for "observer $old_observer reaping" 8 process_absent runtime "$old_observer"
    wait_for "observer replacement" 8 cow_layout_ready runtime "$master_pid" 3
    observer=$(inspector runtime observer-pids "$master_pid" | awk '{ print $1 }')
    assert_not_equal "$old_observer" "$observer" "COW replaced its observer"
    wait_for "zombie-free observer replacement" 3 no_child_zombies runtime "$master_pid"

    enqueue_fault sigkill-once cow-sigkill
    enqueue_fault success cow-after-sigkill
    wait_for "SIGKILL job retry" 20 event_exists cow-sigkill finished 2
    wait_for "post-SIGKILL sentinel" 10 event_exists cow-after-sigkill finished 1
    local sigkill_pid_one sigkill_pid_two
    sigkill_pid_one=$(event_pid cow-sigkill started 1)
    sigkill_pid_two=$(event_pid cow-sigkill started 2)
    assert_not_equal "$sigkill_pid_one" "$sigkill_pid_two" "SIGKILL retry ran in a fresh child"
    wait_for "SIGKILL child reaping" 5 process_absent runtime "$sigkill_pid_one"
    wait_for "COW recovery after SIGKILL job" 8 cow_layout_ready runtime "$master_pid" 3
    pass "The master and unrelated jobs survived a job-local SIGKILL."

    enqueue_fault php-oom-once cow-php-oom
    enqueue_fault success cow-after-php-oom
    wait_for "PHP OOM job retry" 20 event_exists cow-php-oom finished 2
    wait_for "post-PHP-OOM sentinel" 10 event_exists cow-after-php-oom finished 1
    local php_oom_pid_one php_oom_pid_two
    php_oom_pid_one=$(event_pid cow-php-oom started 1)
    php_oom_pid_two=$(event_pid cow-php-oom started 2)
    assert_not_equal "$php_oom_pid_one" "$php_oom_pid_two" "PHP OOM retry ran in a fresh child"
    wait_for "PHP OOM child reaping" 5 process_absent runtime "$php_oom_pid_one"
    grep -q 'Allowed memory size .* exhausted' "$results_directory/cow-runtime.log" || fail "The expected PHP memory exhaustion was not captured."
    pass "PHP memory exhaustion was isolated to one child and captured in the worker log."

    local runtime_container spawn_before spawn_after spawn_delta outage_victim
    runtime_container=$("${compose[@]}" ps -q runtime)
    spawn_before=$(grep -c '"type":"worker_spawned"' "$results_directory/cow-runtime.log" || true)
    docker network disconnect --force "$network_name" "$runtime_container"
    runtime_disconnected=1
    for outage_victim in $(inspector runtime worker-pids "$master_pid"); do
        compose_exec runtime kill -KILL "$outage_victim"
    done
    sleep 7
    process_alive runtime "$master_pid" || fail "The COW master died during network isolation."
    wait_for "zombie-free network outage" 3 no_child_zombies runtime "$master_pid"
    spawn_after=$(grep -c '"type":"worker_spawned"' "$results_directory/cow-runtime.log" || true)
    spawn_delta=$((spawn_after - spawn_before))
    assert_at_least 3 "$spawn_delta" "The master attempted to restore every slot during network loss"
    assert_at_most 15 "$spawn_delta" "Connection-loss restart count stayed bounded during a seven-second outage"
    docker network connect "$network_name" "$runtime_container"
    runtime_disconnected=0
    wait_for "COW reconnection and slot restoration" 15 cow_layout_ready runtime "$master_pid" 3
    enqueue_fault success cow-after-network
    wait_for "post-network sentinel" 12 event_exists cow-after-network finished 1
    grep -q '"state":"connection_lost"' "$results_directory/cow-runtime.log" || fail "Connection-loss exits were not classified."
    pass "COW recovered automatically after complete broker-network isolation."

    enqueue_fault delay cow-redis-crash 5
    wait_for "broker-crash job start" 10 event_exists cow-redis-crash started 1
    local redis_fault_pid
    redis_fault_pid=$(event_pid cow-redis-crash started 1)
    sleep 1
    local redis_container
    redis_container=$("${compose[@]}" ps -q redis)
    docker kill --signal KILL "$redis_container" >/dev/null
    wait_for "first COW job-body completion while Redis is unavailable" 10 event_exists cow-redis-crash finished 1
    wait_for "COW worker exit after its Redis acknowledgement failed" "$fault_retry_timeout" process_absent runtime "$redis_fault_pid"
    "${compose[@]}" up -d redis >/dev/null
    wait_for "Redis restart" 15 redis_is_healthy
    wait_for "reserved job recovery after Redis crash" "$fault_retry_timeout" event_exists cow-redis-crash finished 2
    wait_for "COW slot restoration after Redis crash" 15 cow_layout_ready runtime "$master_pid" 3
    enqueue_fault success cow-after-redis-crash
    wait_for "post-Redis-crash sentinel" 12 event_exists cow-after-redis-crash finished 1
    wait_for "empty Redis fault queue" 10 queue_is_empty
    assert_equal 2 "$(event_count cow-redis-crash started)" "Redis crash preserved the reserved job for one retry"
    assert_equal 2 "$(event_count cow-redis-crash finished)" "The broker crash exposed one at-least-once duplicate job-body completion"
    pass "COW recovered from a SIGKILL crash of Redis without losing the reserved job."

    inspector runtime layout "$master_pid" > "$results_directory/cow-runtime-final-layout.txt"
    compose_exec runtime ps -eo pid,ppid,pgid,stat,args > "$results_directory/cow-runtime-processes.txt"
    stop_cow runtime "$master_pid"
    compose_exec runtime sh -lc "test -z \"\$(pgrep -f '^efficient-queue:' || true)\"" || fail "COW processes survived graceful master shutdown."
    pass "Graceful COW shutdown left no master, observer, worker, orphan, or zombie."
    archive_events cow-runtime
}

run_official_external_death() {
    record "SCENARIO | Official worker external SIGKILL"
    reset_fault_state
    local launcher_pid victim
    launcher_pid=$(start_official runtime official-external-kill 3)
    wait_for "three official workers" 12 native_count_is runtime "$launcher_pid" 3
    victim=$(inspector runtime other-pids "$launcher_pid" | awk '{ print $1 }')
    compose_exec runtime kill -KILL "$victim"
    wait_for "official worker $victim reaping" 8 process_absent runtime "$victim"
    wait_for "official pool reduction" 8 native_count_is runtime "$launcher_pid" 2
    sleep 2
    assert_equal 2 "$(native_worker_count runtime "$launcher_pid")" "Official queue:work did not internally replace a killed worker"
    wait_for "zombie-free official launcher" 3 no_child_zombies runtime "$launcher_pid"
    stop_official runtime "$launcher_pid"
}

run_official_job_fault() {
    local mode=$1
    local prefix=$2
    record "SCENARIO | Official worker job fault: $mode"
    reset_fault_state
    local launcher_pid failed_pid retry_pid
    launcher_pid=$(start_official runtime "$prefix" 3)
    wait_for "three official workers for $mode" 12 native_count_is runtime "$launcher_pid" 3
    enqueue_fault "$mode" "$prefix-fault"
    enqueue_fault success "$prefix-sentinel"
    wait_for "$mode retry" 20 event_exists "$prefix-fault" finished 2
    wait_for "$mode sentinel" 10 event_exists "$prefix-sentinel" finished 1
    failed_pid=$(event_pid "$prefix-fault" started 1)
    retry_pid=$(event_pid "$prefix-fault" started 2)
    assert_not_equal "$failed_pid" "$retry_pid" "Official $mode retry used another process"
    wait_for "official failed worker reaping" 8 process_absent runtime "$failed_pid"
    assert_equal 2 "$(native_worker_count runtime "$launcher_pid")" "Official pool retained two surviving workers after $mode"
    wait_for "zombie-free official $mode" 3 no_child_zombies runtime "$launcher_pid"
    archive_events "$prefix"
    stop_official runtime "$launcher_pid"
}

run_official_network_loss() {
    record "SCENARIO | Official worker complete network loss"
    reset_fault_state
    local launcher_pid runtime_container
    runtime_container=$("${compose[@]}" ps -q runtime)
    docker network disconnect --force "$network_name" "$runtime_container"
    runtime_disconnected=1
    launcher_pid=$(start_official runtime official-network 3)
    wait_for "official workers exiting when started without a broker route" 15 native_count_is runtime "$launcher_pid" 0
    wait_for "official launcher exit after connection loss" 8 process_absent runtime "$launcher_pid"
    docker network connect "$network_name" "$runtime_container"
    runtime_disconnected=0
    enqueue_fault success official-network-sentinel
    sleep 3
    if event_exists official-network-sentinel finished 1; then
        fail "An official worker processed a job despite every queue:work process having exited."
    fi
    pass "Official queue:work stayed down after connection recovery without an external supervisor."
    launcher_pid=$(start_official runtime official-network-restarted 3)
    wait_for "manually restarted official workers" 12 native_count_is runtime "$launcher_pid" 3
    wait_for "official network sentinel after manual restart" 10 event_exists official-network-sentinel finished 1
    pass "Manual process-manager replacement restored official queue processing."
    archive_events official-network
    stop_official runtime "$launcher_pid"
}

run_official_redis_crash() {
    record "SCENARIO | Official worker Redis SIGKILL during a job"
    reset_fault_state
    local launcher_pid redis_container redis_fault_pid original_worker_pid original_worker_pids
    launcher_pid=$(start_official runtime official-redis-crash 3)
    wait_for "three official workers before Redis crash" 12 native_count_is runtime "$launcher_pid" 3
    original_worker_pids=$(inspector runtime other-pids "$launcher_pid")
    inspector runtime layout "$launcher_pid" > "$results_directory/official-redis-crash-initial-layout.txt"
    record "OBSERVATION | Official Redis-crash launcher PID $launcher_pid; original workers $original_worker_pids."
    enqueue_fault delay official-redis-crash-job 5
    wait_for "official broker-crash job start" 10 event_exists official-redis-crash-job started 1
    redis_fault_pid=$(event_pid official-redis-crash-job started 1)
    sleep 1
    redis_container=$("${compose[@]}" ps -q redis)
    docker kill --signal KILL "$redis_container" >/dev/null
    wait_for "first official job-body completion while Redis is unavailable" 10 event_exists official-redis-crash-job finished 1
    wait_for "all official workers exiting after Redis loss" "$fault_retry_timeout" native_count_is runtime "$launcher_pid" 0
    wait_for "official launcher exit after Redis loss" 15 process_absent runtime "$launcher_pid"
    for original_worker_pid in $original_worker_pids; do
        wait_for "original official worker $original_worker_pid disappearance" 3 process_absent runtime "$original_worker_pid"
    done
    process_absent runtime "$redis_fault_pid" || fail "The official job worker survived its failed Redis acknowledgement."
    compose_exec runtime ps -eo pid,ppid,pgid,stat,args > "$results_directory/official-redis-crash-after-exit-processes.txt"
    pass "Official queue:work required an external process-manager restart after the Redis crash."
    "${compose[@]}" up -d redis >/dev/null
    wait_for "Redis restart for official workers" 15 redis_is_healthy
    launcher_pid=$(start_official runtime official-redis-crash-restarted 3)
    wait_for "three externally restarted official workers" 12 native_count_is runtime "$launcher_pid" 3
    inspector runtime layout "$launcher_pid" > "$results_directory/official-redis-crash-restarted-layout.txt"
    record "OBSERVATION | External replacement launcher PID $launcher_pid; workers $(inspector runtime other-pids "$launcher_pid")."
    wait_for "official reserved job retry after Redis restart" "$fault_retry_timeout" event_exists official-redis-crash-job finished 2
    assert_equal 3 "$(native_worker_count runtime "$launcher_pid")" "External process-manager replacement restored three official workers"
    wait_for "zombie-free official Redis recovery" 3 no_child_zombies runtime "$launcher_pid"
    wait_for "official Redis queue drain" 10 queue_is_empty
    assert_equal 2 "$(event_count official-redis-crash-job started)" "Official Laravel also retained the reserved Redis job for one retry"
    assert_equal 2 "$(event_count official-redis-crash-job finished)" "Official Laravel also exposed one at-least-once duplicate completion"
    pass "Official queue:work preserved the job, and external process-manager replacement restored processing."
    archive_events official-redis-crash
    stop_official runtime "$launcher_pid"
}

run_cow_kernel_oom() {
    record "SCENARIO | COW child killed by the kernel cgroup OOM killer"
    reset_fault_state
    "${compose[@]}" --profile oom up -d cow-oom >/dev/null
    local master_pid baseline_oom final_oom delta_oom failed_pid
    master_pid=$(start_cow cow-oom cow-kernel-oom 3)
    wait_for "COW OOM test layout" 15 cow_layout_ready cow-oom "$master_pid" 3
    capture_cgroup_memory cow-oom "$results_directory/cow-kernel-oom-startup-cgroup.txt"
    baseline_oom=$(memory_event_value cow-oom oom_kill)
    assert_equal 0 "$baseline_oom" "The COW pool started without an accidental kernel OOM kill"
    local original_workers observer_pid worker
    original_workers=$(inspector cow-oom worker-pids "$master_pid")
    observer_pid=$(inspector cow-oom observer-pids "$master_pid")
    enqueue_fault kernel-oom-once cow-kernel-fault 30
    prepare_worker_oom cow-oom cow-kernel-fault
    failed_pid=$(event_pid cow-kernel-fault started 1)
    grep -Fxq "$failed_pid" < <(tr ' ' '\n' <<< "$original_workers") || fail 'The selected allocator was not an original COW worker.'
    enqueue_fault delay cow-kernel-survivor 5
    wait_for "COW sibling job start" 4 event_exists cow-kernel-survivor started 1
    touch "$results_directory/cow-kernel-fault.marker.armed"
    wait_for "worker-only kernel OOM for COW" 20 worker_oom_observed
    verify_worker_oom
    capture_oom_checkpoint cow-oom cow-kernel-oom
    process_alive cow-oom "$master_pid" || fail "The COW master died during the isolated worker OOM."
    process_alive cow-oom "$observer_pid" || fail "The COW observer died during the isolated worker OOM."
    for worker in $original_workers; do
        if [ "$worker" != "$failed_pid" ]; then
            process_alive cow-oom "$worker" || fail "Unrelated COW worker $worker disappeared."
        fi
    done
    enqueue_fault success cow-kernel-sentinel
    wait_for "COW kernel-OOM retry" 30 event_exists cow-kernel-fault finished 2
    wait_for "COW survivor completion" 15 event_exists cow-kernel-survivor finished 1
    wait_for "COW OOM sentinel completion" 15 event_exists cow-kernel-sentinel finished 1
    wait_for "kernel-killed COW PID disappearance" 8 process_absent cow-oom "$failed_pid"
    process_alive cow-oom "$master_pid" || fail "The COW master died in the cgroup OOM event."
    wait_for "COW OOM slot restoration" 15 cow_layout_ready cow-oom "$master_pid" 3
    wait_for "zombie-free COW OOM recovery" 3 no_child_zombies cow-oom "$master_pid"
    assert_equal 2 "$(event_count cow-kernel-fault started)" "COW retried the kernel-killed job exactly once"
    assert_equal 1 "$(event_count cow-kernel-fault finished)" "Only the successful COW OOM retry reached job-body completion"
    assert_equal 1 "$(event_count cow-kernel-survivor started)" "The unrelated COW delay job was not duplicated"
    assert_equal 1 "$(event_count cow-kernel-survivor finished)" "The unrelated COW delay job completed exactly once"
    wait_for "empty Redis queue after COW OOM" 10 queue_is_empty
    final_oom=$(memory_event_value cow-oom oom_kill)
    delta_oom=$((final_oom - baseline_oom))
    assert_equal 0 "$delta_oom" "The COW container had no other kernel OOM victims"
    verify_worker_oom
    stop_oom_unit
    capture_cgroup_memory cow-oom "$results_directory/cow-kernel-oom-cgroup.txt"
    inspector cow-oom layout "$master_pid" > "$results_directory/cow-kernel-oom-layout.txt"
    compose_exec cow-oom ps -eo pid,ppid,pgid,stat,args > "$results_directory/cow-kernel-oom-processes.txt"
    archive_events cow-kernel-oom
    stop_cow cow-oom "$master_pid"
    "${compose[@]}" --profile oom stop cow-oom >/dev/null
    pass "Kernel OOM killed only the allocating child; the master, observer, other job, and pool survived."
}

run_official_kernel_oom() {
    record "SCENARIO | Official worker killed by the kernel cgroup OOM killer"
    reset_fault_state
    "${compose[@]}" --profile oom up -d native-oom >/dev/null
    local launcher_pid baseline_oom final_oom delta_oom failed_pid survivor_pid
    launcher_pid=$(start_official native-oom official-kernel-oom 3)
    wait_for "official OOM test workers" 15 native_count_is native-oom "$launcher_pid" 3
    capture_cgroup_memory native-oom "$results_directory/official-kernel-oom-startup-cgroup.txt"
    baseline_oom=$(memory_event_value native-oom oom_kill)
    assert_equal 0 "$baseline_oom" "The official pool started without an accidental kernel OOM kill"
    local original_workers worker
    original_workers=$(inspector native-oom other-pids "$launcher_pid")
    enqueue_fault kernel-oom-once official-kernel-fault 30
    prepare_worker_oom native-oom official-kernel-fault
    failed_pid=$(event_pid official-kernel-fault started 1)
    grep -Fxq "$failed_pid" < <(tr ' ' '\n' <<< "$original_workers") || fail 'The selected allocator was not an original native worker.'
    enqueue_fault delay official-kernel-survivor 5
    wait_for "native sibling job start" 4 event_exists official-kernel-survivor started 1
    touch "$results_directory/official-kernel-fault.marker.armed"
    wait_for "worker-only kernel OOM for native Laravel" 20 worker_oom_observed
    verify_worker_oom
    capture_oom_checkpoint native-oom official-kernel-oom
    process_alive native-oom "$launcher_pid" || fail "The native launcher died during the isolated worker OOM."
    for worker in $original_workers; do
        if [ "$worker" != "$failed_pid" ]; then
            process_alive native-oom "$worker" || fail "Unrelated native worker $worker disappeared."
        fi
    done
    enqueue_fault success official-kernel-sentinel
    wait_for "official kernel-OOM retry" 30 event_exists official-kernel-fault finished 2
    wait_for "official OOM survivor completion" 15 event_exists official-kernel-survivor finished 1
    wait_for "official OOM sentinel completion" 15 event_exists official-kernel-sentinel finished 1
    survivor_pid=$(event_pid official-kernel-survivor started 1)
    wait_for "kernel-killed official PID disappearance" 8 process_absent native-oom "$failed_pid"
    process_alive native-oom "$survivor_pid" || fail "An unrelated official worker died during the OOM event."
    assert_equal 2 "$(native_worker_count native-oom "$launcher_pid")" "Official pool continued with reduced concurrency after OOM"
    wait_for "zombie-free official OOM recovery" 3 no_child_zombies native-oom "$launcher_pid"
    assert_equal 2 "$(event_count official-kernel-fault started)" "Official Laravel retried the kernel-killed job exactly once"
    assert_equal 1 "$(event_count official-kernel-fault finished)" "Only the successful official OOM retry reached job-body completion"
    assert_equal 1 "$(event_count official-kernel-survivor started)" "The unrelated official delay job was not duplicated"
    assert_equal 1 "$(event_count official-kernel-survivor finished)" "The unrelated official delay job completed exactly once"
    wait_for "empty Redis queue after official OOM" 10 queue_is_empty
    final_oom=$(memory_event_value native-oom oom_kill)
    delta_oom=$((final_oom - baseline_oom))
    assert_equal 0 "$delta_oom" "The native container had no other kernel OOM victims"
    verify_worker_oom
    stop_oom_unit
    capture_cgroup_memory native-oom "$results_directory/official-kernel-oom-cgroup.txt"
    inspector native-oom layout "$launcher_pid" > "$results_directory/official-kernel-oom-layout.txt"
    compose_exec native-oom ps -eo pid,ppid,pgid,stat,args > "$results_directory/official-kernel-oom-processes.txt"
    archive_events official-kernel-oom
    stop_official native-oom "$launcher_pid"
    "${compose[@]}" --profile oom stop native-oom >/dev/null
    pass "Official Laravel preserved surviving workers and retried the job, but did not restore lost concurrency."
}

supervised_master_ids() {
    jq -Rr 'fromjson? | select(.type == "master_started") | .payload.master_id' \
        "$results_directory/cow-supervised.log" | sort -u
}

supervised_restarted() {
    local container=$1 old_init=$2 new_init
    new_init=$(docker inspect --format '{{.State.Pid}}' "$container")
    [ "$new_init" -gt 0 ] && [ "$new_init" != "$old_init" ] &&
        [ "$(docker inspect --format '{{.RestartCount}}' "$container")" -eq 1 ] &&
        [ "$(supervised_master_ids | word_count)" -eq 2 ]
}

run_cow_supervised_loss() {
    record "SCENARIO | Docker restarts the COW service after an external master SIGKILL"
    reset_fault_state
    command -v jq >/dev/null || fail 'The supervisor recovery scenario requires jq.'
    "${compose[@]}" --profile supervision up -d cow-supervised >/dev/null
    local container old_init master worker old_group new_group
    container=$("${compose[@]}" ps -q cow-supervised)
    old_init=$(docker inspect --format '{{.State.Pid}}' "$container")
    wait_for "supervised master PID file" 10 test -s "$results_directory/cow-supervised.pid"
    master=$(cat "$results_directory/cow-supervised.pid")
    wait_for "supervised pool startup" 15 cow_layout_ready cow-supervised "$master" 3
    assert_equal 0 "$(docker inspect --format '{{.RestartCount}}' "$container")" 'The supervisor has not restarted the service'
    docker top "$container" -eo pid,ppid,stat,args > "$results_directory/cow-supervised-before.txt"
    old_group=$(container_cgroup "$container") || fail "Could not identify the supervised service cgroup."
    capture_host_cgroup "$old_group" "$results_directory/cow-supervised-cgroup-before.txt"
    assert_equal 0 "$(cgroup_event "$old_group/memory.events" oom_kill)" 'No OOM kill preceded the supervised fault'
    docker inspect --format '{{.State.Pid}} {{.RestartCount}}' "$container" > "$results_directory/cow-supervised-state-before.txt"
    # Let Docker finish the initial startup before introducing the fault.
    sleep 10
    enqueue_fault master-loss-once cow-master-fault 30
    wait_for "reserved job before losing the master" 10 test -s "$results_directory/cow-master-fault.marker"
    assert_equal 1 "$(event_count cow-master-fault started)" 'One job attempt is reserved before losing the master'
    supervised_since=$(date +%s)
    if ! compose_exec cow-supervised kill -KILL "$master"; then
        record "OBSERVATION | The kill command lost its container session; checking whether Docker restarted it."
    fi
    wait_for "automatic Docker restart with a new master" 20 supervised_restarted "$container" "$old_init"
    master=$(cat "$results_directory/cow-supervised.pid")
    wait_for "replacement supervised pool" 15 cow_layout_ready cow-supervised "$master" 3
    enqueue_fault success cow-supervised-sentinel
    wait_for "reserved job recovery after master loss" "$fault_retry_timeout" event_exists cow-master-fault finished 2
    wait_for "post-restart sentinel" 10 event_exists cow-supervised-sentinel finished 1
    wait_for "empty Redis queue after supervised recovery" 10 queue_is_empty
    for worker in $(awk 'NR > 1 { print $1 }' "$results_directory/cow-supervised-before.txt"); do
        [ ! -d "/proc/$worker" ] || fail "Original container process $worker remains after the supervisor restart."
    done
    wait_for "zombie-free replacement master" 5 no_child_zombies cow-supervised "$master"
    assert_equal 2 "$(event_count cow-master-fault started)" 'Supervised recovery retried the reserved job exactly once'
    assert_equal 1 "$(event_count cow-master-fault finished)" 'Only the retry reached job-body completion'
    assert_equal 1 "$(event_count cow-supervised-sentinel started)" 'The post-restart sentinel ran once'
    assert_equal 1 "$(docker inspect --format '{{.RestartCount}}' "$container")" 'Docker restarted the service exactly once'
    docker top "$container" -eo pid,ppid,stat,args > "$results_directory/cow-supervised-after.txt"
    new_group=$(container_cgroup "$container") || fail "Could not identify the replacement service cgroup."
    capture_host_cgroup "$new_group" "$results_directory/cow-supervised-cgroup-after.txt"
    assert_equal 0 "$(cgroup_event "$new_group/memory.events" oom_kill)" 'No OOM kill occurred in the replacement service'
    capture_kernel_log "$supervised_since" cow-supervised-loss
    supervised_since=
    docker inspect --format '{{.State.Pid}} {{.RestartCount}}' "$container" > "$results_directory/cow-supervised-state-after.txt"
    supervised_master_ids > "$results_directory/cow-supervised-master-ids.txt"
    archive_events cow-supervised-loss
    "${compose[@]}" --profile supervision stop cow-supervised >/dev/null
    pass 'Docker replaced a lost master and the new pool recovered the reserved job.'
}

record_environment() {
    {
        printf 'UTC timestamp: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        printf 'Repository revision: %s\n' "$(git -C "$repository_directory" rev-parse --short=12 HEAD)"
        printf 'Working tree changes included: yes\n'
        printf 'Host kernel: %s\n' "$(uname -srvm)"
        printf 'Docker server: %s\n' "$(docker version --format '{{.Server.Version}}')"
        printf 'Docker cgroup driver: %s\n' "$(docker info --format '{{.CgroupDriver}}')"
        printf 'Docker cgroup version: %s\n' "$(docker info --format '{{.CgroupVersion}}')"
        compose_exec runtime php -v | head -1
        compose_exec runtime php artisan --version
        compose_exec redis redis-server --version
        printf 'Fault fixture MiB: %s\n' "${FAULT_FIXTURE_MB:-64}"
        printf 'Redis retry_after seconds: %s\n' "$fault_retry_after"
        printf 'OOM cgroup limit: %s\n' "${FAULT_MEMORY_LIMIT:-512m}"
    } > "$results_directory/environment.txt"
}

if scenario_enabled cow-kernel-oom || scenario_enabled official-kernel-oom; then
    require_oom_isolation
fi

record "START | Building the Laravel fault-injection image."
"${compose[@]}" --profile oom --profile supervision down --volumes --remove-orphans >/dev/null 2>&1 || true
"${compose[@]}" build runtime
"${compose[@]}" up -d redis runtime >/dev/null
wait_for "Redis health" 20 redis_is_healthy
record_environment

if scenario_enabled cow-runtime; then
    run_cow_runtime_faults
fi
if scenario_enabled official-external-kill; then
    run_official_external_death
fi
if scenario_enabled official-sigkill; then
    run_official_job_fault sigkill-once official-sigkill
fi
if scenario_enabled official-php-oom; then
    run_official_job_fault php-oom-once official-php-oom
fi
if scenario_enabled official-network; then
    run_official_network_loss
fi
if scenario_enabled official-redis-crash; then
    run_official_redis_crash
fi
if scenario_enabled cow-supervised-loss; then
    run_cow_supervised_loss
fi
if scenario_enabled cow-kernel-oom; then
    run_cow_kernel_oom
fi
if scenario_enabled official-kernel-oom; then
    run_official_kernel_oom
fi

record "PASS | Every fault-injection scenario completed successfully."
printf 'Raw fault-injection artifacts are available in %s.\n' "$results_directory"
