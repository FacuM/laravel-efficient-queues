<?php

namespace FacuM\EfficientQueues\Tests\Compatibility;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\Contracts\PoolTopologyResolver;
use FacuM\EfficientQueues\EfficientQueuesServiceProvider;
use FacuM\EfficientQueues\Events\ChildFinished;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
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

class CompatibilitySlowJob implements ShouldQueue
{
    public $timeout = 1;
    private $path;

    public function __construct($path)
    {
        $this->path = $path;
    }

    public function handle()
    {
        file_put_contents($this->path, 'started');
        sleep(3);
        file_put_contents($this->path, 'finished');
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
        $this->app['events']->listen(ChildFinished::class, function () use ($probePath) {
            file_put_contents($probePath . '.finished', "finished\n", FILE_APPEND | LOCK_EX);
        });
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
                            if (is_file($this->path . '.clear')) {
                                app('cache')->forget('illuminate:queue:restart');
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
            $this->assertSame(0, $kernel->call('queue:cow-work', $options + array('--once' => true)));
            $output = $kernel->output();
            $this->assertNotFalse(strpos($output, '"reason":"once_skipped"'), $output);
            $this->assertFalse(strpos($output, '"type":"job_started"'), $output);
            $this->assertSame('', file_get_contents($probePath));
            $this->assertSame("finished\n", file_get_contents($probePath . '.finished'));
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

            $this->app['queue.worker']->setCache($this->app['cache.store']);
            if (class_exists('Illuminate\\Queue\\WorkerStopReason')) {
                app('cache')->put('illuminate:queue:restart', 321, 60);
                touch($probePath . '.clear');
                $this->assertSame(0, $kernel->call('queue:cow-work', $forcedEmpty + array('--rest' => 1)));
                $output = $kernel->output();
                $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);
                unlink($probePath . '.clear');
            }

            // The array store changes in the worker only. Its native restart recycles the slot.
            touch($probePath . '.restart');
            $this->assertSame(0, $kernel->call('queue:cow-work', $forcedEmpty + array('--rest' => 1)));
            $output = $kernel->output();
            $this->assertGreaterThanOrEqual(2, substr_count($output, '"type":"worker_spawned"'), $output);
            $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);
        } finally {
            $kernel->call('up');
            @unlink($probePath);
            @unlink($probePath . '.restart');
            @unlink($probePath . '.clear');
            @unlink($probePath . '.finished');
        }
    }

    public function testTimedRunHonorsLoopingVetoAndNativeTimeout()
    {
        $dbPath = tempnam(sys_get_temp_dir(), 'efficient-queues-compat-db-');
        $jobPath = tempnam(sys_get_temp_dir(), 'efficient-queues-compat-job-');
        $this->app['config']->set('database.connections.compat', array(
            'driver' => 'sqlite', 'database' => $dbPath, 'prefix' => '',
        ));
        $this->app['config']->set('queue.connections.compat', array(
            'driver' => 'database', 'connection' => 'compat', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 30,
        ));
        $database = $this->app['db']->connection('compat');
        $database->getSchemaBuilder()->create('jobs', function ($table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->text('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $this->app['queue']->connection('compat')->push(new CompatibilitySlowJob($jobPath));
        $veto = true;
        $stopBeforePop = false;
        $this->app['events']->listen('Illuminate\\Queue\\Events\\Looping', function () use (&$veto, &$stopBeforePop, $jobPath) {
            if ($veto) {
                return false;
            }
            if ($stopBeforePop) {
                posix_kill(posix_getppid(), SIGTERM);
                $worker = $this->app['queue.worker'];
                $deadline = microtime(true) + 3;
                while (!$worker->shouldQuit && microtime(true) < $deadline) {
                    usleep(10000);
                }
                if ($worker->shouldQuit) {
                    file_put_contents($jobPath . '.term', 'handled');
                }
            }
        });
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $args = array(
            'connection' => 'compat', '--stop-when-empty-for' => 1, '--sleep' => 0,
            '--max-time' => 2, '--max-jobs' => 1, '--json' => true, '--no-interaction' => true,
        );
        try {
            $this->assertSame(0, $kernel->call('queue:cow-work', $args + array('--force' => true)));
            $this->assertNotFalse(strpos($kernel->output(), '"reason":"max_time"'), $kernel->output());
            // The seal purges the connection. Older Illuminate builders do not reconnect through an old instance.
            $database = $this->app['db']->connection('compat');
            $this->assertNull($database->table('jobs')->value('reserved_at'));
            $this->assertSame(0, (int) $database->table('jobs')->value('attempts'));
            $this->assertSame('', file_get_contents($jobPath));

            $veto = false;
            $native = (new WorkerOptionsFactory())->make(new CommandOptions(array()));
            if (!property_exists($native, 'stopWhenEmpty')) {
                $stopBeforePop = true;
                $this->assertSame(0, $kernel->call('queue:cow-work', array_merge($args, array('--max-time' => 5))));
                $this->assertSame('handled', file_get_contents($jobPath . '.term'));
                $this->assertNotFalse(strpos($kernel->output(), '"reason":"sigterm"'), $kernel->output());
                $database = $this->app['db']->connection('compat');
                $this->assertNull($database->table('jobs')->value('reserved_at'));
                $this->assertSame(0, (int) $database->table('jobs')->value('attempts'));
                $this->assertSame('', file_get_contents($jobPath));
                $stopBeforePop = false;
            }

            $this->assertSame(0, $kernel->call('queue:cow-work', array_merge($args, array(
                '--max-time' => 10, '--timeout' => 15,
            ))));
            $this->assertSame('started', file_get_contents($jobPath));
            $output = $kernel->output();
            $this->assertNotFalse(strpos($output, '"exit_signal":' . SIGKILL), $output);
            $this->assertNotFalse(strpos($output, '"reason":"max_jobs"'), $output);
        } finally {
            $this->app['db']->purge('compat');
            @unlink($dbPath);
            @unlink($jobPath);
            @unlink($jobPath . '.term');
        }
    }

    public function testCustomPopMustReadTheQueueBeforeItCanConfirmEmpty()
    {
        foreach (array(
            array(function () { return Queue::connection('sync')->pop('default'); }, 'once_skipped', 'max_time', true),
            array(function () { return app('queue')->connection('sync')->pop(); }, 'once_skipped', 'max_time', true),
            array(function ($pop, $queue) { return $pop($queue); }, 'once_completed', 'queue_empty'),
            array(function () { return null; }, 'once_skipped', 'max_time', true, array('--stop-when-empty-for' => 1)),
            array(function ($pop, $queue) {
                $pop($queue);
                throw new RuntimeException('Custom pop aborted after its read.');
            }, 'fatal', 'max_time'),
        ) as $case) {
            $this->assertCustomPopOutcome(...$case);
        }
    }

    public function testCappedDynamicPoolPacesUnconfirmedCallbackReturns()
    {
        $worker = $this->app['queue.worker'];
        if (!method_exists($worker, 'popUsing')) {
            $this->markTestSkipped('The installed Laravel Worker has no custom pop callbacks.');
        }
        $this->app->instance('test.custom-pop-pool', new class implements PoolTopologyResolver {
            public function resolve()
            {
                return array(array('name' => 'idle', 'connection' => 'sync', 'queue' => 'default', 'workers' => 1));
            }
        });
        $this->app['config']->set('efficient-queues.pools.resolver', 'test.custom-pop-pool');
        $name = 'capped-custom-pop';
        $worker->setName($name);
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        try {
            foreach (array(
                function () { return Queue::connection('sync')->pop('default'); },
                function () { return null; },
            ) as $callback) {
                $worker::popUsing($name, $callback);
                $status = $kernel->call('queue:cow-work', array(
                    '--max-jobs' => 1, '--max-time' => 2, '--sleep' => 0, '--rest' => 0,
                    '--json' => true, '--no-interaction' => true,
                ));
                $output = $kernel->output();
                $this->assertSame(0, $status, $output);
                $starts = substr_count($output, '"type":"worker_spawned"');
                $this->assertGreaterThanOrEqual(2, $starts, $output);
                $this->assertLessThanOrEqual(21, $starts, $output);
                $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);
                $this->assertSame(0, substr_count($output, '"type":"job_started"'), $output);
                $this->assertSame(0, substr_count($output, '"code":"unconfirmed_custom_pop"'), $output);
            }
        } finally {
            $worker::popUsing($name, null);
            $worker->setName(null);
        }
    }

    public function testCustomPopCanInspectTheConnectedManager()
    {
        $this->assertCustomPopOutcome(function ($pop, $queue) {
            $connected = Queue::connected('sync');

            return $connected ? $pop($queue) : null;
        }, 'once_completed', 'queue_empty');
    }

    public function testCustomPopCanPassTheRealDriverToTypedHelpers()
    {
        $check = function (QueueContract $connection) {
            if (!$connection instanceof SyncQueue || $connection !== app('queue')->connection('sync')) {
                throw new RuntimeException('The callback expected the original sync driver.');
            }
        };
        $this->assertCustomPopOutcome(function ($pop, $queue) use ($check) {
            $check(Queue::connection('sync'));

            return $pop($queue);
        }, 'once_completed', 'queue_empty');
    }

    private function assertCustomPopOutcome(
        callable $pop,
        $once,
        $stop,
        $unconfirmed = false,
        array $stopOptions = array('--stop-when-empty' => true)
    )
    {
        $worker = $this->app['queue.worker'];
        if (!method_exists($worker, 'popUsing')) {
            $this->markTestSkipped('The installed Laravel Worker has no custom pop callbacks.');
        }
        $name = 'compatibility-probe';
        $worker->setName($name);
        $this->app['config']->set('queue.connections.sync.queue', 'default');
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $args = array(
            'connection' => 'sync', '--queue' => 'default', '--sleep' => 0, '--max-time' => 2,
            '--json' => true, '--no-interaction' => true,
        );
        try {
            $worker::popUsing($name, $pop);
            $exit = $kernel->call('queue:cow-work', $args + array('--once' => true));
            $output = $kernel->output();
            $this->assertSame($once === 'fatal' ? 1 : 0, $exit, $output);
            $this->assertNotFalse(strpos($output, '"reason":"' . $once . '"'), $output);
            $this->assertSame(0, substr_count($output, '"code":"unconfirmed_custom_pop"'), $output);

            $exit = $kernel->call('queue:cow-work', $args + $stopOptions);
            $output = $kernel->output();
            $this->assertSame(0, $exit, $output);
            $this->assertNotFalse(strpos($output, '"reason":"' . $stop . '"'), $output);
            $this->assertSame($unconfirmed ? 1 : 0, substr_count($output, '"code":"unconfirmed_custom_pop"'), $output);
            if ($unconfirmed) {
                $this->assertLessThanOrEqual(3, substr_count($output, '"type":"worker_spawned"'), $output);
            }
        } finally {
            $worker::popUsing($name, null);
            $worker->setName(null);
        }
    }

    public function testAQueueReadErrorDoesNotCountAsEmpty()
    {
        $this->registerReadErrorConnector();
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $args = array(
            'connection' => 'read-error', '--queue' => 'empty,failed', '--sleep' => 0,
            '--max-time' => 2, '--json' => true, '--no-interaction' => true,
        );
        $this->assertSame(0, $kernel->call('queue:cow-work', $args + array('--stop-when-empty' => true)));
        $this->assertNotFalse(strpos($kernel->output(), '"reason":"max_time"'), $kernel->output());
        $this->assertSame(1, $kernel->call('queue:cow-work', $args + array('--once' => true)));
        $this->assertNotFalse(strpos($kernel->output(), '"reason":"fatal"'), $kernel->output());
    }

    public function testCappedDynamicPoolsBackOffReadErrorsButKeepProbingEmptyQueues()
    {
        $this->registerReadErrorConnector();
        $this->app->instance('test.read-error-pools', new class implements PoolTopologyResolver {
            public function resolve()
            {
                return array(
                    array('name' => 'failing', 'connection' => 'read-error', 'queue' => 'failed', 'workers' => 1),
                    array('name' => 'idle', 'connection' => 'read-error', 'queue' => 'empty', 'workers' => 1),
                );
            }
        });
        $this->app['config']->set('efficient-queues.pools.resolver', 'test.read-error-pools');
        $this->app['config']->set('efficient-queues.process.connection_failure_backoff_seconds', 10);
        $kernel = $this->app->make('Illuminate\\Contracts\\Console\\Kernel');
        $status = $kernel->call('queue:cow-work', array(
            '--max-jobs' => 1, '--max-time' => 3, '--sleep' => 0, '--json' => true, '--no-interaction' => true,
        ));
        $output = $kernel->output();
        $this->assertSame(0, $status, $output);
        $this->assertSame(1, preg_match_all('/"type":"worker_spawned"[^\n]+"pool":"failing"/', $output), $output);
        $idleStarts = preg_match_all('/"type":"worker_spawned"[^\n]+"pool":"idle"/', $output);
        $this->assertGreaterThanOrEqual(2, $idleStarts, $output);
        $this->assertLessThanOrEqual(31, $idleStarts, $output);
        $this->assertNotFalse(strpos($output, '"reason":"max_time"'), $output);
    }

    private function registerReadErrorConnector()
    {
        $this->app['queue']->addConnector('read-error', function () {
            return new class extends CompatibilityDisconnectingQueueConnector {
                public function connect(array $config)
                {
                    return new class extends CompatibilityDisconnectingQueue {
                        public function pop($queue = null, $index = 0)
                        {
                            if ($queue === 'empty') {
                                return null;
                            }
                            throw new RuntimeException('Synthetic queue read failure');
                        }
                    };
                }
            };
        });
        $this->app['config']->set('queue.connections.read-error', array('driver' => 'read-error'));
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
