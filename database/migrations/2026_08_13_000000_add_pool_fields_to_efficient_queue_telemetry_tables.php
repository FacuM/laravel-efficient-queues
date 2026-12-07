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
            if ($addColumn || $this->poolIndex($table) === false) {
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
        // PostgreSQL drops dependent indexes with the column, including in a non-default schema.
        $dropIndexFirst = Schema::getConnection()->getDriverName() !== 'pgsql';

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
            $index = $dropIndexFirst && in_array('pool_name', $columns, true) ? $this->poolIndex($table) : null;
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $index) {
                if (is_string($index)) {
                    $blueprint->dropIndex($index);
                }
                $blueprint->dropColumn(array_values($columns));
            });
        }
    }

    private function poolIndex($table)
    {
        $schema = Schema::getFacadeRoot();
        $connection = $schema->getConnection();
        $tablePrefix = $connection->getTablePrefix();
        $indexTable = $table;
        if ($connection->getConfig('prefix_indexes')) {
            $schemaSeparator = strrpos($table, '.');
            $indexTable = $schemaSeparator === false
                ? $tablePrefix . $table
                : substr_replace($table, $tablePrefix, $schemaSeparator + 1, 0);
        }
        $index = str_replace(array('-', '.'), '_', strtolower($indexTable . '_pool_name_index'));
        if (method_exists($schema, 'getIndexes')) {
            if ($connection->getDriverName() === 'pgsql') {
                // PostgreSQL applies its identifier limit when converting to its native name type.
                $index = $connection->selectOne('select cast(? as name) as index_name', array($index))->index_name;
            }
            foreach ($schema->getIndexes($table) as $definition) {
                if ($definition['name'] === $index && $definition['columns'] === array('pool_name')) {
                    return $index;
                }
            }

            return false;
        }
        if ($connection->getDriverName() === 'sqlite') {
            return $connection->selectOne(
                'select name from pragma_index_list(?) where name = ?',
                array($tablePrefix . $table, $index)
            ) !== null ? $index : false;
        }

        // On older MySQL and PostgreSQL builders the column drop removes its single-column index.
        return null;
    }
}
