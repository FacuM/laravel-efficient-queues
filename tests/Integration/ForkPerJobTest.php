<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Tests\Fixtures\RecordingJob;
use FacuM\EfficientQueues\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;

class ForkPerJobTest extends TestCase
{
    private $databasePath;
    private $outputPath;

    protected function setUp(): void
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'efficient-queues-db-');
        $this->outputPath = tempnam(sys_get_temp_dir(), 'efficient-queues-output-');
        parent::setUp();

        $this->app['config']->set('database.default', 'sqlite');
        $this->app['config']->set('database.connections.sqlite', array(
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ));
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
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->databasePath);
        @unlink($this->outputPath);
    }

    public function testEveryJobRunsInANewChildForkedFromOneMaster()
    {
        $parentPid = getmypid();
        Bus::dispatch(new RecordingJob($this->outputPath));
        Bus::dispatch(new RecordingJob($this->outputPath));

        $status = Artisan::call('queue:cow-work', array(
            'connection' => 'database',
            '--workers' => 1,
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--timeout' => 10,
            '--tries' => 1,
            '--json' => true,
        ));

        $this->assertSame(0, $status, Artisan::output());
        $pids = array_values(array_filter(array_map('intval', file($this->outputPath, FILE_IGNORE_NEW_LINES))));
        $this->assertCount(2, $pids, Artisan::output());
        $this->assertCount(2, array_unique($pids));
        $this->assertNotContains($parentPid, $pids);
        $this->assertSame(0, $this->app['db']->table('jobs')->count());
    }
}
