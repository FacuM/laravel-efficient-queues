<?php

namespace FacuM\EfficientQueues\Tests\Compatibility;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\EfficientQueuesServiceProvider;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class CompatibilityDisconnectingQueueConnector
{
    public function connect(array $config)
    {
        return new CompatibilityDisconnectingQueue();
    }
}

class CompatibilityDisconnectingQueue
{
    private $connectionName;

    public function setContainer($container)
    {
        return $this;
    }

    public function setConnectionName($name)
    {
        $this->connectionName = $name;

        return $this;
    }

    public function getConnectionName()
    {
        return $this->connectionName;
    }

    public function pop($queue = null, $index = 0)
    {
        throw new RuntimeException('MySQL server has gone away');
    }
}

class CompatibilitySmokeTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return array(EfficientQueuesServiceProvider::class);
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('efficient-queues.telemetry.enabled', false);
        $app['config']->set('efficient-queues.dashboard.enabled', false);
    }

    public function testPackageRegistersItsCommandsAndInstalledWorkerOptions()
    {
        $commands = $this->app->make('Illuminate\\Contracts\\Console\\Kernel')->all();
        $this->assertArrayHasKey('queue:cow-work', $commands);
        $this->assertArrayHasKey('efficient-queues:prune', $commands);

        $options = new CommandOptions(array(
            'name' => 'compatibility',
            'memory' => 96,
            'timeout' => 15,
            'sleep' => 1,
            'tries' => 3,
            'force' => false,
            'stop_when_empty' => true,
        ));
        $native = (new WorkerOptionsFactory())->make($options);

        $this->assertSame(96, $native->memory);
        $this->assertSame(15, $native->timeout);
        $this->assertSame(3, $native->maxTries);
    }

    public function testMaintenanceBlocksEmptyProbesUnlessForced()
    {
        $probePath = tempnam(sys_get_temp_dir(), 'efficient-queues-compat-probe-');
        $this->app['queue']->addConnector('empty-probe', function () use ($probePath) {
            return new class($probePath) extends CompatibilityDisconnectingQueueConnector {
                private $path;

                public function __construct($path)
                {
                    $this->path = $path;
                }

                public function connect(array $config)
                {
                    return new class($this->path) extends CompatibilityDisconnectingQueue {
                        private $path;

                        public function __construct($path)
                        {
                            $this->path = $path;
                        }

                        public function pop($queue = null, $index = 0)
                        {
                            file_put_contents($this->path, "pop\n", FILE_APPEND | LOCK_EX);
                            if (is_file($this->path . '.restart')) {
                                app('cache')->put('illuminate:queue:restart', 123, 60);
                            }
                            return null;
                        }
                    };
                }
            };
        });
        $this->app['config']->set('queue.connections.empty-probe', array(
            'driver' => 'empty-probe', 'queue' => 'default',
        ));
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $options = array(
            'connection' => 'empty-probe',
            '--sleep' => 0,
            '--max-time' => 3,
            '--json' => true,
            '--no-interaction' => true,
        );

        try {
            $kernel->call('down');
            foreach (array('--stop-when-empty' => true, '--stop-when-empty-for' => 1) as $flag => $value) {
                file_put_contents($probePath, '');
                $arguments = $options + array($flag => $value);
                $this->assertSame(0, $kernel->call('queue:cow-work', $arguments));
                $this->assertSame('', file_get_contents($probePath));
                $output = $kernel->output();
                $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);

                $this->assertSame(0, $kernel->call('queue:cow-work', $arguments + array('--force' => true)));
                $this->assertNotSame('', file_get_contents($probePath));
                $output = $kernel->output();
                $this->assertNotFalse(strpos($output, '"reason":"queue_empty"'), $output);
            }

            $native = (new WorkerOptionsFactory())->make(new CommandOptions(array()));
            $forcedEmpty = $options + array('--stop-when-empty' => true, '--force' => true);
            if (property_exists($native, 'stopWhenEmpty')) {
                $this->assertSame(0, $kernel->call('queue:cow-work', $forcedEmpty + array('--memory' => 1)));
                $output = $kernel->output();
                $this->assertNotFalse(strpos($output, '"exit_code":12'), $output);
                $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);
            }

            touch($probePath . '.restart');
            $this->app['queue.worker']->setCache($this->app['cache.store']);
            $this->assertSame(0, $kernel->call('queue:cow-work', $forcedEmpty));
            $output = $kernel->output();
            $this->assertNotFalse(strpos($output, '"reason":"queue_restart"'), $output);
        } finally {
            $kernel->call('up');
            @unlink($probePath);
            @unlink($probePath . '.restart');
        }
    }

    public function testLostQueueConnectionUsesBoundedRestartsAcrossLaravelVersions()
    {
        $this->app['queue']->addConnector('disconnecting', function () {
            return new CompatibilityDisconnectingQueueConnector();
        });
        $this->app['config']->set('queue.connections.disconnecting', array(
            'driver' => 'disconnecting',
            'queue' => 'default',
        ));
        $this->app['config']->set('efficient-queues.process.connection_failure_backoff_seconds', 0.1);
        $this->app['config']->set('efficient-queues.process.connection_failure_backoff_max_seconds', 0.5);

        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $startedAt = microtime(true);
        $status = $kernel->call('queue:cow-work', array(
            'connection' => 'disconnecting',
            '--workers' => 1,
            '--sleep' => 0,
            '--max-time' => 2,
            '--json' => true,
            '--no-interaction' => true,
        ));
        $elapsed = microtime(true) - $startedAt;
        $output = $kernel->output();
        preg_match_all('/"type":"worker_spawned"/', $output, $matches);

        $this->assertSame(0, $status, $output);
        $this->assertGreaterThanOrEqual(2, $elapsed);
        $this->assertNotFalse(strpos($output, '"state":"connection_lost"'));
        $this->assertGreaterThanOrEqual(2, count($matches[0]));
        $this->assertLessThanOrEqual(6, count($matches[0]), 'Connection loss caused an unbounded fork loop.');
        $this->assertNotFalse(strpos($output, '"reason":"max_time"'));
    }
}
