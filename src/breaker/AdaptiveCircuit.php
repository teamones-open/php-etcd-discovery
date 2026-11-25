<?php

namespace teamones\breaker;

/** One APCu state per service + endpoint. Each admitted request owns its own ticket. */
final class AdaptiveCircuit implements InstanceAdmissionAdapter
{
    private const FAILURES = 6;
    private const COOLDOWN_MS = 1000;
    private const KEY_TTL = 86400;

    private function __construct(private string $key, private int $ticket) {}

    private static function now(): int
    {
        return intdiv(hrtime(true), 1000000);
    }

    /** Closed: -(generation * 8 + failures). Open: deadline_ms * 4 + phase.
     * Open phases 0/1 await a probe; 2/3 are its leases, with 0/1 prior successes.
     * Lease expiry also recovers from an exited worker; no HTTP request is replayed.
     */
    public static function admit(string $service, string $endpoint, int $timeoutMs): ?self
    {
        if (PHP_INT_SIZE < 8 || !function_exists('apcu_enabled') || !apcu_enabled()) {
            throw new \LogicException('Adaptive instance breaker requires 64-bit PHP and APCu enabled for CLI');
        }
        $key = 'teamones:cb:v2:' . hash('sha256', $service . "\0" . $endpoint);
        $state = apcu_fetch($key, $found);
        if (!$found) {
            apcu_add($key, -self::now() * 8, self::KEY_TTL);
            $state = apcu_fetch($key, $found);
            if (!$found) { throw new \RuntimeException('Cannot allocate APCu circuit state'); }
        }
        if ($state <= 0) { return new self($key, $state); }

        $now = self::now();
        if ($now < intdiv($state, 4)) { return null; }
        $phase = $state % 4;
        // An abandoned probe is not a successful probe. A lease outlives its HTTP timeout.
        $lease = ($now + $timeoutMs + self::COOLDOWN_MS) * 4 + 2 + (int)($phase === 1);
        return apcu_cas($key, $state, $lease) ? new self($key, $lease) : null;
    }

    /** true = valid 2xx, false = system/transport failure, null = inconclusive business response. */
    public function record(?bool $ok): void
    {
        $now = self::now();
        $open = ($now + self::COOLDOWN_MS) * 4;
        if ($this->ticket > 0) {
            $next = $ok === true ? (($this->ticket % 4 === 3) ? -$now * 8 : $open + 1) : $open;
            apcu_cas($this->key, $this->ticket, $next);
            return;
        }
        if ($ok === null) { return; }
        $generation = intdiv(-$this->ticket, 8);
        do {
            $state = apcu_fetch($this->key, $found);
            if (!$found || $state > 0 || intdiv(-$state, 8) !== $generation) { return; }
            $n = $ok ? 0 : (-$state % 8) + 1;
            $next = $n >= self::FAILURES ? $open : -($generation * 8 + $n);
        } while ($next !== $state && !apcu_cas($this->key, $state, $next));
    }
}
