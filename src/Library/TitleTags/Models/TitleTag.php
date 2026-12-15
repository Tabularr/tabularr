<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredColor;

/**
 * A canonical first-party title tag. Its tagKey is the stable public identity, and a label
 * change never rewrites it.
 */
final readonly class TitleTag
{
    /**
     * The color palette a tag may be painted with, the `--style-*` design tokens the Style
     * Preset Builder offers, kept in one list so the two pickers cannot drift apart.
     *
     * These are tokens rather than colors. Each theme defines its own value, so a tag stored
     * as `style-red` stays legible in light and dark. Hex and CSS names stay fixed across
     * themes, so the palette remains the default choice.
     *
     * @var list<string>
     */
    public const array COLOR_TOKENS = StoredColor::PALETTE;

    /**
     * The colors the pickers offer beside the palette that look the same in every theme, by name.
     *
     * @var array<string, string>
     */
    public const array FIXED_COLORS = ['White' => '#ffffff', 'Black' => '#000000'];

    /**
     * Resolves a stored color into a CSS value for `--title-tag-color`.
     *
     * It mirrors `colorCssValue()` in the browser. Text that is no color is null.
     */
    public static function cssColor(?string $stored): ?string
    {
        return StoredColor::css((string) $stored);
    }

    /**
     * Resolves a stored color into the fill of a Colorful chip, for `--title-tag-fill`.
     *
     * It mirrors `colorFillCssValue()` in the browser. Only a palette token has a fill of its
     * own, a theme token such as `--title-tag-red-fill`, and any other color is null because
     * tag-chip.css derives its fill.
     */
    public static function cssFill(?string $stored): ?string
    {
        $raw = trim((string) $stored);

        return in_array($raw, self::COLOR_TOKENS, true)
            ? 'var(--title-tag-' . substr($raw, strlen('style-')) . '-fill)'
            : null;
    }

    /** This tag's color as a CSS value, or null when it has none. */
    public function colorCssValue(): ?string
    {
        return self::cssColor($this->color);
    }

    /**
     * The Media Table, showing every file of the titles that carry one tag.
     *
     * It is keyed by `tag_key` rather than by id, because that is the identity a saved filter
     * points at and it survives a rename. The detail-panel lane, the Tags column and the
     * catalog's "Open in Media Table" all link here, so the payload is built once.
     *
     * The URL names No Preset and every library, because the count a tag link quotes ignores
     * both. Under a remembered "4K only" preset a bare `temp_filters` link shows a populated
     * tag as an empty table.
     */
    public static function filterUrl(string $tagKey): string
    {
        return '/media?' . http_build_query([
            'temp_filters' => self::filterRulesJson($tagKey),
            'filter_preset_id' => '__none__',
            'library_ids' => '__all__',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The `temp_filters` payload for the titles carrying this tag, as JSON.
     *
     * It is public because a caller that builds its own URL needs this payload rather than a
     * finished one. The tag workspace does that, adding columns, styles and a view on top of
     * the same rule.
     */
    public static function filterRulesJson(string $tagKey): string
    {
        return Json::encodeValue([[
            'source' => 'title',
            'field' => 'title_tags',
            'operator' => 'has_any',
            'values' => [$tagKey],
            'connector' => 'and',
            'enabled' => true,
        ]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';
    }

    public function __construct(
        public int $id,
        public string $tagKey,
        public string $label,
        public string $labelNormalized,
        public string $description,
        public ?string $color,
        public ?string $icon,
        public bool $isArchived,
        public int $sortOrder,
        public string $createdAt,
        public string $updatedAt,
        public ?int $groupId = null,
        public ?string $archivedAt = null,
        public ?string $archiveKind = null,
        public ?int $archiveConnectionId = null,
        public bool $followGroupColor = false,
        public bool $followGroupIcon = false,
        public bool $showInMediaPanel = true,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id             : RowCast::int($row['id'] ?? null),
            tagKey         : RowCast::string($row['tag_key'] ?? null),
            label          : RowCast::string($row['label'] ?? null),
            labelNormalized: RowCast::string($row['label_normalized'] ?? null),
            description    : RowCast::string($row['description'] ?? null),
            color          : RowCast::nullableString($row['color'] ?? null),
            icon           : RowCast::nullableString($row['icon'] ?? null),
            isArchived     : RowCast::bool($row['is_archived'] ?? null),
            sortOrder      : RowCast::int($row['sort_order'] ?? null),
            createdAt      : RowCast::string($row['created_at'] ?? null),
            updatedAt      : RowCast::string($row['updated_at'] ?? null),
            groupId        : RowCast::nullableInt($row['group_id'] ?? null),
            archivedAt     : RowCast::nullableString($row['archived_at'] ?? null),
            archiveKind    : RowCast::nullableString($row['archive_kind'] ?? null),
            archiveConnectionId: RowCast::nullableInt($row['archive_connection_id'] ?? null),
            followGroupColor: RowCast::bool($row['follow_group_color'] ?? null),
            followGroupIcon: RowCast::bool($row['follow_group_icon'] ?? null),
            showInMediaPanel: RowCast::bool($row['show_in_media_panel'] ?? 1),
        );
    }
}
