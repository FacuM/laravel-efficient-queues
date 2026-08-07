<?php

namespace App\Console\Commands;

use App\Jobs\MemoryWorkloadJob;
use Illuminate\Console\Command;

class EnqueueBenchmarkJobs extends Command
{
    protected $signature = 'benchmark:enqueue {scenario} {count} {duration} {queue-count}';
    protected $description = 'Enqueue deterministic benchmark jobs';

    public function handle(): int
    {
        $scenario = (string) $this->argument('scenario');
        $count = max(1, (int) $this->argument('count'));
        $duration = max(1, (int) $this->argument('duration'));
        $queueCount = max(1, (int) $this->argument('queue-count'));
        $writeMegabytes = max(0, (int) env('BENCHMARK_WRITE_MB', 8));

        if (!in_array($scenario, ['read', 'write'], true)) {
            $this->error('Scenario must be read or write.');
            return 64;
        }

        for ($index = 0; $index < $count; $index++) {
            $queue = 'benchmark-' . (($index % $queueCount) + 1);
            MemoryWorkloadJob::dispatch($scenario, $duration, $writeMegabytes)->onQueue($queue);
        }

        $this->info('Enqueued ' . $count . ' ' . $scenario . ' benchmark jobs.');
        return 0;
    }
}
