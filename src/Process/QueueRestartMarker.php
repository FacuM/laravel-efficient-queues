<?php

namespace FacuM\EfficientQueues\Process;

final class QueueRestartMarker
{
    public static function read($application)
    {
        try {
            $value = $application->make('cache')->get('illuminate:queue:restart');
        } catch (\Throwable $exception) {
            return null;
        }

        // Laravel writes a Unix timestamp. Some stores return it as a decimal string.
        if (is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        }

        // A successful read without a valid marker is distinct from a failed read.
        return array('value' => is_int($value) && $value >= 0 ? $value : null);
    }
}
