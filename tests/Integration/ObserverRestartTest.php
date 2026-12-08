<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\Events\MasterStopping;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Process\CowMaster;
use FacuM\EfficientQueues\Process\ObserverRunner;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use FacuM\EfficientQueues\Tests\TestCase;

class ObserverRestartTest extends TestCase
{
    public function testWorkerSlotWaitsForAnEmptyBaselineBeforeTheStartupDeadline()
    {
        $master = $this->app->make(CowMaster::class);
        $state = new \ReflectionClass(CowMaster::class);
        $properties = array(
            'masterId' => 'restart-startup-test',
            'options' => new CommandOptions(array('connection' => 'sync', 'queue' => 'default', 'once' => true)),
            // Keep the assertion independent of how long the test runner is descheduled.
            'restartBaselineDeadline' => INF,
        );
        foreach ($properties as $name => $value) {
            $property = $state->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($master, $value);
        }

        $slots = $state->getProperty('slots');
        $slots->setAccessible(true);
        $ensureSlots = $state->getMethod('ensureSlots');
        $ensureSlots->setAccessible(true);
        $receive = $state->getMethod('handleObserverEvents');
        $receive->setAccessible(true);
        $cleanup = $state->getMethod('terminateRemainingChildren');
        $cleanup->setAccessible(true);

        try {
            $ensureSlots->invoke($master);
            $this->assertCount(0, $slots->getValue($master));

            $receive->invoke($master, array(
                array('type' => 'restart_baseline', 'payload' => array('value' => null)),
            ));
            $ensureSlots->invoke($master);
            $this->assertCount(1, $slots->getValue($master));
        } finally {
            $cleanup->invoke($master);
        }
    }

    public function testReplacementObserverDoesNotRestartForAPreviouslySeenMarker()
    {
        $master = $this->app->make(CowMaster::class);
        $receive = new \ReflectionMethod(CowMaster::class, 'handleObserverEvents');
        $receive->setAccessible(true);
        $stops = array();
        $this->app['events']->listen(MasterStopping::class, function ($event) use (&$stops) {
            $stops[] = $event->reason;
        });

        $receive->invoke($master, array(
            array('type' => 'restart_baseline', 'payload' => array('value' => 11)),
            array('type' => 'restart_baseline', 'payload' => array('value' => null)),
        ));
        $this->assertSame(array(), $stops);

        $receive->invoke($master, array(
            array('type' => 'restart_requested', 'payload' => array('current' => 11)),
        ));
        $this->assertSame(array(), $stops);

        $receive->invoke($master, array(
            array('type' => 'restart_requested', 'payload' => array('current' => 22)),
        ));
        $this->assertSame(array('queue_restart'), $stops);
    }

    public function testRestartSignalSurvivesFailedBaselineAndNotificationWrites()
    {
        $pair = IpcChannel::pair();
        $peer = new IpcChannel($pair[0]);
        $channel = new class($pair[1]) extends IpcChannel {
            public $writes = array();

            public function send($type, array $payload = array(), array $fallback = array())
            {
                if ($type === 'observer_ready') {
                    return true;
                }
                $this->writes[] = array($type, $payload);
                $attempts = count(array_keys(array_column($this->writes, 0), $type, true));

                return $attempts >= ($type === 'restart_baseline' ? 3 : 2);
            }
        };
        $cache = new class($peer) {
            private $peer;
            private $checks = 0;

            public function __construct(IpcChannel $peer)
            {
                $this->peer = $peer;
            }

            public function get($key)
            {
                $this->checks++;
                if ($this->checks === 1) {
                    throw new \RuntimeException('Cache temporarily unavailable.');
                }
                if ($this->checks === 6) {
                    $this->peer->send('observer_shutdown');
                }

                $reads = array(11, '11', '22', '33', new \stdClass());

                return $reads[$this->checks - 2];
            }
        };
        $this->app['config']->set('efficient-queues.telemetry.enabled', false);
        $this->app->instance('cache', $cache);

        try {
            $observer = new ObserverRunner($this->app, $this->app->make(TelemetryStoreFactory::class));
            $this->assertSame(0, $observer->run('test-master', $channel));
            $this->assertSame(array(
                array('restart_baseline', array('value' => 11)),
                array('restart_baseline', array('value' => 11)),
                array('restart_baseline', array('value' => 11)),
                array('restart_requested', array('current' => 22)),
                array('restart_requested', array('current' => 22)),
                array('restart_requested', array('current' => 33)),
            ), $channel->writes);
        } finally {
            $peer->close();
            $channel->close();
        }
    }
}
