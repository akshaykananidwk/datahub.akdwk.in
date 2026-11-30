<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal router with {param} placeholders and per-route middleware.
 * Middleware entries: 'auth', 'guest', 'csrf', 'perm:<slug>', 'api', 'device', 'throttle:<name>,<max>,<seconds>'.
 */
final class Router
{
    private array $routes = [];
    private array $groupStack = [];

    public function group(array $attrs, callable $fn): void
    {
        $this->groupStack[] = $attrs;
        $fn($this);
        array_pop($this->groupStack);
    }

    public function get(string $path, callable|array $handler, array $mw = []): void
    {
        $this->add('GET', $path, $handler, $mw);
    }

    public function post(string $path, callable|array $handler, array $mw = []): void
    {
        $this->add('POST', $path, $handler, $mw);
    }

    public function put(string $path, callable|array $handler, array $mw = []): void
    {
        $this->add('PUT', $path, $handler, $mw);
    }

    public function delete(string $path, callable|array $handler, array $mw = []): void
    {
        $this->add('DELETE', $path, $handler, $mw);
    }

    private function add(string $method, string $path, callable|array $handler, array $mw): void
    {
        $prefix = '';
        $groupMw = [];
        foreach ($this->groupStack as $g) {
            $prefix .= $g['prefix'] ?? '';
            $groupMw = array_merge($groupMw, $g['mw'] ?? []);
        }
        $full = '/' . trim($prefix . '/' . trim($path, '/'), '/');
        $regex = '#^' . preg_replace('#\{([a-zA-Z_]+)\}#', '(?P<$1>[^/]+)', $full) . '$#';
        $this->routes[] = ['method' => $method, 'path' => $full, 'regex' => $regex, 'handler' => $handler, 'mw' => array_merge($groupMw, $mw)];
    }

    public function match(Request $req): array
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            if (preg_match($r['regex'], $req->path, $m)) {
                if ($r['method'] !== $req->method && !($req->method === 'HEAD' && $r['method'] === 'GET')) {
                    $allowed[] = $r['method'];
                    continue;
                }
                $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                return [$r, $params];
            }
        }
        if ($allowed) {
            throw new HttpException(405, 'method_not_allowed', 'Method not allowed');
        }
        throw new HttpException(404, 'not_found', 'Page not found');
    }

    public function dispatch(Request $req): Response
    {
        [$route, $params] = $this->match($req);
        $req->params = $params;
        foreach ($route['mw'] as $mw) {
            $res = Middleware::handle($mw, $req);
            if ($res instanceof Response) {
                return $res;
            }
        }
        $handler = $route['handler'];
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $handler = [new $class(), $method];
        }
        $res = $handler($req, ...array_values($params));
        if (is_string($res)) {
            return Response::html($res);
        }
        if (is_array($res)) {
            return Response::ok($res);
        }
        return $res;
    }

    public function routes(): array
    {
        return $this->routes;
    }
}
