<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use FacuM\EfficientQueues\Ipc\IpcChannel;
use PHPUnit\Framework\TestCase;

class IpcChannelTest extends TestCase
{
    public function testItTransfersFramedEventsAcrossAUnixSocketPair()
    {
        $pair = IpcChannel::pair();
        $writer = new IpcChannel($pair[0], 4096, true);
        $reader = new IpcChannel($pair[1], 4096, false);

        $this->assertTrue($writer->send('job_started', array('run_id' => 'run-1')));

        $events = array();
        for ($attempt = 0; $attempt < 20 && !$events; $attempt++) {
            $events = $reader->receive();
            usleep(1000);
        }

        $this->assertCount(1, $events);
        $this->assertSame('job_started', $events[0]['type']);
        $this->assertSame('run-1', $events[0]['payload']['run_id']);

        $writer->close();
        $reader->close();
    }

    public function testItReplacesOversizedEventsWithBoundedMetadata()
    {
        $pair = IpcChannel::pair();
        $writer = new IpcChannel($pair[0], 1024, true);
        $reader = new IpcChannel($pair[1], 1024, false);

        $this->assertFalse($writer->send('large', array('value' => str_repeat('x', 4096))));
        $events = $reader->receive();

        $this->assertSame('event_truncated', $events[0]['type']);
        $this->assertSame('large', $events[0]['payload']['original_type']);

        $writer->close();
        $reader->close();
    }

    public function testItRetainsLifecycleDataWhenDescriptiveMetadataCannotBeEncoded()
    {
        $pair = IpcChannel::pair();
        $writer = new IpcChannel($pair[0], 1024, true);
        $reader = new IpcChannel($pair[1], 1024);
        $fallback = array('run_id' => 'run-1');

        $this->assertTrue($writer->send('job_started', $fallback + array('job_name' => "\xFF"), $fallback));
        $events = $reader->receive();

        $this->assertCount(1, $events);
        $this->assertSame('job_started', $events[0]['type']);
        $this->assertSame($fallback, $events[0]['payload']);

        $writer->close();
        $reader->close();
    }
}
