<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Closure;

/**
 * A token for one open per-file capture scope.
 *
 * {@see close()} flushes the captured per-file log text and detaches the scope. It is
 * idempotent, so a second close returns null, which lets the batch pipeline close it in a
 * `finally` without a double flush or a scope left open.
 *
 * It holds a close callback rather than a back-reference to {@see TaskLogCapture}, so it
 * stays a dependency-free value object.
 */
final class FileCaptureScope
{
    private bool $closed = false;

    /**
     * @param Closure(): ?string $closer Flushes this scope and returns its text.
     */
    public function __construct(
        /** @var Closure(): ?string */
        private readonly Closure $closer,
    ) {}

    /**
     * Flushes and returns the captured per-file log text, or null when nothing was
     * captured, and detaches this scope. It is idempotent.
     */
    public function close(): ?string
    {
        if ($this->closed) {
            return null;
        }
        $this->closed = true;
        return ($this->closer)();
    }
}
