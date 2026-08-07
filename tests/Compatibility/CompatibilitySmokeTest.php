<?php

namespace FacuM\EfficientQueues\Tests\Compatibility;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\EfficientQueuesServiceProvider;
use Orchestra\Testbench\TestCase;

class CompatibilitySmokeTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return array(EfficientQueuesServiceProvider::class);
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('efficient-queues.telemetry.enabled', false);
        $app['config']->set('efficient-queues.dashboard.enabled', false);
    }

    public function testPackageRegistersItsCommandsAndInstalledWorkerOptions()
    {
        $commands = $this->app->make('Illuminate\\Contracts\\Console\\Kernel')->all();
        $this->assertArrayHasKey('queue:cow-work', $commands);
        $this->assertArrayHasKey('efficient-queues:prune', $commands);

        $options = new CommandOptions(array(
            'name' => 'compatibility',
            'memory' => 96,
            'timeout' => 15,
            'sleep' => 1,
            'tries' => 3,
            'force' => false,
            'stop_when_empty' => true,
        ));
        $native = (new WorkerOptionsFactory())->make($options);

        $this->assertSame(96, $native->memory);
        $this->assertSame(15, $native->timeout);
        $this->assertSame(3, $native->maxTries);
    }
}
