<?php

namespace FacuM\EfficientQueues\Process;

use InvalidArgumentException;

class PoolTopology
{
    public function normalize($pools, $defaultConnection = null)
    {
        if (!is_array($pools)) {
            throw new InvalidArgumentException('Pool topology resolver must return an array.');
        }

        $normalized = array();
        $names = array();

        foreach ($pools as $pool) {
            if (!is_array($pool)) {
                throw new InvalidArgumentException('Every queue pool must be an array.');
            }

            $name = isset($pool['name']) ? trim((string) $pool['name']) : '';
            $queue = isset($pool['queue']) ? trim((string) $pool['queue']) : '';
            $connection = isset($pool['connection']) && $pool['connection'] !== null
                ? trim((string) $pool['connection'])
                : (string) $defaultConnection;
            $workers = isset($pool['workers']) ? $pool['workers'] : null;

            if ($name === '') {
                throw new InvalidArgumentException('Every queue pool requires a non-empty name.');
            }
            if (isset($names[$name])) {
                throw new InvalidArgumentException('Queue pool names must be unique: ' . $name . '.');
            }
            if ($queue === '') {
                throw new InvalidArgumentException('Queue pool ' . $name . ' requires a non-empty queue.');
            }
            if ($connection === '') {
                throw new InvalidArgumentException('Queue pool ' . $name . ' requires a connection.');
            }
            if (!is_int($workers) && !(is_string($workers) && preg_match('/^\d+$/', $workers))) {
                throw new InvalidArgumentException('Queue pool ' . $name . ' workers must be a non-negative integer.');
            }
            $workers = (int) $workers;
            if ($workers < 0) {
                throw new InvalidArgumentException('Queue pool ' . $name . ' workers must be a non-negative integer.');
            }

            $names[$name] = true;
            $normalized[$name] = array(
                'name' => $name,
                'connection' => $connection,
                'queue' => $queue,
                'workers' => $workers,
            );
        }

        ksort($normalized);

        return $normalized;
    }
}
