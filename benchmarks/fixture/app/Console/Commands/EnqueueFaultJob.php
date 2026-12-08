<?php

namespace App\Console\Commands;

use App\Jobs\FaultInjectionJob;
use Illuminate\Console\Command;

class EnqueueFaultJob extends Command
{
    protected $signature = 'fault:enqueue {mode} {identifier} {--duration=0} {--queue=faults}';
    protected $description = 'Enqueue one deterministic fault-injection job';

    public function handle(): int
    {
        $mode = (string) $this->argument('mode');
        $allowed = ['success', 'delay', 'sigkill-once', 'php-oom-once', 'kernel-oom-once', 'master-loss-once'];
        if (!in_array($mode, $allowed, true)) {
            $this->error('Unsupported fault mode: ' . $mode);
            return 64;
        }

        FaultInjectionJob::dispatch(
            $mode,
            (string) $this->argument('identifier'),
            max(0, (int) $this->option('duration'))
        )->onQueue((string) $this->option('queue'));

        $this->info('Enqueued fault job ' . $this->argument('identifier') . '.');
        return 0;
    }
}
