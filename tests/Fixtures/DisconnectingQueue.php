<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

use RuntimeException;

class DisconnectingQueue
{
    private $connectionName;

    public function setContainer($container)
    {
        return $this;
    }

    public function setConnectionName($name)
    {
        $this->connectionName = $name;

        return $this;
    }

    public function getConnectionName()
    {
        return $this->connectionName;
    }

    public function pop($queue = null, $index = 0)
    {
        throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
    }
}
