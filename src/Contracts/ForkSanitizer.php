<?php

namespace FacuM\EfficientQueues\Contracts;

interface ForkSanitizer
{
    /**
     * Release resources that must not cross a fork boundary.
     *
     * @param  mixed  $application
     * @return void
     */
    public function beforeFork($application);

    /**
     * Reinitialize process-local state in a newly forked process.
     *
     * @param  mixed   $application
     * @param  string  $role
     * @return void
     */
    public function afterFork($application, $role);
}
