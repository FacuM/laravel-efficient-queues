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

        if ($this->mode === 'nested-fail') {
            \Illuminate\Support\Facades\Queue::connection('sync')->push(new RecordingJob($this->outputPath));
            throw new \RuntimeException('The queued job failed after synchronous work.');
        }

        if ($this->mode === 'long-error') {
            throw new \RuntimeException(str_repeat('long job exception ', 200));
        }

        if ($this->mode === 'fail') {
            throw new RuntimeException('Lifecycle fixture failure: token=secret-value');
        }

        if ($this->mode === 'slow') {
            sleep(max(1, (int) $this->seconds));
        }

        if ($this->mode === 'sigkill-once' && $this->claimFailureMarker('sigkill')) {
            posix_kill(getmypid(), SIGKILL);
            sleep(30);
        }

        if ($this->mode === 'php-oom-once' && $this->claimFailureMarker('php-oom')) {
            $limit = memory_get_usage(true) + (16 * 1024 * 1024);
            ini_set('memory_limit', (string) $limit);
            $chunks = array();
            while (true) {
                $chunks[] = str_repeat('M', 4 * 1024 * 1024);
            }
        }
    }

    private function claimFailureMarker($suffix)
    {
        $handle = @fopen($this->outputPath . '.' . $suffix . '.marker', 'x');
        if ($handle === false) {
            return false;
        }

        fwrite($handle, (string) getmypid());
        fclose($handle);

        return true;
    }
}
