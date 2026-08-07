<?php

namespace FacuM\EfficientQueues\Memory;

class ProcessGroupMemorySampler
{
    private $reader;

    public function __construct(ProcessMemoryReader $reader)
    {
        $this->reader = $reader;
    }

    public function sample(array $processes)
    {
        $members = array();
        $totals = array('rss_kb' => 0, 'pss_kb' => 0, 'uss_kb' => 0, 'private_dirty_kb' => 0);
        $precise = true;

        foreach ($processes as $role => $pid) {
            if (is_array($pid)) {
                foreach ($pid as $key => $childPid) {
                    $this->append($members, $totals, $precise, $role . ':' . $key, $childPid);
                }
            } elseif ($pid) {
                $this->append($members, $totals, $precise, $role, $pid);
            }
        }

        return array(
            'precise' => $precise,
            'members' => $members,
            'totals' => $totals,
        );
    }

    private function append(array &$members, array &$totals, &$precise, $role, $pid)
    {
        $memory = $this->reader->read($pid);
        $members[] = array('role' => $role, 'pid' => (int) $pid, 'memory' => $memory);
        $precise = $precise && $memory['precise'];

        foreach ($totals as $field => $value) {
            if ($memory[$field] !== null) {
                $totals[$field] += (int) $memory[$field];
            }
        }
    }
}
