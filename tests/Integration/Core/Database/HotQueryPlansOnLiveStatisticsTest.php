<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Artwork\RefreshedTitlePictures;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Library\Identity\TitleMergeRepository;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Owed\RenamedFileReads;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\OwedRenameRows;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\State\TitleTagSendStatus;
use App\Library\TitleTags\State\TitleTagSource;
use App\Library\ValueObjects\ScanGates;
use App\MediaManager\FileRecords\OwedFileRecordRepository;
use App\MediaProcessing\Subtitles\Checks\OwedTrackListingRepository;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckStore;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileStore;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\Plexmatch\PlexmatchNoLineRepository;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\EpisodeMap\AirDateFilePlacer;
use App\Nfo\Source\NfoSource;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\SharedTitleSets;
use App\Web\Query\TitleTagHistoryQuery;
use App\Web\Repositories\CompareProvidersRepository;
use App\Web\Repositories\CompareSites;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\TrashLedgerRepository;
use App\Web\Services\TitleManagerLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each speedup that chose an index for a query a person waits on still gets that index, on the
 * schema a fresh install builds and with the planner statistics of a large library, so SQLite
 * plans as it does on a production server. The query is the real one: a test builds it with the
 * builder the page uses, or runs the repository the page reads and plans every statement it ran.
 *
 * A plan does not move with the machine's load, which is why the gate can hold it. A plan test
 * whose table holds a few rows and statistics of its own says less: SQLite seeks almost anything
 * in a small table, and a hand-copied index passes while the schema lacks it. The statistics come
 * from {@see LiveLibraryStatistics}, and docs/CODING_STANDARDS.md "Speed checks" lists the speedup
 * each test holds.
 */
final class HotQueryPlansOnLiveStatisticsTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('hot-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /**
     * TABLE-LOAD-PERFORMANCE 1: a Folder view whose one rule names a library counts that
     * library's files through the library's own folder index, where walking every library's
     * folders tested each file of the library: 110 ms against 1,736 ms on a large library.
     */
    public function testAFolderViewCountOfALibraryRuleSeeksTheLibrarysFolderIndex(): void
    {
        $state = $this->folderState();
        $state->filterRules = [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['3'], 'connector' => 'and']];

        $plan = $this->planOf((new FolderGroupQueryBuilder())->buildGroupCountQuery($state));

        self::assertStringContainsString('USING INDEX idx_media_files_group_dir_by_library (library_id=?)', $plan);
    }

    /**
     * TABLE-LOAD-PERFORMANCE 1: a File Extension rule that keeps few files counts them through
     * the extension's index, where the walk of every folder tested each file: 8 ms against
     * 1,626 ms for srt on a large library.
     */
    public function testAFolderViewCountOfANarrowExtensionRuleSeeksTheExtensionIndex(): void
    {
        $state = $this->folderState();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'connector' => 'and']];

        $plan = $this->planOf((new FolderGroupQueryBuilder())->buildGroupCountQuery($state, [], 1));

        self::assertStringContainsString('USING INDEX idx_media_files_sort_file_extension', $plan);
        self::assertStringNotContainsString('SCAN mf', $plan);
    }

    /**
     * METADATA-MATCHES-COLD-SPEED: the episodes each media server shows are summed from the
     * index of a server's series and their episode counts alone, where every title row of each
     * server was read: 7 ms against 209 ms on a large library.
     */
    public function testTheEpisodesEachServerShowsAreSummedFromTheirIndexAlone(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(ShownEpisodeRepository::class)->servers([ShownEpisodeKind::Another, ShownEpisodeKind::Unmatched])->isSuccess());

        self::assertStringContainsString('USING COVERING INDEX idx_mediaserver_titles_series_leaves', $this->naming($plans, 'mediaserver_titles'));
    }

    /**
     * MATCH-DECISION-REACHES-PLEX: the notice after Confirm on Metadata Matches names the media
     * servers that take the title's text, which it reads from the title's own server items
     * through the index of their title, and never from every item of a server.
     */
    /**
     * SUBTITLE-SYNC-NEW-SUBTITLES: a page of New Subtitles and the media panel read the checks of
     * their subtitles against the speech by key, and the speech profile and the ask of a video by
     * its id, so neither reads every check or profile Tabularr keeps. Whether a check or an ask
     * waits reads the partial index of the waiting rows alone.
     */
    public function testTheSpeechChecksAndProfilesOfAPageSeekTheirKeys(): void
    {
        $checks = $this->service(SpeechCheckStore::class);
        $asks = $this->service(SpeechProfileAsks::class);
        $profiles = $this->service(SpeechProfileStore::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $checks->find(['file:/m/a.es.srt|1:2|3:4'])->isSuccess()
            && $checks->owedState()->isSuccess()
            && $asks->of(7)->isSuccess()
            && $asks->refusalOf(7)->isSuccess()
            && $asks->owedState()->isSuccess()
            && $profiles->find(7)->isSuccess()
            && $profiles->keptStream(7)->isSuccess());

        $checkPlans = $this->naming($plans, 'cache_speech_checks');
        self::assertStringContainsString('SEARCH c USING INDEX sqlite_autoindex_cache_speech_checks_1 (subject_key=?)', $checkPlans);
        self::assertStringContainsString('USING INDEX idx_cache_speech_checks_owed', $checkPlans);
        self::assertStringContainsString('USING COVERING INDEX idx_scan_owed_work_items_speech', $this->naming($plans, 'scan_owed_work_items'));
        self::assertStringContainsString('SEARCH p USING INTEGER PRIMARY KEY (rowid=?)', $this->naming($plans, 'cache_speech_profiles'));
        foreach ($plans as $sql => $plan) {
            self::assertDoesNotMatchRegularExpression('/SCAN (c|o|p|runtime\.\w+)(?! USING)( |$)/', $plan, 'A read of the speech checks or profiles reads a whole table: ' . $sql);
        }
    }

    /**
     * The unfinished trades of names, which a library scan and a task that registers a file no scan met
     * ask about, seek the ledger's key by their reason, so neither reads the rest of the owed work.
     */
    public function testTheUnfinishedTradesOfNamesSeekTheirReason(): void
    {
        $trades = $this->service(OwedNameTradeRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $trades->all()->isSuccess());

        $ledger = $this->naming($plans, 'scan_owed_work_items');
        self::assertMatchesRegularExpression('/SEARCH \w+ USING (COVERING )?INDEX \w+ \(reason=\?\)/', $ledger);
        self::assertDoesNotMatchRegularExpression('/SCAN scan_owed_work_items(?! USING)( |$)/', $ledger);
    }

    /**
     * Which kinds of unfinished renames wait, which the top bar's health and the Status page ask, seeks the
     * ledger by their reasons, so it does not read the rest of the owed work.
     */
    public function testWhichUnfinishedRenamesWaitSeeksTheirReasons(): void
    {
        $renames = $this->service(OwedRenameRows::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $renames->reasonsThatWait()->isSuccess());

        $ledger = $this->naming($plans, 'scan_owed_work_items');
        self::assertMatchesRegularExpression('/SEARCH \w+ USING (COVERING )?INDEX \w+ \(reason=\?\)/', $ledger);
        self::assertDoesNotMatchRegularExpression('/SCAN scan_owed_work_items(?! USING)( |$)/', $ledger);
    }

    /**
     * Taking the owed listings of subtitle tracks of some videos seeks the ledger by its reason and
     * those videos, and finds which of them are live by their IDs, so it reads neither the rest of the
     * owed work nor the library's files.
     */
    public function testTheOwedTrackListingsOfSomeVideosSeekTheirRowsAndFiles(): void
    {
        $db = $this->appDb();
        self::assertTrue($db->exec("INSERT INTO scan_owed_work_items (reason, subject_id, written_at, written_seq) VALUES ('" . OwedWorkLedger::TRACK_LISTING . "', 1, '2026-12-22 10:00:00', 1)"));
        $owed = $this->service(OwedTrackListingRepository::class);
        [$taken, $texts] = $db->recordingStatements(static fn(): bool => $owed->take([1, 2])->isSuccess());
        self::assertTrue($taken);

        $deletes = array_values(array_filter($texts, static fn(string $sql): bool => str_starts_with(ltrim($sql), 'DELETE FROM scan_owed_work_items')));
        self::assertCount(1, $deletes);
        self::assertMatchesRegularExpression('/SEARCH scan_owed_work_items USING (COVERING )?INDEX \w+ \(reason=\? AND subject_id=\?\)/', $this->explainWrite($db, $deletes[0]));
        $reads = array_values(array_filter($texts, static fn(string $sql): bool => preg_match('/^\s*SELECT\b.*\bFROM media_files\b/s', $sql) === 1));
        self::assertCount(1, $reads);
        self::assertMatchesRegularExpression('/SEARCH media_files USING INTEGER PRIMARY KEY/', $this->explain($db, $reads[0]));
    }

    /**
     * A run that renames a file reads the record of the file at its earlier path, once for each file,
     * and seeks that path, so a move of tens of thousands of files does not read every record it wrote before for
     * each file. The ledger is a queue that is empty most of the time, so the statistics SQLite keeps
     * for it are often those of a table of one row, as on a copy of a production database, and on them
     * SQLite would read every record of the reason in the order of their IDs to save sorting one row.
     */
    public function testTheRecordOfARenamedFileSeeksItsPathOnTheStatisticsOfANearlyEmptyLedger(): void
    {
        $db = $this->appDb();
        self::assertTrue($db->exec("DELETE FROM sqlite_stat1 WHERE tbl = 'scan_owed_work_items'"), $db->lastErrorMsg());
        $indexes = $db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'scan_owed_work_items'");
        self::assertNotFalse($indexes, $db->lastErrorMsg());
        $names = [];
        while (is_array($row = $indexes->fetchArray(SQLITE3_ASSOC))) {
            $names[] = RowCast::string($row['name']);
        }
        self::assertContains('idx_scan_owed_work_items_subject', $names);
        foreach ($names as $name) {
            $columns = $db->query('SELECT count(*) AS n FROM pragma_index_info(' . "'" . $name . "'" . ')');
            self::assertNotFalse($columns, $db->lastErrorMsg());
            $count = RowCast::int($columns->fetchArray(SQLITE3_ASSOC)['n'] ?? 0);
            self::assertTrue($db->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('scan_owed_work_items', '" . $name . "', '" . trim(str_repeat('1 ', max(1, $count) + 1)) . "')"), $db->lastErrorMsg());
        }
        self::assertTrue($db->exec('ANALYZE sqlite_schema'), $db->lastErrorMsg());

        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(OwedFileRecordRepository::class)->at('/media/TV/Harbor (2001)/Season 01/Harbor - S01E01.mkv')->isSuccess());

        $ledger = $this->naming($plans, 'scan_owed_work_items');
        self::assertStringContainsString('USING INDEX idx_scan_owed_work_items_path (reason=? AND subject_path=?)', $ledger);
    }

    /**
     * A library scan purges the MediaInfo, the Sonarr and Radarr rows, the media server rows, and the
     * release facts of the files it found gone in the folders it scanned, a chunk of 200 folders at a
     * time, inside the write lock. Each chunk seeks the paths of its folders. Through the index of the
     * deleted rows it read every deleted row of the library and tested each against every folder of
     * the chunk: 4.8 s a chunk against 6.5 ms on a copy that holds hundreds of thousands of deleted rows, so a scan that
     * found 2,000 folders gone held every other writer for minutes.
     */
    public function testTheDataOfGoneFilesIsPurgedThroughThePathsOfTheirFolders(): void
    {
        $cleaner = $this->service(RegenerableFileDataCleaner::class);
        $folders = array_map(static fn(int $i): string => '/media/TV/Show ' . $i, range(1, 40));
        $db = $this->appDb();

        [$ran, $texts] = $db->recordingStatements(static fn(): bool => $cleaner->purgeByScope($folders, ['/media/TV/one.mkv'])->isSuccess());

        self::assertTrue($ran, 'The purge failed: ' . $db->lastErrorMsg());
        $purges = array_values(array_filter($texts, static fn(string $sql): bool => str_contains($sql, 'deleted_at IS NOT NULL') && !str_starts_with(ltrim($sql), 'EXPLAIN')));
        self::assertCount(9, $purges, 'Five MediaInfo tables, the figures of the tracks, the Sonarr and Radarr rows, the media server rows, and the release facts. It ran: ' . implode("\n", $texts));
        foreach ($purges as $sql) {
            $plan = $this->explainWrite($db, $sql);
            self::assertStringContainsString('USING INDEX idx_media_files_path_range (file_path>? AND file_path<?)', $plan, $sql);
            self::assertStringNotContainsString('idx_media_files_deleted_at', $plan, $sql);
        }
    }

    /**
     * 926-EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME: every page of Episode Matching cards asks which of its
     * series wait for a media server to list renamed files. It reads the files of those series alone,
     * and each file's earlier rows and owed reads through their keys, never the ledger of a first scan.
     */
    public function testTheAwaitedReadsOfAPagesSeriesSeekTheirFiles(): void
    {
        $reads = $this->service(RenamedFileReads::class);
        $awaited = $this->plansOfWhatRuns(static fn(): bool => $reads->awaited([7, 9])->isSuccess());
        $unanswered = $this->plansOfWhatRuns(static fn(): bool => $reads->unanswered([7, 9])->isSuccess());
        $unrecorded = $this->plansOfWhatRuns(static fn(): bool => $reads->notRecordedYet([7, 9], [2])->isSuccess());
        $titles = $this->plansOfWhatRuns(static fn(): bool => $reads->titlesOf([7, 9])->isSuccess());

        foreach ([$awaited, $unanswered, $unrecorded, $titles] as $plans) {
            $plan = $this->naming($plans, 'media_files');
            self::assertMatchesRegularExpression('~SEARCH old .*\(media_item_id=\?~', $plan);
            self::assertDoesNotMatchRegularExpression('~SCAN (?:mi|mf|old|p|f)\b~', $plan);
        }
        self::assertStringContainsString('USING INDEX idx_scan_owed_work_items_subject (reason=? AND subject_id=?)', $this->naming($awaited, 'scan_owed_work_items'));
        self::assertStringContainsString('USING INDEX idx_scan_owed_work_items_subject (reason=? AND subject_id=?)', $this->naming($unanswered, 'scan_owed_work_items'));
        self::assertMatchesRegularExpression('~SEARCH mi .*\(media_title_id=\?\)~', $this->naming($awaited, 'media_items'));
    }

    /** The library paths are few and are read whole, and the media servers of each path are found through its key. */
    public function testTheMediaServersOfEachLibraryPathSeekTheirPath(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(LibraryPathCache::class)->getAll()->isSuccess());

        self::assertMatchesRegularExpression('~SEARCH lpms .*\\(library_path_id=\\?~', $this->naming($plans, 'library_path_media_servers'));
    }

    /** The servers the no-match check holds are read whole, in the order of their key, from a table with a row per connection. */
    public function testTheServersTheNoMatchCheckHoldsAreReadInTheOrderOfTheirKey(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(MediaServerUnmatchedSyncRepository::class)->listMisses()->isSuccess());

        self::assertStringNotContainsString('TEMP B-TREE', $this->naming($plans, 'mediaserver_unmatched_syncs'));
    }

    public function testTheServerItemsOfATitleSeekTheIndexOfTheirTitle(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(MediaServerTitleRepository::class)->itemsOfTitle(7)->isSuccess());

        self::assertStringContainsString('USING INDEX idx_mediaserver_titles_media_title (media_title_id=?)', $this->naming($plans, 'mediaserver_titles'));
    }

    /**
     * 757-REVIEW-SEARCH-COPIES-AND-TITLE-HISTORY: every fetch of the Media Table on a title asks
     * whether another title has the title's name, for the path bar's crumb, and finds those titles
     * through the index of their search names, where reading every title's name took 23 ms on a
     * large library.
     */
    public function testTheTitlePlaceOfATableFetchFindsTitlesOfItsNameThroughAnIndex(): void
    {
        $this->appDb()->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (7, 'Some Show', 'some show', '/tv/Some Show', 'series', '', '')");
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(MediaDetailRepository::class)->fetchTitlePlace(7)->isSuccess());
        $plan = $this->naming($plans, 'media_titles');

        self::assertStringContainsString('idx_media_titles_search_name', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN (media_titles|other|mt)\b(?! USING)/', $plan);
    }

    /** An album's crumb finds the albums of its name through the same index, and compares only their artists. */
    public function testTheTitlePlaceOfAnAlbumFindsAlbumsOfItsNameThroughAnIndex(): void
    {
        $this->appDb()->exec("INSERT INTO media_titles (id, title, title_normalized, artist, title_path, kind, created_at, updated_at) VALUES (8, 'Some Album', 'some album', 'Some Artist', '/music/Some Artist/Some Album', 'album', '', '')");
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(MediaDetailRepository::class)->fetchTitlePlace(8)->isSuccess());
        $plan = $this->naming($plans, 'media_titles');

        self::assertStringContainsString('idx_media_titles_search_name', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN (media_titles|other|mt)\b(?! USING)/', $plan);
    }

    /**
     * CLEAN-TITLES-QUEUE-ALBUMS: before a title follows its folder to a new place, the files, titles,
     * and library paths that stand there are counted, and the files Shorten Long Paths for Windows
     * named are read by their path, each through the index of the path and never by reading every file.
     */
    public function testWhatStandsAtAFolderATitleFollowsToIsFoundByPath(): void
    {
        $moves = $this->service(MediaLocationMoveRepository::class);
        $shortened = $this->service(ShortenedFileNameRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $moves->conflictsUnder('/tv/Some Show', '/tv/Some Show X')->isSuccess()
            && $moves->keptTitlesOfMergedAt(['/tv/Some Show'])->isSuccess()
            && $shortened->shortenedAmong(['/tv/Some Show/a.mkv'])->isSuccess());

        self::assertStringContainsString('idx_media_files_sort_file_path', $this->naming($plans, 'media_files'));
        self::assertStringContainsString('idx_media_titles_title_path', $this->naming($plans, 'media_titles'));
        self::assertStringContainsString('(file_path=?)', $this->naming($plans, 'media_file_shortened_names'));
        $titles = $this->naming($plans, 'media_titles');
        self::assertDoesNotMatchRegularExpression('/SCAN (media_|kept|t\b)/', $this->naming($plans, 'media_files') . $titles . $this->naming($plans, 'media_file_shortened_names'), $titles);
    }

    /**
     * A library scan and a refresh look up titles by what they know of them: the ids a title shares
     * with another, the folders a run was narrowed to and the folders above them, and the titles that
     * merged ones ended up in. Each lookup seeks an index, because each once read every title, for
     * every title that emptied or every folder of the run.
     */
    public function testTheTitlesOfAnIdAFolderAndAMergeAreFoundWithoutReadingEveryTitle(): void
    {
        $young = $this->naming($this->plansOfWhatRuns(fn(): bool => $this->service(TitleMergeRepository::class)->findYoungTitlesSharingAnId(7, '2026-11-01 00:00:00')->isSuccess()), 'media_titles');
        self::assertStringContainsString('SEARCH s USING COVERING INDEX idx_media_titles_tvdb_id (tvdb_id=?)', $young);
        self::assertStringContainsString('SEARCH s USING COVERING INDEX idx_media_titles_tmdb_id (tmdb_id=?)', $young);
        self::assertStringContainsString('SEARCH s USING COVERING INDEX idx_media_titles_musicbrainz_release_group (musicbrainz_release_group_id=?)', $young);
        self::assertDoesNotMatchRegularExpression('/SCAN (p|s|t|media_titles)\b/', $young);

        $around = $this->naming($this->plansOfWhatRuns(function (): bool {
            $this->service(RefreshedTitlePictures::class)->askAgain(ScanGates::fromString('force-populate-servarr'), ['/tv/Some Show/Season 01']);

            return true;
        }), 'media_titles');
        self::assertStringContainsString('idx_media_titles_title_path (title_path=?)', $around);
        self::assertStringNotContainsString('SCAN media_titles', $around);

        $merged = $this->naming($this->plansOfWhatRuns(fn(): bool => $this->service(MediaLocationMoveRepository::class)->withMergedTitlesAside('/tv/Some Show', '/tv/Some Show X', static fn(): Result => Result::successWithBool(true))->isSuccess()), 'media_titles');
        self::assertDoesNotMatchRegularExpression('/SCAN (kept|t|media_titles)\b/', $merged);
    }

    /**
     * The Extension filter lists the few extensions the library's files have, so its read ends only
     * at the last file. It reads their index and not every file row, as a person waits on the list.
     */
    public function testTheExtensionsAFilterOffersAreReadFromTheirIndex(): void
    {
        foreach (['', 'mk'] as $typed) {
            $plan = $this->naming($this->plansOfWhatRuns(fn(): bool => $this->service(DistinctFilterValueRepository::class)->fetchDistinctFilterValues('file', 'file_extension', 100, $typed)->isSuccess()), 'media_files');
            self::assertStringContainsString('SCAN media_files USING INDEX idx_media_files_sort_file_extension', $plan);
        }
    }

    /**
     * LITTLE-THINGS 9: a page of Title Matching reads the media manager row of each of its titles
     * by the title's own key and the manager table's title index, never by reading every title or
     * every manager row, so the link to Sonarr, Radarr, or Lidarr costs a page nothing it can feel.
     */
    public function testTheManagerLinksOfAPageSeekTheirTitles(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(TitleManagerLinks::class)->forTitles([7, 8, 9])->isSuccess());
        $plan = $this->naming($plans, 'mediamanager_titles');

        self::assertStringContainsString('SEARCH mt USING INTEGER PRIMARY KEY (rowid=?)', $plan);
        self::assertStringContainsString('SEARCH s USING COVERING INDEX sqlite_autoindex_mediamanager_titles_1 (media_title_id=?)', $plan);
        self::assertStringNotContainsString('SCAN mmt', $plan);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.6: a page of Episode Matching cards reads the order of
     * the .plexmatch hints Tabularr wrote for its series, and finds the series' titles through
     * their folder index, never by reading every title. `plexmatch_files` holds a row only for a
     * series Tabularr wrote a file for, so it is read whole.
     */
    public function testTheHintsOfAPagesSeriesFindTheirTitlesThroughTheFolderIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(PlexmatchRepository::class)->ofTitlesAt(['/tv/Some Show', '/tv/Other Show'])->isSuccess());

        self::assertMatchesRegularExpression('/SEARCH media_titles USING (COVERING )?INDEX idx_media_titles_title_path \(title_path=\?\)/', $this->naming($plans, 'media_titles'));
    }

    /**
     * m519g: a page of Episode Matching cards reads why the last run of Write .plexmatch Files found
     * no line for its series by their keys, and checks what a remembered series' run planned from
     * through the indexes of that one series and connection, never a whole table.
     */
    public function testTheRememberedPlexmatchRunsOfAPagesSeriesSeekTheirSeries(): void
    {
        $db = $this->appDb();
        self::assertTrue($db->exec("INSERT INTO runtime.mediaserver_plexmatch_no_lines (media_title_id, connection_id, cause, order_name, fingerprint, found_at) VALUES (7, 2, 'taken', 'TMDB Aired', 'x', '2026-12-11 18:00:00')"), $db->lastErrorMsg());
        $noLines = $this->service(PlexmatchNoLineRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $noLines->current([7, 8])->isSuccess());

        self::assertStringContainsString('SEARCH runtime.mediaserver_plexmatch_no_lines USING PRIMARY KEY (media_title_id=?)', $this->naming($plans, 'mediaserver_plexmatch_no_lines'));
        foreach (['mediaserver_titles', 'mediaserver_entries', 'metadataprovider_entry_matches'] as $table) {
            self::assertStringNotContainsString('SCAN', $this->naming($plans, $table), $table . ' is read through the series, never whole.');
        }
    }

    /**
     * m519i: a page of Episode Matching cards asks which of its series Set Episode Order read and
     * kept on each server through the key of that server's kept reads, never every kept read.
     */
    public function testTheKeptOrderReadsOfAPagesSeriesSeekTheirServer(): void
    {
        $kept = $this->service(KeptOrderRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $kept->states(2, [7, 8])->isSuccess());

        self::assertMatchesRegularExpression('/SEARCH runtime\.mediaserver_order_reads USING (COVERING )?INDEX sqlite_autoindex_mediaserver_order_reads_1 \(connection_id=\? AND media_title_id=\?\)/', $this->naming($plans, 'mediaserver_order_reads'));
    }

    /**
     * m519j item 2: a card asks when a sync last changed one series' episodes on one server, to tell
     * whether the read Set Episode Order kept is newer, and reads that series' episodes alone.
     */
    public function testTheLastSyncOfACardsSeriesSeeksItsEpisodes(): void
    {
        $kept = $this->service(KeptOrderRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $kept->syncedAt(2, 7)->isSuccess());

        self::assertMatchesRegularExpression('/SEARCH me USING (COVERING )?INDEX idx_media_entries_title \(media_title_id=\?\)/', $this->naming($plans, 'media_entries'));
        self::assertMatchesRegularExpression('/SEARCH s USING INDEX idx_mediaserver_entries_media_entry \(media_entry_id=\?/', $this->naming($plans, 'mediaserver_entries'));
    }

    /**
     * 562-LONG-SERIES-CARD-SPEED: a card reads which episodes the files of its series hold, and the
     * statement that reads the matches of the episode map seeks no provider episode, because a seek
     * for each match can narrow the provider episodes only to the series, so a long series read every
     * one of them once for each match: 1,802 ms against 7 ms for Pokémon's 2,755 provider episodes.
     * The provider episodes are read in one statement of their own, one seek of the series.
     */
    public function testTheKnownEpisodesOfACardsSeriesReadItsProviderEpisodesOnce(): void
    {
        $held = $this->service(HeldEpisodeRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $held->ofTitle(7)->isSuccess());

        $known = array_filter($plans, static fn(string $sql): bool => str_contains($sql, ':known_name'), ARRAY_FILTER_USE_KEY);
        self::assertNotSame([], $known, 'No statement read the known matches. It ran: ' . implode("\n", array_keys($plans)));
        foreach ($known as $sql => $plan) {
            self::assertDoesNotMatchRegularExpression('/idx_metadataprovider_entries_|CORRELATED/', $plan, 'The known matches seek provider episodes for each match: ' . $sql);
        }
        $episodes = array_filter($plans, static fn(string $sql): bool => str_contains($sql, 'provider_id IS NOT NULL') && preg_match('/\bmetadataprovider_entries\b/', $sql) === 1 && !str_contains($sql, 'JOIN'), ARRAY_FILTER_USE_KEY);
        self::assertCount(1, $episodes, 'The provider episodes of the series are read in one statement of their own.');
        self::assertMatchesRegularExpression('/^SEARCH metadataprovider_entries USING INDEX idx_metadataprovider_entries_absolute \(media_title_id=\?\)$/', (string) reset($episodes));
    }

    /**
     * MATCHES-COUNTS-FOLLOWUP 1: the counts of the files a media server shows as the wrong
     * episode read the index of those files, or one series' episodes, and never every file of a
     * media server, with the large library's statistics and with none. Without statistics SQLite
     * read every file of each media server through the table's unique key: 1.3 to 1.5 s against
     * 0.1 ms on a large library. A fresh install has no statistics
     * of `mediaserver_entries` until a scan or the night's maintenance analyzes it.
     *
     * @return iterable<string, array{0: bool, 1: string}>
     */
    public static function wrongEpisodeCounts(): iterable
    {
        foreach (['with statistics' => true, 'without statistics' => false] as $label => $statistics) {
            foreach (['every file', 'hidden files', 'some series', 'all but some series', 'a search', 'one series'] as $shape) {
                yield $shape . ', ' . $label => [$statistics, $shape];
            }
        }
    }

    #[DataProvider('wrongEpisodeCounts')]
    public function testTheWrongEpisodeCountsReadOnlyTheFilesShownWrongWhatEverTheStatistics(bool $statistics, string $shape): void
    {
        $db = $this->appDb();
        if (!$statistics) {
            self::assertTrue($db->exec('DELETE FROM sqlite_stat1'), $db->lastErrorMsg());
            self::assertTrue($db->exec('ANALYZE sqlite_schema'), $db->lastErrorMsg());
        }
        $repository = $this->service(ShownEpisodeRepository::class);
        $count = match ($shape) {
            'every file'          => static fn(): bool => $repository->counts()->isSuccess(),
            'hidden files'        => static fn(): bool => $repository->counts(hidden: true)->isSuccess(),
            'some series'         => static fn(): bool => $repository->counts(series: ShownEpisodeSeries::only([3, 5, 8]))->isSuccess(),
            'all but some series' => static fn(): bool => $repository->counts(series: ShownEpisodeSeries::except([3, 5, 8]))->isSuccess(),
            'a search'            => static fn(): bool => $repository->counts(search: TitleSearch::of('harbor'))->isSuccess(),
            'one series'          => static fn(): bool => $repository->counts(7)->isSuccess(),
            default               => self::fail('No count has the shape ' . $shape . '.'),
        };

        $plan = $this->naming($this->plansOfWhatRuns($count), 'mediaserver_entries');

        self::assertStringNotContainsString('sqlite_autoindex_mediaserver_entries_1', $plan);
        self::assertDoesNotMatchRegularExpression('/(SCAN|SEARCH) c\b/', explode(' | ', $plan)[0], 'The count starts from the connections: ' . $plan);
        if ($shape === 'one series') {
            self::assertStringContainsString('SEARCH me USING COVERING INDEX idx_media_entries_title (media_title_id=?)', $plan);
            self::assertStringContainsString('SEARCH s USING COVERING INDEX idx_mediaserver_entries_media_entry (media_entry_id=?)', $plan);
        } else {
            self::assertStringStartsWith('SEARCH s USING COVERING INDEX idx_mediaserver_entries_shown_episode', $plan);
        }
    }

    /**
     * METADATA-MATCHES-COLD-SPEED: Compare Providers' Different Seasons reads each title's
     * seasons from the index of the provider's seasons and their episode counts: 38 to 50 ms
     * against 67 ms on a large library.
     */
    public function testDifferentSeasonsReadsTheProvidersSeasonsIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(CompareProvidersRepository::class)->seasonsCounts(new CompareSites('tvdb', 1, 'tmdb', 2))->isSuccess());

        self::assertStringContainsString('idx_metadataprovider_volumes_seasons', $this->naming($plans, 'metadataprovider_volumes'));
    }

    /**
     * POSTERS-FIRST-CLICK: the Posters view's set is stored once for every worker, and a worker
     * that did not build it finds the newest set of its key through the key's index and reads a
     * block of its titles by the set and position, so finding and reading a stored set reads
     * only that set's rows, however many sets runtime.db keeps.
     */
    public function testAStoredPostersSetIsFoundAndReadThroughItsKeys(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(SharedTitleSets::class)->find('posters') === null);
        self::assertStringContainsString('SEARCH runtime.cache_title_sets USING INDEX idx_cache_title_sets_key (set_key=?)', $this->naming($plans, 'cache_title_sets'));

        $block = $this->explain($this->appDb(), 'SELECT id, matches FROM ' . SharedTitleSets::table(7) . ' ORDER BY position LIMIT 200 OFFSET 200');
        self::assertStringContainsString('USING PRIMARY KEY (set_id=?)', $block);
        self::assertStringNotContainsString('TEMP B-TREE', $block);
    }

    /**
     * SPEED-HUNT 1: the check of whether any NFO file was filled reads the partial index of the
     * filled files, which holds none on most libraries, where it read every row of
     * `nfo_files`: 0.01 ms against 110 ms warm and 2.3 s cold on a large library, two or three
     * times for every click on a row and every title page.
     */
    public function testTheCheckOfWhetherAnyNfoFileWasFilledReadsOnlyTheFilledFilesIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => !$this->service(NfoSource::class)->isFilled());

        $plan = $this->naming($plans, 'nfo_files');
        self::assertStringContainsString('USING INDEX idx_nfo_files_filled', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN nfo_files(?! USING)/', $plan);
    }

    /**
     * SPEED-HUNT 1: the check of whether Tabularr wrote or filled any NFO file reads the partial
     * index of the written files and that of the filled files, each for its half, where one
     * condition joined by OR read every row of `nfo_files`.
     */
    public function testTheCheckOfWhetherAnyNfoFileWasWrittenOrFilledReadsOnlyTheTwoPartialIndexes(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => !$this->service(NfoSource::class)->isWritten());

        $plan = $this->naming($plans, 'nfo_files');
        self::assertStringContainsString('USING COVERING INDEX idx_nfo_files_written', $plan);
        self::assertStringContainsString('USING INDEX idx_nfo_files_filled', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN nfo_files(?! USING)/', $plan);
    }

    /**
     * SPEED-HUNT 3: a Folder view slice seeks its folder whatever the sort, so sorted by Path, or
     * by a key the catalog does not know, it no longer reads the whole path index for every
     * folder on the page: 4.0 to 4.2 ms against 1,043 to 6,144 ms a folder on a large library.
     * Every sort key of the column catalog is planned, and a key no column has.
     */
    public function testAFolderViewSliceSeeksItsFolderForEverySortKey(): void
    {
        $keys = ['an-unknown-key'];
        foreach (MediaTableMetadata::columns() as $column) {
            $key = RowCast::string($column['sort_key'] ?? null);
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        self::assertGreaterThan(100, count($keys), 'The catalog lost its sort keys.');

        $builder = new MediaTableQueryBuilder();
        $scans = [];
        foreach ($keys as $key) {
            foreach (['asc', 'desc'] as $direction) {
                $state = $this->folderState();
                $state->sort = MediaTableMetadata::normalizeSortKey($key);
                $state->dir = $direction;
                $slice = $builder->buildFolderSliceQuery($state, ['file.filename', 'file.file_size'])->forDirectory('/media/Series/Show/Season 01', 0, 100);
                $plan = $this->planOf($slice);
                if (preg_match('/SEARCH mf USING (COVERING )?INDEX \w+ \(directory=\?/', $plan) !== 1) {
                    $scans[] = $key . ' ' . $direction . ': ' . $plan;
                }
            }
        }

        self::assertSame([], $scans, 'These Folder view slices do not seek their folder.');
    }

    /**
     * A Release Date range, on the date a person sees, filters the titles' details before it joins
     * the files, as a rule on the stored date did, because the rule tests the stored date as a column
     * and names the details row as required. Read with a provider's date beside it, the same range
     * took about 115 ms a request against about 95 ms on a large library, and with the
     * details filtered first it took about 25 ms.
     */
    public function testAReleaseDateRangeFiltersTheTitlesDetailsFirst(): void
    {
        $state = $this->folderState();
        $state->view = 'flat';
        $state->filterRules = [
            ['source' => 'title', 'field' => 'release_date', 'operator' => 'gte', 'values' => ['2019-01-01'], 'connector' => 'and'],
            ['source' => 'title', 'field' => 'release_date', 'operator' => 'lt', 'values' => ['2020-01-01'], 'connector' => 'and'],
        ];

        $plan = $this->planOf((new MediaTableQueryBuilder())->buildCountQuery($state));

        self::assertStringContainsString('BLOOM FILTER ON mtd (media_title_id=?)', $plan);
    }

    private function folderState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    /**
     * TITLE-TAG-SYNC-REDESIGN 7: the History section of Edit Title Tags reads the title's newest
     * changes through the history's title index, never every change runtime.db keeps.
     */
    public function testTheTagHistoryOfATitleSeeksItsTitle(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(TitleTagHistoryQuery::class)->forTitle(7)->isSuccess());

        self::assertStringContainsString('USING INDEX idx_title_tag_changes_title (media_title_id=?)', $this->naming($plans, 'title_tag_changes'));
    }

    /**
     * TITLE-TAG-SYNC-REDESIGN 7: Edit Title Tags reads what each link owes the title through the
     * link records' title index, never every record of every link.
     */
    public function testTheSendsOfATitleSeekItsTitle(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(TitleTagSendStatus::class)->sendsForTitle(7)->isSuccess());

        self::assertStringContainsString('USING INDEX idx_tag_mapping_titles_title (media_title_id=?)', $this->naming($plans, 'tag_mapping_titles'));
    }

    /**
     * TITLE-TAG-SYNC-REDESIGN 3: a change a person makes reads the state, the removals, and the
     * history of each pair it names by the pair's key, never the whole of a table, so a change
     * costs the same on a library of 200,000 tags as on an empty one.
     */
    public function testAChangeSeeksThePairsItNames(): void
    {
        $db = $this->appDb();
        $db->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (7, 'T', 't', '/t', 'movie', '', '')");
        $db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (3, 'kids', 'Kids', 'kids', '', '')");
        $change = [TitleTagChange::add(7, 3, TitleTagSource::person())];
        [$ran, $texts] = $db->recordingStatements(fn(): bool => $this->service(TitleTagChanges::class)->apply($change)->isSuccess());
        self::assertTrue($ran, $db->lastErrorMsg());
        // The statements read a temporary table the change drops when it ends, so it is made again to plan them.
        $setups = (new \ReflectionClassConstant(TitleTagChanges::class, 'SETUP'))->getValue();
        self::assertIsArray($setups);
        foreach ($setups as $setup) {
            self::assertIsString($setup);
            self::assertTrue($db->exec($setup), $db->lastErrorMsg());
        }
        $plans = [];
        foreach ($texts as $sql) {
            // The plan auditor's own EXPLAIN statements run on the connection too, and are left out.
            if (str_contains($sql, 'temp.tag_changes_in') && !str_starts_with(ltrim($sql), 'EXPLAIN')
                && preg_match('/\b(media_title_tags|title_tag_removals|title_tag_changes)\b/', $sql) === 1) {
                $plans[$sql] = $this->explainWrite($db, $sql);
            }
        }

        foreach (['media_title_tags', 'title_tag_removals', 'title_tag_changes'] as $table) {
            $plan = $this->naming($plans, $table);
            self::assertDoesNotMatchRegularExpression('/SCAN (t|r|h|' . $table . ')\b(?! USING)/', $plan, $table);
        }
    }

    /**
     * TITLE-TAG-SYNC-REDESIGN 3: the sender claims the sends that are due through the index of the
     * send state, deleting a tag takes its removals by the tag's index, and a purge forgets a title's
     * connection items by the title's index, so none of them reads a whole table.
     */
    public function testTheTagStateWritesSeekTheirIndexes(): void
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements(fn(): bool => $this->service(TitleTagSends::class)->claimReady(10)->isSuccess()
            && $this->service(TitleTagChanges::class)->forgetTag(3)->isSuccess()
            && $this->service(TitleTagChanges::class)->forgetTitles([7])->isSuccess());
        self::assertTrue($ran, $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (!str_starts_with(ltrim($sql), 'EXPLAIN') && preg_match('/^\s*(SELECT|DELETE|UPDATE|WITH)\b/i', $sql) === 1) {
                $plans[$sql] = $this->explainWrite($db, $sql);
            }
        }

        self::assertStringContainsString('idx_tag_mapping_titles_send', $this->naming($plans, 'tag_mapping_titles'));
        self::assertStringContainsString('idx_title_tag_removals_tag', $this->naming($plans, 'title_tag_removals'));
        self::assertStringContainsString('idx_tag_connection_items_title', $this->naming($plans, 'tag_connection_items'));
    }

    /**
     * A file's History reads the episodes its line holds now and held before, and the files of every
     * other line of those episodes, by seeks of the item and of the episodes, because the dialog
     * opens on one file of a large library.
     */
    public function testAFilesHistorySeeksTheEpisodesOfItsLineAndTheirOtherFiles(): void
    {
        $db = $this->appDb();
        $now = "'2026-12-18 10:00:00'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', {$now}, {$now})",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$now}, {$now})",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, {$now}, {$now}), (2, 1, 1, 2, {$now}, {$now})",
            "INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (10, 1, 1, 'media', {$now}, {$now}), (11, 1, 1, 'media', {$now}, {$now})",
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 10, 1, 1, {$now}), (1, 11, 1, 1, {$now})",
            "INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at) VALUES (2, 10, 1, {$now}, {$now})",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (100, 10, '/tv/Show/a.mkv', 'a.mkv', 'mkv', 1, 1, {$now}), (101, 11, '/tv/Show/b.mkv', 'b.mkv', 'mkv', 1, 1, {$now})",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg() . ' in ' . $sql);
        }
        $identities = $this->service(FileHistoryIdentities::class);

        $plan = $this->naming($this->plansOfWhatRuns(static fn(): bool => $identities->otherFilesOf([100])->isSuccess()), 'media_entry_item_spans');

        self::assertStringContainsString('SEARCH media_entry_item_spans USING INDEX idx_media_entry_item_spans_item (media_item_id=?)', $plan);
        self::assertStringContainsString('SEARCH media_entry_item_spans USING INDEX idx_media_entry_item_spans_entry (media_entry_id=?)', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN (media_entry_items|media_entry_item_spans|f)\b/', $plan, $plan);
    }

    /**
     * A merge that a person's answer starts, on Metadata Matches or a title page, places the files of
     * its series named by an air date, AirDateFilePlacer. Its reads, those of AirDateFileRepository,
     * and of NfoFileRepository and NfoJoin for the NFO file beside a placed video, seek the series, its
     * files, and the provider's episodes by their keys, whatever the size of the library.
     */
    public function testThePlacingOfAFileNamedByItsAirDateSeeksItsSeries(): void
    {
        $db = $this->appDb();
        $now = "'2026-12-21 10:00:00'";
        foreach ([
            "INSERT INTO connections (id, config_key, name, type) VALUES (5, 'tmdb-1', 'TMDB', 'themoviedb')",
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', {$now}, {$now})",
            "INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (10, 1, 1, 'media', {$now}, {$now})",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (100, 10, '/tv/Show/Show - 2024-03-06.mkv', 'Show - 2024-03-06.mkv', 'mkv', 1, 1, {$now})",
            "INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (1, '/tv/Show/Show - 2024-03-06.nfo', 'episode', 1, 1, 1, 'read', 0, {$now}, {$now})",
            "INSERT INTO metadataprovider_titles (id, media_title_id, connection_id, service, provider_id, tmdb_id, match_kind, fetched_at, episodes_fetched_at, episode_order, created_at, updated_at) VALUES (1, 1, 5, 'themoviedb', '7', 7, 'search', {$now}, {$now}, 'aired', {$now}, {$now})",
            "INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at) VALUES (1, 5, 'themoviedb', 1, 1, 'a', 'One', '2024-03-05', {$now}, {$now}, {$now}), (1, 5, 'themoviedb', 1, 2, 'b', 'Two', '2024-03-06', {$now}, {$now}, {$now}), (1, 5, 'themoviedb', 1, 3, 'c', 'Three', '2024-03-06', {$now}, {$now}, {$now})",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg() . ' in ' . $sql);
        }
        $placer = $this->service(AirDateFilePlacer::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $placer->place([1])->getValue() === 1);

        self::assertStringContainsString('SEARCH mi USING', $this->naming($plans, 'media_items'));
        self::assertStringContainsString('SEARCH e USING', $this->naming($plans, 'metadataprovider_entries'));
        self::assertStringContainsString('USING', $this->naming($plans, 'nfo_files'));
        foreach ($plans as $sql => $plan) {
            self::assertDoesNotMatchRegularExpression('/SCAN (media_files|media_items|media_entries|media_entry_items|metadataprovider_entries|nfo_files|nfo_entries|mf|mi|e|mei)\b(?! USING)/', $plan, $sql . "\n" . $plan);
        }
    }

    /**
     * The Trash page of Settings asks for the row of each backup copy in the run that kept it, and
     * seeks that run and file together. Through the index of the file alone it read the file's row in
     * every run that worked on it.
     */
    public function testTheRunOfABackupCopyOnTheTrashPageSeeksItsRunAndFile(): void
    {
        $trash = $this->service(TrashLedgerRepository::class);

        $plans = $this->plansOfWhatRuns(static fn(): bool => $trash->page('', TrashLedgerState::All, TrashLedgerSource::All, 50, 0)->isSuccess());

        self::assertStringContainsString('idx_job_files_job_media (job_id=? AND media_file_id=?)', $this->naming($plans, 'job_files'));
    }

    private function planOf(BuiltQuery $query): string
    {
        return $this->explain($this->appDb(), $query->sql);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, by its text.
     *
     * @param callable(): bool $read
     * @return array<string, string>
     */
    private function plansOfWhatRuns(callable $read): array
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)?(SELECT|WITH)\b/is', $sql) === 1) {
                $plans[$sql] = $this->explain($db, $sql);
            }
        }

        return $plans;
    }

    /**
     * The plans of the statements that read `$table`, one after the other.
     *
     * @param array<string, string> $plans
     */
    private function naming(array $plans, string $table): string
    {
        $found = array_filter($plans, static fn(string $sql): bool => preg_match('/\b' . preg_quote($table, '/') . '\b/', $sql) === 1, ARRAY_FILTER_USE_KEY);
        self::assertNotSame([], $found, 'No statement read ' . $table . '. It ran: ' . implode("\n", array_keys($plans)));

        return implode("\n", $found);
    }

    /** The plan of a statement that writes, which the connection prepares rather than runs as a query. */
    private function explainWrite(SqliteConnection $db, string $sql): string
    {
        $statement = $db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement, $db->lastErrorMsg() . ' in ' . $sql);
        $rows = $statement->execute();
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }
        $statement->close();

        return implode(' | ', $plan);
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
