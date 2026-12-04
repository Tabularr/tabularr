<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A child left asking a share that went silent, which says when the share answers again.
 *
 * {@see UnreachableRootGuard} keeps one per marked share, so a page reads the share as
 * answering at the first request after it does, rather than once the mark expires. Reading it
 * never waits.
 */
interface ShareWatch
{
    /**
     * True once the child has had its answers, false once it ended without them, and null
     * while it still waits on the share.
     */
    public function poll(): ?bool;

    /** Ends the child and releases what it holds. */
    public function end(): void;

    /** The child's process id, which another thread or process reads to know it still watches, or 0 when unknown. */
    public function pid(): int;
}
