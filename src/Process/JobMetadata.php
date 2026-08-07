<?php

namespace FacuM\EfficientQueues\Process;

class JobMetadata
{
    public static function fromJob($job, $connection)
    {
        return array(
            'job_id' => self::call($job, 'getJobId'),
            'job_name' => self::call($job, 'resolveName', self::call($job, 'getName', get_class($job))),
            'connection' => self::call($job, 'getConnectionName', $connection),
            'queue' => self::call($job, 'getQueue'),
            'attempt' => (int) self::call($job, 'attempts', 0),
        );
    }

    private static function call($object, $method, $default = null)
    {
        if (!is_object($object) || !method_exists($object, $method)) {
            return $default;
        }

        try {
            $value = $object->{$method}();
            return $value === null ? $default : $value;
        } catch (\Throwable $exception) {
            return $default;
        }
    }
}
