<?php

namespace FacuM\EfficientQueues\Console;

use FacuM\EfficientQueues\Process\CowMaster;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

class CowWorkCommand extends Command
{
    protected $signature = 'queue:cow-work
                            {connection? : The name of the queue connection to work}
                            {--name=default : The name of the worker}
                            {--queue= : The names of the queues to work}
                            {--daemon : Run the worker in daemon mode (deprecated)}
                            {--once : Process only the next job on the queue}
                            {--stop-when-empty : Stop when every slot observes an empty queue}
                            {--stop-when-empty-for=0 : Stop after the queue remains empty for this many seconds}
                            {--delay=0 : The delay for failed jobs (deprecated)}
                            {--backoff=0 : Seconds to wait before retrying an exceptional job}
                            {--max-jobs=0 : Maximum jobs to start across the complete master}
                            {--max-time=0 : Maximum seconds the master may run}
                            {--force : Run in maintenance mode}
                            {--memory=128 : Per-child memory limit in megabytes}
                            {--sleep=3 : Seconds a child sleeps when no job is available}
                            {--rest=0 : Seconds before replacing a completed slot}
                            {--timeout=60 : Maximum seconds a job may run}
                            {--tries=1 : Maximum attempts before a job is failed}
                            {--workers= : Number of concurrent one-job slots}
                            {--json : Emit newline-delimited JSON process events}';

    protected $description = 'Process Laravel queue jobs in copy-on-write child processes';

    private $applicationContainer;

    public function __construct(Container $application)
    {
        $this->applicationContainer = $application;
        parent::__construct();

        if ($application->make('config')->get('efficient-queues.replace_queue_work', false)) {
            $this->setName('queue:work');
        }
    }

    public function handle()
    {
        $config = $this->applicationContainer->make('config');
        $defaultConnection = $config->get('queue.default');
        $defaultWorkers = (int) $config->get('efficient-queues.workers', 1);
        $options = CommandOptions::fromCommand($this, $defaultConnection, $defaultWorkers);
        $stopWhenEmptyForWasProvided = method_exists($this->input, 'hasParameterOption') &&
            $this->input->hasParameterOption('--stop-when-empty-for');
        if ($config->get('efficient-queues.pools.resolver') &&
            ($options->bool('once') || $options->bool('stop_when_empty') ||
                $options->integer('stop_when_empty_for') > 0 || $stopWhenEmptyForWasProvided)) {
            $this->error('Dynamic queue pools do not support --once or --stop-when-empty options.');

            return 1;
        }
        if (!$options->get('queue')) {
            $options = $options->with(
                'queue',
                $config->get('queue.connections.' . $options->get('connection') . '.queue', 'default')
            );
        }
        $master = $this->applicationContainer->make(CowMaster::class);

        return $master->run($options, function ($type, array $payload) use ($options) {
            $this->renderEvent($type, $payload, $options->bool('json'));
        });
    }

    private function renderEvent($type, array $payload, $json)
    {
        if ($json) {
            $this->output->writeln(json_encode(array(
                'type' => $type,
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'payload' => $payload,
            ), JSON_UNESCAPED_SLASHES));
            return;
        }

        if ($type === 'master_started') {
            $this->info(sprintf(
                'Efficient Queues master %s started with %d copy-on-write slots.',
                substr($payload['master_id'], 0, 8),
                $payload['workers']
            ));
        } elseif ($type === 'pool_topology_updated') {
            $this->info(sprintf(
                'Queue pool topology updated: %d pools, %d desired slots.',
                isset($payload['pools']) ? count($payload['pools']) : 0,
                isset($payload['workers']) ? $payload['workers'] : 0
            ));
        } elseif ($type === 'job_started') {
            $this->line(sprintf(
                '<fg=yellow>RUNNING</> [%s] %s (pool %s, slot %d, PID %d)',
                isset($payload['queue']) ? $payload['queue'] : 'default',
                isset($payload['job_name']) ? $payload['job_name'] : 'Unknown job',
                isset($payload['pool']) ? $payload['pool'] : 'default',
                isset($payload['slot']) ? $payload['slot'] : 0,
                isset($payload['pid']) ? $payload['pid'] : 0
            ));
        } elseif ($type === 'job_finished' || $type === 'job_failed') {
            $status = isset($payload['status']) ? strtoupper($payload['status']) : strtoupper($type);
            $color = in_array(strtolower($status), array('failed', 'crashed', 'timed_out', 'exception', 'connection_lost'), true) ? 'red' : 'green';
            $this->line(sprintf(
                '<fg=' . $color . '>%s</> %s (%s ms)',
                $status,
                isset($payload['job_name']) ? $payload['job_name'] : 'Job',
                isset($payload['duration_ms']) ? $payload['duration_ms'] : '?'
            ));
        } elseif ($type === 'warning') {
            $this->warn(isset($payload['message']) ? $payload['message'] : json_encode($payload));
        } elseif ($type === 'error') {
            $this->error(isset($payload['message']) ? $payload['message'] : json_encode($payload));
        } elseif ($type === 'master_stopped') {
            $this->info(sprintf(
                'Efficient Queues stopped: %s; %d jobs started, %d jobs finished.',
                $payload['reason'],
                $payload['jobs_started'],
                $payload['jobs_finished']
            ));
        }
    }
}
