<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;

/**
 * The "All libraries" fold, field by field.
 *
 * `aggregateFromCaches()` reduces N per-library payloads into one, and it is ~35 separate
 * accumulations written out longhand: eleven scalar sums, one max, two derived percentages,
 * a bucket merge, a per-category top-N merge, three track-kind merges and two coverage
 * merges. A mutation baseline found every one of them individually mutable: each `+=`
 * to `=` or `-=`, each `?? 0` to `?? 1`, each field's key swappable for its neighbor's,
 * with the suite green. The existing test file covers which branch the service takes
 * (cache hit / recompute / stale / aggregate) and one keyed-list merge. It never asserted
 * an aggregated number.
 *
 * Every value in the two fixture payloads below is distinct. That is the design: with
 * all-zero payloads, a field reading its neighbor's key produced the right answer, and
 * so did `-=` and `=`. Here the sums are unique, so any of those fails.
 *
 * This is the calculated-fields family shape. The panel's numbers are the only place a
 * fold like this is visible, and a wrong one reads as a library problem, not a code one.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryStatisticsServiceAggregationTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private SqliteConnection $db;
    private LibraryStatisticsCache&MockObject $cache;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();

        $this->logger = self::createStub(LoggerInterface::class);
        $this->cache = $this->createMock(LibraryStatisticsCache::class);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // The eleven scalar sums, each from its own key

    /**
     * Each additive field is summed across libraries and reads its own key. The two
     * fixture values differ per field and no two fields share a sum, so a `-=`, an `=`,
     * or a key read off by one row all produce a number that is not the expected one.
     */
    #[DataProvider('additiveFields')]
    public function testEveryAdditiveFieldIsSummedAcrossLibraries(string $field, int $expected): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame($expected, $stats[$field]);
    }

    /** @return array<string, array{string, int}> */
    public static function additiveFields(): array
    {
        return [
            'title_count'                       => ['title_count', 11 + 23],
            'file_count'                        => ['file_count', 101 + 307],
            'folder_count'                      => ['folder_count', 13 + 29],
            'total_size_bytes'                  => ['total_size_bytes', 5_000 + 9_000],
            'recently_added_30d'                => ['recently_added_30d', 17 + 31],
            'recently_added_title_count_30d'    => ['recently_added_title_count_30d', 19 + 37],
            'enrichable_file_count'             => ['enrichable_file_count', 83 + 97],
            'missing_mediainfo_count'           => ['missing_mediainfo_count', 41 + 43],
            'missing_media_manager_title_count' => ['missing_media_manager_title_count', 47 + 53],
            'titles_with_subs'                  => ['titles_with_subs', 7 + 10],
        ];
    }

    /**
     * The largest file is a max, not a sum. The biggest file in the library is one real
     * file, and adding two libraries' largest together names a file that does not exist.
     */
    public function testTheLargestFileIsTheBiggestOfTheLibrariesNotTheirTotal(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame(8_000, $stats['largest_file_size_bytes']);
    }

    /** The max holds whichever order the libraries arrive in. */
    public function testTheLargestFileIsOrderIndependent(): void
    {
        $stats = $this->aggregateOf($this->libraryTwo(), $this->libraryOne());

        self::assertSame(8_000, $stats['largest_file_size_bytes']);
    }

    /**
     * A payload missing a field contributes nothing rather than fataling. A cache blob
     * written before a field existed is what the `?? 0` is for, and the panel must
     * show the libraries that do have it rather than a fatal.
     */
    public function testALibraryPayloadMissingAFieldContributesNothingForIt(): void
    {
        $trimmed = $this->libraryTwo();
        unset($trimmed['title_count'], $trimmed['file_count'], $trimmed['largest_file_size_bytes']);

        $stats = $this->aggregateOf($this->libraryOne(), $trimmed);

        self::assertSame(11, $stats['title_count'], 'the older payload adds nothing, not one');
        self::assertSame(101, $stats['file_count']);
        self::assertSame(6_000, $stats['largest_file_size_bytes'], 'the max ignores the absent one');
    }

    // The two derived numbers

    /**
     * The average is computed on the totals, not averaged from the per-library averages.
     * Those differ whenever the libraries hold different numbers of files, and it is the
     * per-library mean that is the wrong answer.
     */
    public function testTheAverageFileSizeIsDerivedFromTheAggregatedTotals(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame((int) round(14_000 / 408), $stats['average_file_size_bytes']);
    }

    /** No files means no average, never a division by zero. */
    public function testAnEmptyAggregateReportsNoAverageRatherThanDividingByZero(): void
    {
        $stats = $this->aggregateOf($this->zeroedPayload(), $this->zeroedPayload());

        self::assertSame(0, $stats['average_file_size_bytes']);
        self::assertSame(0, $stats['subtitle_coverage_pct']);
    }

    /**
     * Subtitle coverage is a percentage of the aggregated title count, rounded. 17 of 34
     * is 50. The rounding is asserted separately below because `floor` and `round` agree
     * on a half and disagree on everything else.
     */
    public function testSubtitleCoverageIsAPercentageOfTheAggregatedTitleCount(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame(50, $stats['subtitle_coverage_pct']);
    }

    #[DataProvider('coverageRoundings')]
    public function testSubtitleCoverageRoundsRatherThanTruncating(int $withSubs, int $titles, int $expected): void
    {
        $one = $this->zeroedPayload();
        $one['titles_with_subs'] = $withSubs;
        $one['title_count'] = $titles;

        $stats = $this->aggregateOf($one, $this->zeroedPayload());

        self::assertSame($expected, $stats['subtitle_coverage_pct']);
    }

    /** @return array<string, array{int, int, int}> */
    public static function coverageRoundings(): array
    {
        return [
            'two thirds rounds up'   => [2, 3, 67],
            'one third rounds down'  => [1, 3, 33],
            'a half rounds up'       => [1, 2, 50],
            'none is zero'           => [0, 5, 0],
            'all is a hundred'       => [5, 5, 100],
        ];
    }

    // size_distribution, merged by bucket key

    /**
     * Buckets merge by their `key`. The counts and byte totals sum; the descriptive
     * fields (`label`, `min`, `max`) come from the first library that reported the bucket,
     * because they describe the bucket rather than the library. A bucket only one library
     * has still lands.
     */
    public function testSizeBucketsMergeByKeyAndSumTheirCounts(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        $buckets = $stats['size_distribution'];
        self::assertIsArray($buckets);
        self::assertSame([0, 1, 2], array_keys($buckets), 'the panel iterates this as a list');

        $byKey = [];
        foreach ($buckets as $bucket) {
            self::assertIsArray($bucket);
            $byKey[Cast::toString($bucket['key'] ?? '')] = $bucket;
        }

        self::assertSame(
            ['key' => 'small', 'label' => 'Under 1 GB', 'min' => 0, 'max' => 1_000, 'file_count' => 3 + 5, 'total_size_bytes' => 300 + 500],
            $byKey['small'],
        );
        self::assertSame(
            ['key' => 'large', 'label' => 'Over 1 GB', 'min' => 1_000, 'max' => null, 'file_count' => 2, 'total_size_bytes' => 2_000],
            $byKey['large'],
            'a bucket only the first library reports keeps its own numbers',
        );
        self::assertSame(
            ['key' => 'huge', 'label' => 'Over 10 GB', 'min' => 10_000, 'max' => null, 'file_count' => 1, 'total_size_bytes' => 9_000],
            $byKey['huge'],
            'a bucket only the second library reports still lands',
        );
    }

    /**
     * A bucket with no key has nowhere to merge to, and a non-array entry has nothing to
     * read. Both are passed over rather than becoming a nameless row on the chart.
     */
    public function testAMalformedSizeBucketIsPassedOverRatherThanCharted(): void
    {
        $one = $this->zeroedPayload();
        $one['size_distribution'] = [
            'not an array',
            ['label' => 'No key at all', 'file_count' => 9],
            ['key' => '', 'label' => 'Blank key', 'file_count' => 9],
            ['key' => 'ok', 'label' => 'Fine', 'min' => 0, 'max' => null, 'file_count' => 4, 'total_size_bytes' => 40],
        ];

        $stats = $this->aggregateOf($one, $this->zeroedPayload());

        $buckets = $stats['size_distribution'];
        self::assertIsArray($buckets);
        self::assertCount(1, $buckets);
        self::assertIsArray($buckets[0]);
        self::assertSame('ok', $buckets[0]['key']);
        self::assertSame(4, $buckets[0]['file_count']);
    }

    // category_stats: count plus a merged, re-sorted extension map

    /**
     * A category's file count sums, and its extension map merges per extension. The map is
     * then re-sorted by count descending, because two libraries' orders are each correct
     * separately and neither is correct merged.
     */
    public function testCategoryCountsSumAndTheirExtensionMapsMergeAndResort(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        $categories = $stats['category_stats'];
        self::assertIsArray($categories);
        self::assertSame(['video', 'audio'], array_keys($categories));

        $video = $categories['video'];
        self::assertIsArray($video);
        self::assertSame(70 + 90, $video['count']);
        self::assertSame(
            // mkv 40 + 80 = 120, avi 30, mp4 10, descending, whatever order they arrived in.
            ['mkv' => 120, 'avi' => 30, 'mp4' => 10],
            $video['top10'],
        );

        $audio = $categories['audio'];
        self::assertIsArray($audio);
        self::assertSame(5, $audio['count'], 'a category only one library has keeps its own count');
        self::assertSame(['flac' => 5], $audio['top10']);
    }

    /** The merged map keeps the stored cap, not the displayed one. */
    public function testTheMergedExtensionMapIsCappedAtTheStoredWidth(): void
    {
        $one = $this->zeroedPayload();
        $map = [];
        for ($i = 0; $i < LibraryStatisticsCalculator::STORE_N + 25; $i++) {
            $map['ext' . $i] = 1_000 - $i;
        }
        $one['category_stats'] = ['video' => ['count' => 1, 'top10' => $map]];

        $stats = $this->aggregateOf($one, $this->zeroedPayload());

        $categories = $stats['category_stats'];
        self::assertIsArray($categories);
        self::assertIsArray($categories['video']);
        $top10 = $categories['video']['top10'];
        self::assertIsArray($top10);
        self::assertCount(LibraryStatisticsCalculator::STORE_N, $top10);
        self::assertArrayHasKey('ext0', $top10, 'the highest count survives the cap');
    }

    // track_stats: three kinds, and the two counters video does not have

    /** Each track kind's total sums independently of the other two. */
    public function testEachTrackKindTotalSumsSeparately(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        $tracks = $stats['track_stats'];
        self::assertIsArray($tracks);
        self::assertIsArray($tracks['video']);
        self::assertIsArray($tracks['audio']);
        self::assertIsArray($tracks['text']);
        self::assertSame(100 + 200, $tracks['video']['total']);
        self::assertSame(150 + 250, $tracks['audio']['total']);
        self::assertSame(60 + 70, $tracks['text']['total']);
    }

    /**
     * `unique_languages` / `unique_codecs` exist for audio and text and not for video.
     * Video has no language. Inventing them for video would put two always-zero figures
     * on the panel.
     */
    public function testOnlyAudioAndTextCarryTheUniqueCounters(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        $tracks = $stats['track_stats'];
        self::assertIsArray($tracks);
        self::assertIsArray($tracks['video']);
        self::assertArrayNotHasKey('unique_languages', $tracks['video']);
        self::assertArrayNotHasKey('unique_codecs', $tracks['video']);

        self::assertIsArray($tracks['audio']);
        self::assertSame(3 + 4, $tracks['audio']['unique_languages']);
        self::assertSame(2 + 6, $tracks['audio']['unique_codecs']);
        self::assertIsArray($tracks['text']);
        self::assertSame(8 + 9, $tracks['text']['unique_languages']);
        self::assertSame(1 + 5, $tracks['text']['unique_codecs']);
    }

    /**
     * A track list merges on the column its own kind is keyed by: `language` for
     * languages, `format` for codecs. A merge on the wrong column turns two entries
     * for one language into two rows that each undercount.
     */
    public function testTrackListsMergeOnTheirOwnKeyColumn(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        $tracks = $stats['track_stats'];
        self::assertIsArray($tracks);
        self::assertIsArray($tracks['audio']);

        self::assertSame(
            [
                ['language' => 'English', 'count' => 12 + 8],
                ['language' => 'Japanese', 'count' => 4],
            ],
            $tracks['audio']['languages'],
        );
        self::assertSame(
            [['format' => 'AC-3', 'count' => 6 + 9], ['format' => 'DTS', 'count' => 2]],
            $tracks['audio']['codecs'],
        );
    }

    // The coverage maps

    /**
     * Coverage maps sum entry-wise on `total` and `linked`. Anything else in the entry
     * (`kind`) describes the service, not the library, so it comes from whichever library
     * reported the entry first. An entry only one library has contributes only its own
     * numbers, which is what keeps a movies-only "All libraries" view from growing an
     * all-zero Sonarr row.
     */
    public function testCoverageMapsSumEntryWiseAndCarryTheServicesOwnFields(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame([
            'plex'     => ['kind' => 'media_server', 'total' => 20 + 30, 'linked' => 15 + 25],
            'jellyfin' => ['kind' => 'media_server', 'total' => 12, 'linked' => 9],
        ], $stats['media_server_coverage']);

        self::assertSame([
            'radarr' => ['kind' => 'movie', 'total' => 44 + 66, 'linked' => 40 + 60],
            'sonarr' => ['kind' => 'series', 'total' => 55, 'linked' => 50],
        ], $stats['media_manager_coverage']);
    }

    /**
     * A metadata provider's coverage sums as the others do and joins the kinds each library
     * reports, so TMDB over a Movies and a Series library covers both kinds and its link of
     * every library lists the movies and the series it has not matched.
     */
    public function testAProvidersKindsJoinAcrossLibraries(): void
    {
        $stats = $this->aggregateOf(
            ['metadata_provider_coverage' => ['themoviedb' => ['kinds' => ['movie'], 'total' => 10, 'linked' => 8]]],
            ['metadata_provider_coverage' => [
                'themoviedb' => ['kinds' => ['series'], 'total' => 6, 'linked' => 5],
                'thetvdb'    => ['kinds' => ['series'], 'total' => 6, 'linked' => 6],
            ]],
        );

        self::assertSame([
            'themoviedb' => ['kinds' => ['movie', 'series'], 'total' => 16, 'linked' => 13],
            'thetvdb'    => ['kinds' => ['series'], 'total' => 6, 'linked' => 6],
        ], $stats['metadata_provider_coverage']);
    }

    /** A payload with no coverage map at all contributes nothing rather than fataling. */
    public function testAPayloadWithNoCoverageMapContributesNothing(): void
    {
        $trimmed = $this->libraryTwo();
        unset($trimmed['media_server_coverage'], $trimmed['media_manager_coverage']);

        $stats = $this->aggregateOf($this->libraryOne(), $trimmed);

        self::assertSame([
            'plex'     => ['kind' => 'media_server', 'total' => 20, 'linked' => 15],
            'jellyfin' => ['kind' => 'media_server', 'total' => 12, 'linked' => 9],
        ], $stats['media_server_coverage']);
    }

    // The two fields that are neither summed nor merged

    /**
     * `computed_at` on an aggregate is the oldest of its parts, not the newest. It is
     * what the panel's "as of" line shows, and the aggregate is only as fresh as its
     * stalest library. Taking the newest would date a week-old figure to this minute.
     */
    public function testTheAggregateIsDatedByItsStalestLibrary(): void
    {
        $stats = $this->aggregateOf($this->libraryOne(), $this->libraryTwo());

        self::assertSame('2026-08-01T00:00:00+00:00', $stats['computed_at']);
    }

    /** The stalest date wins in either arrival order. */
    public function testTheStalestDateWinsWhicheverOrderTheLibrariesArriveIn(): void
    {
        $stats = $this->aggregateOf($this->libraryTwo(), $this->libraryOne());

        self::assertSame('2026-08-01T00:00:00+00:00', $stats['computed_at']);
    }

    /**
     * Recently-added titles concatenate. Each library's list is already sorted
     * most-recent-first, and the merged list is capped at what the panel shows.
     */
    /**
     * The shelf is the newest titles across every library, so library order plays no part.
     * Library two's titles are interleaved by date with library one's, and the cap keeps
     * the newest of the two together.
     */
    public function testRecentlyAddedTitlesMergeByAddedDateAndAreCapped(): void
    {
        $one = $this->zeroedPayload();
        $two = $this->zeroedPayload();
        $fromOne = [];
        $fromTwo = [];
        for ($i = 0; $i < LibraryStatisticsCalculator::SHELF_N; $i++) {
            $fromOne[] = ['title' => 'one-' . $i, 'added_at' => 1_000_000 - $i * 20];
            $fromTwo[] = ['title' => 'two-' . $i, 'added_at' => 1_000_000 - $i * 20 - 10];
        }
        $one['recently_added_titles'] = $fromOne;
        $two['recently_added_titles'] = $fromTwo;

        $stats = $this->aggregateOf($one, $two);

        $titles = $stats['recently_added_titles'];
        self::assertIsArray($titles);
        self::assertCount(LibraryStatisticsCalculator::SHELF_N, $titles);

        $names = [];
        foreach ($titles as $title) {
            self::assertIsArray($title);
            $names[] = Cast::toString($title['title'] ?? '');
        }

        self::assertSame(['one-0', 'two-0', 'one-1', 'two-1'], array_slice($names, 0, 4));
        $lastPair = intdiv(LibraryStatisticsCalculator::SHELF_N, 2) - 1;
        self::assertSame(['one-' . $lastPair, 'two-' . $lastPair], array_slice($names, -2));
    }

    /** Growth weeks sum slot by slot, and the 30-day window starts at the earliest run's. */
    public function testGrowthWeeksSumAcrossLibraries(): void
    {
        $one = $this->zeroedPayload();
        $two = $this->zeroedPayload();
        $one['growth_weeks'] = ['2026-09-21' => [2, 10, 1000], '2026-09-28' => [1, 4, 400]];
        $two['growth_weeks'] = ['2026-09-14' => [5, 50, 5000], '2026-09-28' => [3, 6, 600]];
        $one['growth_months'] = ['2026-09' => [3, 14, 1400]];
        $two['growth_months'] = ['2026-08' => [1, 1, 100], '2026-09' => [8, 56, 5600]];
        $one['title_count'] = 3;
        $two['total_size_bytes'] = 5700;
        $one['undated_title_count'] = 2;
        $two['undated_file_count'] = 7;
        $one['recently_added_since'] = 1_790_000_100;
        $two['recently_added_since'] = 1_790_000_000;
        $one['backdrop_titles'] = [['id' => 1], ['id' => 2]];
        $two['backdrop_titles'] = [['id' => 3]];

        $stats = $this->aggregateOf($one, $two);

        self::assertSame(
            ['2026-09-14' => [5, 50, 5000], '2026-09-21' => [2, 10, 1000], '2026-09-28' => [4, 10, 1000]],
            $stats['growth_weeks'],
        );
        self::assertSame(['2026-08' => [1, 1, 100], '2026-09' => [11, 70, 7000]], $stats['growth_months']);
        // Each library keeps its own figures and months, for the drawer's per-library lists.
        $libraries = $stats['libraries'];
        self::assertIsArray($libraries);
        self::assertSame([3, 0], array_column($libraries, 'title_count'));
        self::assertSame([0, 5700], array_column($libraries, 'total_size_bytes'));
        self::assertSame([$one['growth_months'], $two['growth_months']], array_column($libraries, 'growth_months'));
        self::assertSame(2, $stats['undated_title_count']);
        self::assertSame(7, $stats['undated_file_count']);
        self::assertSame(1_790_000_000, $stats['recently_added_since']);
        $pool = $stats['backdrop_titles'];
        self::assertIsArray($pool);
        $ids = array_column($pool, 'id');
        sort($ids);
        self::assertSame([1, 2, 3], $ids);
    }

    // Harness

    /**
     * Aggregate these two library payloads through the real service.
     *
     * @param  array<string, mixed> $one
     * @param  array<string, mixed> $two
     * @return array<string, mixed>
     */
    private function aggregateOf(array $one, array $two): array
    {
        $this->seedLibrary(1);
        $this->seedLibrary(2);
        $payloads = [1 => $one, 2 => $two];
        $this->cache->method('load')->willReturnCallback(
            static fn(int $libraryId): array => $payloads[$libraryId],
        );

        $result = $this->service()->getStats(null, false, 3_600);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        /** @var array<string, mixed> $stats */
        $stats = $result->getValue();

        return $stats;
    }

    /**
     * The first library's payload. Every number here is unique across BOTH payloads and
     * across every field, so no accumulation can borrow another's and still be right.
     *
     * @return array<string, mixed>
     */
    private function libraryOne(): array
    {
        return [
            'computed_at'                       => '2026-08-01T00:00:00+00:00',
            'title_count'                       => 11,
            'file_count'                        => 101,
            'folder_count'                      => 13,
            'total_size_bytes'                  => 5_000,
            'largest_file_size_bytes'           => 6_000,
            'recently_added_30d'                => 17,
            'recently_added_title_count_30d'    => 19,
            'enrichable_file_count'             => 83,
            'missing_mediainfo_count'           => 41,
            'missing_media_manager_title_count' => 47,
            'titles_with_subs'                  => 7,
            'media_server_coverage'             => [
                'plex'     => ['kind' => 'media_server', 'total' => 20, 'linked' => 15],
                'jellyfin' => ['kind' => 'media_server', 'total' => 12, 'linked' => 9],
            ],
            'media_manager_coverage' => [
                'radarr' => ['kind' => 'movie', 'total' => 44, 'linked' => 40],
                'sonarr' => ['kind' => 'series', 'total' => 55, 'linked' => 50],
            ],
            'size_distribution'              => [
                ['key' => 'small', 'label' => 'Under 1 GB', 'min' => 0, 'max' => 1_000, 'file_count' => 3, 'total_size_bytes' => 300],
                ['key' => 'large', 'label' => 'Over 1 GB', 'min' => 1_000, 'max' => null, 'file_count' => 2, 'total_size_bytes' => 2_000],
            ],
            'title_stats'                    => $this->emptyTitleStats(),
            'category_stats'                 => [
                'video' => ['count' => 70, 'top10' => ['mkv' => 40, 'avi' => 30]],
            ],
            'track_stats'                    => [
                'video' => ['total' => 100, 'codecs' => [['format' => 'HEVC', 'count' => 5]]],
                'audio' => [
                    'total'            => 150,
                    'languages'        => [['language' => 'English', 'count' => 12]],
                    'codecs'           => [['format' => 'AC-3', 'count' => 6]],
                    'unique_languages' => 3,
                    'unique_codecs'    => 2,
                ],
                'text'  => [
                    'total'            => 60,
                    'languages'        => [['language' => 'English', 'count' => 2]],
                    'codecs'           => [['format' => 'UTF-8', 'count' => 2]],
                    'unique_languages' => 8,
                    'unique_codecs'    => 1,
                ],
            ],
            'recently_added_titles'          => [],
        ];
    }

    /** @return array<string, mixed> */
    private function libraryTwo(): array
    {
        return [
            // Newer than library one, so "oldest wins" has something to choose against.
            'computed_at'                       => '2026-08-20T00:00:00+00:00',
            'title_count'                       => 23,
            'file_count'                        => 307,
            'folder_count'                      => 29,
            'total_size_bytes'                  => 9_000,
            'largest_file_size_bytes'           => 8_000,
            'recently_added_30d'                => 31,
            'recently_added_title_count_30d'    => 37,
            'enrichable_file_count'             => 97,
            'missing_mediainfo_count'           => 43,
            'missing_media_manager_title_count' => 53,
            'titles_with_subs'                  => 10,
            'media_server_coverage'             => [
                'plex' => ['kind' => 'media_server', 'total' => 30, 'linked' => 25],
            ],
            'media_manager_coverage' => [
                'radarr' => ['kind' => 'movie', 'total' => 66, 'linked' => 60],
            ],
            'size_distribution'              => [
                ['key' => 'small', 'label' => 'A LATER LABEL', 'min' => 999, 'max' => 999, 'file_count' => 5, 'total_size_bytes' => 500],
                ['key' => 'huge', 'label' => 'Over 10 GB', 'min' => 10_000, 'max' => null, 'file_count' => 1, 'total_size_bytes' => 9_000],
            ],
            'title_stats'                    => $this->emptyTitleStats(),
            'category_stats'                 => [
                'video' => ['count' => 90, 'top10' => ['mkv' => 80, 'mp4' => 10]],
                'audio' => ['count' => 5, 'top10' => ['flac' => 5]],
            ],
            'track_stats'                    => [
                'video' => ['total' => 200, 'codecs' => [['format' => 'AVC', 'count' => 7]]],
                'audio' => [
                    'total'            => 250,
                    'languages'        => [['language' => 'English', 'count' => 8], ['language' => 'Japanese', 'count' => 4]],
                    'codecs'           => [['format' => 'AC-3', 'count' => 9], ['format' => 'DTS', 'count' => 2]],
                    'unique_languages' => 4,
                    'unique_codecs'    => 6,
                ],
                'text'  => [
                    'total'            => 70,
                    'languages'        => [['language' => 'English', 'count' => 3]],
                    'codecs'           => [['format' => 'UTF-8', 'count' => 3]],
                    'unique_languages' => 9,
                    'unique_codecs'    => 5,
                ],
            ],
            'recently_added_titles'          => [],
        ];
    }

    /** A payload whose every number is zero, for the tests that vary one field at a time. */
    /** @return array<string, mixed> */
    private function zeroedPayload(): array
    {
        return [
            'computed_at'                       => '2026-08-02T00:00:00+00:00',
            'title_count'                       => 0,
            'file_count'                        => 0,
            'folder_count'                      => 0,
            'total_size_bytes'                  => 0,
            'largest_file_size_bytes'           => 0,
            'recently_added_30d'                => 0,
            'recently_added_title_count_30d'    => 0,
            'enrichable_file_count'             => 0,
            'missing_mediainfo_count'           => 0,
            'missing_media_manager_title_count' => 0,
            'titles_with_subs'                  => 0,
            'size_distribution'                 => [],
            'title_stats'                       => $this->emptyTitleStats(),
            'category_stats'                    => [],
            'track_stats'                       => [
                'video' => ['total' => 0],
                'audio' => ['total' => 0, 'unique_languages' => 0, 'unique_codecs' => 0],
                'text'  => ['total' => 0, 'unique_languages' => 0, 'unique_codecs' => 0],
            ],
            'recently_added_titles'          => [],
        ];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function emptyTitleStats(): array
    {
        return [
            'kinds'              => [],
            'statuses'           => [],
            'certifications'     => [],
            'original_languages' => [],
            'release_years'      => [],
            'studios'            => [],
            'genres'             => [],
        ];
    }

    private function service(): LibraryStatisticsService
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $calculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $this->logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );

        return new LibraryStatisticsService($this->logger, $calculator, $this->cache, new \App\Core\Utils\ResultHandler($this->logger));
    }

    /** One library with one title/item/file, so the calculator sees real rows. */
    private function seedLibrary(int $libraryId): void
    {
        $this->exec(sprintf("INSERT INTO libraries (id, name, deleted_at) VALUES (%d, 'Lib %d', NULL)", $libraryId, $libraryId));
        $this->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (%d, 'T %d', '/m/lib%d/t', '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $libraryId,
            $libraryId,
            $libraryId,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (%d, %d, '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $libraryId,
            $libraryId,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES (%d, %d, %d, '/m/lib%d/t/a.mkv', 'a.mkv', 'mkv', 1000, 0, datetime('now', '-1 days'), NULL)",
            $libraryId,
            $libraryId,
            $libraryId,
            $libraryId,
        ));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'seed failed: ' . $sql . ' — ' . $this->db->lastErrorMsg());
    }
}
