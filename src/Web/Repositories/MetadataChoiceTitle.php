<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;

/** A title as the Metadata Choices dialog names it. */
final readonly class MetadataChoiceTitle
{
    public function __construct(
        public int $id,
        public ?MediaKind $kind,
        public string $name,
        public int $year,
        public string $path,
        public string $artist,
        public string $certification,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $path = RowCast::string($row['title_path'] ?? null);
        $name = trim(RowCast::string($row['title'] ?? null));

        return new self(
            RowCast::int($row['id'] ?? null),
            MediaKind::fromTitleKind(RowCast::string($row['kind'] ?? null)),
            $name !== '' ? $name : PathNormalizer::baseName(rtrim($path, '/\\')),
            RowCast::int($row['release_year'] ?? null),
            $path,
            trim(RowCast::string($row['artist'] ?? null)),
            trim(RowCast::string($row['certification'] ?? null)),
        );
    }

    /**
     * @param array<int, self> $titles
     * @return array<int, string> Each title's path, with the titles' keys.
     */
    public static function paths(array $titles): array
    {
        return array_map(static fn(self $title): string => $title->path, $titles);
    }

    public function caption(): string
    {
        return TitleYear::name($this->name, $this->year);
    }
}
