<?php

namespace FacuM\EfficientQueues\Contracts;

interface PoolTopologyResolver
{
    /**
     * Return the complete desired queue pool topology.
     *
     * @return array
     */
    public function resolve();
}
