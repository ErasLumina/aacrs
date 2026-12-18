<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Immutable-ish request value object.
 *
 * Wraps the PHP superglobals once so handlers and tests deal with a clean,
 * predictable interface. JSON bodies are parsed; form/POST fall back is kept.
 */
final class Request
{
    private string $method;
    private string $path;
    private array $query;
    private array $body;
    private array $headers;
    private ?array $pathParams = null;

    public function __construct(
        ?string $method = null,
        ?string $path = null,
        ?array $query = null,
        ?array $body = null,
        ?array $headers = null
    ) {
        $this->method  = strtoupper($method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->path    = $this->normalizePath($path ?? ($_SERVER['REQUEST_URI'] ?? '/'));
        $this->query   = $query ?? ($_GET ?? []);
        $this->headers = $headers ?? $this->extractHeaders();
        $this->body    = $body ?? $this->parseBody();
    }

    private function normalizePath(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH) ?? '/';
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function extractHeaders(): array
    {
        $h = [];
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $name = str_replace('_', '-', strtolower(substr($k, 5)));
                $h[$name] = $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $h['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        return $h;
    }

    private function parseBody(): array
    {
        $contentType = $this->headers['content-type'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        return $_POST ?? [];
    }

    public function method(): string        { return $this->method; }
    public function path(): string          { return $this->path; }
    public function allQuery(): array       { return $this->query; }
    public function body(): array           { return $this->body; }
    public function headers(): array        { return $this->headers; }

    public function query(string $key, $default = null)
    {
        return $this->query[$key] ?? $default;
    }

    /** Read a body field with a default. */
    public function input(string $key, $default = null)
    {
        return $this->body[$key] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->headers['authorization'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    // Path params are set by the Router after a match.
    public function setPathParams(array $params): void { $this->pathParams = $params; }
    public function param(string $key, $default = null)
    {
        return $this->pathParams[$key] ?? $default;
    }
}
