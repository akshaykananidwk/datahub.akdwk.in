#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * External production health check (run from any machine after deployment):
 *   php bin/healthcheck.php https://datahub.akdwk.in [--json]
 * Checks availability, installer lock, HTTPS, security headers, that private
 * paths are not web-accessible, auth enforcement on the API, and TLS expiry.
 * Exit code 0 = all critical checks passed.
 */
if (PHP_SAPI !== 'cli') { exit(1); }
$base = rtrim($argv[1] ?? '', '/');
$json = in_array('--json', $argv, true);
$GLOBALS['insecure'] = in_array('--insecure', $argv, true); // self-signed test certificates only
if (!preg_match('#^https?://#', $base)) { fwrite(STDERR, "Usage: php bin/healthcheck.php https://datahub.akdwk.in [--json]\n"); exit(2); }

function req(string $url, bool $follow = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'AKDataHub-HealthCheck/1.0', CURLOPT_CERTINFO => true, CURLOPT_SSL_VERIFYPEER => !$GLOBALS['insecure'], CURLOPT_SSL_VERIFYHOST => $GLOBALS['insecure'] ? 0 : 2]);
    $raw = (string)curl_exec($ch);
    $info = curl_getinfo($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $h = [];
    foreach (explode("\r\n", substr($raw, 0, (int)$info['header_size'])) as $l) {
        if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); }
    }
    return ['status' => (int)$info['http_code'], 'headers' => $h, 'body' => substr($raw, (int)$info['header_size']), 'error' => $err, 'certinfo' => $info['certinfo'] ?? []];
}

$checks = [];
$add = function (string $name, bool $ok, string $detail = '', bool $critical = true) use (&$checks) { $checks[] = compact('name', 'ok', 'detail', 'critical'); };

$h = req("$base/health");
$hj = json_decode($h['body'], true);
$add('GET /health returns 200 {"status":"ok"}', $h['status'] === 200 && ($hj['status'] ?? '') === 'ok', "HTTP {$h['status']} " . ($h['error'] ?: json_encode($hj)));
$add('Not in maintenance mode', empty($hj['maintenance']), '', false);
$add('Version reported', !empty($hj['version']), (string)($hj['version'] ?? ''), false);
$i = req("$base/install");
$add('Installer locked (/install → 404)', $i['status'] === 404, "HTTP {$i['status']}");
$l = req("$base/login");
$add('Login page 200', $l['status'] === 200, "HTTP {$l['status']}");
$csp = $l['headers']['content-security-policy'] ?? '';
$add('Content-Security-Policy with script-src \'self\'', str_contains($csp, "script-src 'self'"), $csp ? 'present' : 'missing');
$add('X-Content-Type-Options: nosniff', ($l['headers']['x-content-type-options'] ?? '') === 'nosniff');
$add('X-Frame-Options set', isset($l['headers']['x-frame-options']));
$isHttps = str_starts_with($base, 'https://');
$add('Site served over HTTPS', $isHttps, $isHttps ? '' : 'base URL is http://');
if ($isHttps) {
    $add('Strict-Transport-Security header', isset($l['headers']['strict-transport-security']), $l['headers']['strict-transport-security'] ?? 'missing', false);
    $plain = req((getenv('AKDH_HTTP_URL') ?: 'http://' . substr($base, 8)) . '/login');
    $add('HTTP redirects to HTTPS', in_array($plain['status'], [301, 302, 307, 308], true) && str_starts_with($plain['headers']['location'] ?? '', 'https://'), "HTTP {$plain['status']} → " . ($plain['headers']['location'] ?? ''));
    $exp = null;
    foreach ($l['certinfo'] as $c) { if (isset($c['Expire date'])) { $exp = strtotime($c['Expire date']); break; } }
    if ($exp) { $days = (int)floor(($exp - time()) / 86400); $add('TLS certificate valid > 14 days', $days > 14, "$days days left"); }
}
$cookie = $l['headers']['set-cookie'] ?? '';
$add('Session cookie HttpOnly + SameSite', str_contains($cookie, 'HttpOnly') && str_contains($cookie, 'SameSite'), $cookie ? '' : 'no cookie');
if ($isHttps) { $add('Session cookie Secure', str_contains($cookie, 'secure')); }
foreach (['/config/config.php', '/storage/installed.lock', '/storage/logs/', '/app/bootstrap.php', '/database/migrations/0001_initial_schema.php', '/.git/config', '/VERSION'] as $p) {
    $r = req($base . $p);
    $leak = $r['status'] === 200 && (str_contains($r['body'], '<?php') || str_contains($r['body'], 'installed_at') || str_contains($r['body'], '[core]') || preg_match('/^\d+\.\d+\.\d+\s*$/', $r['body']));
    $add("Private path not exposed: $p", !$leak && $r['status'] !== 200 || ($r['status'] === 200 && str_contains($r['body'], '<!doctype html')), "HTTP {$r['status']}");
}
$a = req("$base/api/v1/jobs");
$add('API requires authentication (401)', $a['status'] === 401, "HTTP {$a['status']}");
$dv = req("$base/api/v1/devices/heartbeat");
$add('Device API rejects unsigned requests', in_array($dv['status'], [401, 405], true), "HTTP {$dv['status']}");

$failedCritical = array_filter($checks, fn($c) => !$c['ok'] && $c['critical']);
if ($json) {
    echo json_encode(['target' => $base, 'checked_at' => date('c'), 'passed' => count(array_filter($checks, fn($c) => $c['ok'])), 'total' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} else {
    foreach ($checks as $c) { printf("%s %s%s\n", $c['ok'] ? '✔' : ($c['critical'] ? '✘' : '!'), $c['name'], $c['detail'] !== '' ? "  ($c[detail])" : ''); }
    printf("\n%d/%d checks passed against %s\n", count(array_filter($checks, fn($c) => $c['ok'])), count($checks), $base);
}
exit($failedCritical ? 1 : 0);
