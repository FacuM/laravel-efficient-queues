<?php

$autoloadPath = getcwd() . '/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

if ($argc !== 5) {
    fwrite(STDERR, "Usage: analyze.php RAW_CSV SUMMARY_CSV SUMMARY_JSON REPORT_MD\n");
    exit(64);
}

$rawPath = $argv[1];
$summaryCsvPath = $argv[2];
$summaryJsonPath = $argv[3];
$reportPath = $argv[4];
$handle = fopen($rawPath, 'r');
if (!$handle) {
    fwrite(STDERR, "Unable to read raw benchmark data.\n");
    exit(1);
}

$header = fgetcsv($handle, null, ',', '"', '');
$runs = array();
while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
    if (count($row) !== count($header)) {
        continue;
    }
    $record = array_combine($header, $row);
    $key = implode('|', array($record['scenario'], $record['concurrency'], $record['implementation'], $record['run']));
    foreach (array('processes', 'rss_kb', 'pss_kb', 'uss_kb', 'private_dirty_kb') as $field) {
        $runs[$key][$field][] = (float) $record[$field];
    }
    $runs[$key]['scenario'] = $record['scenario'];
    $runs[$key]['concurrency'] = (int) $record['concurrency'];
    $runs[$key]['implementation'] = $record['implementation'];
}
fclose($handle);

$groups = array();
foreach ($runs as $run) {
    $groupKey = implode('|', array($run['scenario'], $run['concurrency'], $run['implementation']));
    foreach (array('processes', 'rss_kb', 'pss_kb', 'uss_kb', 'private_dirty_kb') as $field) {
        $groups[$groupKey][$field][] = median($run[$field]);
    }
    $groups[$groupKey]['scenario'] = $run['scenario'];
    $groups[$groupKey]['concurrency'] = $run['concurrency'];
    $groups[$groupKey]['implementation'] = $run['implementation'];
}

$implementations = array();
foreach ($groups as $group) {
    $key = $group['scenario'] . '|' . $group['concurrency'];
    $implementation = $group['implementation'];
    $implementations[$key][$implementation] = array(
        'processes' => median($group['processes']),
        'rss_kb' => median($group['rss_kb']),
        'pss_kb' => median($group['pss_kb']),
        'uss_kb' => median($group['uss_kb']),
        'private_dirty_kb' => median($group['private_dirty_kb']),
    );
}

$summary = array();
foreach ($implementations as $key => $values) {
    if (!isset($values['official'], $values['cow'])) {
        continue;
    }
    list($scenario, $concurrency) = explode('|', $key);
    $officialPss = $values['official']['pss_kb'];
    $cowPss = $values['cow']['pss_kb'];
    $summary[] = array(
        'scenario' => $scenario,
        'concurrency' => (int) $concurrency,
        'official_processes' => round($values['official']['processes'], 1),
        'cow_processes' => round($values['cow']['processes'], 1),
        'official_pss_kb' => round($officialPss),
        'cow_pss_kb' => round($cowPss),
        'pss_savings_percent' => round($officialPss > 0 ? (($officialPss - $cowPss) / $officialPss) * 100 : 0, 2),
        'official_uss_kb' => round($values['official']['uss_kb']),
        'cow_uss_kb' => round($values['cow']['uss_kb']),
        'uss_savings_percent' => round($values['official']['uss_kb'] > 0
            ? (($values['official']['uss_kb'] - $values['cow']['uss_kb']) / $values['official']['uss_kb']) * 100
            : 0, 2),
        'official_rss_kb' => round($values['official']['rss_kb']),
        'cow_rss_kb' => round($values['cow']['rss_kb']),
    );
}
usort($summary, function ($left, $right) {
    return array($left['scenario'], $left['concurrency']) <=> array($right['scenario'], $right['concurrency']);
});

$summaryHandle = fopen($summaryCsvPath, 'w');
if (!$summary) {
    fwrite(STDERR, "No comparable benchmark rows were found.\n");
    exit(1);
}
fputcsv($summaryHandle, array_keys($summary[0]), ',', '"', '');
foreach ($summary as $row) {
    fputcsv($summaryHandle, $row, ',', '"', '');
}
fclose($summaryHandle);

$metadata = array(
    'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'package_revision' => getenv('BENCHMARK_PACKAGE_REVISION') ?: 'unknown',
    'php_version' => PHP_VERSION,
    'laravel_version' => installedVersion('laravel/framework'),
    'package_version' => installedVersion('facum/laravel-efficient-queues'),
    'fixture_mb' => (int) getenv('BENCHMARK_FIXTURE_MB'),
    'write_mb_per_job' => (int) getenv('BENCHMARK_WRITE_MB'),
    'queue_count' => (int) getenv('BENCHMARK_QUEUE_COUNT'),
    'runs' => (int) getenv('BENCHMARK_RUNS'),
    'warmup_seconds' => (int) getenv('BENCHMARK_WARMUP_SECONDS'),
    'sample_seconds' => (int) getenv('BENCHMARK_SAMPLE_SECONDS'),
    'metric' => 'aggregate proportional set size from /proc/PID/smaps_rollup',
);
file_put_contents($summaryJsonPath, json_encode(array('metadata' => $metadata, 'results' => $summary), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$markdown = array(
    '# Benchmark report',
    '',
    'The primary metric is aggregate proportional set size (PSS). Values are medians of per-run steady-state medians.',
    '',
    '| Scenario | Concurrency | Official PSS | COW PSS | PSS saved | Official USS | COW USS |',
    '| --- | ---: | ---: | ---: | ---: | ---: | ---: |',
);
foreach ($summary as $row) {
    $markdown[] = sprintf(
        '| %s | %d | %s | %s | %.2f%% | %s | %s |',
        $row['scenario'],
        $row['concurrency'],
        formatMemory($row['official_pss_kb']),
        formatMemory($row['cow_pss_kb']),
        $row['pss_savings_percent'],
        formatMemory($row['official_uss_kb']),
        formatMemory($row['cow_uss_kb'])
    );
}
$markdown[] = '';
$markdown[] = 'Generated from `raw.csv`; see `summary.json` for the environment and workload parameters.';
file_put_contents($reportPath, implode("\n", $markdown) . "\n");

$minimum = (float) getenv('BENCHMARK_ASSERT_MINIMUM_SAVINGS');
$assertedScenario = getenv('BENCHMARK_ASSERT_SCENARIO') ?: 'read';
$assertedConcurrency = array_filter(array_map('intval', explode(',', getenv('BENCHMARK_ASSERT_CONCURRENCY') ?: '')));
foreach ($summary as $row) {
    if ($minimum > 0 && $row['scenario'] === $assertedScenario && in_array($row['concurrency'], $assertedConcurrency, true) &&
        $row['pss_savings_percent'] < $minimum) {
        fwrite(STDERR, sprintf(
            "COW PSS savings were %.2f%% for %s at concurrency %d; expected at least %.2f%%.\n",
            $row['pss_savings_percent'],
            $row['scenario'],
            $row['concurrency'],
            $minimum
        ));
        exit(1);
    }
}

function median(array $values)
{
    sort($values, SORT_NUMERIC);
    $count = count($values);
    $middle = (int) floor($count / 2);
    return $count % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

function installedVersion($package)
{
    if (class_exists('Composer\\InstalledVersions') && Composer\InstalledVersions::isInstalled($package)) {
        return Composer\InstalledVersions::getPrettyVersion($package);
    }
    return 'unknown';
}

function formatMemory($kilobytes)
{
    return number_format($kilobytes / 1024, 1) . ' MiB';
}
