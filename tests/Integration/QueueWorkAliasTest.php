<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Console\CowWorkCommand;
use FacuM\EfficientQueues\Tests\TestCase;

class QueueWorkAliasTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('efficient-queues.replace_queue_work', true);
    }

    public function testItCanReplaceTheNativeQueueWorkCommand()
    {
        $commands = $this->app->make('Illuminate\\Contracts\\Console\\Kernel')->all();

        $this->assertArrayHasKey('queue:work', $commands);
        $this->assertInstanceOf(CowWorkCommand::class, $commands['queue:work']);
        $this->assertArrayNotHasKey('queue:cow-work', $commands);
    }
}
