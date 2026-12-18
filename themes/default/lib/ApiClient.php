<?php
/**
 * ApiClient — the webapp's bridge to the JSON API.
 *
 * The theme is a *client* of the API, not a peer of the modules. It calls the
 * exact same endpoints the C++ offline client uses, over HTTP, so the webapp
 * and the desktop app are guaranteed to see identical data and behaviour.
 *
 * The webapp and the API live in separate branches / deployments. The webapp
 * knows only the API's base URL (config: api.base_url) and the endpoint
 * contract — nothing about the API's internals. This keeps the two codebases
 * fully independent.
 */

declare(strict_types=1);

namespace AACRS\Theme;

final class ApiClient
{
    private string $baseUrl;
    private ?string $token = null;
    private int $timeout;

    /**
     * @param string $baseUrl API base URL, e.g. "http://127.0.0.1:8000" (no trailing slash).
     */
    public function __construct(?string $baseUrl = null, int $timeout = 15)
    {
        if ($baseUrl === null || $baseUrl === '') {
            $baseUrl = getenv('AACRS_API_BASE') ?: 'http://127.0.0.1:8000';
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
    }

    /** Set the bearer token for subsequent calls. */
    public function setToken(?string $token): void
    {
        $this->token = ($token !== null && $token !== '') ? $token : null;
    }

    public function token(): ?string
    {
        return $this->token;
    }

    /**
     * Make an HTTP request to the API.
     *
     * @return array{status:int, body:array}
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;

        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($this->token !== null) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        }

        $raw     = curl_exec($ch);
        $status  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new ApiException('API unreachable: ' . $curlErr, 0);
        }

        $decoded = json_decode((string) $raw, true);
        $parsed  = is_array($decoded) ? $decoded : [];

        return [
            'status' => $status,
            'body'   => $parsed,
        ];
    }

    // --- convenience verbs ---

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, ?array $body = null): array
    {
        return $this->request('POST', $path, $body);
    }

    public function patch(string $path, ?array $body = null): array
    {
        return $this->request('PATCH', $path, $body);
    }

    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * Unwrap the standard success envelope. Throws on error status so views
     * can fail loudly instead of rendering half-data.
     */
    public function unwrap(array $res): array
    {
        $status = $res['status'];
        $body   = $res['body'];
        if ($status >= 400) {
            $msg = $body['message'] ?? ('HTTP ' . $status);
            throw new ApiException($msg, $status);
        }
        return $body['data'] ?? $body;
    }
}

/** Thrown when the API returns an error status or is unreachable. */
final class ApiException extends \RuntimeException
{
    private int $httpStatus;

    public function __construct(string $message, int $httpStatus)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
