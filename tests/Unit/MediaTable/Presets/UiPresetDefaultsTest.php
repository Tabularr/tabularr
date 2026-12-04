<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\UiPresetDefaults;
use PHPUnit\Framework\TestCase;

/**
 * Only rename ships built-ins. The built-in of a column, filter, or style preset is the
 * `__none__` sentinel.
 * {@see \Tests\Unit\MediaTable\Presets\UiPresetRepositoryTest::testColumnFilterAndStyleSeedNothingBecauseTheirBuiltInIsASentinel}
 * is what holds that.
 */
final class UiPresetDefaultsTest extends TestCase
{
    public function testNothingIsMarkedAsTheDefaultPreset(): void
    {
        // Settings, Media Table names the default preset, so a built-in carries no flag of its own.
        foreach (UiPresetDefaults::systemRenamePresets() as $preset) {
            self::assertSame(['name', 'config_json'], array_keys($preset));
        }
    }

    public function testSystemRenamePresetsIsNonEmptyWithVersionAndRules(): void
    {
        $presets = UiPresetDefaults::systemRenamePresets();

        // At least one MUST exist: unlike column and filter, the bulk-rename dialog has no
        // built-in fallback of its own.
        self::assertNotEmpty($presets);

        $preset = $presets[0];
        self::assertArrayHasKey('name', $preset);
        self::assertIsString($preset['name']);

        $config = $preset['config_json'];
        self::assertIsArray($config);
        self::assertSame(1, $config['version']);
        self::assertSame('current_name', $config['mode']);
        self::assertArrayHasKey('rules', $config);
        self::assertIsArray($config['rules']);
        self::assertNotEmpty($config['rules']);

        $names = [];
        foreach ($presets as $row) {
            $name = $row['name'] ?? null;
            self::assertIsString($name);
            $names[] = $name;
        }
        self::assertSame(
            ['Scene cleanup', 'TRaSH Standard', 'TRaSH Daily', 'TRaSH Anime', 'TRaSH Movie'],
            $names,
        );
        foreach (array_slice($presets, 1) as $trash) {
            $trashConfig = $trash['config_json'] ?? null;
            self::assertIsArray($trashConfig);
            self::assertSame('template', $trashConfig['mode'] ?? null);
            self::assertNotSame('', $trashConfig['template'] ?? '');
        }
        foreach ($presets as $preset) {
            $presetConfig = $preset['config_json'];
            self::assertIsArray($presetConfig);
            self::assertSame(1, $presetConfig['version'] ?? null);
            $rules = $presetConfig['rules'] ?? null;
            self::assertIsArray($rules);
            self::assertTrue($rules['cleanup_problematic_chars'] ?? false);
            self::assertSame('-', $rules['cleanup_problematic_replacement'] ?? null);
            self::assertTrue($rules['cleanup_collapse_spaces'] ?? false);
            self::assertTrue($rules['cleanup_trim'] ?? false);
        }
    }
}
