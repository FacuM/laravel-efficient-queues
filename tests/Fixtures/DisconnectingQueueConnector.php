<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

class DisconnectingQueueConnector
{
    public function connect(array $config)
    {
        return new DisconnectingQueue();
    }
}
