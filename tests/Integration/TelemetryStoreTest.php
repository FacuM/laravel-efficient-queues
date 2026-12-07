<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use DateTimeImmutable;
use FacuM\EfficientQueues\Telemetry\RelationalTelemetryStore;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use FacuM\EfficientQueues\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

class TelemetryStoreTest extends TestCase
{
    private $databasePath;

    protected function setUp(): void
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'efficient-queues-telemetry-');
        parent::setUp();
        Artisan::call('migrate', array('--force' => true));
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', array(
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ));
        $app['config']->set('efficient-queues.telemetry.enabled', true);
        $app['config']->set('efficient-queues.telemetry.connection', 'sqlite');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->databasePath);
    }

    public function testItPersistsACompleteReadOnlyDashboardSnapshot()
    {
        $this->assertTrue(Schema::hasTable('efficient_queue_masters'));
        $store = $this->app->make(TelemetryStoreFactory::class)->make();
        $this->assertInstanceOf(RelationalTelemetryStore::class, $store);
        $store->persist($this->events());

        $snapshot = $store->snapshot(20);

        $this->assertTrue($snapshot['available']);
        $this->assertSame(1, $snapshot['summary']['masters']);
        $this->assertSame(1, $snapshot['summary']['workers']);
        $this->assertSame(10240, $snapshot['summary']['pss_kb']);
        $this->assertSame('processed', $snapshot['recent_jobs'][0]['status']);
        $this->assertSame(19, (int) $snapshot['recent_jobs'][0]['duration_ms']);
        $this->assertStringNotContainsString('secret-value', $snapshot['recent_jobs'][0]['exception_message']);
        $this->assertSame(10240, (int) $snapshot['memory_samples'][0]['pss_kb']);
        $this->assertSame(3, (int) $snapshot['queue_depths'][0]['depth']);
    }

    public function testDashboardApiReadsTheConfiguredStore()
    {
        $this->app->make(TelemetryStoreFactory::class)->make()->persist($this->events());

        $response = $this->getJson('/efficient-queues/api/snapshot');

        $response->assertOk();
        $response->assertJsonPath('available', true);
        $response->assertJsonPath('summary.masters', 1);
        $response->assertJsonPath('recent_jobs.0.job_name', 'App\\Jobs\\ReportJob');
    }

    public function testPoolMigrationRepairsAndResumesAfterAnIndexWasDropped()
    {
        $migration = new \AddPoolFieldsToEfficientQueueTelemetryTables();
        $table = 'efficient_queue_job_runs';
        Schema::table($table, function ($blueprint) {
            $blueprint->dropIndex(array('pool_name'));
        });
        $this->assertTrue(Schema::hasColumn($table, 'pool_name'));

        $migration->up();
        $this->assertTrue(Schema::hasIndex($table, array('pool_name')));
        Schema::table($table, function ($blueprint) {
            $blueprint->dropIndex(array('pool_name'));
        });
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn($table, 'pool_name'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex($table, array('pool_name')));
    }

    public function testFreshTelemetryCanRecordPoolDataAfterTheCreateMigration()
    {
        $migration = new \CreateEfficientQueueTelemetryTables();
        $migration->down();
        $migration->up();

        $store = $this->app->make(TelemetryStoreFactory::class)->make();
        $events = $this->events();
        foreach ($events as &$event) {
            $event['payload']['pool'] = 'critical';
        }
        unset($event);
        $store->persist($events);

        $this->assertSame('critical', $store->snapshot(20)['recent_jobs'][0]['pool_name']);
    }

    public function testFleetSummaryIsIndependentOfDashboardRowLimits()
    {
        $db = $this->app['db']->connection('sqlite');
        for ($index = 1; $index <= 51; $index++) {
            $db->table('efficient_queue_masters')->insert(array(
                'id' => 'master-' . $index, 'status' => 'running', 'last_pss_kb' => 100,
            ));
        }
        for ($index = 1; $index <= 501; $index++) {
            $db->table('efficient_queue_workers')->insert(array(
                'id' => 'worker-' . $index, 'master_id' => 'master-1', 'slot' => $index, 'state' => 'running',
            ));
        }

        $snapshot = $this->app->make(TelemetryStoreFactory::class)->make()->snapshot();

        $this->assertCount(50, $snapshot['masters']);
        $this->assertCount(500, $snapshot['workers']);
        $this->assertSame(51, $snapshot['summary']['masters']);
        $this->assertSame(501, $snapshot['summary']['workers']);
        $this->assertSame(501, $snapshot['summary']['running_jobs']);
        $this->assertSame(5100, $snapshot['summary']['pss_kb']);
    }

    public function testObserverReplayRetainsTheOriginalMasterStartTime()
    {
        $store = $this->app->make(TelemetryStoreFactory::class)->make();
        $started = $this->events()[0];
        $started['payload']['started_at'] = $started['timestamp'];
        $store->persist(array($started));

        $started['timestamp'] = '2026-08-07T08:00:00Z';
        $store->persist(array($started));

        $master = $store->snapshot()['masters'][0];
        $this->assertSame('2026-08-07 07:00:00', $master['started_at']);
        $this->assertSame('2026-08-07 08:00:00', $master['heartbeat_at']);
    }

    public function testMasterStartFallbackKeepsTheEventTimeInUtc()
    {
        $originalZone = date_default_timezone_get();
        date_default_timezone_set('America/Argentina/Buenos_Aires');
        try {
            $store = $this->app->make(TelemetryStoreFactory::class)->make();
            $store->persist(array($this->events()[0]));
            $master = $store->snapshot()['masters'][0];

            $this->assertSame('2026-08-07 07:00:00', $master['started_at']);
            $this->assertSame($master['started_at'], $master['created_at']);
            $this->assertSame($master['started_at'], $master['heartbeat_at']);
        } finally {
            date_default_timezone_set($originalZone);
        }
    }

    public function testItPrunesExpiredHistory()
    {
        $store = $this->app->make(TelemetryStoreFactory::class)->make();
        $store->persist($this->events());

        $deleted = $store->prune(new DateTimeImmutable('+1 day'));

        $this->assertGreaterThanOrEqual(3, $deleted);
        $this->assertCount(0, $store->snapshot(20)['recent_jobs']);
    }

    public function testPoolMigrationRollsBackAndCanBeReapplied()
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', array('--step' => 1, '--force' => true)));
        $this->assertFalse(Schema::hasColumn('efficient_queue_workers', 'pool_name'));
        $this->assertSame(0, Artisan::call('migrate', array('--force' => true)));
        $this->assertTrue(Schema::hasColumn('efficient_queue_workers', 'pool_name'));
    }

    private function events()
    {
        $time = '2026-08-07T07:00:00Z';

        return array(
            array('type' => 'master_started', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'host' => 'worker-a', 'pid' => 100,
                'connection' => 'redis', 'queues' => 'critical,default', 'workers' => 4,
                'package_version' => '0.1.0', 'php_version' => PHP_VERSION,
                'laravel_version' => $this->app->version(),
                'baseline_memory' => array('pss_kb' => 8000, 'uss_kb' => 6000),
            )),
            array('type' => 'worker_spawned', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'worker_id' => 'master-1:1:1',
                'slot' => 1, 'generation' => 1, 'pid' => 101,
            )),
            array('type' => 'worker_ready', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'worker_id' => 'master-1:1:1', 'slot' => 1,
            )),
            array('type' => 'job_started', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'worker_id' => 'master-1:1:1',
                'run_id' => 'run-1', 'job_id' => 'job-1', 'job_name' => 'App\\Jobs\\ReportJob',
                'connection' => 'redis', 'queue' => 'critical', 'attempt' => 1,
            )),
            array('type' => 'job_finished', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'worker_id' => 'master-1:1:1',
                'run_id' => 'run-1', 'status' => 'processed', 'duration_ms' => 19,
                'exception_message' => 'token=secret-value',
            )),
            array('type' => 'memory_sample', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'precise' => true,
                'totals' => array('rss_kb' => 18000, 'pss_kb' => 10240, 'uss_kb' => 7200, 'private_dirty_kb' => 2500),
                'members' => array(),
            )),
            array('type' => 'queue_depth', 'timestamp' => $time, 'payload' => array(
                'master_id' => 'master-1', 'connection' => 'redis', 'queue' => 'critical',
                'depth' => 3, 'approximate' => false,
            )),
        );
    }
}
