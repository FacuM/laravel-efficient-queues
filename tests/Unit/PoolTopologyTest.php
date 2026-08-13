<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use FacuM\EfficientQueues\Process\PoolTopology;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PoolTopologyTest extends TestCase
{
    public function testItNormalizesAndSortsPools()
    {
        $topology = new PoolTopology();

        $pools = $topology->normalize(array(
            array('name' => 'snapshots', 'queue' => 'snapshots', 'workers' => 0),
            array('name' => 'broadcasts', 'connection' => 'redis', 'queue' => 'broadcasts', 'workers' => '2'),
        ), 'database');

        $this->assertSame(array('broadcasts', 'snapshots'), array_keys($pools));
        $this->assertSame(2, $pools['broadcasts']['workers']);
        $this->assertSame('database', $pools['snapshots']['connection']);
    }

    public function testItRejectsTheCompleteTopologyWhenNamesAreDuplicated()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('names must be unique');

        (new PoolTopology())->normalize(array(
            array('name' => 'default', 'queue' => 'default', 'workers' => 1),
            array('name' => 'default', 'queue' => 'other', 'workers' => 1),
        ), 'redis');
    }

    public function testItRejectsNegativeOrNonIntegerWorkerCounts()
    {
        $topology = new PoolTopology();

        foreach (array(-1, 1.5, 'many') as $workers) {
            try {
                $topology->normalize(array(
                    array('name' => 'default', 'queue' => 'default', 'workers' => $workers),
                ), 'redis');
                $this->fail('Invalid workers value was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('non-negative integer', $exception->getMessage());
            }
        }
    }
}
