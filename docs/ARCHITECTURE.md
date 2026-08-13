# Architecture

## Invariants

Efficient Queues is designed around five invariants:

1. The zygote never reserves jobs.
2. The zygote has no live external connection when it forks.
3. One child handles no more than one job attempt.
4. The observer, not the zygote, owns telemetry I/O.
5. The master reaps every child and alone changes pool topology.

## Process roles

### Zygote and master

The initial process boots Laravel, runs preloaders, seals fork-unsafe resources, takes a memory baseline, installs signal handlers, and becomes the master. After the seal it performs process management, bounded IPC, memory sampling, and in-memory accounting. It never asks a queue connector for a job.

### Worker child

A slot child closes inherited IPC endpoints it does not own, resets parent signal handlers, reseeds PHP's pseudo-random generator, runs custom `afterFork` sanitizers, and resolves Laravel's `queue.worker`.

Laravel performs reservation, attempt checks, middleware, timeout setup, execution, release/failure handling, and native events. Package listeners set `Worker::$shouldQuit` after the attempt reaches a terminal or retry state. The child reports and exits.

### Observer child

The observer is forked after the seal and alone persists telemetry. It opens storage after fork, batches events, samples queue depth, watches Laravel's restart cache key, prunes history, and reports storage errors without stopping jobs. If it exits, the master continues and restarts it. Events produced during observer downtime are dropped instead of accumulated without a bound.

## Startup sequence

```text
CLI
 │
 ├─ boot Laravel
 ├─ dispatch ZygotePreparing
 ├─ preload immutable application data
 ├─ purge framework-managed external connections
 ├─ run beforeFork sanitizers
 ├─ audit transactions and sockets
 ├─ collect garbage and record PSS/USS baseline
 ├─ dispatch ZygoteSealed
 ├─ fork observer
 └─ enter master loop
      ├─ fork missing slots
      ├─ poll IPC
      ├─ reap exited children
      ├─ enforce global limits
      ├─ sample process-group memory
      └─ coordinate shutdown/restart
```

The seal happens before the observer because the observer may connect to storage and the parent may not.

## Attempt sequence

```text
Master                    Child                     Queue backend
  │                         │                            │
  ├─ pcntl_fork() ─────────>│                            │
  │                         ├─ close inherited IPC       │
  │                         ├─ afterFork sanitizers      │
  │                         ├─ resolve queue.worker      │
  │                         ├─ connect and reserve ─────>│
  │<──── worker_ready ──────┤                            │
  │<──── job_started ───────┤                            │
  │                         ├─ execute one attempt       │
  │                         ├─ delete/release/fail ─────>│
  │<──── terminal event ────┤                            │
  │                         └─ exit                       │
  ├─ waitpid/reap                                        │
  └─ fork replacement                                    │
```

A child may block on an empty queue before receiving its one job. It never processes a second attempt.

## IPC

Each child owns a Unix stream socket pair. Messages are bounded, newline-delimited JSON:

```json
{
  "type": "job_started",
  "timestamp": "2026-08-07T07:00:00.123456Z",
  "pid": 42117,
  "payload": {
    "run_id": "...",
    "job_name": "App\\Jobs\\BuildReport",
    "connection": "redis",
    "queue": "reports",
    "attempt": 1
  }
}
```

Oversized events become a small `event_truncated` event. Payloads and traces are not transmitted. Writes retry partial progress a bounded number of times. The master enriches events with worker ID and slot generation before console reporting and observer forwarding.

## Attempt states

| Status | Meaning |
| --- | --- |
| `processed` | Laravel completed and acknowledged the attempt. |
| `released` | Laravel returned the job to the queue. |
| `failed` | Laravel marked the attempt failed. |
| `timed_out` | Laravel emitted a timeout or the child died from its alarm. |
| `exception` | An exception escaped without a detectable release/failure state. |
| `crashed` | A started child exited without a terminal Laravel event. |
| `connection_lost` | Laravel detected a lost queue connection and the slot exited for a backed-off replacement. |

`JobExceptionOccurred` is not immediately final because Laravel can release afterward. The child waits until native exception handling completes, then inspects released/failed state.

## Limits and empty queues

`--max-jobs` applies to the master, not each slot. The master reserves capacity for idle slots so concurrent children cannot collectively exceed started-attempt capacity. `--max-time` is also global; `--once` forces one slot.

`--stop-when-empty` waits until every logical slot has observed empty since the last job start. This avoids shutting down while another child is reserving. Older Laravel versions lack `stopWhenEmptyFor`, so the master performs periodic probes until that duration expires.

## Signals and restarts

- `SIGTERM`, `SIGINT`, `SIGQUIT`: stop spawning, signal children, wait for grace, then escalate.
- `SIGUSR2`: pause slot creation and forward pause.
- `SIGCONT`: resume slots and workers.
- `SIGCHLD`: trigger nonblocking reaping.

Native daemon children install Laravel's signal handlers and can finish the current attempt. Remaining children receive `SIGKILL` only after `shutdown_grace_seconds`. The observer watches the shared `illuminate:queue:restart` cache value and requests a drain when it changes.

When a dynamic pool resolver is configured, the observer resolves and validates the complete topology after fork and sends it to the master over existing IPC. The master never constructs the resolver. Scale-down marks surplus slots as retiring: idle children receive `SIGTERM`, while active children finish and are not replaced. A zero shutdown grace disables forced termination.

Before every native queue loop, a worker also checks that its parent PID is still the original master. If an uncatchable master failure changed the PPID, the worker exits before another reservation. The observer exits when its IPC channel reaches EOF. A host init or process manager must reap those adopted descendants; no orphan can call `waitpid()` for itself.

## Memory accounting

On Linux, `/proc/<pid>/smaps_rollup` provides:

- RSS: mapped pages, shared pages counted fully per process;
- PSS: private pages plus a proportional share of shared pages;
- USS: private clean, dirty, and huge pages;
- private dirty: pages most directly associated with post-fork writes.

Samples include parent, observer, and children. Aggregate PSS is the group cost. The parent also compares current USS with its sealed baseline. Excess parent private growth drains with reason `parent_private_memory`.

## Failure containment

- A fatal job destroys only its disposable child.
- The master synthesizes crashed/timed-out completion when required.
- A lost queue connection is classified separately and uses bounded per-slot exponential restart backoff.
- Laravel 5.x workers that self-terminate on connection loss are classified from `WorkerStopping` before their native `SIGKILL`.
- Observer failure does not stop queue execution.
- A failed `pcntl_fork()` triggers a fatal drain.
- Telemetry failures drop a batch but never acknowledge/release a job.
- Delivery remains at least once; application idempotency and backend visibility still apply.

Real worker, observer, master, network, broker, PHP OOM, and kernel OOM behavior is recorded in [Fault-Injection and Process-Consistency Validation](FAULT-INJECTION-VALIDATION.md).

## Extension events

Applications may listen for `ZygotePreparing`, `ZygoteSealed`, `ChildBooting`, `ChildFinished`, `ObserverUnavailable`, and `MasterStopping`. Pre-seal listeners follow preloader connection rules. `ChildBooting` runs in the worker and may initialize process-local services.
