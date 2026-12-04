<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * Which encoder queue files the file-use check defers, the stored values of
 * `tasks.file_use.processing_scope`.
 *
 * The levels nest. A file in progress is staged or on a worker, and the encoder's output
 * replaces it, so a change made meanwhile is lost. A queued file has not been touched yet, and
 * the encoder processes the changed file later.
 */
enum EncoderQueueScope: string
{
    case Off = 'off';
    case InProgress = 'in_progress';
    case Queued = 'queued';

    /** The stored value as a case, or `Queued` for a value no case spells. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(trim($value)) ?? self::Queued;
    }

    /** Whether files staged or on a worker are deferred. */
    public function checksInProgress(): bool
    {
        return $this !== self::Off;
    }

    /** Whether files waiting in the queue are deferred too. */
    public function checksQueued(): bool
    {
        return $this === self::Queued;
    }
}
