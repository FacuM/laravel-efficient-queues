# Installation and migration

## Check the worker runtime

Choose a patched Laravel 12 or 13 release and a compatible PHP version. See [Compatibility](COMPATIBILITY.md) for the tested combinations. Run these checks in the CLI image or on the host that will run the master:

```bash
php -r '
$required = [
    "pcntl_fork", "pcntl_waitpid", "pcntl_signal", "pcntl_signal_get_handler",
    "pcntl_sigprocmask", "pcntl_async_signals", "posix_getpid", "posix_kill",
    "stream_socket_pair",
];
$missing = array_filter($required, function ($name) { return !function_exists($name); });
foreach ($missing as $name) {
    fwrite(STDERR, "Missing PHP function: " . $name . PHP_EOL);
}
exit(empty($missing) ? 0 : 1);'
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

When telemetry uses the default database, Laravel discovers the package migrations and runs them with `php artisan migrate`.

For a dedicated SQL database, define a Laravel connection named `telemetry`, set `telemetry.connection` to `telemetry`, and set `telemetry.load_migrations` to `false` so the default application migration run skips the vendor migrations. Run this command from the application root:

```bash
php artisan migrate --database=telemetry \
    --path=vendor/facum/laravel-efficient-queues/database/migrations
```

The path limits the run to package migrations. Add `--force` for a non-interactive production deployment after reviewing the target and the pending migrations. If you maintain published copies from `php artisan vendor:publish --tag=efficient-queues-migrations`, keep them in a dedicated directory such as `database/migrations/telemetry` for a separate database and use that directory as the path. Preserve their filenames and review local changes before replacing a copy.

Keep `telemetry.table_prefix` consistent across migration and runtime. For MongoDB telemetry, create equivalent collections and indexes through the connector and initialize the client after the fork.

Configure authentication and the `viewEfficientQueues` gate before exposing the dashboard. See [dashboard access and storage](DASHBOARD.md).

## Run a canary

Use a separate staging deployment or local application with its own queue backend, cache, and telemetry. Keep strict fork safety enabled. Use the canary that matches how you run workers.

### Static queue

In the isolated application's configuration, leave `pools.resolver` unset. Put one representative job on the isolated Redis queue and run one slot:

```bash
php artisan queue:cow-work redis --queue=efficient-queues-smoke --workers=1 --once --json
```

### Dynamic pools

Configure the isolated application's resolver to return one pool with `connection` set to `redis`, `queue` to `efficient-queues-smoke`, and `workers` to `1`. Put the representative job on that queue and start the master in the foreground:

```bash
php artisan queue:cow-work --json
```

Wait for `pool_topology_updated` to list your pool with one desired slot. Confirm the job succeeded and was acknowledged, then send the foreground master `SIGINT` with Ctrl+C and check for `master_stopped`. The resolver supplies the connection, queue and slot count. Dynamic mode rejects `--once` and the empty-queue stop flags.

In either mode, confirm the queue has no ready or reserved copy of the completed job. If the seal rejects a socket, find the eager connection and initialize it after the fork or add a sanitizer. See [Fork Safety](FORK-SAFETY.md) for examples. Before moving a production queue, check success, exceptions, release, retries, timeouts, and graceful drain. Compare CPU, throughput and aggregate PSS/USS with the existing worker.

Set the process manager to one master per static pool and give that master the desired worker count. For example, replacing 16 separately supervised workers with `--workers=16` requires setting `numprocs=1`. For a [dynamic pool resolver](OPERATIONS.md#dynamic-pools), omit `--queue` and `--workers`.

## Upgrade or roll back

Keep the previous deployment and Composer lockfile, and back up the telemetry database before changing its schema. Apply pending migrations on the same telemetry connection using the migration path above for a dedicated database. Follow the [deployment sequence](OPERATIONS.md#deploys), then verify the replacement master and a successful attempt before increasing capacity.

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
