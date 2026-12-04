<?php

declare(strict_types=1);

namespace App\Library\Release;

/** The names the app recorded for one file, the present one first. */
final readonly class ReleaseNameHistory
{
    /**
     * @param non-empty-list<string> $names
     * @param bool $complete Whether the last name is the file's first one, so no other name is unknown.
     */
    public function __construct(
        public array $names,
        public bool $complete,
    ) {}
}
