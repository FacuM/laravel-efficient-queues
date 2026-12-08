<?php

namespace FacuM\EfficientQueues\Forking;

use FacuM\EfficientQueues\Contracts\ForkSanitizer;
use ReflectionClass;

class ForkSafetyGuard
{
    private $application;
    private $sanitizers = array();
    private $strict;
    private $warnings = array();

    public function __construct($application)
    {
        $this->application = $application;
        $this->strict = (bool) $application['config']->get('efficient-queues.fork_safety.strict', true);
    }

    public function seal()
    {
        $this->sanitizers = array();
        $this->warnings = array();
        $this->resolveSanitizers();
        $this->sanitizeDatabaseConnections();
        $this->sanitizeRedisConnections();
        $this->sanitizeQueueConnections();

        foreach ($this->sanitizers as $sanitizer) {
            $sanitizer->beforeFork($this->application);
        }

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }

        $this->auditOpenSockets();

        return $this->warnings;
    }

    public function verifySeal()
    {
        $this->sanitizeDatabaseConnections();
        $this->sanitizeRedisConnections();
        $this->sanitizeQueueConnections();
        $this->auditOpenSockets();

        return $this->warnings;
    }

    public function afterFork($role)
    {
        mt_srand((int) (microtime(true) * 1000000) ^ getmypid());

        foreach ($this->sanitizers as $sanitizer) {
            $sanitizer->afterFork($this->application, $role);
        }
    }

    private function resolveSanitizers()
    {
        $classes = (array) $this->application['config']->get('efficient-queues.fork_safety.sanitizers', array());
        foreach ($classes as $class) {
            $sanitizer = $this->application->make($class);
            if (!$sanitizer instanceof ForkSanitizer) {
                throw new ForkSafetyException($class . ' must implement ' . ForkSanitizer::class . '.');
            }
            $this->sanitizers[] = $sanitizer;
        }
    }

    private function sanitizeDatabaseConnections()
    {
        if (!$this->isResolved('db')) {
            return;
        }

        $manager = $this->application->make('db');
        $connections = $this->objectProperty($manager, 'connections');

        foreach ($connections as $name => $connection) {
            $class = get_class($connection);
            $isMongo = stripos($class, 'Mongo') !== false;
            if ($isMongo) {
                $this->failOrWarn('A MongoDB connection was resolved before the zygote was sealed: ' . $name . '.');
            }

            if (method_exists($connection, 'transactionLevel') && $connection->transactionLevel() > 0) {
                throw new ForkSafetyException('An active database transaction cannot cross a fork boundary: ' . $name . '.');
            }

            if (method_exists($connection, 'disconnect')) {
                $connection->disconnect();
            }
            if (method_exists($manager, 'purge')) {
                $manager->purge($name);
            }
        }
    }

    private function sanitizeRedisConnections()
    {
        if (!$this->isResolved('redis')) {
            return;
        }

        $manager = $this->application->make('redis');
        $connections = $this->objectProperty($manager, 'connections');
        foreach ($connections as $connection) {
            if (method_exists($connection, 'disconnect')) {
                $connection->disconnect();
            }
        }
        $this->clearObjectProperty($manager, 'connections');
    }

    private function sanitizeQueueConnections()
    {
        if (!$this->isResolved('queue')) {
            return;
        }

        $manager = $this->application->make('queue');
        $connections = $this->objectProperty($manager, 'connections');
        foreach ($connections as $name => $connection) {
            foreach (array('disconnect', 'close', 'quit') as $method) {
                if (method_exists($connection, $method)) {
                    $connection->{$method}();
                    break;
                }
            }
            if (method_exists($manager, 'forget')) {
                $manager->forget($name);
            }
        }
        $this->clearObjectProperty($manager, 'connections');
    }

    private function auditOpenSockets()
    {
        $directory = '/proc/' . getmypid() . '/fd';
        if (!is_dir($directory)) {
            $this->warnings[] = 'Open socket auditing is unavailable because /proc is not mounted.';
            return;
        }

        $allowed = (array) $this->application['config']->get('efficient-queues.fork_safety.allowed_socket_targets', array());
        $unexpected = array();
        foreach ((array) @scandir($directory) as $entry) {
            if ($entry === '.' || $entry === '..' || (int) $entry <= 2) {
                continue;
            }
            $target = @readlink($directory . '/' . $entry);
            if (!is_string($target) || strpos($target, 'socket:[') !== 0) {
                continue;
            }
            if (!in_array($target, $allowed, true)) {
                $unexpected[] = $entry . ' -> ' . $target;
            }
        }

        if ($unexpected) {
            $this->failOrWarn('Open sockets remain in the zygote: ' . implode(', ', $unexpected) . '.');
        }
    }

    private function failOrWarn($message)
    {
        if ($this->strict) {
            throw new ForkSafetyException($message);
        }
        $this->warnings[] = $message;
    }

    private function isResolved($abstract)
    {
        return method_exists($this->application, 'resolved') && $this->application->resolved($abstract);
    }

    private function objectProperty($object, $property)
    {
        try {
            $reflection = new ReflectionClass($object);
            while ($reflection) {
                if ($reflection->hasProperty($property)) {
                    $reflected = $reflection->getProperty($property);
                    $reflected->setAccessible(true);
                    $value = $reflected->getValue($object);
                    return is_array($value) ? $value : array();
                }
                $reflection = $reflection->getParentClass();
            }
        } catch (\Exception $exception) {
            $this->warnings[] = 'Unable to inspect ' . get_class($object) . ': ' . $exception->getMessage();
        }

        return array();
    }

    private function clearObjectProperty($object, $property)
    {
        try {
            $reflection = new ReflectionClass($object);
            while ($reflection) {
                if ($reflection->hasProperty($property)) {
                    $reflected = $reflection->getProperty($property);
                    $reflected->setAccessible(true);
                    $reflected->setValue($object, array());
                    return;
                }
                $reflection = $reflection->getParentClass();
            }
        } catch (\Exception $exception) {
            $this->warnings[] = 'Unable to clear ' . get_class($object) . ': ' . $exception->getMessage();
        }
    }
}
