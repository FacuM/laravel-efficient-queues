<?php

namespace FacuM\EfficientQueues\Contracts;

use DateTimeInterface;

interface TelemetryStore
{
    /**
     * Persist normalized process and job events.
     *
     * @param  array  $events
     * @return void
     */
    public function persist(array $events);

    /**
     * Return the read-only dashboard snapshot.
     *
     * @param  int  $recentLimit
     * @return array
     */
    public function snapshot($recentLimit = 100);

    /**
     * Remove records older than the given boundary.
     *
     * @param  \DateTimeInterface  $before
     * @return int
     */
    public function prune(DateTimeInterface $before);
}
