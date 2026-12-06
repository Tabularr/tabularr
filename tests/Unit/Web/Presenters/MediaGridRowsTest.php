<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\ImageCache\IconCacheStore;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\FolderBreadcrumb;
use App\Web\Presenters\GridCellText;
use App\Web\Presenters\MediaGridRows;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Repositories\RunRemovedFileCounts;
use App\Web\Services\IconAvailability;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The media grid's rows: the cells each draws and the attributes that say what it is.
 */
final class MediaGridRowsTest extends TestCase
{
    private const array COLUMNS = ['file.filename', 'file.file_extension', 'file.file_size'];
    private const string FOLDER = '/library/Show/Season 01';

    /** The cells of an S01E01.mkv row: its icon and name, its extension and its size. */
    private const array FILE_CELLS = [
        '<i class="fa-solid fa-film" aria-hidden="true"></i> <span class="filename-cell-text">S01E01.mkv</span>',
        'mkv',
        '1500000000',
    ];

    /** A folder row's expand button, with the folder icons a folder that is no drive shows. */
    private const string EXPAND_BUTTON = '<i class="fa-solid fa-chevron-right folder-chevron" aria-hidden="true"></i>'
        . '<i class="fa-solid fa-fw fa-folder folder-icon-closed" aria-hidden="true"></i>'
        . '<i class="fa-solid fa-folder-open folder-icon-open" aria-hidden="true"></i></button>';

    /** The clickable crumbs of /library/Show. */
    private const string SHOW_CRUMBS = '<span class="path-crumb path-sep">/</span><span class="path-crumb path-crumb--clickable" data-path="/library" role="button" tabindex="0"><bdi>library</bdi></span>'
        . '<span class="path-crumb path-sep">/</span><span class="path-crumb path-crumb--clickable" data-path="/library/Show" role="button" tabindex="0"><bdi>Show</bdi></span>';

    private PathDisplay $pathDisplay;
    private MediaRowPresenterFactory $presenterFactory;
    private WritePolicy $writePolicy;

    /** @var array<int|string, int> What the run's removed files count in each folder. */
    private array $removedByFolder = [];

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingBool')->willReturn(false);
        $this->pathDisplay = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $this->presenterFactory = new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $this->pathDisplay,
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        );
        $writePolicy = self::createStub(WritePolicy::class);
        $writePolicy->method('verdictFor')->willReturnCallback(
            static fn(string $path): WriteVerdict => str_contains($path, 'Locked')
                ? WriteVerdict::refused(WriteRefusal::LibraryNotWritable, 'The library cannot be written.')
                : WriteVerdict::allowed(),
        );
        $this->writePolicy = $writePolicy;
    }

    public function testAFileRowCarriesItsCellsAndAttributes(): void
    {
        $row = $this->fileRow(7, 'S01E01.mkv', filterMatch: false, stale: true);
        $payload = $this->payload([$row], 'folder', 'paged', filterNarrows: true, additionalFiles: AdditionalFiles::WholeFolder);

        $rows = $this->builder()->rows($payload, ['mkv' => 'fa-film'], null, ['/library']);
        $grid = $rows[1];

        self::assertSame('file', $grid['kind']);
        self::assertSame(7, $grid['id']);
        self::assertSame(self::FILE_CELLS, $grid['cells']);
        self::assertSame([
            'title_id' => 41,
            'file_path' => self::FOLDER . '/S01E01.mkv',
            'parent_path' => self::FOLDER,
            'filename' => 'S01E01.mkv',
            'file_category' => 'video',
            'detail_url' => '/media/7/detail',
            'missing' => false,
            'stale' => true,
            'read_only' => false,
            'not_writable' => false,
            'filter_match' => false,
            'removed' => false,
            'lane_text' => "Changed since the scan. The file on disk differs from what the scan recorded.\n"
                . 'Shown with matching files from the same folder.',
            'disk_record' => '1500000000:',
        ], $grid['attrs']);
    }

    public function testAMissingFileInALibraryItCannotWriteSaysBoth(): void
    {
        $row = $this->fileRow(8, 'Locked.mkv', exists: false, folder: '/library/Locked');
        $grid = $this->builder()->rows($this->payload([$row], 'flat', 'virtual'), [], null, [])[0];

        self::assertTrue($grid['attrs']['missing']);
        self::assertTrue($grid['attrs']['read_only']);
        self::assertTrue($grid['attrs']['not_writable']);
        self::assertSame('', $grid['attrs']['parent_path']);
        self::assertSame('Missing from disk. The file is not at its path.', $grid['attrs']['lane_text']);
    }

    public function testAFolderRowCarriesItsBreadcrumbAndMatchBadge(): void
    {
        $payload = $this->payload(
            [['__row_type' => 'folder', 'group_label' => self::FOLDER, 'file_count' => 1234, 'match_count' => 5]],
            'folder',
            'virtual',
        );

        $grid = $this->builder()->rows($payload, [], null, ['/library'])[0];

        self::assertSame('folder', $grid['kind']);
        self::assertSame(self::FOLDER, $grid['id']);
        self::assertSame(
            '<button class="folder-expand-btn" aria-expanded="true" aria-label="/library/Show/Season 01">' . self::EXPAND_BUTTON
            . '<span class="folder-name folder-name--fullpath">' . self::SHOW_CRUMBS
            . '<span class="path-crumb path-sep">/</span><span class="path-crumb path-crumb--clickable" data-path="/library/Show/Season 01" role="button" tabindex="0"><bdi>Season 01</bdi></span></span>',
            $grid['cells'][0],
        );
        self::assertSame(
            '<span class="badge badge--sm badge--muted folder-file-count" data-tooltip="5 of the 1,234 files in this folder match the filter." data-folder-match-count="5" data-folder-file-count="1234">'
            . '<i class="fa-solid fa-filter" aria-hidden="true"></i><span data-folder-match-label>5 of 1,234 match</span></span>',
            $grid['cells'][1],
        );
        self::assertSame(
            ['path' => self::FOLDER, 'label' => self::FOLDER, 'file_count' => 1234, 'match_count' => 5, 'removed_count' => 0, 'removed' => false, 'missing' => false,
                'title_scope' => true, 'read_only' => false, 'not_writable' => false],
            $grid['attrs'],
        );
    }

    /** A run that lists removed files says how many of each folder's files went, and draws a folder whose files all went as removed. */
    public function testAFolderOfARunThatListsRemovedFilesSaysHowManyWent(): void
    {
        $this->removedByFolder = [self::FOLDER => 3, '/library/Gone' => 2];
        $payload = $this->payload([
            ['__row_type' => 'folder', 'group_label' => self::FOLDER, 'file_count' => 8],
            ['__row_type' => 'folder', 'group_label' => '/library/Gone', 'file_count' => 2],
            ['__row_type' => 'folder', 'group_label' => '/library/Here', 'file_count' => 4],
        ], 'folder', 'virtual', taskResultJobId: 665, listsRemovedFiles: true);

        $grid = $this->builder()->rows($payload, [], null, ['/library']);

        self::assertSame([3, 2, 0], array_map(static fn(array $row): mixed => $row['attrs']['removed_count'], $grid));
        self::assertSame([false, true, false], array_map(static fn(array $row): mixed => $row['attrs']['removed'], $grid));
        self::assertStringEndsWith('<span class="badge badge--sm badge--muted folder-removed-count" data-folder-removed-count="3">3 removed</span>', $grid[0]['cells'][1]);
        self::assertStringNotContainsString('removed', $grid[2]['cells'][1]);

        $plain = $this->builder()->rows([...$payload, 'meta' => ['mode' => 'virtual', 'filter_narrows' => false]], [], null, ['/library']);
        self::assertSame([0, 0, 0], array_map(static fn(array $row): mixed => $row['attrs']['removed_count'], $plain), 'Another run counts no removed files.');
    }

    public function testAFolderWithNoNameIsUnknownAndMissing(): void
    {
        $payload = $this->payload([['__row_type' => 'folder', 'group_label' => '', 'file_count' => 2]], 'folder', 'virtual');

        $grid = $this->builder()->rows($payload, [], null, [])[0];

        self::assertTrue($grid['attrs']['missing']);
        self::assertSame(
            '<button class="folder-expand-btn" aria-expanded="true" aria-label="Unknown">' . self::EXPAND_BUTTON
            . '<span class="folder-name folder-name--fullpath"><span class="path-crumb"><bdi>Unknown</bdi></span></span>',
            $grid['cells'][0],
        );
        self::assertSame(
            '<span class="badge badge--sm badge--danger folder-missing" data-tooltip="Missing from disk. The folder is not at its path.">'
            . '<i class="fa-solid fa-file-circle-question" aria-hidden="true"></i>Missing</span><span class="badge badge--sm badge--muted folder-file-count">2 files</span>',
            $grid['cells'][1],
        );
    }

    /** A folder says how many files it lists, and one of them draws its shared values with its own totals in place. */
    public function testAFoldersValuesAreDrawnAsACellOfOneOfItsFiles(): void
    {
        $payload = $this->payload([$this->fileRow(8, 'One.mkv'), $this->fileRow(9, 'Two.mkv')], 'folder', 'virtual');
        $payload['visible_column_keys'] = ['file.filename', 'file.file_extension', 'file.file_size'];
        $payload['column_metadata'] = array_values(MediaTableMetadata::columns());
        $cells = $this->builder()->folderCells($payload, [
            self::FOLDER => ['file' => 9, 'columns' => ['file.file_extension', 'file.file_size'], 'values' => [Cast::toString(MediaTableMetadata::columns()['file.file_size']['row_key'] ?? '') => 5_000_000_000]],
            '/library/Gone' => ['file' => 77, 'columns' => ['file.file_size'], 'values' => []],
            "/library/\xff" => ['file' => 8, 'columns' => [], 'values' => []],
        ], [], null);

        self::assertSame([self::FOLDER], array_column($cells, 'path'));
        self::assertSame(['file.file_extension', 'file.file_size'], array_keys($cells[0]['cells']));
        self::assertStringContainsString('4.66 GB', $cells[0]['cells']['file.file_size']);
        self::assertStringContainsString('mkv', $cells[0]['cells']['file.file_extension']);
    }

    /**
     * A folder value a style marks keeps the style's colors at full strength, so its cell is set
     * apart from the plain ones, which take the folder row's dim or accent look.
     */
    public function testAFolderCellAStyleMarksIsSetApartFromThePlainOnes(): void
    {
        $payload = $this->payload([['col_file_file_extension' => 'mkv'] + $this->fileRow(9, 'Two.mkv')], 'folder', 'virtual');
        $payload['visible_column_keys'] = ['file.filename', 'file.file_extension', 'file.file_size'];
        $payload['column_metadata'] = array_values(MediaTableMetadata::columns());
        $preset = new UiPreset(1, 'style', 'Marks', false, false, ['version' => 1, 'styles' => [[
            'id' => 'mkv', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'file_extension']],
            'operator' => 'eq', 'values' => ['mkv'], 'decoration' => ['fillColor' => '#ffcc00'],
        ]]], '', '');
        $payload['style_evaluator'] = new StyleEvaluator([$preset], new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()));

        $cells = $this->builder()->folderCells($payload, [
            self::FOLDER => ['file' => 9, 'columns' => ['file.file_extension', 'file.file_size'], 'values' => []],
        ], [], null)[0]['cells'];

        self::assertStringStartsWith('<span class="' . MediaGridRows::STYLED_FOLDER_VALUE . '">', $cells['file.file_extension']);
        self::assertStringContainsString('style-deco', $cells['file.file_extension']);
        self::assertStringNotContainsString(MediaGridRows::STYLED_FOLDER_VALUE, $cells['file.file_size']);
    }

    public function testAPagedFolderViewPutsAFolderRowBeforeEachFolder(): void
    {
        $rows = [
            $this->fileRow(1, 'a.mkv', filterMatch: true),
            $this->fileRow(2, 'b.mkv', filterMatch: false),
            $this->fileRow(3, 'c.mkv', folder: '/library/Other'),
        ];
        $payload = $this->payload($rows, 'folder', 'paged', filterNarrows: true, additionalFiles: AdditionalFiles::WholeFolder);

        $grid = $this->builder()->rows($payload, [], null, []);

        self::assertSame(['folder', 'file', 'file', 'folder', 'file'], array_column($grid, 'kind'));
        self::assertSame([self::FOLDER, 1, 2, '/library/Other', 3], array_column($grid, 'id'));
        self::assertSame(2, $grid[0]['attrs']['file_count']);
        self::assertSame(1, $grid[0]['attrs']['match_count']);
    }

    public function testTheFlatViewHasNoFolderRows(): void
    {
        $rows = [$this->fileRow(1, 'a.mkv'), $this->fileRow(3, 'c.mkv', folder: '/library/Other')];

        $grid = $this->builder()->rows($this->payload($rows, 'flat', 'virtual'), [], null, []);

        self::assertSame(['file', 'file'], array_column($grid, 'kind'));
    }

    public function testASingleRowIsBuiltAsTheBlockBuildsIt(): void
    {
        $row = $this->fileRow(9, 'S01E09.mkv');
        $payload = $this->payload([], 'flat', 'virtual') + ['row' => $row];

        $single = $this->builder()->singleRow($payload, 'flat', [], null, '', AdditionalFiles::MatchingFiles);
        $block = $this->builder()->rows($this->payload([$row], 'flat', 'virtual'), [], null, [])[0];

        self::assertSame($block, $single);
        self::assertNull($this->builder()->singleRow(['row' => null] + $payload, 'flat', [], null, '', AdditionalFiles::MatchingFiles));
    }

    /** A path the grid would send back is blank, because the cleaned one names another file. */
    public function testTextThatIsNotUtf8IsShownCleanedAndItsPathsAreBlank(): void
    {
        $folder = "/library/Caf\xE9";
        $row = $this->fileRow(5, "Bad\xE9.mkv", folder: $folder);
        $payload = $this->payload([$row], 'folder', 'paged');

        $grid = $this->builder()->rows($payload, ['mkv' => 'fa-film'], null, []);
        $single = $this->builder()->singleRow($this->payload([], 'folder', 'paged') + ['row' => $row], 'folder', ['mkv' => 'fa-film'], null, '', AdditionalFiles::MatchingFiles);

        self::assertNotFalse(json_encode($grid));
        self::assertSame('bytes:%2Flibrary%2FCaf%E9', $grid[0]['id']);
        self::assertSame($folder, MediaGridRows::listedPath(Cast::toString($grid[0]['id'])));
        self::assertSame('/library/Café', MediaGridRows::listedPath('/library/Café'));
        self::assertSame('', MediaGridRows::listedPath('bytes:%2Flibrary%00'), 'A NUL byte in the decoded id names no folder.');
        self::assertCount(1, InputNulByteRefusals::take());
        self::assertSame('', $grid[0]['attrs']['path']);
        self::assertTrue(mb_check_encoding(Cast::toString($grid[0]['attrs']['label']), 'UTF-8'));
        self::assertStringContainsString("Caf\u{FFFD}", strip_tags($grid[0]['cells'][0]));
        self::assertStringNotContainsString("data-path=\"/library/Caf", $grid[0]['cells'][0]);
        self::assertSame(5, $grid[1]['id']);
        self::assertSame('', $grid[1]['attrs']['file_path']);
        self::assertSame("Bad\u{FFFD}.mkv", $grid[1]['attrs']['filename']);
        self::assertSame($grid[0]['id'], $grid[1]['attrs']['parent_path']);
        self::assertSame('<i class="fa-solid fa-film" aria-hidden="true"></i> <span class="filename-cell-text">Bad�.mkv</span>', $grid[1]['cells'][0]);
        self::assertSame($grid[1], $single);
    }

    public function testTextLinesGiveEachFileItsCellsAsTextAndAFolderNoLine(): void
    {
        $rows = [
            $this->fileRow(1, 'a.mkv'),
            $this->fileRow(2, 'b & c.mkv'),
            $this->fileRow(3, 'd.mkv', folder: '/library/Other'),
        ];
        $paged = $this->payload($rows, 'folder', 'paged');
        $virtual = $this->payload([['__row_type' => 'folder', 'group_label' => self::FOLDER, 'file_count' => 2], ...$rows], 'folder', 'virtual');
        $icons = ['mkv' => 'fa-film'];

        foreach ([$paged, $virtual] as $payload) {
            $files = array_values(array_filter($this->builder()->rows($payload, $icons, null, []), static fn(array $row): bool => $row['kind'] === 'file'));
            $expected = array_map(static fn(array $row): string => implode("\t", array_map(GridCellText::fromHtml(...), $row['cells'])), $files);

            self::assertSame($expected, $this->builder()->textLines($payload, $icons, null));
        }
        self::assertSame("b & c.mkv\tmkv", implode("\t", array_slice(explode("\t", $this->builder()->textLines($paged, $icons, null)[1]), 0, 2)));
    }

    public function testTextLinesShowACellThatIsNotUtf8Cleaned(): void
    {
        $payload = $this->payload([$this->fileRow(5, "Bad\xE9.mkv")], 'flat', 'virtual');

        $line = $this->builder()->textLines($payload, ['mkv' => 'fa-film'], null)[0];
        $cells = $this->builder()->rows($payload, ['mkv' => 'fa-film'], null, [])[0]['cells'];

        self::assertSame(implode("\t", array_map(GridCellText::fromHtml(...), $cells)), $line);
        self::assertStringStartsWith("Bad\u{FFFD}.mkv\t", $line);
    }

    public function testTheColumnsKeepTheirOrderAndTheFirstConfigOfAKey(): void
    {
        $payload = $this->payload([], 'flat', 'virtual');
        $payload['visible_column_configs'] = [
            ['key' => 'file.filename', 'width' => '300px'],
            ['key' => 'file.filename', 'width' => '999px'],
        ];

        $columns = $this->builder()->columns($payload);

        self::assertSame(self::COLUMNS, $columns['keys']);
        self::assertSame('300px', $columns['configs']['file.filename']['width']);
    }

    public function testTheBreadcrumbMarksCrumbsInsideALibraryClickable(): void
    {
        self::assertSame(
            '<span class="path-crumb path-sep">/</span><span class="path-crumb"><bdi>srv</bdi></span>'
            . '<span class="path-crumb path-sep">/</span><span class="path-crumb path-crumb--clickable" data-path="/srv/tv" role="button" tabindex="0"><bdi>tv</bdi></span>',
            FolderBreadcrumb::html('/srv/tv', ['/srv/tv/'], null),
        );
        self::assertSame(
            '<span class="path-crumb"><bdi>D:</bdi></span><span class="path-crumb path-sep">\\</span><span class="path-crumb"><bdi>Media</bdi></span>',
            FolderBreadcrumb::html('D:/Media', [], null),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, bool, bool, string}> */
    public static function treeFolders(): iterable
    {
        yield 'a folder in the tree' => [
            ['type' => 'folder', 'item_name' => 'Season 01', 'full_path' => self::FOLDER, 'depth' => 3, 'parent_path' => '/library/Show'],
            false, false,
            '<button class="folder-expand-btn" aria-expanded="true" aria-label="Season 01">' . self::EXPAND_BUTTON
                . '<span class="folder-name"><bdi>Season 01</bdi></span>',
        ];
        yield 'a library root' => [
            ['type' => 'folder', 'item_name' => '/library', 'full_path' => '/library', 'depth' => 1, 'parent_path' => '', 'is_library_root' => true, 'is_hard_drive_icon' => true],
            true, true,
            '<button class="folder-expand-btn" aria-expanded="true" aria-label="/library">'
                . '<i class="fa-solid fa-chevron-right folder-chevron" aria-hidden="true"></i>'
                . '<i class="fa-solid fa-fw fa-hard-drive folder-icon-closed" aria-hidden="true"></i>'
                . '<i class="fa-solid fa-fw fa-hard-drive folder-icon-open" aria-hidden="true"></i></button>'
                . '<span class="folder-name folder-name--fullpath"><span class="path-crumb path-sep">/</span>'
                . '<span class="path-crumb path-crumb--clickable" data-path="/library" role="button" tabindex="0"><bdi>library</bdi></span></span>',
        ];
        yield 'a path-jump root' => [
            ['type' => 'folder', 'item_name' => '/library/Show', 'full_path' => '/library/Show', 'depth' => 1, 'parent_path' => '', 'is_library_root' => true, 'pre_expanded' => true],
            true, false,
            '<button class="folder-expand-btn" aria-expanded="true" aria-label="/library/Show">' . self::EXPAND_BUTTON
                . '<span class="folder-name folder-name--fullpath">' . self::SHOW_CRUMBS . '</span>',
        ];
    }

    /** @param array<string, mixed> $treeRow */
    #[\PHPUnit\Framework\Attributes\DataProvider('treeFolders')]
    public function testATreeFolderRowCarriesItsLabel(array $treeRow, bool $root, bool $hardDrive, string $label): void
    {
        $grid = $this->builder()->treeRows([$treeRow], $this->payload([], 'tree', 'tree'), [], null, ['/library'], AdditionalFiles::MatchingFiles)[0];

        self::assertSame('folder', $grid['kind']);
        self::assertSame($treeRow['full_path'], $grid['id']);
        self::assertSame($label, $grid['cells'][0]);
        self::assertSame($treeRow['depth'], $grid['attrs']['depth']);
        self::assertSame($treeRow['parent_path'], $grid['attrs']['parent_path']);
        self::assertSame(!empty($treeRow['pre_expanded']), $grid['attrs']['expanded']);
        self::assertSame($hardDrive, $grid['attrs']['library_root']);
        self::assertSame($root && !$hardDrive, $grid['attrs']['path_jump_root']);
    }

    public function testATreeFileRowCarriesItsDepthAndAPlaceholderItsPath(): void
    {
        $file = ['type' => 'file', 'depth' => 3, 'parent_path' => self::FOLDER] + $this->fileRow(7, 'S01E01.mkv');
        $placeholder = ['type' => 'file', 'depth' => 3, 'parent_path' => self::FOLDER, 'is_placeholder' => true]
            + $this->fileRow(0, 'S01E02.mkv');

        $rows = $this->builder()->treeRows([$file, $placeholder], $this->payload([], 'tree', 'tree'), ['mkv' => 'fa-film'], null, ['/library'], AdditionalFiles::MatchingFiles);

        self::assertSame(7, $rows[0]['id']);
        self::assertSame(self::FILE_CELLS, $rows[0]['cells']);
        self::assertSame(3, $rows[0]['attrs']['depth']);
        self::assertSame(self::FOLDER, $rows[0]['attrs']['parent_path']);
        self::assertFalse($rows[0]['attrs']['placeholder']);
        self::assertSame('placeholder:' . self::FOLDER . '/S01E02.mkv', $rows[1]['id']);
        self::assertTrue($rows[1]['attrs']['placeholder']);
        self::assertSame('', $rows[1]['attrs']['detail_url']);
    }

    public function testATreeMessageRowSaysWhyTheFolderShowsNoMoreFiles(): void
    {
        $rows = $this->builder()->treeRows([
            ['type' => 'filter-empty', 'depth' => 3, 'parent_path' => self::FOLDER],
            ['type' => 'truncated', 'depth' => 3, 'parent_path' => self::FOLDER, 'message' => 'Only the first 5,000 files are shown.'],
        ], $this->payload([], 'tree', 'tree'), [], null, [], AdditionalFiles::MatchingFiles);

        self::assertSame(['message', 'message'], array_column($rows, 'kind'));
        self::assertSame(['filter-empty', 'truncated'], array_map(static fn(array $row): mixed => $row['attrs']['message_type'], $rows));
        self::assertStringEndsWith('</span>No files match the current filters in this folder.', $rows[0]['cells'][0]);
        self::assertStringEndsWith('</span>Only the first 5,000 files are shown.', $rows[1]['cells'][0]);
        self::assertStringContainsString('class="filter-empty-icon"', $rows[1]['cells'][0]);
        self::assertNotSame($rows[0]['id'], $rows[1]['id']);
    }

    private function builder(): MediaGridRows
    {
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);

        $removed = self::createStub(RunRemovedFileCounts::class);
        $removed->method('byFolder')->willReturn(Result::successWithArray($this->removedByFolder));
        $removed->method('byTitle')->willReturn(Result::successWithArray([]));

        return new MediaGridRows(
            $this->presenterFactory,
            $this->writePolicy,
            $titlePathResolver,
            $this->pathDisplay,
            $removed,
            self::createStub(ResultHandler::class),
        );
    }

    /** @return array<string, mixed> */
    private function fileRow(
        int $id,
        string $filename,
        ?bool $filterMatch = null,
        bool $exists = true,
        bool $stale = false,
        string $folder = self::FOLDER,
    ): array {
        return [
            'id' => $id,
            'media_title_id' => 41,
            'file_path' => $folder . '/' . $filename,
            'filename' => $filename,
            'file_extension' => 'mkv',
            'file_size' => 1_500_000_000,
            'exists' => $exists,
            'stale' => $stale,
            'filter_match' => $filterMatch,
            'group_label' => $folder,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function payload(
        array $rows,
        string $view,
        string $mode,
        bool $filterNarrows = false,
        AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles,
        ?int $taskResultJobId = null,
        bool $listsRemovedFiles = false,
    ): array {
        return [
            'rows' => $rows,
            'state' => ['view' => $view, 'q' => '', 'additional_files' => $additionalFiles->value, 'task_result_job_id' => $taskResultJobId],
            'meta' => ['mode' => $mode, 'filter_narrows' => $filterNarrows, 'lists_removed_files' => $listsRemovedFiles],
            'visible_column_keys' => self::COLUMNS,
            'visible_column_configs' => [['key' => 'file.filename', 'width' => '300px']],
            'column_metadata' => [
                ['key' => 'file.filename', 'row_key' => 'filename', 'type' => 'filename'],
                ['key' => 'file.file_extension', 'row_key' => 'file_extension', 'type' => 'text'],
                ['key' => 'file.file_size', 'row_key' => 'file_size', 'type' => 'bytes'],
            ],
        ];
    }
}
