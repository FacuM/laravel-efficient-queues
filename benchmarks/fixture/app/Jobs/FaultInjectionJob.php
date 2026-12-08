<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class FaultInjectionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout;

    public function __construct(
        private string $mode,
        private string $identifier,
        private int $durationSeconds = 0
    ) {
        $this->timeout = max(8, $durationSeconds + 2);
    }

    public function handle(): void
    {
        $this->record('started');

        if ($this->mode === 'sigkill-once' && $this->claimMarker()) {
            posix_kill(getmypid(), SIGKILL);
            sleep(60);
        }

        if ($this->mode === 'php-oom-once' && $this->claimMarker()) {
            $limit = memory_get_usage(true) + (24 * 1024 * 1024);
            ini_set('memory_limit', (string) $limit);
            $chunks = [];
            while (true) {
                $chunks[] = str_repeat('P', 8 * 1024 * 1024);
            }
        }

        if ($this->mode === 'master-loss-once' && $this->claimMarker()) {
            sleep(max(1, $this->durationSeconds));
            throw new \RuntimeException('The supervisor did not interrupt the held job.');
        }

        if ($this->mode === 'kernel-oom-once' && $this->claimMarker()) {
            $deadline = microtime(true) + 15;
            while (!is_file($this->markerPath() . '.armed')) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('The OOM allocator was not moved into its test cgroup.');
                }
                usleep(20000);
            }
            ini_set('memory_limit', '-1');
            $chunks = [];
            while (true) {
                $chunk = str_repeat('K', 8 * 1024 * 1024);
                $chunk[0] = 'O';
                $chunks[] = $chunk;
                usleep(10000);
            }
        }

        if ($this->mode === 'delay') {
            sleep(max(1, $this->durationSeconds));
        }

        $this->record('finished');
    }

    private function claimMarker(): bool
    {
        $handle = @fopen($this->markerPath(), 'x');
        if ($handle === false) {
            return false;
        }

        fwrite($handle, (string) getmypid());
        fclose($handle);

        return true;
    }

    private function markerPath(): string
    {
        return '/fault-results/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $this->identifier) . '.marker';
    }

    private function record(string $phase): void
    {
        file_put_contents(
            '/fault-results/events.log',
            implode('|', [
                gmdate('Y-m-d\TH:i:s\Z'),
                $this->identifier,
                $this->mode,
                $phase,
                (string) $this->attempts(),
                (string) getmypid(),
            ]) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
}
