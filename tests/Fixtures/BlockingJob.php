<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class BlockingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $outputPath;
    public $releasePath;

    public function __construct($outputPath, $releasePath)
    {
        $this->outputPath = $outputPath;
        $this->releasePath = $releasePath;
    }

    public function handle()
    {
        file_put_contents($this->outputPath, 'started|' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
        $deadline = microtime(true) + 15;
        while (!file_exists($this->releasePath) && microtime(true) < $deadline) {
            usleep(50000);
        }
        file_put_contents($this->outputPath, 'finished|' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
    }
}
