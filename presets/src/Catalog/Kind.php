<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * The kinds of preset, with the words the pages use for them. A tag set belongs to the Title Tags
 * page of the app rather than to the Media Table.
 */
enum Kind: string
{
    case Column = 'column';
    case Filter = 'filter';
    case Style = 'style';
    case TagSet = 'tag_set';

    /** The kind of one preset, as its chip says it. */
    public function label(): string
    {
        return match ($this) {
            self::Column => 'Columns',
            self::Filter => 'Filter',
            self::Style  => 'Style',
            self::TagSet => 'Tag Set',
        };
    }

    /** The kind as the list names its presets, and as the app names the list above the table. */
    public function plural(): string
    {
        return match ($this) {
            self::Column => 'Columns',
            self::Filter => 'Filters',
            self::Style  => 'Styles',
            self::TagSet => 'Tag Sets',
        };
    }

    /** The name of a preset's file, as the app's own Export names it. */
    public function fileName(string $slug): string
    {
        return $this === self::TagSet ? 'tag-set-' . $slug . '.json' : $this->value . '-preset-' . $slug . '.json';
    }

    /** The kind as a class name's part, as `tag-set` for a tag set. */
    public function cssName(): string
    {
        return str_replace('_', '-', $this->value);
    }

    /** Whether the kind is one the Media Table draws, which a tag set is not. */
    public function isTablePreset(): bool
    {
        return $this !== self::TagSet;
    }
}
