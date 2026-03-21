<?php
/**
 * API Bootstrap — Router, request parsing, response helpers
 * Entry point: public/index.php calls this file.
 */

declare(strict_types=1);

namespace BasketZA\Api;

class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = compact('method', 'pattern', 'handler');
    }

    public function dispatch(string $method, string $uri): void
    {
        // Strip query string
        $uri = strtok($uri, '?');

        foreach ($this->routes as $route) {
            if (strtoupper($route['method']) !== strtoupper($method)) continue;

            $regex  = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[^/]+)', $route['pattern']) . '$#';
            if (preg_match($regex, $uri, $matches)) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                call_user_func($route['handler'], $params);
                return;
            }
        }

        Response::json(['error' => 'Not found'], 404);
    }
}

class Request
{
    private static array $body = [];

    public static function body(): array
    {
        if (empty(self::$body)) {
            $raw = file_get_contents('php://input');
            self::$body = $raw ? (json_decode($raw, true) ?? []) : [];
        }
        return self::$body;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        return self::body()[$key] ?? $default;
    }

    public static function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return $m[1];
        }
        return null;
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function uri(): string
    {
        return $_SERVER['REQUEST_URI'] ?? '/';
    }
}

class Response
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function ok(array $data): never
    {
        self::json(['success' => true, 'data' => $data]);
    }

    public static function created(array $data): never
    {
        self::json(['success' => true, 'data' => $data], 201);
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(array_merge(['success' => false, 'error' => $message], $extra), $status);
    }

    public static function unauthorized(): never
    {
        self::error('Unauthorized', 401);
    }

    public static function notFound(string $resource = 'Resource'): never
    {
        self::error("{$resource} not found", 404);
    }
}
