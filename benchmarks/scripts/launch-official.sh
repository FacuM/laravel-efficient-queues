#!/usr/bin/env bash
set -euo pipefail

if [ "$#" -ne 3 ]; then
    echo "Usage: launch-official.sh CONCURRENCY QUEUES TIMEOUT" >&2
    exit 64
fi

concurrency=$1
queues=$2
timeout=$3
worker_pids=()
worker_memory=${OFFICIAL_WORKER_MEMORY:-1024}
worker_tries=${OFFICIAL_WORKER_TRIES:-1}
worker_sleep=${OFFICIAL_WORKER_SLEEP:-1}
log_directory=${OFFICIAL_WORKER_LOG_DIRECTORY:-/tmp}
log_prefix=${OFFICIAL_WORKER_LOG_PREFIX:-efficient-queues-official}

mkdir -p "$log_directory"

terminate_workers() {
    for worker_pid in "${worker_pids[@]:-}"; do
        if [[ "$worker_pid" =~ ^[0-9]+$ ]] && kill -0 "$worker_pid" 2>/dev/null; then
            kill -TERM "$worker_pid" 2>/dev/null || true
        fi
    done
}
trap terminate_workers TERM INT

for ((slot = 1; slot <= concurrency; slot++)); do
    php artisan queue:work redis \
        --name="benchmark-$slot" \
        --queue="$queues" \
        --memory="$worker_memory" \
        --sleep="$worker_sleep" \
        --timeout="$timeout" \
        --tries="$worker_tries" \
        --no-interaction \
        >"$log_directory/$log_prefix-$slot.log" 2>&1 &
    worker_pids+=("$!")
done

wait
