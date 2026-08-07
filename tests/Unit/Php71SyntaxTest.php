<?php

namespace FacuM\EfficientQueues\Tests\Unit;

use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Php71SyntaxTest extends TestCase
{
    public function testProductionSourceParsesAsPhp71()
    {
        $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString('7.1'));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src'));
        $parsed = 0;

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $parser->parse(file_get_contents($file->getPathname()));
            $parsed++;
        }

        $this->assertGreaterThan(20, $parsed);
    }
}
