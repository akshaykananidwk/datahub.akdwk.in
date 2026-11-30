<?php
declare(strict_types=1);

/**
 * Minimal test harness for AK DataHub (no external dependencies).
 * Environment is prepared by tests/run.php (fresh database + isolated config).
 */
final class T
{
    public static int $pass = 0;
    public static array $fail = [];
    public static string $suite = '';
    public static array $results = [];

    public static function suite(string $name): void
    {
        self::$suite = $name;
        echo "\n\033[1m▶ $name\033[0m\n";
    }

    public static function test(string $name, callable $fn): void
    {
        $t = microtime(true);
        try {
            $fn();
            self::$pass++;
            $ms = round((microtime(true) - $t) * 1000);
            echo "  \033[32m✔\033[0m $name ({$ms} ms)\n";
            self::$results[] = [self::$suite, $name, 'PASS', $ms, ''];
        } catch (\Throwable $e) {
            self::$fail[] = self::$suite . ' › ' . $name . ': ' . $e->getMessage();
            echo "  \033[31m✘ $name\033[0m\n    " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
            self::$results[] = [self::$suite, $name, 'FAIL', 0, $e->getMessage()];
        }
    }
}

function ok(bool $cond, string $msg = 'assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function throws(callable $fn, string $contains = '', string $msg = 'expected exception'): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($contains !== '' && !str_contains($e->getMessage() . ' ' . ($e instanceof App\Core\HttpException ? $e->errorCode : ''), $contains)) {
            throw new RuntimeException("$msg: message '" . $e->getMessage() . "' does not contain '$contains'");
        }
        return $e;
    }
    throw new RuntimeException($msg);
}

/** HTTP client with cookie jar for the test server. */
final class Http
{
    public array $cookies = [];

    public function __construct(public string $base)
    {
    }

    public function req(string $method, string $path, array|string|null $body = null, array $headers = [], bool $json = false): array
    {
        $ch = curl_init($this->base . $path);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        if ($this->cookies) {
            $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($body !== null) {
            if ($json) {
                $body = is_string($body) ? $body : json_encode($body);
                $h[] = 'Content-Type: application/json';
            } elseif (is_array($body)) {
                $body = http_build_query($body);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr($raw, 0, $hs);
        $resBody = substr($raw, $hs);
        $resHeaders = [];
        foreach (explode("\r\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $resHeaders[strtolower(trim($k))] = trim($v);
                if (strtolower(trim($k)) === 'set-cookie') {
                    [$pair] = explode(';', trim($v));
                    [$ck, $cv] = explode('=', $pair, 2);
                    $this->cookies[$ck] = $cv;
                }
            }
        }
        return ['status' => $status, 'headers' => $resHeaders, 'body' => $resBody, 'json' => json_decode($resBody, true)];
    }

    public function get(string $p, array $h = []): array { return $this->req('GET', $p, null, $h); }
    public function post(string $p, array $b = [], array $h = []): array { return $this->req('POST', $p, $b, $h); }

    public function csrf(string $page = '/dashboard'): string
    {
        $r = $this->get($page);
        preg_match('/name="csrf-token" content="([^"]+)"/', $r['body'], $m) || preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
        return $m[1] ?? '';
    }

    public function login(string $email, string $password): array
    {
        $tok = $this->csrf('/login');
        return $this->post('/login', ['_csrf' => $tok, 'email' => $email, 'password' => $password]);
    }
}

/** Simulated desktop agent implementing docs/AGENT_PROTOCOL.md (used for protocol, security and concurrency tests). */
final class FakeAgent
{
    public ?string $deviceId = null;
    public ?string $access = null;
    public ?string $refresh = null;
    public ?string $secret = null;
    public ?string $lastNonce = null;

    public function __construct(public string $base)
    {
    }

    public function pair(string $code, string $name): array
    {
        $r = $this->raw('POST', '/devices/pair', ['pairing_code' => $code, 'device_name' => $name, 'hostname' => 'TEST-' . $name, 'os' => 'Windows 11 (test)', 'agent_version' => '1.0.0', 'machine_fingerprint' => hash('sha256', $name)], false);
        if (($r['json']['success'] ?? false) === true) {
            $d = $r['json']['data'];
            [$this->deviceId, $this->access, $this->refresh, $this->secret] = [$d['device_id'], $d['access_token'], $d['refresh_token'], $d['signing_secret']];
        }
        return $r;
    }

    public function call(string $method, string $path, ?array $body = [], array $override = []): array
    {
        return $this->raw($method, $path, $body, true, $override);
    }

    public function raw(string $method, string $path, ?array $body, bool $sign, array $override = []): array
    {
        $payload = $body === null ? '' : json_encode($body === [] ? new stdClass() : $body);
        $headers = ['Content-Type: application/json'];
        if ($sign) {
            $ts = (string)($override['ts'] ?? time());
            $nonce = $override['nonce'] ?? bin2hex(random_bytes(16));
            $this->lastNonce = $nonce;
            $sts = strtoupper($method) . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $payload);
            $sig = $override['sig'] ?? hash_hmac('sha256', $sts, (string)base64_decode((string)$this->secret));
            $headers = array_merge($headers, ['X-Device-Id: ' . ($override['device'] ?? $this->deviceId), 'X-Timestamp: ' . $ts, 'X-Nonce: ' . $nonce, 'X-Signature: ' . $sig]);
            if (empty($override['no_bearer'])) {
                $headers[] = 'Authorization: Bearer ' . ($override['token'] ?? $this->access);
            }
        }
        $ch = curl_init($this->base . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'json' => json_decode($raw, true), 'body' => $raw];
    }

    /** Process one claimed job to completion (agent-side normalisation is minimal: server re-normalises). */
    public ?array $lastNext = null;

    public function work(int $maxBatches = 1000): ?array
    {
        $n = $this->call('POST', '/agent/jobs/next');
        $this->lastNext = $n;
        $job = $n['json']['data']['job'] ?? null;
        if (!$job) {
            return null;
        }
        for ($i = 0; $i < $maxBatches; $i++) {
            $b = $this->call('POST', "/agent/jobs/{$job['id']}/batch")['json']['data'] ?? null;
            if (!$b || $b['status'] !== 'running') {
                break;
            }
            $res = [];
            $failed = [];
            foreach ($b['items'] as $it) {
                if (trim((string)$it['name']) === '') {
                    $failed[] = ['source_ref' => $it['source_ref'], 'error' => 'missing_name'];
                } else {
                    $res[] = $it;
                }
            }
            $this->call('POST', "/agent/jobs/{$job['id']}/results", ['batch_id' => $b['batch_id'], 'results' => $res, 'failed' => $failed]);
        }
        $c = $this->call('POST', "/agent/jobs/{$job['id']}/complete");
        return ['job' => $job, 'complete' => $c];
    }
}
