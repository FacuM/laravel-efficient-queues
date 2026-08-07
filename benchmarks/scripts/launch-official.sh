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
        --memory=1024 \
        --sleep=1 \
        --timeout="$timeout" \
        --tries=1 \
        --no-interaction \
        >"/tmp/efficient-queues-official-$slot.log" 2>&1 &
    worker_pids+=("$!")
done

wait
