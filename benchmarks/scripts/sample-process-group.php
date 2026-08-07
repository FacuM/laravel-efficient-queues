<?php

if ($argc !== 7) {
    fwrite(STDERR, "Usage: sample-process-group.php PGID IMPLEMENTATION SCENARIO CONCURRENCY RUN SAMPLE\n");
    exit(64);
}

$processGroup = (int) $argv[1];
$implementation = $argv[2];
$scenario = $argv[3];
$concurrency = (int) $argv[4];
$run = (int) $argv[5];
$sample = (int) $argv[6];

if ($processGroup <= 1) {
    fwrite(STDERR, "Refusing to inspect an invalid process group.\n");
    exit(64);
}

$processes = array();
$lines = array();
$status = 0;
exec('ps -eo pid=,pgid=', $lines, $status);
if ($status !== 0) {
    fwrite(STDERR, "Unable to enumerate processes.\n");
    exit(1);
}

foreach ($lines as $line) {
    if (!preg_match('/^\s*([0-9]+)\s+([0-9]+)\s*$/', $line, $matches)) {
        continue;
    }
    $pid = (int) $matches[1];
    if ((int) $matches[2] !== $processGroup) {
        continue;
    }
    $executable = @readlink('/proc/' . $pid . '/exe');
    if (!is_string($executable) || strpos(basename($executable), 'php') !== 0) {
        continue;
    }
    $memory = readMemory($pid);
    if ($memory !== null) {
        $processes[$pid] = $memory;
    }
}

if (!$processes) {
    fwrite(STDERR, "No PHP processes were found in process group " . $processGroup . ".\n");
    exit(2);
}

$totals = array('rss_kb' => 0, 'pss_kb' => 0, 'uss_kb' => 0, 'private_dirty_kb' => 0);
foreach ($processes as $memory) {
    foreach ($totals as $field => $value) {
        $totals[$field] += $memory[$field];
    }
}

fputcsv(STDOUT, array(
    gmdate('Y-m-d\TH:i:s\Z'),
    $implementation,
    $scenario,
    $concurrency,
    $run,
    $sample,
    count($processes),
    $totals['rss_kb'],
    $totals['pss_kb'],
    $totals['uss_kb'],
    $totals['private_dirty_kb'],
), ',', '"', '');

function readMemory($pid)
{
    $path = '/proc/' . (int) $pid . '/smaps_rollup';
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return null;
    }

    $fields = array();
    foreach ($lines as $line) {
        if (preg_match('/^([A-Za-z_]+):\s+([0-9]+)\s+kB$/', $line, $matches)) {
            $fields[$matches[1]] = (int) $matches[2];
        }
    }

    return array(
        'rss_kb' => isset($fields['Rss']) ? $fields['Rss'] : 0,
        'pss_kb' => isset($fields['Pss']) ? $fields['Pss'] : 0,
        'uss_kb' => (isset($fields['Private_Clean']) ? $fields['Private_Clean'] : 0)
            + (isset($fields['Private_Dirty']) ? $fields['Private_Dirty'] : 0)
            + (isset($fields['Private_Hugetlb']) ? $fields['Private_Hugetlb'] : 0),
        'private_dirty_kb' => isset($fields['Private_Dirty']) ? $fields['Private_Dirty'] : 0,
    );
}
