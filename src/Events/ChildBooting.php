<?php

namespace FacuM\EfficientQueues\Events;

class ChildBooting
{
    public $masterId;
    public $slot;
    public $pid;

    public function __construct($masterId, $slot, $pid)
    {
        $this->masterId = $masterId;
        $this->slot = $slot;
        $this->pid = $pid;
    }
}
