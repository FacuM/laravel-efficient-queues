<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use FacuM\EfficientQueues\Memory\ProcessGroupMemorySampler;
use FacuM\EfficientQueues\Memory\ProcessMemoryReader;
use PHPUnit\Framework\TestCase;

class ProcessMemoryReaderTest extends TestCase
{
    public function testItReadsCurrentProcessMemoryWithoutDoubleCountingInterfaces()
    {
        $reader = new ProcessMemoryReader();
        $memory = $reader->read(getmypid());

        $this->assertGreaterThan(0, $memory['rss_kb']);
        if (is_readable('/proc/' . getmypid() . '/smaps_rollup')) {
            $this->assertTrue($memory['precise']);
            $this->assertGreaterThan(0, $memory['pss_kb']);
            $this->assertGreaterThanOrEqual(0, $memory['uss_kb']);
        }

        $sample = (new ProcessGroupMemorySampler($reader))->sample(array('test' => getmypid()));
        $this->assertCount(1, $sample['members']);
        $this->assertSame($sample['members'][0]['memory']['rss_kb'], $sample['totals']['rss_kb']);
    }
}
