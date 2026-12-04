<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Defines the built-in system presets seeded into ui_presets on first boot. They carry
 * is_system=1 in the database and the user cannot delete them.
 *
 * Column, filter, and style have no entry here. A built-in is not a saved preset. It is what
 * the browser shows when the user has saved nothing, and the `__none__` sentinel already
 * expresses that: "Default" for columns, from
 * {@see MediaColumnReferenceCatalog::defaultColumnConfigs()} and resolved in
 * MediaTableContextResolver, "Show All" for filters, and "None" for styles. Seeding a row for
 * one of them gives a fresh install an undeletable entry the user never created, and a second
 * default authority racing its setting in Settings, Media Table.
 *
 * Rename keeps its own because they are useful recipes, and its dialog has no fallback.
 */
class UiPresetDefaults
{
    /**
     * The four layouts from trash-guides.info, copied verbatim.
     *
     * Standard, Daily and Anime are the Sonarr page's Episode Format tabs. Movie is the
     * Radarr page's Plex (IMDb) tab rather than its Standard tab, because Standard writes
     * the edition as `{{Edition Tags}}`, a pair of escaped braces this engine renders as
     * the literal text. The Plex form spells the same field `{edition-{Edition Tags}}`,
     * which the engine resolves.
     *
     * `{[Custom Formats]}{[Quality Full]}` is two separately wrapped tokens on purpose. An
     * install with no Servarr-included custom formats drops the whole first wrap, where a
     * shared `[{Custom Formats} {Quality Full}]` bracket would keep it and leave the
     * leading space inside: `[ WEBDL-1080p]`.
     *
     * Retrieved 2026-09-19. The guide revises these, so a copy is dated rather than
     * assumed current.
     */
    public const string TRASH_STANDARD = '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    public const string TRASH_DAILY = '{Series CleanTitleWithoutYear} {(Series Year)} - {Air-Date} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    public const string TRASH_ANIME = '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {absolute:000} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{MediaInfo AudioLanguages}{[MediaInfo VideoDynamicRangeType]}[{Mediainfo VideoCodec }{MediaInfo VideoBitDepth}bit]{-Release Group}';

    public const string TRASH_MOVIE = '{Movie CleanTitle} {(Release Year)} {imdb-{ImdbId}} - {edition-{Edition Tags}} {[MediaInfo 3D]}{[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    /**
     * System rename presets for the bulk-rename dialog.
     *
     * At least one system preset has to exist. Unlike column and filter, the bulk-rename
     * dialog has no built-in fallback of its own, so an empty list here leaves it with
     * nothing to offer on a fresh install.
     *
     * The rules are the stored `{version, rules}` shape, a partial form-keyed map whose
     * omitted keys load as their neutral value. It is not marked default, because the
     * dialog opens on its no-preset entry.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function systemRenamePresets(): array
    {
        $thenRow = [
            'cleanup_problematic_chars' => true,
            'cleanup_problematic_replacement' => '-',
            'cleanup_collapse_spaces' => true,
            'cleanup_trim' => true,
        ];

        return [
            [
                'name'        => 'Scene cleanup',
                'config_json' => [
                    'version' => 1,
                    'mode'    => 'current_name',
                    'rules'   => [
                        'find'                    => '.',
                        'replace_with'            => ' ',
                        'cleanup_problematic_chars' => true,
                        'cleanup_problematic_replacement' => '-',
                        'cleanup_collapse_spaces' => true,
                        'cleanup_trim'            => true,
                    ],
                ],
            ],
            self::trashPreset('TRaSH Standard', self::TRASH_STANDARD, $thenRow),
            self::trashPreset('TRaSH Daily', self::TRASH_DAILY, $thenRow),
            self::trashPreset('TRaSH Anime', self::TRASH_ANIME, $thenRow),
            self::trashPreset('TRaSH Movie', self::TRASH_MOVIE, $thenRow),
        ];
    }

    /**
     * @param array<string, mixed> $rules
     * @return array{name: string, config_json: array<string, mixed>}
     */
    private static function trashPreset(string $name, string $template, array $rules): array
    {
        return [
            'name'        => $name,
            'config_json' => [
                'version'  => 1,
                'mode'     => 'template',
                'template' => $template,
                'rules'    => $rules,
            ],
        ];
    }
}
