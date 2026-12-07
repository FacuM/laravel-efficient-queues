<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPoolFieldsToEfficientQueueTelemetryTables extends Migration
{
    public function up()
    {
        $prefix = config('efficient-queues.telemetry.table_prefix', 'efficient_queue_');

        if (Schema::hasTable($prefix . 'masters') && !Schema::hasColumn($prefix . 'masters', 'pools')) {
            Schema::table($prefix . 'masters', function (Blueprint $table) {
                $table->text('pools')->nullable();
            });
        }

        if (Schema::hasTable($prefix . 'workers')) {
            Schema::table($prefix . 'workers', function (Blueprint $table) use ($prefix) {
                if (!Schema::hasColumn($prefix . 'workers', 'pool_name')) {
                    $table->string('pool_name', 191)->nullable()->index();
                }
                if (!Schema::hasColumn($prefix . 'workers', 'connection_name')) {
                    $table->string('connection_name', 191)->nullable();
                }
                if (!Schema::hasColumn($prefix . 'workers', 'queues')) {
                    $table->text('queues')->nullable();
                }
            });
        }

        if (Schema::hasTable($prefix . 'queue_depths') && !Schema::hasColumn($prefix . 'queue_depths', 'pool_name')) {
            Schema::table($prefix . 'queue_depths', function (Blueprint $table) {
                $table->string('pool_name', 191)->nullable()->index();
            });
        }

        if (Schema::hasTable($prefix . 'job_runs') && !Schema::hasColumn($prefix . 'job_runs', 'pool_name')) {
            Schema::table($prefix . 'job_runs', function (Blueprint $table) {
                $table->string('pool_name', 191)->nullable()->index();
            });
        }
    }

    public function down()
    {
        $prefix = config('efficient-queues.telemetry.table_prefix', 'efficient_queue_');

        if (Schema::hasTable($prefix . 'job_runs')) {
            Schema::table($prefix . 'job_runs', function (Blueprint $table) {
                $table->dropIndex(array('pool_name'));
                $table->dropColumn('pool_name');
            });
        }

        if (Schema::hasTable($prefix . 'queue_depths')) {
            Schema::table($prefix . 'queue_depths', function (Blueprint $table) {
                $table->dropIndex(array('pool_name'));
                $table->dropColumn('pool_name');
            });
        }
        if (Schema::hasTable($prefix . 'workers')) {
            Schema::table($prefix . 'workers', function (Blueprint $table) {
                $table->dropIndex(array('pool_name'));
                $table->dropColumn(array('pool_name', 'connection_name', 'queues'));
            });
        }
        if (Schema::hasTable($prefix . 'masters')) {
            Schema::table($prefix . 'masters', function (Blueprint $table) {
                $table->dropColumn('pools');
            });
        }
    }
}
