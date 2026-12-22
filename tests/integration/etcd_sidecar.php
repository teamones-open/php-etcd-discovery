<?php
// Only use through build/check-etcd-sidecar.sh, never against an application cluster.
namespace teamones\process;

use RuntimeException;

if (getenv('SIDECAR_FIXTURE') !== 'isolated' || !is_file('/.dockerenv')) {
    throw new RuntimeException('Requires an isolated Docker fixture');
}
// PHP must be PID 1 to reap the process orphaned by the supervisor's launch shell.
if (getmypid() !== 1) {
    throw new RuntimeException('PHP must be the fixture container entrypoint');
}
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
    throw new RuntimeException('Sidecar fixture timed out after 75 seconds');
});
pcntl_alarm(75);
require '/app/vendor/autoload.php';

function config($key, $default = [])
{
    return $key === 'etcd' ? ['discovery' => ['cache' => '/tmp/sidecar-test']] : $default;
}

function check($ok, string $msg): void
{
    if (!$ok) {
        throw new RuntimeException($msg);
    }
}

function readBytes($fd, int $length): string
{
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread($fd, $length - strlen($data));
        check($chunk !== false && $chunk !== '', 'WebSocket closed or timed out');
        $data .= $chunk;
    }
    return $data;
}

function receive($fd): string
{
    $header = readBytes($fd, 2);
    check(ord($header[0]) === 129 && ord($header[1]) < 128, 'Expected an unmasked text frame');
    $len = ord($header[1]);
    check($len !== 127, 'Unexpected large frame');
    return readBytes($fd, $len === 126 ? unpack('n', readBytes($fd, 2))[1] : $len);
}

function sendText($fd, string $text): void
{
    $len = strlen($text);
    $mask = random_bytes(4);
    $frame = chr(129) . ($len < 126 ? chr(128 + $len) : chr(254) . pack('n', $len)) . $mask;
    for ($i = 0; $i < $len; $i++) {
        $frame .= $text[$i] ^ $mask[$i % 4];
    }
    check(fwrite($fd, $frame) === strlen($frame), 'Short write');
}

function heartbeat($ws): void
{
    sendText($ws, 'PING');
    check(receive($ws) === 'PONG', 'Heartbeat failed');
}

function connectSidecar()
{
    $end = microtime(true) + 3;
    do {
        $fd = @stream_socket_client('tcp://127.0.0.1:8083', $errno, $error, 0.2);
        if ($fd) {
            break;
        }
        usleep(20000);
    } while (microtime(true) < $end);
    check($fd !== false, 'No listener on 8083');
    stream_set_timeout($fd, 7);
    $key = base64_encode(random_bytes(16));
    fwrite($fd, "GET / HTTP/1.1\r\nHost: 127.0.0.1:8083\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n\r\n");
    check(str_contains((string) fgets($fd), '101'), 'Upgrade failed');
    while (($line = fgets($fd)) !== false && trim($line) !== '') {
        // Consume upgrade headers before reading frames.
    }
    check(receive($fd) === 'PONG', 'No greeting');
    heartbeat($fd);
    return $fd;
}

function requestBody(string $endpoint, string $uuid = '', int $port = 0): string
{
    return json_encode([
        'method' => $uuid === '' ? 'discovery' : 'register', 'etcd_host' => $endpoint,
        'param' => json_encode(['name' => '127.0.0.1', 'uuid' => $uuid, 'port' => (string) $port]),
    ]);
}

function callSidecar($ws, string $endpoint, string $uuid = '', int $port = 0): array
{
    sendText($ws, requestBody($endpoint, $uuid, $port));
    $r = json_decode(receive($ws), true, 32, JSON_THROW_ON_ERROR);
    check($r['code'] === 200, 'Request failed: ' . $r['msg']);
    if ($uuid !== '') {
        check($r['data']['server_id'] === "discovery/127.0.0.1/$uuid", 'Wrong registration key');
    }
    return $r['data'];
}

function api(int $port, string $path, array $payload): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 3, 'header' => 'Content-Type: application/json',
        'content' => json_encode($payload),
    ]]);
    $result = json_decode(file_get_contents("http://127.0.0.1:$port/v3/$path", false, $ctx), true);
    check(isset($result['header']['revision']), 'Missing etcd response');
    return $result;
}

function node(string $id, int $cluster = 2379): array
{
    $r = api($cluster, 'kv/range', ['key' => base64_encode("discovery/127.0.0.1/$id")]);
    $kv = $r['kvs'][0] ?? null;
    return $kv ? [json_decode(base64_decode($kv['value']), true)['server_host'], $kv['lease']] : ['', null];
}

function stopManaged(bool $restart, string $key): void
{
    $pid = (int) EtcdGoServer::instance()->get('php_etcd_client_pid');
    $start = hrtime(true);
    check($pid > 1 && ($restart ? EtcdGoServer::restart() : EtcdGoServer::kill()), 'Supervisor failed');
    $ms = round((hrtime(true) - $start) / 1e6);
    check(pcntl_waitpid($pid, $status, WNOHANG) === $pid && pcntl_wifexited($status)
        && pcntl_wexitstatus($status) === 0, 'Child failed or was killed');
    check(node($key)[0] === '', 'Registration survived shutdown');
    echo ($restart ? 'restart' : 'shutdown') . " exit=0 elapsed_ms=$ms deleted=yes\n";
}

$package = '/app/vendor/teamones/etcd-discovery';
check((new \ReflectionClass(EtcdGoServer::class))->getFileName() === "$package/src/process/EtcdGoServer.php", 'Unexpected supervisor');
check(is_executable("$package/bin/php_etcd_client"), 'Missing executable');
echo 'sha256=' . hash_file('sha256', "$package/bin/php_etcd_client") . "\n";
check(EtcdGoServer::exec(), 'Start failed');
$ws = connectSidecar();
$host = '127.0.0.1:2379';
check(callSidecar($ws, $host)['server_host'] === '', 'Empty service was not empty');
sendText($ws, requestBody('127.0.0.1:1'));
$failed = json_decode(receive($ws), true);
check($failed['code'] === -4000000 && $failed['data']['server_host'] === '', 'Cold failure returned success');
echo "empty=200 unavailable=-4000000\n";
$idle = connectSidecar();
callSidecar($idle, '127.0.0.1:2381', 'idle', 8299);
$idleStart = microtime(true);
foreach ([$host, "http://$host/"] as $i => $endpoint) {
    $old = connectSidecar();
    $key = "takeover$i";
    callSidecar($old, $host, $key, 8261);
    $lease = node($key)[1];
    callSidecar($ws, $endpoint, $key, 8262);
    $ttl = api(2379, 'lease/timetolive', ['ID' => $lease])['TTL'] ?? 0;
    check($ttl <= 0 && node($key)[0] === '127.0.0.1:8262', 'Old owner still active');
    sleep(6);
    fclose($old);
    usleep(500000);
    check(node($key)[0] === '127.0.0.1:8262', 'Old connection removed replacement');
    check(callSidecar($ws, $host)['server_host'] === '127.0.0.1:8262', 'Watch did not update');
    echo "takeover=$endpoint old_ttl=$ttl after_close=8262\n";
}
callSidecar($ws, $host, 'dual', 8211);
callSidecar($ws, '127.0.0.1:2381', 'dual', 8212);
usleep(500000);
check(node('dual')[0] === '127.0.0.1:8211' && node('dual', 2381)[0] === '127.0.0.1:8212', 'Clusters collided');
check(node('takeover0')[0] === '127.0.0.1:8262', 'Lease not renewed');
echo "dual=8211,8212 renewal=ok\n";
// A different process takes over before the first lease's keepalive fails.
callSidecar($ws, $host, 'foreign', 8241);
$previous = node('foreign')[1];
$replacement = api(2379, 'lease/grant', ['TTL' => 60])['ID'];
$foreignKey = 'discovery/127.0.0.1/foreign';
api(2379, 'kv/put', [
    'key' => base64_encode($foreignKey), 'lease' => $replacement,
    'value' => base64_encode(json_encode([
        'server_name' => '127.0.0.1', 'server_id' => $foreignKey, 'server_host' => '127.0.0.1:8242',
    ])),
]);
api(2379, 'lease/revoke', ['ID' => $previous]);
api(2379, 'lease/revoke', ['ID' => node('dual')[1]]);
for ($n = 0; $n < 100 && node('dual')[0] === ''; $n++) {
    usleep(100000);
}
check(node('dual')[0] === '127.0.0.1:8211', 'Missing automatic re-registration');
echo "re-register=ok\n";
$blocked = connectSidecar();
callSidecar($blocked, $host, 'blocked', 8222);
$listener = stream_socket_server('tcp://127.0.0.1:0');
sendText($blocked, requestBody(stream_socket_get_name($listener, false)));
$peer = stream_socket_accept($listener, 3);
check($peer !== false, 'No pending request');
fclose($blocked);
usleep(800000);
check(node('blocked')[0] === '', 'Disconnect did not cancel pending request');
fclose($peer);
fclose($listener);
echo "blocked_disconnect=deleted_by_800ms\n";
while (microtime(true) - $idleStart < 32) {
    heartbeat($ws);
    sleep(2);
}
check(node('idle', 2381)[0] === '' && node('dual', 2381)[0] !== '', 'Idle cleanup or active renewal failed');
echo "idle=deleted active=retained\n";
check(node('foreign') === ['127.0.0.1:8242', $replacement], 'Recovery stole a replacement lease');
fclose($idle);
stopManaged(true, 'dual');
check(node('foreign') === ['127.0.0.1:8242', $replacement], 'Shutdown revoked foreign lease');
echo "foreign=8242 lease=preserved\n";
check(node('dual', 2381)[0] === '', 'Other cluster survived restart');
fclose($ws);
$ws = connectSidecar();
callSidecar($ws, $host, 'stop', 8231);
stopManaged(false, 'stop');
fclose($ws);
