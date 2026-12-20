<?php

declare(strict_types=1);

namespace App\Library\Rename;

/** One file of a ring of files that trade names, with the path it has and the path it takes. */
final readonly class NameTradeMember
{
    /** @param bool $byApp Whether Tabularr writes the name, so the file can go to it from any name. */
    public function __construct(
        public string $oldPath,
        public string $newPath,
        public bool $byApp = false,
    ) {}
}
