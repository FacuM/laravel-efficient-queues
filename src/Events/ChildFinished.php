<?php

namespace FacuM\EfficientQueues\Events;

class ChildFinished
{
    public $masterId;
    public $slot;
    public $pid;
    public $status;
    public $pool;

    public function __construct($masterId, $slot, $pid, $status, $pool = null)
    {
        $this->masterId = $masterId;
        $this->slot = $slot;
        $this->pid = $pid;
        $this->status = $status;
        $this->pool = $pool;
    }
}
