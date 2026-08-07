# Compatibility

Production source uses PHP 7.1 syntax and reflects the installed `Illuminate\Queue\WorkerOptions` constructor instead of hard-coding positional version branches.

| Laravel | Testbench | Minimum CI PHP | Validation |
| --- | --- | ---: | --- |
| 5.5 | 3.5 | 7.1 | Provider/commands/options smoke tested on real PHP 7.1. |
| 5.8 | 3.8 | 7.2 | CI matrix. |
| 6 | 4 | 7.2 | CI matrix. |
| 7 | 5 | 7.2 | CI matrix. |
| 8 | 6 | 7.3 | Smoke tested on PHP 7.4; CI starts at 7.3. |
| 9 | 7 | 8.0 | CI matrix. |
| 10 | 8 | 8.1 | CI matrix. |
| 11 | 9 | 8.2 | CI matrix. |
| 12 | 10 | 8.2 | Real Redis COW benchmark execution. |
| 13 | 11 | 8.3 | Full current unit/integration suite. |

The application must also meet its selected Laravel version's PHP requirement.

## Smoke-test proof

Each clean temporary Composer project installs this path, resolves the requested Testbench/Laravel and PHPUnit, boots the provider, confirms commands, constructs native `WorkerOptions`, and verifies mapped memory/timeout/retry values. Endpoint runs complement a PHP 7.1 parser test over every production source file.

## Option and event drift

Laravel has reordered and renamed worker options. `WorkerOptionsFactory` matches constructor parameter names and uses native defaults for unknown optional parameters. Per-child max jobs/time are zero because the master enforces them globally.

Core Laravel 5.5 job events are direct dependencies. `JobTimedOut` is registered only when present; older versions fall back to alarm/exit classification.

## Platforms

| Platform | Execution | Memory | Socket audit | Status |
| --- | --- | --- | --- | --- |
| Linux with `/proc` | Yes | PSS/USS | Yes | Primary target. |
| Linux without `/proc` | Yes | RSS fallback | No | Warning; explicit sanitizers required. |
| macOS/BSD | Experimental | Platform fallback | No Linux audit | Not in CI. |
| Windows | No | No | No | Rejected. |

## Drivers

The package resolves Laravel's connector after fork rather than implementing protocols. Validated here: database execution with real forks and Redis/Predis execution in the benchmark. SQS, Beanstalkd, and third-party MongoDB connectors are expected through Laravel interfaces but not continuously integration-tested in `v0.1.0`.

SQLite lacks production-grade concurrent claim locking and can duplicate observations under parallel database workers. Use it for serial functional tests; use MySQL/PostgreSQL or Redis for concurrency validation.
