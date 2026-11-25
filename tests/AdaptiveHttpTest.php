<?php
// Linux integration: real HTTP, forked APCu workers, two instance IPs. Only discovery is a fixture.
namespace teamones\etcd {
    class Discovery {
        public static function instance() { return new self(); }
        public function getServerConfigByName($name) { return ['server_hosts' => $GLOBALS['hosts']]; }
    }
}
namespace teamones\driver {
    function config($key, $default = []) { return ['discovery' => ['circuit_breaker' => ['mode' => 'adaptive']]]; }
}
namespace {
    use teamones\breaker\DownstreamUnavailable;
    use teamones\driver\Curl;

    if (PHP_SAPI === 'cli-server') {
        $dir = getenv('ADAPTIVE_FIXTURE_DIR');
        if (!$dir) { http_response_code(404); return; }
        file_put_contents("$dir/hits", "1\n", FILE_APPEND | LOCK_EX);
        clearstatcache();
        http_response_code(is_file("$dir/ok") ? 200 : 503);
        echo '{"ok":true}'; return;
    }
    require getenv('TEST_VENDOR_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
    foreach (['breaker/InstanceAdmissionAdapter', 'breaker/AdaptiveCircuit', 'breaker/DownstreamUnavailable', 'driver/Curl'] as $src) {
        require dirname(__DIR__) . '/src/' . $src . '.php';
    }
    function check($value, $msg) { if (!$value) { throw new \RuntimeException($msg); } }
    function requestTo(array $hosts): int {
        $GLOBALS['hosts'] = $hosts;
        try {
            $res = (new Curl())->setServerHost('orders')->setMethod('POST')->setRoute('work')->request();
            check($res === ['ok' => true], 'bad HTTP body'); return 200;
        } catch (DownstreamUnavailable $e) { return $e->getCode(); }
    }
    if (($argv[1] ?? '') === 'independent-master') {
        check(requestTo([$argv[2]]) === -4000000, 'independent master should reach origin'); exit(0);
    }
    function workers(int $n, callable $job): void {
        $pids = [];
        for ($i = 0; $i < $n; ++$i) {
            $pid = pcntl_fork(); check($pid >= 0, 'fork failed');
            if (!$pid) {
                try { $job(); exit(0); }
                catch (\Throwable $e) { fwrite(STDERR, $e . "\n"); exit(1); }
            }
            $pids[] = $pid;
        }
        $ok = true;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $s); $ok = $ok && pcntl_wifexited($s) && pcntl_wexitstatus($s) === 0;
        }
        check($ok, 'worker assertion failed');
    }
    $dir = sys_get_temp_dir() . '/adaptive-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700); $procs = []; $addrs = [];
    try {
        foreach (['127.0.0.7', '127.0.0.8'] as $idx => $ip) {
            $d = "$dir/$idx"; mkdir($d); touch("$d/hits");
            if ($idx) { touch("$d/ok"); }
            $socket = stream_socket_server("tcp://$ip:0"); $addr = stream_socket_get_name($socket, false); fclose($socket);
            $procs[] = proc_open([PHP_BINARY, '-S', $addr, __FILE__], [1=>['file', "$d/log", 'a'], 2=>['file', "$d/log", 'a']], $pipes, $d, ['ADAPTIVE_FIXTURE_DIR' => $d]);
            for ($i = 0; $i < 100; ++$i) {
                if ($s = @stream_socket_client("tcp://$addr", $errno, $err, .1)) { fclose($s); break; }
                usleep(20000);
            }
            check($s, "fixture $idx did not listen"); $addrs[] = $addr;
        }
        [$bad, $good] = $addrs;
        $hits = fn($i) => count(file("$dir/$i/hits"));
        workers(2, function () use ($bad) {
            for ($i = 0; $i < 3; ++$i) { check(requestTo([$bad]) === -4000000, 'expected real 503'); }
        });
        workers(1, function () use ($bad, $good) {
            check(requestTo([$bad]) === -500500, 'sibling did not inherit shared open state');
            for ($i = 0; $i < 12; ++$i) { check(requestTo([$bad, $good]) === 200, 'healthy peer not selected'); }
        });
        check($hits(0) === 6 && $hits(1) === 12, 'open origin received traffic or POST was replayed');
        $separate = proc_open([PHP_BINARY, __FILE__, 'independent-master', $bad], [], $pipes);
        check(proc_close($separate) === 0 && $hits(0) === 7, 'independent APCu segment');
        usleep(1100000);
        workers(6, function () use ($bad) { check(in_array(requestTo([$bad]), [-500500, -4000000], true), 'failure probe'); });
        check($hits(0) === 8, 'expected exactly one real failed half-open probe');
        touch("$dir/0/ok");
        usleep(1100000);
        workers(6, function () use ($bad) { check(in_array(requestTo([$bad]), [-500500, 200], true), 'recovery probe'); });
        check($hits(0) === 9, 'expected exactly one real successful first probe');
        usleep(1100000);
        check(requestTo([$bad]) === 200, 'second successful probe');
        workers(4, function () use ($bad) {
            for ($i = 0; $i < 5; ++$i) { check(requestTo([$bad]) === 200, 'full admission did not resume'); }
        });
        check($hits(0) === 30, '20 post-recovery requests must reach restored instance');
        echo "AdaptiveHttpTest OK: 6 shared failures, 12 healthy failovers, separate master isolated, 1/6 failed probe, 1/6 first recovery probe, second probe + 20/20 admitted\n";
    } finally {
        foreach ($procs as $proc) { proc_terminate($proc); proc_close($proc); }
        foreach (glob("$dir/*") as $d) { foreach (glob("$d/*") as $f) { unlink($f); } rmdir($d); } rmdir($dir);
    }
}
