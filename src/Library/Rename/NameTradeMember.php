<?php

declare(strict_types=1);

namespace App\Library\Rename;

/** One file of a ring of files that trade names, with the path it has and the path it takes. */
final readonly class NameTradeMember
{
    /**
     * @param bool $byApp Whether Tabularr writes the name, so the file can go to it from any name.
     * @param list<SidecarMove>|null $beside The files and folders that go with the file, each with the path
     *     it takes, or null when the trade reads them from the folder, as it does for a media manager,
     *     which renames some of them itself.
     * @param int $mediaFileId The library's ID of the file, or 0 when the caller does not name it.
     * @param list<SidecarMove> $expected What goes with the file when `$beside` is null, as far as the names
     *     say before the trade, so a stopped trade can have the library follow what went along.
     */
    public function __construct(
        public string $oldPath,
        public string $newPath,
        public bool $byApp = false,
        public ?array $beside = null,
        public int $mediaFileId = 0,
        public array $expected = [],
    ) {}
}
