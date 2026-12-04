<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\RowCast;

/** What the app locked of one title, a series or a movie, on one server. */
final readonly class TitleLocks
{
    /**
     * @param string $lockedAt When the last of them was set.
     * @param bool $movie Whether the title is a movie, whose own item holds its locks.
     */
    public function __construct(
        public string $type,
        public string $connection,
        public string $lockedAt,
        public int $titles,
        public int $summaries,
        public int $episodes,
        public int $seasons,
        public bool $show,
        public bool $movie = false,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['type'] ?? null),
            RowCast::string($row['name'] ?? null),
            RowCast::string($row['locked_at'] ?? null),
            RowCast::int($row['titles'] ?? null),
            RowCast::int($row['summaries'] ?? null),
            RowCast::int($row['episodes'] ?? null),
            RowCast::int($row['seasons'] ?? null),
            RowCast::int($row['shows'] ?? null) > 0,
            RowCast::int($row['movies'] ?? null) > 0,
        );
    }
}
