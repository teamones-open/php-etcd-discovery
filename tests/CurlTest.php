<?php

namespace teamones\breaker {
    // Deterministic monotonic clock for probe deadlines.
    function hrtime($asNumber) { return $GLOBALS['breaker_nanos']; }
    function random_int($min, $max) { ++$GLOBALS['draws']; return $GLOBALS['draw']; }

    class Breaker
    {
        public static $events = [];
        public static $available = true;

        public static function isAvailable($service)
        {
            return self::$available;
        }

        public static function failure($service)
        {
            self::$events[] = 'failure';
        }

        public static function success($service)
        {
            self::$events[] = 'success';
        }

        public static function reset()
        {
            self::$events = [];
            self::$available = true;
        }
    }
}

namespace teamones\etcd {
    class Discovery
    {
        public static function instance()
        {
            return new self();
        }

        public function getServerConfigByName($name)
        {
            if ($name === 'missing') { return []; }
            if ($name === 'duplicates') { return ['server_hosts' => array_fill(0, 3, '127.0.0.7:8080')]; }
            if ($name === 'legacy-only') { return ['server_host' => '10.96.1.2:8080']; }
            if ($name === 'invalid-candidates') { return ['server_hosts' => ['orders.svc:80', '10.0.1.7:80/path', '10.0.1.7:99999']]; }
            return ['server_host' => 'http://service.local', 'server_hosts' => ['127.0.0.7:8080']];
        }
    }
}

namespace teamones\http {
    class Client
    {
        protected $_host = '';
        protected $_route = '';
        protected $_method = '';
        protected $_headers = [];
        protected $_body;

        protected function generateUrl()
        {
            if ($this->_host === '') {
                throw new \RuntimeException('missing host');
            }
            return $this->_route === '' ? $this->_host : $this->_host . '/' . $this->_route;
        }

        public function setHost($host)
        {
            $this->_host = $host;
            return $this;
        }

        public function setRoute($route)
        {
            $this->_route = $route;
            return $this;
        }

        public function setMethod($method)
        {
            $this->_method = ucwords($method);
            return $this;
        }

        public function setHeader($headers)
        {
            $this->_headers = $this->_method === 'POST'
                ? array_merge($this->_headers, $headers)
                : $headers;
            return $this;
        }

        public function setBody($body)
        {
            $this->_body = $body;
            return $this;
        }
    }
}

namespace Yurun\Util {
    class HttpRequest
    {
    }
}

namespace Yurun\Util\YurunHttp\Http {
    class Response
    {
        protected $status;
        protected $body;
        protected $errno;
        protected $error;

        public function __construct($status, $body = '', $errno = 0, $error = '')
        {
            $this->status = $status;
            $this->body = $body;
            $this->errno = $errno;
            $this->error = $error;
        }

        public function httpCode()
        {
            return $this->status;
        }

        public function getBody()
        {
            return $this->body;
        }

        public function getErrno()
        {
            return $this->errno;
        }

        public function getError()
        {
            return $this->error;
        }
    }
}

namespace teamones\driver {
    function config($name, $default = [])
    {
        return $GLOBALS['curl_test_config'] ?? $default;
    }
}

namespace {
    use teamones\breaker\Breaker;
    use teamones\driver\Curl;
    use Yurun\Util\YurunHttp\Http\Response;

    require __DIR__ . '/../src/driver/Curl.php';
    require __DIR__ . '/../src/breaker/InstanceAdmissionAdapter.php';
    require __DIR__ . '/../src/breaker/AdaptiveCircuit.php';
    require __DIR__ . '/../src/breaker/GoogleSreCircuit.php';
    require __DIR__ . '/../src/breaker/DownstreamUnavailable.php';

    class FakeHttpRequest
    {
        public $response;
        public $timeouts;
        public $headersValue = [];

        public function __construct($response)
        {
            $this->response = $response;
        }

        public function timeout($request, $connect)
        {
            $this->timeouts = [$request, $connect];
            return $this;
        }

        public function headers($headers)
        {
            $this->headersValue = $headers;
            return $this;
        }

        protected function response()
        {
            if ($this->response instanceof \Throwable) {
                throw $this->response;
            }

            return $this->response;
        }

        public function post($url, $body, $format)
        {
            return $this->response();
        }

        public function get($url, $body)
        {
            return $this->response();
        }
    }

    class TestCurl extends Curl
    {
        public $responses = [];
        public $clients = [];

        public function queue($response)
        {
            $this->responses[] = $response;
        }

        protected function createHttpClient()
        {
            $client = new FakeHttpRequest(array_shift($this->responses));
            $this->clients[] = $client;
            return $client;
        }

        public function requestState()
        {
            return [
                'headers' => $this->_headers,
                'body' => $this->_body,
                'host' => $this->_host,
            ];
        }
    }

    function assertCurlSame($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(
                $message . '\nexpected=' . var_export($expected, true)
                . '\nactual=' . var_export($actual, true)
            );
        }
    }

    function assertCurlTrue($value, $message)
    {
        if (!$value) {
            throw new \RuntimeException($message);
        }
    }

    function invokeCurl(TestCurl $curl, $response, $method = 'GET', $headers = [], $route = 'resource')
    {
        $curl->queue($response);
        return $curl->setHost('http://service.local')
            ->setRoute($route)
            ->setMethod($method)
            ->setHeader($headers)
            ->setBody(['id' => 1])
            ->request();
    }

    function configureCurl(TestCurl $curl, $method = 'GET', $headers = [], $route = 'resource')
    {
        return $curl->setHost('http://service.local')
            ->setRoute($route)
            ->setMethod($method)
            ->setHeader($headers)
            ->setBody(['id' => 1]);
    }

    function assertTransientCurlStateCleared(TestCurl $curl, $message)
    {
        assertCurlSame([], $curl->requestState()['headers'], $message . ': headers');
        assertCurlSame(null, $curl->requestState()['body'], $message . ': body');
    }

    function expectCurlException($callback)
    {
        try {
            $callback();
        } catch (\RuntimeException $e) {
            return $e;
        }
        throw new \RuntimeException('Expected RuntimeException was not thrown');
    }

    $GLOBALS['curl_test_config'] = ['discovery' => []];
    $curl = new TestCurl();

    Breaker::reset();
    assertCurlSame(['ok' => true], invokeCurl($curl, new Response(201, '{"ok":true}')), '201 must succeed');
    assertCurlSame(['success'], Breaker::$events, '201 must close breaker failures');

    Breaker::reset();
    assertCurlSame([], invokeCurl($curl, new Response(204, '')), '204 empty body must return an empty array');
    assertCurlSame(['success'], Breaker::$events, '204 must succeed');

    Breaker::reset();
    $error = expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(0, '', 28, 'operation timed out'));
    });
    assertCurlSame(['failure'], Breaker::$events, 'status 0 must trip the breaker');
    assertCurlSame(\RuntimeException::class, get_class($error), 'legacy transport exception type must not change');
    assertCurlTrue(strpos($error->getMessage(), 'errno=28') !== false, 'network error must include errno');

    Breaker::reset();
    expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(200, '', 28, 'body timed out'));
    });
    assertCurlSame(['failure'], Breaker::$events, '200 with curl errno must be a transport failure');

    Breaker::reset();
    $error = expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(504, 'secret response body'));
    });
    assertCurlSame(['failure'], Breaker::$events, '504 must trip the breaker');
    assertCurlTrue(strpos($error->getMessage(), 'secret response body') === false, 'response body must not leak');

    Breaker::reset();
    expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(404, '{"message":"missing"}'));
    });
    assertCurlSame(['success'], Breaker::$events, '404 must not trip the breaker');

    Breaker::reset();
    expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(200, 'not-json'));
    });
    assertCurlSame(['success'], Breaker::$events, 'invalid JSON is not a transport failure');
    assertTransientCurlStateCleared($curl, 'invalid JSON must clear transient request state');

    Breaker::reset();
    $error = expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(200, '{"code":123,"msg":"business error"}'));
    });
    assertCurlSame(123, $error->getCode(), 'business error code must be preserved');
    assertCurlSame(['success'], Breaker::$events, 'business errors must not trip the breaker');

    Breaker::reset();
    assertCurlSame(true, invokeCurl($curl, new Response(200, 'true')), 'valid scalar JSON must be returned');

    Breaker::reset();
    invokeCurl($curl, new Response(200, '{}'), 'POST', ['Authorization' => 'Bearer secret']);
    invokeCurl($curl, new Response(200, '{}'), 'POST', ['X-Trace' => 'next']);
    $firstClient = $curl->clients[count($curl->clients) - 2];
    $secondClient = $curl->clients[count($curl->clients) - 1];
    assertCurlTrue(isset($firstClient->headersValue['Authorization']), 'first request must carry authorization');
    assertCurlTrue(!isset($secondClient->headersValue['Authorization']), 'headers must not leak to the next request');
    assertCurlTrue($firstClient !== $secondClient, 'each request must use a fresh HTTP client');

    $GLOBALS['curl_test_config'] = [
        'discovery' => [
            'request_timeout' => 'invalid',
            'connect_timeout' => [],
        ],
    ];
    invokeCurl($curl, new Response(200, '{}'));
    $lastClient = $curl->clients[count($curl->clients) - 1];
    assertCurlSame([30000, 500], $lastClient->timeouts, 'invalid timeouts must use defaults');

    $GLOBALS['curl_test_config'] = [
        'discovery' => [
            'request_timeout' => '100',
            'connect_timeout' => '999',
        ],
    ];
    invokeCurl($curl, new Response(200, '{}'));
    $lastClient = $curl->clients[count($curl->clients) - 1];
    assertCurlSame([100, 100], $lastClient->timeouts, 'connect timeout must not exceed total timeout');

    $GLOBALS['curl_test_config'] = 'invalid top-level config';
    invokeCurl($curl, new Response(200, '{}'));
    $lastClient = $curl->clients[count($curl->clients) - 1];
    assertCurlSame([30000, 500], $lastClient->timeouts, 'non-array config must use defaults');

    $GLOBALS['curl_test_config'] = ['discovery' => []];

    Breaker::reset();
    $error = expectCurlException(function () use ($curl) {
        invokeCurl($curl, new Response(500, ''), 'GET', [], 'resource?token=secret');
    });
    assertCurlTrue(strpos($error->getMessage(), 'token=secret') === false, 'query secrets must not be logged');

    Breaker::reset();
    expectCurlException(function () use ($curl) {
        invokeCurl($curl, null);
    });
    assertCurlSame(['failure'], Breaker::$events, 'non-response values must be transport failures');

    Breaker::reset();
    $sendException = new \InvalidArgumentException('invalid body type', 321);
    try {
        invokeCurl($curl, $sendException, 'POST', ['Authorization' => 'Bearer secret']);
        throw new \RuntimeException('Expected InvalidArgumentException was not thrown');
    } catch (\InvalidArgumentException $e) {
        assertCurlTrue($e === $sendException, 'HTTP client exceptions must be propagated unchanged');
    }
    assertCurlSame([], Breaker::$events, 'programming errors must not trip the breaker');
    assertTransientCurlStateCleared($curl, 'send exceptions must clear transient request state');

    Breaker::reset();
    Breaker::$available = false;
    configureCurl($curl, 'POST', ['Authorization' => 'Bearer secret']);
    $error = expectCurlException(function () use ($curl) {
        $curl->request();
    });
    assertCurlSame(\RuntimeException::class, get_class($error), 'legacy open-circuit exception type must not change');
    assertCurlSame([], Breaker::$events, 'an open breaker must not record another failure');
    assertTransientCurlStateCleared($curl, 'breaker rejection must clear transient request state');
    Breaker::$available = true;

    foreach ([408, 429] as $retryableStatus) {
        Breaker::reset();
        expectCurlException(function () use ($curl, $retryableStatus) {
            invokeCurl($curl, new Response($retryableStatus, ''));
        });
        assertCurlSame(
            ['failure'],
            Breaker::$events,
            "{$retryableStatus} must trip the breaker"
        );
    }

    Breaker::reset();
    invokeCurl($curl, new Response(200, '{}'), 'POST', ['Authorization' => 'Bearer once']);
    assertTransientCurlStateCleared($curl, 'successful requests must clear transient request state');
    assertCurlSame(
        'http://service.local',
        $curl->requestState()['host'],
        'host reuse must remain backward compatible'
    );

    $error = expectCurlException(fn() => $curl->setServerHost('missing'));
    assertCurlSame(\RuntimeException::class, get_class($error), 'legacy missing-service exception type must not change');
    assertCurlSame('http://service.local', $curl->requestState()['host'], 'legacy failed lookup must retain the previous host');

    $GLOBALS['curl_test_config'] = ['discovery' => ['circuit_breaker' => [
        'mode' => 'adaptive', 'unavailable_codes' => [-9001],
    ]]];
    $GLOBALS['breaker_nanos'] = 20_000_000_000;
    if (!function_exists('apcu_enabled') || !apcu_enabled()) {
        try { (new TestCurl())->setServerHost('orders')->setMethod('GET')->request(); }
        catch (\LogicException $e) {
            assertCurlTrue(str_contains($e->getMessage(), 'APCu'), 'missing APCu must be explicit');
            echo "CurlTest OK (legacy; APCu unavailable)\n"; return;
        }
        throw new \RuntimeException('adaptive must require APCu');
    }
    Breaker::reset();
    $adaptive = (new TestCurl())->setServerHost('orders')->setRoute('one')->setMethod('GET');
    for ($i = 0; $i < 6; ++$i) {
        $adaptive->queue($i % 2 ? new Response(500) : new Response(200, '{"code":"-9001"}'));
        $e = expectCurlException(fn() => $adaptive->request());
        assertCurlTrue($e instanceof \teamones\breaker\DownstreamUnavailable, 'system failure must be distinguishable');
        assertCurlSame($i % 2 ? -4000000 : -9001, $e->getCode(), 'real failure before local rejection');
    }
    $otherRoute = (new TestCurl())->setServerHost('orders')->setRoute('two')->setMethod('POST');
    assertCurlSame(-500500, expectCurlException(fn() => $otherRoute->request())->getCode(), 'shared circuit across routes/clients');
    assertCurlSame(0, count($otherRoute->clients), 'local rejection sends no HTTP request');
    $otherRoute->setServerHost('billing');
    foreach ([new Response(429), new Response(200, '{"code":123}'), new Response(408)] as $business) {
        for ($i = 0; $i < 8; ++$i) {
            $otherRoute->queue($business);
            $e = expectCurlException(fn() => $otherRoute->request());
            assertCurlTrue(!($e instanceof \teamones\breaker\DownstreamUnavailable), 'handled response is not unavailability');
        }
    }
    $GLOBALS['breaker_nanos'] += 1_000_000_000;
    $adaptive->queue(new Response(401));
    expectCurlException(fn() => $adaptive->request());
    assertCurlSame(-500500, expectCurlException(fn() => $adaptive->request())->getCode(), 'auth rejection is not a recovery');
    $GLOBALS['breaker_nanos'] += 1_000_000_000;
    $adaptive->queue(new Response(200, '{"ok":true}'));
    assertCurlSame(['ok'=>true], $adaptive->request(), 'periodic recovery probe');
    assertCurlSame(-500500, expectCurlException(fn() => $adaptive->request())->getCode(), 'one success does not erase fault history');
    $GLOBALS['breaker_nanos'] += 1_000_000_000;
    for ($i = 0; $i < 2; ++$i) {
        $adaptive->queue(new Response(204));
        assertCurlSame([], $adaptive->request(), 'second successful probe closes the circuit');
    }
    assertCurlSame([], Breaker::$events, 'adaptive must not call the legacy breaker');
    $adaptive->setHost('http://other.local')->queue(new Response(204));
    $adaptive->request();
    assertCurlSame(['success'], Breaker::$events, 'explicit host must not inherit old adaptive identity');
    $e = expectCurlException(fn() => $adaptive->setServerHost('missing')->request());
    assertCurlTrue($e instanceof \teamones\breaker\DownstreamUnavailable, 'missing node');
    assertCurlSame('', $adaptive->requestState()['host'], 'failed lookup clears old destination');
    assertCurlSame(-4000000, expectCurlException(fn() => $adaptive->setServerHost('legacy-only')->request())->getCode(), 'never silently target ClusterIP');
    $sentBefore = count($adaptive->clients);
    assertCurlSame(-4000000, expectCurlException(fn() => $adaptive->setServerHost('invalid-candidates')->request())->getCode(), 'refuse malformed candidates');
    assertCurlSame($sentBefore, count($adaptive->clients), 'no invalid address sent');
    $take = fn() => \teamones\breaker\AdaptiveCircuit::admit('lease', '127.0.0.9:80', 500);
    for ($burst = 0; $burst < 3; ++$burst) {
        for ($i = 0; $i < 5; ++$i) { $take()->record(false); }
        $take()->record(true); // Isolated bursts do not accumulate across healthy completions.
    }
    $late = $take();
    for ($i = 0; $i < 6; ++$i) { $take()->record(false); }
    $late->record(true);
    assertCurlSame(null, $take(), 'late pre-open success cannot close an open circuit');
    $GLOBALS['breaker_nanos'] += 1_000_000_000;
    $lost = $take();
    assertCurlSame(null, $take(), 'only one half-open probe');
    $GLOBALS['breaker_nanos'] += 1_501_000_000;
    $retry = $take();
    $lost->record(true);
    assertCurlSame(null, $take(), 'late probe cannot unlock a replacement lease');
    $retry->record(false);
    assertCurlSame(null, $take(), 'failed probe reopens');
    $GLOBALS['curl_test_config']['discovery']['circuit_breaker']['adapter'] = 'google_sre';
    $GLOBALS['draw'] = 0; $GLOBALS['draws'] = 0;
    $prob = (new TestCurl())->setServerHost('duplicates')->setMethod('POST');
    for ($i = 0; $i < 6; ++$i) {
        $prob->queue(new Response(500));
        assertCurlSame(-4000000, expectCurlException(fn() => $prob->request())->getCode(), 'protection before first draw');
    }
    assertCurlSame(-500500, expectCurlException(fn() => $prob->request())->getCode(), 'probabilistic refusal');
    assertCurlSame(1, $GLOBALS['draws'], 'duplicate candidate must not get extra chances');
    // After 6 failures + 1 local drop the probability is 2/8, not 1/7.
    $GLOBALS['draw'] = 200_000_000;
    assertCurlSame(-500500, expectCurlException(fn() => $prob->request())->getCode(), 'count local drop in total');
    assertCurlSame(6, count($prob->clients), 'rejected POST never sent');
    $GLOBALS['breaker_nanos'] += 1_001_000_000;
    $prob->queue(new Response(429)); expectCurlException(fn() => $prob->request());
    assertCurlSame(7, count($prob->clients), 'force pass despite local rejections');
    assertCurlSame(-500500, expectCurlException(fn() => $prob->request())->getCode(), 'no second forced pass');
    $GLOBALS['breaker_nanos'] += 10_000_000_000;
    $GLOBALS['draw'] = 0;
    $prob->queue(new Response(204)); assertCurlSame([], $prob->request(), 'expiry removes drop history');

    // Seed exact histories from in-flight admissions; no artificial samples during setup.
    foreach (['failing', 'working'] as $history) {
        $admit = fn() => \teamones\breaker\GoogleSreCircuit::admit($history, '127.0.0.7:8080', 1000);
        $tickets = []; for ($i = 0; $i < 25; ++$i) { $tickets[] = $admit(); }
        $first = $history === 'failing';
        foreach ($tickets as $i => $ticket) {
            if ($i === ($first ? 5 : 20)) { $GLOBALS['breaker_nanos'] += 250_000_000; }
            $ticket->record($first ? $i < 5 : $i >= 20);
        }
        // success then failure: p=(20-1.49*5)/26 > .482; reversed: p=(20-1.5*5)/26*39/40 < .470.
        $GLOBALS['draw'] = $first ? 482_000_000 : 470_000_000;
        assertCurlSame($first, $admit() === null, 'ordered bucket weighting: ' . $history);
    }
    $GLOBALS['curl_test_config']['discovery']['circuit_breaker']['adapter'] = 'typo';
    try { $prob->request(); throw new \RuntimeException('unknown adapter silently accepted'); }
    catch (\InvalidArgumentException $e) { assertCurlTrue(str_contains($e->getMessage(), 'adapter'), 'invalid adapter error'); }
    $prob->setHost('http://other.local')->queue(new Response(204));
    assertCurlSame([], $prob->request(), 'explicit host bypasses instance adapter selection');
    echo "CurlTest OK\n";
}
