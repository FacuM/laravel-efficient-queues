<?php

namespace FacuM\EfficientQueues\Tests;

use FacuM\EfficientQueues\EfficientQueuesServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app)
    {
        return array(EfficientQueuesServiceProvider::class);
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('efficient-queues.telemetry.enabled', false);
        $app['config']->set('efficient-queues.dashboard.enabled', true);
        $app['config']->set('efficient-queues.process.memory_sample_interval_seconds', 1);
        $app['config']->set('efficient-queues.process.shutdown_grace_seconds', 10);
    }
}
