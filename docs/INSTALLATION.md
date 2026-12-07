# Installation and migration

## Check the worker runtime

Choose a patched Laravel 12 or 13 release and a compatible PHP version. See [Compatibility](COMPATIBILITY.md) for the tested combinations. Run these checks in the CLI image or on the host that will run the master:

```bash
php -r 'foreach (["pcntl_fork", "pcntl_waitpid", "pcntl_async_signals", "pcntl_signal_get_handler", "pcntl_sigprocmask", "posix_kill", "stream_socket_pair"] as $name) { printf("%-24s %s\n", $name, function_exists($name) ? "yes" : "NO"); }'
test -r /proc/self/smaps_rollup && echo "Precise PSS available"
```

On images that omit PCNTL, enable it before starting workers. Use Linux with `/proc` for the socket audit.

## Install the tagged package

GitHub VCS is the distribution channel. The latest existing tag is `v0.2.0`.

```bash
composer config repositories.efficient-queues vcs https://github.com/FacuM/laravel-efficient-queues
composer require facum/laravel-efficient-queues:^0.2
php artisan vendor:publish --tag=efficient-queues-config
```

Laravel package discovery registers the provider. If discovery is disabled, register `FacuM\EfficientQueues\EfficientQueuesServiceProvider::class` in your application.

## Migrate telemetry storage

Laravel discovers the package's migrations by default. To manage copies in your app, run `php artisan vendor:publish --tag=efficient-queues-migrations`. Keep one authoritative copy of each migration and review any local changes before replacing it.

The observer uses the default database unless you set `telemetry.connection`. A dedicated connection can reduce contention with a database-backed queue. Run `php artisan migrate` for the default connection, or `php artisan migrate --database=telemetry` if the connection is named `telemetry`. Keep `telemetry.table_prefix` consistent across migration and runtime. For MongoDB telemetry, create equivalent collections and indexes through the connector and initialize the client after the fork.

Configure authentication and the `viewEfficientQueues` gate before exposing the dashboard. See [dashboard access and storage](DASHBOARD.md).

## Run a canary

Put a representative job on an isolated Redis queue and run one slot with strict fork safety enabled:

```bash
php artisan queue:cow-work redis --queue=efficient-queues-smoke --workers=1 --once --json
```

Confirm the job was processed and acknowledged. If the seal rejects a socket, find the eager connection and initialize it after the fork or add a sanitizer. See [Fork Safety](FORK-SAFETY.md) for examples. Before moving a production queue, check success, exceptions, release, retries, timeouts, and graceful drain. Compare CPU, throughput and aggregate PSS/USS with the existing worker.

Set the process manager to one master per static pool and give that master the desired worker count. For example, replacing 16 separately supervised workers with `--workers=16` requires setting `numprocs=1`. For a [dynamic pool resolver](OPERATIONS.md#dynamic-pools), omit `--queue` and `--workers`.

## Upgrade or roll back

Keep the previous deployment and Composer lockfile, and back up the telemetry database before changing its schema. Apply pending migrations on the same telemetry connection. Drain the running masters, start the new workers, and verify the reported version and a successful attempt before increasing capacity.

An upgrade from 0.1 adds pool columns. A stock 0.2 schema already contains those columns. Keep that schema when rolling the package back to 0.2. A schema rollback to the 0.1 shape removes pool metadata, so use the verified pool migration and keep a backup. If your app published the 0.2 pool migration, Laravel can use that copy during rollback. Its original `down()` drops `pool_name` while an index still references it, which fails on SQLite. Publishing again without `--force` leaves the old file in place. Before rolling back the schema from a newer package build, compare the app copy with the installed package's corrected migration:

```bash
migration=2026_08_13_000000_add_pool_fields_to_efficient_queue_telemetry_tables.php
diff -u "database/migrations/$migration" \
    "vendor/facum/laravel-efficient-queues/database/migrations/$migration"
```

Apply the index-drop correction to the app copy while keeping any local changes. Rehearse the rollback on a database backup. Avoid force-publishing all migrations.

## Command mapping

| Native option | COW behavior |
| --- | --- |
| `connection`, `--queue` | Passed to installed Laravel worker in the child. |
| `--once` | One slot. Exits after one attempt or an empty check. |
| `--stop-when-empty` | Every logical slot must observe empty. |
| `--stop-when-empty-for` | Tracks the empty interval across all slots. |
| `--backoff`, `--delay` | Reflected into installed `WorkerOptions`. |
| `--max-jobs`, `--max-time` | Global across the master. |
| `--memory`, `--timeout`, `--tries`, `--force` | Native per-child values. |
| `--sleep`, `--rest` | Native empty sleep and master-side replacement delay. |
| `--workers` | New internal concurrency. |
| `--json` | New newline-delimited events. |

Deprecated `--daemon` is accepted and has no additional effect.
