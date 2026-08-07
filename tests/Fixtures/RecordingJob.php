<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $outputPath;

    public function __construct($outputPath)
    {
        $this->outputPath = $outputPath;
    }

    public function handle()
    {
        file_put_contents($this->outputPath, getmypid() . "\n", FILE_APPEND | LOCK_EX);
    }
}
