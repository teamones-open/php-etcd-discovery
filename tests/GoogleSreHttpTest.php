<?php
// Linux CLI integration test: php -d apc.enable_cli=1 tests/GoogleSreHttpTest.php
namespace teamones\etcd {
    final class Discovery
    {
        public static function instance(): self { return new self(); }

        public function getServerConfigByName($name): array
        {
            return ['server_hosts' => $GLOBALS['candidates']];
        }
    }
}

namespace teamones\driver {
    function config($key, $default = [])
    {
        return $key === 'etcd' ? ['discovery' => [
            'circuit_breaker' => ['mode' => 'adaptive', 'adapter' => 'google_sre'],
            'request_timeout' => 2000,
        ]] : $default;
    }
}

namespace {
    use Composer\Autoload\ClassLoader;
    use teamones\breaker\DownstreamUnavailable;
    use teamones\driver\Curl;

    function check(bool $ok, string $message): void
    {
        if (!$ok) { throw new RuntimeException($message); }
    }

    // The only fakes are service discovery, its configuration, and the two origins.
    // Log BEFORE responding, including malformed requests: nothing may disappear from the audit.
    if (PHP_SAPI === 'cli-server') {
        $dir = getenv('GOOGLE_SRE_ORIGIN');
        $id = json_decode(file_get_contents('php://input'), true)['id'] ?? '';
        $mode = trim(file_get_contents("$dir/mode"));
        $status = ($mode === 'bad' || ($mode === 'mild' && in_array($id, ['mild-8', 'mild-24'], true)))
            ? 503 : 200;
        $entry = [$id, $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $status];
        file_put_contents("$dir/hits", json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['id' => $id]);
        return;
    }

    require getenv('TEST_VENDOR_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
    // A dedicated, prepended PSR-4 loader takes precedence even over vendor's optimized classmap.
    $local = new ClassLoader();
    $local->addPsr4('teamones\\', dirname(__DIR__) . '/src');
    $local->register(true);
    check(realpath((new ReflectionClass(Curl::class))->getFileName()) === realpath(__DIR__ . '/../src/driver/Curl.php'),
        'Curl must come from the checkout');
    check(PHP_OS_FAMILY === 'Linux' && extension_loaded('curl') && function_exists('pcntl_fork')
        && function_exists('apcu_enabled') && apcu_enabled(), 'requires Linux CLI with curl, pcntl and enabled APCu');

    function startOrigin(string $dir, array &$servers): string
    {
        mkdir($dir, 0700);
        touch("$dir/hits");
        file_put_contents("$dir/mode", 'bad');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $addr = stream_socket_get_name($socket, false);
        fclose($socket);
        $log = ['file', "$dir/server.log", 'a'];
        $proc = proc_open([PHP_BINARY, '-S', $addr, __FILE__], [1 => $log, 2 => $log], $pipes, $dir,
            ['GOOGLE_SRE_ORIGIN' => $dir]);
        check(is_resource($proc), "cannot launch origin at $addr");
        $servers[] = $proc;
        for ($i = 0; $i < 100; ++$i) {
            if ($s = @stream_socket_client("tcp://$addr", $errno, $error, .05)) {
                fclose($s);
                return $addr;
            }
            usleep(20000);
        }
        throw new RuntimeException("origin failed to start: " . file_get_contents("$dir/server.log"));
    }

    /** One logical invocation, no harness retries. Each reports exactly one of 200 / 503 / 0 (local denial). */
    function post(array $candidates, string $id): int
    {
        $GLOBALS['candidates'] = $candidates;
        try {
            $body = (new Curl())->setServerHost('orders')->setMethod('POST')->setRoute('work')
                ->setBody(['id' => $id])->request();
            check($body === ['id' => $id], "unexpected success response for $id");
            return 200;
        } catch (DownstreamUnavailable $error) {
            return match ($error->getCode()) {
                -500500 => 0, -4000000 => 503, default => throw $error,
            };
        }
    }

    /** Parent does not issue requests. Each call starts a fresh sibling from the same APCu master. */
    function worker(string $dir, callable $run): array
    {
        $result = "$dir/worker.json";
        $pid = pcntl_fork();
        check($pid >= 0, 'fork failed');
        if ($pid === 0) {
            try {
                file_put_contents($result, json_encode($run(), JSON_THROW_ON_ERROR));
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, "$error\n");
                exit(1);
            }
        }
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0,
            "worker $pid failed");
        $rows = json_decode(file_get_contents($result), true, 512, JSON_THROW_ON_ERROR);
        unlink($result);
        return $rows;
    }

    // Pace the fault stream across time buckets. Do not substitute fake time or deterministic breaker randomness.
    function batch(array $hosts, string $phase, int $count, int $pauseUs = 0): array
    {
        $rows = [];
        for ($n = 0; $n < $count; ++$n) {
            $id = "$phase-$n";
            $rows[$id] = post($hosts, $id);
            if ($pauseUs && $n % 32 === 31) { usleep($pauseUs); }
        }
        return $rows;
    }

    /** Reconcile every attempt against BOTH independent server logs; duplicates fail even across ports. */
    function audit(string $dir, array $attempts, int $expected, array $destinations, array &$seen): array
    {
        check(count($attempts) === $expected, "expected $expected attempts, got " . count($attempts));
        $hits = [];
        foreach (['primary', 'peer'] as $origin) {
            foreach (file("$dir/$origin/hits", FILE_IGNORE_NEW_LINES) as $line) {
                [$id, $method, $route, $code] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (isset($seen[$id])) { continue; } // already reconciled in a completed phase
                check($method === 'POST' && $route === '/work', "unexpected request at $origin: $line");
                check(!isset($hits[$id]), "POST $id was replayed at $origin");
                check(in_array($origin, $destinations, true), "unexpected destination $origin for $id");
                check(isset($attempts[$id]) && $attempts[$id] === $code, "unmatched HTTP $code at $origin for $id");
                $hits[$id] = $code;
            }
        }
        foreach ($attempts as $id => $code) {
            check(!isset($seen[$id]) && ($hits[$id] ?? 0) === $code, "attempt/outbound mismatch for $id ($code)");
            $seen[$id] = true;
        }
        $counts = array_count_values($attempts) + [0 => 0, 200 => 0, 503 => 0];
        printf("%s: attempts=%d outbound=%d local_denials=%d HTTP_200=%d HTTP_503=%d\n",
            array_key_first($attempts), $expected, count($hits), $counts[0], $counts[200], $counts[503]);
        return $counts;
    }

    $dir = sys_get_temp_dir() . '/google-sre-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $servers = $seen = [];
    try {
        $primary = startOrigin("$dir/primary", $servers);
        $peer = startOrigin("$dir/peer", $servers);
        $phase = function ($hosts, $name, $n, $pause, $origins) use ($dir, &$seen) {
            $rows = worker($dir, fn() => batch($hosts, $name, $n, $pause));
            return audit($dir, $rows, $n, $origins, $seen);
        };
        // A cold POST with two failing candidates cannot be resent to the next instance after a real 503.
        check($phase([$primary, $peer], 'two-candidates', 1, 0, ['primary', 'peer'])[503] === 1, 'cold POST');
        file_put_contents("$dir/primary/mode", 'mild');
        file_put_contents("$dir/peer/mode", 'ok');
        $mild = $phase([$primary], 'mild', 48, 0, ['primary']);
        check($mild[503] === 2 && $mild[200] === 46, 'isolated 503s must not throttle normal operation');

        file_put_contents("$dir/primary/mode", 'bad');
        $load = $phase([$primary], 'load', 1024, 64000, ['primary']);
        check($load[503] > 0 && $load[0] >= 512, 'sustained 503s should cut real traffic by at least half');
        $first = [];
        for ($i = 0; $i < 16; ++$i) {
            $first += worker($dir, fn() => batch([$primary], "sibling-$i", 1));
        }
        check(audit($dir, $first, 16, ['primary'], $seen)[0] >= 8, 'fresh siblings did not inherit overload');
        $tail = $phase([$primary], 'still-bad', 768, 50000, ['primary']);
        check($tail[503] >= 3 && $tail[0] >= 384, 'overloaded instance must shed load but still admit some POSTs');
        check($phase([$peer], 'healthy-peer', 64, 0, ['peer'])[200] === 64, 'overloaded port harmed healthy port');

        file_put_contents("$dir/primary/mode", 'ok');
        // Exercise recovery with real traffic, not a cache reset. Require successive full-rate batches.
        $deadline = hrtime(true) + 30_000_000_000;
        $streak = 0;
        for ($i = 0; hrtime(true) < $deadline && $streak < 2; ++$i) {
            usleep(250000);
            $r = $phase([$primary], "recover-$i", 48, 0, ['primary']);
            check($r[503] === 0, 'restored origin must no longer return 503');
            $streak = $r[200] === 48 ? $streak + 1 : 0;
        }
        check($streak === 2, 'restored instance did not sustain full admission within 30s');
        check($phase([$primary], 'restored', 96, 0, ['primary'])[200] === 96, 'recovery was transient');
        // Count all log lines once more to catch late or cross-phase duplicate IDs ignored by incremental audits.
        $real = count(file("$dir/primary/hits")) + count(file("$dir/peer/hits"));
        $ids = [];
        foreach (['primary', 'peer'] as $origin) {
            foreach (file("$dir/$origin/hits") as $line) {
                $id = json_decode($line, true, 512, JSON_THROW_ON_ERROR)[0];
                check(isset($seen[$id]) && !isset($ids[$id]), "unexpected or repeated final POST: $id");
                $ids[$id] = true;
            }
        }
        printf("GoogleSreHttpTest OK: attempts=%d outbound=%d local_denials=%d duplicate_POSTs=0\n",
            count($seen), $real, count($seen) - $real);
    } finally {
        foreach ($servers as $proc) { proc_terminate($proc); proc_close($proc); }
        foreach (glob("$dir/*") as $path) {
            if (is_dir($path)) {
                foreach (glob("$path/*") as $file) { unlink($file); }
                rmdir($path);
            } else { unlink($path); }
        }
        rmdir($dir);
    }
}
