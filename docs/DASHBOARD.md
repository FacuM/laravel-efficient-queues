# Dashboard and Telemetry

The dashboard is read-only. It never retries, kills, pauses, or deletes jobs. Telemetry writes happen in the observer, keeping storage latency and connections outside the COW parent.

## Routes and authorization

Defaults:

- `GET /efficient-queues`
- `GET /efficient-queues/api/snapshot`

The view has no Node.js build or third-party JavaScript. It polls the snapshot endpoint.

Local/testing bypass the production gate. Elsewhere require authentication middleware and `viewEfficientQueues`:

```php
'dashboard' => array(
    'enabled' => true,
    'path' => 'efficient-queues',
    'middleware' => array('web', 'auth'),
    'poll_milliseconds' => 2000,
),
```

```php
Gate::define('viewEfficientQueues', function ($user) {
    return $user && $user->hasRole('queue-operator');
});
```

Apply the same SSO, network, and audit controls as other operations tools.

## Stored data

- Masters: ID, host/PID, queues, slots, versions, status, stop reason, heartbeat, baseline/current PSS/USS.
- Workers: master, slot/generation, PID, state, run ID, exit code/signal, timestamps.
- Runs: run/backend IDs, job name, connection, queue, attempt, status, duration, exception class and redacted message.
- Memory: aggregate RSS/PSS/USS/private dirty and per-process members.
- Queue depths: sampled value and approximation flag.

The package does not store serialized payloads, arguments, model attributes, stack traces, environment variables, source code, or credentials.

## Redaction

The default redactor covers common password/secret/token/API-key assignments, Authorization headers, and MongoDB URI passwords. It is defense in depth, not complete DLP. Avoid sensitive exception messages and supply a callable when needed:

```php
'telemetry' => array(
    'redactor' => App\Queue\TelemetryRedactor::class,
),
```

Messages are redacted before truncation to `exception_message_limit`.

## Storage

`driver=auto` reads the Laravel connection driver. Relational batches use a transaction. MongoDB uses the same mapper without a relational transaction boundary.

Use a separate telemetry connection for high-throughput database queues. Observer errors drop the failed bounded batch and warn the master; telemetry never backpressures acknowledgement.

Default tables:

- `efficient_queue_masters`
- `efficient_queue_workers`
- `efficient_queue_job_runs`
- `efficient_queue_memory_samples`
- `efficient_queue_queue_depths`

Set `telemetry.table_prefix` before migration. Changing it later requires migrating existing tables.

## Retention

The observer prunes hourly. Manual commands:

```bash
php artisan efficient-queues:prune
php artisan efficient-queues:prune --days=30
```

Only historical runs/samples and stopped master/worker rows older than the cutoff are removed.

## Stale rows

An uncatchable master failure cannot emit `master_stopped`, so an old row may remain marked running. Treat old heartbeats as stale. `v0.1.0` deliberately has no control action based on telemetry state.

## Disable

```dotenv
EFFICIENT_QUEUES_TELEMETRY=false
EFFICIENT_QUEUES_DASHBOARD=false
```

The observer still coordinates `queue:restart` when persistence is disabled. A disabled dashboard registers no routes.
