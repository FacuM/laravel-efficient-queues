<?php

namespace FacuM\EfficientQueues\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Foundation\Application;

class AuthorizeDashboard
{
    private $gate;
    private $application;

    public function __construct(Gate $gate, Application $application)
    {
        $this->gate = $gate;
        $this->application = $application;
    }

    public function handle($request, Closure $next)
    {
        if ($this->application->environment('local', 'testing')) {
            return $next($request);
        }

        if ($this->gate->allows('viewEfficientQueues', array($request->user()))) {
            return $next($request);
        }

        abort(403);
    }
}
