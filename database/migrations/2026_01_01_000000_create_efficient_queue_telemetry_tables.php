<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateEfficientQueueTelemetryTables extends Migration
{
    public function up()
    {
        $prefix = config('efficient-queues.telemetry.table_prefix', 'efficient_queue_');

        if (!Schema::hasTable($prefix . 'masters')) {
            Schema::create($prefix . 'masters', function (Blueprint $table) {
                $table->string('id', 36)->primary();
                $table->string('host', 191)->nullable();
                $table->integer('pid')->nullable();
                $table->string('connection_name', 191)->nullable();
                $table->text('queues')->nullable();
                $table->text('pools')->nullable();
                $table->integer('worker_count')->default(1);
                $table->string('status', 32)->index();
                $table->string('stop_reason', 191)->nullable();
                $table->string('package_version', 32)->nullable();
                $table->string('php_version', 32)->nullable();
                $table->string('laravel_version', 32)->nullable();
                $table->bigInteger('baseline_pss_kb')->nullable();
                $table->bigInteger('baseline_uss_kb')->nullable();
                $table->bigInteger('last_pss_kb')->nullable();
                $table->bigInteger('last_uss_kb')->nullable();
                $table->timestamp('started_at')->nullable()->index();
                $table->timestamp('heartbeat_at')->nullable()->index();
                $table->timestamp('stopped_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable($prefix . 'workers')) {
            Schema::create($prefix . 'workers', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('master_id', 36)->index();
                $table->integer('slot');
                $table->string('pool_name', 191)->nullable()->index();
                $table->string('connection_name', 191)->nullable();
                $table->text('queues')->nullable();
                $table->integer('generation')->default(1);
                $table->integer('pid')->nullable()->index();
                $table->string('state', 32)->index();
                $table->string('current_run_id', 36)->nullable()->index();
                $table->integer('exit_code')->nullable();
                $table->integer('exit_signal')->nullable();
                $table->timestamp('spawned_at')->nullable();
                $table->timestamp('heartbeat_at')->nullable()->index();
                $table->timestamp('stopped_at')->nullable();
                $table->timestamps();
                $table->index(array('master_id', 'slot'));
            });
        }

        if (!Schema::hasTable($prefix . 'job_runs')) {
            Schema::create($prefix . 'job_runs', function (Blueprint $table) {
                $table->string('id', 36)->primary();
                $table->string('master_id', 36)->index();
                $table->string('worker_id', 64)->nullable()->index();
                $table->string('job_id', 191)->nullable();
                $table->string('job_name', 512);
                $table->string('connection_name', 191)->nullable();
                $table->string('queue', 191)->nullable()->index();
                $table->string('pool_name', 191)->nullable()->index();
                $table->integer('attempt')->default(0);
                $table->string('status', 32)->index();
                $table->bigInteger('duration_ms')->nullable();
                $table->string('exception_class', 512)->nullable();
                $table->text('exception_message')->nullable();
                $table->timestamp('started_at')->nullable()->index();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable($prefix . 'memory_samples')) {
            Schema::create($prefix . 'memory_samples', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('master_id', 36)->index();
                $table->bigInteger('rss_kb')->nullable();
                $table->bigInteger('pss_kb')->nullable();
                $table->bigInteger('uss_kb')->nullable();
                $table->bigInteger('private_dirty_kb')->nullable();
                $table->boolean('precise')->default(false);
                $table->text('members')->nullable();
                $table->timestamp('sampled_at')->index();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable($prefix . 'queue_depths')) {
            Schema::create($prefix . 'queue_depths', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('master_id', 36)->index();
                $table->string('connection_name', 191)->nullable();
                $table->string('queue', 191)->nullable()->index();
                $table->string('pool_name', 191)->nullable()->index();
                $table->bigInteger('depth')->nullable();
                $table->boolean('approximate')->default(true);
                $table->timestamp('sampled_at')->index();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down()
    {
        $prefix = config('efficient-queues.telemetry.table_prefix', 'efficient_queue_');
        Schema::dropIfExists($prefix . 'queue_depths');
        Schema::dropIfExists($prefix . 'memory_samples');
        Schema::dropIfExists($prefix . 'job_runs');
        Schema::dropIfExists($prefix . 'workers');
        Schema::dropIfExists($prefix . 'masters');
    }
}
