<?php

namespace FacuM\EfficientQueues\Telemetry;

use DateTimeInterface;
use FacuM\EfficientQueues\Contracts\TelemetryStore;

class NullTelemetryStore implements TelemetryStore
{
    public function persist(array $events)
    {
    }

    public function snapshot($recentLimit = 100)
    {
        return array(
            'available' => false,
            'summary' => array(),
            'masters' => array(),
            'workers' => array(),
            'recent_jobs' => array(),
            'memory_samples' => array(),
            'queue_depths' => array(),
        );
    }

    public function prune(DateTimeInterface $before)
    {
        return 0;
    }
}
