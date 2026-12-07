<?php

namespace FacuM\EfficientQueues\Process;

use DateTimeImmutable;
use FacuM\EfficientQueues\Contracts\PoolTopologyResolver;
use FacuM\EfficientQueues\Events\ObserverBooting;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Telemetry\NullTelemetryStore;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;

class ObserverRunner
{
    private $application;
    private $factory;
    private $poolResolver;
    private $poolTopology;
    private $lastPoolTopologyHash;

    public function __construct(
        $application,
        TelemetryStoreFactory $factory,
        PoolTopologyResolver $poolResolver = null,
        PoolTopology $poolTopology = null
    )
    {
        $this->application = $application;
        $this->factory = $factory;
        $this->poolResolver = $poolResolver;
        $this->poolTopology = $poolTopology ?: new PoolTopology();
    }

    public function run($masterId, IpcChannel $channel)
    {
        $this->setProcessTitle('efficient-queue: observer');
        $this->dispatch(new ObserverBooting($masterId, getmypid()));
        $store = $this->resolveStore($channel);
        $telemetryEnabled = !$store instanceof NullTelemetryStore;
        $batch = array();
        $running = true;
        $lastFlush = microtime(true);
        $lastRestartCheck = 0;
        $lastDepthCheck = 0;
        $lastPrune = 0;
        $lastPoolRefresh = 0;
        $restartBaseline = null;
        $hasRestartBaseline = false;
        $sentRestartBaseline = false;
        $pendingRestart = null;
        $queueContext = array();
        $flushInterval = max(0.01, ((int) $this->config('telemetry.flush_interval_milliseconds', 250)) / 1000);
        $batchSize = max(1, (int) $this->config('telemetry.batch_size', 100));

        $channel->send('observer_ready', array('master_id' => $masterId));

        while ($running) {
            $read = array($channel->stream());
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 200000);

            foreach ($channel->receive() as $event) {
                if ($event['type'] === 'observer_shutdown') {
                    $running = false;
                    continue;
                }
                if ($event['type'] === 'master_started') {
                    $queueContext = isset($event['payload']) ? $event['payload'] : array();
                }
                if ($event['type'] === 'pool_topology_updated') {
                    $queueContext['pools'] = isset($event['payload']['pools'])
                        ? $event['payload']['pools']
                        : array();
                }
                if ($telemetryEnabled) {
                    $batch[] = $event;
                }
            }

            if (!$running || $channel->isEof()) {
                break;
            }

            $now = microtime(true);
            if ($this->poolResolver && ($lastPoolRefresh === 0 ||
                ($now - $lastPoolRefresh) >= $this->poolRefreshSeconds())) {
                $this->refreshPools($channel);
                $lastPoolRefresh = $now;
            }
            if ($batch && (count($batch) >= $batchSize || ($now - $lastFlush) >= $flushInterval)) {
                $this->flush($store, $batch, $channel);
                $batch = array();
                $lastFlush = $now;
            }

            if (($now - $lastRestartCheck) >= 1) {
                $restartRead = $this->readRestartMarker();
                if ($restartRead !== null) {
                    $restartValue = $restartRead['value'];
                    if (!$hasRestartBaseline) {
                        $restartBaseline = $restartValue;
                        $hasRestartBaseline = true;
                    } elseif ($pendingRestart === null && $restartValue !== null && $restartValue !== $restartBaseline) {
                        $pendingRestart = $restartValue;
                    }
                }
                if ($hasRestartBaseline && !$sentRestartBaseline) {
                    $sentRestartBaseline = $channel->send('restart_baseline', array('value' => $restartBaseline));
                }
                if ($sentRestartBaseline && $pendingRestart !== null &&
                    $channel->send('restart_requested', array('current' => $pendingRestart))) {
                    $restartBaseline = $pendingRestart;
                    $pendingRestart = null;
                }
                $lastRestartCheck = $now;
            }

            if ($telemetryEnabled && $queueContext && ($now - $lastDepthCheck) >= 5) {
                $depthEvents = $this->queueDepthEvents($masterId, $queueContext);
                if ($depthEvents) {
                    $this->flush($store, $depthEvents, $channel);
                }
                $lastDepthCheck = $now;
            }

            if ($telemetryEnabled && ($now - $lastPrune) >= 3600) {
                $this->prune($store, $channel);
                $lastPrune = $now;
            }

        }

        if ($batch) {
            $this->flush($store, $batch, $channel);
        }

        return 0;
    }

    private function readRestartMarker()
    {
        try {
            $value = $this->application->make('cache')->get('illuminate:queue:restart');
        } catch (\Throwable $exception) {
            return null;
        }

        // Laravel writes a Unix timestamp.
        if (is_int($value) && $value >= 0) {
            return array('value' => $value);
        }
        if (is_string($value) && (string) (int) $value === $value && (int) $value >= 0) {
            return array('value' => (int) $value);
        }

        // The read succeeded, but there is no valid marker. Only a failed read returns null.
        return array('value' => null);
    }

    private function resolveStore(IpcChannel $channel)
    {
        try {
            return $this->factory->make();
        } catch (\Throwable $exception) {
            $channel->send('observer_error', array(
                'operation' => 'initialize_store',
                'exception_class' => get_class($exception),
                'exception_message' => $this->truncate($exception->getMessage()),
            ));
            return new NullTelemetryStore();
        }
    }

    private function refreshPools(IpcChannel $channel)
    {
        try {
            $pools = array_values($this->poolTopology->normalize(
                $this->poolResolver->resolve(),
                $this->application['config']->get('queue.default')
            ));
            $encoded = json_encode($pools);
            if ($encoded === false) {
                throw new \InvalidArgumentException('Pool topology must be JSON serializable.');
            }
            $hash = sha1($encoded);
            if ($hash === $this->lastPoolTopologyHash) {
                return;
            }

            if (!$channel->send('pool_topology', array('pools' => $pools))) {
                throw new \RuntimeException('Unable to send the pool topology to the master.');
            }
            $this->lastPoolTopologyHash = $hash;
        } catch (\Throwable $exception) {
            $channel->send('observer_error', array(
                'operation' => 'resolve_pool_topology',
                'exception_class' => get_class($exception),
                'exception_message' => $this->truncate($exception->getMessage()),
            ));
        }
    }

    private function poolRefreshSeconds()
    {
        return max(0.1, (float) $this->application['config']->get(
            'efficient-queues.pools.refresh_seconds',
            5
        ));
    }

    private function dispatch($event)
    {
        if ($this->application->bound('events')) {
            $this->application->make('events')->dispatch($event);
        }
    }

    private function flush($store, array $events, IpcChannel $channel)
    {
        try {
            $store->persist($events);
        } catch (\Throwable $exception) {
            $channel->send('observer_error', array(
                'operation' => 'persist',
                'dropped_events' => count($events),
                'exception_class' => get_class($exception),
                'exception_message' => $this->truncate($exception->getMessage()),
            ));
        }
    }

    private function prune($store, IpcChannel $channel)
    {
        try {
            $days = max(1, (int) $this->config('telemetry.retention_days', 7));
            $before = new DateTimeImmutable('-' . $days . ' days');
            $store->prune($before);
        } catch (\Throwable $exception) {
            $channel->send('observer_error', array(
                'operation' => 'prune',
                'exception_class' => get_class($exception),
                'exception_message' => $this->truncate($exception->getMessage()),
            ));
        }
    }

    private function queueDepthEvents($masterId, array $context)
    {
        $events = array();
        if (isset($context['pools']) && is_array($context['pools'])) {
            foreach ($context['pools'] as $pool) {
                if (!is_array($pool)) {
                    continue;
                }
                $events = array_merge($events, $this->poolDepthEvents($masterId, $pool));
            }

            return $events;
        }

        $connectionName = isset($context['connection']) ? $context['connection'] : null;
        $queueList = isset($context['queues']) ? $context['queues'] : null;
        $queues = $queueList ? explode(',', $queueList) : array(null);

        try {
            $connection = $this->application->make('queue')->connection($connectionName);
            foreach ($queues as $queue) {
                $queue = $queue === null ? null : trim($queue);
                $events[] = array(
                    'type' => 'queue_depth',
                    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                    'pid' => getmypid(),
                    'payload' => array(
                        'master_id' => $masterId,
                        'connection' => $connectionName,
                        'queue' => $queue,
                        'depth' => $connection->size($queue),
                        'approximate' => in_array($this->queueDriver($connectionName), array('sqs'), true),
                    ),
                );
            }
        } catch (\Throwable $exception) {
            return array();
        }

        return $events;
    }

    private function poolDepthEvents($masterId, array $pool)
    {
        $events = array();
        $connectionName = isset($pool['connection']) ? $pool['connection'] : null;
        $queueList = isset($pool['queue']) ? $pool['queue'] : null;

        try {
            $connection = $this->application->make('queue')->connection($connectionName);
            foreach (explode(',', (string) $queueList) as $queue) {
                $queue = trim($queue);
                if ($queue === '') {
                    continue;
                }
                $events[] = array(
                    'type' => 'queue_depth',
                    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                    'pid' => getmypid(),
                    'payload' => array(
                        'master_id' => $masterId,
                        'pool' => isset($pool['name']) ? $pool['name'] : null,
                        'connection' => $connectionName,
                        'queue' => $queue,
                        'depth' => $connection->size($queue),
                        'approximate' => in_array($this->queueDriver($connectionName), array('sqs'), true),
                    ),
                );
            }
        } catch (\Throwable $exception) {
            return array();
        }

        return $events;
    }

    private function queueDriver($connectionName)
    {
        $name = $connectionName ?: $this->application['config']->get('queue.default');
        return $this->application['config']->get('queue.connections.' . $name . '.driver');
    }

    private function config($key, $default)
    {
        return $this->application['config']->get('efficient-queues.' . $key, $default);
    }

    private function truncate($message)
    {
        return substr((string) $message, 0, 2048);
    }

    private function setProcessTitle($title)
    {
        if (function_exists('cli_set_process_title')) {
            @cli_set_process_title($title);
        }
    }
}
