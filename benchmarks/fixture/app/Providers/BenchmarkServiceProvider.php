<?php

namespace App\Providers;

use App\Benchmark\SharedFixture;
use App\Console\Commands\EnqueueBenchmarkJobs;
use App\Console\Commands\EnqueueFaultJob;
use Illuminate\Support\ServiceProvider;

class BenchmarkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SharedFixture::class, function () {
            return new SharedFixture(max(1, (int) env('BENCHMARK_FIXTURE_MB', 64)));
        });

        $this->app->make(SharedFixture::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([EnqueueBenchmarkJobs::class, EnqueueFaultJob::class]);
        }
    }
}
