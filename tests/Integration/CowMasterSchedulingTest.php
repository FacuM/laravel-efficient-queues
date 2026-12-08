<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Process\CowMaster;
use FacuM\EfficientQueues\Support\Clock;
use FacuM\EfficientQueues\Tests\TestCase;

class CowMasterSchedulingTest extends TestCase
{
    public function testBaselineWaitDoesNotUseUpTheRunBudgetOrMoveItsDeadline()
    {
        $master = $this->app->make(CowMaster::class);
        $clock = new class extends Clock {
            public $now = 100.25;

            public function microtime()
            {
                return $this->now;
            }
        };
        $this->setState($master, 'clock', $clock);
        $this->setState($master, 'startedAt', 100.0);

        $this->setState($master, 'options', new CommandOptions(array('max_time' => 0)));
        $this->assertSame(101.25, $this->callMaster($master, 'initialRestartBaselineDeadline', $clock->now));

        $this->setState($master, 'options', new CommandOptions(array('max_time' => 2)));
        $this->assertSame(101.25, $this->callMaster($master, 'initialRestartBaselineDeadline', $clock->now));

        $this->setState($master, 'options', new CommandOptions(array('max_time' => 1)));
        $this->assertSame(100.25, $this->callMaster($master, 'initialRestartBaselineDeadline', $clock->now));
        $clock->now = 100.99;
        $this->callMaster($master, 'applyLimits');
        $this->assertNull($this->state($master, 'shutdownReason'));
        $clock->now = 101.0;
        $this->callMaster($master, 'applyLimits');
        $this->assertSame('max_time', $this->state($master, 'shutdownReason'));
    }

    public function testCappedSlotsDistinguishIdleDelaysFromPausesAndErrors()
    {
        $master = $this->app->make(CowMaster::class);
        $this->setState($master, 'dynamicPools', true);
        $this->setState($master, 'options', new CommandOptions(array('max_jobs' => 1)));
        $this->setState($master, 'clock', new class extends Clock {
            public function microtime()
            {
                return 100.0;
            }
        });
        $pool = array('name' => 'alpha', 'connection' => 'sync', 'queue' => 'alpha', 'workers' => 1);
        $this->callMaster($master, 'applyPoolTopology', array($pool));

        $this->reapIdleSlot($master, 'alpha', 'worker_empty');
        $this->assertSame(array('alpha:1' => 100.1), $this->state($master, 'cappedEmptyRetryAt'));
        $this->callMaster($master, 'ensureDynamicSlots');
        $this->assertSame(array(), $this->state($master, 'slots'));

        $this->reapIdleSlot($master, 'paused', null);
        $this->reapIdleSlot($master, 'failed', 'worker_read_failed');
        $this->assertSame(array('alpha:1' => 100.1), $this->state($master, 'cappedEmptyRetryAt'));
        $this->assertSame(
            array('alpha:1' => 100.0, 'paused:1' => 100.0, 'failed:1' => 101.0),
            $this->state($master, 'nextSpawnAt')
        );

        $this->callMaster($master, 'applyPoolTopology', array($pool));
        $this->assertSame(array('alpha:1' => 100.1), $this->state($master, 'cappedEmptyRetryAt'));
        $pool['queue'] = 'replacement';
        $this->callMaster($master, 'applyPoolTopology', array($pool));
        $this->assertSame(array(), $this->state($master, 'cappedEmptyRetryAt'));

        $this->reapIdleSlot($master, 'alpha', 'worker_empty_unconfirmed');
        $this->assertSame(array('alpha:1' => 100.1), $this->state($master, 'cappedEmptyRetryAt'));
        $this->assertSame(array(), $this->state($master, 'emptySlots'));
        $this->assertNull($this->state($master, 'emptySince'));
    }

    private function reapIdleSlot(CowMaster $master, $pool, $event)
    {
        $pair = IpcChannel::pair();
        $worker = new IpcChannel($pair[1]);
        try {
            $this->setState($master, 'slots', array(123 => array(
                'channel' => new IpcChannel($pair[0]),
                'key' => $pool . ':1', 'pool' => $pool, 'slot' => 1, 'worker_id' => $pool,
                'started' => false, 'finished' => false, 'retiring' => false,
                'connection_lost' => false, 'read_failed' => false, 'empty_probe_at' => null,
                'empty_unconfirmed' => false, 'spawned_at' => microtime(true),
            )));
            if ($event !== null) {
                $this->assertTrue($worker->send($event, array('probe_started_at' => 99.0)));
            }
            $this->callMaster($master, 'handleReapedProcess', 123, 0);
        } finally {
            $worker->close();
        }
    }

    private function setState(CowMaster $master, $name, $value)
    {
        $property = new \ReflectionProperty(CowMaster::class, $name);
        $property->setAccessible(true);
        $property->setValue($master, $value);
    }

    private function state(CowMaster $master, $name)
    {
        $property = new \ReflectionProperty(CowMaster::class, $name);
        $property->setAccessible(true);

        return $property->getValue($master);
    }

    private function callMaster(CowMaster $master, $name, ...$arguments)
    {
        $method = new \ReflectionMethod(CowMaster::class, $name);
        $method->setAccessible(true);

        return $method->invoke($master, ...$arguments);
    }
}
