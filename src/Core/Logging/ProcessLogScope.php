<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Closure;

/**
 * A token for one open per-job redirection of the process log, from
 * {@see ProcessLogRouter::redirectTo()}.
 *
 * {@see close()} restores the boot-time destination. It is idempotent, so a second close
 * does nothing, which lets the task worker close it in a `finally` and know the redirection
 * cannot outlive the job on a normal return, an early failure return or an exception.
 *
 * It holds a close callback rather than a back-reference to {@see ProcessLogRouter}, so it
 * stays a dependency-free value object like {@see FileCaptureScope}.
 */
final class ProcessLogScope
{
    private bool $closed = false;

    /**
     * @param Closure(): void $closer Restores the router's boot-time destination.
     */
    public function __construct(
        /** @var Closure(): void */
        private readonly Closure $closer,
    ) {}

    /**
     * An already-closed scope, for a case where no redirection was installed, such as a
     * blank task id or a task whose log file is the process log.
     *
     * A caller always gets a token to close, so there is never a `?ProcessLogScope` to
     * null-check in a `finally`.
     */
    public static function inactive(): self
    {
        $scope = new self(static function (): void {});
        $scope->closed = true;

        return $scope;
    }

    /** True while this scope owns the redirection. */
    public function isActive(): bool
    {
        return !$this->closed;
    }

    /** Restores the boot-time destination. It is idempotent. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        ($this->closer)();
    }
}
