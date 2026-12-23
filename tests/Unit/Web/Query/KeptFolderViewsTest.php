<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Library\Libraries\LibraryRepository;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\DefaultFolderViewCount;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Services\WorkFolderScope;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;
use Tests\Support\Web\SharedQuerySetsFixture;

/**
 * Mirrors: src/Web/Query/KeptFolderViews.php
 *
 * A Folder view counted while a task run runs is kept, and each page after brings it up to date
 * from the files the journal names, so its counts stay those of a full count whatever a scan writes:
 * a new file, a removed one, one moved to another folder, a new extension, a media item moved to
 * another title, and a title of another kind. A view with no run is counted the usual way, a view
 * whose filter reads a table the journal does not cover goes stale when that table changes, a view
 * whose filter reads another file's row is never kept, and the pruning keeps every row a kept view
 * still needs.
 */
final class KeptFolderViewsTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private bool $running = true;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::keptFolderViewStatements(), ...RuntimeSchema::keptFolderViewReadStatements(), ...RuntimeSchema::keptFlatOrderStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->seedTitle(1, 'Alpha', '/media/Alpha', ['kind' => 'series']);
        $this->seedTitle(2, 'Beta', '/media/Beta', ['kind' => 'movie']);
        $this->seedFile(100, 1, '/media/Alpha/Season 01/a1.mkv');
        $this->seedFile(101, 1, '/media/Alpha/Season 01/a1.srt');
        $this->seedFile(102, 1, '/media/Alpha/Season 02/a2.mkv');
        $this->seedFile(200, 2, '/media/Beta/b.mkv');
        $this->seedFile(201, 2, '/media/Beta/b.srt');
        // A work folder, whose files the page leaves out as the Media page does.
        $this->exec("INSERT INTO libraries (id, name, kind) VALUES (9, 'Work', 'work_folder')");
        $this->seedFile(202, 2, '/work/Beta/b.mkv');
        $this->exec('UPDATE media_files SET library_id = 9 WHERE id = 202');
        // The seed's write is no change a case makes, so the journal starts empty.
        $this->exec('DELETE FROM media_changes');
    }

    /** @param list<array<string, mixed>> $rules */
    #[\PHPUnit\Framework\Attributes\DataProvider('filters')]
    public function testTheKeptCountsStayThoseOfAFullCountWhateverAScanWrites(array $rules): void
    {
        $paginator = $this->paginator();
        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules), 'The first count builds the view.');
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views'));

        $writes = [
            'a new file in a new folder' => "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (300, 10, '/media/Alpha/Season 03/a3.mkv', 'a3.mkv', 'mkv', 1, 1, 'now')",
            'a new subtitle beside it' => "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (301, 10, '/media/Alpha/Season 03/a3.srt', 'a3.srt', 'srt', 1, 1, 'now')",
            'a file removed' => "UPDATE media_files SET deleted_at = 'now' WHERE id = 102",
            'a file moved to another folder' => "UPDATE media_files SET file_path = '/media/Beta/a1.srt' WHERE id = 101",
            'a folder spelled in other capital letters' => "UPDATE media_files SET file_path = '/media/alpha/Season 01/a1.mkv' WHERE id = 100",
            'a new extension' => "UPDATE media_files SET file_extension = 'srt' WHERE id = 200",
            'a media item moved to another title' => 'UPDATE media_items SET media_title_id = 1 WHERE id = 20',
            'a title of another kind' => "UPDATE media_titles SET kind = 'movie' WHERE id = 1",
            'a file deleted outright' => 'DELETE FROM media_files WHERE id = 201',
            'a removed file back' => 'UPDATE media_files SET deleted_at = NULL WHERE id = 102',
            'a file moved into the work folder' => 'UPDATE media_files SET library_id = 9 WHERE id = 100',
            'a file moved out of it' => 'UPDATE media_files SET library_id = NULL WHERE id = 202',
        ];
        foreach ($writes as $write => $sql) {
            $this->exec($sql);
            self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules), 'After ' . $write);
        }
        self::assertSame($this->fullCount($rules), $this->pageCount($this->paginator(), $rules), 'Another worker reads the same counts.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function filters(): iterable
    {
        yield 'no filter' => [[]];
        yield 'the srt extension' => [[['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'enabled' => true]]];
        yield 'series titles' => [[['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]]];
    }

    /**
     * A page of a kept view lists the folders it keeps, which match the folders the page groups
     * from the files on every page, a name in two spellings of capital letters included.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('filters')]
    public function testAPageOfAKeptViewListsTheSameFoldersAsOneThatGroupsTheFiles(array $rules): void
    {
        $paginator = $this->paginator();
        $this->pageCount($paginator, $rules);
        $this->seedFile(300, 1, '/media/alpha/Season 01/a3.srt');
        $this->seedFile(301, 2, '/media/Beta/Extras/b2.mkv');
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 102");
        $grouped = $this->paginator(kept: false);

        for ($page = 1; $page <= 5; $page++) {
            $state = $this->state($rules);
            $state->perPage = 3;
            $state->page = $page;
            $keptPage = $paginator->fetch($state, []);
            self::assertTrue($keptPage->isSuccess(), $keptPage->getMessage());
            self::assertNotNull($this->keptViews()->window($state->cacheKey(), $keptPage->getValue()['total_files'], $state->offset(), $state->offset() + 3), 'Page ' . $page . ' reads the kept folders.');
            $other = $this->state($rules);
            $other->perPage = 3;
            $other->page = $page;
            $groupedPage = $grouped->fetch($other, []);
            self::assertTrue($groupedPage->isSuccess(), $groupedPage->getMessage());
            self::assertSame($groupedPage->getValue()['folder_plan'], $keptPage->getValue()['folder_plan'], 'Page ' . $page);
            self::assertSame($groupedPage->getValue()['total_rows'], $keptPage->getValue()['total_rows'], 'Page ' . $page);
        }
    }

    /** A page of a kept view takes its folders from the kept view rather than grouping the files again. */
    public function testAPageReadsItsFoldersFromTheKeptView(): void
    {
        $paginator = $this->paginator();
        $this->pageCount($paginator, []);
        $this->exec("UPDATE runtime.cache_folder_view_dirs SET files = files + 10 WHERE directory = '/media/Alpha/Season 01'");

        $page = $paginator->fetch($this->state([]), []);

        self::assertTrue($page->isSuccess(), $page->getMessage());
        $folders = array_column(array_filter($page->getValue()['folder_plan'], static fn(array $entry): bool => $entry['kind'] === 'folder'), 'file_count', 'group_label');
        self::assertSame(12, $folders['/media/Alpha/Season 01'] ?? null);
    }

    /**
     * THE-FIRST-JUMP-FAR-DOWN-THE-FOLDER-VIEW-IS-QUICK-AGAIN: the first block far down a view with no
     * filter after a change reads its folders from the view a scan kept and walks no folder, leaves the
     * walk that stores their places for after its answer, and the next block reads those places. Each
     * block is the one a paginator that keeps nothing gives, with Natural sorting too, whose order the
     * kept view does not have, so that block walks the folders as before.
     */
    public function testTheFirstBlockFarDownAfterAChangeReadsTheKeptViewAndStoresThePlacesLater(): void
    {
        $this->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 11000)
            INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT 1000 + i, 10, printf('/many/%s %d/F.mkv', CASE WHEN i % 7 = 0 THEN 'show' ELSE 'Show' END, i), 'F.mkv', 'mkv', 1, 1, '2026-12-23 00:00:00' FROM n");
        $paginator = $this->paginator(places: true);
        $this->pageCount($paginator, []);
        $this->running = false;
        $fresh = $this->paginator(kept: false);
        $block = static function (FolderInterleavedPaginator $of, MediaQueryState $state, int $page): array {
            $state->perPage = 200;
            $state->page = $page;
            $read = $of->fetch($state, []);
            self::assertTrue($read->isSuccess(), $read->getMessage());

            return ['ids' => array_map(static fn($row): int => $row->id, $read->getValue()['rows']), 'plan' => $read->getValue()['folder_plan'], 'rows' => $read->getValue()['total_rows']];
        };
        $stored = fn(): int => RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_query_set_folders'));

        $this->exec("UPDATE media_files SET file_path = '/many/a new first folder/F.mkv' WHERE id = 5000");
        $first = $this->state([]);
        self::assertSame($block($fresh, $this->state([]), 105), $block($paginator, $first, 105), 'The first block after the change.');
        self::assertSame(0, $stored(), 'The first block walked the folders before it answered.');
        self::assertNotNull($first->afterAnswer, 'The first block left nothing for after its answer.');
        ($first->afterAnswer)();
        self::assertGreaterThan(0, $stored(), 'The places were not stored after the answer.');

        $second = $this->state([]);
        self::assertSame($block($fresh, $this->state([]), 105), $block($paginator, $second, 105), 'The second block.');
        self::assertNull($second->afterAnswer, 'The second block found the places and leaves no work.');

        $near = $this->state([]);
        self::assertSame($block($fresh, $this->state([]), 2), $block($paginator, $near, 2), 'A block near the start.');
        self::assertNull($near->afterAnswer, 'A block near the start leaves no work.');

        $this->exec('UPDATE media_files SET file_size = 2 WHERE id = 5000');
        $this->running = true;
        $running = $this->state([]);
        self::assertSame($block($fresh, $this->state([]), 105), $block($paginator, $running, 105), 'While a run writes.');
        self::assertNull($running->afterAnswer, 'A run would leave the places unread again.');

        $this->running = false;
        [$natural, $naturalFresh] = [$this->state([]), $this->state([])];
        $natural->naturalSort = $naturalFresh->naturalSort = true;
        self::assertSame($block($fresh, $naturalFresh, 105), $block($paginator, $natural, 105), 'With Natural sorting.');
        self::assertNull($natural->afterAnswer);
    }

    /** The kept totals are moved by the files that changed, so a page after a write counts nothing else. */
    public function testAPageDuringARunCountsOnlyTheFilesThatChanged(): void
    {
        $paginator = $this->paginator();
        self::assertSame(5, $this->pageCount($paginator, [])['files']);
        $this->exec('UPDATE runtime.cache_folder_views SET total_files = total_files + 100');

        $this->seedFile(300, 1, '/media/Alpha/Season 01/a3.mkv');

        self::assertSame(106, $this->pageCount($paginator, [])['files'], 'The page added the new file to the kept count.');
    }

    public function testAViewWithNoRunIsCountedTheUsualWay(): void
    {
        $this->running = false;

        self::assertSame($this->fullCount([]), $this->pageCount($this->paginator(), []));

        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_folder_views'));
    }

    /** A view whose filter reads a file's music tags is kept by the change count of the tags, and a write to them leaves the view stale. */
    public function testAWriteToATableTheJournalDoesNotCoverLeavesTheViewStale(): void
    {
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album) VALUES (100, 'Shades of Purple')");
        $rules = [['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple'], 'enabled' => true]];
        $paginator = $this->paginator();
        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'));

        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album) VALUES (200, 'Shades of Purple')");

        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 1'));
    }

    /**
     * The journal names each file whose video, audio, or text track a scan adds, changes, or
     * removes, so a view whose filter reads a track, such as one of the 4K files, stays kept and
     * exact across the writes of a scan that reads MediaInfo rather than going stale on the first.
     */
    public function testAViewOfATrackStaysKeptAcrossItsWrites(): void
    {
        $this->exec('INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, width) VALUES (100, 0, 3840)');
        $this->exec('INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, width) VALUES (102, 0, 1920)');
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, language) VALUES (100, 1, 'en')");
        $this->exec('DELETE FROM media_changes');
        $views = [
            'video' => [['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3840'], 'enabled' => true]],
            'audio' => [['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'enabled' => true]],
            'text' => [['source' => 'text', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'enabled' => true]],
        ];
        $paginator = $this->paginator();
        foreach ($views as $rules) {
            self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));
        }
        self::assertCount(3, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'));

        $writes = [
            'a new video track' => fn() => $this->exec('INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, width) VALUES (200, 0, 3840)'),
            'a changed width' => fn() => $this->exec('UPDATE mediainfo_video_tracks SET width = 3840 WHERE media_file_id = 102'),
            'a width no longer matching' => fn() => $this->exec('UPDATE mediainfo_video_tracks SET width = 1280 WHERE media_file_id = 100'),
            'a removed video track' => fn() => $this->exec('DELETE FROM mediainfo_video_tracks WHERE media_file_id = 200'),
            'a new audio track' => fn() => $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, language) VALUES (102, 1, 'en')"),
            'a removed audio track' => fn() => $this->exec('DELETE FROM mediainfo_audio_tracks WHERE media_file_id = 100'),
            'a new text track' => fn() => $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, language) VALUES (200, 2, 'en')"),
            'a changed text language' => fn() => $this->exec("UPDATE mediainfo_text_tracks SET language = 'fr' WHERE media_file_id = 200"),
        ];
        foreach ($writes as $write => $apply) {
            $apply();
            foreach ($views as $view => $rules) {
                self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules), 'The ' . $view . ' view after ' . $write);
            }
            self::assertCount(3, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'), 'Still kept after ' . $write);
        }
    }

    /**
     * The journal names each file whose general MediaInfo row a scan adds, changes, or removes, so a
     * view whose filter reads that row, such as one of the files with no subtitles, stays kept and
     * exact across those writes rather than going stale on the first one.
     */
    public function testAViewOfTheGeneralMediaInfoStaysKeptAcrossItsWrites(): void
    {
        $this->seedGeneral(100, 'Matroska', 100.0);
        $this->seedGeneral(102, 'AVI', 100.0);
        $this->exec('DELETE FROM media_changes');
        $rules = [['source' => 'general', 'field' => 'format', 'operator' => 'eq', 'values' => ['Matroska'], 'enabled' => true]];
        $paginator = $this->paginator();
        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));

        $writes = [
            'a new general row' => fn() => $this->seedGeneral(200, 'Matroska', 100.0),
            'a changed format' => fn() => $this->exec("UPDATE mediainfo_general_tracks SET format = 'Matroska' WHERE media_file_id = 102"),
            'a format no longer matching' => fn() => $this->exec("UPDATE mediainfo_general_tracks SET format = 'AVI' WHERE media_file_id = 100"),
            'a removed general row' => fn() => $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 200'),
        ];
        foreach ($writes as $write => $apply) {
            $apply();
            self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules), 'After ' . $write);
            self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'), 'Still kept after ' . $write);
        }
    }

    /**
     * 762 2 WAITING-VALUES: a Folder view of a rule on a value Tabularr works out leaves out a file
     * whose value waits, and stays kept and exact across the background runner's writes. Its count
     * reads the rule's set of general rows, which once listed a waiting file as a match.
     */
    public function testAViewOfAValueTabularrWorksOutStaysKeptWhileItsFilesWaitAndAfter(): void
    {
        $this->seedGeneral(100, 'Matroska', 100.0);
        $this->seedGeneral(102, 'Matroska', 10.0);
        $this->seedGeneral(200, 'Matroska', 100.0);
        $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION);
        $this->exec('DELETE FROM media_changes');
        $rules = [['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['50'], 'enabled' => true]];
        $paginator = $this->paginator();
        self::assertSame(2, $this->pageCount($paginator, $rules)['files']);

        // The files the rule takes after each write: a file whose duration waits is left out.
        $writes = [
            'an update that leaves a file waiting' => [fn() => $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0 WHERE media_file_id = 100'), 1],
            'a second file waiting' => [fn() => $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0 WHERE media_file_id = 200'), 0],
            'a file worked out to a value the rule no longer takes' => [fn() => $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION . ', duration = 20.0 WHERE media_file_id = 100'), 0],
            'the last file worked out' => [fn() => $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION . ' WHERE media_file_id = 200'), 1],
        ];
        foreach ($writes as $write => [$apply, $files]) {
            $apply();
            self::assertSame($files, $this->fullCount($rules)['files'], 'Counted in full after ' . $write);
            self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules), 'After ' . $write);
            self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'), 'Still kept after ' . $write);
        }
    }

    /**
     * A filter whose rule this request read into a set is a TEMP table of the worker's own
     * connection, which the journal does not see, so the kept view reads the rule in its own form
     * and stays kept and exact across the writes, where it was counted in full for each one.
     */
    public function testAViewWhoseRuleThisRequestReadIntoASetStaysKeptAcrossItsWrites(): void
    {
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, language) VALUES (100, 2, 'en')");
        $this->exec('DELETE FROM media_changes');
        $rules = [['source' => 'text', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'enabled' => true]];
        $fingerprint = (new FilterConditionBuilder())->collectFilterSetSources($rules)[0]->fingerprint;
        $this->exec('CREATE TEMP TABLE tbr_filter_set_id_0 (id INTEGER PRIMARY KEY)');
        $fill = static fn(): string => "DELETE FROM temp.tbr_filter_set_id_0; INSERT INTO temp.tbr_filter_set_id_0 (id) SELECT DISTINCT media_file_id FROM mediainfo_text_tracks WHERE language = 'en'";
        $this->exec($fill());
        $withSet = function () use ($rules, $fingerprint): MediaQueryState {
            $state = $this->state($rules);
            $state->materializedFilterSets = [$fingerprint => 'tbr_filter_set_id_0'];

            return $state;
        };
        $paginator = $this->paginator();
        $page = static function () use ($paginator, $withSet): array {
            $result = $paginator->fetch($withSet(), []);
            self::assertTrue($result->isSuccess(), $result->getMessage());

            return ['files' => $result->getValue()['total_files'], 'folders' => $result->getValue()['total_rows'] - $result->getValue()['total_files']];
        };
        self::assertSame($this->fullCount($rules), $page());
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'), 'The view is kept.');

        foreach (["INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, language) VALUES (200, 2, 'en')", "UPDATE mediainfo_text_tracks SET language = 'fr' WHERE media_file_id = 100"] as $write) {
            $this->exec($write);
            $this->exec($fill());
            self::assertSame($this->fullCount($rules), $page(), 'After ' . $write);
            self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views WHERE stale = 0'), 'Still kept after ' . $write);
        }
    }

    /**
     * FOLDER-VIEW-CATCH-UP-MEMORY 1: a row of a title stands for every file of the title, so a view
     * whose journal holds a few title rows that stand for more files than the cap is built again
     * rather than brought up to date. The cap once counted the rows, so the thousands of new titles
     * the initial scan after a purge filled in passed it, and the catch-up that read their 316,000
     * files ran the web worker out of memory on every open of the view.
     */
    public function testAViewWhoseTitleRowsStandForMoreFilesThanTheCapIsBuiltAgain(): void
    {
        $this->seedFiles(1, 1000, SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES + 1);
        $paginator = $this->paginator();
        self::assertSame($this->fullCount([]), $this->pageCount($paginator, []));
        $this->exec('UPDATE runtime.cache_folder_views SET built_at = 0');

        $this->exec('UPDATE media_titles SET release_year = 2001 WHERE id = 1');
        self::assertCount(1, $this->rows('SELECT seq FROM media_changes'), 'One row of the journal stands for every file of the title.');

        self::assertSame($this->fullCount([]), $this->pageCount($paginator, []));
        self::assertNotSame(0, RowCast::int($this->db->querySingle('SELECT built_at FROM runtime.cache_folder_views')), 'The view was built again.');
    }

    /**
     * FOLDER-VIEW-CATCH-UP-MEMORY 1: a catch-up moves the files that changed in SQLite, so the
     * memory PHP takes for it is the same for 1,000 changed files as for 40,000, each leaving the
     * view and each joining it again. A catch-up that read them into PHP arrays grew by about 400
     * bytes a file, which is what ran the worker out of its 256 MB.
     */
    public function testACatchUpTakesNoMoreMemoryForMoreChangedFiles(): void
    {
        $this->seedTitle(3, 'Gamma', '/media/Gamma', ['kind' => 'series']);
        $this->seedTitle(4, 'Delta', '/media/Delta', ['kind' => 'series']);
        $this->seedFiles(3, 10_000, 1_000);
        $this->seedFiles(4, 20_000, 40_000);
        $rules = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]];
        $paginator = $this->paginator();
        $this->pageCount($paginator, $rules);
        $this->exec('UPDATE runtime.cache_folder_views SET built_at = 0');

        $growth = [];
        foreach ([3 => 1_000, 4 => 40_000] as $titleId => $files) {
            foreach (['movie', 'series'] as $kind) {
                $this->exec("UPDATE media_titles SET kind = '{$kind}' WHERE id = {$titleId}");
                gc_collect_cycles();
                memory_reset_peak_usage();
                $before = memory_get_usage();
                $counted = $this->pageCount($paginator, $rules);
                $growth[$files][] = memory_get_peak_usage() - $before;
                self::assertSame($this->fullCount($rules), $counted, 'After title ' . $titleId . ' became a ' . $kind);
            }
        }

        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT built_at FROM runtime.cache_folder_views')), 'Each page brought the view up to date rather than built it.');
        self::assertLessThan(1_048_576, max($growth[40_000]) - max($growth[1_000]), 'A catch-up of 40,000 files took more memory than one of 1,000.');
    }

    public function testAFilterThatReadsAnotherFilesRowIsNeverKept(): void
    {
        $kept = $this->keptViews();
        $query = new BuiltQuery(
            "SELECT mf.id AS file_id, mf.directory AS directory FROM media_files mf WHERE EXISTS (SELECT 1 FROM media_files other WHERE other.directory = mf.directory AND other.id <> mf.id)",
            [],
        );

        self::assertNull($kept->totals('other files', static fn(bool $changedOnly): BuiltQuery => $query, true));
        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_folder_views'));
    }

    /** The pruning deletes the journal's rows every kept view applied, and a view behind its mark is built again. */
    public function testThePruningKeepsWhatAKeptViewNeedsAndAViewBehindItIsBuiltAgain(): void
    {
        $paginator = $this->paginator();
        $this->pageCount($paginator, []);
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 102");
        $this->pageCount($paginator, []);
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 200");
        self::assertCount(2, $this->rows('SELECT seq FROM media_changes'));

        self::assertSame(1, self::assertSucceeded($this->keptViews()->prune(time())), 'The row the view applied is deleted, and the one it did not apply is kept.');

        $this->exec('UPDATE runtime.cache_folder_views SET journal_seq = 0, total_files = 99');
        self::assertSame($this->fullCount([]), $this->pageCount($paginator, []), 'A view behind the pruned rows is built again.');
    }

    /**
     * A restore brings back other files with no journal row for any of them, and the settlement
     * gives the journal a new token, so a view kept of the replaced database is built again.
     */
    public function testAViewKeptBeforeARestoreIsBuiltAgain(): void
    {
        $paginator = $this->paginator();
        $this->pageCount($paginator, []);
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id IN (102, 200)");
        $this->exec('DELETE FROM media_changes');

        $this->exec(MediaChangeJournal::RENEW_TOKEN);

        self::assertSame($this->fullCount([]), $this->pageCount($paginator, []));
    }

    /**
     * A view a page read with no run running is counted the usual way and kept by none, and the run
     * that starts next builds it before its writes, from the queries the page wrote, so its pages
     * bring it up to date from the files that changed and build none of it again.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('filters')]
    public function testARunBuildsTheViewsAPageReadAsItStartsSoItsPagesBuildNone(array $rules): void
    {
        $this->running = false;
        $paginator = $this->paginator();
        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));
        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_folder_views'), 'With no run the page keeps no view.');
        self::assertCount(1, $this->rows('SELECT view_key FROM runtime.cache_folder_view_reads'), 'The page wrote that it read the view.');

        $this->running = true;
        $this->keptViews()->buildBeforeRun();

        self::assertSame([$this->fullCount($rules)['files']], array_map(static fn(array $row): int => RowCast::int($row['total_files'] ?? null), $this->rows('SELECT total_files FROM runtime.cache_folder_views')), 'The run built the view before its writes.');
        $this->exec('UPDATE runtime.cache_folder_views SET built_at = 0');
        $this->seedFile(300, 1, '/media/Alpha/Season 03/a3.srt');
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 102");

        self::assertSame($this->fullCount($rules), $this->pageCount($paginator, $rules));
        self::assertSame([0], array_map(static fn(array $row): int => RowCast::int($row['built_at'] ?? null), $this->rows('SELECT built_at FROM runtime.cache_folder_views')), 'The page built nothing.');
    }

    /** A run builds only the views a page read in the last day. */
    public function testARunBuildsNoViewAPageReadMoreThanADayAgo(): void
    {
        $this->running = false;
        $this->pageCount($this->paginator(), []);
        $this->exec('UPDATE runtime.cache_folder_view_reads SET read_at = read_at - 90000');

        $this->keptViews()->buildBeforeRun();

        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_folder_views'));
    }

    /** A view whose filter the journal cannot keep is forgotten by the run, so no later run tries it again. */
    public function testARunForgetsAReadViewTheJournalCannotKeep(): void
    {
        $query = new BuiltQuery('SELECT mf.id AS file_id, mf.directory AS directory FROM media_files mf WHERE EXISTS (SELECT 1 FROM media_files other WHERE other.directory = mf.directory AND other.id <> mf.id)', []);
        $this->running = false;
        self::assertNull($this->keptViews()->totals('other files', static fn(bool $changedOnly): BuiltQuery => $query));
        self::assertCount(1, $this->rows('SELECT view_key FROM runtime.cache_folder_view_reads'));

        $this->keptViews()->buildBeforeRun();

        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_folder_views'));
        self::assertSame([], $this->rows('SELECT view_key FROM runtime.cache_folder_view_reads'));
    }

    /** The run end builds the view it counts, so the next run's pages find it kept. */
    public function testTheRunEndBuildsTheViewItCounts(): void
    {
        $this->running = false;
        $state = $this->state([]);

        self::assertSucceeded($this->paginator()->countView($state, true));

        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views'));
        self::assertSame($this->fullCount([])['files'], RowCast::int($this->db->querySingle('SELECT total_files FROM runtime.cache_folder_views')));
    }

    /**
     * REVIEW-FILES-SCAN-AND-SCHEMA 3: the count a task run makes as it ends is no page's read, so it
     * leaves the time a page last read the view as it was. Were it written, every run would renew it,
     * and each later run would build the view before its writes though nobody opened it again.
     */
    public function testTheRunEndCountLeavesThePagesReadTimeAsItWas(): void
    {
        $this->running = false;
        $this->pageCount($this->paginator(), []);
        $this->exec('UPDATE runtime.cache_folder_view_reads SET read_at = read_at - 7200');
        $readAt = $this->rows('SELECT view_key, read_at FROM runtime.cache_folder_view_reads');
        self::assertCount(1, $readAt);
        $this->exec("INSERT OR IGNORE INTO cache_folder_counts (cache_key, total_files, total_dirs, stamp, computed_at) VALUES ('" . $this->state([])->cacheKey() . "', 1, 1, 0, CURRENT_TIMESTAMP)");
        $this->seedFile(300, 1, '/media/Alpha/Season 03/a3.mkv');

        $results = new ResultHandler($this->logger);
        (new DefaultFolderViewCount(
            $this->paginator(),
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            new LibraryRepository(new SystemMonotonicClock(), $this->main, $this->factory, $this->logger, self::createStub(VersionedCache::class), $results),
            $this->logger,
            $results,
        ))->countAfterRun();

        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_folder_views'), 'The run end counted the view.');
        self::assertSame($readAt, $this->rows('SELECT view_key, read_at FROM runtime.cache_folder_view_reads'), 'The run end wrote a read of the view.');
    }

    /**
     * The files and folders a page reports.
     *
     * @param list<array<string, mixed>> $rules
     * @return array{files: int, folders: int}
     */
    private function pageCount(FolderInterleavedPaginator $paginator, array $rules): array
    {
        $page = $paginator->fetch($this->state($rules), []);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return ['files' => $page->getValue()['total_files'], 'folders' => $page->getValue()['total_rows'] - $page->getValue()['total_files']];
    }

    /**
     * The files and folders of the view, counted from every file.
     *
     * @param list<array<string, mixed>> $rules
     * @return array{files: int, folders: int}
     */
    private function fullCount(array $rules): array
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->state($rules));
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement);
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return ['files' => RowCast::int($row['total_files'] ?? null), 'folders' => RowCast::int($row['total_dirs'] ?? null)];
    }

    /**
     * Seeds `$count` files of the title `$titleId` from the id `$firstId`, fifty to a folder, in one
     * statement, and empties the journal again.
     */
    private function seedFiles(int $titleId, int $firstId, int $count): void
    {
        $title = RowCast::string($this->db->querySingle('SELECT title_path FROM media_titles WHERE id = ' . $titleId));
        $this->exec("WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < {$count} - 1)
            INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT {$firstId} + i, {$titleId} * 10, '{$title}/Disc ' || (i / 50) || '/t' || i || '.flac', 't' || i || '.flac', 'flac', 1024, 1, '2026-08-31 00:00:00' FROM n");
        $this->exec('DELETE FROM media_changes');
    }

    /** @param list<array<string, mixed>> $rules */
    private function state(array $rules): MediaQueryState
    {
        $state = MediaQueryState::folderViewDefault();
        $state->filterRules = $rules;
        WorkFolderScope::apply($state, [9]);

        return $state;
    }

    /**
     * A paginator of its own, as each FrankenPHP worker has one over the shared database, which with
     * `$places` also keeps where the folders of a view far down it stand.
     */
    private function paginator(bool $kept = true, bool $places = false): FolderInterleavedPaginator
    {
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger));
        $structures = $places
            ? new FolderStructureKeeper(new SystemMonotonicClock(), $this->main, $this->factory, $this->logger, new ResultHandler($this->logger), $probe, SharedQuerySetsFixture::store($this->main, $this->logger), $this->writers())
            : self::createStub(FolderStructureKeeper::class);

        return new FolderInterleavedPaginator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $this->factory,
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            new ResultHandler($this->logger),
            RowHydratorFactory::withoutDiskCheck(),
            new TransientCountMemo($probe),
            self::createStub(FolderSetMaterializer::class),
            $structures,
            new FolderCountLock(sys_get_temp_dir()),
            $kept ? $this->keptViews() : self::createStub(KeptFolderViews::class),
        );
    }

    private function writers(): RunningWriters
    {
        return new class (fn(): bool => $this->running) implements RunningWriters {
            /** @param \Closure(): bool $running */
            public function __construct(private readonly \Closure $running) {}

            public function anyRunning(): bool
            {
                return ($this->running)();
            }
        };
    }

    private function keptViews(): KeptFolderViews
    {
        $results = new ResultHandler($this->logger);

        return new KeptFolderViews($this->main, $this->factory, $this->logger, $results, new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results), $this->writers(), new SystemMonotonicClock(), new FolderCountLock(sys_get_temp_dir()));
    }
}
