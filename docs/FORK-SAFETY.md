# Fork Safety

`fork()` initially shares memory pages through copy-on-write, but it also duplicates file descriptors, sockets, locks, buffers, random state, and extension globals. Those resources are not safe merely because PHP objects were copied.

## The seal

Before the first fork, `ForkSafetyGuard`:

1. resolves configured sanitizers;
2. inspects resolved Laravel database connections;
3. rejects active transactions;
4. rejects a resolved MongoDB connection in strict mode;
5. disconnects and purges framework-managed database connections;
6. disconnects and clears Redis connections;
7. disconnects/forgets queue connections;
8. runs each `beforeFork` sanitizer;
9. collects cyclic garbage;
10. audits `/proc/<pid>/fd` for socket descriptors.

Strict mode makes an unexplained socket a startup failure. Non-strict mode warns and is intended only for investigation.

## Reconnect after fork

Open connections after the fork. Processes sharing an inherited TCP stream can interleave frames, close the connection unexpectedly, or disagree about transaction state.

The worker resolves `queue.worker` after `afterFork`. The observer resolves telemetry storage after its own `afterFork`.

## Transactions and MongoDB

An active transaction is always a hard failure. Disconnecting would silently roll it back; carrying it into children gives ownership to multiple processes.

MongoDB clients maintain topology, pools, monitoring, and sockets. Make them lazy. Strict detection covers Laravel's database manager and remaining sockets, but cannot reliably discover a raw client hidden in arbitrary static state. Add a sanitizer and a real fork test.

## Other clients

Treat clients as unsafe unless upstream explicitly supports post-fork reuse. Common examples include Guzzle persistent handlers, cURL multi handles, gRPC, AMQP, Sentry transports, OpenTelemetry exporters, database/Redis pools, file locks, and remote log streams. Immutable client configuration is safe; a live transport is not.

## Custom sanitizers

```php
class TelemetryClientSanitizer implements \FacuM\EfficientQueues\Contracts\ForkSanitizer
{
    public function beforeFork($application)
    {
        if ($application->bound(TelemetryClient::class)) {
            $application->make(TelemetryClient::class)->close();
            $application->forgetInstance(TelemetryClient::class);
        }
    }

    public function afterFork($application, $role)
    {
        $application->forgetInstance(TelemetryClient::class);
    }
}
```

```php
'fork_safety' => array(
    'strict' => true,
    'sanitizers' => array(App\Queue\TelemetryClientSanitizer::class),
),
```

`beforeFork` must not replace a closed client with a connected one. `afterFork` may prepare process-local state; lazy reconstruction is preferable.

## Socket allowlist

`allowed_socket_targets` accepts Linux targets such as `socket:[12345]`. Inode numbers normally change, so a static allowlist is rarely useful. It exists only for a tightly controlled descriptor proven safe.

Without `/proc`, the package warns that auditing is unavailable. Responsibility then shifts to explicit sanitizers and integration tests.

## Randomness and logging

Workers reseed `mt_rand()` after fork. Use `random_bytes()` for identifiers and secrets. Reset custom pseudo-random services with a sanitizer.

Buffered log handlers can duplicate records or inherit transports. Prefer unbuffered local streams and lazily connected remote handlers in children.

## Preload immutable data

Use a preloader for data that many jobs read and can safely share. Bind the application's routing table as a singleton in a service provider's `register()` method:

```php
$this->app->singleton(\App\Queue\RoutingTable::class, function () {
    return new \App\Queue\RoutingTable();
});
```

Warm that binding before the fork. Jobs should resolve or inject the same `App\Queue\RoutingTable` class to reuse the warmed instance inherited by the child.

```php
namespace App\Queue;

class RoutingTablePreloader implements \FacuM\EfficientQueues\Contracts\Preloader
{
    public function preload($application)
    {
        $application->make(\App\Queue\RoutingTable::class)->warm();
    }
}
```

Add `\App\Queue\RoutingTablePreloader::class` to the `preload.preloaders` array in `config/efficient-queues.php`. The constructor and `warm()` should use local data, such as an in-memory configuration array. Leave database, cache, or HTTP connections to the child.

## Preloader checklist

- No database, cache, broker, HTTP, DNS, or remote logging connection.
- No thread, subprocess, timer, or background loop.
- Resulting state is immutable/read-mostly.
- Every child may safely observe the same initial values.
- Memory is useful to a meaningful share of jobs.
- Strict socket audit succeeds afterward.

## Integration checklist

1. Seal an empty worker in strict mode.
2. Run parallel jobs using the integration.
3. Confirm child PIDs and connection/session IDs differ.
4. Crash one child and confirm another completes.
5. Send `SIGTERM` during work and validate graceful behavior.
6. Inspect master and child descriptors in `/proc`.
7. Repeat on the oldest supported stack using the integration.

Never disable strict mode merely to pass step 1.
