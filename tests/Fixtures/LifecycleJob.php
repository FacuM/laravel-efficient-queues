<?php

namespace FacuM\EfficientQueues\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class LifecycleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $mode;
    public $outputPath;
    public $seconds;

    public function __construct($mode, $outputPath, $seconds = 0)
    {
        $this->mode = $mode;
        $this->outputPath = $outputPath;
        $this->seconds = $seconds;
    }

    public function handle()
    {
        file_put_contents(
            $this->outputPath,
            $this->mode . '|' . $this->attempts() . '|' . getmypid() . "\n",
            FILE_APPEND | LOCK_EX
        );

        if ($this->mode === 'release' && $this->attempts() === 1) {
            $this->release(0);
            return;
        }

        if ($this->mode === 'fail') {
            throw new RuntimeException('Lifecycle fixture failure: token=secret-value');
        }

        if ($this->mode === 'slow') {
            sleep(max(1, (int) $this->seconds));
        }
    }
}
