<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Console\CommandOptions;
use PHPUnit\Framework\TestCase;

class WorkerOptionsFactoryTest extends TestCase
{
    public function testItMapsNormalizedOptionsOntoTheInstalledLaravelSignature()
    {
        $options = new CommandOptions(array(
            'name' => 'reports',
            'backoff' => 4,
            'memory' => 256,
            'timeout' => 25,
            'sleep' => 2,
            'tries' => 7,
            'force' => true,
            'stop_when_empty' => true,
            'stop_when_empty_for' => 3,
        ));

        $workerOptions = (new WorkerOptionsFactory())->make($options);

        $this->assertSame('reports', $workerOptions->name);
        $this->assertSame(4, $workerOptions->backoff);
        $this->assertSame(256, $workerOptions->memory);
        $this->assertSame(25, $workerOptions->timeout);
        $this->assertSame(7, $workerOptions->maxTries);
        $this->assertTrue($workerOptions->force);
        $this->assertTrue($workerOptions->stopWhenEmpty);
        $this->assertSame(1, $workerOptions->maxJobs);
        if (property_exists($workerOptions, 'stopWhenEmptyFor')) {
            $this->assertSame(0, $workerOptions->stopWhenEmptyFor);
        }
    }
}
