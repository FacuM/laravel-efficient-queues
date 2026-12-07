<?php

namespace FacuM\EfficientQueues\Console;

class CommandOptions
{
    private $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function fromCommand($command, $defaultConnection, $defaultWorkers)
    {
        $names = array(
            'name', 'queue', 'once', 'stop-when-empty', 'stop-when-empty-for',
            'delay', 'backoff', 'max-jobs', 'max-time', 'force', 'memory',
            'sleep', 'rest', 'timeout', 'tries', 'workers', 'json',
        );
        $values = array();

        foreach ($names as $name) {
            $values[str_replace('-', '_', $name)] = self::readOption($command, $name);
        }

        $connection = $command->argument('connection');
        $values['connection'] = $connection ?: $defaultConnection;
        $values['workers'] = max(1, (int) ($values['workers'] ?: $defaultWorkers));
        $values['queue'] = $values['queue'] ?: null;
        $values['name'] = $values['name'] ?: 'default';
        $values['stop_when_empty'] = $values['stop_when_empty'] || (int) $values['stop_when_empty_for'] > 0;

        return new static($values);
    }

    private static function readOption($command, $name)
    {
        try {
            return $command->option($name);
        } catch (\Exception $exception) {
            return null;
        }
    }

    public function get($name, $default = null)
    {
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }

    public function bool($name)
    {
        return (bool) $this->get($name, false);
    }

    public function integer($name, $default = 0)
    {
        return (int) $this->get($name, $default);
    }

    public function all()
    {
        return $this->values;
    }

    public function with($name, $value)
    {
        $values = $this->values;
        $values[$name] = $value;

        return new static($values);
    }
}
