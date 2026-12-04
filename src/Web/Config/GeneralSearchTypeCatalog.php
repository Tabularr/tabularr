<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Config\Model\MediaKind;
use App\Web\Presenters\MediaKindIcons;

/**
 * Single vocabulary for the entity types offered by the app-wide search.
 *
 * A title's type is its kind's `media_titles.kind` spelling, and an entry's type is its kind's
 * entry search type, both read from {@see MediaKind}. An artist, a person, and a file are not
 * kinds and keep their own types.
 */
final class GeneralSearchTypeCatalog
{
    /** Last-used type filter in app_settings. {@see \App\Config\SettingsRegistry} owns the default. */
    public const string SETTING_KEY = 'ui.top_search_types';

    /** The type of an album artist, which spans that artist's albums. */
    public const string ARTIST = 'artist';

    /** The type of a person credited on a title or an entry. */
    public const string PERSON = 'person';

    /** The type of one live file, found by its filename. */
    public const string FILE = 'file';

    /**
     * Every type in catalog order, the order the stored filter keeps.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_column(self::options(), 'value');
    }

    /**
     * Options consumed by the shared multi-select combobox in the top bar, in the order it lists
     * them: the titles, the artists, and the people first, then the episodes, the tracks, and the
     * files, which add the most results and are off on a new install.
     *
     * @return list<array{value: string, label: string, icon: string}>
     */
    public static function options(): array
    {
        return [
            self::titleOption(MediaKind::Movie),
            self::titleOption(MediaKind::Series),
            self::titleOption(MediaKind::Music),
            ['value' => self::ARTIST, 'label' => 'Artists', 'icon' => Icon::ArtistType->classes()],
            ['value' => self::PERSON, 'label' => 'People', 'icon' => Icon::PersonType->classes()],
            ...self::entryOption(MediaKind::Series),
            ...self::entryOption(MediaKind::Music),
            ['value' => self::FILE, 'label' => 'Files', 'icon' => Icon::FileType->classes()],
        ];
    }

    /**
     * The types that name a title, one per kind.
     *
     * @return list<string>
     */
    public static function titleTypes(): array
    {
        return array_map(static fn(MediaKind $kind): string => $kind->titleKind(), MediaKind::cases());
    }

    /**
     * The types that name one entry of a title, one per kind that has entries.
     *
     * @return list<string>
     */
    public static function entryTypes(): array
    {
        return array_values(array_filter(array_map(
            static fn(MediaKind $kind): ?string => $kind->entrySearchType(),
            MediaKind::cases(),
        )));
    }

    /** The kind of the title a title type names, or null for any other type. */
    public static function titleKindOf(string $type): ?MediaKind
    {
        return MediaKind::fromTitleKind($type);
    }

    /** The kind of the title whose entry an entry type names, or null for any other type. */
    public static function entryKindOf(string $type): ?MediaKind
    {
        return MediaKind::fromEntrySearchType($type);
    }

    /**
     * Parse a comma-separated request value while dropping unknown types.
     *
     * A null value means the control was not sent and preserves the default of
     * all types. An explicitly empty value means the user unchecked every type.
     *
     * @return list<string>
     */
    public static function parse(?string $raw): array
    {
        if ($raw === null) {
            return self::all();
        }

        $requested = array_filter(
            array_map('trim', explode(',', $raw)),
            static fn(string $value): bool => $value !== '',
        );

        return array_values(array_filter(
            self::all(),
            static fn(string $type): bool => in_array($type, $requested, true),
        ));
    }

    /**
     * Canonical stored form of a request value: catalog order, comma-separated,
     * unknown types dropped. An empty string means every type is off.
     */
    public static function toStoredValue(string $raw): string
    {
        return implode(',', self::parse($raw));
    }

    /** The singular name of one hit of this type, or `Media` for a type the catalog lacks. */
    public static function label(string $type): string
    {
        $titleKind = self::titleKindOf($type);
        if ($titleKind !== null) {
            return $titleKind->titleLabel();
        }

        return self::entryKindOf($type)?->memberTerm() ?? match ($type) {
            self::ARTIST => 'Artist',
            self::PERSON => 'Person',
            self::FILE => 'File',
            default => 'Media',
        };
    }

    public static function icon(string $type): string
    {
        foreach (self::options() as $option) {
            if ($option['value'] === $type) {
                return $option['icon'];
            }
        }

        return Icon::UnknownType->classes();
    }

    /** @return array{value: string, label: string, icon: string} */
    private static function titleOption(MediaKind $kind): array
    {
        return [
            'value' => $kind->titleKind(),
            'label' => $kind->titlePluralLabel(),
            'icon' => MediaKindIcons::title($kind)->classes(),
        ];
    }

    /**
     * The option for one entry of this kind, or none when the kind has no entries.
     *
     * @return list<array{value: string, label: string, icon: string}>
     */
    private static function entryOption(MediaKind $kind): array
    {
        $type = $kind->entrySearchType();
        $term = $kind->memberTerm();
        $icon = MediaKindIcons::entry($kind);
        if ($type === null || $term === null || $icon === null) {
            return [];
        }

        return [['value' => $type, 'label' => $term . 's', 'icon' => $icon->classes()]];
    }
}
