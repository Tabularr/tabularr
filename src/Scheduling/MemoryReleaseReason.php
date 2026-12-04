<?php

declare(strict_types=1);

namespace App\Scheduling;

/**
 * The `reason` values of the worker memory release endpoint's reply.
 *
 * `SystemMemoryApiController` writes them and {@see IdleMemoryReleaser} matches them from
 * another process, so they are a cross-process contract rather than display text. They live
 * with the caller, so the web tier imports the contract and the scheduler does not import
 * the web tier.
 */
final class MemoryReleaseReason
{
    /** The release happened. */
    public const string RELEASED = 'released';
    /** A refusal, because this worker served something inside the idle window. */
    public const string ACTIVE = 'active';
    /**
     * A refusal, because this worker already released and has served nothing since.
     *
     * {@see IdleMemoryReleaser} reads it as a drained worker, and a pool of drained workers
     * lets the fanout go quiet.
     */
    public const string ALREADY_RELEASED = 'already-released';
}
