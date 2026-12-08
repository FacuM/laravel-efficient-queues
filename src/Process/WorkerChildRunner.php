<?php

namespace FacuM\EfficientQueues\Process;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Compatibility\WorkerQueueProbe;
use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\Events\ChildBooting;
use FacuM\EfficientQueues\Events\ChildFinished;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Support\Identifiers;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

class WorkerChildRunner
{
    const EXIT_CONNECTION_LOST = 75;

    private $application;
    private $optionsFactory;

    public function __construct($application, WorkerOptionsFactory $optionsFactory)
    {
        $this->application = $application;
        $this->optionsFactory = $optionsFactory;
    }

    public function run($masterId, $slot, CommandOptions $commandOptions, IpcChannel $channel, $pool = null, $parentPid = null)
    {
        $parentPid = $parentPid === null ? posix_getppid() : $parentPid;
        $this->setProcessTitle($pool !== null
            ? 'efficient-queue: ' . $pool . ' slot ' . $slot
            : 'efficient-queue: slot ' . $slot);
        $this->dispatch(new ChildBooting(
            $masterId,
            $slot,
            getmypid(),
            $pool,
            $commandOptions->get('connection'),
            $commandOptions->get('queue')
        ));

        $state = array(
            'started' => false,
            'job' => null,
            'finished' => false,
            'run_id' => Identifiers::random(),
            'started_at' => null,
            'queue_probe' => null,
            'stopped_for_empty' => null,
            'empty_reported' => false,
            'restart_marker' => null,
            'pending_payload' => null,
            'exception_class' => null,
            'exception_message' => null,
            'pending_status' => null,
            'connection_lost_reported' => false,
        );

        $this->registerFatalReporter($channel, $masterId, $slot, $state);
        $worker = null;
        // A capped dynamic slot holds a reservation permit until it exits or starts a job.
        $yieldWhenEmpty = $pool !== null && $commandOptions->integer('max_jobs') > 0;

        try {
            $worker = $this->application->make('queue.worker');
            if ($commandOptions->bool('once') || $commandOptions->bool('stop_when_empty') || $yieldWhenEmpty) {
                $state['queue_probe'] = new WorkerQueueProbe(
                    $this->application,
                    $worker->getManager(),
                    $commandOptions->get('queue')
                );
                $worker->setManager($state['queue_probe']);
                $state['queue_probe']->observeCustomPop($worker);
            }
            $events = $this->application->make('events');
            $this->listenForJobEvents(
                $events,
                $worker,
                $channel,
                $masterId,
                $slot,
                $commandOptions,
                $state,
                $parentPid
            );

            $channel->send('worker_ready', array(
                'master_id' => $masterId,
                'slot' => $slot,
                'connection' => $commandOptions->get('connection'),
                'queues' => $commandOptions->get('queue'),
            ));

            if (posix_getppid() !== $parentPid) {
                return 0;
            }

            $workerOptions = $this->optionsFactory->make($yieldWhenEmpty
                ? $commandOptions->with('stop_when_empty', true)
                : $commandOptions);
            if ($commandOptions->bool('stop_when_empty') && !class_exists('Illuminate\\Queue\\WorkerStopReason')) {
                $state['restart_marker'] = QueueRestartMarker::read($this->application);
            }
            if ($commandOptions->bool('once')) {
                $status = 0;
                $outcome = 'skipped';
                if (($workerOptions->force || !$this->application->isDownForMaintenance()) && empty($worker->paused)) {
                    $status = $worker->runNextJob(
                        $commandOptions->get('connection'),
                        $commandOptions->get('queue'),
                        $workerOptions
                    );
                    $probe = $state['queue_probe'];
                    if ($state['started'] || $probe->outcome() === 'job' || $probe->emptySince() !== null) {
                        $outcome = 'completed';
                    } elseif ($probe->outcome() === 'error') {
                        $outcome = 'error';
                    }
                }
                $channel->send('worker_once_outcome', array('outcome' => $outcome));
            } elseif (($commandOptions->bool('stop_when_empty') || $yieldWhenEmpty) &&
                !property_exists($workerOptions, 'stopWhenEmpty')) {
                $status = $this->runLegacyProbe($worker, $commandOptions, $workerOptions, $yieldWhenEmpty);
            } else {
                $status = $worker->daemon(
                    $commandOptions->get('connection'),
                    $commandOptions->get('queue'),
                    $workerOptions
                );
            }

            $this->finishPendingException($channel, $state);

            $connectionLost = $this->reportConnectionLostIfNeeded(
                $worker,
                $channel,
                $masterId,
                $slot,
                $commandOptions,
                $state
            );

            if (!$connectionLost) {
                $this->reportQueueProbe($channel, $masterId, $slot, $commandOptions, $state);
            }

            $exitStatus = $connectionLost
                ? self::EXIT_CONNECTION_LOST
                : (is_int($status) ? $status : 0);
            $channel->send('worker_stopping', array(
                'master_id' => $masterId,
                'slot' => $slot,
                'status' => $exitStatus,
            ));
            $this->dispatch(new ChildFinished($masterId, $slot, getmypid(), $exitStatus, $pool));

            return $exitStatus;
        } catch (\Throwable $exception) {
            if ($worker && $this->reportConnectionLostIfNeeded(
                $worker,
                $channel,
                $masterId,
                $slot,
                $commandOptions,
                $state
            )) {
                $this->finishPendingException($channel, $state);
                $this->report($exception);
                return self::EXIT_CONNECTION_LOST;
            }
            $channel->send('worker_exception', array(
                'master_id' => $masterId,
                'slot' => $slot,
                'exception_class' => get_class($exception),
                'exception_message' => $this->truncate($exception->getMessage()),
            ));
            $this->report($exception);
            return 1;
        }
    }

    private function runLegacyProbe($worker, CommandOptions $options, $workerOptions, $yieldWhenEmpty)
    {
        // Laravel 5.5 has no stop-when-empty option. Run one iteration using its native worker hooks.
        $iteration = function ($connection, $queue, $options) use ($yieldWhenEmpty) {
            $this->listenForSignals();
            if (!$this->daemonShouldRun($options, $connection, $queue)) {
                $this->sleep(max(1, $options->sleep));

                return 0;
            }

            if ($this->shouldQuit || $this->paused) {
                return 0;
            }
            $queueConnection = $this->getManager()->connection($connection);
            if ($this->shouldQuit || $this->paused) {
                return 0;
            }
            $job = $this->getNextJob($queueConnection, $queue);
            $this->registerTimeoutHandler($job, $options);
            try {
                if ($job !== null) {
                    $this->runJob($job, $connection, $options);
                } elseif ($yieldWhenEmpty) {
                    $this->sleep($options->sleep);
                }
            } finally {
                pcntl_alarm(0);
            }

            return $this->memoryExceeded($options->memory) ? 12 : 0;
        };

        return $iteration->call($worker, $options->get('connection'), $options->get('queue'), $workerOptions);
    }

    private function listenForJobEvents($events, $worker, IpcChannel $channel, $masterId, $slot, CommandOptions $options, array &$state, $parentPid)
    {
        $loopingEvent = 'Illuminate\\Queue\\Events\\Looping';
        if (class_exists($loopingEvent)) {
            $events->listen($loopingEvent, function () use ($worker, $parentPid) {
                if (posix_getppid() !== $parentPid) {
                    $worker->shouldQuit = true;
                    return false;
                }
            });
        }

        $workerStoppingEvent = 'Illuminate\\Queue\\Events\\WorkerStopping';
        if (class_exists($workerStoppingEvent)) {
            $events->listen($workerStoppingEvent, function ($event) use (
                $worker,
                $channel,
                $masterId,
                $slot,
                $options,
                &$state
            ) {
                if (isset($event->reason->name)) {
                    $reason = $event->reason->name;
                    $state['stopped_for_empty'] = in_array($reason, array('QueueEmpty', 'QueueEmptyFor'), true);
                } elseif (isset($event->status) && (int) $event->status !== 0) {
                    $state['stopped_for_empty'] = false;
                }
                $this->finishPendingException($channel, $state);
                $connectionLost = $this->reportConnectionLostIfNeeded(
                    $worker,
                    $channel,
                    $masterId,
                    $slot,
                    $options,
                    $state
                );
                if (!$connectionLost) {
                    $this->reportQueueProbe($channel, $masterId, $slot, $options, $state);
                }
            });
        }

        $captureJob = function ($event) use ($channel, $masterId, $slot, $options, &$state) {
            if ($event->connectionName !== $options->get('connection') || !isset($event->job)) {
                return false;
            }
            if ($state['job'] === null) {
                $state['job'] = $event->job;
                $state['started'] = true;
                $state['started_at'] = microtime(true);
                $payload = JobMetadata::fromJob($event->job, $options->get('connection'));
                $payload['master_id'] = $masterId;
                $payload['slot'] = $slot;
                $payload['run_id'] = $state['run_id'];
                $this->sendJobEvent($channel, 'job_started', $payload);
            }

            return $state['job'] === $event->job;
        };

        $poppedEvent = 'Illuminate\\Queue\\Events\\JobPopped';
        if (class_exists($poppedEvent)) {
            $events->listen($poppedEvent, function ($event) use ($captureJob) {
                $captureJob($event);
            });
        }
        $events->listen(JobProcessing::class, function ($event) use ($captureJob) {
            $captureJob($event);
        });

        $events->listen(JobProcessed::class, function ($event) use ($worker, $channel, $masterId, $slot, $options, &$state, $captureJob) {
            if (!$captureJob($event)) {
                return;
            }
            if ($state['pending_status'] === 'failed') {
                $this->finishPendingException($channel, $state);
            } elseif (!$state['finished']) {
                $payload = JobMetadata::fromJob($event->job, $options->get('connection'));
                $payload['master_id'] = $masterId;
                $payload['slot'] = $slot;
                $payload['run_id'] = $state['run_id'];
                $payload['status'] = $this->processedStatus($event->job);
                $payload['duration_ms'] = $this->duration($state['started_at']);
                $this->sendJobEvent($channel, $payload['status'] === 'failed' ? 'job_failed' : 'job_finished', $payload);
                $state['finished'] = true;
            }
            $worker->shouldQuit = true;
        });

        $events->listen(JobExceptionOccurred::class, function ($event) use ($worker, $channel, $masterId, $slot, $options, &$state, $captureJob) {
            if (!$captureJob($event)) {
                return;
            }
            if (!$state['finished']) {
                $payload = JobMetadata::fromJob($event->job, $options->get('connection'));
                $payload['master_id'] = $masterId;
                $payload['slot'] = $slot;
                $payload['run_id'] = $state['run_id'];
                $state['pending_payload'] = $payload;
                $state['exception_class'] = get_class($event->exception);
                $state['exception_message'] = $this->truncate($event->exception->getMessage());
                if ($state['pending_status'] === null) {
                    $state['pending_status'] = 'exception';
                }
            }
            $worker->shouldQuit = true;
        });

        $events->listen(JobFailed::class, function ($event) use ($worker, $channel, $masterId, $slot, $options, &$state, $captureJob) {
            if (!$captureJob($event)) {
                return;
            }
            $payload = JobMetadata::fromJob($event->job, $options->get('connection'));
            $payload['master_id'] = $masterId;
            $payload['slot'] = $slot;
            $payload['run_id'] = $state['run_id'];
            $state['pending_payload'] = $payload;
            $state['pending_status'] = 'failed';
            $state['exception_class'] = get_class($event->exception);
            $state['exception_message'] = $this->truncate($event->exception->getMessage());
            $worker->shouldQuit = true;
        });

        $timedOutEvent = 'Illuminate\\Queue\\Events\\JobTimedOut';
        if (class_exists($timedOutEvent)) {
            $events->listen($timedOutEvent, function ($event) use ($channel, $masterId, $slot, $options, &$state) {
                if ($state['job'] !== $event->job) {
                    return;
                }
                if ($state['finished']) {
                    return;
                }
                $payload = JobMetadata::fromJob($event->job, $options->get('connection'));
                $payload['master_id'] = $masterId;
                $payload['slot'] = $slot;
                $payload['run_id'] = $state['run_id'];
                $payload['status'] = 'timed_out';
                $payload['duration_ms'] = $this->duration($state['started_at']);
                $payload['exception_class'] = 'Illuminate\\Queue\\TimeoutExceededException';
                $payload['exception_message'] = 'The job exceeded its configured timeout.';
                $this->sendJobEvent($channel, 'job_finished', $payload);
                $state['finished'] = true;
            });
        }
    }

    private function reportQueueProbe(IpcChannel $channel, $masterId, $slot, CommandOptions $options, array &$state)
    {
        $probe = $state['queue_probe'];
        $checkEmpty = $options->bool('stop_when_empty');
        if (!$probe || $state['empty_reported'] || ($options->bool('once') && !$checkEmpty)) {
            return;
        }
        if ($probe->outcome() === 'error') {
            $state['empty_reported'] = $channel->send('worker_read_failed');
            return;
        }
        if (!$checkEmpty) {
            return;
        }
        $startedAt = $probe->emptySince();
        if ($state['started'] || $state['stopped_for_empty'] === false ||
            ($startedAt === null && !$probe->customPopReturnedNull())) {
            return;
        }

        if ($this->restartMarkerChanged($state['restart_marker'])) {
            $state['stopped_for_empty'] = false;
            return;
        }

        if ($startedAt === null) {
            $state['empty_reported'] = $channel->send('worker_empty_unconfirmed');
            return;
        }

        $state['empty_reported'] = $channel->send('worker_empty', array(
            'master_id' => $masterId,
            'slot' => $slot,
            'probe_started_at' => $startedAt,
        ));
    }

    private function restartMarkerChanged($baseline)
    {
        if ($baseline === null) {
            return false;
        }
        $current = QueueRestartMarker::read($this->application);
        return $current !== null && $current['value'] !== $baseline['value'];
    }

    private function finishPendingException(IpcChannel $channel, array &$state)
    {
        if ($state['finished'] || !$state['pending_payload']) {
            return;
        }

        $payload = $state['pending_payload'];
        $payload['status'] = $state['pending_status'] === 'failed'
            ? 'failed'
            : $this->processedStatus($state['job']);
        if ($payload['status'] === 'processed') {
            $payload['status'] = $state['pending_status'] ?: 'exception';
        }
        $payload['duration_ms'] = $this->duration($state['started_at']);
        $payload['exception_class'] = $state['exception_class'];
        $payload['exception_message'] = $state['exception_message'];
        $this->sendJobEvent($channel, $payload['status'] === 'failed' ? 'job_failed' : 'job_finished', $payload);
        $state['finished'] = true;
    }

    private function sendJobEvent(IpcChannel $channel, $type, array $payload)
    {
        // The master needs these fields even when descriptive metadata cannot fit or be encoded.
        $fallback = array_intersect_key($payload, array_flip(array('run_id', 'attempt', 'status', 'duration_ms')));
        $channel->send($type, $payload, $fallback);
    }

    private function processedStatus($job)
    {
        if (method_exists($job, 'isReleased') && $job->isReleased()) {
            return 'released';
        }
        if (method_exists($job, 'hasFailed') && $job->hasFailed()) {
            return 'failed';
        }
        return 'processed';
    }

    private function workerLostConnection($worker, array $state)
    {
        if (property_exists($worker, 'lostConnection')) {
            return (bool) $worker->lostConnection;
        }

        return !$state['started'] && property_exists($worker, 'shouldQuit') && (bool) $worker->shouldQuit;
    }

    private function reportConnectionLost(IpcChannel $channel, $masterId, $slot, CommandOptions $commandOptions)
    {
        $channel->send('worker_connection_lost', array(
            'master_id' => $masterId,
            'slot' => $slot,
            'connection' => $commandOptions->get('connection'),
        ));
    }

    private function reportConnectionLostIfNeeded(
        $worker,
        IpcChannel $channel,
        $masterId,
        $slot,
        CommandOptions $commandOptions,
        array &$state
    ) {
        if ($state['connection_lost_reported']) {
            return true;
        }
        if (!$this->workerLostConnection($worker, $state)) {
            return false;
        }

        $state['connection_lost_reported'] = true;
        $this->reportConnectionLost($channel, $masterId, $slot, $commandOptions);

        return true;
    }

    private function duration($startedAt)
    {
        return $startedAt ? (int) round((microtime(true) - $startedAt) * 1000) : null;
    }

    private function truncate($message)
    {
        $limit = (int) $this->application['config']->get('efficient-queues.telemetry.exception_message_limit', 2048);
        if (function_exists('mb_substr')) {
            return mb_substr((string) $message, 0, $limit);
        }
        return substr((string) $message, 0, $limit);
    }

    private function registerFatalReporter(IpcChannel $channel, $masterId, $slot, array &$state)
    {
        register_shutdown_function(function () use ($channel, $masterId, $slot, &$state) {
            $error = error_get_last();
            if (!$error || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
                return;
            }
            $channel->send('worker_fatal', array(
                'master_id' => $masterId,
                'slot' => $slot,
                'run_id' => $state['run_id'],
                'started' => $state['started'],
                'error_type' => $error['type'],
                'error_message' => $this->truncate($error['message']),
            ));
        });
    }

    private function dispatch($event)
    {
        if ($this->application->bound('events')) {
            $this->application->make('events')->dispatch($event);
        }
    }

    private function report($exception)
    {
        if (!$this->application->bound('Illuminate\\Contracts\\Debug\\ExceptionHandler')) {
            return;
        }

        try {
            $this->application->make('Illuminate\\Contracts\\Debug\\ExceptionHandler')->report($exception);
        } catch (\Throwable $reportingException) {
            error_log('Efficient Queues could not report a child exception.');
        }
    }

    private function setProcessTitle($title)
    {
        if (function_exists('cli_set_process_title')) {
            @cli_set_process_title($title);
        }
    }
}
