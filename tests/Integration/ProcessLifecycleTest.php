<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Tests\Fixtures\LifecycleJob;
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

    protected function setUp(): void
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-db-');
        $this->telemetryPath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-telemetry-');
        $this->outputPath = tempnam(sys_get_temp_dir(), 'efficient-queues-lifecycle-output-');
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

    public function testAJobTimeoutIsReportedBeforeTheChildExits()
    {
        Bus::dispatch(new LifecycleJob('slow', $this->outputPath, 3));

        $status = $this->runWorker(array('--workers' => 1, '--max-jobs' => 1, '--timeout' => 1, '--tries' => 1));

        $this->assertSame(0, $status, Artisan::output());
        $this->assertSame('timed_out', $this->telemetry()->table('efficient_queue_job_runs')->value('status'));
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

    private function telemetry()
    {
        return $this->app['db']->connection('telemetry');
    }
}
