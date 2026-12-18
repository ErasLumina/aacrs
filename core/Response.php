<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Response builder.
 *
 * Collects output and status code; the front controller echoes it. Keeping
 * output out of the handlers makes them trivially testable (assert on the
 * Response object instead of capturing stdout).
 */
final class Response
{
    private int $status = 200;
    private ?array $payload = null;
    private array $headers = ['Content-Type' => 'application/json; charset=utf-8'];

    public function json($data, int $status = 200): self
    {
        $this->payload = is_array($data) ? $data : ['data' => $data];
        $this->status = $status;
        return $this;
    }

    /** Convenience: standard success envelope. */
    public function ok($data = null, string $message = 'ok', int $status = 200): self
    {
        return $this->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    /** Convenience: standard error envelope. */
    public function error(string $message, int $status = 400, array $extra = []): self
    {
        return $this->json(array_merge(['status' => 'error', 'message' => $message], $extra), $status);
    }

    public function notFound(string $message = 'Not found'): self
    {
        return $this->error($message, 404);
    }

    public function forbidden(string $message = 'Forbidden'): self
    {
        return $this->error($message, 403);
    }

    public function unauthorized(string $message = 'Unauthorized'): self
    {
        return $this->error($message, 401);
    }

    public function status(): int          { return $this->status; }
    public function payload(): ?array      { return $this->payload; }

    /** Serialize to the wire format (used by front controller + tests). */
    public function render(): string
    {
        return json_encode($this->payload ?? new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header("{$k}: {$v}");
        }
        echo $this->render();
    }
}
