# Operations

## Supervisor

Run one externally supervised master per pool:

```ini
[program:efficient-queues-critical]
process_name=%(program_name)s
command=php /var/www/html/artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3
directory=/var/www/html
autostart=true
autorestart=true
startsecs=2
startretries=3
numprocs=1
stopasgroup=true
killasgroup=true
stopsignal=TERM
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
```

`stopwaitsecs` should exceed the longest allowed job plus shutdown overhead.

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
ExecStart=/usr/bin/php artisan queue:cow-work redis --queue=critical,default --workers=16 --sleep=1 --timeout=90 --tries=3
ExecReload=/usr/bin/php artisan queue:restart
Restart=always
RestartSec=2
KillMode=control-group
KillSignal=SIGTERM
TimeoutStopSec=120
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

`KillMode=control-group` prevents orphaned children after a failed stop.

## Containers and Kubernetes

Use one master as the primary workload and an init process for unexpected orphans. Security profiles must permit fork/clone, Unix socket pairs, signals, and reads from owned `/proc` memory files.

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
```

Set `terminationGracePeriodSeconds` above package shutdown grace and expected job duration.

## Deploys

Loaded PHP classes cannot hot-reload. A deploy should atomically place code, run backward-compatible migrations, send `queue:restart` or `SIGTERM`, wait for drain, start the new release, and confirm reported versions.

`queue:restart` needs a cache visible to the observer. The `array` cache cannot coordinate an external command; use shared Redis/database/Memcached in production.

## Signals

| Signal | Effect |
| --- | --- |
| `SIGTERM`, `SIGINT`, `SIGQUIT` | Graceful drain. |
| `SIGUSR2` | Pause new slots and current workers. |
| `SIGCONT` | Resume slots and workers. |

The master escalates after `shutdown_grace_seconds`.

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

Check backend visibility/retry-after, keep job timeout shorter where required, and verify idempotency before forced retry. `SIGKILL`, OOM, and host loss cannot clean up.

### Dashboard is stale while jobs run

Check observer warnings, configured telemetry connection, migrations, and retention. Execution is designed to survive storage outage.
