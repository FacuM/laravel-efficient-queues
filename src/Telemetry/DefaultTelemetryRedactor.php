<?php

namespace FacuM\EfficientQueues\Telemetry;

class DefaultTelemetryRedactor
{
    public function __invoke($message)
    {
        $patterns = array(
            '/(password|passwd|secret|token|api[_-]?key)(\s*[=:]\s*)[^\s,;]+/i',
            '/(Authorization:\s*(?:Bearer|Basic)\s+)[^\s]+/i',
            '/(mongodb(?:\+srv)?:\/\/[^:\s]+:)[^@\s]+@/i',
        );
        $replacements = array('$1$2[REDACTED]', '$1[REDACTED]', '$1[REDACTED]@');

        return preg_replace($patterns, $replacements, (string) $message);
    }
}
