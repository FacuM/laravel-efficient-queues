<?php

namespace FacuM\EfficientQueues\Forking;

use FacuM\EfficientQueues\Contracts\Preloader;

class PreloadManager
{
    private $application;

    public function __construct($application)
    {
        $this->application = $application;
    }

    public function preload()
    {
        $config = $this->application['config']->get('efficient-queues.preload', array());

        foreach ((array) $this->value($config, 'files', array()) as $file) {
            if (!is_string($file) || !is_file($file)) {
                throw new ForkSafetyException('Configured preload file does not exist: ' . (string) $file);
            }
            require_once $file;
        }

        foreach ((array) $this->value($config, 'classes', array()) as $class) {
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                throw new ForkSafetyException('Configured preload symbol could not be loaded: ' . (string) $class);
            }
        }

        foreach ((array) $this->value($config, 'preloaders', array()) as $preloaderClass) {
            $preloader = $this->application->make($preloaderClass);
            if (!$preloader instanceof Preloader) {
                throw new ForkSafetyException($preloaderClass . ' must implement ' . Preloader::class . '.');
            }
            $preloader->preload($this->application);
        }

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    private function value(array $config, $key, $default)
    {
        return array_key_exists($key, $config) ? $config[$key] : $default;
    }
}
