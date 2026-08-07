<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Tests\TestCase;

class PackageRegistrationTest extends TestCase
{
    public function testItRegistersTheCowWorkerCommandAndDashboardRoutes()
    {
        $commands = $this->app->make('Illuminate\\Contracts\\Console\\Kernel')->all();

        $this->assertArrayHasKey('queue:cow-work', $commands);
        $this->assertArrayHasKey('efficient-queues:prune', $commands);
        $this->assertNotNull($this->app->make('router')->getRoutes()->getByName('efficient-queues.dashboard'));
        $this->assertNotNull($this->app->make('router')->getRoutes()->getByName('efficient-queues.snapshot'));
    }

    public function testLocalDashboardIsReadableWithoutAProductionGate()
    {
        $response = $this->get('/efficient-queues');

        $response->assertOk();
        $response->assertSee('Efficient Queues');
        $response->assertSee('Payloads and stack traces are never stored by default');
    }
}
