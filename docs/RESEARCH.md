# Prior Art and GitHub Survey

Survey date: 2026-08-07.

## Search outcome

GitHub repository/code searches combined `Laravel`, `queue:work`, `pcntl_fork`, `fork worker`, `prefork`, `copy on write`, and `work horse`. The author's earlier `FacuM/laravel-forking-worker` was explicitly excluded because it is being archived and should not influence this implementation.

No maintained project was found with all of these properties:

- near drop-in use of Laravel's installed queue worker/connectors;
- a connection-free booted Laravel zygote;
- fork-per-job children sharing that boot through COW;
- master concurrency/native options from Laravel 5.5 onward;
- observer-isolated dashboard and aggregate PSS/USS.

The closest Laravel project is JobWarden; the closest execution loop outside Laravel is Python RQ. Neither is a drop-in for this scope.

## Laravel and PHP

### Laravel JobWarden

[kpconnell/laravel-jobwarden](https://github.com/kpconnell/laravel-jobwarden) is the closest architectural relative: dedicated child attempts, prefork supervisor, process identity, fencing/recovery, database engine, schedules, DAGs, and dashboard.

It was not reused because it is a complete database-backed work engine with its own dispatch/state model and intentionally does not hijack Laravel `dispatch()`. Efficient Queues has the opposite constraint: retain existing jobs, connectors, retry semantics, and flags with a minimal command change.

JobWarden is compelling when verified ownership, fencing, DAGs, and operator control outweigh drop-in connector compatibility. Efficient Queues targets existing Laravel fleets dominated by duplicated memory.

### php-resque

[chrisboulton/php-resque](https://github.com/chrisboulton/php-resque) established a practical PHP parent/child job pattern. It is Redis/Resque-specific rather than a wrapper around Laravel contracts, so adopting it changes dispatch, payload, backend, and operations.

### Laravel Horizon

[laravel/horizon](https://github.com/laravel/horizon) is the reference for Redis queue supervision, balancing, metrics, and dashboard UX. It supervises conventional Laravel workers and is Redis-specific, not a shared zygote. Efficient Queues adopts the principle that a queue runtime needs operator visibility while keeping its first dashboard read-only and telemetry-backed.

Other results were Supervisor/Docker wrappers, Go Laravel-payload consumers, Fiber experiments, and monitoring packages. They solve different deployment, runtime, concurrency, or visibility problems.

## Other platforms

### Python RQ

[RQ's worker lifecycle](https://python-rq.org/docs/workers/) is fetch-fork-execute-cleanup-repeat and recommends pre-importing costly modules. Its no-fork worker is faster, while per-job processes isolate crashes, leaks, and hard timeouts.

Efficient Queues deliberately differs: the parent cannot fetch because a generic Laravel reservation opens a broker and creates acknowledgement state before fork. Each child fetches after fork.

### Gunicorn and Puma

[Gunicorn `preload_app`](https://docs.gunicorn.org/en/stable/settings.html#preload-app) and [Puma `preload_app!`](https://puma.io/puma/Puma/DSL.html#method-i-preload_app-21) load applications before worker forks for memory/startup savings. Puma's fork-worker work also emphasizes closing descriptors/global state. These patterns support the explicit zygote seal, with Efficient Queues recycling after one attempt rather than many requests.

### Celery

[Celery prefork](https://docs.celeryq.dev/en/latest/userguide/concurrency/index.html) is the default robust pool and exposes graceful shutdown, max tasks/memory per child, autoscaling, and queue selection. Efficient Queues chooses one task per child for isolation. A bounded batch mode could improve tiny-job throughput but is intentionally outside `v0.1.0`.

## Foundations

- [`pcntl_fork()`](https://www.php.net/manual/en/function.pcntl-fork.php) creates a child from the current process image.
- [Linux `smaps`](https://www.man7.org/linux/man-pages/man5/proc_pid_smaps.5.html) defines PSS as proportional mapping share, the correct COW group metric.

## Adopted ideas

- Preload before fork (Gunicorn/Puma).
- Disposable work horse per attempt (RQ/php-resque).
- Supervising reaper/signal owner (mature prefork systems).
- Generation/PID telemetry and operator visibility (JobWarden/Horizon).
- Memory-based recycling (Celery).

## Deliberately excluded

- Parent reservation, unsafe for generic Laravel connectors.
- In-memory queue as truth, which loses durable backend semantics.
- Exactly-once claims, which fork isolation cannot create.
- Dashboard control in v0.1.0, because stale telemetry must not kill/retry.
- Redis-only supervision protocol.

## Creative next steps

These are research directions, not implemented promises:

- **Generational zygotes:** start a new sealed generation and drain old code without a service gap.
- **Queue-profile zygotes:** different preload manifests for reporting, image, and notification pools.
- **PSS-aware autoscaling:** combine queue age, aggregate PSS, private-dirty slope, and fork rate.
- **Preload manifest compiler:** observe class/file use and produce a reviewable connection-free candidate list.
- **Verified child identity:** add `/proc` start time beside PID before any targeted control action.
- **Optional attempt batches:** process a tiny bounded batch for micro-jobs while explicitly weakening isolation.
