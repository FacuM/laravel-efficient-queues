<?php

namespace FacuM\EfficientQueues\Contracts;

interface Preloader
{
    /**
     * Load immutable application code or data before the zygote is sealed.
     *
     * @param  mixed  $application
     * @return void
     */
    public function preload($application);
}
