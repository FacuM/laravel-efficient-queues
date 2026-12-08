# Compatibility

## Which Laravel version should I use?

| Status | Laravel | PHP used by the compatibility job | Evidence |
| --- | --- | --- | --- |
| Active support | 12.x | 8.2 | Testbench smoke tests pass. The Redis fault suite also runs Laravel 12 on PHP 8.4. |
| Active support | 13.x | 8.3 | Testbench smoke tests pass. The full package suite also runs Laravel 13 on PHP 8.4. |
| Historical coverage | 5.5 | 7.1 | Smoke tests pass. |
| Historical coverage | 5.8 | 7.2 | Smoke tests pass. |
| Historical coverage | 6 | 7.2 | Smoke tests pass. |
| Historical coverage | 7 | 7.2 | Smoke tests pass. |
| Historical coverage | 8 | 7.3 | Smoke tests pass. |
| Historical, currently unverified | 9 | 8.0 | Composer blocked dependency resolution. |
| Historical, currently unverified | 10 | 8.1 | Composer blocked dependency resolution. |
| Historical, currently unverified | 11 | 8.2 | Composer blocked dependency resolution. |

Historical coverage applies to Laravel releases past upstream security support. The blocked smoke tests did not run. The table records [CI run 47909390687](https://github.com/FacuM/laravel-efficient-queues/actions/runs/47909390687) for commit `eb4e112adc9bde82f692eca4c93b49555de7e687`. The package suite and the Redis, process, and cgroup fault suite also passed in that run. The smoke tests boot the service provider, check command registration and worker options, and use real forks to check backoff after a lost connection. See [Laravel's support policy](https://laravel.com/docs/13.x/releases#support-policy) and the [historical support dates](https://laravel.com/docs/10.x/releases#support-policy).

Push and pull request CI runs the active Laravel 12/13 smoke tests and the historical Laravel 5.5–8 smoke tests. The [Historical compatibility (Laravel 9–11) workflow](https://github.com/FacuM/laravel-efficient-queues/actions/workflows/historical-compatibility.yml) runs only when dispatched manually. Its original version pins and Composer security policy still apply, and dependency failures surface as failed jobs.

The [Composer constraints](../composer.json) still admit the older Illuminate components. The package source parses on PHP 7.1. For a new deployment, use a patched Laravel 12 or 13 release and choose PHP according to that framework version's requirements.

### Why Laravel 9–11 are unverified

Composer's security policy excludes the available full-framework versions, including Laravel 9.52.24, 10.50.5, and 11.57.2. The [last combined matrix run](https://github.com/FacuM/laravel-efficient-queues/actions/runs/48113548277) on `dc851566738af9cebd949a040a9ced316e441047` failed during dependency resolution for all three before PHPUnit ran. For example, [GHSA-c25c-x5r7-2v5m](https://github.com/advisories/GHSA-c25c-x5r7-2v5m) has upstream fixes in Laravel 12 and 13.

Keep Composer's checks enabled. Upgrade the application to a maintained Laravel release, or evaluate a maintained backport for your exact stack and verify its provenance, dependency audit, and queue behavior in staging. Isolated Illuminate 10 and 11 components passed a worker-options check, which covers only that piece of the runtime.

## Runtime and platforms

The worker needs PHP CLI, `pcntl`, `posix`, JSON support, and Unix socket pairs. Linux with `/proc` is the deployment target. Mount `/proc` for inherited-socket auditing and PSS/USS measurement. Without it, memory sampling falls back and socket auditing is unavailable. macOS and BSD are experimental and outside CI. Windows is unsupported.

## Worker options

The package uses the installed Laravel worker and maps supported options onto its `WorkerOptions` constructor. The master enforces `--max-jobs` and `--max-time` across slots. A child handles one attempt. See [command mapping](INSTALLATION.md#command-mapping) for queue arguments, shutdown options, and differences in dynamic mode.

## Queue and telemetry backends

| Backend | Validation and deployment notes |
| --- | --- |
| Redis with Predis | Real queue execution, retries, disconnect and recovery in the [Redis fault suite](TESTING.md#fault-injection-matrix). |
| Laravel database queue | Real-fork functional tests use SQLite. Test concurrent claims on your actual MySQL or PostgreSQL configuration before rollout. |
| SQS or Beanstalkd | Use the Laravel connector or your application's connector. Run a connector canary and verify timeouts, visibility, and acknowledgements. These services are outside the continuous fault suite. |
| Third-party MongoDB queue or telemetry | Verify the specific Laravel connector in staging. Initialize the client after the fork. MongoDB telemetry requires equivalent collections and indexes. |

The [installation guide](INSTALLATION.md) covers the seal check and canary. The [dashboard guide](DASHBOARD.md) covers storage and access.
