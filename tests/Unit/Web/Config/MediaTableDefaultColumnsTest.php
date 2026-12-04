<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The built-in media-table layout is named twice, in two languages, and the two are
 * supposed to be the same layout.
 *
 * PHP owns what a fresh install renders. {@see MediaColumnReferenceCatalog::defaultColumnKeys()},
 * resolved for the `__none__` built-in in {@see \App\Web\Services\MediaTableContextResolver}.
 * JavaScript owns what the column builder's "New preset" opens on
 * (`defaultNewPresetBuilderColumns()` in `web/assets/js/app/column-builder.js`). They drifted
 * once already: the table shipped title / container / duration while New preset offered
 * filename / extension / size / mtime, so pressing "New preset" on the default view redrew
 * the table into a layout the user had not asked for and could not get back by hand.
 *
 * Neither side fails on its own. Both lists are valid column keys. So nothing but this
 * test notices.
 */
final class MediaTableDefaultColumnsTest extends TestCase
{
    private const string JS_COLUMN_BUILDER = 'web/assets/js/app/column-builder.js';

    /**
     * The layout itself, spelled out rather than derived: a test that reads the value it
     * asserts would accept any future edit to either side.
     */
    public function testTheBuiltInLayoutIsTheFileNameYearResolutionCodecTypeSizeAndDate(): void
    {
        self::assertSame(
            ['file.filename', 'title.release_year', 'video.resolution', 'video.format', 'file.file_type', 'file.file_size', 'file.file_mtime'],
            MediaColumnReferenceCatalog::defaultColumnKeys(),
        );
    }

    /** The year and the codec show the names a person looks for, which their catalog labels are not. */
    public function testTheYearAndTheCodecCarryTheirOwnNames(): void
    {
        $labels = array_column(MediaColumnReferenceCatalog::defaultColumnConfigs(), 'label', 'key');

        self::assertSame('Year', $labels['title.release_year'] ?? null);
        self::assertSame('Video Codec', $labels['video.format'] ?? null);
        self::assertSame('File Type', $labels['file.file_type'] ?? null);
        self::assertSame($labels, $this->javaScriptNewPresetLabels(), 'The column builder names the default columns as the table does.');
    }

    /** Only the leftmost column is pinned; pinning is contiguous from the left. */
    public function testOnlyTheFilenameColumnIsPinned(): void
    {
        $pinned = [];
        foreach (MediaColumnReferenceCatalog::defaultColumnConfigs() as $column) {
            if (($column['pinned'] ?? false) === true) {
                $pinned[] = $column['key'];
            }
        }

        self::assertSame(['file.filename'], $pinned);
    }

    /** Every default key is a column the catalog knows, so none renders as a blank slot. */
    public function testEveryDefaultKeyExistsInTheCatalog(): void
    {
        $known = MediaColumnReferenceCatalog::columns();

        foreach (MediaColumnReferenceCatalog::defaultColumnKeys() as $key) {
            self::assertArrayHasKey($key, $known, $key . ' is not a column this catalog declares.');
        }
    }

    /** PHP's built-in layout and the column builder's "New preset" are one layout. */
    public function testTheColumnBuilderStartsANewPresetOnTheSameLayout(): void
    {
        self::assertSame(
            MediaColumnReferenceCatalog::defaultColumnKeys(),
            $this->javaScriptNewPresetKeys(),
            'The media table\'s built-in layout and the column builder\'s "New preset" have drifted.',
        );
    }

    /**
     * The labels the JS literal gives, by key, with a column that names none taking its catalog label.
     *
     * @return array<string, string>
     */
    private function javaScriptNewPresetLabels(): array
    {
        $labels = [];
        foreach ($this->javaScriptNewPresetEntries() as $entry) {
            $key = preg_match('/key:\s*"([^"]+)"/', $entry, $k) === 1 ? $k[1] : '';
            $label = preg_match('/label:\s*"([^"]+)"/', $entry, $l) === 1 ? $l[1] : Cast::toString(MediaColumnReferenceCatalog::columns()[$key]['label'] ?? '');
            $labels[$key] = $label;
        }

        return $labels;
    }

    /**
     * Each `normalizeBuilderColumn({...})` argument of the JS literal.
     *
     * @return list<string>
     */
    private function javaScriptNewPresetEntries(): array
    {
        preg_match_all('/normalizeBuilderColumn\(\{([^}]*)\}\)/', $this->javaScriptNewPresetBody(), $entries);

        return $entries[1];
    }

    /**
     * Reads the keys out of the JS literal rather than importing it. This suite has no JS
     * runtime, and the point is to catch an edit to that function, which parsing it does.
     *
     * @return list<string>
     */
    private function javaScriptNewPresetKeys(): array
    {
        preg_match_all('/key:\s*"([^"]+)"/', $this->javaScriptNewPresetBody(), $keys);
        self::assertNotSame([], $keys[1], 'No column keys parsed out of defaultNewPresetBuilderColumns().');

        return $keys[1];
    }

    /** The body of `defaultNewPresetBuilderColumns()`. */
    private function javaScriptNewPresetBody(): string
    {
        $path = dirname(__DIR__, 4) . '/' . self::JS_COLUMN_BUILDER;
        $source = file_get_contents($path);
        self::assertIsString($source, self::JS_COLUMN_BUILDER . ' is unreadable.');

        $matched = preg_match(
            '/function defaultNewPresetBuilderColumns\(\)\s*\{(.+?)\n\}/s',
            $source,
            $function,
        );
        self::assertSame(
            1,
            $matched,
            'defaultNewPresetBuilderColumns() was not found in ' . self::JS_COLUMN_BUILDER . '.',
        );

        return $function[1];
    }
}
