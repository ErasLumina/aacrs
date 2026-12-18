<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * HTTP exception carrying a status code.
 *
 * Handlers throw this for expected error conditions (validation, not found,
 * domain rules) instead of manually building error responses. The Router
 * catches it and turns it into the right JSON + status.
 */
class HttpException extends \RuntimeException
{
    private int $statusCode;

    public function __construct(string $message, int $statusCode = 400)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
