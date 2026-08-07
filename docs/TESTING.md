# Testing

## Docker-first setup

```bash
make install
make test
make test-unit
make test-integration
```

The host does not need PHP. `docker/Dockerfile.test` supplies PHP 8.4 and `pcntl`.

## Coverage

Unit tests cover IPC, Linux memory parsing/group sampling, credential redaction, reflected worker options, and PHP 7.1 syntax.

Integration tests cover provider/routes, dashboard authorization, real distinct child PIDs, global max jobs, release/retry in a fresh child, failure, timeout, graceful `SIGTERM`, strict socket/transaction rejection, telemetry, redaction, API, and pruning. Process tests use actual Linux forks, not mocked PCNTL calls.

## Endpoint compatibility

Laravel 5.5 on PHP 7.1:

```bash
docker build --build-arg PHP_VERSION=7.1 -f docker/Dockerfile.compatibility -t efficient-queues-php71 .
docker run --rm -v "$PWD":/workspace/package -w /workspace/package \
    efficient-queues-php71 tests/compatibility-run.sh '3.5.*' '^6.5'
```

Laravel 8 on PHP 7.4:

```bash
docker build --build-arg PHP_VERSION=7.4 -f docker/Dockerfile.compatibility -t efficient-queues-php74 .
docker run --rm -v "$PWD":/workspace/package -w /workspace/package \
    efficient-queues-php74 tests/compatibility-run.sh '6.*' '^9.6'
```

The script uses an isolated temporary Composer project. GitHub Actions covers every Laravel major/line from 5.5 through 13.

## Manual process checks

```bash
php artisan queue:cow-work redis --queue=smoke --workers=4 --json
ps -eo pid,ppid,pgid,stat,cmd | grep efficient-queue
kill -USR2 MASTER_PID
kill -CONT MASTER_PID
kill -TERM MASTER_PID
```

Expect one master, observer, and four slots; a bounded drain; and no surviving children. Dispatch jobs that record `getmypid()` to confirm attempt isolation.

## Connector checklist

1. Seal in strict mode.
2. Enqueue at least twice slot count.
3. Exercise success, release, exception, failure, timeout.
4. Verify backend acknowledgement/retry state.
5. Kill one child, then kill a master during work.
6. Observe visibility-timeout recovery and connection counts.
7. Verify `queue:restart` through production cache.

Use dedicated accounts/namespaces for external systems.

## Process changes

Any slot, reaping, signal, limit, IPC, or child-execution change requires a real fork test with bounded cleanup. Prefer observable process/event conditions over timing-only assertions.
