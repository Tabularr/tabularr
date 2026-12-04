<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\ImageCache\IconCacheStore;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Presenters\MediaGridRows;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Presenters\RowLaneState;
use App\Web\Services\IconAvailability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;

/**
 * What a grid row says about its file or folder besides its cells: the filter match and the
 * lane's hover text, the library's refusal of a change, and whether a folder is on disk.
 *
 * The general read-only setting rides on `<body>` once per request, so a row never repeats
 * it. A folder reads as on disk until Check Files on Disk asks, in the folder view and the
 * tree view alike.
 */
final class MediaGridRowsMarksTest extends TestCase
{
    private const string LIBRARY = '/library/Archive';

    public function testARowNoFilterJudgesCarriesNoMarkAndNoHoverText(): void
    {
        $attrs = $this->fileAttrs(null, AdditionalFiles::WholeTitle);

        self::assertNull($attrs['filter_match']);
        self::assertSame('', $attrs['lane_text']);
    }

    /** In Matching files every row matches, so the lane says nothing of it. */
    public function testAMatchInMatchingFilesIsMarkedWithoutHoverText(): void
    {
        $attrs = $this->fileAttrs(true, AdditionalFiles::MatchingFiles);

        self::assertTrue($attrs['filter_match']);
        self::assertSame('', $attrs['lane_text']);
    }

    public function testAMatchInAdditionalFilesNamesTheMatch(): void
    {
        $attrs = $this->fileAttrs(true, AdditionalFiles::WholeFolder);

        self::assertTrue($attrs['filter_match']);
        self::assertSame('Matches the filter.', $attrs['lane_text']);
    }

    /** @return iterable<string, array{AdditionalFiles, string}> */
    public static function nonMatches(): iterable
    {
        yield 'whole title' => [AdditionalFiles::WholeTitle, RowLaneState::SAME_TITLE_TEXT];
        yield 'whole folder' => [AdditionalFiles::WholeFolder, RowLaneState::SAME_FOLDER_TEXT];
        yield 'matching files' => [AdditionalFiles::MatchingFiles, RowLaneState::STOPPED_MATCHING_TEXT];
    }

    #[DataProvider('nonMatches')]
    public function testANonMatchSaysWhyItIsInTheTable(AdditionalFiles $mode, string $text): void
    {
        $attrs = $this->fileAttrs(false, $mode);

        self::assertFalse($attrs['filter_match']);
        self::assertSame($text, $attrs['lane_text']);
    }

    public function testOnlyARowItsRunMarkedRemovedIsDrawnRemoved(): void
    {
        $removed = $this->fileRow('/library/Show/Season 01/S01E01.mkv', null);
        $removed['__task_result'] = ['removed' => true];
        $here = $this->fileRow('/library/Show/Season 01/S01E02.mkv', null);
        $here['__task_result'] = ['removed' => false];
        $plain = $this->fileRow('/library/Show/Season 01/S01E03.mkv', null);

        $rows = $this->builder()->rows($this->payload([$removed, $here, $plain], 'flat'), [], null, []);

        self::assertSame([true, false, false], array_map(static fn(array $row): mixed => $row['attrs']['removed'] ?? null, $rows));
    }

    public function testAFolderWithNoMatchTotalShowsNoBadge(): void
    {
        $folder = $this->folderRows(['/library/Show/Season 01'], matchCount: null)[0];

        self::assertNull($folder['attrs']['match_count']);
        self::assertStringNotContainsString('folder-file-count', $folder['cells'][0]);
    }

    /** @return iterable<string, array{string, WritePolicy, bool, bool}> */
    public static function libraryAccess(): iterable
    {
        yield 'a read-only library' => [self::LIBRARY . '/Dune', FixedWritePolicy::readOnlyUnder([self::LIBRARY]), true, false];
        yield 'a writable library' => ['/library/Movies/Dune', FixedWritePolicy::readOnlyUnder([self::LIBRARY]), false, false];
        yield 'the general setting' => ['/library/Movies/Dune', FixedWritePolicy::globallyReadOnly(), false, false];
        yield 'a library that failed its write probe' => [self::LIBRARY . '/Dune', FixedWritePolicy::notWritableUnder([self::LIBRARY]), true, true];
        yield 'a writable library next to one that failed' => ['/library/Movies/Dune', FixedWritePolicy::notWritableUnder([self::LIBRARY]), false, false];
    }

    /**
     * A file and a folder say whether their library refuses a change, and whether it was the
     * user's choice or a measured refusal, because the menu says a different sentence for each.
     */
    #[DataProvider('libraryAccess')]
    public function testARowSaysWhetherItsLibraryRefusesAChange(string $path, WritePolicy $policy, bool $readOnly, bool $notWritable): void
    {
        $builder = $this->builder($policy);
        $file = $builder->rows($this->payload([$this->fileRow($path . '.mkv', null)], 'flat'), [], null, [])[0];
        $folder = $builder->rows($this->payload([['__row_type' => 'folder', 'group_label' => $path, 'file_count' => 1]], 'folder'), [], null, [])[0];

        foreach ([$file, $folder] as $row) {
            self::assertSame([$readOnly, $notWritable], [$row['attrs']['read_only'], $row['attrs']['not_writable']], $row['kind']);
        }
    }

    /**
     * A folder row reads as on disk whether or not its directory is there, because a block of
     * rows asks the disk nothing. Check Files on Disk asks once scrolling rests.
     */
    #[DataProvider('views')]
    public function testAFolderRowReadsAsOnDiskWithoutAskingTheDisk(bool $tree): void
    {
        $rows = $this->folderRows(tree: $tree);

        self::assertSame([false, false], array_map(static fn(array $row): mixed => $row['attrs']['missing'], $rows));
        foreach ($rows as $row) {
            self::assertStringNotContainsString('folder-missing', $row['cells'][0]);
        }
    }

    /** The badge the grid adds to a folder the check finds gone keeps the folder's look. */
    public function testTheMissingBadgeIsADangerBadgeNamedMissing(): void
    {
        self::assertMatchesRegularExpression(
            '/^<span class="badge[^"]*badge--danger[^"]*folder-missing"[^>]*>.*Missing<\/span>$/s',
            MediaGridRows::folderMissingBadgeHtml(),
        );
    }

    /** A folder row with no folder has no directory to find, so it carries the badge itself. */
    public function testAFolderRowWithNoFolderShowsTheMissingBadge(): void
    {
        $row = $this->builder()->rows($this->payload([['__row_type' => 'folder', 'group_label' => '', 'file_count' => 1]], 'folder'), [], null, [])[0];

        self::assertTrue($row['attrs']['missing']);
        self::assertStringContainsString(MediaGridRows::folderMissingBadgeHtml(), $row['cells'][1]);
    }

    /**
     * A file row carries what the scan recorded, so the grid asks the disk again once a scan
     * changes the record rather than keeping its answer about the old one.
     */
    public function testAFileRowCarriesTheRecordTheCheckComparesAgainst(): void
    {
        $row = $this->fileRow('/library/Show/Season 01/S01E01.mkv', null);
        $row['file_size'] = 1234;
        $row['file_mtime'] = 1_700_000_000;

        self::assertSame('1234:1700000000', $this->builder()->rows($this->payload([$row], 'flat'), [], null, [])[0]['attrs']['disk_record']);
    }

    /** @return iterable<string, array{bool}> */
    public static function views(): iterable
    {
        yield 'folder view' => [false];
        yield 'tree view' => [true];
    }

    /** @return array<string, mixed> */
    private function fileAttrs(?bool $filterMatch, AdditionalFiles $additionalFiles): array
    {
        $payload = $this->payload([$this->fileRow('/library/Show/Season 01/S01E01.mkv', $filterMatch)], 'flat', $additionalFiles);

        return $this->builder()->rows($payload, [], null, [])[0]['attrs'];
    }

    /**
     * One folder row per path, in the folder view or the tree view.
     *
     * @param list<string>|null $paths
     * @return list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>
     */
    private function folderRows(?array $paths = null, bool $tree = false, ?int $matchCount = 1): array
    {
        $paths ??= [sys_get_temp_dir(), sys_get_temp_dir() . '/tabularr-no-such-directory'];
        if ($tree) {
            $treeRows = array_map(static fn(string $path): array => [
                'type' => 'folder', 'item_name' => basename($path), 'full_path' => $path, 'depth' => 2, 'parent_path' => dirname($path),
            ], $paths);

            return $this->builder()->treeRows($treeRows, $this->payload([], 'tree'), [], null, [], AdditionalFiles::MatchingFiles);
        }
        $rows = array_map(static fn(string $path): array => [
            '__row_type' => 'folder', 'group_label' => $path, 'file_count' => 1, 'match_count' => $matchCount,
        ], $paths);

        return $this->builder()->rows($this->payload($rows, 'folder'), [], null, []);
    }

    /** @return array<string, mixed> */
    private function fileRow(string $path, ?bool $filterMatch): array
    {
        return [
            'id' => 7,
            'file_path' => $path,
            'filename' => basename($path),
            'file_extension' => 'mkv',
            'exists' => true,
            'filter_match' => $filterMatch,
            'group_label' => dirname($path),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function payload(array $rows, string $view, AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles): array
    {
        return [
            'rows' => $rows,
            'state' => ['view' => $view, 'q' => '', 'additional_files' => $additionalFiles->value],
            'meta' => ['mode' => 'virtual', 'filter_narrows' => true],
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [['key' => 'file.filename']],
            'column_metadata' => [['key' => 'file.filename', 'row_key' => 'filename', 'type' => 'filename']],
        ];
    }

    private function builder(?WritePolicy $writePolicy = null): MediaGridRows
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingBool')->willReturn(false);
        $pathDisplay = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $presenters = new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $pathDisplay,
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        );

        return new MediaGridRows(
            $presenters,
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            self::createStub(TitlePathResolver::class),
            $pathDisplay,
            self::createStub(\App\Web\Repositories\RunRemovedFileCounts::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
    }
}
