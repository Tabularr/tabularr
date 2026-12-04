<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\RowCast;

/**
 * A user-made group of title tags. A tag belongs to one group or none through `tags.group_id`.
 * The join filters decide the group of a tag once, when the sync creates it.
 */
final readonly class TagGroup
{
    public function __construct(
        public int $id,
        public string $name,
        public string $nameNormalized,
        public ?string $color,
        public int $sortOrder,
        public string $joinFiltersJson,
        public string $createdAt,
        public string $updatedAt,
        public ?string $icon = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id             : RowCast::int($row['id'] ?? null),
            name           : RowCast::string($row['name'] ?? null),
            nameNormalized : RowCast::string($row['name_normalized'] ?? null),
            color          : RowCast::nullableString($row['color'] ?? null),
            sortOrder      : RowCast::int($row['sort_order'] ?? null),
            joinFiltersJson: RowCast::string($row['join_filters_json'] ?? null),
            createdAt      : RowCast::string($row['created_at'] ?? null),
            updatedAt      : RowCast::string($row['updated_at'] ?? null),
            icon           : RowCast::nullableString($row['icon'] ?? null),
        );
    }

    /** This group's color as a CSS value, or null when it has none. */
    public function colorCssValue(): ?string
    {
        return TitleTag::cssColor($this->color);
    }
}
