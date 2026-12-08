# Operations

## Supervisor

Run one externally supervised master per static pool. Use a single master for the entire topology when a [dynamic resolver](#dynamic-pools) manages the pools.

```ini
[program:efficient-queues-critical]
process_name=%(program_name)s
command=php /var/www/html/artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3 --json
directory=/var/www/html
autostart=true
autorestart=true
startsecs=2
startretries=3
numprocs=1
stopasgroup=false
killasgroup=true
stopsignal=TERM
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
```

`stopasgroup=false` sends `SIGTERM` to the master so the observer can flush during the drain. `killasgroup=true` lets Supervisor kill the group if the master is still running after `stopwaitsecs`. Allow enough time for the worker drain and the [observer shutdown window](#signals).

## systemd

```ini
[Unit]
Description=Laravel Efficient Queues
After=network.target redis.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/html
ExecStart=/usr/bin/php artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3 --json
Restart=always
RestartSec=2
KillMode=mixed
KillSignal=SIGTERM
TimeoutStopSec=120
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

`KillMode=mixed` sends the initial `SIGTERM` to the master. systemd kills remaining processes in the unit's cgroup after the master exits or `TimeoutStopSec` expires. Allow enough time for the worker drain and the [observer shutdown window](#signals).

## Containers and Kubernetes

Use one master as the primary workload and an init process for unexpected orphans. A container PID 1 must reap adopted descendants; use Docker `--init`, Compose `init: true`, or an equivalent init. Security profiles must permit fork/clone, Unix socket pairs, signals, and reads from owned `/proc` memory files.

```yaml
command:
  - php
  - artisan
  - queue:cow-work
  - redis
  - --queue=critical,default
  - --workers=16
  - --sleep=1
  - --timeout=90
  - --tries=3
  - --json
```

Set `terminationGracePeriodSeconds` above package shutdown grace and expected job duration.

## Queue connection loss

An idle child that loses the queue connection exits as `connection_lost`. The master replaces that logical slot with independent exponential backoff, preventing an unreachable broker from causing an unbounded fork loop.

| Configuration key | Default | Meaning |
| --- | ---: | --- |
| `process.connection_failure_backoff_seconds` | `1` | First restart delay for a slot. |
| `process.connection_failure_backoff_max_seconds` | `30` | Maximum exponential delay. |
| `process.connection_failure_reset_seconds` | `30` | Stable child lifetime that clears accumulated failures. |

A successful job start also clears the slot's failure streak. Keep separate broker-connect and read timeouts finite. Redis `block_for=0` can block indefinitely and delay graceful signals or parent-loss checks.

Connection classification comes from the installed Laravel worker. Test the exact client and driver in use: DNS failures, refused connections, half-open sockets, TLS failures, and broker restarts can surface as different exception messages.

## Deploys

Stage the new release in its own directory and apply backward-compatible migrations. Use one of these sequences for each supervised master:

- **Automatic restart from a release symlink.** Check that every fresh launch resolves the active release through the symlink, including the working directory and the Artisan path. Switch the symlink to the staged release first. Then send `SIGTERM` to the old master PID and let the process manager start its replacement after it exits.
- **Explicit stop and start.** Stop the program with `sudo supervisorctl stop efficient-queues-critical` or the unit with `sudo systemctl stop efficient-queues-critical.service`. Use the name configured for your pool. Wait for the old master to exit, then activate the staged release. Start the replacement through the same manager.
  - **Supervisor.** After activation, apply any program configuration changes first with `sudo supervisorctl reread` and `sudo supervisorctl update efficient-queues-critical`, in that order. The update may start the program. If it is still stopped, or if the configuration did not change, run `sudo supervisorctl start efficient-queues-critical`.
  - **systemd.** If you changed the unit or a drop-in, run `sudo systemctl daemon-reload` after activation. Then run `sudo systemctl start efficient-queues-critical.service`.

`v0.2.0` can adopt the first `queue:restart` marker as its baseline when the cache key starts out empty. The reviewed build gives the observer up to one second at startup to establish a baseline before allowing slots to start. If waiting the full second would use up the remaining `--max-time`, the master skips the wait. A successful read with no valid timestamp establishes an empty baseline. If the startup wait expires, the master warns and permits slots to start as soon as their queue configuration is available. Dynamic pools still need a topology from the observer before their first slots can start.

If a restart reaches the control cache before the observer's first successful read, the observer may adopt that timestamp as its baseline. A marker written and removed between successful reads can also go unseen, including during observer replacement. Use the process manager's stop operation or send `SIGTERM` to the verified master PID whenever you need a confirmed drain in these windows.

When using `queue:restart`, run it with the same shared cache store and prefix as the old master's observer. The command can signal every master whose observer uses that marker. The `array` cache cannot coordinate an external command. A worker can recycle after a change in its own cache or after cache cleanup. Only the observer's control cache can trigger a cache-driven drain of the master, and it must contain a changed valid timestamp.

### Verify the replacement

With `--json`, record the old master ID and PID before draining it. Find a `master_started` event after the deployment with the new master ID and the PID the process manager now reports. Check `payload.package_version` and, in the reviewed build, `payload.started_at`. With `v0.2.0`, use the event's top-level `timestamp` and the process manager's start time because the payload omits `started_at`. An observer restart can repeat `master_started` with the same master ID and PID.

Text startup logs show a shortened master ID and slot count. They omit the package version. `composer show facum/laravel-efficient-queues` reports what is installed in the directory where you run it. If both releases report the same runtime version, verify the actual launch path as well. For the services above, `readlink -f /proc/<pid>/cwd` on Linux should resolve to the staged release directory once the replacement is running.

## Signals

| Signal | Effect |
| --- | --- |
| `SIGTERM`, `SIGINT`, `SIGQUIT` | Graceful drain. |
| `SIGUSR2` | Pause new slots and current workers. |
| `SIGCONT` | Resume slots and workers. |

The master escalates worker shutdown after `shutdown_grace_seconds`. Set it to `0` when jobs must drain indefinitely. The external process manager and container runtime must then permit the same unbounded worker drain.

After reaping the workers, the master sends the observer a shutdown message and waits about two seconds for it to exit. If the observer is still running, the master kills and reaps it. Set the external stop timeout to allow both stages. A longer external timeout does not extend the observer's internal window. A slow or blocked telemetry batch may remain unwritten even when the worker drain completes.

## Dynamic pools

Implement `PoolTopologyResolver` to give each queue its own slot count:

```php
class ApplicationPoolResolver implements \FacuM\EfficientQueues\Contracts\PoolTopologyResolver
{
    public function resolve()
    {
        return [
            ['name' => 'critical', 'connection' => 'redis', 'queue' => 'critical', 'workers' => 4],
            ['name' => 'default', 'connection' => 'redis', 'queue' => 'default', 'workers' => 2],
        ];
    }
}
```

Set `pools.resolver` to the class and run a single master for the whole topology. Replace the static per-pool service entries with one dynamic entry that omits `--queue` and `--workers`. Each master loads the entire configured resolver, so running two masters with this example starts eight critical and four default slots. Use separate configurations with disjoint resolvers if you need independent masters. The observer reads the topology immediately after it forks and refreshes it every `pools.refresh_seconds`. An invalid update leaves the last valid topology in use. Dynamic mode rejects `--once`, `--stop-when-empty`, and `--stop-when-empty-for`.

On `v0.2.0`, a positive `--max-jobs` can leave later pools waiting indefinitely. Workers in the first empty pool can hold all the reservation capacity while polling. Leave the attempt cap unset on that tag or upgrade before using it.

In the reviewed build, a positive `--max-jobs` limits attempts across the entire topology and the master rotates which pool gets the next available slot. An idle child releases its capacity after an empty iteration so another pool can try immediately. After a confirmed empty read or a custom pop callback that returns `null` without confirming empty, the same slot waits at least 100 ms before it can start again. An unconfirmed callback return does not count as evidence that the queue is empty. A longer `--rest` still applies. If a queue read throws, the affected slot uses the normal [failure backoff](#queue-connection-loss) before retrying. Keep connector reads bounded. For example, a Redis queue with `block_for=0` can hold the slot while waiting indefinitely. Without an attempt cap, idle slots keep polling their own queues.

## Health and capacity

Combine recent heartbeat, expected version, queue-age/depth trend, process-manager state, and separate broker connectivity. One failed telemetry batch is not a reason to restart a working pool.

Measure aggregate PSS/USS, private-dirty slope, CPU/fork rate, throughput/latency, connection count, retries/timeouts, and drain time. Tiny jobs can become fork-bound; separate pools by workload profile.

## Parent memory budget

If parent USS grows beyond `maximum_parent_private_delta_mb` over baseline, it drains. Repeated drains indicate a parent listener/reporter accumulating state. Investigate before increasing the budget.

## Logging

Use `--json` for independent machine-readable lines. Remote logging transports must obey fork safety. Console events are hints; telemetry is queryable history.

## Incident checklist

### Seal failures

Find eager connections, add laziness/sanitizers, and keep strict mode enabled.

### Savings disappear

Compare PSS, USS, and private dirty; find mutated preloaded graphs or extensions touching most pages; split preload profiles.

### Jobs remain reserved after hard failure

Check backend visibility/retry-after, keep the effective job/worker timeout several seconds shorter, and verify idempotency before forced retry. `SIGKILL`, OOM, and host loss cannot clean up. A job body may commit before acknowledgement fails, so a later retry can legitimately execute the body again.

### One child is killed by OOM

Inspect the cgroup's `memory.events`, confirm whether `oom_kill` or `oom_group_kill` increased, and verify the slot is replaced. With `memory.oom.group=0`, the kernel may select one allocating child and leave the pool alive; victim choice is still a kernel decision. With group killing enabled, expect the external supervisor to replace the complete master cgroup.

Do not infer a memory benchmark from `memory.current` after an OOM. Use aggregate PSS samples for memory comparisons.

### Dashboard is stale while jobs run

Check observer warnings, configured telemetry connection, migrations, and retention. Execution is designed to survive storage outage.
