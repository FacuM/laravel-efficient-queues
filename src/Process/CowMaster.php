<?php

namespace FacuM\EfficientQueues\Process;

use FacuM\EfficientQueues\Console\CommandOptions;
use FacuM\EfficientQueues\EfficientQueues;
use FacuM\EfficientQueues\Events\MasterStopping;
use FacuM\EfficientQueues\Events\ObserverUnavailable;
use FacuM\EfficientQueues\Events\ZygotePreparing;
use FacuM\EfficientQueues\Events\ZygoteSealed;
use FacuM\EfficientQueues\Forking\ForkSafetyGuard;
use FacuM\EfficientQueues\Forking\PreloadManager;
use FacuM\EfficientQueues\Forking\RuntimeRequirements;
use FacuM\EfficientQueues\Ipc\IpcChannel;
use FacuM\EfficientQueues\Memory\ProcessGroupMemorySampler;
use FacuM\EfficientQueues\Memory\ProcessMemoryReader;
use FacuM\EfficientQueues\Support\Clock;
use FacuM\EfficientQueues\Support\Identifiers;

class CowMaster
{
    private const RESTART_BASELINE_WAIT_SECONDS = 1;
    private const CAPPED_EMPTY_RETRY_SECONDS = 0.1;

    private $application;
    private $requirements;
    private $preloader;
    private $forkSafety;
    private $memorySampler;
    private $memoryReader;
    private $clock;
    private $slots = array();
    private $generations = array();
    private $nextSpawnAt = array();
    private $cappedEmptyRetryAt = array();
    private $connectionFailures = array();
    private $observer;
    private $observerRestartAt = 0;
    private $restartBaseline;
    private $restartBaselineDeadline;
    private $hasRestartBaseline = false;
    private $shutdownRequested = false;
    private $shutdownReason = null;
    private $shutdownStartedAt;
    private $previousSignalHandlers = array();
    private $previousAsyncSignals;
    private $shutdownSignal;
    private $pauseSignal;
    private $paused = false;
    private $jobsStarted = 0;
    private $jobsFinished = 0;
    private $emptySlots = array();
    private $emptySince;
    private $warnedUnconfirmedCustomPop = false;
    private $acceptEmptyProbesAfter = 0;
    private $lastMemorySample = 0;
    private $masterId;
    private $baselineMemory = array();
    private $reporter;
    private $options;
    private $startedAt;
    private $dynamicPools = false;
    private $desiredPools = array();
    private $lastScheduledPool;

    public function __construct(
        $application,
        RuntimeRequirements $requirements,
        PreloadManager $preloader,
        ForkSafetyGuard $forkSafety,
        ProcessGroupMemorySampler $memorySampler,
        ProcessMemoryReader $memoryReader
    ) {
        $this->application = $application;
        $this->requirements = $requirements;
        $this->preloader = $preloader;
        $this->forkSafety = $forkSafety;
        $this->memorySampler = $memorySampler;
        $this->memoryReader = $memoryReader;
        $this->clock = new Clock();
    }

    public function run(CommandOptions $options, $reporter)
    {
        $this->requirements->assertSupported();
        $this->options = $options;
        $this->dynamicPools = (bool) $this->application['config']->get('efficient-queues.pools.resolver');
        $this->reporter = $reporter;
        $this->startedAt = $this->clock->microtime();
        $this->masterId = Identifiers::random();
        $this->setProcessTitle('efficient-queue: master');
        $this->dispatch(new ZygotePreparing($this->masterId));
        $this->preloader->preload();

        $this->forkSafety->seal();
        $this->baselineMemory = $this->memoryReader->read(getmypid());
        $this->dispatch(new ZygoteSealed($this->masterId, $this->baselineMemory));
        $warnings = array_unique($this->forkSafety->verifySeal());
        foreach ($warnings as $warning) {
            $this->report('warning', array('message' => $warning));
        }

        $masterPid = getmypid();
        $this->installSignalHandlers();
        try {
            $this->restartBaselineDeadline = $this->initialRestartBaselineDeadline($this->clock->microtime());
            $this->spawnObserver();
            $this->emitMasterStarted();

            while (!$this->canExit()) {
                $this->applySignals();
                $this->applyLimits();
                $this->ensureSlots();
                $this->pollChannels();
                $this->reapChildren();
                $this->sampleMemoryIfDue();
                $this->restartObserverIfDue();
                $this->advanceShutdown();
            }

            $this->finishObserver();
        } catch (\Throwable $failure) {
            if (getmypid() === $masterPid) {
                $this->drainAfterFailure();
            }
            throw $failure;
        } finally {
            if (getmypid() === $masterPid) {
                $this->terminateRemainingChildren();
                $this->restoreSignalHandlers();
            }
        }

        return $this->shutdownReason === 'fatal' ? 1 : 0;
    }

    private function initialRestartBaselineDeadline($now)
    {
        $deadline = $now + self::RESTART_BASELINE_WAIT_SECONDS;
        $maximumTime = $this->options->integer('max_time');
        if ($maximumTime > 0 && $deadline >= $this->startedAt + $maximumTime) {
            return $now;
        }

        return $deadline;
    }

    private function ensureSlots()
    {
        if ($this->shutdownRequested || $this->shutdownSignal !== null || $this->paused ||
            $this->pauseSignal === SIGUSR2) {
            return;
        }

        if ($this->restartBaselineDeadline !== null) {
            if (!$this->hasRestartBaseline && $this->clock->microtime() < $this->restartBaselineDeadline) {
                return;
            }
            $this->restartBaselineDeadline = null;
            if (!$this->hasRestartBaseline) {
                $this->report('warning', array(
                    'message' => 'Queue restart baseline unavailable at startup. Slots will start. Use SIGTERM to drain this master if needed.',
                ));
            }
        }

        if ($this->dynamicPools) {
            $this->ensureDynamicSlots();
            return;
        }

        $this->discardEarlyEmptyProbes(microtime(true));
        $workerCount = $this->options->bool('once') ? 1 : $this->options->integer('workers', 1);
        $poolName = $this->options->get('name', 'default');
        for ($slot = 1; $slot <= $workerCount; $slot++) {
            $slotKey = $this->slotKey($poolName, $slot);
            if ($this->slotExists($slotKey) || microtime(true) < $this->spawnTime($slotKey)) {
                continue;
            }
            if ($this->options->bool('stop_when_empty') && isset($this->emptySlots[$slotKey])) {
                continue;
            }
            if (!$this->hasReservationCapacity()) {
                continue;
            }
            $this->spawnWorker($poolName, $slot, $this->options);
            if ($this->shutdownRequested || $this->shutdownSignal !== null || $this->pauseSignal === SIGUSR2) {
                return;
            }
        }
    }

    private function ensureDynamicSlots()
    {
        $pools = $this->desiredPools;
        $limited = $this->options->integer('max_jobs') > 0;
        if ($limited && isset($pools[$this->lastScheduledPool])) {
            $offset = array_search($this->lastScheduledPool, array_column($pools, 'name'), true) + 1;
            $pools = array_merge(array_slice($pools, $offset), array_slice($pools, 0, $offset));
        }

        foreach ($pools as $pool) {
            $poolOptions = $this->options
                ->with('name', $pool['name'])
                ->with('connection', $pool['connection'])
                ->with('queue', $pool['queue'])
                ->with('workers', $pool['workers']);

            for ($slot = 1; $slot <= $pool['workers']; $slot++) {
                $slotKey = $this->slotKey($pool['name'], $slot);
                $retryAt = max($this->spawnTime($slotKey), $this->cappedEmptyRetryAt[$slotKey] ?? 0);
                if ($this->slotExists($slotKey) || $this->clock->microtime() < $retryAt) {
                    continue;
                }
                if (!$this->hasReservationCapacity()) {
                    return;
                }
                unset($this->cappedEmptyRetryAt[$slotKey]);
                $this->lastScheduledPool = $pool['name'];
                $this->spawnWorker($pool['name'], $slot, $poolOptions);
                if ($this->shutdownRequested || $this->shutdownSignal !== null || $this->pauseSignal === SIGUSR2) {
                    return;
                }
            }
        }
    }

    private function hasReservationCapacity()
    {
        $maximumJobs = $this->options->integer('max_jobs');
        if ($maximumJobs <= 0) {
            return true;
        }

        $unstarted = 0;
        foreach ($this->slots as $slot) {
            if (!$slot['started']) {
                $unstarted++;
            }
        }

        return ($this->jobsStarted + $unstarted) < $maximumJobs;
    }

    private function spawnWorker($poolName, $slotNumber, CommandOptions $workerOptions)
    {
        $pair = IpcChannel::pair();
        $slotKey = $this->slotKey($poolName, $slotNumber);
        $generation = isset($this->generations[$slotKey]) ? $this->generations[$slotKey] + 1 : 1;
        $workerKey = $slotKey . ':' . $generation;
        $workerId = $this->masterId . ':' . substr(hash('sha256', $workerKey), 0, 27);
        $masterPid = getmypid();
        $pid = $this->forkChild($pair, 'worker', function (IpcChannel $channel) use ($poolName, $slotNumber, $workerOptions, $masterPid) {
            $runner = $this->application->make(WorkerChildRunner::class);

            return $runner->run(
                $this->masterId,
                $slotNumber,
                $workerOptions,
                $channel,
                $this->dynamicPools ? $poolName : null,
                $masterPid
            );
        });

        if ($pid === -1) {
            fclose($pair[0]);
            fclose($pair[1]);
            $this->requestShutdown('fatal');
            $this->report('error', array('message' => 'Unable to fork worker slot ' . $slotNumber . '.'));
            return;
        }

        fclose($pair[1]);
        $this->generations[$slotKey] = $generation;
        $this->slots[$pid] = array(
            'pid' => $pid,
            'key' => $slotKey,
            'pool' => $poolName,
            'slot' => $slotNumber,
            'generation' => $generation,
            'worker_id' => $workerId,
            'channel' => new IpcChannel($pair[0], $this->maximumEventBytes()),
            'started' => false,
            'finished' => false,
            'empty_probe_at' => null,
            'empty_unconfirmed' => false,
            'read_failed' => false,
            'once_outcome' => null,
            'connection_lost' => false,
            'spawned_at' => microtime(true),
            'run_id' => null,
            'retiring' => false,
            'options' => $workerOptions,
        );

        $this->forward($this->event('worker_spawned', array(
            'master_id' => $this->masterId,
            'worker_id' => $workerId,
            'pool' => $poolName,
            'slot' => $slotNumber,
            'generation' => $generation,
            'pid' => $pid,
            'connection' => $workerOptions->get('connection'),
            'queues' => $workerOptions->get('queue'),
        )));
        $this->report('worker_spawned', array('pool' => $poolName, 'slot' => $slotNumber, 'pid' => $pid));
    }

    private function spawnObserver()
    {
        $pair = IpcChannel::pair();
        $pid = $this->forkChild($pair, 'observer', function (IpcChannel $channel) {
            $runner = $this->application->make(ObserverRunner::class);

            return $runner->run($this->masterId, $channel);
        });

        if ($pid === -1) {
            fclose($pair[0]);
            fclose($pair[1]);
            $this->observerRestartAt = microtime(true) + $this->observerRestartDelay();
            $this->report('warning', array('message' => 'Unable to fork the observer process.'));
            return;
        }

        fclose($pair[1]);
        $this->observer = array(
            'pid' => $pid,
            'channel' => new IpcChannel($pair[0], $this->maximumEventBytes()),
        );
        $this->observerRestartAt = 0;
        $this->report('observer_spawned', array('pid' => $pid));
    }

    private function pollChannels()
    {
        $read = array();
        $owners = array();

        if ($this->observer && $this->observer['channel']->isOpen()) {
            $stream = $this->observer['channel']->stream();
            $read[] = $stream;
            $owners[(int) $stream] = 'observer';
        }
        foreach ($this->slots as $pid => $slot) {
            if ($slot['channel']->isOpen()) {
                $stream = $slot['channel']->stream();
                $read[] = $stream;
                $owners[(int) $stream] = $pid;
            }
        }

        if (!$read) {
            usleep(50000);
            return;
        }

        $write = null;
        $except = null;
        $streams = $read;
        $changed = @stream_select($read, $write, $except, 0, 200000);
        if ($changed === 0) {
            return;
        }
        if ($changed === false) {
            // PHP's select can reject descriptors above FD_SETSIZE. All the channels are nonblocking.
            usleep(50000);
            $read = $streams;
        }

        foreach ($read as $stream) {
            $owner = $owners[(int) $stream];
            if ($owner === 'observer') {
                $this->handleObserverEvents($this->observer['channel']->receive());
            } elseif (isset($this->slots[$owner])) {
                $this->handleWorkerEvents($owner, $this->slots[$owner]['channel']->receive());
            }
        }
    }

    private function handleWorkerEvents($pid, array $events)
    {
        $reports = array();
        foreach ($events as $event) {
            if (!isset($this->slots[$pid])) {
                return;
            }
            $slot =& $this->slots[$pid];
            if (!isset($event['payload']) || !is_array($event['payload'])) {
                $event['payload'] = array();
            }
            $event['payload']['master_id'] = $this->masterId;
            $event['payload']['worker_id'] = $slot['worker_id'];
            $event['payload']['pool'] = $slot['pool'];
            $event['payload']['slot'] = $slot['slot'];
            $event['payload']['pid'] = isset($event['pid']) ? (int) $event['pid'] : (int) $pid;

            if ($event['type'] === 'job_started') {
                if (!$slot['started']) {
                    $slot['started'] = true;
                    $slot['run_id'] = isset($event['payload']['run_id']) ? $event['payload']['run_id'] : null;
                    $this->jobsStarted++;
                    $this->connectionFailures[$slot['key']] = 0;
                    $this->emptySlots = array();
                    $this->emptySince = null;
                }
                $reports[] = array('job_started', $event['payload']);
            } elseif ($event['type'] === 'job_finished' || $event['type'] === 'job_failed') {
                if (!$slot['finished']) {
                    $slot['finished'] = true;
                    $this->jobsFinished++;
                }
                $reports[] = array($event['type'], $event['payload']);
            } elseif ($event['type'] === 'worker_empty') {
                $slot['empty_probe_at'] = isset($event['payload']['probe_started_at'])
                    ? (float) $event['payload']['probe_started_at']
                    : null;
            } elseif ($event['type'] === 'worker_empty_unconfirmed') {
                $slot['empty_unconfirmed'] = true;
            } elseif ($event['type'] === 'worker_read_failed') {
                $slot['read_failed'] = true;
            } elseif ($event['type'] === 'worker_once_outcome') {
                $slot['once_outcome'] = $event['payload']['outcome'];
            } elseif ($event['type'] === 'worker_connection_lost') {
                if (!$this->shutdownRequested && !$slot['retiring']) {
                    $slot['connection_lost'] = true;
                    $reports[] = array('warning', array(
                        'message' => 'Worker slot ' . $slot['pool'] . ':' . $slot['slot'] . ' lost its queue connection.',
                    ));
                }
            } elseif ($event['type'] === 'worker_exception' || $event['type'] === 'worker_fatal') {
                $reports[] = array('error', $event['payload']);
            }

            $this->forward($event);
        }
        foreach ($reports as $report) {
            $this->report($report[0], $report[1]);
        }
    }

    private function handleObserverEvents(array $events)
    {
        foreach ($events as $event) {
            $payload = isset($event['payload']) ? $event['payload'] : array();
            if ($event['type'] === 'restart_baseline') {
                $value = isset($payload['value']) ? $payload['value'] : null;
                if (!$this->hasRestartBaseline) {
                    $this->restartBaseline = $value;
                    $this->hasRestartBaseline = true;
                } else {
                    $this->handleRestartMarker($value);
                }
            } elseif ($event['type'] === 'restart_requested') {
                $this->handleRestartMarker($payload['current'] ?? null);
            } elseif ($event['type'] === 'observer_error') {
                $this->report('warning', $payload);
            } elseif ($event['type'] === 'pool_topology' && $this->dynamicPools) {
                $this->applyPoolTopology(isset($payload['pools']) ? $payload['pools'] : array());
            }
        }
    }

    private function handleRestartMarker($marker)
    {
        if ($this->hasRestartBaseline && is_int($marker) && $marker >= 0 && $marker !== $this->restartBaseline) {
            $this->requestShutdown('queue_restart');
        }
    }

    private function applyPoolTopology(array $pools)
    {
        $next = array();
        foreach ($pools as $pool) {
            if (!is_array($pool) || !isset($pool['name'])) {
                return;
            }
            $next[$pool['name']] = $pool;
        }

        foreach ($this->desiredPools as $name => $previous) {
            $desired = $next[$name] ?? null;
            $retained = $desired && $desired['connection'] === $previous['connection'] &&
                $desired['queue'] === $previous['queue'] ? $desired['workers'] : 0;
            for ($number = $retained + 1; $number <= $previous['workers']; $number++) {
                unset($this->cappedEmptyRetryAt[$this->slotKey($name, $number)]);
            }
        }
        $this->desiredPools = $next;

        foreach ($this->slots as $pid => &$slot) {
            $desired = isset($next[$slot['pool']]) ? $next[$slot['pool']] : null;
            $definitionChanged = $desired && (
                $slot['options']->get('connection') !== $desired['connection'] ||
                $slot['options']->get('queue') !== $desired['queue']
            );
            $surplus = !$desired || $slot['slot'] > (int) $desired['workers'] || $definitionChanged;
            if (!$surplus || $slot['retiring']) {
                continue;
            }

            $slot['retiring'] = true;
            if (!$slot['started'] && empty($slot['reaped'])) {
                @posix_kill($pid, SIGTERM);
            }
        }
        unset($slot);

        $payload = array(
            'master_id' => $this->masterId,
            'pools' => array_values($next),
            'workers' => $this->desiredWorkerCount(),
        );
        $this->forward($this->event('pool_topology_updated', $payload));
        $this->report('pool_topology_updated', $payload);
    }

    private function reapChildren()
    {
        $pids = array_keys($this->slots);
        if ($this->observer) {
            $pids[] = $this->observer['pid'];
        }

        foreach ($pids as $pid) {
            if (isset($this->slots[$pid]['reap_status'])) {
                $this->handleReapedProcess($pid, $this->slots[$pid]['reap_status']);
                continue;
            }
            $status = 0;
            if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                if (isset($this->slots[$pid])) {
                    $this->slots[$pid]['reaped'] = true;
                    $this->slots[$pid]['reap_status'] = $status;
                } else {
                    $this->observer['reaped'] = true;
                }
                $this->handleReapedProcess($pid, $status);
            }
        }
    }

    private function handleReapedProcess($pid, $status)
    {
        if ($this->observer && $pid === $this->observer['pid']) {
            $this->handleObserverEvents($this->observer['channel']->receive());
            $this->observer['channel']->close();
            $this->observer = null;
            if (!$this->shutdownRequested) {
                $this->observerRestartAt = microtime(true) + $this->observerRestartDelay();
                $this->dispatch(new ObserverUnavailable($this->masterId, 'observer_exited'));
                $this->report('warning', array('message' => 'The observer exited and will be restarted.'));
            }
            return;
        }

        if (!isset($this->slots[$pid])) {
            return;
        }

        $remainingEvents = $this->slots[$pid]['channel']->receive();
        if ($remainingEvents) {
            $this->handleWorkerEvents($pid, $remainingEvents);
        }

        $slot = $this->slots[$pid];
        $exitCode = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null;
        $exitSignal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null;
        $connectionLost = !$this->shutdownRequested && !$slot['retiring'] &&
            ($slot['connection_lost'] || $exitCode === WorkerChildRunner::EXIT_CONNECTION_LOST);
        $bootFailed = !$this->shutdownRequested && !$slot['retiring'] &&
            !$slot['started'] && $exitCode !== 0;
        $needsBackoff = $connectionLost || $bootFailed || $slot['read_failed'];
        if ($needsBackoff && (microtime(true) - $slot['spawned_at']) >= $this->connectionFailureResetSeconds()) {
            $this->connectionFailures[$slot['key']] = 0;
        }
        $state = $connectionLost
            ? 'connection_lost'
            : ($slot['finished'] ? 'completed' : ($slot['started'] ? 'crashed' : 'exited'));

        if (!$this->shutdownRequested && !$this->paused && $this->options->bool('stop_when_empty') && !$slot['started']) {
            if ($exitCode === 0 && $slot['empty_probe_at'] !== null &&
                $slot['empty_probe_at'] >= $this->acceptEmptyProbesAfter) {
                $this->emptySlots[$slot['key']] = $slot['empty_probe_at'];
            } else {
                $this->emptySlots = array();
                $this->emptySince = null;
            }
        }

        if ($slot['started'] && !$slot['finished'] && $slot['run_id']) {
            $this->jobsFinished++;
            $this->forward($this->event('job_finished', array(
                'master_id' => $this->masterId,
                'worker_id' => $slot['worker_id'],
                'pool' => $slot['pool'],
                'slot' => $slot['slot'],
                'run_id' => $slot['run_id'],
                'status' => $connectionLost ? 'connection_lost' : ($exitSignal === SIGALRM ? 'timed_out' : 'crashed'),
                'exception_class' => null,
                'exception_message' => $exitSignal ? 'Worker terminated by signal ' . $exitSignal . '.' : 'Worker exited before a terminal job event.',
            )));
        }

        $slot['channel']->close();
        unset($this->slots[$pid]);
        $restartDelay = max(0, $this->options->integer('rest'));
        if ($needsBackoff) {
            $restartDelay = max($restartDelay, $this->connectionFailureBackoff($slot['key']));
        }
        $cappedDynamic = $this->dynamicPools && $this->options->integer('max_jobs') > 0;
        if (!$cappedDynamic && $slot['empty_unconfirmed'] && $exitCode === 0 && !$slot['started'] &&
            !$this->shutdownRequested && !$this->options->bool('once')) {
            $restartDelay = max($restartDelay, 1);
            if (!$this->warnedUnconfirmedCustomPop) {
                $this->warnedUnconfirmedCustomPop = true;
                $this->report('warning', array(
                    'code' => 'unconfirmed_custom_pop',
                    'message' => 'Custom queue pop returned null without confirming that every requested queue is empty through $pop. ' .
                        'The empty-queue check remains open; the worker will retry.',
                ));
            }
        }
        $now = $this->clock->microtime();
        $this->nextSpawnAt[$slot['key']] = $now + $restartDelay;
        if ($cappedDynamic && !$needsBackoff &&
            !$this->shutdownRequested && !$this->paused && $this->pauseSignal === null &&
            !$slot['retiring'] && !$slot['started'] && $exitCode === 0 &&
            ($slot['empty_probe_at'] !== null || $slot['empty_unconfirmed'])) {
            $this->cappedEmptyRetryAt[$slot['key']] = $now + self::CAPPED_EMPTY_RETRY_SECONDS;
        }
        $this->forward($this->event('worker_exited', array(
            'master_id' => $this->masterId,
            'worker_id' => $slot['worker_id'],
            'pool' => $slot['pool'],
            'slot' => $slot['slot'],
            'state' => $state,
            'exit_code' => $exitCode,
            'exit_signal' => $exitSignal,
        )));
        $this->report('worker_exited', array(
            'pool' => $slot['pool'],
            'slot' => $slot['slot'],
            'pid' => $pid,
            'state' => $state,
            'exit_code' => $exitCode,
            'exit_signal' => $exitSignal,
        ));

        if ($this->options->bool('once')) {
            $reason = 'fatal';
            if ($exitCode === 0 && $slot['once_outcome'] === 'skipped') {
                $reason = 'once_skipped';
            } elseif ($exitCode === 0 && ($slot['started'] || $slot['once_outcome'] === 'completed')) {
                $reason = 'once_completed';
            }
            $this->requestShutdown($reason);
        }

        $this->evaluateEmptyProbes(microtime(true));

        $maximumJobs = $this->options->integer('max_jobs');
        if ($maximumJobs > 0 && $this->jobsStarted >= $maximumJobs && !$this->slots) {
            $this->requestShutdown('max_jobs');
        }
    }

    private function evaluateEmptyProbes($now)
    {
        if ($this->paused || $this->pauseSignal !== null || $this->shutdownRequested || !$this->options->bool('stop_when_empty')) {
            return;
        }
        $this->discardEarlyEmptyProbes($now);
        $workerCount = $this->options->integer('workers', 1);
        if (count($this->emptySlots) < $workerCount || $this->hasActiveJobs()) {
            return;
        }
        if ($this->emptySince === null) {
            $this->emptySince = $now;
        }
        $emptyFor = max(0, $this->options->integer('stop_when_empty_for'));
        if ($now >= $this->emptySince + $emptyFor) {
            $this->requestShutdown('queue_empty');
            return;
        }

        $this->emptySlots = array();
        $nextProbe = $now + max(0.1, $this->options->integer('sleep', 1));
        $poolName = $this->options->get('name', 'default');
        for ($number = 1; $number <= $workerCount; $number++) {
            $this->nextSpawnAt[$this->slotKey($poolName, $number)] = $nextProbe;
        }
    }

    private function discardEarlyEmptyProbes($now)
    {
        $interval = $this->options->integer('stop_when_empty_for');
        if ($interval <= 0 || $this->emptySince === null) {
            return;
        }

        $deadline = $this->emptySince + $interval;
        if ($now >= $deadline) {
            foreach ($this->emptySlots as $slot => $probedAt) {
                if ($probedAt < $deadline) {
                    unset($this->emptySlots[$slot]);
                }
            }
        }
    }

    private function sampleMemoryIfDue()
    {
        $interval = max(1, (int) $this->application['config']->get('efficient-queues.process.memory_sample_interval_seconds', 2));
        if ((microtime(true) - $this->lastMemorySample) < $interval) {
            return;
        }

        $children = array();
        foreach ($this->slots as $slot) {
            $children[$slot['worker_id']] = $slot['pid'];
        }
        $processes = array(
            'master' => getmypid(),
            'observer' => $this->observer ? $this->observer['pid'] : null,
            'worker' => $children,
        );
        $sample = $this->memorySampler->sample($processes);
        $sample['master_id'] = $this->masterId;
        $this->forward($this->event('memory_sample', $sample));
        $this->lastMemorySample = microtime(true);

        $limitMb = (int) $this->application['config']->get('efficient-queues.fork_safety.maximum_parent_private_delta_mb', 64);
        $current = $this->memoryReader->read(getmypid());
        if ($limitMb > 0 && $current['uss_kb'] !== null && isset($this->baselineMemory['uss_kb']) && $this->baselineMemory['uss_kb'] !== null) {
            if (($current['uss_kb'] - $this->baselineMemory['uss_kb']) > ($limitMb * 1024)) {
                $this->requestShutdown('parent_private_memory');
            }
        }
    }

    private function applyLimits()
    {
        $maximumTime = $this->options->integer('max_time');
        if ($maximumTime > 0 && ($this->clock->microtime() - $this->startedAt) >= $maximumTime) {
            $this->requestShutdown('max_time');
        }

        $maximumJobs = $this->options->integer('max_jobs');
        if ($maximumJobs > 0 && $this->jobsStarted >= $maximumJobs && !$this->hasActiveJobs()) {
            $this->requestShutdown('max_jobs');
        }
    }

    private function requestShutdown($reason)
    {
        if ($this->shutdownRequested) {
            return;
        }
        $this->shutdownRequested = true;
        $this->shutdownReason = $reason;
        $this->shutdownStartedAt = microtime(true);
        $this->dispatch(new MasterStopping($this->masterId, $reason));
        $this->report('master_stopping', array('reason' => $reason));

        $this->signalWorkers(SIGTERM);
    }

    private function advanceShutdown()
    {
        if (!$this->shutdownRequested) {
            return;
        }

        $grace = (int) $this->application['config']->get('efficient-queues.process.shutdown_grace_seconds', 90);
        if ($grace <= 0) {
            return;
        }
        if ((microtime(true) - $this->shutdownStartedAt) < $grace) {
            return;
        }

        $this->signalWorkers(SIGKILL);
    }

    private function canExit()
    {
        return $this->shutdownRequested && !$this->slots;
    }

    private function finishObserver()
    {
        $reason = $this->shutdownReason ?: 'completed';
        $stopped = $this->event('master_stopped', array('master_id' => $this->masterId, 'reason' => $reason));
        $this->forward($stopped);
        $this->report('master_stopped', array(
            'reason' => $reason,
            'jobs_started' => $this->jobsStarted,
            'jobs_finished' => $this->jobsFinished,
        ));

        if (!$this->observer) {
            return;
        }

        $this->observer['channel']->send('observer_shutdown', array('master_id' => $this->masterId));
        $deadline = microtime(true) + 2;
        while (microtime(true) < $deadline) {
            $status = 0;
            $result = pcntl_waitpid($this->observer['pid'], $status, WNOHANG);
            if ($result === $this->observer['pid']) {
                $this->observer['channel']->close();
                $this->observer = null;
                return;
            }
            usleep(20000);
        }
        $this->stopAndReap($this->observer);
        $this->observer = null;
    }

    private function drainAfterFailure()
    {
        $this->reporter = null;
        $this->shutdownRequested = true;
        $this->shutdownReason = 'fatal';
        $this->shutdownStartedAt = microtime(true);
        $grace = (int) $this->application['config']->get('efficient-queues.process.shutdown_grace_seconds', 90);
        $this->signalWorkers(SIGTERM);

        try {
            while ($this->slots && ($grace <= 0 || microtime(true) < $this->shutdownStartedAt + $grace + 2)) {
                $this->pollChannels();
                $this->reapChildren();
                $this->advanceShutdown();
            }
            $this->finishObserver();
        } catch (\Throwable $ignored) {
            // The outer cleanup still reaps children and the original exception is propagated.
        }
    }

    private function terminateRemainingChildren()
    {
        $this->signalWorkers(SIGTERM);
        $grace = (int) $this->application['config']->get('efficient-queues.process.shutdown_grace_seconds', 90);
        $deadline = microtime(true) + $grace;
        while ($this->slots && ($grace <= 0 || microtime(true) < $deadline)) {
            foreach ($this->slots as $pid => $slot) {
                $result = pcntl_waitpid($pid, $status, WNOHANG);
                if ($result === $pid || ($result === -1 && pcntl_get_last_error() === PCNTL_ECHILD)) {
                    $slot['channel']->close();
                    unset($this->slots[$pid]);
                } else {
                    // Keep child event writes from blocking while the job drains.
                    $slot['channel']->receive();
                }
            }
            if ($this->slots) {
                usleep(20000);
            }
        }
        foreach ($this->slots as $slot) {
            $this->stopAndReap($slot);
        }
        $this->slots = array();
        if ($this->observer) {
            $this->stopAndReap($this->observer);
            $this->observer = null;
        }
    }

    private function stopAndReap(array $process)
    {
        $pid = $process['pid'];
        if (empty($process['reaped'])) {
            @posix_kill($pid, SIGKILL);
            do {
                $result = pcntl_waitpid($pid, $status);
            } while ($result === -1 && pcntl_get_last_error() === PCNTL_EINTR);
        }
        $process['channel']->close();
    }

    private function restartObserverIfDue()
    {
        if ($this->shutdownRequested || $this->observer || !$this->observerRestartAt) {
            return;
        }
        if (microtime(true) >= $this->observerRestartAt) {
            $this->spawnObserver();
            $this->emitMasterStarted();
        }
    }

    private function emitMasterStarted()
    {
        $pools = $this->dynamicPools ? array_values($this->desiredPools) : array(array(
            'name' => $this->options->get('name', 'default'),
            'connection' => $this->options->get('connection'),
            'queue' => $this->options->get('queue'),
            'workers' => $this->options->integer('workers', 1),
        ));
        $payload = array(
            'master_id' => $this->masterId,
            'host' => gethostname() ?: php_uname('n'),
            'pid' => getmypid(),
            'connection' => $this->options->get('connection'),
            'queues' => $this->options->get('queue'),
            'workers' => $this->dynamicPools ? $this->desiredWorkerCount() : $this->options->integer('workers', 1),
            'pools' => $pools,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $this->startedAt),
            'package_version' => EfficientQueues::VERSION,
            'php_version' => PHP_VERSION,
            'laravel_version' => method_exists($this->application, 'version') ? $this->application->version() : null,
            'baseline_memory' => $this->baselineMemory,
        );
        $this->forward($this->event('master_started', $payload));
        $this->report('master_started', $payload);
    }

    private function forward(array $event)
    {
        if ($this->observer && $this->observer['channel']->isOpen()) {
            $payload = isset($event['payload']) && is_array($event['payload']) ? $event['payload'] : array();
            $fallback = array();
            if (in_array($event['type'], array('job_started', 'job_finished', 'job_failed'), true)) {
                $fallback = array_intersect_key($payload, array_flip(array(
                    'master_id', 'worker_id', 'pool', 'run_id', 'attempt', 'status', 'duration_ms',
                )));
            } elseif ($event['type'] === 'memory_sample') {
                $fallback = array_intersect_key($payload, array_flip(array('master_id', 'totals', 'precise')));
            }
            $this->observer['channel']->send($event['type'], $payload, $fallback);
        }
    }

    private function event($type, array $payload)
    {
        return array(
            'type' => $type,
            'timestamp' => $this->clock->iso8601(),
            'pid' => getmypid(),
            'payload' => $payload,
        );
    }

    private function report($type, array $payload)
    {
        if (is_callable($this->reporter)) {
            call_user_func($this->reporter, $type, $payload);
        }
    }

    private function installSignalHandlers()
    {
        $this->previousAsyncSignals = pcntl_async_signals();
        foreach ($this->masterSignals() as $signal) {
            $this->previousSignalHandlers[$signal] = pcntl_signal_get_handler($signal);
        }
        pcntl_async_signals(true);
        foreach (array(SIGTERM => 'sigterm', SIGINT => 'sigint', SIGQUIT => 'sigquit') as $signal => $reason) {
            pcntl_signal($signal, function () use ($reason) {
                if ($this->shutdownSignal === null) {
                    $this->shutdownSignal = $reason;
                }
            });
        }
        foreach (array(SIGUSR2, SIGCONT) as $signal) {
            pcntl_signal($signal, function ($received) {
                $this->pauseSignal = $received;
            });
        }
        pcntl_signal(SIGCHLD, SIG_DFL);
    }

    private function applySignals()
    {
        if ($this->shutdownSignal !== null) {
            $this->requestShutdown($this->shutdownSignal);
        }
        if ($this->pauseSignal === null) {
            return;
        }

        $mask = array();
        pcntl_sigprocmask(SIG_BLOCK, array(SIGUSR2, SIGCONT), $mask);
        $signal = $this->pauseSignal;
        $this->pauseSignal = null;
        pcntl_sigprocmask(SIG_SETMASK, $mask);

        $this->paused = $signal === SIGUSR2;
        $this->emptySlots = array();
        $this->emptySince = null;
        $this->acceptEmptyProbesAfter = microtime(true);
        $this->signalWorkers($signal);
        $this->report($this->paused ? 'master_paused' : 'master_resumed', array());
    }

    private function restoreSignalHandlers()
    {
        foreach ($this->previousSignalHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        pcntl_async_signals($this->previousAsyncSignals);
    }

    private function forkChild(array $pair, $role, callable $run)
    {
        $mask = array();
        pcntl_sigprocmask(SIG_BLOCK, $this->masterSignals(), $mask);
        $pid = pcntl_fork();
        if ($pid === 0) {
            $this->runChild($pair, $role, $mask, $run);
        }
        pcntl_sigprocmask(SIG_SETMASK, $mask);

        return $pid;
    }

    private function runChild(array $pair, $role, array $mask, callable $run)
    {
        $channel = null;
        $status = 1;
        try {
            $this->resetChildSignalHandlers();
            pcntl_sigprocmask(SIG_SETMASK, $mask);
            fclose($pair[0]);
            $this->closeInheritedChannels();
            $channel = new IpcChannel($pair[1], $this->maximumEventBytes(), $role === 'worker');
            $this->forkSafety->afterFork($role);
            $status = $run($channel);
            $channel->close();
        } catch (\Throwable $exception) {
            $status = 1;
            if ($channel) {
                $channel->send($role === 'worker' ? 'worker_exception' : 'observer_error', array(
                    'message' => 'The ' . $role . ' process exited with an unhandled exception.',
                    'exception_class' => get_class($exception),
                ));
            }
        } finally {
            exit($status);
        }
    }

    private function masterSignals()
    {
        return array(SIGTERM, SIGINT, SIGQUIT, SIGUSR2, SIGCONT, SIGCHLD);
    }

    private function resetChildSignalHandlers()
    {
        foreach (array_merge($this->masterSignals(), array(SIGALRM)) as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
        pcntl_async_signals(true);
    }

    private function signalWorkers($signal)
    {
        foreach ($this->slots as $slot) {
            if (empty($slot['reaped'])) {
                @posix_kill($slot['pid'], $signal);
            }
        }
    }

    private function closeInheritedChannels()
    {
        if ($this->observer && $this->observer['channel']->isOpen()) {
            $this->observer['channel']->close();
        }
        foreach ($this->slots as $slot) {
            if ($slot['channel']->isOpen()) {
                $slot['channel']->close();
            }
        }
    }

    private function slotExists($slotKey)
    {
        foreach ($this->slots as $slot) {
            if ($slot['key'] === $slotKey) {
                return true;
            }
        }
        return false;
    }

    private function hasActiveJobs()
    {
        foreach ($this->slots as $slot) {
            if ($slot['started'] && !$slot['finished']) {
                return true;
            }
        }
        return false;
    }

    private function spawnTime($slot)
    {
        return isset($this->nextSpawnAt[$slot]) ? $this->nextSpawnAt[$slot] : 0;
    }

    private function slotKey($pool, $slot)
    {
        return (string) $pool . ':' . (int) $slot;
    }

    private function desiredWorkerCount()
    {
        $count = 0;
        foreach ($this->desiredPools as $pool) {
            $count += (int) $pool['workers'];
        }

        return $count;
    }

    private function maximumEventBytes()
    {
        return (int) $this->application['config']->get('efficient-queues.process.event_max_bytes', 16384);
    }

    private function observerRestartDelay()
    {
        return max(0.1, (float) $this->application['config']->get('efficient-queues.process.observer_restart_delay_seconds', 1));
    }

    private function connectionFailureBackoff($slot)
    {
        $failures = isset($this->connectionFailures[$slot]) ? $this->connectionFailures[$slot] + 1 : 1;
        $this->connectionFailures[$slot] = $failures;
        $base = max(0.1, (float) $this->application['config']->get(
            'efficient-queues.process.connection_failure_backoff_seconds',
            1
        ));
        $maximum = max($base, (float) $this->application['config']->get(
            'efficient-queues.process.connection_failure_backoff_max_seconds',
            30
        ));

        return min($maximum, $base * pow(2, min(10, $failures - 1)));
    }

    private function connectionFailureResetSeconds()
    {
        return max(1, (int) $this->application['config']->get(
            'efficient-queues.process.connection_failure_reset_seconds',
            30
        ));
    }

    private function dispatch($event)
    {
        if ($this->application->bound('events')) {
            $this->application->make('events')->dispatch($event);
        }
    }

    private function setProcessTitle($title)
    {
        if (function_exists('cli_set_process_title')) {
            @cli_set_process_title($title);
        }
    }
}
