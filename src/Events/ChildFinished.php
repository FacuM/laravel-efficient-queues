<?php

namespace FacuM\EfficientQueues\Events;

class ChildFinished
{
    public $masterId;
    public $slot;
    public $pid;
    public $status;

    public function __construct($masterId, $slot, $pid, $status)
    {
        $this->masterId = $masterId;
        $this->slot = $slot;
        $this->pid = $pid;
        $this->status = $status;
    }
}
