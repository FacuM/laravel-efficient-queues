<?php

namespace FacuM\EfficientQueues\Console;

use DateTimeImmutable;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'efficient-queues:prune {--days= : Override the configured retention period}';
    protected $description = 'Prune expired Efficient Queues telemetry';

    private $factory;

    public function __construct(TelemetryStoreFactory $factory)
    {
        $this->factory = $factory;
        parent::__construct();
    }

    public function handle()
    {
        $configured = (int) config('efficient-queues.telemetry.retention_days', 7);
        $days = max(1, (int) ($this->option('days') ?: $configured));
        $deleted = $this->factory->make()->prune(new DateTimeImmutable('-' . $days . ' days'));
        $this->info('Pruned ' . $deleted . ' expired telemetry records.');

        return 0;
    }
}
