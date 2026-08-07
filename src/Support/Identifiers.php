<?php

namespace FacuM\EfficientQueues\Support;

class Identifiers
{
    public static function random()
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8) . '-' .
            substr($hex, 8, 4) . '-' .
            substr($hex, 12, 4) . '-' .
            substr($hex, 16, 4) . '-' .
            substr($hex, 20, 12);
    }
}
