# Installation and Migration

## 1. Confirm the runtime

Run checks in the same CLI image or host as the worker:

```bash
php -r 'foreach (["pcntl_fork", "pcntl_waitpid", "pcntl_async_signals", "posix_kill", "stream_socket_pair"] as $function) { printf("%-24s %s\n", $function, function_exists($function) ? "yes" : "NO"); }'
test -r /proc/self/smaps_rollup && echo "Precise PSS available"
```

The command needs CLI PHP. Alpine and Debian images often require explicitly enabling `pcntl`.

## 2. Install and publish

```bash
composer config repositories.efficient-queues vcs https://github.com/FacuM/laravel-efficient-queues
composer require facum/laravel-efficient-queues:^0.2
php artisan vendor:publish --tag=efficient-queues-config
php artisan vendor:publish --tag=efficient-queues-migrations
```

The repository declaration is required while releases are published on GitHub and the package is not listed on Packagist.

Without package discovery, register `FacuM\EfficientQueues\EfficientQueuesServiceProvider::class`.

## 3. Choose telemetry storage

Telemetry defaults to Laravel's default database. A dedicated connection is preferable for a busy database-backed queue so observer writes do not contend with claims:

```php
'telemetry' => array(
    'enabled' => true,
    'driver' => 'auto',
    'connection' => env('EFFICIENT_QUEUES_TELEMETRY_CONNECTION', 'telemetry'),
),
```

```bash
php artisan migrate --database=telemetry
```

The migration reads `telemetry.table_prefix` at migration time. For MongoDB telemetry, configure a Laravel MongoDB connection and equivalent collections/indexes through that connector. Never resolve its client before the seal.

## 4. Authorize the dashboard

Local/testing access is automatic. In production, add authentication middleware and define the gate:

```php
'dashboard' => array(
    'enabled' => true,
    'path' => 'operations/queues',
    'middleware' => array('web', 'auth'),
),
```

```php
Gate::define('viewEfficientQueues', function ($user) {
    return $user && in_array($user->email, config('operations.queue_operators'), true);
});
```

## 5. Audit application boot

Start an empty staging worker in strict mode:

```bash
php artisan queue:cow-work redis --queue=efficient-queues-smoke --workers=1 --once --json
```

If the seal rejects a socket, identify the eager service provider, make it lazy or add a sanitizer, initialize it after fork, and repeat. Do not silence unknown sockets.

## 6. Add preloaders

Preload data useful to most jobs and mostly read-only: compiled maps, immutable configuration, parsers, template metadata, locale catalogs, and connection-free reference data. Avoid user/request state, mutable caches, clients, locks, transactions, and rare queue-specific data.

Measure with PSS; more preload is not automatically better.

## 7. Change topology

Existing 16-process Supervisor pool:

```ini
command=php /var/www/artisan queue:work redis --queue=critical,default --sleep=1 --timeout=90 --tries=3
numprocs=16
```

Replacement:

```ini
command=php /var/www/artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3
numprocs=1
stopasgroup=true
killasgroup=true
stopwaitsecs=120
```

Keeping both `numprocs=16` and `--workers=16` creates 256 slots and 16 zygotes.

For dynamic pools, configure a `PoolTopologyResolver` under `efficient-queues.pools.resolver` and omit `--queue` and `--workers` from the process-manager command. The observer performs the first resolution after fork; no slots start until it returns a valid topology.

## 8. Canary

Route one low-risk queue or small traffic share to COW. Validate outcomes, retry/timeout behavior, deploy drains, PSS/USS/private dirty, CPU, throughput, broker connections, native extensions, MongoDB/HTTP clients, dashboard authorization, and redaction. Exercise success, release, failure, and timeout.

## 9. Roll out by profile

Read-heavy medium/long jobs benefit most. Keep separate pools for tiny fork-bound jobs, jobs that mutate huge graphs, and native clients without verified sanitizers.

## Command mapping

| Native option | COW behavior |
| --- | --- |
| `connection`, `--queue` | Passed to installed Laravel worker in the child. |
| `--once` | One slot; exits after one attempt or empty check. |
| `--stop-when-empty` | Every logical slot must observe empty. |
| `--stop-when-empty-for` | Native where available; master-emulated otherwise. |
| `--backoff`, `--delay` | Reflected into installed `WorkerOptions`. |
| `--max-jobs`, `--max-time` | Global across the master. |
| `--memory`, `--timeout`, `--tries`, `--force` | Native per-child values. |
| `--sleep`, `--rest` | Native empty sleep; replacement delay. |
| `--workers` | New internal concurrency. |
| `--json` | New newline-delimited events. |

Deprecated `--daemon` is accepted and has no additional effect.
