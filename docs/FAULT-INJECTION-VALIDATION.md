# Fault-Injection and Process-Consistency Validation

## Result

The complete fault-injection run passed on 2026-08-08. The tested Efficient Queues pool recovered its configured concurrency after worker `SIGKILL`, PHP memory exhaustion, a real Linux cgroup OOM kill, observer death, complete broker-network isolation, and a Redis process crash. Every terminated direct child was reaped, every replacement used a new PID, no inspected process tree contained a zombie, and unrelated jobs continued normally.

The official Laravel comparison preserved queue correctness in the job-failure, broker-loss, and OOM cases, but it did not replace a terminated `queue:work` process. A single worker death reduced its three-process pool to two. Complete Redis loss made all three workers exit, and processing resumed only after the harness simulated an external process-manager restart. This is expected: Laravel documents `queue:work` as a worker, not a process supervisor, and instructs production users to run it under a process monitor.

This report records a finite, reproducible fault matrix. It does not claim to prove correctness for every kernel, queue driver, PHP extension, or failure ordering.

## Summary comparison

| Fault | Efficient Queues, initially 3 slots | Three official `queue:work` processes | Queue consistency |
| --- | --- | --- | --- |
| Idle worker receives `SIGKILL`, repeated three times | Reaped each PID and restored 3 slots each time | Reaped the selected PID, remained at 2 workers | No job was involved. |
| Observer receives `SIGKILL` | Reaped and replaced the observer | Not applicable | Job execution remained available. |
| Job kills its own process with `SIGKILL` | Retried in a new PID and restored 3 slots | Retried in another PID, remained at 2 workers | Sentinel completed; queue drained. |
| Job exhausts its PHP `memory_limit` | Fatal error stayed in one child; retry used a new PID; restored 3 slots | Retry used another PID; remained at 2 workers | Sentinel completed; queue drained. |
| Kernel cgroup OOM killer removes the allocating PID | Master, observer, and other workers survived; job retried once; restored 3 slots | Two other workers survived; job retried once; remained at 2 workers | Unrelated delay job and sentinel each ran exactly once; queue drained. |
| Runtime loses every route to Redis | Master stayed alive; bounded exponential respawns; automatic recovery to 3 slots | Workers started without a route exited; service stayed down after the route returned | Official processing resumed after a manual/external restart. |
| Redis receives `SIGKILL` during an attempt | Reaped connection-lost workers and automatically restored 3 slots after Redis returned | All 3 original workers exited; an external replacement restored 3 workers | AOF preserved the reserved job. Its body completed twice because acknowledgement was lost: valid at-least-once delivery. |
| Master receives `SIGKILL` | Workers detect parent change, observer detects IPC EOF, and an init/system reaper collects them | Not applicable | No child reserves another job after detecting parent loss. |
| Graceful master `SIGTERM` | No master, worker, observer, orphan, or zombie remained | Launcher terminated and reaped its workers | Bounded drain completed. |

## Exact environment

The final Docker harness recorded:

```text
UTC timestamp: 2026-08-08T01:03:51Z
Repository revision: fb04e908031b plus the cgroup-startup checks described here
Host kernel: Linux 6.18.33.2-microsoft-standard-WSL2 x86_64
Docker server: 28.5.1
Docker cgroup driver: systemd
Docker cgroup version: 2
PHP: 8.4.24 NTS
Laravel fixture: 12.65.0
Redis: 7.4.10
Predis: 2.4.1
Preloaded deterministic fixture: 64 MiB
Redis retry_after: 10 seconds
OOM container memory and swap limit: 512 MiB
```

The normal package suite used PHP 8.4.24 with Laravel 13.24.0. Separate compatibility runs used Laravel 5.5.50/PHP 7.1.33 and Laravel 8.83.29/PHP 7.4.

The `memory.current` values captured after an OOM are diagnostic only. They are not a memory benchmark and must not be compared as if they were aggregate PSS. Reproducible PSS comparisons remain in [Benchmarks](BENCHMARKS.md).

## Test topology and invariants

The harness is implemented by:

- `tests/faults/docker-compose.yml` for isolated Redis, runtime, and cgroup-limited containers;
- `tests/faults/run.sh` for fault orchestration and assertions;
- `tests/faults/process-inspector.sh` for `/proc` child, state, and process-title inspection;
- `benchmarks/fixture/app/Jobs/FaultInjectionJob.php` for deterministic job faults;
- `benchmarks/scripts/launch-official.sh` for the official comparison.

Both implementations used the same Laravel application, Redis instance, queue, job classes, retry policy, timeout values, and three-way concurrency. The official side ran three independent `php artisan queue:work` processes. Its shell launcher only grouped and reaped those workers; it intentionally did not respawn them, because respawning is the external supervisor's responsibility.

Redis used append-only persistence with `appendfsync always`. The test job had an effective timeout of 8 seconds, the delay job ran for 5 seconds, and Redis `retry_after` was 10 seconds. That ordering is deliberate: the effective job timeout must be shorter than the visibility timeout. An earlier exploratory setting of 3 seconds caused the healthy 5-second delay job to become visible twice; that was invalid test configuration, not a worker consistency defect.

Every scenario checked the applicable invariants:

1. The expected parent stayed alive unless the test intentionally killed it.
2. A dead direct child disappeared from `/proc` after `waitpid()`.
3. No direct child had state `Z` in `/proc/<pid>/status`.
4. Efficient Queues returned to exactly three worker slots and one observer.
5. A failed attempt retried with a different PID.
6. A separate sentinel job still completed.
7. Exact start/finish counts matched the expected at-least-once behavior.
8. Redis had no ready, delayed, or reserved `faults` jobs after recovery.

## Reproduction

### Prerequisites

- Linux with cgroup v2;
- Docker Engine with Compose;
- permission to create networks, stop containers, and enforce memory limits;
- enough host memory for the 512 MiB OOM containers plus Redis and image builds.

Run the full matrix from the repository root:

```bash
make fault-test
```

Run selected scenarios while developing:

```bash
FAULT_SCENARIOS=cow-runtime ./tests/faults/run.sh
FAULT_SCENARIOS=official-network,official-redis-crash ./tests/faults/run.sh
FAULT_SCENARIOS=cow-kernel-oom,official-kernel-oom ./tests/faults/run.sh
```

Supported selectors are `cow-runtime`, `official-external-kill`, `official-sigkill`, `official-php-oom`, `official-network`, `official-redis-crash`, `cow-supervised-loss`, `cow-kernel-oom`, and `official-kernel-oom`.

The two kernel OOM scenarios require rootful Docker with the systemd cgroup v2 driver and root or passwordless sudo on the test host. They stop before allocating memory if that isolation cannot be set up. Each test moves only the allocating worker into a dedicated, limited cgroup before allowing the allocation. The master or native launcher and the other workers remain in the original container cgroup. The test fails if the original cgroup reaches OOM or loses another process. The harness saves the allocator's host and container PIDs, both cgroups' counters, and the kernel journal when available.

The separate `cow-supervised-loss` scenario kills the master with `SIGKILL` while it has a reserved job. It checks that Docker's restart policy starts a new master, the original container processes disappear, the reserved job gets one retry, and the replacement processes a sentinel. This scenario does not induce an OOM. The historical results below used the earlier shared-cgroup fixture.

Each run recreates its Compose network and Redis volume, clears previous local artifacts, builds the fixture, and tears the containers down on success, failure, interrupt, or termination. Raw local evidence is written to `tests/faults/results/` and ignored by Git except for `.gitkeep`.

### Inspect the evidence

```bash
cat tests/faults/results/environment.txt
cat tests/faults/results/assertions.log
cat tests/faults/results/cow-kernel-oom-startup-cgroup.txt
cat tests/faults/results/cow-kernel-oom-cgroup.txt
cat tests/faults/results/official-kernel-oom-startup-cgroup.txt
cat tests/faults/results/official-kernel-oom-cgroup.txt
cat tests/faults/results/cow-kernel-oom-events.log
cat tests/faults/results/official-kernel-oom-events.log
cat tests/faults/results/official-redis-crash-initial-layout.txt
cat tests/faults/results/official-redis-crash-restarted-layout.txt
cat tests/faults/results/official-redis-crash-after-exit-processes.txt
```

The process inspector can be used during a retained manual run:

```bash
docker compose -f tests/faults/docker-compose.yml exec -T runtime \
    bash /package/tests/faults/process-inspector.sh layout MASTER_PID
```

It reads `/proc/<parent>/task/<parent>/children`, process titles from `cmdline`, and the one-letter state from `/proc/<pid>/status`. A state of `Z` fails the harness.

## Step-by-step validations

### 1. Repeated worker death and reaping

1. Start one Efficient Queues master with three slots and one observer.
2. Resolve worker PIDs from `/proc`, not from logs.
3. Send `SIGKILL` to one worker.
4. Wait until the old PID disappears.
5. Wait until exactly three slots exist again.
6. Check every direct child's state for `Z`.
7. Repeat the sequence three times.

Observed in the final run:

```text
master 42
killed workers 46, 47, 48
three slots restored after every kill
final COW runtime layout:
parent=42 alive=yes workers=1138 1139 1220 observers=766 other= zombies=
```

The official comparison started three workers, killed one, confirmed disappearance and absence of zombies, then waited an additional two seconds. It still had two workers. This is the main supervision difference: Efficient Queues replaces a slot internally; official `queue:work` expects Supervisor, systemd, Kubernetes, or another process monitor to replace the process.

### 2. Observer death

1. Select the process titled `efficient-queue: observer`.
2. Send `SIGKILL`.
3. Confirm the old PID disappears.
4. Confirm one different observer PID appears.
5. Confirm all three worker slots remain present and no child is a zombie.

The observer changed from PID 45 to PID 766. Queue execution continued. Observer downtime may drop telemetry events by design, but it cannot acknowledge, release, reserve, or fail a job.

### 3. Job-local `SIGKILL`

1. Enqueue `sigkill-once` followed by a success sentinel.
2. The fixture atomically creates a marker and sends `SIGKILL` to its own PID on attempt 1.
3. Wait for Redis visibility timeout recovery.
4. Confirm attempt 2 finishes in another PID.
5. Confirm the first PID disappeared, the sentinel finished, the queue drained, and the COW pool returned to three slots.

Efficient Queues retried PID 241 in PID 875. The official comparison retried PID 1480 in PID 1479. Both preserved the job and sentinel. Efficient Queues restored three slots; the official pool retained two surviving workers.

### 4. PHP memory exhaustion

1. Enqueue `php-oom-once` followed by a success sentinel.
2. On attempt 1, set PHP's `memory_limit` just above current usage.
3. Allocate and retain chunks until PHP emits `Allowed memory size ... exhausted`.
4. Confirm the fatal report is present in the child log.
5. Confirm the failed PID disappears and attempt 2 uses another PID.
6. Confirm the sentinel, queue drain, pool size, and zombie invariants.

Efficient Queues retried PID 878 in PID 879, kept the master and unrelated workers alive, and restored three slots. Official Laravel retried PID 1620 in PID 1622, but its pool remained at two workers.

This validates PHP's process-local memory failure. It is distinct from a kernel OOM kill: PHP can run shutdown handlers for the former, while `SIGKILL` permits no cleanup for the latter.

### 5. Complete queue-network loss

A Docker network disconnect does not necessarily break an already established TCP socket. The test therefore performs both operations required to create a hard connection failure:

1. Disconnect the runtime container from the Compose network.
2. Kill its current disposable workers so replacements must establish new broker connections.
3. Leave the route absent for seven seconds.
4. Confirm the master stays alive and direct children never remain zombies.
5. Count `worker_spawned` events during the outage.
6. Reconnect the runtime, wait for exactly three slots, and process a sentinel.

The three slots made nine total spawn attempts in seven seconds. This matches independent per-slot delays of approximately 1, 2, and 4 seconds and remained below the harness ceiling of 15. Exits were classified as `connection_lost`; recovery was automatic.

For the official comparison, workers were deliberately started while no broker route existed. All three exited and processing remained down after network recovery. A manual restart restored processing. This result should be interpreted with Laravel's documented requirement for an external process monitor, not as a claim that Supervisor-managed official workers stay down.

Compatibility coverage also executes a deterministic lost-connection exception under real `fork()` on Laravel 5.5 and Laravel 8. Laravel 5.5 self-terminates with `SIGKILL` after its `WorkerStopping` event. Efficient Queues captures that event before the signal, classifies the exit, and applies the same bounded backoff.

### 6. Redis process crash during an attempt

1. Enqueue a 5-second delay job and wait until its body starts.
2. After one second, send `SIGKILL` to the Redis container.
3. Keep Redis unavailable until attempt 1 records body completion and its queue acknowledgement fails.
4. For Efficient Queues, wait until the failed child PID disappears. For official Laravel, wait until all three original workers and their launcher disappear.
5. Recreate Redis with the same AOF volume.
6. Let the COW master restore its own slots; simulate the documented external process manager by starting three replacement official workers.
7. Wait up to `retry_after + 20` seconds for retry completion, then verify pool topology, zombie absence, queue drain, and exact event counts.

The original fixed five-second outage was a scheduling race: Redis restart and job completion could occur in either order. The deterministic version holds Redis down until the failed acknowledgement and process exits are observable. Predis reported read, DNS, and connection failures. Efficient Queues reaped the affected disposable children and restored three slots after Redis returned. All three official `queue:work` processes exited; the harness confirmed their PIDs disappeared, then simulated an external supervisor and restored three workers. The AOF retained the reserved job.

Efficient Queues ran attempt 1 in PID 1131 and retry 2 in PID 1142. Official Laravel ran attempt 1 in PID 2063 and retry 2, after external replacement, in PID 3132. Its original workers were PIDs 2062, 2063, and 2064; the replacement workers were PIDs 3132, 3133, and 3134. The body finished once while Redis was unavailable, so its acknowledgement could not be persisted. After `retry_after`, the same job body ran and finished again. Both implementations therefore recorded two starts and two body completions. This is correct at-least-once behavior and demonstrates why jobs must be idempotent. No implementation can infer that an external side effect committed when the queue acknowledgement did not.

### 7. Real Linux cgroup OOM kill

1. Start a separate runtime with `memory.max=536870912` bytes and the same swap limit.
2. Start all three workers, capture a startup cgroup snapshot, and assert that baseline `oom_kill` is zero.
3. Enqueue an unbounded allocator, an unrelated 5-second delay job, and a success sentinel.
4. The allocator disables PHP's memory limit and retains touched 8 MiB chunks until the kernel kills its PID.
5. Wait for `oom_kill` to increase and for the original PID to disappear.
6. Confirm the master and unrelated PID remain alive.
7. Confirm exact attempt/completion counts, empty queue, restored topology, and no zombies.

Efficient Queues recorded:

```text
startup oom 0
startup oom_kill 0
startup memory.current 118853632

final oom 1
oom_kill 1
oom_group_kill 0
memory.current 117927936
memory.max 536870912

fault:    PID 31 started attempt 1; PID 33 finished attempt 2
survivor: PID 108 started once and finished once
sentinel: PID 32 started once and finished once
layout:   parent=18 alive=yes workers=109 110 111 observers=30 other= zombies=
```

Official Laravel recorded the same queue-level counts and exactly one kernel kill:

```text
startup oom 0
startup oom_kill 0
startup memory.current 302436352

final oom 1
oom_kill 1
oom_group_kill 0
memory.current 205209600
memory.max 536870912

fault:    PID 21 started attempt 1; PID 20 finished attempt 2
survivor: PID 20 started once and finished once
sentinel: PID 22 started once and finished once
layout:   parent=18 alive=yes workers= observers= other=20 22 zombies=
```

Both implementations kept unrelated work consistent and retried the killed job exactly once. Efficient Queues returned to three slots. The official launcher retained the two processes the kernel had not killed.

The kernel chooses an OOM victim; process-local survival is not guaranteed if `memory.oom.group=1`, a platform policy kills the whole cgroup, or the master is selected instead. This run explicitly observed `oom_group_kill 0` and one allocating-child kill. Production deployments should put independent pools in suitable cgroups and externally supervise the master.

GitHub Actions on `7d05e7b` also observed multiple victims at the same 512 MiB limit, with `memory.oom.group=0` and `oom_group_kill=0`:

- The [first PR run](https://github.com/FacuM/laravel-efficient-queues/actions/runs/47966367536/job/147141095100) recorded four OOM victims and lost the COW master. The snapshot no longer showed the master, observer, or slots.
- The [push run](https://github.com/FacuM/laravel-efficient-queues/actions/runs/47966358260/job/147141064626) passed the COW scenario. The native Laravel scenario recorded two OOM victims and had one worker left.
- The [PR rerun](https://github.com/FacuM/laravel-efficient-queues/actions/runs/47966367536/job/147142685901) passed both scenarios with one OOM victim each.

The counters and process snapshots do not identify the victim order or explain the extra kills. Use an external supervisor so the master can restart after a loss.

### 8. Master death, graceful shutdown, and PID 1

`ProcessLifecycleTest::testSigkillOfTheMasterDoesNotLeaveOrphanedWorkersOrObserver` performs a real Linux fork test:

1. Fork a master with two idle workers and one observer.
2. Capture all three child PIDs.
3. Send `SIGKILL` to the master and reap it.
4. Workers detect that `posix_getppid()` changed before another reservation loop and stop.
5. The observer sees EOF on the master IPC channel and stops.
6. Wait until all recorded child PIDs disappear.

The test passed when run under a real init/reaper. This environmental condition matters: after an uncatchable parent death, descendants are adopted by PID 1. A process cannot reap itself, so a container whose PID 1 never calls `waitpid()` can retain a correctly terminated orphan as a zombie. The repository's Docker test commands use `--init`, the fault Compose services use `init: true`, and production container deployments must do the same or use an equivalent init. Supervisor and systemd examples use process-group termination as an additional safeguard.

The harness separately sent graceful `SIGTERM` to the live COW master, waited for its bounded drain, and asserted that `pgrep -f '^efficient-queue:'` returned nothing. No master, observer, worker, orphan, or zombie remained.

## Harness hardening discovered by CI

The fault harness itself was validated as a system under test rather than assumed correct:

1. The first complete local matrix passed with a fixed five-second Redis outage.
2. The initial [push workflow](https://github.com/FacuM/laravel-efficient-queues/actions/runs/31230541204) and [pull-request workflow](https://github.com/FacuM/laravel-efficient-queues/actions/runs/31230577903) independently failed the same official-Laravel assertion after 20 seconds.
3. Both retained artifacts contained exactly one `started` and one `finished` event for the affected job. Every official worker log contained a Redis connection failure, and no retry worker remained alive.
4. Inspection showed that the harness restarted Redis at nearly the same instant that the five-second job returned. Local scheduling let the acknowledgement race succeed often enough for workers to remain; CI scheduling made the acknowledgement fail and all official workers exit.
5. The scenario was made deterministic by keeping Redis down until body completion and process disappearance. The recovery deadline is now derived from `retry_after`, and the official comparison explicitly simulates the external supervisor Laravel requires.
6. `FAULT_SCENARIOS=official-redis-crash` then passed in isolation. `FAULT_SCENARIOS=cow-runtime` passed separately, including the equivalent failed-acknowledgement path.
7. A complete local matrix passed the deterministic Redis scenario and both real cgroup OOM runs at the original limit.
8. The next [push workflow](https://github.com/FacuM/laravel-efficient-queues/actions/runs/31231238354) passed the package and Laravel 5.5-13 jobs but could not establish three official workers inside the 384 MiB cgroup. The three worker logs were empty, so the limit did not provide portable bootstrap headroom and could trigger memory pressure before the intended fault.
9. Both OOM containers were raised symmetrically to 512 MiB. The harness now captures startup cgroup state and requires `oom_kill=0` before dispatch; only the unbounded allocator may increase it. The focused two-implementation OOM run and the subsequent complete local matrix both passed with startup zero, exactly one injected `oom_kill`, and zero `oom_group_kill` events.
10. The final [push workflow](https://github.com/FacuM/laravel-efficient-queues/actions/runs/31231902898) and independent [pull-request workflow](https://github.com/FacuM/laravel-efficient-queues/actions/runs/31231905004) both passed all twelve jobs: package tests, Laravel 5.5-13 compatibility, shell linting, and the complete Redis/process/cgroup fault matrix. Their fault jobs finished in 3 minutes 35 seconds and 3 minutes 17 seconds, respectively, and preserved their raw evidence as workflow artifacts.

These corrections strengthened the comparison instead of extending flaky timeouts: the tests now prove which component performs process replacement, require an OOM-free baseline before pressure is injected, and retain the failed CI evidence for audit.

## Automated suite results

The final package run was:

```text
PHPUnit 12.5.33
PHP 8.4.24
Laravel 13.24.0
OK (25 tests, 140 assertions)
```

The ten real lifecycle tests contributed 79 assertions covering global job limits, retries, failures, timeouts, repeated worker/observer death, master death, lost connections, PHP OOM, and graceful termination. Fatal OOM text on stderr is expected evidence from the intentionally exhausted child.

Compatibility smoke and connection-loss tests produced:

```text
Laravel 5.5.50 / PHP 7.1.33: OK (2 tests, 14 assertions)
Laravel 8.83.29 / PHP 7.4:   OK (2 tests, 14 assertions)
```

The recorded smoke tests ran on Laravel 5.5, 5.8, 6, 7, 8, 12 and 13. Composer advisories blocked dependency resolution for Laravel 9–11 before their smoke tests could start. Source syntax is also checked against PHP 7.1. See [Compatibility](COMPATIBILITY.md) for the test matrix.

## Operational conclusions

- Keep an external supervisor around the single COW master. Internal slot supervision does not replace host-level supervision.
- Use an init/reaper in containers and terminate process groups on deployment or forced shutdown.
- Keep `timeout` below the queue's `retry_after` or visibility timeout.
- Treat all jobs as at least once and make external side effects idempotent.
- Configure connection-failure backoff; do not continuously fork while a broker is unreachable.
- Prefer finite broker `block_for` and client I/O timeouts. An infinite blocking call can delay signal and parent-death observation.
- Use durable broker configuration appropriate to the required recovery point. The Redis result depends on the AOF settings used here.
- Alert on lost concurrency, `connection_lost`, crash rate, OOM counters, observer availability, queue age, and repeated job attempts.
- Re-run this matrix with every production queue driver. Redis/Predis behavior does not prove SQS, Beanstalkd, database, MongoDB, or vendor-client behavior.

## Source references

- [Laravel 12 queue worker and Supervisor guidance](https://laravel.com/docs/12.x/queues#supervisor-configuration)
- [Laravel 12 job expiration and timeout guidance](https://laravel.com/docs/12.x/queues#job-expirations-and-timeouts)
- [Operations](OPERATIONS.md)
- [Testing](TESTING.md)
- [Architecture](ARCHITECTURE.md)
- [Benchmarks](BENCHMARKS.md)
