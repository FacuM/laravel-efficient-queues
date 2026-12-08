# Changelog

## [Unreleased]

## 1.0.0

### Changed

- Active support covers Laravel 12 and 13. Older Illuminate constraints remain available. Push and pull request CI still runs historical smoke tests for Laravel 5.5–8. Laravel 9–11 moved to a manual workflow and remain unverified because Composer advisories block the full-framework fixtures.
- Workers use a bounded identifier derived from the master, slot, and generation. Consumers should treat worker identifiers as opaque.
- The dashboard shows pool names and calculates fleet totals independently of row limits.

### Fixed

- Share reservation capacity across dynamic pools when `--max-jobs` is set, so an empty queue cannot keep later pools from trying. Slots that return empty or skip a confirmed read in a custom pop callback wait at least 100 ms before trying again. Read failures still use the affected slot's backoff.
- Restrict master cleanup to the original process and contain worker and observer initialization failures inside their respective children.
- Give the observer a bounded startup window to establish the shared-cache `queue:restart` baseline without using up short run limits. Keep later markers during IPC retries and require the observer to confirm a changed, valid marker before draining the master.
- Keep Laravel's original queue manager and driver available to custom pop callbacks. Preserve maintenance, pause and timeout behavior in compatibility paths. Require fresh, successful empty reads from every slot before ending an empty interval. Unconfirmed custom pop callbacks emit a warning and retry at a bounded rate in empty-queue modes.
- Preserve reservation and completion accounting when IPC metadata cannot be encoded or when a job performs synchronous work.
- Preserve the master start time across observer replacement. Repair partial telemetry migrations and resume interrupted pool-field rollbacks, including schema-qualified and long PostgreSQL index names.

See the [1.0.0 release notes](docs/releases/v1.0.0.md) for installation and rollback steps.

## [0.2.0] - 2026-08-13

### Added

- Observer-resolved dynamic queue pools under one connection-free copy-on-write master.
- Live pool scale-up and drain-safe scale-down without replacing the master.
- `PoolTopologyResolver` and the post-fork `ObserverBooting` event.
- Pool-aware telemetry for masters, workers, attempts, and queue depth.
- Bounded per-slot recovery for queue connection loss, including Laravel 5.x worker-stop compatibility.
- Parent-loss guards so workers stop before another reservation after an unexpected master death.
- Real-fork tests for repeated worker/observer death, master death, PHP OOM, and connection loss.
- Reproducible Docker fault matrix covering network isolation, Redis crash, and cgroup OOM against official Laravel workers.
- Step-by-step fault-injection and process-consistency validation report.

### Changed

- A zero shutdown grace now disables forced child termination for unlimited drains.
- Telemetry migration registration can be disabled independently from execution.
- Docker test targets now use an init process so intentionally orphaned descendants are reaped.
- Dashboard and CLI recognize the `connection_lost` attempt state.
- Fault tests now require an OOM-free three-worker baseline before injecting a cgroup kill and make Redis acknowledgement loss deterministic.

## [0.1.0] - 2026-08-07

### Added

- Copy-on-write Laravel zygote and fork-per-job slots.
- Strict fork-safety seal, preloaders, and sanitizers.
- Native worker-option compatibility from Laravel 5.5 through 13.
- Signals, global limits, restart, timeout/crash classification, and bounded IPC.
- Observer-isolated relational/MongoDB telemetry and read-only dashboard.
- Linux PSS/USS sampling and parent private-memory budget.
- Real fork, lifecycle, telemetry, safety, compatibility, and syntax tests.
- Reproducible Redis/Laravel benchmark with raw results and threshold.
- Complete installation, architecture, operations, safety, dashboard, testing, compatibility, research, benchmark, and security documentation.

[0.1.0]: https://github.com/FacuM/laravel-efficient-queues/releases/tag/v0.1.0
[0.2.0]: https://github.com/FacuM/laravel-efficient-queues/releases/tag/v0.2.0
