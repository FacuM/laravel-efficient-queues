<?php

namespace FacuM\EfficientQueues\Telemetry;

use DateTimeInterface;
use FacuM\EfficientQueues\Contracts\TelemetryStore;

abstract class AbstractDatabaseTelemetryStore implements TelemetryStore
{
    protected $connection;
    protected $prefix;
    protected $redactor;
    protected $messageLimit;

    public function __construct($connection, $prefix, $redactor, $messageLimit)
    {
        $this->connection = $connection;
        $this->prefix = $prefix;
        $this->redactor = $redactor;
        $this->messageLimit = max(128, (int) $messageLimit);
    }

    public function persist(array $events)
    {
        $this->withinWriteBoundary(function () use ($events) {
            foreach ($events as $event) {
                $this->persistEvent($event);
            }
        });
    }

    protected function withinWriteBoundary($callback)
    {
        $callback();
    }

    protected function persistEvent(array $event)
    {
        $type = isset($event['type']) ? $event['type'] : 'unknown';
        $payload = isset($event['payload']) && is_array($event['payload']) ? $event['payload'] : array();
        $timestamp = $this->databaseTimestamp(isset($event['timestamp']) ? $event['timestamp'] : null);

        if ($type === 'master_started') {
            $this->upsert($this->table('masters'), array('id' => $payload['master_id']), array(
                'host' => $this->value($payload, 'host'),
                'pid' => $this->value($payload, 'pid'),
                'connection_name' => $this->value($payload, 'connection'),
                'queues' => $this->encode($this->value($payload, 'queues')),
                'pools' => $this->encode($this->value($payload, 'pools', array())),
                'worker_count' => $this->value($payload, 'workers', 1),
                'status' => 'running',
                'package_version' => $this->value($payload, 'package_version'),
                'php_version' => $this->value($payload, 'php_version'),
                'laravel_version' => $this->value($payload, 'laravel_version'),
                'baseline_pss_kb' => $this->nested($payload, array('baseline_memory', 'pss_kb')),
                'baseline_uss_kb' => $this->nested($payload, array('baseline_memory', 'uss_kb')),
                'started_at' => $timestamp,
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
                'created_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'master_stopped') {
            $this->table('masters')->where('id', $this->value($payload, 'master_id'))->update(array(
                'status' => 'stopped',
                'stop_reason' => $this->value($payload, 'reason'),
                'stopped_at' => $timestamp,
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'worker_spawned') {
            $this->upsert($this->table('workers'), array('id' => $payload['worker_id']), array(
                'master_id' => $this->value($payload, 'master_id'),
                'slot' => $this->value($payload, 'slot'),
                'pool_name' => $this->value($payload, 'pool'),
                'connection_name' => $this->value($payload, 'connection'),
                'queues' => $this->value($payload, 'queues'),
                'generation' => $this->value($payload, 'generation', 1),
                'pid' => $this->value($payload, 'pid'),
                'state' => 'booting',
                'spawned_at' => $timestamp,
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
                'created_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'pool_topology_updated') {
            $this->table('masters')->where('id', $this->value($payload, 'master_id'))->update(array(
                'pools' => $this->encode($this->value($payload, 'pools', array())),
                'worker_count' => $this->value($payload, 'workers', 0),
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'worker_ready') {
            $this->updateWorker($payload, array('state' => 'idle', 'heartbeat_at' => $timestamp, 'updated_at' => $timestamp));
            return;
        }

        if ($type === 'worker_exited') {
            $this->updateWorker($payload, array(
                'state' => $this->value($payload, 'state', 'exited'),
                'exit_code' => $this->value($payload, 'exit_code'),
                'exit_signal' => $this->value($payload, 'exit_signal'),
                'stopped_at' => $timestamp,
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'job_started') {
            $this->upsert($this->table('job_runs'), array('id' => $payload['run_id']), array(
                'master_id' => $this->value($payload, 'master_id'),
                'worker_id' => $this->value($payload, 'worker_id'),
                'job_id' => $this->stringValue($payload, 'job_id'),
                'job_name' => $this->value($payload, 'job_name', 'Unknown job'),
                'connection_name' => $this->value($payload, 'connection'),
                'pool_name' => $this->value($payload, 'pool'),
                'queue' => $this->value($payload, 'queue'),
                'attempt' => $this->value($payload, 'attempt', 0),
                'status' => 'running',
                'started_at' => $timestamp,
                'updated_at' => $timestamp,
                'created_at' => $timestamp,
            ));
            $this->updateWorker($payload, array(
                'state' => 'running',
                'current_run_id' => $payload['run_id'],
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'job_finished' || $type === 'job_failed') {
            $message = $this->redact($this->value($payload, 'exception_message'));
            $this->table('job_runs')->where('id', $this->value($payload, 'run_id'))->update(array(
                'status' => $this->value($payload, 'status', $type === 'job_failed' ? 'failed' : 'processed'),
                'duration_ms' => $this->value($payload, 'duration_ms'),
                'exception_class' => $this->value($payload, 'exception_class'),
                'exception_message' => $message,
                'finished_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            $this->updateWorker($payload, array(
                'state' => 'stopping',
                'current_run_id' => null,
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'memory_sample') {
            $totals = $this->value($payload, 'totals', array());
            $this->table('memory_samples')->insert(array(
                'master_id' => $this->value($payload, 'master_id'),
                'rss_kb' => $this->value($totals, 'rss_kb'),
                'pss_kb' => $this->value($totals, 'pss_kb'),
                'uss_kb' => $this->value($totals, 'uss_kb'),
                'private_dirty_kb' => $this->value($totals, 'private_dirty_kb'),
                'precise' => $this->value($payload, 'precise', false) ? 1 : 0,
                'members' => $this->encode($this->value($payload, 'members', array())),
                'sampled_at' => $timestamp,
                'created_at' => $timestamp,
            ));
            $this->table('masters')->where('id', $this->value($payload, 'master_id'))->update(array(
                'last_pss_kb' => $this->value($totals, 'pss_kb'),
                'last_uss_kb' => $this->value($totals, 'uss_kb'),
                'heartbeat_at' => $timestamp,
                'updated_at' => $timestamp,
            ));
            return;
        }

        if ($type === 'queue_depth') {
            $this->table('queue_depths')->insert(array(
                'master_id' => $this->value($payload, 'master_id'),
                'connection_name' => $this->value($payload, 'connection'),
                'pool_name' => $this->value($payload, 'pool'),
                'queue' => $this->value($payload, 'queue'),
                'depth' => $this->value($payload, 'depth'),
                'approximate' => $this->value($payload, 'approximate', true) ? 1 : 0,
                'sampled_at' => $timestamp,
                'created_at' => $timestamp,
            ));
        }
    }

    public function snapshot($recentLimit = 100)
    {
        $limit = max(1, min(500, (int) $recentLimit));
        $masters = $this->rows($this->table('masters')->orderBy('heartbeat_at', 'desc')->limit(50)->get());
        $workers = $this->rows($this->table('workers')->orderBy('heartbeat_at', 'desc')->limit(500)->get());
        $jobs = $this->rows($this->table('job_runs')->orderBy('started_at', 'desc')->limit($limit)->get());
        $memory = $this->rows($this->table('memory_samples')->orderBy('sampled_at', 'desc')->limit(120)->get());
        $depths = $this->rows($this->table('queue_depths')->orderBy('sampled_at', 'desc')->limit(200)->get());

        $activeMasters = 0;
        $activePss = 0;
        foreach ($masters as $master) {
            if (isset($master['status']) && $master['status'] === 'running') {
                $activeMasters++;
                if (isset($master['last_pss_kb'])) {
                    $activePss += (int) $master['last_pss_kb'];
                }
            }
        }

        $activeWorkers = 0;
        $running = 0;
        foreach ($workers as $worker) {
            if (isset($worker['state']) && in_array($worker['state'], array('booting', 'idle', 'running', 'stopping'), true)) {
                $activeWorkers++;
            }
            if (isset($worker['state']) && $worker['state'] === 'running') {
                $running++;
            }
        }

        return array(
            'available' => true,
            'summary' => array(
                'masters' => $activeMasters,
                'workers' => $activeWorkers,
                'running_jobs' => $running,
                'recent_jobs' => count($jobs),
                'pss_kb' => $activePss,
            ),
            'masters' => $masters,
            'workers' => $workers,
            'recent_jobs' => $jobs,
            'memory_samples' => array_reverse($memory),
            'queue_depths' => $depths,
        );
    }

    public function prune(DateTimeInterface $before)
    {
        $timestamp = $before->format('Y-m-d H:i:s');
        $deleted = 0;
        $deleted += $this->table('job_runs')->where('started_at', '<', $timestamp)->delete();
        $deleted += $this->table('memory_samples')->where('sampled_at', '<', $timestamp)->delete();
        $deleted += $this->table('queue_depths')->where('sampled_at', '<', $timestamp)->delete();
        $deleted += $this->table('workers')->whereNotNull('stopped_at')->where('stopped_at', '<', $timestamp)->delete();
        $deleted += $this->table('masters')->whereNotNull('stopped_at')->where('stopped_at', '<', $timestamp)->delete();

        return $deleted;
    }

    protected function table($name)
    {
        return $this->connection->table($this->prefix . $name);
    }

    protected function upsert($builder, array $identity, array $values)
    {
        if (method_exists($builder, 'updateOrInsert')) {
            $builder->updateOrInsert($identity, $values);
            return;
        }

        $exists = $builder->where($identity)->exists();
        if ($exists) {
            $builder->where($identity)->update($values);
        } else {
            $builder->insert(array_merge($identity, $values));
        }
    }

    private function updateWorker(array $payload, array $values)
    {
        $workerId = $this->value($payload, 'worker_id');
        if ($workerId) {
            $this->table('workers')->where('id', $workerId)->update($values);
        }
    }

    private function databaseTimestamp($timestamp)
    {
        $unix = $timestamp ? strtotime($timestamp) : time();
        return gmdate('Y-m-d H:i:s', $unix === false ? time() : $unix);
    }

    private function redact($message)
    {
        if ($message === null) {
            return null;
        }
        $redacted = call_user_func($this->redactor, (string) $message);
        if (function_exists('mb_substr')) {
            return mb_substr($redacted, 0, $this->messageLimit);
        }
        return substr($redacted, 0, $this->messageLimit);
    }

    private function encode($value)
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        return json_encode($value, JSON_UNESCAPED_SLASHES);
    }

    private function stringValue(array $values, $key)
    {
        $value = $this->value($values, $key);
        return $value === null ? null : (string) $value;
    }

    protected function value(array $values, $key, $default = null)
    {
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    private function nested(array $values, array $path)
    {
        $current = $values;
        foreach ($path as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }
        return $current;
    }

    private function rows($rows)
    {
        $result = array();
        foreach ($rows as $row) {
            $result[] = json_decode(json_encode($row), true);
        }
        return $result;
    }
}
