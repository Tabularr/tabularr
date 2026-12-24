<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Models\ArtworkFlags;
use App\Library\Statistics\LibraryAddedDates;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Web\Presenters\LibraryStatsFilterLinks;
use App\Web\Query\FilterConditionBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The computation half of the statistics domain (697 loc): every aggregation
 * query behind the library-stats payload. Driven against a REAL migrated schema
 * over a temp DB file. Seed libraries, media_files, identity rows and mediainfo_*
 * tracks, then assert the returned payload. Collaborators that don't touch the DB
 * are built real (`LanguageUtils`, which takes no arguments).
 */
final class LibraryStatisticsCalculatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    use ProvidesDefaultExtensionGroups;

    private string $tempDir;
    private SqliteConnection $db;
    private LibraryStatisticsCalculator $calculator;

    /** The enrichment rules the calculator reads on its next computation. */
    private ScanExclusionPolicy $policy;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('libstats');

        $mainDatabase = $this->createMainDatabase();
        $this->db = $mainDatabase->getDb();
        $this->runMigration($this->db);
        // Seed rows reference connection ids without a matching connections row;
        // FK enforcement is irrelevant to what the calculator reads, so relax it.
        $this->db->exec('PRAGMA foreign_keys = OFF');
        // The statistics read only a connection in use, so the media managers and media servers
        // the seed rows name are on.
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES
            (3, 'sonarr-3', 'Sonarr', 'sonarr', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (7, 'radarr-7', 'Radarr', 'radarr', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (8, 'plex-8', 'Plex', 'plex', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (9, 'jellyfin-9', 'Jellyfin', 'jellyfin', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

        $this->policy = ScanExclusionPolicy::none();
        $policies = self::createStub(ScanExclusionPolicyFactory::class);
        $policies->method('current')->willReturnCallback(fn(): ScanExclusionPolicy => $this->policy);

        $this->calculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            $policies,
        );
    }

    /** Numeric genre labels remain strings when duplicate labels are removed. */
    public function testDecodedNumericGenreLabelsRemainStrings(): void
    {
        $decode = new \ReflectionMethod(LibraryStatisticsCalculator::class, 'decodeGenres');

        self::assertSame(
            ['1984', 'Drama', '01984', '0'],
            $decode->invoke($this->calculator, '["1984","Drama","1984","01984","0",""]', 1),
        );
    }

    /** Numeric genres count each title once and reach the payload as strings in text order. */
    public function testNumericGenresKeepTheirCountsTextOrderAndJsonTypes(): void
    {
        $library = $this->seedLibrary('Numeric genres');
        $seed = $this->seedFile($library, $this->tempDir . '/numeric/movie.mkv');
        $statement = $this->db->prepare('INSERT INTO media_title_details (media_title_id, genres_json) VALUES (:id, :genres)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $seed['title'], SQLITE3_INTEGER);
        $statement->bindValue(':genres', '["1984","1984","2","10"]', SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();

        $stats = $this->calculator->computeStats($library);
        self::assertIsArray($stats['title_stats']);
        self::assertSame([
            ['label' => '10', 'value' => '10', 'count' => 1],
            ['label' => '1984', 'value' => '1984', 'count' => 1],
            ['label' => '2', 'value' => '2', 'count' => 1],
        ], $stats['title_stats']['genres']);
        self::assertSame($stats['title_stats']['genres'], json_decode(json_encode($stats['title_stats']['genres'], JSON_THROW_ON_ERROR), true));
    }

    // getAllLibraryIds

    public function testGetAllLibraryIdsReturnsOnlyNonDeletedOrdered(): void
    {
        $keepB = $this->seedLibrary('Bravo');
        $keepA = $this->seedLibrary('Alpha');
        $gone = $this->seedLibrary('Zulu', deleted: true);

        $ids = $this->calculator->getAllLibraryIds();

        self::assertSame([$keepB, $keepA], $ids, 'Deleted libraries are excluded and the list is id-ordered.');
        self::assertNotContains($gone, $ids);
    }

    public function testAWorkFolderIsNotALibraryToCompute(): void
    {
        $library = $this->seedLibrary('Movies');
        $this->seedLibrary('Downloads', kind: 'work_folder');

        self::assertSame([$library], $this->calculator->getAllLibraryIds());
    }

    /**
     * Every library's numbers leave a work folder's files out and keep a file outside every
     * library, in the stored totals and in the live breakdown.
     */
    public function testEveryLibraryLeavesAWorkFoldersFilesOut(): void
    {
        $library = $this->seedLibrary('Movies');
        $workFolder = $this->seedLibrary('Downloads', kind: 'work_folder');
        $this->seedFile($library, $this->tempDir . '/movies/a.mkv', size: 10);
        $this->seedFile($workFolder, $this->tempDir . '/downloads/b.srt', size: 20, ext: 'srt');
        $outside = $this->seedFile($library, $this->tempDir . '/outside/c.mkv', size: 30);
        $this->db->exec('UPDATE media_files SET library_id = NULL WHERE id = ' . $outside['file']);

        $stats = $this->calculator->computeStats(null);

        self::assertSame(2, $stats['file_count']);
        self::assertSame(40, $stats['total_size_bytes']);
        self::assertSame(2, $this->calculator->computeBreakdown('title.kinds', null)['base_total']);
        self::assertSame(1, $this->calculator->computeStats($workFolder)['file_count']);
    }

    // core counts

    public function testComputeStatsCoreCounts(): void
    {
        $lib = $this->seedLibrary('Movies');
        // Two files in one folder (one title), one file in another folder (another title).
        $this->seedFile($lib, $this->tempDir . '/A/a1.mkv', size: 100);
        $this->seedFile($lib, $this->tempDir . '/A/a2.mkv', size: 200);
        $this->seedFile($lib, $this->tempDir . '/B/b1.mkv', size: 300);

        $stats = $this->calculator->computeStats($lib);

        self::assertSame(3, $stats['file_count']);
        self::assertSame(2, $stats['title_count'], 'Two distinct media_titles (one per folder).');
        self::assertSame(2, $stats['folder_count']);
        self::assertSame(600, $stats['total_size_bytes']);
    }

    public function testComputeStatsScopesToTheRequestedLibrary(): void
    {
        $lib1 = $this->seedLibrary('One');
        $lib2 = $this->seedLibrary('Two');
        $this->seedFile($lib1, $this->tempDir . '/one/x.mkv', size: 10);
        $this->seedFile($lib2, $this->tempDir . '/two/y.mkv', size: 20);
        $this->seedFile($lib2, $this->tempDir . '/two/z.mkv', size: 30);

        self::assertSame(1, $this->calculator->computeStats($lib1)['file_count']);
        self::assertSame(2, $this->calculator->computeStats($lib2)['file_count']);
        // The null (all-libraries) scope sees everything.
        self::assertSame(3, $this->calculator->computeStats(null)['file_count']);
    }

    public function testComputeStatsExcludesSoftDeletedFiles(): void
    {
        $lib = $this->seedLibrary('Movies');
        $this->seedFile($lib, $this->tempDir . '/live/a.mkv', size: 100);
        $this->seedFile($lib, $this->tempDir . '/dead/b.mkv', size: 999, deletedAt: '2026-07-01T00:00:00Z');

        $stats = $this->calculator->computeStats($lib);

        self::assertSame(1, $stats['file_count']);
        self::assertSame(100, $stats['total_size_bytes'], 'Soft-deleted bytes must not be summed.');
    }

    public function testComputeBreakdownMatchesTitleCertificationStats(): void
    {
        $lib = $this->seedLibrary('Movies');
        $pg = $this->seedFile($lib, $this->tempDir . '/pg/a.mkv');
        $ratedR = $this->seedFile($lib, $this->tempDir . '/r/b.mkv');
        $this->db->exec("INSERT INTO media_title_details (media_title_id, certification) VALUES ({$pg['title']}, 'PG'), ({$ratedR['title']}, 'R')");

        $stats = $this->calculator->computeStats(null);
        self::assertIsArray($stats['title_stats']);
        $breakdown = $this->calculator->computeBreakdown('title.certifications', null);

        self::assertSame($stats['title_stats']['certifications'], [
            ['label' => $breakdown['rows'][0]['label'], 'value' => $breakdown['rows'][0]['label'], 'count' => $breakdown['rows'][0]['count']],
            ['label' => $breakdown['rows'][1]['label'], 'value' => $breakdown['rows'][1]['label'], 'count' => $breakdown['rows'][1]['count']],
        ]);
        self::assertSame(2, $breakdown['unique_values']);
        self::assertSame(2, $breakdown['base_total']);
    }

    public function testLiveBreakdownReturnsMoreThanTheCachedHundredRows(): void
    {
        $lib = $this->seedLibrary('Many certifications');
        for ($index = 1; $index <= 105; $index++) {
            $seed = $this->seedFile($lib, $this->tempDir . "/rating-{$index}/movie.mkv");
            $this->db->exec(
                "INSERT INTO media_title_details (media_title_id, certification) VALUES ({$seed['title']}, 'Rating {$index}')",
            );
        }

        $breakdown = $this->calculator->computeBreakdown('title.certifications', $lib);

        self::assertCount(105, $breakdown['rows']);
        self::assertSame(105, $breakdown['unique_values']);
    }

    /**
     * The 26 dimensions the values modal can ask for, and the row each must produce
     * from the one fully-described file below.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function breakdownDimensions(): array
    {
        return [
            'title.kinds'                => ['title.kinds', 'Movie'],
            'title.statuses'             => ['title.statuses', 'Released'],
            'title.certifications'       => ['title.certifications', 'PG-13'],
            'title.original_languages'   => ['title.original_languages', 'English'],
            'title.release_years'        => ['title.release_years', '2020'],
            'title.studios'              => ['title.studios', 'Acme Pictures'],
            'title.genres'               => ['title.genres', 'Drama'],
            'video.codecs'               => ['video.codecs', 'HEVC'],
            'video.format_profiles'      => ['video.format_profiles', 'Main 10'],
            'video.format_levels'        => ['video.format_levels', '5.1'],
            'video.resolutions'          => ['video.resolutions', '1080p'],
            'video.display_aspect_ratios' => ['video.display_aspect_ratios', '1.778'],
            'video.frame_rates'          => ['video.frame_rates', '23.976'],
            'video.colour_primaries'     => ['video.colour_primaries', 'BT.709'],
            'audio.languages'            => ['audio.languages', 'English'],
            'audio.codecs'               => ['audio.codecs', 'DTS'],
            'audio.format_commercials'   => ['audio.format_commercials', 'DTS-HD Master Audio'],
            'audio.channels'             => ['audio.channels', '6'],
            'audio.channel_layouts'      => ['audio.channel_layouts', 'L R C LFE Ls Rs'],
            'audio.bit_rate_modes'       => ['audio.bit_rate_modes', 'VBR'],
            'audio.bit_depths'           => ['audio.bit_depths', '24'],
            'audio.sampling_rates'       => ['audio.sampling_rates', '48000'],
            'audio.service_kinds'        => ['audio.service_kinds', 'Default'],
            'text.languages'             => ['text.languages', 'English'],
            'text.codecs'                => ['text.codecs', 'UTF-8'],
            'text.service_kinds'         => ['text.service_kinds', 'Default'],
        ];
    }

    /**
     * `computeBreakdown()` routes 26 dimensions to eight different query shapes, and a
     * deleted arm does not fail. It falls through to the extension breakdown, which
     * matches nothing and answers with an EMPTY modal. Twenty-five of the twenty-six
     * arms could be removed one at a time with the suite green: only
     * `title.certifications` had a test. Same shape as the pilot's `MimeTypes` finding,
     * where the whole audio block was unasserted.
     */
    #[DataProvider('breakdownDimensions')]
    public function testEveryBreakdownDimensionReachesItsOwnQuery(string $dimension, string $expectedLabel): void
    {
        $library = $this->seedFullyDescribedFile();

        $breakdown = $this->calculator->computeBreakdown($dimension, $library);

        self::assertSame(
            1,
            $breakdown['unique_values'],
            "{$dimension} must reach its own query rather than the extension fallback",
        );
        self::assertSame($expectedLabel, $breakdown['rows'][0]['label']);
    }

    // one pass per breakdown

    /**
     * A format, column or language breakdown reads its `mediainfo_* JOIN media_files`
     * once, not once per number it reports.
     *
     * The join visits `media_files` by rowid per track in an order uncorrelated with
     * rowid, so its working set is the whole table whatever the page-cache ceiling is:
     * on a 138,400-file library the video-codec breakdown read about 660 MB per request as
     * three passes. Counting the statements is the only way to pin that, because the
     * payload is identical either way. Which is exactly how it stayed unnoticed.
     */
    public function testAMediaInfoBreakdownRunsOneQueryNotThree(): void
    {
        $library = $this->seedFullyDescribedFile();

        // One statement of the breakdown's own shape, to read the authorizer's
        // events-per-statement off this build rather than assume it. The library is bound as the
        // breakdown binds it, because SQLite 3.54 prepares a statement again for a bound value.
        $onePass = $this->countJoinPassesDuring(function () use ($library): void {
            $statement = $this->db->prepare(
                'SELECT mv.format, COUNT(*) AS cnt FROM mediainfo_video_tracks mv
                 INNER JOIN media_files mf ON mf.id = mv.media_file_id
                 WHERE mf.library_id = :lib_id AND mf.deleted_at IS NULL GROUP BY mv.format',
            );
            self::assertNotFalse($statement);
            $statement->bindValue(':lib_id', $library, SQLITE3_INTEGER);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->fetchArray();
            $result->finalize();
            $statement->close();
        });
        self::assertGreaterThan(0, $onePass, 'The authorizer must see the calibration statement.');

        foreach (['video.codecs', 'video.format_profiles', 'audio.languages'] as $dimension) {
            $passes = $this->countJoinPassesDuring(
                fn(): array => $this->calculator->computeBreakdown($dimension, $library),
            );
            self::assertSame(
                $onePass,
                $passes,
                "{$dimension} must walk its mediainfo/media_files join once; three separate "
                . 'aggregates over that same join is what this replaced',
            );
        }

        // The two breakdowns deliberately left alone still pay for their second pass,
        // so a fold that quietly reached them would show up here rather than nowhere.
        self::assertSame(
            $onePass * 2,
            $this->countJoinPassesDuring(
                fn(): array => $this->calculator->computeBreakdown('video.resolutions', $library),
            ),
            'video.resolutions is still breakdown-plus-total; update this when it is folded too.',
        );
    }

    /**
     * The three numbers a breakdown reports still agree with the rows it returns after
     * the fold: the totals now come from summing the group counts rather than from
     * their own `COUNT(*)`, and an off-by-one there would be invisible in the panel.
     */
    public function testABreakdownsTotalsStillAgreeWithItsRows(): void
    {
        $library = $this->seedLibrary('Movies');
        $a = $this->seedFile($library, $this->tempDir . '/1/a.mkv');
        $b = $this->seedFile($library, $this->tempDir . '/2/b.mkv');
        $c = $this->seedFile($library, $this->tempDir . '/3/c.mkv');
        $this->seedVideo($a['file'], format: 'AVC', width: 1920, height: 1080);
        $this->seedVideo($b['file'], format: 'AVC', width: 1920, height: 1080);
        $this->seedVideo($c['file'], format: 'HEVC', width: 3840, height: 2160);
        // A fourth track with no format at all: it counts toward the denominator and
        // toward neither the rows nor the distinct-value count.
        $d = $this->seedFile($library, $this->tempDir . '/4/d.mkv');
        $this->db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, width, height) VALUES ({$d['file']}, 1280, 720)");
        // A soft-deleted file's track is outside every one of the three numbers.
        $gone = $this->seedFile($library, $this->tempDir . '/5/e.mkv', deletedAt: '2026-08-01T00:00:00Z');
        $this->seedVideo($gone['file'], format: 'AV1', width: 1920, height: 1080);

        $breakdown = $this->calculator->computeBreakdown('video.codecs', $library);

        self::assertSame(
            [['label' => 'AVC', 'value' => 'AVC', 'count' => 2], ['label' => 'HEVC', 'value' => 'HEVC', 'count' => 1]],
            $breakdown['rows'],
            'Only tracks that carry a format become rows, ordered by count.',
        );
        self::assertSame(2, $breakdown['unique_values'], 'The NULL bucket is not a distinct format.');
        self::assertSame(4, $breakdown['base_total'], 'Every live track counts toward the denominator, format or not.');
    }

    /**
     * The empty string is a format but not a column value. The one place the two
     * families differ, and the distinction their separate `COUNT(DISTINCT …)`
     * statements used to carry.
     */
    public function testTheEmptyStringCountsAsAFormatButNotAsAColumnValue(): void
    {
        $library = $this->seedLibrary('Movies');
        $withValue = $this->seedFile($library, $this->tempDir . '/1/a.mkv');
        $withEmpty = $this->seedFile($library, $this->tempDir . '/2/b.mkv');
        $this->seedVideo($withValue['file'], format: 'AVC', width: 1920, height: 1080);
        $this->db->exec(
            "INSERT INTO mediainfo_video_tracks (media_file_id, format, format_profile, width, height)
             VALUES ({$withEmpty['file']}, '', '', 1920, 1080)",
        );
        $this->db->exec(
            "UPDATE mediainfo_video_tracks SET format_profile = 'High' WHERE media_file_id = {$withValue['file']}",
        );

        $formats = $this->calculator->computeBreakdown('video.codecs', $library);
        self::assertSame(2, $formats['unique_values'], "A format breakdown excludes only NULL.");
        self::assertContains('', array_column($formats['rows'], 'label'));

        $profiles = $this->calculator->computeBreakdown('video.format_profiles', $library);
        self::assertSame(1, $profiles['unique_values'], 'A column breakdown excludes NULL and the empty string.');
        self::assertSame([['label' => 'High', 'value' => 'High', 'count' => 1]], $profiles['rows']);
        self::assertSame(2, $profiles['base_total'], 'Both tracks still count toward the denominator.');
    }

    /**
     * 966 4: the titles are folded into their figures a row at a time, so what the statistics hold does
     * not grow with the library. The rows of 4,000 titles whose lists of genres all differ took several MB
     * when they were held together.
     */
    public function testTheTitlesAreCountedWithoutHoldingThemAll(): void
    {
        $libraryId = $this->seedLibrary('Films');
        $titles = 4_000;
        $numbers = "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$titles})";
        $now = "'2026-07-17T10:00:00Z'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) {$numbers} SELECT i, 'Film ' || i, '/films/Film ' || i, 'movie', {$now}, {$now} FROM n",
            "INSERT INTO media_title_details (media_title_id, status, genres_json) {$numbers} SELECT i, 'released', (SELECT json_group_array('A genre with quite a long name ' || b.value) FROM json_each('[0,1,2,3,4,5,6,7,8,9,10,11]') b WHERE (n.i >> b.value) & 1) FROM n",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) {$numbers} SELECT i, i, {$now}, {$now} FROM n",
            "INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) {$numbers} SELECT i, {$libraryId}, '/films/Film ' || i || '/Film.mkv', 'Film.mkv', 'mkv', 1000, 1748000000, {$now} FROM n",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
        $this->calculator->computeStats($this->seedLibrary('Empty'));
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $stats = $this->calculator->computeStats($libraryId);

        $held = (memory_get_peak_usage() - $before) / 1_048_576;
        self::assertLessThan(3.0, $held, sprintf('It held %.1f MB.', $held));
        self::assertSame($titles, $stats['title_count']);
        self::assertIsArray($stats['title_stats']);
        self::assertIsArray($stats['title_stats']['genres']);
        // Of the numbers 1 to 4,000, 2,000 are odd, and each odd one gives its title the first genre.
        self::assertContains(['label' => 'A genre with quite a long name 0', 'value' => 'A genre with quite a long name 0', 'count' => 2_000], $stats['title_stats']['genres']);
        self::assertCount(12, $stats['title_stats']['genres']);
    }

    /**
     * How many statements read `media_files.deleted_at` while $work runs. That is, how
     * many times the breakdown's expensive join is walked.
     *
     * SQLite's authorizer is asked once per column per statement at prepare time, and
     * every one of these statements carries `mf.deleted_at IS NULL`, so the count of
     * that one column is the count of passes. Counting SELECTs instead would be
     * measuring the wrong thing: the runner's own bookkeeping shows up there too.
     *
     * @param callable():mixed $work
     */
    private function countJoinPassesDuring(callable $work): int
    {
        $passes = 0;
        $this->db->setAuthorizer(
            static function (int $action, ?string $arg1, ?string $arg2) use (&$passes): int {
                if ($action === SQLite3::READ && $arg1 === 'media_files' && $arg2 === 'deleted_at') {
                    $passes++;
                }
                return SQLite3::OK;
            },
        );
        try {
            $work();
        } finally {
            $this->db->setAuthorizer(null);
        }
        return $passes;
    }

    public function testComputeBreakdownRejectsUnknownDimension(): void
    {
        self::assertSame(
            ['rows' => [], 'unique_values' => 0, 'base_total' => 0],
            $this->calculator->computeBreakdown('video.not_a_column', null),
        );
    }

    public function testComputeBreakdownFiltersExtensionsByPanelCategory(): void
    {
        $lib = $this->seedLibrary('Mixed');
        $this->seedFile($lib, $this->tempDir . '/v/a.mkv', ext: 'mkv');
        $this->seedFile($lib, $this->tempDir . '/v/b.mp4', ext: 'mp4');
        $this->seedFile($lib, $this->tempDir . '/a/c.mp3', ext: 'mp3');

        self::assertSame(
            [
                'rows' => [
                    ['label' => 'mkv', 'value' => 'mkv', 'count' => 1],
                    ['label' => 'mp4', 'value' => 'mp4', 'count' => 1],
                ],
                'unique_values' => 2,
                'base_total' => 2,
            ],
            $this->calculator->computeBreakdown('files.extensions.video', $lib),
        );
    }

    public function testComputeStatsMissingMediaInfoCount(): void
    {
        // Asymmetric on purpose (2 unparsed, 1 parsed) so `NOT EXISTS` ( to 2) is
        // distinguishable from an inverted `EXISTS` ( to 1).
        $lib = $this->seedLibrary('Movies');
        $withInfo = $this->seedFile($lib, $this->tempDir . '/p/parsed.mkv');
        $this->seedFile($lib, $this->tempDir . '/u/unparsed1.mkv');
        $this->seedFile($lib, $this->tempDir . '/u/unparsed2.mkv');
        $this->seedGeneral($withInfo['file']);

        self::assertSame(2, $this->calculator->computeStats($lib)['missing_mediainfo_count']);
    }

    /**
     * A sidecar the enrichment rules skip is never probed, so it is neither missing nor part
     * of the MediaInfo total, while an unprobed video still counts. The rules here are the
     * shipped only-list's shape, video and nothing else for subtitles.
     */
    public function testASkippedSidecarIsNotMissingMediaInfo(): void
    {
        $this->policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);
        $lib = $this->seedLibrary('Movies');
        $parsed = $this->seedFile($lib, $this->tempDir . '/p/parsed.mkv');
        $this->seedGeneral($parsed['file']);
        $this->seedFile($lib, $this->tempDir . '/u/unparsed.mkv');
        $this->seedFile($lib, $this->tempDir . '/u/unparsed.en.srt', ext: 'srt');

        $stats = $this->calculator->computeStats($lib);

        self::assertSame(1, $stats['missing_mediainfo_count'], 'the unprobed mkv counts and the skipped srt does not');
        self::assertSame(2, $stats['enrichable_file_count'], 'the MediaInfo total leaves the srt out');
        self::assertSame(3, $stats['file_count'], 'the srt is still a file of the library');
    }

    /** Adding a skipped extension to the only-list makes its files owed a probe again. */
    public function testASkippedFileCountsOnceItsExtensionIsAddedToTheOnlyList(): void
    {
        $lib = $this->seedLibrary('Movies');
        $this->seedFile($lib, $this->tempDir . '/u/unparsed.mkv');
        $this->seedFile($lib, $this->tempDir . '/u/unparsed.en.srt', ext: 'srt');

        $this->policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);
        self::assertSame(1, $this->calculator->computeStats($lib)['missing_mediainfo_count']);

        $this->policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv', 'srt']);
        $stats = $this->calculator->computeStats($lib);
        self::assertSame(2, $stats['missing_mediainfo_count']);
        self::assertSame(2, $stats['enrichable_file_count']);
    }

    /**
     * The exclude list and the path globs narrow the count as the only-list does, because all
     * three come from the one predicate the gap fill reads.
     */
    public function testTheExcludeListAndPathGlobsNarrowTheMissingCount(): void
    {
        $this->policy = ScanExclusionPolicy::fromLists([], [], ['nfo'], ['*/extras/*']);
        $lib = $this->seedLibrary('Movies');
        $this->seedFile($lib, $this->tempDir . '/Heat/heat.mkv');
        $this->seedFile($lib, $this->tempDir . '/Heat/heat.nfo', ext: 'nfo');
        $this->seedFile($lib, $this->tempDir . '/Heat/Extras/deleted.mkv');

        $stats = $this->calculator->computeStats($lib);

        self::assertSame(1, $stats['missing_mediainfo_count']);
        self::assertSame(1, $stats['enrichable_file_count']);
    }

    // category stats

    public function testComputeStatsCategoryStatsCountsVideoExtensions(): void
    {
        $lib = $this->seedLibrary('Movies');
        $this->seedFile($lib, $this->tempDir . '/v/a.mkv', ext: 'mkv');
        $this->seedFile($lib, $this->tempDir . '/v/b.mkv', ext: 'mkv');
        $this->seedFile($lib, $this->tempDir . '/v/c.mp4', ext: 'mp4');

        $category = $this->calculator->computeStats($lib)['category_stats'];
        self::assertIsArray($category);
        self::assertArrayHasKey('video', $category);
        $video = $category['video'];
        self::assertIsArray($video);

        self::assertSame(3, $video['count']);
        self::assertSame(['mkv' => 2, 'mp4' => 1], $video['top10']);
    }

    // subtitle coverage

    public function testComputeStatsSubtitleCoveragePercent(): void
    {
        $lib = $this->seedLibrary('Movies');
        $subbed = $this->seedFile($lib, $this->tempDir . '/s/withsub.mkv');
        $this->seedFile($lib, $this->tempDir . '/n/nosub.mkv');
        $this->seedText($subbed['file'], format: 'UTF-8', language: 'eng');

        $stats = $this->calculator->computeStats($lib);
        self::assertSame(1, $stats['titles_with_subs']);
        self::assertSame(50, $stats['subtitle_coverage_pct'], '1 of 2 titles has a text track.');
    }

    /**
     * 50% is a fixed point: `round`, `floor` and `ceil` all agree on it, so the only
     * coverage assertion in the file could not tell them apart. Both of the calculator's
     * `round()` calls need a fraction that is not exactly representable to be pinned.
     * the same "asserted only the exact powers" shape the `ByteFormatter` pilot found.
     */
    public function testTheAveragesRoundRatherThanTruncate(): void
    {
        // 1 of 3 titles subtitled = 33.33% (round and floor agree, ceil would say 34);
        // average of 100/100/101 = 100.33 bytes, same shape.
        $down = $this->seedLibrary('Rounds down');
        $subbed = $this->seedFile($down, $this->tempDir . '/d1/a.mkv', size: 100);
        $this->seedFile($down, $this->tempDir . '/d2/b.mkv', size: 100);
        $this->seedFile($down, $this->tempDir . '/d3/c.mkv', size: 101);
        $this->seedText($subbed['file'], format: 'UTF-8', language: 'eng');

        $downStats = $this->calculator->computeStats($down);
        self::assertSame(33, $downStats['subtitle_coverage_pct']);
        self::assertSame(100, $downStats['average_file_size_bytes']);

        // 2 of 3 = 66.67% (round and ceil agree, floor would say 66); average of
        // 100/101/101 = 100.67.
        $up = $this->seedLibrary('Rounds up');
        $first = $this->seedFile($up, $this->tempDir . '/u1/a.mkv', size: 100);
        $second = $this->seedFile($up, $this->tempDir . '/u2/b.mkv', size: 101);
        $this->seedFile($up, $this->tempDir . '/u3/c.mkv', size: 101);
        $this->seedText($first['file'], format: 'UTF-8', language: 'eng');
        $this->seedText($second['file'], format: 'UTF-8', language: 'eng');

        $upStats = $this->calculator->computeStats($up);
        self::assertSame(67, $upStats['subtitle_coverage_pct']);
        self::assertSame(101, $upStats['average_file_size_bytes']);
    }

    // track stats

    public function testComputeStatsVideoCodecBreakdownAndResolutions(): void
    {
        $lib = $this->seedLibrary('Movies');
        $a = $this->seedFile($lib, $this->tempDir . '/1/a.mkv');
        $b = $this->seedFile($lib, $this->tempDir . '/2/b.mkv');
        $c = $this->seedFile($lib, $this->tempDir . '/3/c.mkv');
        $this->seedVideo($a['file'], format: 'AVC', width: 1920, height: 1080);
        $this->seedVideo($b['file'], format: 'AVC', width: 1920, height: 1080);
        $this->seedVideo($c['file'], format: 'HEVC', width: 3840, height: 2160);

        $video = $this->trackStats($lib, 'video');
        self::assertSame(3, $video['total']);
        // AVC (2) before HEVC (1), each a {format,count} row.
        self::assertSame([
            ['format' => 'AVC', 'count' => 2],
            ['format' => 'HEVC', 'count' => 1],
        ], $video['codecs']);

        $resolutions = $video['resolutions'];
        self::assertIsArray($resolutions);
        $labels = array_column($resolutions, 'label');
        self::assertContains('1080p', $labels);
        self::assertContains('4K', $labels);
    }

    /** A film's trailer is not one of the library's films, so its tracks count in no breakdown. */
    public function testAFilmsExtrasCountInNoTrackBreakdown(): void
    {
        $lib = $this->seedLibrary('Movies');
        $film = $this->seedFile($lib, $this->tempDir . '/Metropolis (1927)/Metropolis (1927).mkv');
        $trailer = $this->seedFile($lib, $this->tempDir . '/Metropolis (1927)/Metropolis (1927)-trailer.mkv');
        self::assertNotFalse($this->db->exec(
            "INSERT INTO media_title_extras (media_title_id, extra_key, created_at, updated_at) VALUES ({$trailer['title']}, 'metropolis (1927)-trailer', '2026-01-01', '2026-01-01')",
        ));
        self::assertNotFalse($this->db->exec(
            "UPDATE media_items SET kind = 'extra', extra_key = 'metropolis (1927)-trailer', media_title_extra_id = last_insert_rowid() WHERE id = {$trailer['item']}",
        ));
        $this->seedVideo($film['file'], format: 'HEVC', width: 3840, height: 2160);
        $this->seedVideo($trailer['file'], format: 'AVC', width: 1920, height: 1080);
        $this->seedAudio($film['file'], format: 'DTS', language: 'en');
        $this->seedAudio($trailer['file'], format: 'AAC', language: 'de');

        $video = $this->trackStats($lib, 'video');
        self::assertSame(1, $video['total']);
        self::assertSame([['format' => 'HEVC', 'count' => 1]], $video['codecs']);
        self::assertSame(['4K'], array_column(self::list($video['resolutions']), 'label'));
        self::assertSame(['DTS'], array_column(self::list($this->trackStats($lib, 'audio')['codecs']), 'format'));

        $live = $this->calculator->computeBreakdown('video.resolutions', $lib);
        self::assertSame(['4K'], array_column($live['rows'], 'label'));
        self::assertSame(1, $live['base_total']);
        self::assertSame(['en'], array_column($this->calculator->computeBreakdown('audio.languages', $lib)['rows'], 'value'));
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $rows): array
    {
        self::assertIsArray($rows);

        return array_values(array_filter($rows, 'is_array'));
    }

    public function testComputeStatsAudioLanguageBreakdownUsesFriendlyNames(): void
    {
        $lib = $this->seedLibrary('Movies');
        $a = $this->seedFile($lib, $this->tempDir . '/1/a.mkv');
        $b = $this->seedFile($lib, $this->tempDir . '/2/b.mkv');
        $this->seedAudio($a['file'], format: 'AC-3', language: 'en');
        $this->seedAudio($b['file'], format: 'DTS', language: 'en');

        $audio = $this->trackStats($lib, 'audio');
        self::assertSame(2, $audio['total']);
        self::assertSame(1, $audio['unique_languages']);
        self::assertSame(2, $audio['unique_codecs']);

        $languages = $audio['languages'];
        self::assertIsArray($languages);
        self::assertNotEmpty($languages);
        $first = $languages[0];
        self::assertIsArray($first);
        // LanguageUtils maps iso2 'en' to a friendly English name; the raw code is kept for filtering.
        self::assertSame('English', $first['language']);
        self::assertSame('en', $first['language_code']);
        self::assertSame(2, $first['count']);
    }

    public function testComputeStatsAudioServiceKindsIncludeDefaultAndForced(): void
    {
        $lib = $this->seedLibrary('Movies');
        $a = $this->seedFile($lib, $this->tempDir . '/1/a.mkv');
        $this->seedAudio($a['file'], format: 'AC-3', language: 'en', isDefault: true, isForced: true);

        $audio = $this->trackStats($lib, 'audio');
        $serviceKinds = $audio['service_kinds'];
        self::assertIsArray($serviceKinds);
        $labels = array_column($serviceKinds, 'label');
        self::assertContains('Default', $labels);
        self::assertContains('Forced', $labels);
    }

    /**
     * The service-kind tally has three independent sources. The track's own
     * `service_kind` string, the `default` flag and the `forced` flag. And only the two
     * flags were asserted. The whole `service_kind` arm could be deleted with the suite
     * green, so a commentary or hearing-impaired track would simply stop being counted.
     */
    public function testServiceKindLabelsComeFromTheColumnAsWellAsTheFlags(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/sk/a.mkv');
        $this->seedText($seed['file'], format: 'UTF-8', language: 'eng');
        $this->db->exec(
            "UPDATE mediainfo_text_tracks SET service_kind = 'HI', \"default\" = 0, forced = 0
             WHERE media_file_id = {$seed['file']}",
        );

        self::assertSame(
            [['label' => 'Hearing Impaired', 'value' => 'HI', 'count' => 1]],
            $this->trackStatsList($lib, 'text', 'service_kinds'),
            'the column is a source of its own',
        );

        // A blank column contributes nothing. It is not a label in its own right.
        $blank = $this->seedLibrary('Blank kinds');
        $blankSeed = $this->seedFile($blank, $this->tempDir . '/sk2/b.mkv');
        $this->seedText($blankSeed['file'], format: 'UTF-8', language: 'eng');
        $this->db->exec(
            "UPDATE mediainfo_text_tracks SET service_kind = '', \"default\" = 1, forced = 0
             WHERE media_file_id = {$blankSeed['file']}",
        );

        self::assertSame(
            ['Default'],
            array_column($this->trackStatsList($blank, 'text', 'service_kinds'), 'label'),
        );
    }

    /**
     * A track with neither flag set contributes no `Default`/`Forced` row at all. The
     * two `> 0` gates that decide it were unheld, so an all-zero library could have
     * grown a `Default: 0` row nobody would notice was wrong.
     */
    public function testNeitherDefaultNorForcedIsListedWhenNoTrackCarriesTheFlag(): void
    {
        $lib = $this->seedLibrary('No flags');
        $seed = $this->seedFile($lib, $this->tempDir . '/nf/a.mkv');
        $this->seedAudio($seed['file'], format: 'AC-3', language: 'en');

        self::assertSame([], $this->trackStatsList($lib, 'audio', 'service_kinds'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function trackStatsList(int $libraryId, string $kind, string $key): array
    {
        $bucket = $this->trackStats($libraryId, $kind)[$key];
        self::assertIsArray($bucket);
        $rows = [];
        foreach ($bucket as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    // recently added titles + cover resolution

    /**
     * A Plex-only title joins the shelf, and the payload names no image of it, because the web
     * tier asks TitleArtworkUrls for each image when it shows the shelf.
     */
    public function testComputeStatsRecentTitlesNameNoImage(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/only.mkv');
        $this->seedPlexTitle($seed['title'], ratingKey: 600);

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertCount(1, $recent);
        $title = $recent[0];
        self::assertIsArray($title);
        self::assertSame($seed['title'], $title['id']);
        foreach (['poster', 'banner', 'fanart', 'has_poster', 'has_banner', 'has_fanart'] as $key) {
            self::assertArrayNotHasKey($key, $title);
        }
        self::assertNull($title['media_manager_remote_id']);
    }

    /** The shelf orders by the sources' added date, and the app's own created_at plays no part. */
    public function testComputeStatsRecentTitlesOrderedByMostRecentFirst(): void
    {
        $lib = $this->seedLibrary('Movies');
        $old = $this->seedFile($lib, $this->tempDir . '/old/old.mkv', createdAt: '2026-07-17T00:00:00Z');
        $new = $this->seedFile($lib, $this->tempDir . '/new/new.mkv', createdAt: '2026-01-01T00:00:00Z');
        $this->seedPlexTitle($old['title'], ratingKey: 601, addedAt: '2019-04-03 22:39:44');
        $this->seedPlexTitle($new['title'], ratingKey: 602, addedAt: '2024-01-30 16:17:22');

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertSame([$new['title'], $old['title']], array_column($recent, 'id'));
        self::assertSame([$this->tempDir . '/new', $this->tempDir . '/old'], array_column($recent, 'title_path'));
        self::assertSame([strtotime('2024-01-30 16:17:22 UTC'), strtotime('2019-04-03 22:39:44 UTC')], array_column($recent, 'added_at'));
    }

    /**
     * A title only a metadata provider illustrates joins the shelf, so the web tier shows the
     * provider's image and credits it.
     */
    public function testATitleOnlyAProvidersArtworkHoldsJoinsTheShelf(): void
    {
        $lib = $this->seedLibrary('Movies');
        $provided = $this->seedFile($lib, $this->tempDir . '/provided/movie.mkv');
        $bare = $this->seedFile($lib, $this->tempDir . '/bare/movie.mkv');
        foreach ([
            "INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (40, 'tvdb', 'TheTVDB', 'thetvdb', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, poster_path, fetched_at, created_at, updated_at)"
                . " VALUES ({$provided['title']}, 40, 'thetvdb', '9', 'search', '/banners/posters/9.jpg', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),"
                . " ({$bare['title']}, 40, 'thetvdb', '10', 'search', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            'UPDATE media_titles SET added_at = ' . (time() - 86400),
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }

        $recent = (array) $this->calculator->computeStats($lib)['recently_added_titles'];

        self::assertSame([$provided['title']], array_column($recent, 'id'), 'A title no source illustrates stays off the shelf.');
        $title = $recent[0] ?? null;
        self::assertIsArray($title);
        self::assertArrayNotHasKey('has_poster', $title);
    }

    /**
     * An album no source illustrates joins the shelf when its folder holds a cover image or its music
     * records an embedded cover, because the page shows that cover. An album with neither, and a
     * movie with a cover image in its folder, stay off it.
     */
    public function testAnAlbumWithItsOwnCoverArtJoinsTheShelf(): void
    {
        $lib = $this->seedLibrary('Music');
        $imaged = $this->seedFile($lib, $this->tempDir . '/imaged/cover.jpg', ext: 'jpg');
        $this->seedFile($lib, $this->tempDir . '/imaged/01.flac', ext: 'flac');
        $embedded = $this->seedFile($lib, $this->tempDir . '/embedded/01.flac', ext: 'flac');
        $bare = $this->seedFile($lib, $this->tempDir . '/bare/01.flac', ext: 'flac');
        $movie = $this->seedFile($lib, $this->tempDir . '/movie/cover.jpg', ext: 'jpg');
        foreach ([
            "UPDATE media_titles SET kind = 'album', added_at = " . (time() - 86400),
            "UPDATE media_titles SET kind = 'movie' WHERE id = {$movie['title']}",
            "INSERT INTO mediainfo_music_tags (media_file_id, cover) VALUES ({$embedded['file']}, 1), ({$bare['file']}, 0)",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }

        $recent = (array) $this->calculator->computeStats($lib)['recently_added_titles'];

        self::assertEqualsCanonicalizing([$imaged['title'], $embedded['title']], array_column($recent, 'id'));
    }

    /**
     * A title nothing dates has no place on a shelf ordered by date: its source gives a
     * placeholder and its file's modified time is a placeholder too.
     */
    public function testComputeStatsShelfLeavesAnUndatedTitleOut(): void
    {
        $lib = $this->seedLibrary('Movies');
        $dated = $this->seedFile($lib, $this->tempDir . '/dated/movie.mkv');
        $undated = $this->seedFile($lib, $this->tempDir . '/undated/movie.mkv');
        $this->db->exec('UPDATE media_files SET file_mtime = 0 WHERE id = ' . $undated['file']);
        $this->seedPlexTitle($dated['title'], ratingKey: 603);
        $this->seedPlexTitle($undated['title'], ratingKey: 604, addedAt: '0001-01-01 00:00:00');

        $stats = $this->calculator->computeStats($lib);

        self::assertSame([$dated['title']], array_column((array) $stats['recently_added_titles'], 'id'));
        self::assertSame(1, $stats['undated_title_count']);
    }

    /**
     * A title is dated by the earliest valid date across its media managers and media
     * servers, and a value before 1990 is a placeholder. Weeks start on a Monday.
     */
    public function testGrowthDatesATitleByItsEarliestSourceAndSkipsPlaceholders(): void
    {
        $lib = $this->seedLibrary('Series');
        $seed = $this->seedFile($lib, $this->tempDir . '/S/e1.mkv', size: 700);
        $this->seedServarrTitle($seed['title'], servarrTitleId: 5, connectionId: 3, addedAt: '0001-01-01 00:00:00');
        $this->seedPlexTitle($seed['title'], ratingKey: 605, addedAt: '2024-03-08 10:00:00');
        $this->seedMediaServerTitle($seed['title'], 'jellyfin', 'j1', null, addedAt: '2024-05-01 10:00:00');

        $weeks = $this->growthWeeks($this->calculator->computeStats($lib));

        // 2024-03-08 is a Friday, so its week starts on Monday 2024-03-04.
        self::assertSame(1, $weeks['2024-03-04'][0]);
        self::assertSame(1, array_sum(array_column($weeks, 0)));
    }

    /** A file is dated by its media server, then by its modification time. */
    public function testGrowthDatesAFileByItsServerThenItsModificationTime(): void
    {
        $lib = $this->seedLibrary('Movies');
        $served = $this->seedFile($lib, $this->tempDir . '/A/served.mkv', size: 300);
        $this->seedFile($lib, $this->tempDir . '/B/local.mkv', size: 500);
        $placeholder = $this->seedFile($lib, $this->tempDir . '/C/placeholder.mkv', size: 900);
        $this->seedServerFile($served['file'], '2025-01-15 08:00:00');
        $this->seedServerFile($placeholder['file'], '1900-01-01 00:00:00');
        $this->db->exec('UPDATE media_files SET file_mtime = 0 WHERE id = ' . $placeholder['file']);

        $stats = $this->calculator->computeStats($lib);
        $weeks = $this->growthWeeks($stats);

        // 2025-01-15 is a Wednesday. The second file's mtime, 1748000000, is Friday
        // 2025-05-23. The third has a placeholder date and no mtime, so no week holds it.
        self::assertSame(1, $weeks['2025-01-13'][1]);
        self::assertSame(300, $weeks['2025-01-13'][2]);
        self::assertSame(1, $weeks['2025-05-19'][1]);
        self::assertSame(500, $weeks['2025-05-19'][2]);
        self::assertSame(2, array_sum(array_column($weeks, 1)));
        self::assertSame(1, $stats['undated_file_count']);
    }

    /** A week that spans two months splits across them, so each month holds only its own days. */
    public function testGrowthMonthsSplitAWeekAtTheMonthsEnd(): void
    {
        $lib = $this->seedLibrary('Movies');
        $april = $this->seedFile($lib, $this->tempDir . '/A/april.mkv', size: 300);
        $may = $this->seedFile($lib, $this->tempDir . '/B/may.mkv', size: 500);
        // Monday 2024-04-29 and Thursday 2024-05-02 share a week. The files' modified times
        // are placeholders, so the titles stay undated and only the files fill the months.
        $this->seedServerFile($april['file'], '2024-04-29 08:00:00');
        $this->seedServerFile($may['file'], '2024-05-02 08:00:00');
        $this->db->exec('UPDATE media_files SET file_mtime = 0');

        $stats = $this->calculator->computeStats($lib);

        self::assertSame([0, 2, 800], $this->growthWeeks($stats)['2024-04-29']);
        self::assertSame(['2024-04' => [0, 1, 300], '2024-05' => [0, 1, 500]], $stats['growth_months']);
    }

    /** The 30-day counts read the sources' dates, so a rebuilt database's created_at does not count. */
    public function testRecentCountsUseTheSourcesDatesRatherThanCreatedAt(): void
    {
        $lib = $this->seedLibrary('Movies');
        $now = gmdate('Y-m-d H:i:s');
        $fresh = $this->seedFile($lib, $this->tempDir . '/fresh/movie.mkv', createdAt: '2020-01-01T00:00:00Z');
        $rebuilt = $this->seedFile($lib, $this->tempDir . '/rebuilt/movie.mkv', createdAt: gmdate('Y-m-d\TH:i:s\Z'));
        $this->seedPlexTitle($fresh['title'], ratingKey: 606, addedAt: gmdate('Y-m-d H:i:s', time() - 5 * 86400));
        $this->seedPlexTitle($rebuilt['title'], ratingKey: 607, addedAt: '2021-06-01 00:00:00');
        $this->seedServerFile($fresh['file'], $now);
        $this->seedServerFile($rebuilt['file'], '2021-06-01 00:00:00');

        $before = LibraryAddedDates::recentSince();
        $stats = $this->calculator->computeStats($lib);

        self::assertSame(1, $stats['recently_added_title_count_30d']);
        self::assertSame(1, $stats['recently_added_30d']);
        self::assertGreaterThanOrEqual($before, $stats['recently_added_since']);
    }

    /**
     * The backdrop's candidates are the titles a source draws, whatever images they have, because
     * the web tier keeps those with a wide image, see LibraryStatsControllerTest.
     */
    public function testBackdropCandidatesHoldEveryTitleASourceDraws(): void
    {
        $lib = $this->seedLibrary('Movies');
        $wide = $this->seedFile($lib, $this->tempDir . '/wide/movie.mkv');
        $posterOnly = $this->seedFile($lib, $this->tempDir . '/poster/movie.mkv');
        $this->seedMediaServerTitle($wide['title'], 'jellyfin', 'w1', ArtworkFlags::POSTER | ArtworkFlags::FANART);
        $this->seedMediaServerTitle($posterOnly['title'], 'jellyfin', 'p1', ArtworkFlags::POSTER);

        $pool = array_column((array) $this->calculator->computeStats($lib)['backdrop_titles'], 'id');
        sort($pool);

        self::assertSame([$wide['title'], $posterOnly['title']], $pool);
    }

    public function testComputeStatsRecentTitlesFillTheSetFromArtworkEligibleTitles(): void
    {
        $lib = $this->seedLibrary('Music');
        $withoutArtwork = $this->seedFile(
            $lib,
            $this->tempDir . '/newest-without-art/track.flac',
            createdAt: '2026-07-30T00:00:00Z',
        );

        for ($index = 0; $index < LibraryStatisticsCalculator::SHELF_N; $index++) {
            $seed = $this->seedFile(
                $lib,
                $this->tempDir . '/album-' . $index . '/track.flac',
            );
            $this->seedPlexTitle($seed['title'], ratingKey: 700 + $index, addedAt: gmdate('Y-m-d H:i:s', 1_780_000_000 - $index * 86400));
        }

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertCount(LibraryStatisticsCalculator::SHELF_N, $recent);
        self::assertNotContains($withoutArtwork['title'], array_column($recent, 'id'));
    }

    public function testComputeStatsRecentTitleWithServarrLinkStillRecordsItsPoster(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/movie.mkv');
        $this->seedLibraryPath($lib, $this->tempDir . '/T', connectionId: 7);
        $this->seedServarrTitle($seed['title'], servarrTitleId: 55, connectionId: 7, addedAt: '2026-07-17 10:00:00');

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        $title = $recent[0];
        self::assertIsArray($title);
        self::assertSame(55, $title['media_manager_remote_id']);
        self::assertSame($seed['title'], $title['id']);
    }

    /** A title whose sources hold no image still joins the shelf, which then draws its empty frame. */
    public function testComputeStatsKeepsATitleWhoseSourcesHoldNoImage(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/absent.mkv');
        $this->seedServarrTitle($seed['title'], servarrTitleId: 55, connectionId: 7);
        $this->seedPlexTitle($seed['title'], ratingKey: 600);
        $this->db->exec('UPDATE mediamanager_titles SET artwork_flags = 0 WHERE media_title_id = ' . $seed['title']);
        $this->db->exec('UPDATE mediaserver_titles SET artwork_flags = 0 WHERE media_title_id = ' . $seed['title']);

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertSame([$seed['title']], array_column($recent, 'id'));
        self::assertSame([55], array_column($recent, 'media_manager_remote_id'));
    }

    /** A Plex title Plex holds no image of joins the shelf too, as a title Sonarr holds does. */
    public function testComputeStatsKeepsAPlexTitleWithoutAnImage(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/plex-only.mkv');
        $this->seedPlexTitle($seed['title'], ratingKey: 601);
        $this->db->exec('UPDATE mediaserver_titles SET artwork_flags = 0 WHERE media_title_id = ' . $seed['title']);

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertSame([$seed['title']], array_column($recent, 'id'));
        self::assertSame([null], array_column($recent, 'media_manager_remote_id'));
    }

    /** A library whose only source is Jellyfin or Emby still has recent titles. */
    #[DataProvider('jellyfinFamilyServices')]
    public function testComputeStatsRecentTitlesIncludeAJellyfinFamilyOnlyTitle(string $service): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/' . $service . '.mkv');
        $this->seedMediaServerTitle($seed['title'], $service, 'a1b2c3', ArtworkFlags::POSTER | ArtworkFlags::FANART);

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertCount(1, $recent);
        $title = $recent[0];
        self::assertIsArray($title);
        self::assertSame($seed['title'], $title['id']);
        self::assertSame($this->tempDir . '/T', $title['title_path']);
    }

    /** @return array<string, array{string}> */
    public static function jellyfinFamilyServices(): array
    {
        return ['jellyfin' => ['jellyfin'], 'emby' => ['emby']];
    }

    /** A title two media servers hold joins the shelf once. */
    public function testComputeStatsTitleOfTwoMediaServersJoinsTheShelfOnce(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/both.mkv');
        $this->seedPlexTitle($seed['title'], ratingKey: 610);
        $this->db->exec('UPDATE mediaserver_titles SET artwork_flags = ' . ArtworkFlags::POSTER . ' WHERE media_title_id = ' . $seed['title']);
        $this->seedMediaServerTitle($seed['title'], 'jellyfin', 'd4e5f6', ArtworkFlags::POSTER | ArtworkFlags::BANNER);

        $recent = $this->calculator->computeStats($lib)['recently_added_titles'];
        self::assertIsArray($recent);
        self::assertSame([$seed['title']], array_column($recent, 'id'));
    }

    /** A title linked to no source has no artwork route, so it stays out of the set. */
    public function testComputeStatsRecentTitlesSkipAJellyfinRowWithNoRemoteId(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/unlinked.mkv');
        $this->seedMediaServerTitle($seed['title'], 'jellyfin', '', ArtworkFlags::POSTER);

        self::assertSame([], $this->calculator->computeStats($lib)['recently_added_titles']);
    }

    public function testComputeStatsMissingMediaManagerTitleCount(): void
    {
        $lib = $this->seedLibrary('Movies');
        $linked = $this->seedFile($lib, $this->tempDir . '/L/linked.mkv');
        $this->seedFile($lib, $this->tempDir . '/U/unlinked.mkv');
        $this->seedServarrTitle($linked['title'], servarrTitleId: 99, connectionId: 3);

        self::assertSame(1, $this->calculator->computeStats($lib)['missing_media_manager_title_count']);
    }

    /** A title whose only media manager is turned off counts as missing from a media manager, and a deleted one too. */
    public function testComputeStatsCountsATitleOfAMediaManagerThatIsOffAsMissing(): void
    {
        $lib = $this->seedLibrary('Movies');
        $linked = $this->seedFile($lib, $this->tempDir . '/L/linked.mkv');
        $this->seedServarrTitle($linked['title'], servarrTitleId: 99, connectionId: 3);
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 3');

        self::assertSame(1, $this->calculator->computeStats($lib)['missing_media_manager_title_count']);

        $this->db->exec("UPDATE connections SET enabled = 1, deleted_at = '2026-11-30 00:00:00' WHERE id = 3");

        self::assertSame(1, $this->calculator->computeStats($lib)['missing_media_manager_title_count']);

        $this->db->exec('UPDATE connections SET deleted_at = NULL WHERE id = 3');

        self::assertSame(0, $this->calculator->computeStats($lib)['missing_media_manager_title_count']);
    }

    /**
     * A media manager that is off, or deleted, leaves the Sources section, as a media server that
     * is off does, so the panel does not send a person to every title as "not linked" to it.
     */
    public function testAMediaManagerThatIsOffLeavesTheCoverage(): void
    {
        $lib = $this->seedLibrary('Movies');
        $linked = $this->seedFile($lib, $this->tempDir . '/L/linked.mkv');
        $this->seedFile($lib, $this->tempDir . '/U/unlinked.mkv');
        $this->seedServarrTitle($linked['title'], servarrTitleId: 99, connectionId: 7);
        $this->db->exec("UPDATE media_titles SET kind = 'movie'");

        $coverage = $this->calculator->computeStats($lib)['media_manager_coverage'];
        self::assertIsArray($coverage);
        self::assertArrayHasKey('radarr', $coverage, 'a media manager that is on keeps its row');

        $this->db->exec("UPDATE connections SET enabled = 0 WHERE type = 'radarr'");
        self::assertSame([], $this->calculator->computeStats($lib)['media_manager_coverage']);

        $this->db->exec("UPDATE connections SET enabled = 1, deleted_at = '2026-11-30 00:00:00' WHERE type = 'radarr'");
        self::assertSame([], $this->calculator->computeStats($lib)['media_manager_coverage']);
    }

    /**
     * Each metadata provider in use counts, by kind, the movies and the series of the scope it
     * matched, a row whose fetch answered, so TheTVDB's row that never answered leaves its series
     * unmatched. The counts are kept by kind because the Movie Matching and Series Matching
     * settings choose the kinds a row shows when the panel draws.
     */
    public function testAMetadataProviderCountsTheMoviesAndSeriesItMatchedByKind(): void
    {
        $lib = $this->seedProviderLibrary();

        self::assertSame([
            'thetvdb'    => ['movie' => ['total' => 2, 'linked' => 1], 'series' => ['total' => 1, 'linked' => 0]],
            'themoviedb' => ['movie' => ['total' => 2, 'linked' => 1], 'series' => ['total' => 1, 'linked' => 1]],
        ], $this->providerCoverage($lib));
    }

    /** A provider whose connections are all off, or deleted, gives no row, as a media manager that is off does. */
    public function testAMetadataProviderThatIsOffLeavesTheCoverage(): void
    {
        $lib = $this->seedProviderLibrary();

        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 41');
        self::assertSame(['thetvdb'], array_keys($this->providerCoverage($lib)));

        $this->db->exec("UPDATE connections SET enabled = 1, deleted_at = '2026-12-14 00:00:00' WHERE id = 41");
        self::assertSame(['thetvdb'], array_keys($this->providerCoverage($lib)));
    }

    /** A provider covers only the kinds it holds records of, so a music library gets no provider row. */
    public function testAMusicLibraryGetsNoMetadataProviderRow(): void
    {
        $this->seedProviderLibrary();
        $music = $this->seedLibrary('Music');
        $album = $this->seedFile($music, $this->tempDir . '/Artist/Album/01.flac', ext: 'flac');
        $this->db->exec("UPDATE media_titles SET kind = 'album' WHERE id = {$album['title']}");

        self::assertSame([], $this->providerCoverage($music));

        $all = $this->providerCoverage(null);
        self::assertSame(['movie', 'series'], array_keys($all['themoviedb'] ?? []), 'Every library together still leaves the album out.');
    }

    /**
     * The link of a provider row, compiled by the media table's own filter, lists exactly the
     * titles the row counts as not matched, for each set of kinds the two matching settings can
     * require, in one library and in every library together where an album sits beside the
     * movies and the series.
     */
    public function testAProviderRowsLinkListsTheTitlesItCountsAsNotMatched(): void
    {
        $lib = $this->seedProviderLibrary();
        $music = $this->seedLibrary('Music');
        $album = $this->seedFile($music, $this->tempDir . '/Artist/Album/01.flac', ext: 'flac');
        $this->db->exec("UPDATE media_titles SET kind = 'album' WHERE id = {$album['title']}");

        foreach ([$lib, null] as $scope) {
            foreach ($this->providerCoverage($scope) as $type => $byKind) {
                foreach ([['movie'], ['series'], ['movie', 'series']] as $kinds) {
                    $rules = LibraryStatsFilterLinks::coverageRules($type . '_title', false, $kinds);
                    $notMatched = $this->titlesMatching($rules, $scope);
                    $counted = array_sum(array_map(static fn(string $kind): int => $byKind[$kind]['total'] - $byKind[$kind]['linked'], $kinds));
                    self::assertCount($counted, $notMatched, $type . ' for ' . implode(' and ', $kinds) . ' in ' . ($scope === null ? 'every library' : 'one library'));
                    self::assertNotContains($album['title'], $notMatched);
                }
            }
        }
    }

    /**
     * A Movies library holds two movies and a series: TMDB matched a movie and the series,
     * TheTVDB one movie and holds a row for the series that never answered, and a TMDB
     * connection that is off holds the other movie.
     */
    private function seedProviderLibrary(): int
    {
        $lib = $this->seedLibrary('Movies');
        $first = $this->seedFile($lib, $this->tempDir . '/First (2001)/first.mkv');
        $second = $this->seedFile($lib, $this->tempDir . '/Second (2002)/second.mkv');
        $show = $this->seedFile($lib, $this->tempDir . '/Show/S01E01.mkv');
        $now = "'2026-12-14 00:00:00'";
        foreach ([
            "UPDATE media_titles SET kind = 'movie' WHERE id IN ({$first['title']}, {$second['title']})",
            "UPDATE media_titles SET kind = 'series' WHERE id = {$show['title']}",
            "INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES
                (40, 'tvdb-40', 'TheTVDB', 'thetvdb', 1, {$now}, {$now}),
                (41, 'tmdb-41', 'TMDB', 'themoviedb', 1, {$now}, {$now}),
                (42, 'tmdb-42', 'TMDB Off', 'themoviedb', 0, {$now}, {$now})",
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES
                ({$first['title']}, 40, 'thetvdb', '1', 'search', {$now}, {$now}, {$now}),
                ({$show['title']}, 40, 'thetvdb', '2', 'search', NULL, {$now}, {$now}),
                ({$first['title']}, 41, 'themoviedb', '3', 'search', {$now}, {$now}, {$now}),
                ({$show['title']}, 41, 'themoviedb', '4', 'search', {$now}, {$now}, {$now}),
                ({$second['title']}, 42, 'themoviedb', '5', 'search', {$now}, {$now}, {$now})",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }

        return $lib;
    }

    /**
     * The payload's provider coverage, computed now, each kind's entry asserted to be the two
     * values an entry holds.
     *
     * @return array<string, array<string, array{total: int, linked: int}>>
     *
     * @phpstan-impure
     */
    private function providerCoverage(?int $libraryId): array
    {
        $coverage = $this->calculator->computeStats($libraryId)['metadata_provider_coverage'];
        self::assertIsArray($coverage);
        $typed = [];
        foreach ($coverage as $type => $byKind) {
            self::assertIsArray($byKind);
            foreach ($byKind as $kind => $entry) {
                self::assertIsArray($entry);
                self::assertSame(['total', 'linked'], array_keys($entry));
                $typed[(string) $type][(string) $kind] = ['total' => Cast::toInt($entry['total']), 'linked' => Cast::toInt($entry['linked'])];
            }
        }

        return $typed;
    }

    /**
     * The distinct titles of the scope's live files that the rules match, compiled by the media
     * table's filter builder.
     *
     * @param list<array{source: string, field: string, operator: string, values: list<string>, connector?: string}> $rules
     * @return list<int>
     */
    private function titlesMatching(array $rules, ?int $libraryId): array
    {
        $conditions = (new FilterConditionBuilder())->buildFilterConditions($rules, new SqlPlaceholderAllocator());
        self::assertCount(count($rules), $conditions);
        $sql = 'SELECT DISTINCT mt.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id'
            . ' JOIN media_titles mt ON mt.id = mi.media_title_id WHERE mf.deleted_at IS NULL'
            . ($libraryId === null ? '' : ' AND mf.library_id = ' . $libraryId);
        $bindings = [];
        foreach ($conditions as $condition) {
            $sql .= ' AND ' . $condition->sql;
            $bindings += $condition->bindings;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY mt.id');
        self::assertNotFalse($stmt, $this->db->lastErrorMsg() . "\n" . $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = Cast::toInt($row['id'] ?? 0);
        }

        return $ids;
    }

    /** A poster that only a media server that is off holds is not counted. */
    public function testComputeStatsLeavesOutTheArtworkOfAMediaServerThatIsOff(): void
    {
        $lib = $this->seedLibrary('Movies');
        $seed = $this->seedFile($lib, $this->tempDir . '/T/off.mkv');
        $this->seedMediaServerTitle($seed['title'], 'jellyfin', 'j1', ArtworkFlags::POSTER);

        self::assertNotSame([], $this->calculator->computeStats($lib)['recently_added_titles']);

        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 9');

        self::assertSame([], $this->calculator->computeStats($lib)['recently_added_titles']);
    }

    // empty DB

    public function testComputeStatsOnEmptyDatabaseIsAllZeros(): void
    {
        $stats = $this->calculator->computeStats(null);

        self::assertSame(0, $stats['file_count']);
        self::assertSame(0, $stats['title_count']);
        self::assertSame(0, $stats['subtitle_coverage_pct']);
        self::assertSame([], $stats['recently_added_titles']);
    }

    // Helpers

    /** A configured empty library reports zero counts even when another library contains media. */
    public function testAnEmptyLibraryDoesNotBorrowStatisticsFromAnotherLibrary(): void
    {
        $empty = $this->seedLibrary('Empty');
        $this->seedFullyDescribedFile();
        $populatedTitle = (int) $this->db->querySingle('SELECT id FROM media_titles LIMIT 1');
        $this->seedServarrTitle($populatedTitle, 99, 3, addedAt: gmdate('Y-m-d H:i:s'));
        $stats = $this->calculator->computeStats($empty);
        $keys = [
            'title_count', 'file_count', 'folder_count', 'total_size_bytes',
            'average_file_size_bytes', 'largest_file_size_bytes', 'subtitle_coverage_pct',
            'titles_with_subs', 'recently_added_30d', 'recently_added_title_count_30d',
            'enrichable_file_count', 'missing_mediainfo_count', 'missing_media_manager_title_count',
        ];

        self::assertSame(array_fill_keys($keys, 0), array_intersect_key($stats, array_flip($keys)));
        self::assertSame([], $stats['recently_added_titles']);
        self::assertSame([], $stats['backdrop_titles']);
        self::assertSame([], $stats['growth_weeks']);
        self::assertSame([], $stats['growth_months']);
    }

    /**
     * The payload's growth weeks, each asserted to be the three counts a week holds.
     *
     * @param array<string, mixed> $stats
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    private function growthWeeks(array $stats): array
    {
        $weeks = $stats['growth_weeks'];
        self::assertIsArray($weeks);
        $typed = [];
        foreach ($weeks as $week => $counts) {
            self::assertIsArray($counts);
            self::assertCount(3, $counts);
            $typed[(string) $week] = [Cast::toInt($counts[0] ?? 0), Cast::toInt($counts[1] ?? 0), Cast::toInt($counts[2] ?? 0)];
        }

        return $typed;
    }

    /**
     * Compute stats and return the `track_stats.<kind>` sub-array, asserting its
     * shape at each hop (computeStats returns array<string, mixed>).
     *
     * @return array<string, mixed>
     */
    private function trackStats(?int $libraryId, string $kind): array
    {
        $trackStats = $this->calculator->computeStats($libraryId)['track_stats'];
        self::assertIsArray($trackStats);
        $kindStats = $trackStats[$kind];
        self::assertIsArray($kindStats);
        /** @var array<string, mixed> $kindStats */
        return $kindStats;
    }

    /**
     * One file with every column the breakdowns read filled in exactly once, so each
     * dimension's own query has a single, distinct row to find.
     */
    private function seedFullyDescribedFile(): int
    {
        $library = $this->seedLibrary('Breakdowns');
        $seed = $this->seedFile($library, $this->tempDir . '/one/movie.mkv', ext: 'mkv');
        $this->seedGeneral($seed['file']);

        $this->db->exec(
            "UPDATE media_titles SET kind = 'movie', release_year = 2020 WHERE id = {$seed['title']}",
        );
        $this->db->exec(
            "INSERT INTO media_title_details (media_title_id, status, certification, original_language, studio, genres_json)
             VALUES ({$seed['title']}, 'released', 'PG-13', 'en', 'Acme Pictures', '[\"Drama\"]')",
        );

        $this->seedVideo($seed['file'], 'HEVC', 1920, 1080);
        $this->db->exec(
            "UPDATE mediainfo_video_tracks SET format_profile = 'Main 10', format_level = '5.1',
                 display_aspect_ratio = '1.778', frame_rate = '23.976', colour_primaries = 'BT.709'
             WHERE media_file_id = {$seed['file']}",
        );

        $this->seedAudio($seed['file'], 'DTS', 'eng', isDefault: true);
        $this->db->exec(
            "UPDATE mediainfo_audio_tracks SET format_commercial_if_any = 'DTS-HD Master Audio',
                 channels = 6, channel_layout = 'L R C LFE Ls Rs', bit_rate_mode = 'VBR',
                 bit_depth = 24, sampling_rate = 48000
             WHERE media_file_id = {$seed['file']}",
        );

        $this->seedText($seed['file'], 'UTF-8', 'eng');
        $this->db->exec("UPDATE mediainfo_text_tracks SET \"default\" = 1 WHERE media_file_id = {$seed['file']}");

        return $library;
    }

    private function seedLibrary(string $name, bool $deleted = false, string $kind = 'library'): int
    {
        $this->db->exec(sprintf(
            "INSERT INTO libraries (name, deleted_at, kind) VALUES ('%s', %s, '%s')",
            SQLite3::escapeString($name),
            $deleted ? "CURRENT_TIMESTAMP" : "NULL",
            SQLite3::escapeString($kind),
        ));
        return (int) $this->db->lastInsertRowID();
    }

    private function seedLibraryPath(int $libraryId, string $path, int $connectionId): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO library_paths (library_id, path, connection_id) VALUES (%d, '%s', %d)",
            $libraryId,
            SQLite3::escapeString($path),
            $connectionId,
        ));
    }

    private function seedServarrTitle(int $mediaTitleId, int $servarrTitleId, int $connectionId, ?string $addedAt = null): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, remote_added_at, created_at, updated_at, service)
             VALUES (%d, %d, %d, %s, '2026-07-17T10:00:00Z', '2026-07-17T10:00:00Z', 'sonarr')",
            $mediaTitleId,
            $connectionId,
            $servarrTitleId,
            $addedAt === null ? 'NULL' : "'" . SQLite3::escapeString($addedAt) . "'",
        ));
    }

    private function seedPlexTitle(int $mediaTitleId, int $ratingKey, string $addedAt = '2026-07-17 10:00:00'): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, remote_added_at, created_at, updated_at)
             VALUES (:media_title_id, 8, 'plex', 1, 'movie', :remote_id, :added_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        $stmt->bindValue(':remote_id', $ratingKey, SQLITE3_INTEGER);
        $stmt->bindValue(':added_at', $addedAt, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
    }

    private function seedMediaServerTitle(
        int $mediaTitleId,
        string $service,
        string $remoteId,
        ?int $artworkFlags,
        string $addedAt = '2026-07-17 10:00:00',
    ): void {
        $stmt = $this->db->prepare(
            "INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, artwork_flags, remote_added_at, created_at, updated_at)
             VALUES (:media_title_id, 9, :service, 'lib-guid', 'movies', :remote_id, :flags, :added_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service, SQLITE3_TEXT);
        $stmt->bindValue(':remote_id', $remoteId, SQLITE3_TEXT);
        $stmt->bindValue(':flags', $artworkFlags, $artworkFlags === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':added_at', $addedAt, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
    }

    private function seedServerFile(int $mediaFileId, string $addedAt): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at)
             VALUES (%d, 8, 'plex', 'f%d', '%s', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            $mediaFileId,
            $mediaFileId,
            SQLite3::escapeString($addedAt),
        ));
    }

    /**
     * @return array{file:int, title:int, item:int}
     */
    private function seedFile(
        int $libraryId,
        string $path,
        string $ext = 'mkv',
        int $size = 1000,
        ?string $createdAt = null,
        ?string $deletedAt = null,
    ): array {
        $now = $createdAt ?? '2026-07-17T10:00:00Z';
        $titlePath = SQLite3::escapeString(dirname($path));

        $this->db->exec(
            "INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Seed', '{$titlePath}', '{$now}', '{$now}')",
        );
        $titleId = (int) $this->db->querySingle("SELECT id FROM media_titles WHERE title_path = '{$titlePath}'");

        $this->db->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$now}', '{$now}')");
        $itemId = (int) $this->db->lastInsertRowID();

        $filename = SQLite3::escapeString(basename($path));
        $deleted = $deletedAt === null ? 'NULL' : "'" . SQLite3::escapeString($deletedAt) . "'";
        $this->db->exec(sprintf(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES (%d, %d, '%s', '%s', '%s', %d, 1748000000, '%s', %s)",
            $itemId,
            $libraryId,
            SQLite3::escapeString($path),
            $filename,
            SQLite3::escapeString($ext),
            $size,
            $now,
            $deleted,
        ));

        return ['file' => (int) $this->db->lastInsertRowID(), 'title' => $titleId, 'item' => $itemId];
    }

    private function seedGeneral(int $fileId): void
    {
        $this->db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES ({$fileId}, 0, 0)");
    }

    private function seedVideo(int $fileId, string $format, int $width, int $height): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO mediainfo_video_tracks (media_file_id, format, width, height) VALUES (%d, '%s', %d, %d)",
            $fileId,
            SQLite3::escapeString($format),
            $width,
            $height,
        ));
    }

    private function seedAudio(int $fileId, string $format, string $language, bool $isDefault = false, bool $isForced = false): void
    {
        $this->db->exec(sprintf(
            'INSERT INTO mediainfo_audio_tracks (media_file_id, format, language_normalized, "default", forced) VALUES (%d, \'%s\', \'%s\', %d, %d)',
            $fileId,
            SQLite3::escapeString($format),
            SQLite3::escapeString($language),
            $isDefault ? 1 : 0,
            $isForced ? 1 : 0,
        ));
    }

    private function seedText(int $fileId, string $format, string $language): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO mediainfo_text_tracks (media_file_id, format, language_normalized) VALUES (%d, '%s', '%s')",
            $fileId,
            SQLite3::escapeString($format),
            SQLite3::escapeString($language),
        ));
    }

    private function runMigration(SqliteConnection $db): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $migrator = new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
        $migrator->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
