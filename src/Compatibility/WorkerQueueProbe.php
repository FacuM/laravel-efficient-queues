<?php

namespace FacuM\EfficientQueues\Compatibility;

use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Queue;

/**
 * Observe the worker's actual queue reads, including exceptions Laravel handles internally.
 */
class WorkerQueueProbe extends QueueManager
{
    private $manager;
    private $expectedQueues;
    private $emptyQueues = array();
    private $startedAt;
    private $outcome;
    private $connection;
    private $defaultQueue;
    private $insidePopCallback = false;

    public function __construct($application, QueueManager $manager, $queue)
    {
        parent::__construct($application);
        $this->manager = $manager;
        $this->expectedQueues = array_count_values(explode(',', (string) $queue));
    }

    public function connection($name = null)
    {
        $connection = $this->manager->connection($name);
        if ($this->insidePopCallback) {
            return $connection === $this->connection ? $this->observePops($connection) : $connection;
        }

        $this->emptyQueues = array();
        $this->outcome = null;
        $this->startedAt = microtime(true);
        $this->connection = $connection;
        $this->defaultQueue = $this->app['config']->get('queue.connections.' . ($name ?: $this->getDefaultDriver()) . '.queue');

        return $this->observePops($connection);
    }

    public function observeCustomPop($worker, $application)
    {
        if (!method_exists($worker, 'popUsing')) {
            return;
        }

        // Laravel exposes registration, but no getter for the callback selected by the worker.
        $registered = function () {
            $name = $this->name ?? '';

            return array($name, static::$popCallbacks[$name] ?? null);
        };
        list($name, $callback) = $registered->call($worker);
        if ($callback === null) {
            return;
        }

        $worker::popUsing($name, function (...$arguments) use ($callback, $application) {
            $manager = $application->make('queue');
            $this->insidePopCallback = true;
            try {
                $application->instance('queue', $this);
                Queue::clearResolvedInstance('queue');

                return $callback(...$arguments);
            } catch (\Throwable $exception) {
                $this->outcome = 'error';
                throw $exception;
            } finally {
                $this->insidePopCallback = false;
                $application->instance('queue', $manager);
                Queue::clearResolvedInstance('queue');
            }
        });
    }

    private function observePops($connection)
    {
        return new class($connection, function ($outcome, $queue) {
            if ($outcome === 'empty') {
                $key = (string) (($queue === null || $queue === '') ? $this->defaultQueue : $queue);
                $this->emptyQueues[$key] = ($this->emptyQueues[$key] ?? 0) + 1;
            } elseif ($this->outcome !== 'error') {
                $this->outcome = $outcome;
            }
        }) {
            private $connection;
            private $observe;

            public function __construct($connection, callable $observe)
            {
                $this->connection = $connection;
                $this->observe = $observe;
            }

            public function pop(...$arguments)
            {
                $queue = $arguments[0] ?? null;
                try {
                    $job = $this->connection->pop(...$arguments);
                } catch (\Throwable $exception) {
                    ($this->observe)('error', $queue);
                    throw $exception;
                }
                ($this->observe)($job === null ? 'empty' : 'job', $queue);

                return $job;
            }

            public function __call($method, array $arguments)
            {
                return $this->connection->{$method}(...$arguments);
            }
        };
    }

    public function isDownForMaintenance()
    {
        return $this->manager->isDownForMaintenance();
    }

    public function getPausedQueues($connection, $queues)
    {
        return $this->manager->getPausedQueues($connection, $queues);
    }

    public function emptySince()
    {
        if ($this->outcome !== null) {
            return null;
        }
        foreach ($this->expectedQueues as $queue => $count) {
            if (($this->emptyQueues[$queue] ?? 0) < $count) {
                return null;
            }
        }

        return $this->startedAt;
    }

    public function outcome()
    {
        return $this->outcome;
    }
}
