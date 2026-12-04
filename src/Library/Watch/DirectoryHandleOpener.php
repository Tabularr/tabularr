<?php

declare(strict_types=1);

namespace App\Library\Watch;

/**
 * Opens watched roots outside this process and hands their directory handles to it, because
 * opening a root on a share that stops answering blocks for 33 s to 63 s. Each answer is read
 * without blocking past the caller's timeout, so the opening runs across watch passes.
 */
interface DirectoryHandleOpener
{
    /** The error of a root whose opener did not answer within its patience and was ended. */
    public const int NOT_ANSWERED = -1;

    /** The error of a root whose opener ended before it answered for that root. */
    public const int ENDED = -2;

    /** The error of every root when the opener did not start within its time to start. */
    public const int NOT_STARTED = -3;

    /**
     * Starts opening `$paths`, in order, and returns false when nothing could start.
     *
     * @param non-empty-list<string> $paths
     */
    public function start(array $paths): bool;

    /**
     * The answers that arrive within `$timeoutSeconds`, in path order, each a handle owned by
     * this process with error 0, or handle -1 with the Win32 error or one of this
     * interface's codes. Once the opener gives up, every root it never answered for arrives
     * at once with that code.
     *
     * @return list<array{handle: int, error: int}>
     */
    public function answers(float $timeoutSeconds): array;

    /** Whether a root is still waiting for its answer. */
    public function isPending(): bool;

    /** Ends the opening, and is safe before a start and twice. */
    public function stop(): void;
}
