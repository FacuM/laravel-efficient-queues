<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use FacuM\EfficientQueues\Telemetry\DefaultTelemetryRedactor;
use PHPUnit\Framework\TestCase;

class DefaultTelemetryRedactorTest extends TestCase
{
    public function testItRedactsCommonCredentials()
    {
        $redactor = new DefaultTelemetryRedactor();
        $message = $redactor('password=hunter2 token:abc123 Authorization: Bearer signed-value');

        $this->assertStringNotContainsString('hunter2', $message);
        $this->assertStringNotContainsString('abc123', $message);
        $this->assertStringNotContainsString('signed-value', $message);
        $this->assertStringContainsString('[REDACTED]', $message);
    }
}
