#!/usr/bin/env bash
set -euo pipefail

results_directory=/results
raw_path="$results_directory/raw.csv"
summary_path="$results_directory/summary.csv"
summary_json_path="$results_directory/summary.json"
report_path="$results_directory/REPORT.md"
redis_host=${REDIS_HOST:-redis}
concurrencies=${BENCHMARK_CONCURRENCIES:-1,8,32,64}
scenarios=${BENCHMARK_SCENARIOS:-idle,read,write}
runs=${BENCHMARK_RUNS:-5}
warmup_seconds=${BENCHMARK_WARMUP_SECONDS:-60}
sample_seconds=${BENCHMARK_SAMPLE_SECONDS:-60}
sample_interval=${BENCHMARK_SAMPLE_INTERVAL_SECONDS:-1}
queue_count=${BENCHMARK_QUEUE_COUNT:-64}

mkdir -p "$results_directory"
printf '%s\n' 'timestamp,implementation,scenario,concurrency,run,sample,processes,rss_kb,pss_kb,uss_kb,private_dirty_kb' > "$raw_path"

until redis-cli -h "$redis_host" ping >/dev/null 2>&1; do
    sleep 1
done

queue_list() {
    local count=$1
    local result=""
    local queue_number
    for ((queue_number = 1; queue_number <= count; queue_number++)); do
        if [ -n "$result" ]; then
            result+=","
        fi
        result+="benchmark-$queue_number"
    done
    printf '%s' "$result"
}

clear_benchmark_queues() {
    redis-cli -h "$redis_host" --scan --pattern 'queues:benchmark-*' \
        | xargs -r redis-cli -h "$redis_host" del >/dev/null
}

stop_group() {
    local group_pid=$1
    if ! [[ "$group_pid" =~ ^[0-9]+$ ]] || [ "$group_pid" -le 1 ]; then
        echo "Refusing to stop an invalid process group." >&2
        return 1
    fi
    if process_group_exists "$group_pid"; then
        kill -TERM -- "-$group_pid" 2>/dev/null || true
    fi
    local deadline=$((SECONDS + 5))
    while process_group_exists "$group_pid" && [ "$SECONDS" -lt "$deadline" ]; do
        sleep 0.1
    done
    if process_group_exists "$group_pid"; then
        kill -KILL -- "-$group_pid" 2>/dev/null || true
    fi
    wait "$group_pid" 2>/dev/null || true
}

process_group_exists() {
    local group_pid=$1
    ps -eo pgid= | awk -v group_pid="$group_pid" '
        $1 == group_pid { found = 1 }
        END { exit found ? 0 : 1 }
    '
}

IFS=',' read -r -a concurrency_values <<< "$concurrencies"
IFS=',' read -r -a scenario_values <<< "$scenarios"
queues=$(queue_list "$queue_count")

for scenario in "${scenario_values[@]}"; do
    for concurrency in "${concurrency_values[@]}"; do
        for ((run = 1; run <= runs; run++)); do
            for implementation in official cow; do
                clear_benchmark_queues
                workload_seconds=$((warmup_seconds + sample_seconds + 30))
                timeout=$((workload_seconds + 30))

                if [ "$scenario" != "idle" ]; then
                    php artisan benchmark:enqueue "$scenario" "$concurrency" "$workload_seconds" "$queue_count" --no-interaction
                fi

                echo "Running $implementation / $scenario / concurrency $concurrency / run $run..."
                if [ "$implementation" = "official" ]; then
                    setsid /package/benchmarks/scripts/launch-official.sh "$concurrency" "$queues" "$timeout" &
                else
                    setsid php artisan queue:cow-work redis \
                        --name=benchmark \
                        --queue="$queues" \
                        --workers="$concurrency" \
                        --memory=1024 \
                        --sleep=1 \
                        --timeout="$timeout" \
                        --tries=1 \
                        --no-interaction \
                        >/tmp/efficient-queues-cow.log 2>&1 &
                fi
                group_pid=$!

                sleep "$warmup_seconds"
                samples=$((sample_seconds / sample_interval))
                if [ "$samples" -lt 1 ]; then
                    samples=1
                fi
                for ((sample = 1; sample <= samples; sample++)); do
                    php /package/benchmarks/scripts/sample-process-group.php \
                        "$group_pid" "$implementation" "$scenario" "$concurrency" "$run" "$sample" \
                        >> "$raw_path"
                    sleep "$sample_interval"
                done

                stop_group "$group_pid"
            done
        done
    done
done

php /package/benchmarks/scripts/analyze.php \
    "$raw_path" "$summary_path" "$summary_json_path" "$report_path"

cat "$report_path"
