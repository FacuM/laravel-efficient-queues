<?php

namespace FacuM\EfficientQueues\Events;

class ZygoteSealed
{
    public $masterId;
    public $baselineMemory;

    public function __construct($masterId, array $baselineMemory)
    {
        $this->masterId = $masterId;
        $this->baselineMemory = $baselineMemory;
    }
}
