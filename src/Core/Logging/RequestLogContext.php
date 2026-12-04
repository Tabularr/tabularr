<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * The id of the web request this process is serving, which the logger stamps on each line.
 *
 * The web kernel opens it when a request starts and closes it in a `finally`, so under
 * worker mode no line written after one request ends carries that request's id. A CLI
 * process never opens it, and its lines carry no id.
 */
final class RequestLogContext
{
    private string $requestId = '';

    public function open(string $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function close(): void
    {
        $this->requestId = '';
    }

    /** The open request's id, or an empty string between requests. */
    public function requestId(): string
    {
        return $this->requestId;
    }
}
