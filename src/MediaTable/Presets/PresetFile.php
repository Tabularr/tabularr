<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Database\Migration\PresetShapes;

/**
 * The file Export writes of a column, filter, or style preset. {@see PresetFileReader} reads one.
 *
 * @phpstan-type PresetFileHead array{version: int, made_with: string, preset_type: string}
 * @phpstan-type PresetFileArray array{version: int, made_with: string, preset_type: string, name: string, description?: string, category?: string, words?: string, source?: array{id: string, author: string, license: string, number: int, changed: bool, link?: string}, config: array<int|string, mixed>}
 */
final class PresetFile
{
    private function __construct() {}

    /**
     * What a file says before its name and its config.
     *
     * @param string|null $madeWith The version of the app it was made with, or null for this one.
     * @return PresetFileHead
     */
    public static function head(string $kind, ?string $madeWith = null): array
    {
        return [
            'version'        => (new PresetShapes())->version($kind),
            PresetMaker::KEY => $madeWith ?? PresetMaker::ofThisApp(),
            'preset_type'    => $kind,
        ];
    }

    /**
     * @param array<int|string, mixed> $config
     * @param string|null $madeWith The version of the app it was made with, or null for this one.
     * @param string $description The preset's own description, which follows its name, or empty for none.
     * @return PresetFileArray
     */
    public static function of(string $kind, string $name, array $config, ?string $madeWith = null, string $description = ''): array
    {
        return self::head($kind, $madeWith) + ['name' => $name] + ($description === '' ? [] : ['description' => $description]) + ['config' => $config];
    }

    /**
     * The file with where its preset came from: its words after its name, and its source before its
     * config, so a reader meets what the preset is before the rules. A preset made here has none. The
     * preset's own description, when it has one, stands in the file over the one its source came with.
     *
     * @param PresetFileArray $file
     * @return PresetFileArray
     */
    public static function withSource(array $file, ?PresetSource $source): array
    {
        if ($source === null) {
            return $file;
        }
        $config = $file['config'];
        unset($file['config']);
        $words = $source->wordsForFile();
        if (($file['description'] ?? '') !== '') {
            unset($words['description']);
        }

        return [...$file, ...$words, PresetSource::KEY => $source->forFile(), 'config' => $config];
    }
}
