<?php

namespace FacuM\EfficientQueues\Support;

class Clock
{
    public function microtime()
    {
        return microtime(true);
    }

    public function iso8601()
    {
        $now = microtime(true);
        $milliseconds = (int) (($now - floor($now)) * 1000);

        return gmdate('Y-m-d\TH:i:s', (int) $now) . sprintf('.%03dZ', $milliseconds);
    }
}
