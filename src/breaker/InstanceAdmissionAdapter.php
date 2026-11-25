<?php

namespace teamones\breaker;

/** An admitted request owns the returned ticket. A null ticket means try the next candidate. */
interface InstanceAdmissionAdapter
{
    public static function admit(string $service, string $endpoint, int $timeoutMs): ?self;

    /** true: valid success; false: downstream failure; null: inconclusive business response. */
    public function record(?bool $ok): void;
}
