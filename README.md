# Laravel Efficient Queues

[![Tests](https://github.com/FacuM/laravel-efficient-queues/actions/workflows/tests.yml/badge.svg)](https://github.com/FacuM/laravel-efficient-queues/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Efficient Queues runs Laravel queue jobs in disposable child processes on Linux. One master boots Laravel and forks a child for each attempt. Children share the master's memory pages until they write to them. They use Laravel's installed worker, so job middleware, retries, timeouts, and acknowledgements still go through Laravel. The observer handles telemetry and shared-cache restart detection.

## Can I use it?

Laravel 12 and 13 are the actively supported lines. CI checks Laravel 12 on PHP 8.2 and Laravel 13 on PHP 8.3, and runs the full package suite on PHP 8.4. Use PHP CLI with `pcntl` and `posix` on Linux with `/proc`. See [Compatibility](docs/COMPATIBILITY.md) for the older Laravel lines, Composer's security blocks, and the backends covered by tests.

## Install and run a canary

The existing `v0.2.0` tag is available through GitHub VCS. Treat it as a prerelease for rollout purposes and start with an isolated queue. Composer resolves it from the tag.

```bash
composer config repositories.efficient-queues vcs https://github.com/FacuM/laravel-efficient-queues
composer require facum/laravel-efficient-queues:0.2.0
php artisan vendor:publish --tag=efficient-queues-config
php artisan migrate
```

Enqueue one short, repeatable job on the isolated Redis queue `efficient-queues-smoke`. Choose a job that finishes before the backend's `retry_after` or visibility timeout. The one-shot command does not arm the worker's `--timeout` alarm. Then run the canary:

```bash
php artisan queue:cow-work redis --queue=efficient-queues-smoke --workers=1 --once --json
```

Check the startup output and confirm the job completed. Verify that Redis has no ready or reserved copy of the job before increasing capacity. See [Installation](docs/INSTALLATION.md) for telemetry configuration, provider registration and rollback.

Once the canary passes, give each static pool one process-manager entry. This command runs 16 slots under one master:

```bash
php artisan queue:cow-work redis \
    --queue=critical,default \
    --workers=16 \
    --sleep=1 \
    --timeout=90 \
    --tries=3
```

Keep the backend's `retry_after` or visibility timeout above the job timeout. A crash or lost acknowledgement can cause another attempt, so jobs that have side effects need to be idempotent. For Supervisor, systemd and containers, see [Operations](docs/OPERATIONS.md).

If an existing deployment must keep the `queue:work` command name, set `EFFICIENT_QUEUES_REPLACE_WORK=true` and `EFFICIENT_QUEUES_WORKERS`, then rebuild the config cache and restart the workers.

## What runs before and after the fork?

The master preloads the application, clears known connections, and checks for active transactions and unexpected sockets. A worker child resets inherited state before it resolves the queue worker or reserves a job. When the child exits, the master reaps it and starts a replacement. Keep strict mode enabled and use [preloaders and fork sanitizers](docs/FORK-SAFETY.md) for immutable data and application-specific clients.

For queues that need different slot counts, configure `pools.resolver` with a [dynamic pool resolver](docs/OPERATIONS.md#dynamic-pools). The observer reads the topology after the fork. Reducing capacity retires surplus slots and lets active attempts finish.

## Dashboard

After migrating the telemetry database, visit `/efficient-queues` for worker PIDs, job attempts, queue depth, and memory samples. Outside `local` and `testing`, define the `viewEfficientQueues` gate and protect the route with your application's authentication middleware. See [Dashboard and Telemetry](docs/DASHBOARD.md) for setup and retention.

## Memory results

The recorded `v0.1.0` benchmark used Laravel 12 and Redis, a read-heavy workload with 64 queues, and a 64 MiB immutable graph. Each number is the median of five runs with 15 steady-state samples per run.

| Workers | Standard Laravel PSS | Efficient Queues PSS | Reduction |
| ---: | ---: | ---: | ---: |
| 32 | 3,076.3 MiB | 225.7 MiB | 92.66% |
| 64 | 6,133.6 MiB | 346.3 MiB | 94.35% |

Efficient Queues totals include the master and observer. Compare aggregate PSS for your workload. Tiny jobs can spend a larger share of their time forking, and writes to shared pages reduce memory savings. See the [benchmark procedure and raw results](docs/BENCHMARKS.md).

## Guides

- [Architecture](docs/ARCHITECTURE.md)
- [Testing](docs/TESTING.md) and [fault-injection results](docs/FAULT-INJECTION-VALIDATION.md)
- [Prior art](docs/RESEARCH.md)
- [Security policy](SECURITY.md)
