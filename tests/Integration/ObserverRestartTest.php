<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Process\ObserverRunner;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use FacuM\EfficientQueues\Tests\TestCase;

class ObserverRestartTest extends TestCase
{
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
                $secondAttempt = in_array($type, array_column($this->writes, 0), true);
                $this->writes[] = array($type, $payload);

                return $secondAttempt;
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
                if ($this->checks === 5) {
                    $this->peer->send('observer_shutdown');
                }

                $reads = array(new \stdClass(), 11, '11', '22', 11);

                return $reads[$this->checks - 1];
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
                array('restart_requested', array('current' => 22)),
                array('restart_requested', array('current' => 22)),
            ), $channel->writes);
        } finally {
            $peer->close();
            $channel->close();
        }
    }
}
