<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    public array $params = [];
    private ?array $jsonCache = null;
    private ?string $rawBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $server,
        public readonly array $files = [],
    ) {
    }

    public static function capture(): self
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $base = rtrim((string)Config::get('app.base_path', ''), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        $path = '/' . trim(rawurldecode($path), '/');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST' && isset($_POST['_method']) && in_array(strtoupper((string)$_POST['_method']), ['PUT', 'PATCH', 'DELETE'], true)) {
            $method = strtoupper((string)$_POST['_method']);
        }
        return new self($method, $path, $_GET, $_POST, $_SERVER, $_FILES);
    }

    public function raw(): string
    {
        if ($this->rawBody === null) {
            $this->rawBody = (string)file_get_contents('php://input');
        }
        return $this->rawBody;
    }

    public function setRaw(string $raw): void
    {
        $this->rawBody = $raw;
        $this->jsonCache = null;
    }

    public function json(): array
    {
        if ($this->jsonCache === null) {
            $raw = $this->raw();
            $data = $raw === '' ? [] : json_decode($raw, true);
            $this->jsonCache = is_array($data) ? $data : [];
        }
        return $this->jsonCache;
    }

    /** Input from JSON body, POST, then query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        $json = $this->isJson() ? $this->json() : [];
        return $json[$key] ?? $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->post, $this->isJson() ? $this->json() : []);
    }

    public function str(string $key, string $default = '', int $max = 500): string
    {
        $v = $this->input($key, $default);
        if (is_array($v)) {
            return $default;
        }
        return mb_substr(trim((string)$v), 0, $max);
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key, $default);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if ($name === 'Content-Type') {
            return $this->server['CONTENT_TYPE'] ?? $this->server[$key] ?? null;
        }
        $v = $this->server[$key] ?? null;
        if ($v === null && $name === 'Authorization') {
            $v = $this->server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        }
        return $v;
    }

    public function isJson(): bool
    {
        return str_contains((string)$this->header('Content-Type'), 'application/json');
    }

    public function wantsJson(): bool
    {
        return str_starts_with($this->path, '/api/') || $this->isJson()
            || str_contains((string)$this->header('Accept'), 'application/json')
            || $this->header('X-Requested-With') === 'XMLHttpRequest';
    }

    public function ip(): string
    {
        return (string)($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return mb_substr((string)($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isSecure(): bool
    {
        return (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off')
            || (($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    /** Path + query string as sent (used for device request signatures). */
    public function pathWithQuery(): string
    {
        $qs = (string)($this->server['QUERY_STRING'] ?? '');
        return $this->path . ($qs !== '' ? '?' . $qs : '');
    }
}
