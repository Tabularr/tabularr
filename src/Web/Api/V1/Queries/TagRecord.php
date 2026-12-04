<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * A tag as v1 reads it, with its group and the number of titles that carry it.
 */
final readonly class TagRecord
{
    public const string COLUMNS = 'tg.id, tg.tag_key, tg.label, tg.description, tg.color, tg.icon, tg.is_archived,
        tg.group_id, g.name AS group_name, tg.created_at, tg.updated_at,
        (SELECT COUNT(DISTINCT tt.media_title_id) FROM media_title_tags tt WHERE tt.tag_id = tg.id) AS title_count';

    public const string FROM = 'tags tg LEFT JOIN tag_groups g ON g.id = tg.group_id';

    public function __construct(
        public int $id,
        public string $key,
        public string $name,
        public ?string $description,
        public ?string $color,
        public ?string $icon,
        public bool $archived,
        public ?int $groupId,
        public ?string $groupName,
        public int $titleCount,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            key: RowCast::string($row['tag_key'] ?? null),
            name: RowCast::string($row['label'] ?? null),
            description: self::text($row['description'] ?? null),
            color: self::text($row['color'] ?? null),
            icon: self::text($row['icon'] ?? null),
            archived: RowCast::bool($row['is_archived'] ?? 0),
            groupId: RowCast::nullableInt($row['group_id'] ?? null),
            groupName: self::text($row['group_name'] ?? null),
            titleCount: RowCast::int($row['title_count'] ?? 0),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        $text = RowCast::nullableString($value);

        return $text === null || trim($text) === '' ? null : $text;
    }
}
