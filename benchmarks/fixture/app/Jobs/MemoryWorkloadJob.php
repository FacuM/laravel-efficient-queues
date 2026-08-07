<?php

namespace App\Jobs;

use App\Benchmark\SharedFixture;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MemoryWorkloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout;

    public function __construct(
        private string $scenario,
        private int $durationSeconds,
        private int $writeMegabytes
    ) {
        $this->timeout = $durationSeconds + 30;
    }

    public function handle(SharedFixture $fixture): void
    {
        $writable = $this->scenario === 'write' ? $fixture->writableCopy($this->writeMegabytes) : null;
        $deadline = microtime(true) + $this->durationSeconds;
        $iteration = 0;
        $checksum = 0;

        while (microtime(true) < $deadline) {
            $checksum ^= $fixture->read($iteration);
            if ($writable !== null && $writable) {
                $checksum ^= ord($writable[$iteration % count($writable)][0]);
            }
            $iteration++;
            usleep(10000);
        }

        if ($checksum === PHP_INT_MIN) {
            throw new \RuntimeException('The workload checksum is unreachable.');
        }
    }
}
