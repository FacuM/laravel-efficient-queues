# Laravel Efficient Queues

[![Tests](https://github.com/FacuM/laravel-efficient-queues/actions/workflows/tests.yml/badge.svg)](https://github.com/FacuM/laravel-efficient-queues/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.1%20%E2%80%93%208.4-777bb4.svg)](docs/COMPATIBILITY.md)
[![Laravel](https://img.shields.io/badge/Laravel-5.5%20%E2%80%93%2013-ff2d20.svg)](docs/COMPATIBILITY.md)

A Linux-only, copy-on-write, fork-per-job replacement for Laravel's `queue:work` command.

Efficient Queues boots Laravel once, seals that process as a connection-free zygote, and forks one disposable child for each job attempt. Children share the parent's immutable pages until they write to them, so a large fleet does not pay the full framework memory cost once per worker. A separate observer child records telemetry and powers the included dashboard without allowing the zygote to connect to a database or broker.

> **Release status:** `v0.2.0` is a prerelease. Use it first on an isolated worker pool, keep strict fork safety enabled, and validate your own jobs and extensions under load.

## Why this exists

The official deployment pattern starts one fully booted PHP process per concurrent worker. At high concurrency, most processes contain nearly identical framework, configuration, container, class metadata, and application data. Efficient Queues changes the topology:

```text
Official queue:work                 Efficient Queues

Laravel boot ─ worker 1             Laravel boot ─ sealed zygote
Laravel boot ─ worker 2                          ├─ observer
Laravel boot ─ worker 3                          ├─ one-job child 1
Laravel boot ─ worker 4                          ├─ one-job child 2
      ...                                      ...
Laravel boot ─ worker N                          └─ one-job child N
```

Every job still gets process isolation. Each child begins as a copy-on-write view of one already booted application instead of booting another independent application.

## Highlights

- Uses Laravel's installed `queue.worker`, job events, retry rules, timeout machinery, and queue connectors.
- Runs exactly one job attempt in each disposable child process.
- Keeps job reservation and all external connections out of the parent process.
- Supports native `queue:work` options plus `--workers` and newline-delimited `--json` events.
- Supports observer-resolved dynamic queue pools without allowing the master to open application connections.
- Handles signals, `queue:restart`, max jobs, max time, and empty-queue shutdown.
- Reaps and replaces crashed workers/observers and backs off boundedly on queue connection loss.
- Classifies processed, released, failed, timed-out, crashed, and fatal attempts.
- Records masters, slots, attempts, queue depth, and Linux PSS/USS memory samples.
- Includes a dependency-free dashboard with configurable authorization.
- Supports relational telemetry and MongoDB-backed telemetry through a Laravel database connection.
- Keeps production syntax compatible with PHP 7.1 and tests Laravel 5.5 through 13.
- Ships an auditable Docker benchmark against official workers.

## Requirements

- Linux or another Unix-like operating system with real `fork()` semantics
- PHP CLI 7.1 or newer
- `ext-pcntl`, `ext-posix`, and `ext-json`
- Laravel 5.5 or newer
- `/proc` mounted for precise PSS/USS telemetry and strict open-socket auditing

Windows is not supported. macOS can run the worker, but precise PSS measurement and `/proc` socket auditing are unavailable; Linux is the production target.

## Installation

```bash
composer config repositories.efficient-queues vcs https://github.com/FacuM/laravel-efficient-queues
composer require facum/laravel-efficient-queues:^0.2
php artisan vendor:publish --tag=efficient-queues-config
php artisan vendor:publish --tag=efficient-queues-migrations
php artisan migrate
```

The VCS repository declaration is required while the package is distributed through GitHub Releases rather than Packagist.

Laravel package discovery registers the provider. Without discovery, add `FacuM\EfficientQueues\EfficientQueuesServiceProvider::class` to `config/app.php`.

Start a pool:

```bash
php artisan queue:cow-work redis \
    --queue=critical,default \
    --workers=16 \
    --sleep=1 \
    --timeout=90 \
    --tries=3
```

The safest drop-in migration changes only the process-manager command:

```diff
- php artisan queue:work redis --queue=critical,default --sleep=1 --timeout=90 --tries=3
+ php artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3
```

One COW master owns all 16 slots, so configure one external process rather than 16 copies. See [Installation](docs/INSTALLATION.md) and [Operations](docs/OPERATIONS.md).

### Literal `queue:work` replacement

An opt-in alias exists where the command name cannot change:

```dotenv
EFFICIENT_QUEUES_REPLACE_WORK=true
EFFICIENT_QUEUES_WORKERS=16
```

Clear cached configuration before restarting. The explicit `queue:cow-work` name remains recommended because it is visible in deployment configuration and avoids command collisions.

## How one attempt runs

1. Laravel and configured immutable data load once.
2. `ZygotePreparing` is dispatched and custom preloaders run.
3. Resolved database, Redis, and queue connections are disconnected and purged.
4. Active transactions, resolved MongoDB connections, and unexpected sockets fail the strict seal.
5. The parent records its PSS/USS baseline and dispatches `ZygoteSealed`.
6. The parent forks an observer and the configured worker slots.
7. Each worker child resets inherited state and only then resolves Laravel's queue worker.
8. The child reserves and executes one attempt through Laravel's native worker.
9. Bounded Unix-socket IPC returns lifecycle events to the parent and observer.
10. The child exits; the parent reaps it and forks a fresh replacement.

The parent never reserves a job because reservation would require a broker connection and inherited acknowledgement state. See [Architecture](docs/ARCHITECTURE.md).

## Preloading application data

Savings come from memory loaded before the seal and kept read-only afterward. Implement `Preloader` for application-specific immutable graphs:

```php
<?php

namespace App\Queue;

use FacuM\EfficientQueues\Contracts\Preloader;

class RoutingTablePreloader implements Preloader
{
    public function preload($application)
    {
        $application->make(RoutingTable::class)->warm();
    }
}
```

Register it in `config/efficient-queues.php`:

```php
'preload' => array(
    'classes' => array(),
    'files' => array(),
    'preloaders' => array(App\Queue\RoutingTablePreloader::class),
),
```

A preloader builds memory. It must not open database, Redis, HTTP, SQS, Beanstalkd, MongoDB, or remote log connections.

## Dynamic queue pools

Applications that need isolated, live capacity per queue can implement `PoolTopologyResolver`. The resolver is constructed and called only in the observer after `fork()`, so it may safely query application storage:

```php
class ApplicationPoolResolver implements \FacuM\EfficientQueues\Contracts\PoolTopologyResolver
{
    public function resolve()
    {
        return array(
            array('name' => 'critical', 'connection' => 'redis', 'queue' => 'critical', 'workers' => 4),
            array('name' => 'default', 'connection' => 'redis', 'queue' => 'default', 'workers' => 2),
        );
    }
}
```

Configure `pools.resolver` and `pools.refresh_seconds`, then start one master without `--workers`. A pool update is atomic. Increasing a count creates slots; decreasing it stops idle children and lets active attempts finish before retiring them. The last valid topology survives resolver or observer failure.

Dynamic pools reject `--once` and `--stop-when-empty*`. Other worker options remain global and are inherited by every pool.

## Fork sanitizers

Libraries with process-local state can implement `ForkSanitizer`:

```php
class ClientRegistrySanitizer implements \FacuM\EfficientQueues\Contracts\ForkSanitizer
{
    public function beforeFork($application)
    {
        $application->forgetInstance(ClientRegistry::class);
    }

    public function afterFork($application, $role)
    {
        $application->forgetInstance(ClientRegistry::class);
    }
}
```

Register it under `fork_safety.sanitizers`. Read [Fork Safety](docs/FORK-SAFETY.md) before integrating native extensions or long-lived clients.

## Dashboard

After migrations, visit `/efficient-queues`. It shows masters, slot generations/PIDs, attempts, redacted errors, queue depth, and aggregate PSS/USS history.

Local and testing environments are allowed automatically. Elsewhere, define the `viewEfficientQueues` gate:

```php
Gate::define('viewEfficientQueues', function ($user) {
    return $user !== null && $user->isQueueOperator();
});
```

Payloads and stack traces are not stored. See [Dashboard and Telemetry](docs/DASHBOARD.md).

## Queue drivers

The child resolves the installed Laravel connector after fork, so execution is not tied to one broker.

| Driver | Path | Notes |
| --- | --- | --- |
| Redis | Native Laravel connector | Used by the reproducible benchmark. |
| Database | Native Laravel connector | Real fork tests use SQLite; use MySQL/PostgreSQL for concurrent production claims. |
| SQS | Native Laravel connector | Queue depth is approximate; align visibility and job timeouts. |
| Beanstalkd | Application's Laravel connector | Requires the connector package already used by the application. |
| MongoDB | Third-party Laravel queue connector | Construct clients after fork; strict mode rejects a resolved MongoDB connection in the zygote. |

SQS, Beanstalkd, and MongoDB are intended through Laravel's interfaces but are not continuously integration-tested in `v0.1.0`. Canary every production connector. SQLite is not suitable for parallel production claiming.

## Benchmarks

The repository includes a clean Laravel 12 fixture, Redis topology, launch scripts, PSS sampler, raw CSV, analyzer, and environment metadata. It compares `N` official worker processes with one COW master containing `N` slots, including master and observer overhead.

Both sides load the same deterministic 64 MiB fixture and poll 64 queues. Workloads cover idle, read-mostly, and deliberate 8 MiB-per-child writes.

The checked-in `v0.1.0` acceptance run used the read workload, 64 queues, 15 steady-state samples per run, and five independent runs:

| Workers | Official PSS | COW PSS | PSS saved |
| ---: | ---: | ---: | ---: |
| 32 | 3,076.3 MiB | 225.7 MiB | 92.66% |
| 64 | 6,133.6 MiB | 346.3 MiB | 94.35% |

The COW figures include the master and observer. Raw samples, USS/RSS values, metadata, and the analyzer are committed under `benchmarks/`; these synthetic results are evidence for this fixture, not a promise for every application.

```bash
make benchmark-quick
make benchmark
```

PSS is primary because it apportions shared pages; summed RSS counts the same page repeatedly. See [Benchmarks](docs/BENCHMARKS.md).

## Process management

Use one external process per pool:

```ini
[program:efficient-queues]
command=php /var/www/artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3
directory=/var/www
numprocs=1
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=120
stdout_logfile=/dev/stdout
stderr_logfile=/dev/stderr
```

`queue:restart` is supported. Deploys should allow at least the longest job timeout plus shutdown grace.

## Important configuration

| Key | Default | Purpose |
| --- | ---: | --- |
| `workers` | `1` | Concurrent one-job slots. |
| `fork_safety.strict` | `true` | Reject unsafe inherited state. |
| `fork_safety.maximum_parent_private_delta_mb` | `64` | Drain a parent that dirties too much memory. |
| `pools.resolver` | `null` | Observer-only dynamic pool topology resolver. |
| `pools.refresh_seconds` | `5` | Dynamic topology refresh interval. |
| `process.shutdown_grace_seconds` | `90` | Delay before remaining children receive `SIGKILL`; `0` drains without forced termination. |
| `process.connection_failure_backoff_seconds` | `1` | First per-slot delay after queue connection loss. |
| `process.connection_failure_backoff_max_seconds` | `30` | Maximum exponential reconnect delay. |
| `telemetry.enabled` | `true` | Persist observer events. |
| `telemetry.connection` | default DB | Observer/dashboard storage connection. |
| `telemetry.retention_days` | `7` | History retention. |
| `dashboard.path` | `efficient-queues` | Dashboard URL prefix. |

## Tradeoffs

- `fork()` is unavailable on Windows and restricted on some managed platforms.
- Forking each attempt adds CPU and latency; tiny jobs may have greater throughput in a long-lived worker.
- Copy-on-write helps only while pages remain shared. Large writes correctly create private memory.
- Connections, locks, random state, and extension globals require deliberate fork hygiene.
- Code updates require replacing the zygote.
- A parent crash can interrupt all its children; visibility timeouts and idempotency still matter.

This package optimizes memory and isolation. It does not turn at-least-once queues into exactly-once systems.

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Fork safety](docs/FORK-SAFETY.md)
- [Dashboard and telemetry](docs/DASHBOARD.md)
- [Operations](docs/OPERATIONS.md)
- [Compatibility](docs/COMPATIBILITY.md)
- [Testing](docs/TESTING.md)
- [Fault-injection and process-consistency validation](docs/FAULT-INJECTION-VALIDATION.md)
- [Benchmarks](docs/BENCHMARKS.md)
- [Prior art and GitHub survey](docs/RESEARCH.md)
- [Security policy](SECURITY.md)

## License

Laravel Efficient Queues is open-sourced under the [MIT License](LICENSE).
