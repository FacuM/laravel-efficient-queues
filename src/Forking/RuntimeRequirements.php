<?php

namespace FacuM\EfficientQueues\Forking;

class RuntimeRequirements
{
    public function assertSupported()
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            throw new ForkSafetyException('Efficient Queues must run in the PHP CLI SAPI.');
        }

        if (stripos(PHP_OS, 'WIN') === 0) {
            throw new ForkSafetyException('Efficient Queues requires a Unix-like operating system.');
        }

        $required = array(
            'pcntl_fork',
            'pcntl_waitpid',
            'pcntl_signal',
            'pcntl_signal_get_handler',
            'pcntl_sigprocmask',
            'pcntl_async_signals',
            'posix_getpid',
            'posix_kill',
            'stream_socket_pair',
        );

        foreach ($required as $function) {
            if (!function_exists($function)) {
                throw new ForkSafetyException($function . ' is required by Efficient Queues.');
            }
        }
    }
}
