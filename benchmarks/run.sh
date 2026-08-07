#!/usr/bin/env bash
set -euo pipefail

benchmark_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
compose_file="$benchmark_directory/docker-compose.yml"
project_name="efficient-queues-benchmark"

if ! command -v docker >/dev/null 2>&1; then
    echo "Docker is required to run the benchmark." >&2
    exit 1
fi

if git -C "$benchmark_directory/.." rev-parse --verify HEAD >/dev/null 2>&1; then
    export BENCHMARK_PACKAGE_REVISION
    BENCHMARK_PACKAGE_REVISION=$(git -C "$benchmark_directory/.." rev-parse --short=12 HEAD)
fi

cleanup() {
    docker compose --project-name "$project_name" --file "$compose_file" down --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

mkdir -p "$benchmark_directory/results"
docker compose --project-name "$project_name" --file "$compose_file" build benchmark
docker compose --project-name "$project_name" --file "$compose_file" up --detach redis
docker compose --project-name "$project_name" --file "$compose_file" run --rm benchmark \
    /package/benchmarks/scripts/run-inside-container.sh

echo "Benchmark results are available in $benchmark_directory/results."
