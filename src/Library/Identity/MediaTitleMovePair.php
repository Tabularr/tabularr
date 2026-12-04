<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One pair of titles Metadata Matches offers as one title: the title whose every file went missing,
 * and the title at the new folder that holds the files now. See {@see MediaTitleMovePairRepository}.
 */
final readonly class MediaTitleMovePair
{
    /**
     * @param list<string> $tags The kept title's tag labels, by label.
     * @param list<string> $managers The services of the kept title's media manager rows, such as `sonarr`.
     */
    public function __construct(
        public int $pairId,
        public int $titleId,
        public int $newTitleId,
        public ?MediaKind $kind,
        public string $title,
        public ?int $year,
        public string $titlePath,
        public string $newTitlePath,
        public int $missingFiles,
        public int $newFiles,
        public array $tags,
        public array $managers,
        public string $foundAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $year = RowCast::nullableInt($row['release_year'] ?? null);

        return new self(
            pairId: RowCast::int($row['id'] ?? null),
            titleId: RowCast::int($row['media_title_id'] ?? null),
            newTitleId: RowCast::int($row['new_media_title_id'] ?? null),
            kind: MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
            title: RowCast::string($row['title'] ?? null),
            year: $year !== null && $year > 0 ? $year : null,
            titlePath: RowCast::string($row['title_path'] ?? null),
            newTitlePath: RowCast::string($row['new_title_path'] ?? null),
            missingFiles: RowCast::int($row['missing_files'] ?? null),
            newFiles: RowCast::int($row['new_files'] ?? null),
            tags: self::strings($row['tags_json'] ?? null),
            managers: self::strings($row['managers_json'] ?? null),
            foundAt: RowCast::string($row['found_at'] ?? null),
        );
    }

    /** @return list<string> */
    private static function strings(mixed $json): array
    {
        $decoded = Json::decodeArrayOrEmpty(RowCast::string($json));

        return array_values(array_filter(array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $decoded), static fn(string $value): bool => $value !== ''));
    }
}
