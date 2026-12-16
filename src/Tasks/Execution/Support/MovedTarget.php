<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

/**
 * Where a file a run was given is now, as {@see StaleTargetResolver} found it, for a file that is
 * gone from the path the run knows it by.
 */
final readonly class MovedTarget
{
    private function __construct(
        public MovedTargetState $state,
        /** Where the file is now, or '' when nothing says where. */
        public string $path = '',
        /** The library ID of the file that is there now, or 0 when the library lists none. */
        public int $mediaFileId = 0,
    ) {}

    public static function at(string $path, int $mediaFileId): self
    {
        return new self(MovedTargetState::Found, $path, $mediaFileId);
    }

    /** A file that is known and that the run leaves alone, with where it is when that is known. */
    public static function left(MovedTargetState $state, string $path = ''): self
    {
        return new self($state, $path);
    }

    public static function unknown(): self
    {
        return new self(MovedTargetState::Unknown);
    }
}
