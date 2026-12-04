<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Config\Model\MediaKind;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\ColumnPresetCheck;
use App\MediaTable\Presets\ColumnShowsFor;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaTable/Presets/ColumnShowsFor.php
 *
 * A marked column shows only in a view whose library paths can hold its kind of file, the mark
 * survives a preset's normalizing and import, and every column preset Tabularr ships marks each
 * of its video and music columns.
 */
final class ColumnShowsForTest extends TestCase
{
    private const array COLUMNS = [
        ['key' => 'file.filename'],
        ['key' => 'video.format', 'shows_for' => 'video'],
        ['key' => 'music.album', 'shows_for' => 'music'],
        ['key' => 'audio.format', 'shows_for' => 'sound'],
    ];

    public function testAMarkedColumnShowsWhereAPathCanHoldItsKind(): void
    {
        $keys = self::keysShownIn(...);

        self::assertSame(['file.filename', 'music.album', 'audio.format'], $keys([MediaKind::Music]));
        self::assertSame(['file.filename', 'video.format', 'audio.format'], $keys([MediaKind::Series, MediaKind::Movie]));
        self::assertSame(['file.filename', 'video.format', 'music.album', 'audio.format'], $keys([MediaKind::Music, MediaKind::Movie]));
        self::assertSame(['file.filename', 'video.format', 'music.album', 'audio.format'], $keys([null]));
        self::assertSame(['file.filename', 'video.format', 'music.album', 'audio.format'], $keys([MediaKind::Music, null]));
        self::assertSame(['file.filename', 'video.format', 'music.album', 'audio.format'], $keys([]));
    }

    /**
     * @param list<MediaKind|null> $kinds
     * @return list<mixed>
     */
    private static function keysShownIn(array $kinds): array
    {
        return array_column(ColumnShowsFor::shown(self::COLUMNS, $kinds), 'key');
    }

    public function testTheMarkSurvivesNormalizingAndImportAndAnUnknownMarkDoesNot(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns(self::COLUMNS);
        self::assertSame([null, 'video', 'music', null], array_map(static fn(array $column): mixed => $column['shows_for'] ?? null, $normalized));

        $imported = ColumnPresetCheck::forImport([['key' => 'video.format', 'shows_for' => 'video']]);
        self::assertTrue($imported->isSuccess());
        self::assertSame([], $imported->getValue()['notes']);
        self::assertSame('video', $imported->getValue()['columns'][0]['shows_for'] ?? null);
    }

    public function testDefaultMarksItsVideoColumns(): void
    {
        $marks = [];
        foreach (MediaColumnReferenceCatalog::defaultColumnConfigs() as $column) {
            $marks[(string) $column['key']] = $column['shows_for'] ?? null;
        }

        self::assertSame('video', $marks['video.resolution'] ?? null);
        self::assertSame('video', $marks['video.format'] ?? null);
        self::assertSame(['video.resolution', 'video.format'], array_keys(array_filter($marks)));
    }

    /** Every shipped column preset marks each column of a video or music value, and no other. */
    public function testEveryShippedColumnPresetMarksItsVideoAndMusicColumns(): void
    {
        $files = glob(dirname(__DIR__, 4) . '/web/assets/templates/column/*.json');
        self::assertIsArray($files);
        self::assertNotEmpty($files);
        $marked = 0;
        foreach ($files as $file) {
            $template = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($template);
            self::assertIsArray($template['config']);
            foreach ($template['config'] as $column) {
                self::assertIsArray($column);
                self::assertIsString($column['key']);
                $key = $column['key'];
                self::assertSame(ColumnShowsFor::forShippedColumn($key), $column['shows_for'] ?? null, basename($file) . ': ' . $key);
                $marked += isset($column['shows_for']) ? 1 : 0;
            }
        }
        self::assertGreaterThan(40, $marked);
    }
}
