<?php

namespace FacuM\EfficientQueues\Telemetry;

class RelationalTelemetryStore extends AbstractDatabaseTelemetryStore
{
    protected function withinWriteBoundary($callback)
    {
        $this->connection->transaction($callback);
    }
}
