<?php

namespace FacuM\EfficientQueues\Events;

class MasterStopping
{
    public $masterId;
    public $reason;

    public function __construct($masterId, $reason)
    {
        $this->masterId = $masterId;
        $this->reason = $reason;
    }
}
