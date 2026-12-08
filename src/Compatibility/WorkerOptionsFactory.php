<?php

namespace FacuM\EfficientQueues\Compatibility;

use FacuM\EfficientQueues\Console\CommandOptions;
use Illuminate\Queue\WorkerOptions;
use ReflectionClass;

class WorkerOptionsFactory
{
    public function make(CommandOptions $options)
    {
        $values = array(
            'name' => $options->get('name', 'default'),
            'delay' => $options->integer('delay'),
            'backoff' => $options->get('backoff', 0),
            'memory' => $options->integer('memory', 128),
            'timeout' => $options->integer('timeout', 60),
            'sleep' => $options->integer('sleep', 3),
            'rest' => 0,
            'maxTries' => $options->integer('tries', 1),
            'force' => $options->bool('force'),
            'stopWhenEmpty' => $options->bool('stop_when_empty'),
            'stopWhenEmptyFor' => 0, // The master tracks consecutive empty observations across slots.
            'maxJobs' => 1,
            'maxTime' => 0,
        );

        $reflection = new ReflectionClass(WorkerOptions::class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = array();
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (array_key_exists($name, $values)) {
                $arguments[] = $values[$name];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                $arguments[] = null;
            }
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
