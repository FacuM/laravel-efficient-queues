<?php

namespace FacuM\EfficientQueues\Events;

class ZygotePreparing
{
    public $masterId;

    public function __construct($masterId)
    {
        $this->masterId = $masterId;
    }
}
