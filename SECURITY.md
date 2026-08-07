# Security Policy

## Supported versions

`v0.1.x` is a prerelease. Security fixes apply to the latest published prerelease only.

## Reporting

Do not open a public vulnerability issue. Use GitHub private vulnerability reporting for `FacuM/laravel-efficient-queues` when available, or the repository owner's private GitHub contact method.

Include affected versions, operating system/process manager, minimal reproduction, security boundary, and sanitized logs.

## Boundaries

Jobs run with the same OS user and Laravel permissions as official workers. This is not a sandbox against malicious job code. Fork isolation contains many crashes/leaks but does not replace container, VM, seccomp, user, or network isolation.

Production dashboard access requires `viewEfficientQueues`; add authentication and network controls. Telemetry contains operationally sensitive names, hosts, PIDs, and redacted messages.

Payloads/traces are not persisted. Default redaction is heuristic. Avoid credentials/personal data in exception messages and configure a domain-specific redactor.

Keep strict fork safety enabled. Sharing database, Redis, broker, TLS, or telemetry descriptors can corrupt protocols or leak data between attempts. Treat allowlists/sanitizers as security-sensitive.

Delivery remains at least once. Host loss, `SIGKILL`, OOM, visibility expiry, and partitions can duplicate execution. Security-sensitive and financial jobs need idempotency or application fencing/transactions.
