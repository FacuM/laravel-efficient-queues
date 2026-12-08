<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\Contracts\ForkSanitizer;
use FacuM\EfficientQueues\Events\ChildBooting;
use FacuM\EfficientQueues\Events\ChildFinished;
use FacuM\EfficientQueues\Events\MasterStopping;
use FacuM\EfficientQueues\Events\ObserverBooting;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Process\CowMaster;
use FacuM\EfficientQueues\Tests\Fixtures\LifecycleJob;
use FacuM\EfficientQueues\Tests\Fixtures\BlockingJob;
use FacuM\EfficientQueues\Tests\Fixtures\DisconnectingQueueConnector;
use FacuM\EfficientQueues\Tests\Fixtures\FilePoolTopologyResolver;
use FacuM\EfficientQueues\Tests\Fixtures\RecordingJob;
use FacuM\EfficientQueues\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;

class ProcessLifecycleTest extends TestCase
{
    private $databasePath;
    private $telemetryPath;
    private $outputPath;
    private $poolTopologyPath;
    private $releasePath;

    protected function setUp(): void
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-db-');
        $this->telemetryPath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-telemetry-');
        $this->outputPath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-output-');
        $this->poolTopologyPath = tempnam(sys_get_temp_dir(), 'efficient-queues-pools-');
        $this->releasePath = $this->outputPath . '.release';
        parent::setUp();

        $this->app['config']->set('database.default', 'sqlite');
        $this->app['config']->set('database.connections.sqlite', array(
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ));
        $this->app['config']->set('database.connections.telemetry', array(
            'driver' => 'sqlite',
            'database' => $this->telemetryPath,
            'prefix' => '',
        ));
        $this->app['config']->set('queue.failed.driver', null);
        $this->app['config']->set('queue.connections.database.retry_after', 5);
        $this->app['config']->set('efficient-queues.telemetry.enabled', true);
        $this->app['config']->set('efficient-queues.telemetry.connection', 'telemetry');
        $this->app['config']->set('efficient-queues.process.shutdown_grace_seconds', 3);
        $this->app['db']->purge('sqlite');

        Schema::create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Artisan::call('migrate', array('--database' => 'telemetry', '--force' => true));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->databasePath);
        @unlink($this->telemetryPath);
        @unlink($this->outputPath);
        @unlink($this->outputPath . '.sigkill.marker');
        @unlink($this->outputPath . '.php-oom.marker');
        @unlink($this->poolTopologyPath);
        @unlink($this->releasePath);
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->outputPath . '.cache');
    }

    public function testMaximumJobsIsGlobalAcrossConcurrentSlots()
    {
        for ($index = 0; $index < 5; $index++) {
            Bus::dispatch(new RecordingJob($this->outputPath));
        }

        $status = $this->runWorker(array('--workers' => 2, '--max-jobs' => 2));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertCount(2, $this->outputLines());
        $this->assertSame(2, $this->telemetry()->table('efficient_queue_job_runs')->count());
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testAnOversizedFailureStillCountsAsOneAttempt()
    {
        $this->app['config']->set('efficient-queues.process.event_max_bytes', 1024);
        Bus::dispatch(new LifecycleJob('long-error', $this->outputPath));
        Bus::dispatch(new RecordingJob($this->outputPath));

        $status = $this->runWorker(array('--max-jobs' => 1, '--max-time' => 5, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame('failed', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
        $this->assertSame(1, $this->app['db']->table('jobs')->count());
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testStopWhenEmptyForAppliesWithoutTheImmediateStopFlag()
    {
        $startedAt = microtime(true);

        $status = $this->runWorker(array('--stop-when-empty-for' => 2, '--max-time' => 5));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertGreaterThanOrEqual(2, microtime(true) - $startedAt);
        $this->assertSame('queue_empty', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testUnconfirmedCustomPopCanStillProcessAJobAndLaterConfirmEmpty()
    {
        $worker = $this->app['queue.worker'];
        if (!method_exists($worker, 'popUsing')) {
            $this->markTestSkipped('The installed Laravel Worker has no custom pop callbacks.');
        }
        $name = 'custom-pop-retry';
        $worker->setName($name);
        $marker = $this->releasePath;
        $worker::popUsing($name, function ($pop, $queue) use ($marker) {
            if (!is_file($marker)) {
                touch($marker);
                return null;
            }

            $job = app('queue')->connection('database')->pop($queue);

            return $job !== null ? $job : $pop($queue);
        });
        Bus::dispatch(new RecordingJob($this->outputPath));

        try {
            $status = $this->runWorker(array('--stop-when-empty' => true, '--max-time' => 8));
            $events = $this->jsonOutputEvents();
            $terminal = $this->lastEventPayload($events, 'master_stopped');
            $this->assertSame(0, $status);
            $this->assertSame('unconfirmed_custom_pop', $this->lastEventPayload($events, 'warning')['code']);
            $this->assertSame('queue_empty', $terminal['reason']);
            $this->assertSame(1, $terminal['jobs_finished']);
            $this->assertCount(1, $this->outputLines());
            $this->assertSame(0, $this->app['db']->table('jobs')->count());
        } finally {
            $worker::popUsing($name, null);
            $worker->setName(null);
        }
    }

    public function testEmptyIntervalRechecksTheQueueBeforeStopping()
    {
        $output = $this->outputPath;
        $marker = $this->releasePath;
        $this->app['events']->listen(ChildFinished::class, function () use ($output, $marker) {
            if (!is_file($marker)) {
                touch($marker);
                file_put_contents($output, "first-probe\n", FILE_APPEND | LOCK_EX);
            }
        });

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            exit($this->runWorker(array('--stop-when-empty-for' => 1, '--sleep' => 2, '--max-time' => 17)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('first-probe', 5));
            Bus::dispatch(new RecordingJob($this->outputPath));
            $this->assertTrue($this->waitForExit($pid, $status, 20));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertCount(2, $this->outputLines());
            $this->assertSame(0, $this->app['db']->table('jobs')->count());
            $this->assertSame('queue_empty', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        } finally {
            if ($this->processExists($pid)) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    public function testMaintenanceDoesNotCountAsEmptyAndForceProcessesTheJob()
    {
        Bus::dispatch(new RecordingJob($this->outputPath));
        Artisan::call('down');
        try {
            $status = $this->runWorker(array('--stop-when-empty-for' => 1, '--max-time' => 3));

            $this->assertSame(0, $status, Artisan::output());
            $job = $this->app['db']->table('jobs')->first();
            $this->assertNotNull($job);
            $this->assertNull($job->reserved_at);
            $this->assertSame(0, (int) $job->attempts);
            $this->assertSame('max_time', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));

            $status = $this->runWorker(array('--stop-when-empty-for' => 1, '--max-jobs' => 1, '--force' => true));

            $this->assertSame(0, $status, Artisan::output());
            $this->assertCount(1, $this->outputLines());
            $this->assertSame(0, $this->app['db']->table('jobs')->count());
        } finally {
            Artisan::call('up');
        }
    }

    public function testEverySlotNeedsAnObservationAtOrAfterTheEmptyDeadline()
    {
        $master = $this->app->make(CowMaster::class);
        $options = new \ReflectionProperty(CowMaster::class, 'options');
        $emptySince = new \ReflectionProperty(CowMaster::class, 'emptySince');
        $emptySlots = new \ReflectionProperty(CowMaster::class, 'emptySlots');
        $reason = new \ReflectionProperty(CowMaster::class, 'shutdownReason');
        foreach (array($options, $emptySince, $emptySlots, $reason) as $property) {
            $property->setAccessible(true);
        }
        $evaluate = new \ReflectionMethod(CowMaster::class, 'evaluateEmptyProbes');
        $evaluate->setAccessible(true);
        $options->setValue($master, new CommandOptions(array(
            'workers' => 2, 'stop_when_empty' => true, 'stop_when_empty_for' => 10,
        )));

        $emptySince->setValue($master, 100.0);
        $emptySlots->setValue($master, array('default:1' => 109.9, 'default:2' => 109.9));
        $evaluate->invoke($master, 109.9);
        $this->assertNull($reason->getValue($master));
        $this->assertSame(array(), $emptySlots->getValue($master));

        $emptySlots->setValue($master, array('default:1' => 109.9, 'default:2' => 110.0));
        $evaluate->invoke($master, 110.0);
        $this->assertNull($reason->getValue($master));
        $this->assertSame(array('default:2' => 110.0), $emptySlots->getValue($master));
        $emptySlots->setValue($master, array('default:1' => 110.1, 'default:2' => 110.0));
        $evaluate->invoke($master, 110.1);
        $this->assertSame('queue_empty', $reason->getValue($master));
    }

    public function testPoolIsRetainedWhenAnEventNeedsTheObserverFallback()
    {
        $master = $this->app->make(CowMaster::class);
        $observer = new \ReflectionProperty(CowMaster::class, 'observer');
        $observer->setAccessible(true);
        $forward = new \ReflectionMethod(CowMaster::class, 'forward');
        $forward->setAccessible(true);
        $sockets = IpcChannel::pair();
        $sender = new IpcChannel($sockets[0], 1024);
        $receiver = new IpcChannel($sockets[1], 1024);
        try {
            $observer->setValue($master, array('channel' => $sender));
            $forward->invoke($master, array('type' => 'job_failed', 'payload' => array(
                'run_id' => 'run', 'pool' => 'critical', 'status' => 'failed',
                'exception_message' => str_repeat('message ', 200),
            )));
            $events = $receiver->receive();
            $this->assertSame('critical', $events[0]['payload']['pool']);
            $this->assertArrayNotHasKey('exception_message', $events[0]['payload']);
        } finally {
            $sender->close();
            $receiver->close();
        }
    }

    public function testAProbeReapedWhilePausedCannotSuppressTheSlotOnResume()
    {
        $masterPid = getmypid();
        $marker = $this->releasePath;
        $this->app['events']->listen(ChildFinished::class, function () use ($masterPid, $marker) {
            if (!is_file($marker)) {
                posix_kill($masterPid, SIGUSR2);
                $deadline = microtime(true) + 3;
                while (!is_file($marker) && microtime(true) < $deadline) {
                    usleep(10000);
                }
            }
        });
        $paused = false;
        $resumed = false;
        $transitions = array();
        $readMask = static function () {
            pcntl_sigprocmask(SIG_BLOCK, array(SIGUSR2), $mask);
            pcntl_sigprocmask(SIG_SETMASK, $mask);

            return $mask;
        };
        $initialMask = $readMask();
        $status = $this->app->make(CowMaster::class)->run($this->masterOptions(array(
            'stop_when_empty' => true,
        )), function ($type) use (&$paused, &$resumed, &$transitions, $marker, $masterPid, $readMask) {
            if ($type === 'master_paused' || $type === 'master_resumed') {
                $transitions[$type] = $readMask();
            }
            if ($type === 'master_paused') {
                $paused = true;
                touch($marker);
            } elseif ($type === 'worker_exited' && $paused && !$resumed) {
                Bus::dispatch(new RecordingJob($this->outputPath));
                $resumed = true;
                posix_kill($masterPid, SIGCONT);
            }
        });

        $this->assertSame(0, $status);
        $this->assertTrue($resumed);
        $this->assertSame(array('master_paused' => $initialMask, 'master_resumed' => $initialMask), $transitions);
        $this->assertCount(1, $this->outputLines());
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
        $this->assertSame('queue_empty', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testAnExceptionalMasterExitFlushesAnInFlightAttempt()
    {
        Bus::dispatch(new LifecycleJob('slow', $this->outputPath, 1));
        $failure = new \RuntimeException('test master reporter failure');

        try {
            $this->app->make(CowMaster::class)->run($this->masterOptions(array()), function ($type) use ($failure) {
                if ($type === 'job_started') {
                    throw $failure;
                }
            });
            $this->fail('Expected the original reporter failure.');
        } catch (\RuntimeException $seen) {
            $this->assertSame($failure, $seen);
        }

        $this->assertSame('processed', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
        $this->assertSame('fatal', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
    }

    private function masterOptions(array $options)
    {
        return new CommandOptions($options + array(
            'connection' => 'database', 'queue' => 'default', 'workers' => 1,
            'sleep' => 0, 'memory' => 128, 'timeout' => 10, 'tries' => 1, 'max_time' => 5,
        ));
    }

    public function testFirstQueueRestartOnAnEmptySharedCacheDrainsTheMaster()
    {
        $this->assertFirstQueueRestartDrainsTheMaster(false);
    }

    public function testQueueRestartRecoversAfterAnInvalidInitialCacheRead()
    {
        $this->assertFirstQueueRestartDrainsTheMaster(true);
    }

    private function assertFirstQueueRestartDrainsTheMaster($invalidFirstRead)
    {
        $this->app['config']->set('cache.default', 'file');
        $this->app['config']->set('cache.stores.file.path', $this->outputPath . '.cache');
        $observerPids = $this->outputPath . '.restart-observer';
        $baselineRead = $this->outputPath . '.restart-baseline-read';
        $this->app['events']->listen(ObserverBooting::class, function () use (
            $observerPids, $baselineRead, $invalidFirstRead
        ) {
            file_put_contents($observerPids, getmypid() . PHP_EOL, FILE_APPEND | LOCK_EX);
            $this->app->instance('cache', new class($this->app['cache'], $baselineRead, $invalidFirstRead) {
                private $cache;
                private $baselineRead;
                private $invalidFirstRead;

                public function __construct($cache, $baselineRead, $invalidFirstRead)
                {
                    $this->cache = $cache;
                    $this->baselineRead = $baselineRead;
                    $this->invalidFirstRead = $invalidFirstRead;
                }

                public function get($key)
                {
                    $value = $this->cache->get($key);
                    if ($value === null) {
                        touch($this->baselineRead);
                        return $this->invalidFirstRead ? new \stdClass() : null;
                    }

                    return $value;
                }
            });
        });
        Bus::dispatch(new BlockingJob($this->outputPath, $this->releasePath));

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            exit($this->runWorker(array('--max-time' => 8)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('started|', 5));
            // Even if slots start through the fallback, write the marker after the observer's empty read.
            $deadline = microtime(true) + 5;
            while (!is_file($baselineRead) && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertFileExists($baselineRead);
            $this->assertSame(0, Artisan::call('queue:restart'));
            touch($this->releasePath);
            $this->assertTrue($this->waitForExit($pid, $status, 8));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertSame('queue_restart', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
            if ($invalidFirstRead) {
                $this->assertCount(1, file($observerPids, FILE_IGNORE_NEW_LINES));
            }
        } finally {
            touch($this->releasePath);
            if ($this->processExists($pid)) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            @unlink($observerPids);
            @unlink($baselineRead);
        }
    }

    public function testWorkersServeDuringControlCacheOutageAndSigtermStillDrains()
    {
        $this->simulateControlCacheOutage();
        Bus::dispatch(new BlockingJob($this->outputPath, $this->releasePath));
        $master = pcntl_fork();
        $this->assertNotSame(-1, $master);
        if ($master === 0) {
            exit($this->runWorker(array('--max-time' => 10)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('started|', 5));
            $this->assertTrue(posix_kill($master, SIGTERM));
            touch($this->releasePath);
            $this->assertTrue($this->waitForExit($master, $status, 8));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertSame('sigterm', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        } finally {
            touch($this->releasePath);
            if ($this->processExists($master)) {
                posix_kill($master, SIGKILL);
                pcntl_waitpid($master, $status);
            }
        }
    }

    public function testMasterCompletesAJobAfterTheControlCacheStartupWaitExpires()
    {
        $this->simulateControlCacheOutage();
        Bus::dispatch(new RecordingJob($this->outputPath));

        $this->assertSame(0, $this->runWorker(array('--max-jobs' => 1, '--max-time' => 8)), Artisan::output());
        $this->assertCount(1, $this->outputLines());
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    private function simulateControlCacheOutage()
    {
        $this->app['events']->listen(ObserverBooting::class, function () {
            $this->app->instance('cache', new class {
                public function get($key)
                {
                    throw new \RuntimeException('Control cache temporarily unavailable.');
                }
            });
        });
    }

    public function testControlBaselineSurvivesCacheEvictionAndObserverReplacement()
    {
        $this->app['config']->set('cache.default', 'file');
        $this->app['config']->set('cache.stores.file.path', $this->outputPath . '.cache');
        $cache = $this->app->make('cache');
        $key = 'illuminate:queue:restart';
        $trace = $this->outputPath . '.cache-reads';
        $stopping = $this->outputPath . '.master-stopping';
        $this->app['events']->listen(MasterStopping::class, function ($event) use ($stopping) {
            file_put_contents($stopping, $event->reason);
        });
        $this->app['events']->listen(ObserverBooting::class, function () use ($trace) {
            $this->app->instance('cache', new class($this->app->make('cache'), $trace) {
                private $cache;
                private $trace;

                public function __construct($cache, $trace)
                {
                    $this->cache = $cache;
                    $this->trace = $trace;
                }

                public function get($key)
                {
                    $value = $this->cache->get($key);
                    file_put_contents($this->trace, getmypid() . '|' . json_encode($value) . PHP_EOL, FILE_APPEND | LOCK_EX);

                    return $value;
                }
            });
        });
        $cache->put($key, 123, 60);
        Bus::dispatch(new BlockingJob($this->outputPath, $this->releasePath));
        $master = pcntl_fork();
        $this->assertNotSame(-1, $master);
        if ($master === 0) {
            exit($this->runWorker(array('--max-time' => 15)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('started|', 5));
            $layout = $this->waitForProcessLayout($master, 1, 5);
            $cache->forget($key);
            posix_kill($layout['observers'][0], SIGKILL);
            $replacement = $this->waitForObserverReplacement($master, $layout['observers'][0], 1, 5);

            $replacementPid = $replacement['observers'][0];
            $this->assertTrue($this->waitForCacheReads($trace, $replacementPid . '|null', 1));

            $cache->put($key, 123, 60);
            // By its second read of 123, the replacement has already attempted the notification.
            // ObserverRestartTest checks the master's handling of that notification without scheduling dependencies.
            $this->assertTrue($this->waitForCacheReads($trace, $replacementPid . '|123', 2));
            $this->assertFileDoesNotExist($stopping, 'The restored marker started a drain.');
            $this->assertSame(0, Artisan::call('queue:restart'));
            $deadline = microtime(true) + 5;
            while (!is_file($stopping) && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertFileExists($stopping);
            $this->assertSame('queue_restart', file_get_contents($stopping));
            touch($this->releasePath);
            $this->assertTrue($this->waitForExit($master, $status, 8));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertSame('queue_restart', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        } finally {
            touch($this->releasePath);
            if ($this->processExists($master)) {
                posix_kill($master, SIGKILL);
                pcntl_waitpid($master, $status);
            }
            @unlink($trace);
            @unlink($stopping);
        }
    }

    private function waitForCacheReads($trace, $expected, $count)
    {
        $deadline = microtime(true) + 5;
        do {
            $reads = is_file($trace) ? file($trace, FILE_IGNORE_NEW_LINES) : array();
            if (count(array_keys($reads, $expected, true)) >= $count) {
                return true;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function testObserverThatIgnoresTermCannotBlockMasterShutdown()
    {
        $path = $this->outputPath;
        $this->app['events']->listen(ObserverBooting::class, function () use ($path) {
            pcntl_signal(SIGTERM, SIG_IGN);
            file_put_contents($path, (string) getmypid());
            while (true) {
                usleep(100000);
            }
        });

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            exit($this->runWorker(array('--max-time' => 1)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputCount(1, 5));
            $observer = (int) trim(file_get_contents($path));
            $this->assertTrue($this->waitForExit($pid, $status, 6));
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertFalse($this->processExists($observer));
        } finally {
            if (!empty($observer) && $this->processExists($observer)) {
                posix_kill($observer, SIGKILL);
            }
            if ($this->processExists($pid)) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    public function testArtisanLeavesUnrelatedChildrenAndSignalHandlersWithTheCaller()
    {
        $handler = pcntl_signal_get_handler(SIGTERM);
        $async = pcntl_async_signals();
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            exit(42);
        }

        $status = $this->runWorker(array('--stop-when-empty' => true));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertSame(42, pcntl_wexitstatus($status));
        $this->assertSame($handler, pcntl_signal_get_handler(SIGTERM));
        $this->assertSame($async, pcntl_async_signals());
    }

    public function testAReleasedJobIsRetriedInANewChild()
    {
        Bus::dispatch(new LifecycleJob('release', $this->outputPath));

        $status = $this->runWorker(array('--workers' => 1, '--stop-when-empty' => true));
        $lines = $this->outputLines();

        $this->assertSame(0, $status, Artisan::output());
        $this->assertCount(2, $lines);
        $this->assertSame('1', explode('|', $lines[0])[1]);
        $this->assertSame('2', explode('|', $lines[1])[1]);
        $this->assertNotSame(explode('|', $lines[0])[2], explode('|', $lines[1])[2]);
        $statuses = $this->telemetry()->table('efficient_queue_job_runs')->orderBy('started_at')->pluck('status')->all();
        $this->assertContains('released', $statuses);
        $this->assertContains('processed', $statuses);
    }

    public function testAThrownJobIsReportedAsFailed()
    {
        Bus::dispatch(new LifecycleJob('fail', $this->outputPath));

        $status = $this->runWorker(array('--workers' => 1, '--stop-when-empty' => true, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame('failed', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
    }

    public function testSynchronousWorkDoesNotReplaceTheReservedJobOutcome()
    {
        Bus::dispatch(new LifecycleJob('nested-fail', $this->outputPath));

        $status = $this->runWorker(array('--max-jobs' => 1, '--max-time' => 5, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $runs = $this->telemetry()->table('efficient_queue_job_runs')->get();
        $this->assertCount(1, $runs);
        $this->assertSame(LifecycleJob::class, $runs[0]->job_name);
        $this->assertSame('failed', $runs[0]->status);
        $this->assertCount(2, $this->outputLines());
    }

    public function testAnEarlierBeforeJobListenerStillCountsTheReservedAttempt()
    {
        $this->app['events']->listen(\Illuminate\Queue\Events\JobProcessing::class, function () {
            throw new \RuntimeException('Configured listener rejected the queued job.');
        });
        Bus::dispatch(new RecordingJob($this->outputPath));
        Bus::dispatch(new RecordingJob($this->outputPath));

        $status = $this->runWorker(array('--max-jobs' => 1, '--max-time' => 5, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        $this->assertSame('failed', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
        $this->assertCount(0, $this->outputLines());
        $jobs = $this->app['db']->table('jobs')->get();
        $this->assertCount(1, $jobs);
        $this->assertNull($jobs[0]->reserved_at);
        $this->assertSame(0, (int) $jobs[0]->attempts);
    }

    public function testAJobTimeoutIsReportedBeforeTheChildExits()
    {
        Bus::dispatch(new LifecycleJob('slow', $this->outputPath, 3));

        $status = $this->runWorker(array('--workers' => 1, '--max-jobs' => 1, '--timeout' => 1, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame('timed_out', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
    }

    public function testSigkillOfAWorkingChildIsReapedAndTheJobIsRetriedInANewProcess()
    {
        $this->app['config']->set('queue.connections.database.retry_after', 2);
        Bus::dispatch(new LifecycleJob('sigkill-once', $this->outputPath));
        Bus::dispatch(new LifecycleJob('success-after-sigkill', $this->outputPath));

        $status = $this->runWorker(array(
            '--workers' => 1,
            '--max-jobs' => 3,
            '--max-time' => 20,
            '--tries' => 3,
        ));
        $lines = $this->parsedOutputLines();

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame(array('1', '2'), array_column($lines['sigkill-once'], 1));
        $this->assertNotSame($lines['sigkill-once'][0][2], $lines['sigkill-once'][1][2]);
        $this->assertCount(1, $lines['success-after-sigkill']);
        $statuses = $this->telemetry()->table('efficient_queue_job_runs')->pluck('status')->all();
        $this->assertContains('crashed', $statuses);
        $this->assertGreaterThanOrEqual(2, count(array_filter($statuses, function ($value) {
            return $value === 'processed';
        })));
    }

    public function testPhpMemoryExhaustionOnlyDestroysItsChildAndThePoolContinues()
    {
        $this->app['config']->set('queue.connections.database.retry_after', 2);
        Bus::dispatch(new LifecycleJob('php-oom-once', $this->outputPath));
        Bus::dispatch(new LifecycleJob('success-after-php-oom', $this->outputPath));

        $status = $this->runWorker(array(
            '--workers' => 1,
            '--max-jobs' => 3,
            '--max-time' => 20,
            '--tries' => 3,
            '--memory' => 1024,
        ));
        $lines = $this->parsedOutputLines();

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame(array('1', '2'), array_column($lines['php-oom-once'], 1));
        $this->assertNotSame($lines['php-oom-once'][0][2], $lines['php-oom-once'][1][2]);
        $this->assertCount(1, $lines['success-after-php-oom']);
        $this->assertContains(
            'crashed',
            $this->telemetry()->table('efficient_queue_job_runs')->pluck('status')->all()
        );
    }

    public function testRepeatedWorkerAndObserverDeathsLeaveNoPersistentZombies()
    {
        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);

        if ($masterPid === 0) {
            $status = $this->runWorker(array('--workers' => 2, '--max-time' => 30));
            exit($status);
        }

        $knownChildren = array();
        $waitStatus = 0;
        try {
            $layout = $this->waitForProcessLayout($masterPid, 2, 8);
            $this->assertCount(2, $layout['workers']);
            $this->assertCount(1, $layout['observers']);

            for ($iteration = 0; $iteration < 3; $iteration++) {
                $victim = $layout['workers'][0];
                $knownChildren[] = $victim;
                posix_kill($victim, SIGKILL);
                $layout = $this->waitForReplacement($masterPid, $victim, 2, 8);
                $this->assertFileDoesNotExist('/proc/' . $victim);
                $this->assertNoZombieChildren($masterPid);
            }

            $observer = $layout['observers'][0];
            $knownChildren[] = $observer;
            posix_kill($observer, SIGKILL);
            $layout = $this->waitForObserverReplacement($masterPid, $observer, 2, 8);
            $this->assertFileDoesNotExist('/proc/' . $observer);
            $this->assertNoZombieChildren($masterPid);
            $knownChildren = array_merge($knownChildren, $layout['workers'], $layout['observers']);

            posix_kill($masterPid, SIGTERM);
            $this->assertTrue($this->waitForExit($masterPid, $waitStatus, 8));
            $this->assertTrue(pcntl_wifexited($waitStatus));
            $this->assertSame(0, pcntl_wexitstatus($waitStatus));
        } finally {
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $waitStatus);
            }
        }

        foreach (array_unique($knownChildren) as $childPid) {
            $this->assertFileDoesNotExist('/proc/' . $childPid);
        }
    }

    public function testFailedChildInitializationDoesNotInterruptOtherProcesses()
    {
        $this->app->instance(ForkSanitizer::class, new class($this->releasePath, $this->outputPath) implements ForkSanitizer {
            private $triggerPath;
            private $outputPath;

            public function __construct($triggerPath, $outputPath)
            {
                $this->triggerPath = $triggerPath;
                $this->outputPath = $outputPath;
            }

            public function beforeFork($application)
            {
            }

            public function afterFork($application, $role)
            {
                if (@file_get_contents($this->triggerPath) === $role && @unlink($this->triggerPath)) {
                    file_put_contents($this->outputPath, $role . '|' . getmypid() . PHP_EOL, FILE_APPEND | LOCK_EX);
                    throw new \RuntimeException('Configured child initialization failed.');
                }
            }
        });
        $this->app['config']->set('efficient-queues.fork_safety.sanitizers', array(ForkSanitizer::class));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--workers' => 2, '--max-time' => 25)));
        }

        $status = 0;
        try {
            $initial = $this->waitForProcessLayout($masterPid, 2, 8);
            $this->assertCount(2, $initial['workers']);
            $this->assertCount(1, $initial['observers']);
            list($worker, $sibling) = $initial['workers'];
            list($observer) = $initial['observers'];

            file_put_contents($this->releasePath, 'worker');
            posix_kill($worker, SIGTERM);
            $this->assertTrue($this->waitForOutputPrefix('worker|', 5));
            $failedWorker = (int) $this->parsedOutputLines()['worker'][0][1];
            $this->assertTrue($this->waitForProcessesToDisappear(array($worker, $failedWorker), 5));

            $afterWorker = $this->waitForReplacement($masterPid, $worker, 2, 8);
            $this->assertCount(2, $afterWorker['workers']);
            $this->assertContains($sibling, $afterWorker['workers']);
            $this->assertSame(array($observer), $afterWorker['observers']);

            file_put_contents($this->releasePath, 'observer');
            posix_kill($observer, SIGTERM);
            $this->assertTrue($this->waitForOutputPrefix('observer|', 5));
            $failedObserver = (int) $this->parsedOutputLines()['observer'][0][1];
            $this->assertTrue($this->waitForProcessesToDisappear(array($observer, $failedObserver), 5));

            $afterObserver = $this->waitForObserverReplacement($masterPid, $observer, 2, 8);
            $this->assertCount(1, $afterObserver['observers']);
            $this->assertNotSame($observer, $afterObserver['observers'][0]);
            $this->assertSame($afterWorker['workers'], $afterObserver['workers']);
            $this->assertNoZombieChildren($masterPid);

            posix_kill($masterPid, SIGTERM);
            $this->assertTrue($this->waitForExit($masterPid, $status, 8));
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertTrue($this->waitForProcessesToDisappear(
                array_merge($afterObserver['workers'], $afterObserver['observers']),
                5
            ));
        } finally {
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $status);
            }
        }
    }

    public function testSigkillOfTheMasterDoesNotLeaveOrphanedWorkersOrObserver()
    {
        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);

        if ($masterPid === 0) {
            $status = $this->runWorker(array('--workers' => 2, '--max-time' => 30));
            exit($status);
        }

        $children = array();
        $waitStatus = 0;
        try {
            $layout = $this->waitForProcessLayout($masterPid, 2, 8);
            $children = array_merge($layout['workers'], $layout['observers']);
            $this->assertCount(3, $children);

            posix_kill($masterPid, SIGKILL);
            $this->assertTrue($this->waitForExit($masterPid, $waitStatus, 8));
            $this->assertTrue(pcntl_wifsignaled($waitStatus));
            $this->assertSame(SIGKILL, pcntl_wtermsig($waitStatus));
            $this->assertTrue(
                $this->waitForProcessesToDisappear($children, 8),
                'A worker or observer remained orphaned after the master was killed.'
            );
        } finally {
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $waitStatus);
            }
            foreach ($children as $childPid) {
                if ($this->processExists($childPid)) {
                    posix_kill($childPid, SIGKILL);
                }
            }
        }

        foreach ($children as $childPid) {
            $this->assertFileDoesNotExist('/proc/' . $childPid);
        }
    }

    public function testAChildWhoseMasterDiesDuringBootDoesNotReserveAJob()
    {
        Bus::dispatch(new RecordingJob($this->outputPath));
        $output = $this->outputPath;
        $release = $this->releasePath;
        $this->app['events']->listen(ChildBooting::class, function () use ($output, $release) {
            file_put_contents($output, 'booting|' . getmypid() . PHP_EOL);
            $deadline = microtime(true) + 8;
            while (!is_file($release) && microtime(true) < $deadline) {
                usleep(10000);
            }
        });

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            exit($this->runWorker(array('--max-time' => 12)));
        }

        try {
            $this->assertTrue($this->waitForOutputPrefix('booting|', 5));
            $child = (int) explode('|', $this->outputLines()[0])[1];
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            touch($release);
            $this->assertTrue($this->waitForProcessesToDisappear(array($child), 5));
            $this->assertCount(1, $this->outputLines());
            $jobs = $this->app['db']->table('jobs')->get();
            $this->assertCount(1, $jobs);
            $this->assertNull($jobs[0]->reserved_at);
            $this->assertSame(0, (int) $jobs[0]->attempts);
        } finally {
            @touch($release);
            if (!empty($child) && $this->processExists($child)) {
                posix_kill($child, SIGKILL);
            }
            if ($this->processExists($pid)) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    public function testLostQueueConnectionUsesBackoffAndKeepsTheMasterAlive()
    {
        $this->app['queue']->addConnector('disconnecting', function () {
            return new DisconnectingQueueConnector();
        });
        $this->app['config']->set('queue.connections.disconnecting', array(
            'driver' => 'disconnecting',
            'queue' => 'default',
        ));
        $this->app['config']->set('efficient-queues.process.connection_failure_backoff_seconds', 0.25);
        $this->app['config']->set('efficient-queues.process.connection_failure_backoff_max_seconds', 1);

        $startedAt = microtime(true);
        $status = $this->runWorker(array(
            'connection' => 'disconnecting',
            '--workers' => 1,
            '--sleep' => 0,
            '--max-time' => 3,
        ));
        $elapsed = microtime(true) - $startedAt;
        $events = $this->jsonOutputEvents();
        $spawned = array_values(array_filter($events, function ($event) {
            return isset($event['type']) && $event['type'] === 'worker_spawned';
        }));
        $exited = array_values(array_filter($events, function ($event) {
            return isset($event['type'], $event['payload']['state']) &&
                $event['type'] === 'worker_exited' &&
                $event['payload']['state'] === 'connection_lost';
        }));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertGreaterThanOrEqual(3, $elapsed);
        $this->assertGreaterThanOrEqual(2, count($spawned));
        $this->assertLessThanOrEqual(5, count($spawned), 'Connection loss caused an unbounded fork loop.');
        $this->assertNotEmpty($exited);
        $this->assertSame('max_time', $this->lastEventPayload($events, 'master_stopped')['reason']);
    }

    public function testSigtermStopsAnIdleMasterAndItsChildren()
    {
        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);

        if ($masterPid === 0) {
            $status = $this->runWorker(array('--workers' => 2, '--max-time' => 30));
            exit($status);
        }

        usleep(500000);
        posix_kill($masterPid, SIGTERM);
        $waitStatus = 0;
        $reaped = 0;
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            $reaped = pcntl_waitpid($masterPid, $waitStatus, WNOHANG);
            if ($reaped === $masterPid) {
                break;
            }
            usleep(50000);
        }

        if ($reaped !== $masterPid) {
            posix_kill($masterPid, SIGKILL);
            pcntl_waitpid($masterPid, $waitStatus);
        }

        $this->assertSame($masterPid, $reaped, 'The master did not stop within eight seconds.');
        $this->assertTrue(pcntl_wifexited($waitStatus));
        $this->assertSame(0, pcntl_wexitstatus($waitStatus));
    }

    public function testDynamicJobCapLetsALaterPoolRunWhenTheFirstIsEmpty()
    {
        $this->configureTwoDynamicPools();
        Bus::dispatch((new RecordingJob($this->outputPath))->onQueue('beta'));

        $this->assertSame(0, $this->runWorker(array('--max-jobs' => 1, '--max-time' => 6)), Artisan::output());
        $this->assertCount(1, $this->outputLines());
        $this->assertSame('beta', $this->telemetry()->table('efficient_queue_job_runs')->value('pool_name'));
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testDynamicJobCapDoesNotReserveASecondJobWhenBothPoolsHaveWork()
    {
        $this->configureTwoDynamicPools();
        Bus::dispatch((new RecordingJob($this->outputPath))->onQueue('alpha'));
        Bus::dispatch((new RecordingJob($this->outputPath))->onQueue('beta'));

        $this->assertSame(0, $this->runWorker(array('--max-jobs' => 1, '--max-time' => 6)), Artisan::output());
        $this->assertCount(1, $this->outputLines());
        $remaining = $this->app['db']->table('jobs')->get();
        $this->assertCount(1, $remaining);
        $this->assertNull($remaining[0]->reserved_at);
        $this->assertSame(0, (int) $remaining[0]->attempts);
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
    }

    public function testDynamicJobCapKeepsTheNativeTimeoutAndDoesNotAcknowledgeInterruptedWork()
    {
        $this->configureTwoDynamicPools();
        Bus::dispatch((new LifecycleJob('slow', $this->outputPath, 3))->onQueue('beta'));

        $this->assertSame(0, $this->runWorker(array(
            '--max-jobs' => 1, '--max-time' => 7, '--timeout' => 1, '--tries' => 2,
        )), Artisan::output());
        $this->assertSame('timed_out', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
        $this->assertSame('max_jobs', $this->telemetry()->table('efficient_queue_masters')->value('stop_reason'));
        $job = $this->app['db']->table('jobs')->first();
        $this->assertNotNull($job);
        $this->assertNotNull($job->reserved_at);
        $this->assertSame(1, (int) $job->attempts);
    }

    private function configureTwoDynamicPools()
    {
        $this->configureDynamicPools(array(
            array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 1),
            array('name' => 'beta', 'connection' => 'database', 'queue' => 'beta', 'workers' => 1),
        ));
    }

    public function testDynamicPoolsProcessIsolatedQueuesUnderOneMaster()
    {
        $this->app['config']->set('efficient-queues.pools.resolver', FilePoolTopologyResolver::class);
        $this->app['config']->set('efficient-queues.pools.refresh_seconds', 0.1);
        $this->app['config']->set('efficient-queues.tests.pool_topology_path', $this->poolTopologyPath);
        file_put_contents($this->poolTopologyPath, json_encode(array(
            array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 1),
            array('name' => 'beta', 'connection' => 'database', 'queue' => 'beta', 'workers' => 1),
        )));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--max-time' => 20)));
        }

        $layout = $this->waitForProcessLayout($masterPid, 2, 8);
        $this->assertCount(2, $layout['workers']);
        Bus::dispatch((new RecordingJob($this->outputPath))->onQueue('alpha'));
        $this->assertTrue($this->waitForOutputCount(1, 8));
        Bus::dispatch((new RecordingJob($this->outputPath))->onQueue('beta'));
        $this->assertTrue($this->waitForOutputCount(2, 8));
        posix_kill($masterPid, SIGTERM);
        $waitStatus = 0;
        pcntl_waitpid($masterPid, $waitStatus);
        $status = pcntl_wifexited($waitStatus) ? pcntl_wexitstatus($waitStatus) : 1;
        $master = $this->telemetry()->table('efficient_queue_masters')->first();

        $this->assertSame(0, $status);
        $this->assertCount(2, $this->outputLines());
        $this->assertSame(2, (int) $master->worker_count);
        $this->assertCount(2, json_decode($master->pools, true));
        $this->assertEqualsCanonicalizing(
            array('alpha', 'beta'),
            $this->telemetry()->table('efficient_queue_job_runs')->pluck('pool_name')->all()
        );
        $this->assertSame(1, $this->telemetry()->table('efficient_queue_masters')->count());
    }

    public function testInvalidDynamicTopologyKeepsTheLastValidPoolsRunning()
    {
        $this->app['config']->set('efficient-queues.pools.resolver', FilePoolTopologyResolver::class);
        $this->app['config']->set('efficient-queues.pools.refresh_seconds', 0.1);
        $this->app['config']->set('efficient-queues.tests.pool_topology_path', $this->poolTopologyPath);
        file_put_contents($this->poolTopologyPath, json_encode(array(
            array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 1),
        )));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--max-time' => 20)));
        }

        $status = 0;
        try {
            $layout = $this->waitForProcessLayout($masterPid, 1, 8);
            $this->assertCount(1, $layout['workers']);
            file_put_contents($this->poolTopologyPath, '{invalid');
            usleep(400000);
            $layout = $this->processLayout($masterPid);
            $this->assertCount(1, $layout['workers']);
            posix_kill($masterPid, SIGTERM);
            $this->assertTrue($this->waitForExit($masterPid, $status, 8));
        } finally {
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $status);
            }
        }
    }

    public function testDynamicScaleDownDrainsAStartedJobWithoutInterruptingIt()
    {
        $this->configureDynamicPools(array(
            array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 1),
        ));
        Bus::dispatch((new BlockingJob($this->outputPath, $this->releasePath))->onQueue('alpha'));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--max-time' => 30)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('started|', 8));
            $layout = $this->waitForProcessLayout($masterPid, 1, 8);
            $workerPid = $layout['workers'][0];

            $this->writePoolTopology(array(
                array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 0),
            ));
            usleep(500000);

            $this->assertTrue($this->processExists($workerPid), 'A busy worker was killed during scale down.');
            touch($this->releasePath);
            $this->assertTrue($this->waitForProcessesToDisappear(array($workerPid), 8));
            $this->assertTrue($this->processExists($masterPid), 'Scale down restarted the master.');
            posix_kill($masterPid, SIGTERM);
            $this->assertTrue($this->waitForExit($masterPid, $status, 8));
            $this->assertSame(array('started', 'finished'), array_map(function ($line) {
                return explode('|', $line)[0];
            }, $this->outputLines()));
        } finally {
            @touch($this->releasePath);
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $status);
            }
        }
    }

    public function testDynamicPoolsSurviveObserverReplacement()
    {
        $this->configureDynamicPools(array(
            array('name' => 'alpha', 'connection' => 'database', 'queue' => 'alpha', 'workers' => 1),
        ));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--max-time' => 30)));
        }

        $status = 0;
        try {
            $layout = $this->waitForProcessLayout($masterPid, 1, 8);
            $observerPid = $layout['observers'][0];
            posix_kill($observerPid, SIGKILL);
            $layout = $this->waitForObserverReplacement($masterPid, $observerPid, 1, 8);
            $this->assertCount(1, $layout['workers']);
            $this->assertCount(1, $layout['observers']);
            posix_kill($masterPid, SIGTERM);
            $this->assertTrue($this->waitForExit($masterPid, $status, 8));
        } finally {
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $status);
            }
        }
    }

    public function testZeroShutdownGraceNeverForceKillsAStartedJob()
    {
        $this->app['config']->set('efficient-queues.process.shutdown_grace_seconds', 0);
        Bus::dispatch(new BlockingJob($this->outputPath, $this->releasePath));

        $masterPid = pcntl_fork();
        $this->assertNotSame(-1, $masterPid);
        if ($masterPid === 0) {
            exit($this->runWorker(array('--max-time' => 30)));
        }

        $status = 0;
        try {
            $this->assertTrue($this->waitForOutputPrefix('started|', 8));
            posix_kill($masterPid, SIGTERM);
            sleep(4);
            $this->assertTrue($this->processExists($masterPid), 'Unlimited drain force-killed the active job.');
            touch($this->releasePath);
            $this->assertTrue($this->waitForExit($masterPid, $status, 8));
            $this->assertStringStartsWith('finished|', $this->outputLines()[1]);
        } finally {
            @touch($this->releasePath);
            if ($this->processExists($masterPid)) {
                posix_kill($masterPid, SIGKILL);
                pcntl_waitpid($masterPid, $status);
            }
        }
    }

    private function configureDynamicPools(array $pools)
    {
        $this->app['config']->set('efficient-queues.pools.resolver', FilePoolTopologyResolver::class);
        $this->app['config']->set('efficient-queues.pools.refresh_seconds', 0.1);
        $this->app['config']->set('efficient-queues.tests.pool_topology_path', $this->poolTopologyPath);
        $this->writePoolTopology($pools);
    }

    private function writePoolTopology(array $pools)
    {
        file_put_contents($this->poolTopologyPath, json_encode($pools), LOCK_EX);
    }

    private function waitForOutputPrefix($prefix, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            foreach ($this->outputLines() as $line) {
                if (strpos($line, $prefix) === 0) {
                    return true;
                }
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function waitForOutputCount($count, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            if (count($this->outputLines()) >= $count) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function runWorker(array $overrides)
    {
        return Artisan::call('queue:cow-work', array_merge(array(
            'connection' => 'database',
            '--workers' => 1,
            '--sleep' => 0,
            '--timeout' => 10,
            '--tries' => 2,
            '--json' => true,
        ), $overrides));
    }

    private function outputLines()
    {
        return array_values(array_filter(file($this->outputPath, FILE_IGNORE_NEW_LINES)));
    }

    private function parsedOutputLines()
    {
        $parsed = array();
        foreach ($this->outputLines() as $line) {
            $parts = explode('|', $line);
            $parsed[$parts[0]][] = $parts;
        }

        return $parsed;
    }

    private function jsonOutputEvents()
    {
        $events = array();
        foreach (preg_split('/\R/', trim(Artisan::output())) as $line) {
            $event = json_decode($line, true);
            if (is_array($event)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    private function lastEventPayload(array $events, $type)
    {
        $payload = null;
        foreach ($events as $event) {
            if (isset($event['type']) && $event['type'] === $type) {
                $payload = isset($event['payload']) ? $event['payload'] : array();
            }
        }

        return $payload;
    }

    private function waitForProcessLayout($masterPid, $workerCount, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $layout = $this->processLayout($masterPid);
            if (count($layout['workers']) === $workerCount && count($layout['observers']) === 1) {
                return $layout;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return $this->processLayout($masterPid);
    }

    private function waitForReplacement($masterPid, $oldPid, $workerCount, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $layout = $this->processLayout($masterPid);
            if (count($layout['workers']) === $workerCount &&
                count($layout['observers']) === 1 &&
                !in_array($oldPid, $layout['workers'], true)) {
                return $layout;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return $this->processLayout($masterPid);
    }

    private function waitForObserverReplacement($masterPid, $oldPid, $workerCount, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $layout = $this->processLayout($masterPid);
            if (count($layout['workers']) === $workerCount &&
                count($layout['observers']) === 1 &&
                !in_array($oldPid, $layout['observers'], true)) {
                return $layout;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return $this->processLayout($masterPid);
    }

    private function processLayout($masterPid)
    {
        $layout = array('workers' => array(), 'observers' => array(), 'other' => array());
        $childrenPath = '/proc/' . $masterPid . '/task/' . $masterPid . '/children';
        $contents = @file_get_contents($childrenPath);
        $children = $contents === false
            ? $this->childrenFromStatus($masterPid)
            : preg_split('/\s+/', trim($contents), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($children as $childPid) {
            $childPid = (int) $childPid;
            $command = str_replace("\0", ' ', (string) @file_get_contents('/proc/' . $childPid . '/cmdline'));
            if (strpos($command, 'efficient-queue: slot ') !== false ||
                preg_match('/efficient-queue: [^ ]+ slot \d+/', $command)) {
                $layout['workers'][] = $childPid;
            } elseif (strpos($command, 'efficient-queue: observer') !== false) {
                $layout['observers'][] = $childPid;
            } else {
                $layout['other'][] = $childPid;
            }
        }

        sort($layout['workers']);
        sort($layout['observers']);

        return $layout;
    }

    private function childrenFromStatus($masterPid)
    {
        $children = array();
        foreach (glob('/proc/[0-9]*/status') as $path) {
            $status = (string) @file_get_contents($path);
            if (preg_match('/^PPid:\s+' . (int) $masterPid . '$/m', $status)) {
                $children[] = (int) basename(dirname($path));
            }
        }

        return $children;
    }

    private function assertNoZombieChildren($masterPid)
    {
        $layout = $this->processLayout($masterPid);
        foreach (array_merge($layout['workers'], $layout['observers'], $layout['other']) as $childPid) {
            $status = (string) @file_get_contents('/proc/' . $childPid . '/status');
            $this->assertSame(0, preg_match('/^State:\s+Z/m', $status), 'A persistent zombie child was found: ' . $childPid);
        }
    }

    private function waitForExit($pid, &$status, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function waitForProcessesToDisappear(array $pids, $timeoutSeconds)
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $remaining = array_filter($pids, function ($pid) {
                return $this->processExists($pid);
            });
            if (!$remaining) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function processExists($pid)
    {
        return $pid > 1 && posix_kill($pid, 0);
    }

    private function telemetry()
    {
        return $this->app['db']->connection('telemetry');
    }
}
