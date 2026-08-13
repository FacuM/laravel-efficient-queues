<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Tests\Fixtures\FilePoolTopologyResolver;
use FacuM\EfficientQueues\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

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

    public function testDynamicPoolsRejectStaticEmptyAndOnceModes()
    {
        $this->app['config']->set('efficient-queues.pools.resolver', FilePoolTopologyResolver::class);

        foreach (array(
            array('--once' => true),
            array('--stop-when-empty' => true),
            array('--stop-when-empty-for' => 0),
        ) as $options) {
            $status = Artisan::call('queue:cow-work', $options);

            $this->assertSame(1, $status);
            $this->assertStringContainsString('Dynamic queue pools do not support', Artisan::output());
        }
    }
}
