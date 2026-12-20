<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Config\Model\NamingFormat;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Defines the built-in system presets seeded into ui_presets on first boot. They carry
 * is_system=1 in the database and the user cannot delete them.
 *
 * Column, filter, and style have no entry here. A built-in is not a saved preset. It is what
 * the browser shows when the user has saved nothing, and the `__none__` sentinel already
 * expresses that: "Built-In Columns" for columns, from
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
     * The four layouts from trash-guides.info, which {@see NamingFormat} keeps, because the
     * File Naming page's Naming Formats start from the same ones.
     */
    public const string TRASH_STANDARD = NamingFormat::TRASH_STANDARD;

    public const string TRASH_DAILY = NamingFormat::TRASH_DAILY;

    public const string TRASH_ANIME = NamingFormat::TRASH_ANIME;

    public const string TRASH_MOVIE = NamingFormat::TRASH_MOVIE;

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
