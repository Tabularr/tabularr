<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Utils\RowCast;

/**
 * A title above a scan's starting id that holds a live file, as {@see AddedTitleRepository}
 * reads it. The library is the one its lowest-numbered live file belongs to.
 */
final readonly class AddedTitle
{
    public function __construct(
        public int $id,
        public string $name,
        public string $path,
        public int $libraryId,
        public string $libraryName,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $path = RowCast::string($row['title_path'] ?? null);
        $name = trim(RowCast::string($row['title'] ?? null));

        return new self(
            RowCast::int($row['id'] ?? null),
            $name !== '' ? $name : basename($path),
            $path,
            RowCast::int($row['library_id'] ?? null),
            RowCast::string($row['library_name'] ?? null),
        );
    }
}
