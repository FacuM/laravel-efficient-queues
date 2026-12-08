# Host-side observation avoids creating Docker exec processes inside a group under pressure.
cgroup_root=/sys/fs/cgroup
oom_unit=

as_root() {
    if [ "$(id -u)" -eq 0 ]; then
        "$@"
    else
        sudo -n "$@"
    fi
}

require_oom_isolation() {
    local docker_mode
    docker_mode=$(docker info --format '{{.CgroupDriver}}/{{.CgroupVersion}} {{json .SecurityOptions}}')
    [[ "$docker_mode" = systemd/2\ * && "$docker_mode" != *rootless* ]] ||
        fail 'Worker-only OOM requires rootful Docker with the systemd cgroup v2 driver.'
    as_root true && systemctl show --property=SystemState >/dev/null ||
        fail 'Worker-only OOM requires access to the host systemd manager and cgroup files.'
}

container_cgroup() {
    local container=$1 path
    local init_pid
    init_pid=$(docker inspect --format '{{.State.Pid}}' "$container")
    path=$(awk -F: '$1 == "0" { print $3 }' "/proc/$init_pid/cgroup")
    [[ "$path" = /* && "$path" != / ]] || return 1
    printf '%s%s\n' "$cgroup_root" "$path"
}

host_pid_for() {
    local group=$1 target=$2 pid
    while IFS= read -r pid; do
        if awk -v target="$target" '$1 == "NSpid:" && $NF == target && NF > 2 { found = 1 }
            END { exit !found }' "/proc/$pid/status" 2>/dev/null; then
            printf '%s\n' "$pid"
            return 0
        fi
    done < "$group/cgroup.procs"
    return 1
}

set_cgroup() {
    printf '%s\n' "$2" | as_root tee "$1" >/dev/null
}

cgroup_event() {
    awk -v key="$2" '$1 == key { print $2; found = 1; exit } END { if (!found) exit 1 }' "$1"
}

capture_host_cgroup() {
    local group=$1 output=$2 name
    {
        printf 'cgroup %s\n' "$group"
        for name in memory.events memory.events.local memory.current memory.max memory.swap.max memory.oom.group cgroup.procs; do
            printf '%s\n' "[$name]"
            cat "$group/$name"
        done
    } > "$output"
}

stop_oom_unit() {
    if [ -n "$oom_unit" ]; then
        as_root systemctl stop "$oom_unit" || return
        oom_unit=
    fi
}

capture_kernel_log() {
    local since=$1 prefix=$2
    if ! as_root journalctl -k --since="@$since" --no-pager > "$results_directory/$prefix-kernel.log" 2>&1; then
        record "OBSERVATION | Kernel journal not available for $prefix."
    elif ! grep -qiE 'out of memory|oom-kill|oom_reaper' "$results_directory/$prefix-kernel.log"; then
        record "OBSERVATION | No OOM message exposed by the kernel journal for $prefix."
    fi
}

capture_pending_oom() {
    if [ -n "${oom_unit:-}" ]; then
        capture_kernel_log "$oom_since" "$oom_prefix"
        if [ -n "${oom_leaf:-}" ] && [ -d "$oom_leaf" ]; then
            capture_host_cgroup "$oom_leaf" "$results_directory/$oom_prefix-leaf-final.txt" || true
        fi
        if [ -n "${oom_container_group:-}" ] && [ -d "$oom_container_group" ]; then
            capture_host_cgroup "$oom_container_group" "$results_directory/$oom_prefix-container-final.txt" || true
        fi
    fi
}

prepare_worker_oom() {
    local service=$1 identifier=$2 group target host_pid unit_group keeper limit
    local container
    container=$("${compose[@]}" ps -q "$service")
    group=$(container_cgroup "$container") || fail 'Could not identify the test container cgroup from the host.'
    wait_for 'allocator PID handshake' 10 test -s "$results_directory/$identifier.marker"
    target=$(cat "$results_directory/$identifier.marker")
    assert_equal "$target" "$(event_pid "$identifier" started 1)" 'The allocator marker matches the reserved job PID'
    host_pid=$(host_pid_for "$group" "$target") || fail 'Could not map the allocator to a host PID in the container cgroup.'
    limit=$(cat "$group/memory.max")
    [[ "$limit" =~ ^[1-9][0-9]*$ ]] || fail 'The test container has no effective memory limit.'
    assert_equal 0 "$(cat "$group/memory.swap.max")" 'The test container cannot use swap'
    oom_since=$(date +%s)
    oom_prefix=$identifier
    oom_container_group=$group
    oom_leaf=
    oom_unit="efficient-queues-oom-$BASHPID-$service.service"
    as_root systemd-run --quiet --unit="$oom_unit" --property=Delegate=yes \
        --property=MemoryAccounting=yes --property=RuntimeMaxSec=180 /usr/bin/sleep infinity
    unit_group=$(systemctl show -p ControlGroup --value "$oom_unit")
    keeper=$(systemctl show -p MainPID --value "$oom_unit")
    [[ "$unit_group" = /*/"$oom_unit" && "$keeper" =~ ^[1-9][0-9]*$ ]] ||
        fail 'systemd did not create a delegated test service.'
    unit_group="$cgroup_root$unit_group"
    oom_leaf="$unit_group/allocator"
    as_root mkdir "$unit_group/keeper" "$oom_leaf"
    set_cgroup "$unit_group/keeper/cgroup.procs" "$keeper"
    set_cgroup "$unit_group/cgroup.subtree_control" +memory
    set_cgroup "$oom_leaf/memory.max" "$limit"
    set_cgroup "$oom_leaf/memory.swap.max" 0
    set_cgroup "$oom_leaf/memory.oom.group" 0
    set_cgroup "$oom_leaf/cgroup.procs" "$host_pid"
    assert_equal "$host_pid" "$(cat "$oom_leaf/cgroup.procs")" 'Only the allocator is in the limited leaf'
    assert_equal "$limit" "$(cat "$oom_leaf/memory.max")" 'The allocator leaf uses the configured limit'
    assert_equal 0 "$(cat "$oom_leaf/memory.swap.max")" 'The allocator leaf cannot use swap'
    assert_equal 0 "$(cgroup_event "$oom_leaf/memory.events.local" oom_kill)" 'The allocator leaf starts without OOM kills'
    {
        printf 'container_pid=%s host_pid=%s\n' "$target" "$host_pid"
        cat "/proc/$host_pid/status" "/proc/$host_pid/cgroup"
    } > "$results_directory/$identifier-allocator-pid.txt"
    capture_host_cgroup "$group" "$results_directory/$identifier-container-before.txt"
    capture_host_cgroup "$oom_leaf" "$results_directory/$identifier-leaf-before.txt"
}

worker_oom_observed() {
    [ "$(cgroup_event "$oom_container_group/memory.events" oom_kill)" -gt 0 ] ||
        { [ "$(cgroup_event "$oom_leaf/memory.events.local" oom_kill)" -gt 0 ] &&
            [ -z "$(cat "$oom_leaf/cgroup.procs")" ]; }
}

verify_worker_oom() {
    capture_pending_oom
    assert_equal 0 "$(cgroup_event "$oom_container_group/memory.events" oom_kill)" 'No OOM victim in the original container cgroup'
    assert_equal 0 "$(cgroup_event "$oom_container_group/memory.events" oom)" 'The original container cgroup did not reach OOM'
    assert_equal 1 "$(cgroup_event "$oom_leaf/memory.events.local" oom_kill)" 'The allocator leaf recorded exactly one OOM victim'
    assert_at_least 1 "$(cgroup_event "$oom_leaf/memory.events.local" oom)" 'The allocator leaf hit its own memory limit'
    assert_equal 0 "$(cgroup_event "$oom_leaf/memory.events.local" oom_group_kill)" 'The isolated OOM was not a group kill'
    assert_equal '' "$(cat "$oom_leaf/cgroup.procs")" 'The allocating process left its cgroup'
}
