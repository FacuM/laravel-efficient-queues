<?php

namespace FacuM\EfficientQueues\Memory;

class ProcessMemoryReader
{
    public function read($pid)
    {
        $pid = (int) $pid;
        if ($pid <= 0) {
            return $this->emptyResult('invalid');
        }

        $rollup = '/proc/' . $pid . '/smaps_rollup';
        if (is_readable($rollup)) {
            return $this->readSmapsRollup($rollup);
        }

        $status = '/proc/' . $pid . '/status';
        if (is_readable($status)) {
            return $this->readProcStatus($status);
        }

        return $this->readPortableRss($pid);
    }

    private function readSmapsRollup($path)
    {
        $fields = $this->parseKilobyteFile($path);
        $private = $this->value($fields, 'Private_Clean') +
            $this->value($fields, 'Private_Dirty') +
            $this->value($fields, 'Private_Hugetlb');

        return array(
            'source' => 'smaps_rollup',
            'precise' => true,
            'rss_kb' => $this->value($fields, 'Rss'),
            'pss_kb' => $this->value($fields, 'Pss'),
            'uss_kb' => $private,
            'private_clean_kb' => $this->value($fields, 'Private_Clean'),
            'private_dirty_kb' => $this->value($fields, 'Private_Dirty'),
            'shared_clean_kb' => $this->value($fields, 'Shared_Clean'),
            'shared_dirty_kb' => $this->value($fields, 'Shared_Dirty'),
        );
    }

    private function readProcStatus($path)
    {
        $fields = $this->parseKilobyteFile($path);

        return array(
            'source' => 'proc_status',
            'precise' => false,
            'rss_kb' => $this->value($fields, 'VmRSS'),
            'pss_kb' => null,
            'uss_kb' => null,
            'private_clean_kb' => null,
            'private_dirty_kb' => null,
            'shared_clean_kb' => null,
            'shared_dirty_kb' => null,
        );
    }

    private function readPortableRss($pid)
    {
        $output = array();
        $status = 1;
        @exec('ps -o rss= -p ' . (int) $pid, $output, $status);
        if ($status === 0 && isset($output[0])) {
            $result = $this->emptyResult('ps');
            $result['rss_kb'] = (int) trim($output[0]);
            return $result;
        }

        return $this->emptyResult('unavailable');
    }

    private function parseKilobyteFile($path)
    {
        $fields = array();
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return $fields;
        }

        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z_]+):\s+([0-9]+)\s+kB$/', $line, $matches)) {
                $fields[$matches[1]] = (int) $matches[2];
            }
        }

        return $fields;
    }

    private function value(array $fields, $name)
    {
        return isset($fields[$name]) ? (int) $fields[$name] : 0;
    }

    private function emptyResult($source)
    {
        return array(
            'source' => $source,
            'precise' => false,
            'rss_kb' => null,
            'pss_kb' => null,
            'uss_kb' => null,
            'private_clean_kb' => null,
            'private_dirty_kb' => null,
            'shared_clean_kb' => null,
            'shared_dirty_kb' => null,
        );
    }
}
