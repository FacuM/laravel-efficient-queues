# Changelog

## [Unreleased]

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
