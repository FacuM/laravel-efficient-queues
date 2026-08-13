<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

use FacuM\EfficientQueues\Contracts\PoolTopologyResolver;
use RuntimeException;

class FilePoolTopologyResolver implements PoolTopologyResolver
{
    public function resolve()
    {
        $path = config('efficient-queues.tests.pool_topology_path');
        $contents = $path ? @file_get_contents($path) : false;
        $decoded = $contents === false ? null : json_decode($contents, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Test pool topology is unavailable.');
        }

        return $decoded;
    }
}
