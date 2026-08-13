<?php

namespace FacuM\EfficientQueues\Events;

class ObserverBooting
{
    public $masterId;
    public $pid;

    public function __construct($masterId, $pid)
    {
        $this->masterId = $masterId;
        $this->pid = $pid;
    }
}
