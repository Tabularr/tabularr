<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaInfo\VideoResolution;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaColumnReferenceCatalogTest extends TestCase
{
    /**
     * The filter types a column displays unchanged, because the row presenter renders a
     * display type of the same name.
     *
     * @var list<string>
     */
    private const array FILTER_TYPES_THAT_ARE_DISPLAY_TYPES = [
        'bitrate', 'boolean', 'bytes', 'decimal', 'filename', 'fps', 'integer', 'ratio',
        'resolution', 'seconds', 'text', 'unix_timestamp',
    ];

    public function testPresetDecorationTrimsValuesAndKeepsPinningContiguous(): void
    {
        $columns = MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => ' file.filename ', 'column_key' => 'title.title', 'label' => ' Custom ', 'width' => ' 90PX ', 'format' => ' mid_sm ', 'pinned' => '1', 'wrap' => '1', 'sort' => ' DESC '],
            ['column_key' => 'file.file_size', 'format' => 'gb'],
            ['key' => 'title.title', 'pinned' => true, 'enabled' => '0', 'format' => 'gb'],
        ]);
        self::assertSame([
            'key' => 'file.filename', 'label' => 'Custom', 'format' => 'mid_sm', 'width' => '90px',
            'pinned' => true, 'wrap' => true, 'enabled' => true, 'sort' => 'desc',
        ], $columns[0]);
        self::assertSame('gb', $columns[1]['format']);
        self::assertFalse($columns[1]['pinned']);
        self::assertFalse($columns[1]['wrap']);
        self::assertFalse($columns[2]['pinned']);
        self::assertFalse($columns[2]['enabled']);
        self::assertSame('auto', $columns[2]['format']);
        self::assertSame(['file.filename', 'file.file_size'], MediaColumnReferenceCatalog::visibleColumnKeysFromPresetColumns($columns));
        self::assertSame(['file.filename', 'title.title'], MediaColumnReferenceCatalog::sanitizeColumnKeys([' unknown ', ' file.filename ', 'file.filename', 'title.title']));
        $bare = MediaColumnReferenceCatalog::normalizePresetColumns([' title.title ']);
        self::assertSame(['key' => 'title.title', 'label' => 'Title', 'format' => 'auto', 'width' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true], $bare[0]);
    }

    public function testVisibleKeysAndSortIgnoreUnusableRowsWithoutLosingLaterRows(): void
    {
        self::assertSame(['file.filename', 'title.title'], MediaColumnReferenceCatalog::visibleColumnKeysFromPresetColumns([
            ['key' => ''], ['key' => ' file.filename '], ['key' => 'file.filename'],
            ['key' => 'file.file_size', 'enabled' => false], ['key' => 'title.title'],
        ]));
        self::assertSame(MediaColumnReferenceCatalog::defaultColumnKeys(), MediaColumnReferenceCatalog::visibleColumnKeysFromPresetColumns([['key' => 'file.filename', 'enabled' => false]]));
        self::assertSame(['sort' => 'title', 'dir' => 'asc'], MediaColumnReferenceCatalog::presetSort([
            ['key' => 'file.filename', 'sort' => 'sideways'],
            ['key' => 'file.file_size', 'sort' => 'desc', 'enabled' => false],
            ['key' => 'unknown', 'sort' => 'asc'], ['key' => 'title.title', 'sort' => 'asc'],
        ]));
    }

    public function testDefaultColumnsKeepTheirNamesAndOnlyPinTheFilename(): void
    {
        self::assertSame(['file.filename', 'title.release_year', 'video.resolution', 'video.format', 'file.file_type', 'file.file_size', 'file.file_mtime'], MediaColumnReferenceCatalog::defaultColumnKeys());
        $defaults = MediaColumnReferenceCatalog::defaultColumnConfigs();
        self::assertCount(7, $defaults);
        self::assertSame(['Filename', 'Year', 'Resolution', 'Video Codec', 'File Type', 'File Size', 'File Modified'], array_column($defaults, 'label'));
        self::assertSame([true, false, false, false, false, false, false], array_column($defaults, 'pinned'));
        self::assertSame(['file'], MediaColumnReferenceCatalog::requiredGroupsForKeys(['file.filename', 'file.file_size']));
    }

    public function testCanonicalAbsoluteNumberIsAvailableToAllBuilders(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $filters = MediaTableMetadata::filterFields();

        self::assertSame('Absolute Number', $columns['entry.absolute_number']['label'] ?? null);
        self::assertSame('Absolute Number', $filters['entry.absolute_number']['label'] ?? null);
        self::assertSame('integer', $filters['entry.absolute_number']['type'] ?? null);
    }

    public function testEveryColumnWithAFilterDeclarationTakesItsLabelAndDisplayType(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $filters = MediaTableMetadata::filterFields();
        $declared = array_intersect_key($columns, $filters);

        self::assertGreaterThan(500, count($declared), 'The guard inspected too few columns.');
        self::assertSame([], self::declarationMismatches($columns, $filters));
    }

    public function testTheDeclarationGuardReportsAPlantedLabelAndDisplayTypeDrift(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $filters = MediaTableMetadata::filterFields();
        $columns['release.proper']['label'] = 'Proper Flag';
        $columns['release.repack']['display'] = ['type' => 'text'];

        self::assertSame([
            'release.proper: label "Proper Flag", declared "Proper"',
            'release.repack: display type "text", declared "boolean"',
        ], self::declarationMismatches($columns, $filters));
    }

    public function testEveryDisplayTypeExceptionNamesADeclaredColumnWhoseTypeDiffers(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $filters = MediaTableMetadata::filterFields();

        self::assertNotSame([], MediaColumnReferenceCatalog::DISPLAY_TYPE_EXCEPTIONS);
        foreach (MediaColumnReferenceCatalog::DISPLAY_TYPE_EXCEPTIONS as $key => $displayType) {
            self::assertArrayHasKey($key, $columns, "{$key} is not a column.");
            self::assertArrayHasKey($key, $filters, "{$key} has no filter declaration.");
            self::assertNotSame(
                Cast::toString($filters[$key]['type'] ?? ''),
                $displayType,
                "{$key} displays its declared type, so the exception is redundant.",
            );
        }
    }

    public function testEveryColumnIsOfferedByTheFilterAndStyleBuilders(): void
    {
        $columnOnly = array_keys(array_diff_key(MediaColumnReferenceCatalog::columns(), MediaTableMetadata::filterFields()));

        self::assertSame([], $columnOnly);
    }

    public function testReleaseFlagsDisplayAsBooleansAndMediaServerArtistsReadArtist(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        self::assertSame('boolean', self::displayTypeOf($columns['release.proper'] ?? []));
        self::assertSame('boolean', self::displayTypeOf($columns['release.repack'] ?? []));
        foreach (['plex_title', 'jellyfin_title', 'emby_title'] as $group) {
            self::assertSame('Artist', $columns[$group . '.artist_title']['label'] ?? null);
        }
    }

    /**
     * Each column whose label or display type departs from its filter declaration.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, array<string, mixed>> $filters
     * @return list<string>
     */
    private static function declarationMismatches(array $columns, array $filters): array
    {
        $mismatches = [];
        foreach (array_intersect_key($columns, $filters) as $key => $column) {
            $declaredLabel = Cast::toString($filters[$key]['label'] ?? '');
            $label = Cast::toString($column['label'] ?? '');
            if ($label !== $declaredLabel) {
                $mismatches[] = "{$key}: label \"{$label}\", declared \"{$declaredLabel}\"";
            }

            $declaredType = Cast::toString($filters[$key]['type'] ?? '');
            $displayType = self::displayTypeOf($column);
            $exception = MediaColumnReferenceCatalog::DISPLAY_TYPE_EXCEPTIONS[$key] ?? null;
            $expected = $exception ?? $declaredType;
            if ($displayType !== $expected) {
                $mismatches[] = "{$key}: display type \"{$displayType}\", declared \"{$expected}\"";
            }
            if ($exception === null && !in_array($declaredType, self::FILTER_TYPES_THAT_ARE_DISPLAY_TYPES, true)) {
                $mismatches[] = "{$key}: declared type \"{$declaredType}\" is no display type and has no exception";
            }
        }

        return $mismatches;
    }

    /** @param array<string, mixed> $column */
    private static function displayTypeOf(array $column): string
    {
        $display = is_array($column['display'] ?? null) ? $column['display'] : [];

        return Cast::toString($display['type'] ?? '');
    }

    public function testEveryColumnHasABoundedAutoRangeStartingAtItsCuratedWidth(): void
    {
        foreach (MediaColumnReferenceCatalog::columns() as $key => $metadata) {
            $defaultWidth = Cast::toString($metadata['default_width'] ?? '');
            $maximumWidth = Cast::toString($metadata['auto_max_width'] ?? '');

            self::assertMatchesRegularExpression('/^\d+px$/', $defaultWidth, "Invalid Auto starting width for {$key}.");
            self::assertMatchesRegularExpression('/^\d+px$/', $maximumWidth, "Invalid Auto maximum width for {$key}.");
            self::assertGreaterThanOrEqual(
                (int) $defaultWidth,
                (int) $maximumWidth,
                "Auto maximum width is smaller than its starting width for {$key}.",
            );
        }
    }

    /**
     * A Codec ID is about twice as long as a format, such as S_TEXT/UTF8 against UTF-8, so every
     * Codec ID column holds about three of a file's subtitle codec IDs in Auto, while a format
     * holds about two.
     */
    public function testEveryCodecIdColumnStartsAt120AndGrowsTo300InAuto(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['video', 'audio', 'text'] as $type) {
            self::assertSame(['120px', '300px'], [$columns[$type . '.codec_id']['default_width'] ?? null, $columns[$type . '.codec_id']['auto_max_width'] ?? null], $type);
        }
    }

    public function testAutoRangesLeaveMoreRoomForCompactMultiValueAndPathColumns(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        self::assertSame('30px', $columns['general.audio_count']['default_width'] ?? null);
        self::assertSame('90px', $columns['general.audio_count']['auto_max_width'] ?? null);
        self::assertSame('120px', $columns['audio.codec_id']['default_width'] ?? null);
        self::assertSame('300px', $columns['audio.codec_id']['auto_max_width'] ?? null);
        self::assertSame('90px', $columns['audio.format']['default_width'] ?? null);
        self::assertSame('220px', $columns['audio.format']['auto_max_width'] ?? null);
        self::assertSame('120px', $columns['audio.channel_layout']['default_width'] ?? null);
        self::assertSame('300px', $columns['audio.channel_layout']['auto_max_width'] ?? null);
        self::assertSame('600px', $columns['file.file_path']['default_width'] ?? null);
        self::assertSame('1080px', $columns['file.file_path']['auto_max_width'] ?? null);
    }

    /**
     * The Next Episode column holds its longest text, such as "S02E13 on Dec 13, 2026" under the
     * Local Format of Settings, which a browser draws about 150 pixels wide in the cell's font, so
     * a column of 160 pixels with its padding cut the day.
     */
    public function testTheNextEpisodeColumnHoldsItsDayInEveryDateFormat(): void
    {
        self::assertSame('220px', MediaColumnReferenceCatalog::columns()['title.next_episode']['default_width'] ?? null);
    }

    public function testFixedWidthOptionLabelsStateTheirExactPixelWidths(): void
    {
        $options = (array) (MediaColumnReferenceCatalog::columns()['file.filename']['width_options'] ?? []);

        self::assertSame('Auto', $options['auto'] ?? null);
        self::assertSame('30 px', $options['30px'] ?? null);
        self::assertSame('90 px', $options['90px'] ?? null);
        self::assertSame('160 px', $options['160px'] ?? null);
        self::assertSame('300 px', $options['300px'] ?? null);
        self::assertSame('600 px', $options['600px'] ?? null);
        self::assertSame('Fit content', $options['max-content'] ?? null);
    }

    /** A width is stored as `auto`, `max-content` or a pixel width, and nothing else reads as one. */
    public function testNormalizeWidthHoldsOnlyTheStoredSpellings(): void
    {
        self::assertSame('auto', MediaColumnReferenceCatalog::normalizeWidth(''));
        self::assertSame('auto', MediaColumnReferenceCatalog::normalizeWidth(' Auto '));
        self::assertSame('max-content', MediaColumnReferenceCatalog::normalizeWidth('max-content'));
        self::assertSame('160px', MediaColumnReferenceCatalog::normalizeWidth('160px'));
        self::assertSame('45.5px', MediaColumnReferenceCatalog::normalizeWidth('45.5PX'));
        foreach (['medium', 'extra-large', 'xl', 'fit-content', 'fit content', '160', '160 px', 'gibberish'] as $width) {
            self::assertSame('auto', MediaColumnReferenceCatalog::normalizeWidth($width), $width);
        }
    }

    /**
     * The column-builder group headings and the filter-builder
     * group headings must agree and no heading may leak a raw group key.
     */
    public function testGroupLabelsAgreeAcrossBuilders(): void
    {
        $columnLabels = [];
        foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
            /** @var array{key?: string, label?: string} $group */
            $columnLabels[$group['key'] ?? ''] = $group['label'] ?? '';
        }

        $filterLabels = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            /** @var array{group?: string, label?: string} $group */
            $filterLabels[$group['group'] ?? ''] = $group['label'] ?? '';
        }

        foreach ($columnLabels as $key => $label) {
            // No raw key leaks (a raw key still contains an underscore).
            self::assertStringNotContainsString('_', $label, "Group '{$key}' label leaked a raw key: {$label}");
            // Both builders label a shared group identically.
            if (isset($filterLabels[$key])) {
                self::assertSame($filterLabels[$key], $label, "Column/filter builder labels disagree for group '{$key}'.");
            }
        }

        self::assertSame('Season / Disc', $columnLabels['volume'] ?? '');
        self::assertSame('Episode / Track', $columnLabels['entry'] ?? '');
        self::assertSame('Media Manager Episode / Track', $columnLabels['mediamanager_entry'] ?? '');
        self::assertSame('Plex Episode / Track', $columnLabels['plex_entry'] ?? '');
    }

    public function testNormalizePresetColumnsIgnoresLaterDuplicateKeys(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'file.file_extension', 'pinned' => true],
            ['key' => 'mediamanager_file.quality_name', 'pinned' => true],
            // Duplicate keys that previously overwrote pinned state during rendering.
            ['key' => 'file.filename', 'pinned' => false],
            ['key' => 'file.file_extension', 'pinned' => false],
        ]);

        $this->assertSame(
            ['file.filename', 'file.file_extension', 'mediamanager_file.quality_name'],
            array_map(static fn(array $column): string => (string) ($column['key'] ?? ''), $normalized),
        );
        $this->assertTrue((bool) ($normalized[0]['pinned'] ?? false));
        $this->assertTrue((bool) ($normalized[1]['pinned'] ?? false));
    }

    /**
     * A bare string column key is accepted, and that is deliberate.
     *
     * Rows written before the save path normalized column configurations can contain bare
     * string keys. The `is_string()` branch keeps those stored presets renderable.
     *
     * This test is the tripwire for that. Delete the branch and it goes red. Where without
     * it, deleting the branch is SILENT: every string is dropped, nothing survives, and the
     * default-layout fallback substitutes a table that is not the user's preset while the
     * whole suite stays green.
     */
    public function testABareStringColumnKeyIsAcceptedForImportedConfigs(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns(['file.filename', 'title.title']);

        self::assertSame(
            ['file.filename', 'title.title'],
            array_map(static fn(array $column): string => (string) ($column['key'] ?? ''), $normalized),
            'A bare-string config must render as the preset, not as the default layout.',
        );
        self::assertNotSame(MediaColumnReferenceCatalog::defaultColumnConfigs(), $normalized);
    }

    /** Strings get the same treatment as arrays: unknown keys drop, known ones survive. */
    public function testUnknownBareStringKeysAreDroppedLikeAnyOther(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns(['not_a_column', 'file.filename']);

        self::assertSame(
            ['file.filename'],
            array_map(static fn(array $column): string => (string) ($column['key'] ?? ''), $normalized),
        );
    }

    /**
     * The default-layout fallback is a RENDER-path safety net, and stays on by default.
     *
     * A stored preset whose keys were renamed out of the catalog must still draw a table
     * rather than a zero-column one, so MediaTableContextResolver relies on this. The write
     * path wants the opposite answer. See the two tests below and
     * UiPresetRepositoryTest::testColumnKeysThatAllNormalizeToNothingAreRejected.
     */
    /**
     * A query that names no column, such as the paged ID subquery that orders by the sort
     * alone, projects the file's own columns and joins nothing, whatever the default layout
     * shows. The default layout's Year and Video Codec would join the title and video tables.
     */
    public function testAQueryThatNamesNoColumnReadsOnlyTheFileRow(): void
    {
        self::assertSame(
            ['file.filename', 'file.file_extension', 'file.file_size', 'file.file_mtime'],
            MediaColumnReferenceCatalog::sanitizeColumnKeys([]),
        );
        self::assertSame(['file'], MediaColumnReferenceCatalog::requiredGroupsForKeys([]));
        self::assertSame(['file'], MediaColumnReferenceCatalog::requiredGroupsForKeys(['not_a_column']));
    }

    public function testUnknownKeysFallBackToTheDefaultLayoutByDefault(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => 'not_a_column'],
            ['key' => 'also_gone'],
        ]);

        self::assertNotSame([], $normalized, 'The render path must never receive zero columns.');
        self::assertSame(
            MediaColumnReferenceCatalog::defaultColumnConfigs(),
            $normalized,
            'What lands is the default layout.',
        );
    }

    /** Opted out, the same input normalizes to nothing so a caller can reject it. */
    public function testUnknownKeysNormalizeToNothingWhenTheFallbackIsOptedOut(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns(
            [['key' => 'not_a_column'], ['key' => 'also_gone']],
            fallbackToDefault: false,
        );

        self::assertSame([], $normalized);
    }

    /** Opting out only changes the empty case. Known keys survive either way. */
    public function testOptingOutOfTheFallbackDoesNotChangeAKnownKeyList(): void
    {
        $columns = [['key' => 'file.filename'], ['key' => 'file.file_size']];

        self::assertSame(
            MediaColumnReferenceCatalog::normalizePresetColumns($columns),
            MediaColumnReferenceCatalog::normalizePresetColumns($columns, fallbackToDefault: false),
        );
    }

    /** A preset sorts by one column, so only the first column naming a direction keeps it. */
    public function testOnlyTheFirstSortingColumnKeepsItsSort(): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => 'file.filename'],
            ['key' => 'file.file_size', 'sort' => 'DESC'],
            ['key' => 'title.title', 'sort' => 'asc'],
        ]);

        self::assertSame([null, 'desc', null], array_map(
            static fn(array $column): mixed => $column['sort'] ?? null,
            $normalized,
        ));
        self::assertSame(['sort' => 'size', 'dir' => 'desc'], MediaColumnReferenceCatalog::presetSort($normalized));
    }

    /**
     * A sort is dropped from a hidden column, from one with no sort key, and when the
     * direction is not one. The next eligible column then keeps its own.
     *
     * @param array<string, bool|string> $ineligible
     */
    #[DataProvider('ineligibleSortColumns')]
    public function testASortThatCannotApplyIsDroppedAndTheNextColumnKeepsItsOwn(array $ineligible): void
    {
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns([
            $ineligible,
            ['key' => 'file.file_size', 'sort' => 'asc'],
        ]);

        self::assertArrayNotHasKey('sort', $normalized[0]);
        self::assertSame('asc', $normalized[1]['sort'] ?? null);
    }

    /** @return array<string, array{array<string, bool|string>}> */
    public static function ineligibleSortColumns(): array
    {
        return [
            'hidden column'      => [['key' => 'file.filename', 'sort' => 'asc', 'enabled' => false]],
            'column with no sort key' => [['key' => 'title.title_tags', 'sort' => 'asc']],
            'unknown direction'  => [['key' => 'file.filename', 'sort' => 'sideways']],
        ];
    }

    public function testAPresetWithNoSortDeclaresNone(): void
    {
        self::assertNull(MediaColumnReferenceCatalog::presetSort(
            MediaColumnReferenceCatalog::normalizePresetColumns([['key' => 'file.filename']]),
        ));
    }

    public function testFileGroupBuilderOptionsIncludeFileExtension(): void
    {
        /** @var array<int, array{key: string, options: array<int, array{key: string}>}> $groups */
        $groups = MediaColumnReferenceCatalog::groupedBuilderOptions();
        $fileGroup = null;

        foreach ($groups as $group) {
            /** @var array{key: string, options: array<int, array{key: string}>} $group */
            if ((string) ($group['key'] ?? '') === 'file') {
                $fileGroup = $group;
                break;
            }
        }

        $this->assertIsArray($fileGroup);
        /** @var array{key: string, options: array<int, array{key: string}>} $fileGroup */
        $optionKeys = array_map(
            static fn(array $option): string => (string) ($option['key'] ?? ''),
            (array) ($fileGroup['options'] ?? []),
        );

        $this->assertContains('file_extension', $optionKeys);
    }

    public function testUnixTimestampFormatsIncludeFriendlyAndUsVariants(): void
    {
        /** @var array<string, array{display: array{type: string}, format_options?: array<string, string>}> $columns */
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();
        $mtimeMeta = $columns['file.file_mtime'] ?? null;

        $this->assertIsArray($mtimeMeta);
        $this->assertSame('unix_timestamp', (string) ($mtimeMeta['display']['type'] ?? ''));

        $formatOptions = (array) ($mtimeMeta['format_options'] ?? []);
        $this->assertArrayHasKey('friendly_long', $formatOptions);
        $this->assertArrayHasKey('friendly_short', $formatOptions);
        $this->assertArrayHasKey('us_date', $formatOptions);
        $this->assertArrayHasKey('us_datetime', $formatOptions);
        $this->assertArrayHasKey('iso8601', $formatOptions);
        $this->assertArrayHasKey('rfc2822', $formatOptions);
    }

    public function testFileAddedColumnUsesDateDisplayAndEpochSelectExpression(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();
        $createdAtMeta = $columns['file.created_at'] ?? null;

        $this->assertIsArray($createdAtMeta);
        $this->assertSame('File Added', (string) ($createdAtMeta['label'] ?? ''));
        $this->assertSame('unix_timestamp', (string) ($createdAtMeta['display']['type'] ?? ''));

        $selectExpr = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['file.created_at']);
        $this->assertCount(1, $selectExpr);
        $this->assertStringContainsString("strftime('%s'", $selectExpr[0]);
        $this->assertStringContainsString('AS col_file_created_at', $selectExpr[0]);
    }

    public function testTitleTagColumnsUseCorrelatedProjectionsOnlyWhenRequested(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $tagsMeta = $columns['title.title_tags'] ?? null;
        self::assertIsArray($tagsMeta);
        $tagsDisplay = $tagsMeta['display'] ?? null;
        self::assertIsArray($tagsDisplay);
        self::assertSame('title_tags', $tagsDisplay['type'] ?? null);

        $countMeta = $columns['title.tag_count'] ?? null;
        self::assertIsArray($countMeta);
        $countDisplay = $countMeta['display'] ?? null;
        self::assertIsArray($countDisplay);
        self::assertSame('integer', $countDisplay['type'] ?? null);

        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([
            'title.title_tags',
            'title.tag_count',
        ]);
        self::assertCount(2, $expressions);
        self::assertStringContainsString('FROM media_title_tags mtt', $expressions[0]);
        self::assertStringContainsString('group_concat(tag_value, char(30))', $expressions[0]);
        self::assertStringContainsString('COUNT(DISTINCT mtt.tag_id)', $expressions[1]);

        $filenameOnly = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['file.filename']);
        self::assertStringNotContainsString('media_title_tags', implode(' ', $filenameOnly));
    }

    public function testReleaseDateDisplayTypesAreGroupAware(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();
        $expectedTypes = [
            // Each is a calendar day, which an epoch printed west of UTC shows as the day before.
            'title.release_date'         => 'text',
            'entry.release_date'         => 'text',
            'mediamanager_title.release_date' => 'text',
            'mediamanager_title.home_release_date' => 'text',
            'mediamanager_entry.release_date' => 'text',
        ];

        foreach ($expectedTypes as $key => $expectedType) {
            $meta = $columns[$key] ?? null;
            $this->assertIsArray($meta, "Missing metadata for {$key}");
            $this->assertSame($expectedType, (string) ($meta['display']['type'] ?? ''), "Unexpected display type for {$key}");
        }
    }

    public function testFilenameFormatsExposeTruncationOptionsAndOmitTextModifiers(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();
        $filenameMeta = $columns['file.filename'] ?? null;

        $this->assertIsArray($filenameMeta);
        $this->assertSame('filename', (string) ($filenameMeta['display']['type'] ?? ''));

        $formatOptions = (array) ($filenameMeta['format_options'] ?? []);
        $this->assertArrayHasKey('auto', $formatOptions);
        $this->assertArrayHasKey('mid_sm', $formatOptions);
        $this->assertArrayHasKey('mid_md', $formatOptions);
        $this->assertArrayHasKey('path_sm', $formatOptions);
        $this->assertArrayHasKey('path_lg', $formatOptions);
        $this->assertArrayNotHasKey('text', $formatOptions);
        $this->assertArrayNotHasKey('uppercase', $formatOptions);
    }

    public function testPathColumnsUseFilenameDisplayType(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['file.file_path', 'title.title_path'] as $key) {
            $meta = $columns[$key] ?? null;
            $this->assertIsArray($meta, "Missing metadata for $key");
            $this->assertSame('filename', (string) ($meta['display']['type'] ?? ''), "Unexpected display type for $key");
        }
    }

    public function testPathPseudoColumnsExist(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['file.folder_name', 'file.folder_path', 'file.root_dir'] as $key) {
            $this->assertArrayHasKey($key, $columns, "Missing pseudo column: $key");
            $meta = $columns[$key];
            $this->assertSame('text', (string) ($meta['display']['type'] ?? ''), "$key should be text type");
            $this->assertSame('file', (string) ($meta['group'] ?? ''), "$key should be in file group");
            // Sort by the underlying file_path so ordering is consistent
            $this->assertSame('file.file_path', (string) ($meta['sort_key'] ?? ''), "$key should sort by file.file_path");
        }

        $this->assertSame('Folder Name', (string) ($columns['file.folder_name']['label'] ?? ''));
        $this->assertSame('Folder Path', (string) ($columns['file.folder_path']['label'] ?? ''));
        $this->assertSame('Root Folder', (string) ($columns['file.root_dir']['label'] ?? ''));
    }

    public function testPathPseudoColumnsHaveSqlExpressions(): void
    {
        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([
            'file.folder_name',
            'file.folder_path',
            'file.root_dir',
        ]);

        $this->assertCount(3, $expressions);
        $this->assertStringContainsString('AS col_file_folder_name', $expressions[0]);
        $this->assertStringContainsString('AS col_file_folder_path', $expressions[1]);
        $this->assertStringContainsString('AS col_file_root_dir', $expressions[2]);
    }

    public function testLibraryTitleColumnsListEveryLibraryOfTheTitleOrFile(): void
    {
        // A title or file in two libraries of one server lists both, so the column reads
        // every row of the grain's table rather than the winning row's library alone.
        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([
            'plex_title.library_title',
            'plex_file.library_title',
        ]);

        $this->assertCount(2, $expressions);
        $this->assertStringContainsString('FROM mediaserver_titles p', $expressions[0]);
        $this->assertStringContainsString('WHERE p.media_title_id = mt.id', $expressions[0]);
        $this->assertStringEndsWith(' AS col_plex_title_library_title', $expressions[0]);
        $this->assertStringContainsString('FROM mediaserver_files p', $expressions[1]);
        $this->assertStringContainsString('WHERE p.media_file_id = mf.id', $expressions[1]);
        $this->assertStringEndsWith(' AS col_plex_file_library_title', $expressions[1]);
        // The dropped physical columns must not be referenced.
        $this->assertStringNotContainsString('pt."library_title"', $expressions[0]);
        $this->assertStringNotContainsString('pf."library_title"', $expressions[1]);
    }

    public function testDefaultTextFormatsIncludeLastWord(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();
        $titleMeta = $columns['title.title'] ?? null;

        $this->assertIsArray($titleMeta);
        $this->assertSame('text', (string) ($titleMeta['display']['type'] ?? ''));

        $formatOptions = (array) ($titleMeta['format_options'] ?? []);
        $this->assertArrayHasKey('first_word', $formatOptions);
        $this->assertArrayHasKey('last_word', $formatOptions);
        $this->assertSame('Last Word', (string) ($formatOptions['last_word'] ?? ''));
    }

    public function testAspectRatioColumnsUseRatioDisplayTypeWithProportionalOption(): void
    {
        /** @var array<string, array{display: array{type: string}, label?: string, group?: string, sort_key?: string, format_options?: array<string, string>}> $columns */
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['video.display_aspect_ratio', 'video.pixel_aspect_ratio'] as $key) {
            $meta = $columns[$key] ?? null;
            $this->assertIsArray($meta, 'Missing metadata for ' . $key);
            $this->assertSame('ratio', (string) ($meta['display']['type'] ?? ''), 'Unexpected display type for ' . $key);
            $this->assertArrayHasKey('proportional', (array) ($meta['format_options'] ?? []), 'Missing proportional format option for ' . $key);
        }
    }

    public function testPartitionMultiTrackKeysSeparatesGroupsFromOther(): void
    {
        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys([
            'video.format',
            'audio.format',
            'title.title',
        ]);

        $this->assertSame(['title.title'], $partition['other']);
        $this->assertArrayHasKey('video', $partition['multiTrack']);
        $this->assertArrayHasKey('audio', $partition['multiTrack']);
        $this->assertArrayNotHasKey('text', $partition['multiTrack']);

        $this->assertSame('mediainfo_video_tracks', $partition['multiTrack']['video']['table']);
        // Video's friendly-label rules are decided by the format string alone.
        $this->assertSame(['format' => ['format']], $partition['multiTrack']['video']['columns']);
        $this->assertSame(['format' => 'col_video_format'], $partition['multiTrack']['video']['rowKeys']);

        $this->assertSame('mediainfo_audio_tracks', $partition['multiTrack']['audio']['table']);
        // Audio's format carries format_profile too: it is what tells MP3 from MP2/MP1 when
        // the friendly labels are on (MediaInfoDisplayLabels::extraColumns).
        $this->assertSame(['format' => ['format', 'format_profile']], $partition['multiTrack']['audio']['columns']);
        $this->assertSame(['format' => 'col_audio_format'], $partition['multiTrack']['audio']['rowKeys']);
    }

    /**
     * The deciding column must be fetched for every kind that has a conditional rule.
     * asked of the label authority rather than hardcoded, so a new rule cannot ship with
     * its input column silently missing (which would degrade it to the raw format).
     */
    public function testPartitionMultiTrackKeysFetchesEveryColumnTheLabelRulesNeed(): void
    {
        foreach (\App\MediaInfo\Display\MediaInfoDisplayLabels::KINDS as $kind) {
            $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys([$kind . '.format']);
            $fetched = $partition['multiTrack'][$kind]['columns']['format'] ?? [];

            foreach (\App\MediaInfo\Display\MediaInfoDisplayLabels::extraColumns($kind) as $needed) {
                $this->assertContains($needed, $fetched, sprintf('%s.format must also fetch %s', $kind, $needed));
            }
        }
    }

    /** The frame rate comes along, because it tells a PAL DVD encode of 720 by 540 from an NTSC one. */
    public function testPartitionMultiTrackKeysResolvesResolutionToWidthHeightAndFrameRate(): void
    {
        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys(['video.resolution']);

        $this->assertSame(
            ['resolution' => ['width', 'height', 'frame_rate']],
            $partition['multiTrack']['video']['columns'],
        );
        $this->assertSame(['resolution' => 'col_video_resolution'], $partition['multiTrack']['video']['rowKeys']);
    }

    public function testPartitionMultiTrackKeysGroupsMultipleColumnsOfSameGroup(): void
    {
        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys([
            'audio.format',
            'audio.language',
            'audio.channels',
        ]);

        $this->assertSame(
            ['format', 'language', 'channels'],
            array_keys($partition['multiTrack']['audio']['columns']),
        );
    }

    public function testPartitionMultiTrackKeysWithNoMultiTrackColumnsReturnsEmptyMap(): void
    {
        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys(['file.filename', 'title.title']);

        $this->assertSame([], $partition['multiTrack']);
        $this->assertSame(['file.filename', 'title.title'], $partition['other']);
    }

    /**
     * The title-grain people pseudo-columns were superseded by the `people` group. They
     * must keep RESOLVING (a saved preset still renders) while disappearing from the
     * builder menu. Otherwise old presets silently lose columns.
     */
    public function testLegacyTitlePeopleColumnsResolveButAreNotOfferedInTheBuilder(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $offered = [];
        foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
            /** @var array<int, array<string, mixed>> $options */
            $options = $group['options'] ?? [];
            foreach ($options as $option) {
                $offered[] = Cast::toString($option['column_key'] ?? '');
            }
        }

        foreach (['title.artist', 'title.actors', 'title.directors', 'title.writers', 'title.producers'] as $legacyKey) {
            self::assertArrayHasKey($legacyKey, $columns, "{$legacyKey} must still resolve for saved presets.");
            self::assertNotContains($legacyKey, $offered, "{$legacyKey} must no longer be offered in the column builder.");
        }

        // The replacements are offered, and they are the unified (title + entry) ones.
        self::assertContains('people.actor', $offered);
        self::assertContains('people.director', $offered);
        self::assertContains('people.writer', $offered);
        self::assertContains('people.producer', $offered);
    }

    /**
     * `mixer` is a role the tag normalizer writes (media_entry_people carries thousands of
     * them); if the catalog omits it those credits are unreachable in every builder.
     */
    public function testEveryWrittenPeopleRoleHasADisplayColumn(): void
    {
        $peopleColumns = MediaColumnReferenceCatalog::groupColumns()['people'] ?? [];

        foreach (['composer', 'performer', 'conductor', 'lyricist', 'arranger', 'mixer', 'remixer'] as $role) {
            self::assertContains($role, $peopleColumns, "People group is missing the '{$role}' role.");
        }
    }

    /**
     * Music Tags is the raw per-file claim, so it exposes every MusicBrainz id the tags
     * can carry. Including the ones with no canonical home (disc / original artist+album).
     */
    public function testMusicTagsGroupExposesEveryMusicBrainzIdentifier(): void
    {
        $musicColumns = MediaColumnReferenceCatalog::groupColumns()['music'] ?? [];

        foreach ([
            'musicbrainz_artist_id', 'musicbrainz_album_artist_id', 'musicbrainz_release_id',
            'musicbrainz_release_group_id', 'musicbrainz_recording_id', 'musicbrainz_track_id',
            'musicbrainz_work_id', 'musicbrainz_disc_id', 'musicbrainz_original_artist_id',
            'musicbrainz_original_album_id', 'disc_subtitle',
        ] as $column) {
            self::assertContains($column, $musicColumns, "Music Tags group is missing '{$column}'.");
        }

        $columns = MediaColumnReferenceCatalog::columns();
        self::assertSame(
            'MusicBrainz Release Group ID',
            $columns['music.musicbrainz_release_group_id']['label'] ?? '',
        );
    }

    // -------------------------------------------------------------------------
    // Raw JSON columns (`extra` / `misc`) on every mediainfo track grain
    // -------------------------------------------------------------------------

    /**
     * `extra` is mediainfo's own dumping ground and `misc` is ours; both exist on all four
     * track tables and carry answers no named column holds. The General `extra` is where a
     * damaged MKV's `IsTruncated` flag lives.
     */
    public function testEveryMediaInfoGrainExposesItsRawJsonColumns(): void
    {
        $groupColumns = MediaColumnReferenceCatalog::groupColumns();
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['general', 'video', 'audio', 'text'] as $group) {
            foreach (['extra', 'misc'] as $column) {
                self::assertContains($column, $groupColumns[$group], "{$group} is missing '{$column}'.");
                self::assertArrayHasKey("{$group}.{$column}", $columns);
            }

            // The "(JSON)" suffix is the only thing telling a user the cell holds a
            // document searched as raw text rather than a tidy value.
            self::assertSame('Extra (JSON)', $columns["{$group}.extra"]['label'] ?? '');
            self::assertSame('Misc (JSON)', $columns["{$group}.misc"]['label'] ?? '');
        }
    }

    /**
     * Ordering by a serialized document sorts by whichever key mediainfo happened to emit
     * first, which is noise. An empty sort key marks the column unsortable and keeps it out
     * of the multi-track dynamic-sort machinery.
     */
    public function testRawJsonColumnsAreNotSortable(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (['general', 'video', 'audio', 'text'] as $group) {
            foreach (['extra', 'misc'] as $column) {
                $key = "{$group}.{$column}";
                self::assertFalse($columns[$key]['sortable'], "{$key} must not be sortable.");
                self::assertSame('', $columns[$key]['sort_key'], "{$key} must have no sort key.");
            }
        }
    }

    /**
     * A single General row can carry a 322 KB `extra` or an 829 KB `misc` (music tag dumps.
     * measured on the production library), so the projection caps the cell. Filters still
     * match the full column; only the rendered preview is trimmed.
     */
    public function testGeneralJsonColumnsProjectACappedPreview(): void
    {
        $cap = MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP;

        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['general.extra', 'general.misc']);
        self::assertCount(2, $expressions);

        foreach ($expressions as $expression) {
            self::assertStringContainsString("length(", $expression);
            self::assertStringContainsString("> {$cap} THEN substr(", $expression);
            self::assertStringContainsString("1, {$cap})", $expression);
        }
    }

    /**
     * An empty document projects as NULL rather than a literal '{}', so the cell renders as
     * the empty dash. 42% of `mediainfo_general_tracks` rows carry '{}'. A cell reading "{}" claims
     * content where there is none, and contradicts both the null-pair filter and the "has
     * data" hint, which already treat it as absent.
     */
    public function testGeneralJsonColumnsProjectAnEmptyDocumentAsNull(): void
    {
        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['general.extra', 'general.misc']);

        foreach ($expressions as $expression) {
            foreach (MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS as $emptyDoc) {
                self::assertStringContainsString(
                    "NULLIF(",
                    $expression,
                    'an empty document must collapse to NULL before the cap',
                );
                self::assertStringContainsString("'{$emptyDoc}'", $expression);
            }
        }
    }

    /**
     * The one place that names the columns whose CELL is only a preview. A style rule reading
     * that cell instead of the stored column would miss 518 of the 607 production files
     * carrying `"IsTruncated"`, which is what
     * {@see \App\Web\Services\MediaRowEnricher::resolveStyleMatchSets()} exists to stop.
     */
    public function testOnlyTheGeneralGrainIsMarkedAsATruncatedPreview(): void
    {
        foreach (['extra', 'misc'] as $column) {
            self::assertTrue(MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn('general', $column));

            foreach (['video', 'audio', 'text'] as $group) {
                self::assertFalse(
                    MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn($group, $column),
                    "{$group}.{$column} is fetched in full and must not be treated as a preview.",
                );
            }
        }

        self::assertFalse(MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn('general', 'format'));
    }

    /**
     * The multi-track grains need no cap. Their `extra`/`misc` top out under 1 KB. And
     * they must stay routed through the batch fetch rather than the paginated SELECT, or
     * the per-track values would multiply the row count.
     */
    public function testMultiTrackJsonColumnsRouteThroughTheBatchFetch(): void
    {
        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys([
            'general.extra',
            'video.extra',
            'audio.misc',
            'text.extra',
        ]);

        self::assertSame(['general.extra'], $partition['other']);
        self::assertSame(['extra' => ['extra']], $partition['multiTrack']['video']['columns']);
        self::assertSame(['misc' => ['misc']], $partition['multiTrack']['audio']['columns']);
        self::assertSame(['extra' => ['extra']], $partition['multiTrack']['text']['columns']);
    }

    public function testWidthBoundariesAndPhysicalDependencies(): void
    {
        self::assertSame('45.5px', MediaColumnReferenceCatalog::normalizeWidth(' 45.5PX '));
        foreach (['prefix160px', '160pxsuffix', '160px extra', '-160px', '.5px'] as $width) {
            self::assertSame('auto', MediaColumnReferenceCatalog::normalizeWidth($width));
        }
        self::assertSame(['file.filename', 'title.title'], MediaColumnReferenceCatalog::sanitizeColumnKeys([' file.filename ', 'title.title', 'file.filename']));
        self::assertSame(['file', 'title', 'general'], MediaColumnReferenceCatalog::requiredGroupsForKeys(['file.filename', 'title.title', 'general.duration']));
        self::assertSame('Unknown Source', MediaColumnReferenceCatalog::groupLabel('unknown_source'));
    }

    /**
     * The group of the MediaInfo General track reads Container wherever a person sees it, because
     * its fields describe the file's container, while the stored key stays `general` so every saved
     * column layout, filter, and preset keeps working.
     */
    public function testTheGeneralGroupIsShownAsContainerUnderItsStoredKey(): void
    {
        self::assertSame('Container', MediaColumnReferenceCatalog::groupLabel('general'));
        self::assertSame('Calc: Container', MediaColumnReferenceCatalog::groupLabel('calc_general'));
        $labels = [];
        foreach (\App\MediaTable\Fields\MediaTableMetadata::filterBuilderCatalog() as $group) {
            if (is_string($group['group'] ?? null)) {
                $labels[$group['group']] = $group['label'] ?? null;
            }
        }
        self::assertSame('Container', $labels['general'] ?? null);
    }

    /** Builds the current schema without a filesystem or outside service. */
    private function projectionDatabase(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/Movies/Action/Film.mkv', 'Film.mkv', 'mkv', 100, 2, '2026-01-01 00:00:00'),
            (2, '/Movies/Other.mkv', 'Other.mkv', 'mkv', 200, 3, '2026-01-02 00:00:00')"));
        return $db;
    }

    /** Executes one generated projection and preserves its published row key. */
    private function projectedValue(SqliteConnection $db, string $key, string $joins = ''): mixed
    {
        $select = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$key]);
        self::assertCount(1, $select);
        $result = $db->query('SELECT ' . $select[0] . ' FROM media_files mf ' . $joins . ' WHERE mf.id = 1');
        self::assertNotFalse($result, $key . ': ' . $db->lastErrorMsg());
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);
        $rowKey = 'col_' . str_replace('.', '_', $key);
        self::assertArrayHasKey($rowKey, $row);
        $result->finalize();
        return $row[$rowKey];
    }

    public function testFilePathsAndDatesExecuteWithTheirPublishedRowKeys(): void
    {
        $db = $this->projectionDatabase();
        self::assertSame('Film.mkv', $this->projectedValue($db, 'file.filename'));
        self::assertSame('/Movies/Action', $this->projectedValue($db, 'file.folder_path'));
        self::assertSame('/Movies', $this->projectedValue($db, 'file.root_dir'));
        self::assertSame('Action', $this->projectedValue($db, 'file.folder_name'));
        self::assertSame('MKV Video', $this->projectedValue($db, 'file.file_type'));
        self::assertSame(1767225600, $this->projectedValue($db, 'file.created_at'));
        self::assertTrue($db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/Movies', '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec("INSERT INTO media_title_details (media_title_id, duration, release_date) VALUES (1, 91.5, '2007-03-03 08:00:00')"));
        self::assertTrue($db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 3, '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, release_date, created_at, updated_at) VALUES (1, 1, 1, 7, '2026-01-02', '2026-01-01', '2026-01-01')"));
        $joins = 'LEFT JOIN media_titles mt ON mt.id = 1 LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id LEFT JOIN media_volumes mvo ON mvo.id = 1 LEFT JOIN media_entries me ON me.id = 1';
        self::assertSame(3007, $this->projectedValue($db, 'entry.volume_plus_entry', $joins));
        self::assertTrue($db->exec('UPDATE media_entries SET number = 1001 WHERE id = 1'));
        self::assertSame(3999.001001, $this->projectedValue($db, 'entry.volume_plus_entry', $joins), 'Episode 1001 is no episode of season 4.');
        self::assertSame('2026-01-02', $this->projectedValue($db, 'entry.release_date', $joins));
        // Jellyfin and Emby send a day with a time, and the column shows the day.
        self::assertSame('2007-03-03', $this->projectedValue($db, 'title.release_date', $joins));
        // An episode Sonarr synced before it sent the broadcast day holds an instant.
        self::assertTrue($db->exec("INSERT INTO mediamanager_entries (id, media_entry_id, connection_id, service, release_date, created_at, updated_at) VALUES (1, 1, 1, 'sonarr', '2025-04-17T04:00:00Z', '2026-01-01', '2026-01-01')"));
        self::assertSame('2025-04-17', $this->projectedValue($db, 'mediamanager_entry.release_date', $joins . ' LEFT JOIN mediamanager_entries mme ON mme.id = 1'));
        self::assertSame(91.5, $this->projectedValue($db, 'title.duration', $joins));
        // Emby sends midnight of the day where it runs.
        self::assertTrue($db->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, originally_available_at, created_at, updated_at) VALUES (1, 1, 1, 'emby', 'e1', '2006-10-06 07:00:00', '2026-01-01', '2026-01-01'), (2, 1, 2, 'emby', 'e2', '2006-10-05 22:00:00', '2026-01-01', '2026-01-01')"));
        self::assertSame('2006-10-06', $this->projectedValue($db, 'emby_title.originally_available_at', $joins . ' LEFT JOIN mediaserver_titles ebt ON ebt.id = 1'));
        self::assertSame('2006-10-06', $this->projectedValue($db, 'emby_title.originally_available_at', $joins . ' LEFT JOIN mediaserver_titles ebt ON ebt.id = 2'));
        $db->close();
    }

    public function testMultiTrackProjectionAndSortRetainStreamOrderAndIgnoreEmptyValues(): void
    {
        $db = $this->projectionDatabase();
        self::assertTrue($db->exec("INSERT INTO mediainfo_video_tracks (id, media_file_id, stream_order, format, width, height) VALUES
            (1, 1, 2, ' AVC ', 1920, 804), (2, 1, 1, ' HEVC ', 1440, 1080),
            (3, 1, NULL, ' ', NULL, NULL), (4, 2, 0, 'OTHER', 7680, 4320)"));
        self::assertTrue($db->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (8, 1, 0, ' second '), (9, 1, 0, ' first ')"));
        self::assertTrue($db->exec('UPDATE mediainfo_video_tracks SET encoded_library_settings_id = id + 7 WHERE id IN (1, 2)'));
        self::assertSame('HEVC | AVC', $this->projectedValue($db, 'video.format'));
        self::assertSame('first | second', $this->projectedValue($db, 'video.encoded_library_settings'));
        self::assertSame('1080p:1440:1080 | 1080p:1920:804', $this->projectedValue($db, 'video.resolution'));
        foreach (['video.width' => 1440.0, 'video.resolution' => 144001080, 'video.format' => 'HEVC | AVC', 'video.encoded_library_settings' => 'first | second'] as $key => $expected) {
            $sort = MediaColumnReferenceCatalog::multiTrackSortExpression($key);
            self::assertNotNull($sort);
            self::assertSame($expected, $db->querySingle('SELECT ' . $sort . ' FROM media_files mf WHERE mf.id = 1'));
        }
        self::assertTrue($db->exec('DELETE FROM mediainfo_video_tracks WHERE media_file_id = 1'));
        foreach (['video.width' => 0, 'video.resolution' => 0, 'video.format' => ''] as $key => $expected) {
            $sort = MediaColumnReferenceCatalog::multiTrackSortExpression($key);
            self::assertNotNull($sort);
            self::assertSame($expected, $db->querySingle('SELECT ' . $sort . ' FROM media_files mf WHERE mf.id = 1'));
        }
        self::assertNull(MediaColumnReferenceCatalog::multiTrackSortExpression('file.filename'));
        $db->close();
    }

    /**
     * The Resolution column shows the label {@see VideoResolution} names for every tier's frame, and
     * for a frame that reaches a tier on one side only.
     */
    public function testResolutionProjectionNamesWhatTheAuthorityNames(): void
    {
        $db = $this->projectionDatabase();
        $tiers = [[7680, 4320, '8K'], [5120, 2880, '5K'], [3840, 2160, '4K'], [2560, 1440, '1440p'],
            [1920, 1080, '1080p'], [1600, 900, '900p'], [1280, 720, '720p'], [1024, 576, '576p'], [960, 540, '540p'],
            [854, 480, '480p'], [640, 360, '360p'], [426, 240, '240p'], [256, 144, '144p'], [1, 1, 'SD']];
        foreach ($tiers as [$width, $height, $label]) {
            foreach ([[$width, $height], [$width, 1], [1, $height]] as [$actualWidth, $actualHeight]) {
                self::assertTrue($db->exec('DELETE FROM mediainfo_video_tracks'));
                self::assertTrue($db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, width, height) VALUES (1, {$actualWidth}, {$actualHeight})"));
                $expected = $actualWidth === $width && $actualHeight === $height ? $label : VideoResolution::label($actualWidth, $actualHeight);
                self::assertSame($expected . ':' . $actualWidth . ':' . $actualHeight, $this->projectedValue($db, 'video.resolution'));
            }
        }
        $db->close();
    }

    /** A track missing one dimension still shows its tier, with 0 for the missing value. */
    public function testResolutionProjectionWritesZeroForAMissingDimension(): void
    {
        $db = $this->projectionDatabase();
        foreach ([[1920, null, '1080p:1920:0'], [null, 1080, '1080p:0:1080']] as [$width, $height, $expected]) {
            self::assertTrue($db->exec('DELETE FROM mediainfo_video_tracks'));
            $statement = $db->prepare('INSERT INTO mediainfo_video_tracks (media_file_id, width, height) VALUES (1, :width, :height)');
            self::assertNotFalse($statement);
            self::assertTrue($statement->bindValue(':width', $width, $width === null ? SQLITE3_NULL : SQLITE3_INTEGER));
            self::assertTrue($statement->bindValue(':height', $height, $height === null ? SQLITE3_NULL : SQLITE3_INTEGER));
            self::assertNotFalse($statement->execute());
            $statement->close();
            self::assertSame($expected, $this->projectedValue($db, 'video.resolution'));
        }
        $db->close();
    }

    public function testGeneralJsonPreviewTrimsEmptyDocumentsAndCapsOnlyLongValues(): void
    {
        $db = $this->projectionDatabase();
        self::assertTrue($db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (1, 2, 100)'));
        foreach (['extra', 'misc'] as $field) {
            foreach (['', ' ', '[]', ' {} ', 'null', str_repeat('x', 512), str_repeat('x', 513)] as $value) {
                $statement = $db->prepare('UPDATE mediainfo_general_tracks SET ' . $field . '_json = :value');
                self::assertNotFalse($statement);
                self::assertTrue($statement->bindValue(':value', $value, SQLITE3_TEXT));
                self::assertNotFalse($statement->execute());
                $expected = in_array(trim($value), ['', '[]', '{}', 'null'], true) ? null
                    : (strlen($value) > 512 ? str_repeat('x', 512) . '…' : $value);
                self::assertSame($expected, $this->projectedValue($db, 'general.' . $field, 'LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'));
                $statement->close();
            }
        }
        $db->close();
    }

    public function testPeopleAndTagsCorrelateToTheCurrentTitleAndItem(): void
    {
        $db = $this->projectionDatabase();
        foreach ([
            "INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/a', '2026-01-01', '2026-01-01'), (2, '/b', '2026-01-01', '2026-01-01')",
            "INSERT INTO media_volumes (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-01-01', '2026-01-01')",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, '2026-01-01', '2026-01-01')",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-01-01', '2026-01-01'), (2, 2, '2026-01-01', '2026-01-01')",
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, created_at) VALUES (1, 1, 1, '2026-01-01')",
            "INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Zulu', '2026-01-01', '2026-01-01'), (2, 'Alpha', '2026-01-01', '2026-01-01'), (3, 'Track', '2026-01-01', '2026-01-01'), (4, 'Other', '2026-01-01', '2026-01-01')",
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, 1, 'actor', 1, '2026-01-01', '2026-01-01'), (1, 2, 'actor', 2, '2026-01-01', '2026-01-01'), (1, 4, 'director', 0, '2026-01-01', '2026-01-01'), (2, 4, 'actor', 0, '2026-01-01', '2026-01-01')",
            "INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, 1, 'actor', 0, '2026-01-01', '2026-01-01'), (1, 3, 'actor', 0, '2026-01-01', '2026-01-01'), (1, 4, 'composer', 0, '2026-01-01', '2026-01-01')",
            "INSERT INTO tags (id, tag_key, label, label_normalized, color, icon, sort_order, created_at, updated_at) VALUES (1, 'z', 'Zulu', 'zulu', '#123456', 'star', 0, '2026-01-01', '2026-01-01'), (2, 'a', 'Alpha', 'alpha', NULL, NULL, 0, '2026-01-01', '2026-01-01'), (3, 'other', 'Other', 'other', NULL, NULL, -1, '2026-01-01', '2026-01-01')",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at) VALUES (1, 1, 'manual', 'one', '2026-01-01', '2026-01-01'), (1, 1, 'manual', 'two', '2026-01-01', '2026-01-01'), (1, 2, 'manual', 'one', '2026-01-01', '2026-01-01'), (2, 3, 'manual', 'one', '2026-01-01', '2026-01-01')",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
        $joins = 'LEFT JOIN media_titles mt ON mt.id = 1 LEFT JOIN media_items mi ON mi.id = 1';
        self::assertSame('Zulu | Alpha', $this->projectedValue($db, 'title.actors', $joins));
        self::assertSame('Other', $this->projectedValue($db, 'title.directors', $joins));
        self::assertSame('Zulu | Alpha | Track', $this->projectedValue($db, 'people.actor', $joins));
        self::assertSame('Other', $this->projectedValue($db, 'people.composer', $joins));
        self::assertSame(2, $this->projectedValue($db, 'title.tag_count', $joins));
        self::assertSame('a' . chr(31) . 'Alpha' . chr(31) . chr(31) . chr(30)
            . 'z' . chr(31) . 'Zulu' . chr(31) . '#123456' . chr(31) . 'star', $this->projectedValue($db, 'title.title_tags', $joins));
        $count = \App\MediaTable\Fields\FieldComparisonCatalog::expression('title', 'tag_count');
        self::assertNotNull($count);
        self::assertSame(2, $db->querySingle('SELECT ' . $count . ' FROM media_titles mt WHERE mt.id = 1'));
        $db->close();
    }
}
