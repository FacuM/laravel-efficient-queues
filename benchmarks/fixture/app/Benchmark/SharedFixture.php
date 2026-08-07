<?php

namespace App\Benchmark;

class SharedFixture
{
    private array $chunks = [];

    public function __construct(int $megabytes)
    {
        for ($index = 0; $index < max(1, $megabytes); $index++) {
            $prefix = hash('sha256', 'efficient-queues-' . $index);
            $this->chunks[] = $prefix . str_repeat(chr(65 + ($index % 26)), 1048576 - strlen($prefix));
        }
    }

    public function read(int $index): int
    {
        $chunk = $this->chunks[$index % count($this->chunks)];
        return strlen($chunk) ^ ord($chunk[$index % strlen($chunk)]);
    }

    public function writableCopy(int $megabytes): array
    {
        $copy = $this->chunks;
        $limit = min(max(0, $megabytes), count($copy));
        for ($index = 0; $index < $limit; $index++) {
            $copy[$index][0] = $copy[$index][0] === 'Z' ? 'A' : 'Z';
        }
        return $copy;
    }
}
