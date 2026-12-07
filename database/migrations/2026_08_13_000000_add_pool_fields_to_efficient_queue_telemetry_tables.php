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
                if (!Schema::hasColumn($prefix . 'workers', 'connection_name')) {
                    $table->string('connection_name', 191)->nullable();
                }
                if (!Schema::hasColumn($prefix . 'workers', 'queues')) {
                    $table->text('queues')->nullable();
                }
            });
        }

        foreach (array('workers', 'queue_depths', 'job_runs') as $suffix) {
            $table = $prefix . $suffix;
            if (!Schema::hasTable($table)) {
                continue;
            }
            $addColumn = !Schema::hasColumn($table, 'pool_name');
            if ($addColumn || $this->hasPoolIndex($table) === false) {
                Schema::table($table, function (Blueprint $blueprint) use ($addColumn) {
                    if ($addColumn) {
                        $blueprint->string('pool_name', 191)->nullable();
                    }
                    $blueprint->index('pool_name');
                });
            }
        }
    }

    public function down()
    {
        $prefix = config('efficient-queues.telemetry.table_prefix', 'efficient_queue_');

        foreach (array(
            'job_runs' => array('pool_name'),
            'queue_depths' => array('pool_name'),
            'workers' => array('pool_name', 'connection_name', 'queues'),
            'masters' => array('pools'),
        ) as $suffix => $columns) {
            $table = $prefix . $suffix;
            if (!Schema::hasTable($table)) {
                continue;
            }
            $columns = array_filter($columns, function ($column) use ($table) {
                return Schema::hasColumn($table, $column);
            });
            if (!$columns) {
                continue;
            }
            $dropIndex = in_array('pool_name', $columns, true) && $this->hasPoolIndex($table) === true;
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $dropIndex) {
                if ($dropIndex) {
                    $blueprint->dropIndex(array('pool_name'));
                }
                $blueprint->dropColumn(array_values($columns));
            });
        }
    }

    private function hasPoolIndex($table)
    {
        $schema = Schema::getFacadeRoot();
        $connection = $schema->getConnection();
        $tablePrefix = $connection->getTablePrefix();
        $indexTable = $connection->getConfig('prefix_indexes') ? $tablePrefix . $table : $table;
        $index = str_replace(array('-', '.'), '_', strtolower($indexTable . '_pool_name_index'));
        if (method_exists($schema, 'hasIndex')) {
            return $schema->hasIndex($table, $index);
        }
        if ($connection->getDriverName() === 'sqlite') {
            return $connection->selectOne(
                'select name from pragma_index_list(?) where name = ?',
                array($tablePrefix . $table, $index)
            ) !== null;
        }

        // On older MySQL and PostgreSQL builders the column drop removes its single-column index.
        return null;
    }
}
