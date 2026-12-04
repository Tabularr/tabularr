<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/export-column-presets.php';

/**
 * `tools/export-column-presets.php` writes presets the column builder imports unchanged, and
 * together they hold every column the builder offers.
 */
final class ColumnPresetExportTest extends TestCase
{
    protected function setUp(): void
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    public function testEveryPresetIsAColumnPresetTheSaveKeepsUnchanged(): void
    {
        $presets = column_presets_by_source();
        self::assertNotSame([], $presets);

        foreach ($presets as $file => $preset) {
            self::assertSame('column', $preset['preset_type'], $file);
            self::assertSame(1, $preset['version'], $file);
            self::assertSame(column_preset_file_name($preset['name']), $file);
            self::assertSame($preset['config'], MediaColumnReferenceCatalog::normalizePresetColumns($preset['config'], false), $file);
            self::assertSame('file.filename', $preset['config'][0]['key'], $file);
            self::assertTrue($preset['config'][0]['pinned'], $file);
        }
    }

    public function testEachSourceHasOnePresetHoldingEveryColumnItOffers(): void
    {
        $byName = [];
        foreach (column_presets_by_source() as $preset) {
            $byName[$preset['name']] = array_column($preset['config'], 'key');
        }

        $groups = MediaColumnReferenceCatalog::groupedBuilderOptions();
        self::assertCount(count($groups), $byName);
        foreach ($groups as $group) {
            $keys = $byName['All ' . Cast::toString($group['label'] ?? '') . ' Columns'] ?? null;
            self::assertIsArray($keys, Cast::toString($group['key'] ?? ''));
            foreach (Cast::toList($group['options'] ?? []) as $option) {
                self::assertContains(Cast::toStringKeyedArray($option)['column_key'] ?? null, $keys);
            }
        }
        self::assertContains('plex_title.genres', $byName['All Plex Title Columns'] ?? []);
    }

    public function testTheFileNameMatchesTheColumnBuildersExport(): void
    {
        self::assertSame('column-preset-all-plex-title-columns.json', column_preset_file_name('All Plex Title Columns'));
        self::assertSame('column-preset-all-season-disc-columns.json', column_preset_file_name('All Season / Disc Columns'));
    }
}
