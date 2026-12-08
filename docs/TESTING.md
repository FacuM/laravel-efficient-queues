# Testing

## Docker-first setup

```bash
make install
make test
make test-unit
make test-integration
```

The host does not need PHP. `docker/Dockerfile.test` supplies PHP 8.4 and `pcntl`. The Make targets use Docker's `--init` so descendants orphaned by an intentional master `SIGKILL` are collected by a real PID 1.

## Coverage

Unit tests cover IPC, Linux memory parsing/group sampling, credential redaction, reflected worker options, and PHP 7.1 syntax.

Integration tests cover provider and route registration, local dashboard access, distinct child PIDs, global max jobs, release/retry in a fresh child, failure, timeout, repeated worker and observer kills, master death, connection-loss backoff, PHP memory exhaustion, graceful `SIGTERM`, strict socket/transaction rejection, telemetry, redaction, API, and pruning. Process tests use actual Linux forks, signals, `/proc`, and `waitpid()`, not mocked PCNTL calls.

## Laravel compatibility checks

Push and pull request CI runs smoke tests on Laravel 12 and 13 and keeps the historical Laravel 5.5–8 jobs. Run **Historical compatibility (Laravel 9–11)** manually from GitHub Actions to rerun those three historical jobs. Composer can fail before PHPUnit starts. See [Compatibility](COMPATIBILITY.md) for the tested versions and the current dependency blocker.

## Fault-injection matrix

For worker-only OOM isolation and the separate supervised master-loss case, see the [fault harness requirements and selectors](FAULT-INJECTION-VALIDATION.md).

Run the Docker/Redis comparison against official Laravel workers:

```bash
make fault-test
```

It exercises repeated worker death, observer death, job-local `SIGKILL`, PHP OOM, complete broker-network loss, Redis `SIGKILL` during a reserved job, graceful shutdown, and a real cgroup v2 OOM kill. It asserts PID replacement, reaping, zombie absence, pool topology, exact attempt/completion counts, and queue drain for both implementations.

GitHub Actions runs the complete matrix and uploads the raw fault evidence for every run, including failures.

Use `FAULT_SCENARIOS` for a focused run:

```bash
FAULT_SCENARIOS=cow-kernel-oom,official-kernel-oom ./tests/faults/run.sh
```

See [Fault-Injection and Process-Consistency Validation](FAULT-INJECTION-VALIDATION.md) for the exact procedure, final results, raw artifact paths, and interpretation limits.

## Endpoint compatibility

Laravel 5.5 on PHP 7.1:

```bash
docker build --build-arg PHP_VERSION=7.1 -f docker/Dockerfile.compatibility -t efficient-queues-php71 .
docker run --rm --init -v "$PWD":/workspace/package -w /workspace/package \
    efficient-queues-php71 tests/compatibility-run.sh '3.5.*' '^6.5'
```

Laravel 8 on PHP 7.4:

```bash
docker build --build-arg PHP_VERSION=7.4 -f docker/Dockerfile.compatibility -t efficient-queues-php74 .
docker run --rm --init -v "$PWD":/workspace/package -w /workspace/package \
    efficient-queues-php74 tests/compatibility-run.sh '6.*' '^9.6'
```

The script uses an isolated temporary Composer project. In addition to command and option compatibility, it runs a real-fork lost-connection test and verifies bounded respawns through `max-time`. Check [Compatibility](COMPATIBILITY.md) for the active and historical combinations, including jobs blocked at dependency resolution.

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
