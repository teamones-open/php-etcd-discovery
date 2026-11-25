<?php

namespace teamones\breaker;

/** Client-side probabilistic shedding, based on go-zero v1.11.0 core/breaker/googlebreaker.go. */
final class GoogleSreCircuit implements InstanceAdmissionAdapter
{
    private const BUCKETS = 40;
    private const BUCKET_MS = 250;
    private const BUCKET_TTL = 12; // strictly longer than the 10 s window

    private function __construct(private string $key) {}

    private static function nowMs(): int { return intdiv(hrtime(true), 1_000_000); }

    public static function admit(string $service, string $endpoint, int $timeoutMs): ?self
    {
        if (PHP_INT_SIZE < 8 || !function_exists('apcu_enabled') || !apcu_enabled()) {
            throw new \LogicException('google_sre instance breaker requires 64-bit PHP and APCu enabled for CLI');
        }
        $ticket = new self('teamones:cb:gz1:' . hash('sha256', $service . "\0" . $endpoint) . ':');
        $now = self::nowMs();
        $ratio = $ticket->dropRatio(intdiv($now, self::BUCKET_MS));
        if ($ratio <= 0) { return $ticket; }
        $passKey = $ticket->key . 'last';
        $last = apcu_fetch($passKey, $found);
        if (!$found) {
            // Start the fallback clock on first overload, even if the first draw rejects.
            apcu_add($passKey, $now, 86400);
            $last = apcu_fetch($passKey, $found);
            if (!$found) { throw new \RuntimeException('Cannot allocate APCu admission state'); }
        }
        if ($last > 0 && $now - $last > 1000 && apcu_cas($passKey, $last, $now)) { return $ticket; }
        if (random_int(0, 999_999_999) < $ratio * 1_000_000_000) {
            $ticket->increment('d', intdiv($now, self::BUCKET_MS));
            return null;
        }
        // A racing newer admission must never have its timestamp moved backwards.
        while ($now > $last && !apcu_cas($passKey, $last, $now)) {
            $last = apcu_fetch($passKey, $found);
            if (!$found) { break; }
        }
        return $ticket;
    }

    public function record(?bool $ok): void
    {
        if ($ok !== null) { $this->increment($ok ? 's' : 'f', intdiv(self::nowMs(), self::BUCKET_MS)); }
    }

    private function increment(string $event, int $tick): void
    {
        apcu_inc($this->key . $tick . $event, 1, $ok, self::BUCKET_TTL);
        if (!$ok) { throw new \RuntimeException('Cannot increment APCu admission bucket'); }
    }

    private function dropRatio(int $tick): float
    {
        $keys = [];
        for ($t = $tick - self::BUCKETS + 1; $t <= $tick; ++$t) {
            foreach (['s', 'f', 'd'] as $event) { $keys[] = $this->key . $t . $event; }
        }
        $snapshot = apcu_fetch($keys);
        $accepts = $total = $failing = $working = 0;
        for ($i = 0; $i < count($keys); $i += 3) {
            $success = $snapshot[$keys[$i]] ?? 0;
            $failure = $snapshot[$keys[$i + 1]] ?? 0;
            $drop = $snapshot[$keys[$i + 2]] ?? 0;
            $accepts += $success;
            $total += $success + $failure + $drop;
            if ($failure) { $working = 0; } elseif ($success) { ++$working; }
            if ($success) { $failing = 0; } elseif ($failure) { ++$failing; }
        }
        $k = max(1.1, 1.5 - (1.5 - 1.1) * $failing / self::BUCKETS);
        return max(0.0, ($total - 5 - $k * $accepts) / ($total + 1)) * (1 - $working / self::BUCKETS);
    }
}
