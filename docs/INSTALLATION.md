# Installation and migration

## Check the worker runtime

Choose a patched Laravel 12 or 13 release and a compatible PHP version. See [Compatibility](COMPATIBILITY.md) for the tested combinations. Run these checks in the CLI image or on the host that will run the master:

```bash
php -r '
$required = [
    "pcntl_fork", "pcntl_waitpid", "pcntl_get_last_error",
    "pcntl_wifexited", "pcntl_wexitstatus", "pcntl_wifsignaled", "pcntl_wtermsig",
    "pcntl_signal", "pcntl_signal_get_handler", "pcntl_sigprocmask",
    "pcntl_async_signals", "pcntl_alarm",
    "posix_getpid", "posix_getppid", "posix_kill", "stream_socket_pair",
];
$missing = array_filter($required, function ($name) { return !function_exists($name); });
foreach ($missing as $name) {
    fwrite(STDERR, "Missing PHP function: " . $name . PHP_EOL);
}
exit(empty($missing) ? 0 : 1);' && {
    if test -r /proc/self/smaps_rollup; then
        echo "Precise PSS available"
    fi
}
```

On images that omit PCNTL, enable it before starting workers. Use Linux with `/proc` for the socket audit.

## Install the tagged package

GitHub VCS is the distribution channel. The latest existing tag is `v0.2.0`.

```bash
composer config repositories.efficient-queues vcs https://github.com/FacuM/laravel-efficient-queues
composer require facum/laravel-efficient-queues:0.2.0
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

In the isolated application's configuration, leave `pools.resolver` unset. Put one representative job on the isolated Redis queue and run one slot. Use a repeatable job that can finish before the backend can make it visible again through `retry_after` or its visibility timeout. Laravel's one-shot path does not arm the worker's `--timeout` alarm.

```bash
php artisan queue:cow-work redis --queue=efficient-queues-smoke --workers=1 --once --json
```

### Dynamic pools

Configure the isolated application's resolver to return one pool with `name` set to `smoke`, `connection` to `redis`, `queue` to `efficient-queues-smoke`, and `workers` to `1`. Put the representative job on that queue and start the master in the foreground:

```bash
php artisan queue:cow-work --json
```

Wait for `pool_topology_updated` to list your pool with one desired slot. Confirm the job succeeded and was acknowledged, then send the foreground master `SIGINT` with Ctrl+C and check for `master_stopped`. The resolver supplies the connection, queue and slot count. Dynamic mode rejects `--once` and the empty-queue stop flags.

In either mode, confirm the queue has no ready or reserved copy of the completed job. If the seal rejects a socket, find the eager connection and initialize it after the fork or add a sanitizer. See [Fork Safety](FORK-SAFETY.md) for examples. Before moving a production queue, check success, exceptions, release, retries, timeouts, and graceful drain. Compare CPU, throughput and aggregate PSS/USS with the existing worker.

Set the process manager to one master per static pool and give that master the desired worker count. For example, replacing 16 separately supervised workers with `--workers=16` requires setting `numprocs=1`. For a [dynamic pool resolver](OPERATIONS.md#dynamic-pools), omit `--queue` and `--workers`.

## Upgrade or roll back

Keep the previous deployment and Composer lockfile, and back up the telemetry database before changing its schema. Apply pending migrations on the same telemetry connection using the migration path above for a dedicated database. Follow the [deployment sequence](OPERATIONS.md#deploys), then verify the replacement master and a successful attempt before increasing capacity.

An upgrade from 0.1 adds pool columns. A stock 0.2 schema already contains those columns. Keep the schema when rolling back only the package to 0.2, or when any running observer still writes pool fields.

If you upgrade from 0.1 and maintain published migrations in a dedicated directory, copy `2026_08_13_000000_add_pool_fields_to_efficient_queue_telemetry_tables.php` from the installed package's `database/migrations` directory into the directory your deployment migrates, such as `database/migrations/telemetry`. Keep the filename and preserve any local changes in the published copies. If the new file already exists there, review and reconcile it before running migrations on the telemetry connection.

### Rehearse a SQLite schema rollback

A schema rollback to the 0.1 shape removes the saved pool assignments, worker connection and queue metadata, and master topology. Reapplying the migration restores the columns with empty values. Keep a backup if you need the old values. Stop every master and observer writing to the database before the schema downgrade. Resume writers only with a build that supports the downgraded schema, or after restoring the schema they expect.

The original `v0.2.0` migration fails on SQLite when it drops `pool_name` while its indexes still reference that column. This applies to the vendor file and any unchanged published copy. Run the rehearsal in a disposable copy of the application against a database backup. Use the [corrected migration at commit `6cc7364`](https://github.com/FacuM/laravel-efficient-queues/blob/6cc73642da901d939802980e5b1bd55f911b820f/database/migrations/2026_08_13_000000_add_pool_fields_to_efficient_queue_telemetry_tables.php), which drops the indexes on `job_runs`, `queue_depths`, and `workers` before dropping their pool columns.

Save the corrected file in a scratch directory such as `database/rollback` under its original filename. If you use published copies, compare that file with the copy in the directory your deployment actually migrates:

```bash
migration=2026_08_13_000000_add_pool_fields_to_efficient_queue_telemetry_tables.php
published_dir=database/migrations/telemetry
diff -u "$published_dir/$migration" \
    "database/rollback/$migration"
```

Use the corrected published file with any local changes preserved. For a vendor-only installation, use the scratch copy from the linked commit. Keep the original filename so Laravel can find the migration's record. Point Artisan directly at the corrected file and leave the tagged vendor files untouched:

```bash
migration=2026_08_13_000000_add_pool_fields_to_efficient_queue_telemetry_tables.php
rollback_file="database/rollback/$migration"
php artisan migrate:status --path="$rollback_file"
# Run only after confirming this is the most recently applied migration.
php artisan migrate:rollback --step=1 --path="$rollback_file"
```

Use the actual published file for `rollback_file` if your app manages the migration. Add `--database=telemetry` to both commands when that connection holds the schema and migration records. Check the latest entry in that connection's migration history before running the single-step rollback. If another migration was applied later, plan that rollback order separately. After the rehearsal, confirm the pool columns are gone and the remaining telemetry rows are intact before repeating the procedure in a deployment.

In a non-interactive production deployment, Laravel requires `--force` on `migrate:rollback`. Add it after verifying the backup, the target connection, and that the pool migration is the latest applied migration on that connection.

### Keep migrations scoped after returning to v0.1.0

On Laravel 12 and 13, the `v0.1.0` service provider always registers the package's vendor migration directory, even with `telemetry.load_migrations=false`. That tag ships `2026_01_01_000000_create_efficient_queue_telemetry_tables.php`, which uses the connection selected by Artisan.

If you restored `v0.1.0` after the scoped pool-fields rollback and keep telemetry on a separate connection, run application migrations from app-only paths. For example, if the app's migrations are directly in `database/migrations` and your telemetry copies are in the separate subdirectory `database/migrations/telemetry`, use:

```bash
php artisan migrate --database=sqlite --path=database/migrations
```

Use your app's actual connection name and pass each app-only path explicitly. Move any published telemetry migration out of those paths first. If you need to migrate the dedicated telemetry connection, point `--path` at its dedicated directory or at the exact vendor migration file. Keep its original filename so Laravel can match the migration history.

Avoid an unscoped `php artisan migrate` on this tag because it can create telemetry tables in the application database. Avoid `php artisan migrate --database=telemetry` without `--path` because it can apply app migrations to the telemetry database. After the scoped pool-fields rollback, an additional unscoped `migrate:rollback --database=telemetry --step=1` can drop the base telemetry tables. Keep those tables and their migration history when reverting the package.

## Command mapping

| Native option | COW behavior |
| --- | --- |
| `connection`, `--queue` | Passed to installed Laravel worker in the child. |
| `--once` | One slot. The reviewed build reports `once_completed` after one attempt or a successful empty check, and `once_skipped` if maintenance, a pause, or a custom callback skips the read. Use `--force` to run in maintenance. The `v0.2.0` one-shot path lacks that maintenance guard. |
| `--stop-when-empty` | Every logical slot must observe empty. |
| `--stop-when-empty-for` | Tracks the empty interval across all slots. |
| `--backoff`, `--delay` | Reflected into installed `WorkerOptions`. |
| `--max-jobs`, `--max-time` | Global across the master. On `v0.2.0`, omit `--max-jobs` for dynamic pools or upgrade before using it. The reviewed build [rotates reservation capacity and paces empty retries](OPERATIONS.md#dynamic-pools). |
| `--memory`, `--timeout`, `--tries`, `--force` | Native per-child values. The `--once` path does not arm the `--timeout` alarm. |
| `--sleep` | Native empty-queue sleep. While the timed empty interval is open, once every slot confirms empty the master schedules the next probes using `--sleep` with a 100 ms minimum. |
| `--rest` | Master-side slot replacement delay. The timed reprobe schedule above overrides this delay. A slot whose earlier probe expires at the deadline can still wait for its normal replacement delay. |
| `--workers` | New internal concurrency. |
| `--json` | New newline-delimited events. |

Deprecated `--daemon` is accepted and has no additional effect.

In `v0.2.0`, a one-shot run reports `once_completed` when its worker exits, even if a custom callback returned `null` without reading. A run with `--stop-when-empty` can report `queue_empty` in the same situation while jobs are still queued. Check the backend before treating either exit reason as confirmation that the queue was drained.

The tag requires `--stop-when-empty` to enable the master's empty-queue check. Passing both empty flags can still exit early. On runtimes with the native `stopWhenEmptyFor` worker option, including Laravel 13.45.0, the tag leaves timing to Laravel. Laravel can stop a child after one empty read because `--stop-when-empty` is also set. The master can then report `queue_empty` as soon as it accepts the empty result from each slot, before the requested interval passes. Use the reviewed build if you need the master to enforce an empty interval across all slots.

In the reviewed build, a custom Laravel pop callback must use the supplied `$pop` function to confirm that every requested queue is empty. The callback can inspect the application queue manager and its original driver. If it returns `null` after a direct driver read or without reading, the result stays unconfirmed. With `--once`, the master exits with `once_skipped`. With `--stop-when-empty` or `--stop-when-empty-for`, it warns once (`unconfirmed_custom_pop` in JSON output) and waits at least one second before retrying that slot. A longer `--rest` still applies. The worker can still process jobs returned by the callback. Use `--max-time` to limit how long the master keeps probing before it starts a graceful shutdown.
