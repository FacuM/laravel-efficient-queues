<?php

namespace FacuM\EfficientQueues\Telemetry;

class TelemetryStoreFactory
{
    private $application;

    public function __construct($application)
    {
        $this->application = $application;
    }

    public function make()
    {
        $config = $this->application['config'];
        if (!$config->get('efficient-queues.telemetry.enabled', true)) {
            return new NullTelemetryStore();
        }

        $connectionName = $config->get('efficient-queues.telemetry.connection');
        $connection = $this->application->make('db')->connection($connectionName);
        $driver = $config->get('efficient-queues.telemetry.driver', 'auto');
        if ($driver === 'auto') {
            $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : 'relational';
        }

        $redactor = $this->resolveRedactor($config->get('efficient-queues.telemetry.redactor'));
        $arguments = array(
            $connection,
            $config->get('efficient-queues.telemetry.table_prefix', 'efficient_queue_'),
            $redactor,
            $config->get('efficient-queues.telemetry.exception_message_limit', 2048),
        );

        if ($driver === 'mongodb' || $driver === 'mongo') {
            return new MongoTelemetryStore($arguments[0], $arguments[1], $arguments[2], $arguments[3]);
        }

        return new RelationalTelemetryStore($arguments[0], $arguments[1], $arguments[2], $arguments[3]);
    }

    private function resolveRedactor($configured)
    {
        if ($configured && is_string($configured)) {
            $redactor = $this->application->make($configured);
            if (is_callable($redactor)) {
                return $redactor;
            }
        }

        return new DefaultTelemetryRedactor();
    }
}
