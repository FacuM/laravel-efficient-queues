<?php

namespace FacuM\EfficientQueues\Events;

class ChildBooting
{
    public $masterId;
    public $slot;
    public $pid;
    public $pool;
    public $connection;
    public $queues;

    public function __construct($masterId, $slot, $pid, $pool = null, $connection = null, $queues = null)
    {
        $this->masterId = $masterId;
        $this->slot = $slot;
        $this->pid = $pid;
        $this->pool = $pool;
        $this->connection = $connection;
        $this->queues = $queues;
    }
}
