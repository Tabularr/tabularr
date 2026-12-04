<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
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
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;

/**
 * Freezes the WHOLE statistics payload. The contract this phase must preserve.
 *
 * Why the whole payload and not a handful of numbers: a split drops, duplicates
 * or reorders things, and that is exactly what a per-field assertion misses. The
 * payload is also persisted verbatim into `runtime.cache_library_statistics` and read back by
 * the panel view, so its shape. Every key, every list order. IS the contract.
 *
 * The clock-derived values differ every run: `computed_at`, the 30-day window's start,
 * each title's added date and the weeks the fixture's relative dates land in. They are
 * normalized to markers or totals after their shape is asserted, and the random backdrop
 * pool is sorted by id.
 *
 * The schema comes from {@see CurrentSchema} rather than hand-rolled DDL, so this
 * fixture cannot drift from the real database shape.
 */
final class LibraryStatisticsPayloadTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private const string COMPUTED_AT_MARKER = '<computed_at>';
    private const string SINCE_MARKER = '<since>';
    private const string ADDED_AT_MARKER = '<added_at>';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($this->db->exec('CREATE TABLE runtime.cache_library_statistics (library_id INTEGER PRIMARY KEY, payload_json TEXT NOT NULL)'));

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The full single-library payload, pinned exactly, with covers AVAILABLE.
     */
    public function testFullPayloadForOneLibrary(): void
    {
        $stats = $this->normalize($this->computeFor(1));
        // A media server type beyond the three holds no row of the fixture, and a media
        // manager type beyond the three counts its library kind as the shipped one of that
        // kind does, because coverage is per kind.
        $shippedServers = [
            'plex'     => ['total' => 2, 'linked' => 2],
            'jellyfin' => ['total' => 2, 'linked' => 0],
            'emby'     => ['total' => 2, 'linked' => 0],
        ];
        $mediaServerCoverage = [];
        foreach (MediaServerService::cases() as $service) {
            $mediaServerCoverage[$service->value] = $shippedServers[$service->value] ?? ['total' => 2, 'linked' => 0];
        }
        $shippedManagers = [
            'radarr' => ['kind' => 'movie', 'total' => 1, 'linked' => 1],
            'sonarr' => ['kind' => 'series', 'total' => 1, 'linked' => 0],
        ];
        $mediaManagerCoverage = [];
        foreach (ConnectionRole::MediaManager->types() as $type) {
            $kind = ConnectionTypes::find($type)?->libraryKind?->titleKind();
            $sameKind = array_values(array_filter($shippedManagers, static fn(array $entry): bool => $entry['kind'] === $kind));
            $entry = $shippedManagers[$type] ?? $sameKind[0] ?? null;
            if ($entry !== null) {
                $mediaManagerCoverage[$type] = $entry;
            }
        }

        $alphaOne = [
            'id'               => 1,
            'title'            => 'Alpha One',
            'title_path'       => '/m/alpha/one',
            'kind'             => 'movie',
            'added_at'         => self::ADDED_AT_MARKER,
            'media_manager_remote_id' => 100,
            'has_poster'       => true,
            'has_banner'       => true,
            'has_fanart'       => true,
        ];
        $alphaTwo = [
            'id'               => 2,
            'title'            => 'Alpha Two',
            'title_path'       => '/m/alpha/two',
            'kind'             => 'series',
            'added_at'         => self::ADDED_AT_MARKER,
            'media_manager_remote_id' => null,
            'has_poster'       => true,
            'has_banner'       => true,
            'has_fanart'       => true,
        ];

        self::assertSame(
            [
                'computed_at'                 => self::COMPUTED_AT_MARKER,
                'title_count'                 => 2,
                'file_count'                  => 4,
                'folder_count'                => 2,
                'total_size_bytes'            => 1111,
                'average_file_size_bytes'     => 278,
                'largest_file_size_bytes'     => 1000,
                'size_distribution'           => [
                    ['key' => 'under_100_mb', 'label' => '< 100 MB', 'min' => 0, 'max' => 104857600, 'file_count' => 4, 'total_size_bytes' => 1111],
                    ['key' => '100_500_mb', 'label' => '100 - 500 MB', 'min' => 104857600, 'max' => 524288000, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '500_mb_1_gb', 'label' => '500 MB - 1 GB', 'min' => 524288000, 'max' => 1073741824, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '1_5_gb', 'label' => '1 - 5 GB', 'min' => 1073741824, 'max' => 5368709120, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '5_10_gb', 'label' => '5 - 10 GB', 'min' => 5368709120, 'max' => 10737418240, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '10_15_gb', 'label' => '10 - 15 GB', 'min' => 10737418240, 'max' => 16106127360, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '15_20_gb', 'label' => '15 - 20 GB', 'min' => 16106127360, 'max' => 21474836480, 'file_count' => 0, 'total_size_bytes' => 0],
                    ['key' => '20_gb_plus', 'label' => '20 GB+', 'min' => 21474836480, 'max' => null, 'file_count' => 0, 'total_size_bytes' => 0],
                ],
                'title_stats'                 => [
                    'kinds' => [
                        ['label' => 'Movie', 'value' => 'movie', 'count' => 1],
                        ['label' => 'Series', 'value' => 'series', 'count' => 1],
                    ],
                    'statuses' => [
                        ['label' => 'Continuing', 'value' => 'continuing', 'count' => 1],
                        ['label' => 'Released', 'value' => 'released', 'count' => 1],
                    ],
                    'certifications' => [
                        ['label' => 'PG-13', 'value' => 'PG-13', 'count' => 1],
                        ['label' => 'TV-14', 'value' => 'TV-14', 'count' => 1],
                    ],
                    'original_languages' => [
                        ['label' => 'English', 'value' => 'en', 'count' => 1],
                        ['label' => 'Japanese', 'value' => 'ja', 'count' => 1],
                    ],
                    'release_years' => [
                        ['label' => '2024', 'value' => '2024', 'count' => 1],
                        ['label' => '2025', 'value' => '2025', 'count' => 1],
                    ],
                    'studios' => [
                        ['label' => 'Studio A', 'value' => 'Studio A', 'count' => 1],
                        ['label' => 'Studio B', 'value' => 'Studio B', 'count' => 1],
                    ],
                    'genres' => [
                        ['label' => 'Drama', 'value' => 'Drama', 'count' => 2],
                        ['label' => 'Action', 'value' => 'Action', 'count' => 1],
                        ['label' => 'Comedy', 'value' => 'Comedy', 'count' => 1],
                    ],
                ],
                'category_stats'              => [
                    // mkv precedes mp4 on a COUNT TIE: queryAllExtensionCounts now orders by
                    // `cnt DESC, ext ASC`, so tie order is deterministic rather than whatever
                    // the query plan happened to emit.
                    'video'    => ['count' => 2, 'top10' => ['mkv' => 1, 'mp4' => 1]],
                    'audio'    => ['count' => 0, 'top10' => []],
                    'image'    => ['count' => 1, 'top10' => ['jpg' => 1]],
                    'subtitle' => ['count' => 1, 'top10' => ['srt' => 1]],
                ],
                'track_stats'                 => [
                    'video' => [
                        'total'                 => 2,
                        'codecs'                => [
                            ['format' => 'AVC', 'count' => 1],
                            ['format' => 'HEVC', 'count' => 1],
                        ],
                        'format_profiles'       => [
                            ['label' => 'High', 'count' => 1],
                            ['label' => 'Main 10', 'count' => 1],
                        ],
                        'format_levels'         => [
                            ['label' => '4', 'count' => 1],
                            ['label' => '5.1', 'count' => 1],
                        ],
                        // `label` is whatever SQLite hands back for the column, NOT a string:
                        // REAL/NUMERIC columns yield float|int here even though every
                        // queryColumnBreakdown() docblock declares `label: string`. Confirmed
                        // against the production blob, which stores mixed types in one list
                        // (23.976 as float beside 25 as int). Pinned as-is. Correcting the
                        // type would rewrite the persisted payload, which this phase must not do.
                        'display_aspect_ratios' => [['label' => 1.778, 'count' => 2]],
                        'frame_rates'           => [
                            ['label' => 23.976, 'count' => 1],
                            ['label' => 25.0, 'count' => 1],
                        ],
                        'colour_primaries'      => [
                            ['label' => 'BT.2020', 'count' => 1],
                            ['label' => 'BT.709', 'count' => 1],
                        ],
                        'resolutions'           => [
                            ['label' => '1080p', 'count' => 1],
                            ['label' => '4K', 'count' => 1],
                        ],
                    ],
                    'audio' => [
                        'total'              => 2,
                        // `language` is the friendly display name; `language_code` is the raw
                        // language_normalized value the panel actually filters on ('und' for
                        // the NULL bucket). Added on master alongside the clickable
                        // library-panel tooltips. The display name is not the filter's
                        // currency, and reverse-mapping it in the view would be lossy.
                        'languages'          => [
                            ['language' => 'English', 'language_code' => 'en', 'count' => 1],
                            ['language' => 'Japanese', 'language_code' => 'ja', 'count' => 1],
                        ],
                        'codecs'             => [
                            ['format' => 'AAC', 'count' => 1],
                            ['format' => 'AC-3', 'count' => 1],
                        ],
                        'unique_languages'   => 2,
                        'unique_codecs'      => 2,
                        'format_commercials' => [
                            ['label' => 'Dolby Digital', 'count' => 1],
                        ],
                        'channels'           => [
                            ['label' => 2, 'count' => 1],
                            ['label' => 6, 'count' => 1],
                        ],
                        'channel_layouts'    => [
                            ['label' => 'L R', 'count' => 1],
                            ['label' => 'L R C LFE Ls Rs', 'count' => 1],
                        ],
                        'bit_rate_modes'     => [['label' => 'CBR', 'count' => 2]],
                        'bit_depths'         => [['label' => 24, 'count' => 1]],
                        'sampling_rates'     => [['label' => 48000, 'count' => 2]],
                        'service_kinds'      => [['label' => 'Default', 'value' => '__default__', 'count' => 1]],
                    ],
                    'text'  => [
                        'total'            => 2,
                        'languages'        => [
                            ['language' => 'English', 'language_code' => 'en', 'count' => 1],
                            ['language' => 'Spanish', 'language_code' => 'es', 'count' => 1],
                        ],
                        'codecs'           => [['format' => 'UTF-8', 'count' => 2]],
                        'unique_languages' => 2,
                        'unique_codecs'    => 1,
                        'service_kinds'    => [
                            ['label' => 'Default', 'value' => '__default__', 'count' => 1],
                            ['label' => 'Forced', 'value' => '__forced__', 'count' => 1],
                        ],
                    ],
                ],
                'subtitle_coverage_pct'       => 100,
                'titles_with_subs'            => 2,
                'recently_added_30d'          => 4,
                'recently_added_title_count_30d' => 2,
                'recently_added_since'        => self::SINCE_MARKER,
                'growth_weeks'                => ['titles' => 2, 'files' => 4, 'bytes' => 1111],
                'growth_months'               => ['titles' => 2, 'files' => 4, 'bytes' => 1111],
                'undated_title_count'         => 0,
                'undated_file_count'          => 0,
                'enrichable_file_count'       => 4,
                'missing_mediainfo_count'     => 2,
                'missing_media_manager_title_count' => 1,
                // Per-service coverage. Every MediaServerService case gets an entry even
                // at zero. A server with no rows is a fact the panel wants, and the
                // filtering to "servers that hold something" happens in the view. Servarr
                // is keyed by *arr and scoped to the kind that *arr owns, so lidarr is
                // absent here: the fixture library has no album titles.
                'media_server_coverage'       => $mediaServerCoverage,
                'media_manager_coverage' => $mediaManagerCoverage,
                'recently_added_titles'       => [$alphaTwo, $alphaOne],
                'backdrop_titles'             => [$alphaOne, $alphaTwo],
            ],
            $stats,
        );
    }

    /** Persisted payload v10 keeps the historical keys and stores at most STORE_N rows. */
    public function testPersistedPayloadVersionAndStoredListCaps(): void
    {
        $this->createService()->computeAndSave(1);

        $json = $this->db->querySingle('SELECT payload_json FROM runtime.cache_library_statistics WHERE library_id = 1');
        self::assertIsString($json);
        $payload = json_decode($json, true);
        self::assertIsArray($payload);
        self::assertSame(10, $payload['_payload_version'] ?? null);

        $titleStats = $this->arrayAt($payload, 'title_stats');
        foreach (['kinds', 'statuses', 'certifications', 'original_languages', 'release_years', 'studios', 'genres'] as $key) {
            self::assertLessThanOrEqual(LibraryStatisticsCalculator::STORE_N, count($this->arrayAt($titleStats, $key)));
        }

        $trackStats = $this->arrayAt($payload, 'track_stats');
        $listKeys = [
            'video' => ['codecs', 'format_profiles', 'format_levels', 'display_aspect_ratios', 'frame_rates', 'colour_primaries', 'resolutions'],
            'audio' => ['languages', 'codecs', 'format_commercials', 'channels', 'channel_layouts', 'bit_rate_modes', 'bit_depths', 'sampling_rates', 'service_kinds'],
            'text' => ['languages', 'codecs', 'service_kinds'],
        ];
        foreach ($listKeys as $kind => $keys) {
            $kindStats = $this->arrayAt($trackStats, $kind);
            foreach ($keys as $key) {
                self::assertLessThanOrEqual(LibraryStatisticsCalculator::STORE_N, count($this->arrayAt($kindStats, $key)));
            }
        }

        foreach ($this->arrayAt($payload, 'category_stats') as $category) {
            self::assertIsArray($category);
            self::assertArrayHasKey('top10', $category);
            self::assertIsArray($category['top10']);
            self::assertLessThanOrEqual(LibraryStatisticsCalculator::STORE_N, count($category['top10']));
        }
    }

    /** The payload records which images a title may have rather than any URL or upstream coordinate. */
    public function testRecentTitlesRecordWhichImagesTheyMayHave(): void
    {
        $stats = $this->computeFor(1);

        // Alpha One (id 1) is the title with a servarr link and a connection.
        $title = $this->arrayAt($this->arrayAt($stats, 'recently_added_titles'), 1);
        self::assertTrue($title['has_poster']);
        self::assertTrue($title['has_banner']);
        self::assertTrue($title['has_fanart']);
        self::assertArrayNotHasKey('poster', $title);
    }

    /** Plex-only titles may have the same images as Servarr-linked titles. */
    public function testRecentTitlesWithoutServarrStillRecordTheirImages(): void
    {
        $stats = $this->computeFor(1);

        $title = $this->arrayAt($this->arrayAt($stats, 'recently_added_titles'), 0);
        self::assertNull($title['media_manager_remote_id']);
        self::assertTrue($title['has_poster']);
        self::assertTrue($title['has_banner']);
        self::assertTrue($title['has_fanart']);
    }

    /** Canonical artwork routing does not depend on a library-path connection. */
    public function testTitleWithoutAServarrConnectionStillRecordsItsPoster(): void
    {
        $stats = $this->computeFor(2);

        $title = $this->arrayAt($this->arrayAt($stats, 'recently_added_titles'), 0);
        self::assertSame('Beta One', $title['title']);
        self::assertSame(300, $title['media_manager_remote_id']);
        self::assertTrue($title['has_poster']);
    }

    /**
     * The "all libraries" path aggregates per-library caches rather than querying
     * live, and must sum the additive fields and merge the breakdown lists.
     */
    public function testAggregatedPayloadAcrossAllLibraries(): void
    {
        $service = $this->createService();

        // Warm every per-library cache, then aggregate. Library 10 is the music
        // library; it is included so the rollup also exercises the music bucket set.
        $service->computeAndSave(1);
        $service->computeAndSave(2);
        $service->computeAndSave(10);

        $result = $service->getStats(null, false, 3600);
        self::assertTrue($result->isSuccess());
        $stats = $this->normalize($result->getValue());

        // Libraries 1 + 2 + 10: 3 + 2 music titles, 6 + 6 music files.
        $musicFilesTotal = 500_000 + 3_000_000 + 7_000_000 + 30_000_000 + 70_000_000 + 150_000_000;
        self::assertSame(5, $stats['title_count']);
        self::assertSame(12, $stats['file_count']);
        self::assertSame(1111 + 2000 + $musicFilesTotal, $stats['total_size_bytes']);
        self::assertSame(3, $stats['titles_with_subs']);

        // Merged, re-sorted, capped: AVC appears in both libraries and must accumulate.
        $video = $this->arrayAt($this->arrayAt($stats, 'track_stats'), 'video');
        self::assertSame(
            [
                ['format' => 'AVC', 'count' => 2],
                ['format' => 'HEVC', 'count' => 1],
            ],
            $video['codecs'],
        );

        // Merged category counts across libraries. (Library 10's.flac files are
        // audio-panel category, not video, so the video counts are unchanged.)
        $categoryVideo = $this->arrayAt($this->arrayAt($stats, 'category_stats'), 'video');
        self::assertSame(3, $categoryVideo['count']);
        self::assertSame(['mkv' => 2, 'mp4' => 1], $categoryVideo['top10']);

        // Titles from all libraries, newest first by added date, but only the ones a
        // source can draw. That needs a media manager or a media server identity, so
        // Music Two (deliberately given no satellite row) is absent and the count is
        // four rather than the five titles the libraries hold.
        $recentTitleNames = array_column($this->arrayAt($stats, 'recently_added_titles'), 'title');
        self::assertSame(['Alpha Two', 'Music One', 'Beta One', 'Alpha One'], $recentTitleNames);

        // Growth sums week by week across libraries. Library 2's second file is 400 days
        // old, so it is in a week but outside the 30 days, and Music Two has no source to
        // date it, so it is undated rather than in a week.
        self::assertSame(['titles' => 4, 'files' => 12, 'bytes' => 1111 + 2000 + $musicFilesTotal], $stats['growth_weeks']);
        self::assertSame(1, $stats['undated_title_count']);
        self::assertSame(4 + 1 + 6, $stats['recently_added_30d']);
        self::assertSame(2 + 1 + 1, $stats['recently_added_title_count_30d']);
        self::assertCount(4, $this->arrayAt($stats, 'backdrop_titles'));
    }

    /**
     * A music library (any path with media_type='music') gets a finer sub-100 MB
     * size breakdown, because a music track is only a few MB and the single
     * "< 100 MB" bucket would swallow the whole library. Non-music libraries keep
     * the coarse bucket set, so library 1 here still shows "< 100 MB".
     */
    public function testMusicLibraryUsesFineSub100MbSizeBuckets(): void
    {
        $music = $this->normalize($this->computeFor(10));
        $musicBuckets = $this->arrayAt($music, 'size_distribution');

        // The fine-grained bucket keys/labels/byte boundaries, pinned exactly.
        self::assertSame(
            [
                ['key' => 'under_1_mb', 'label' => '< 1 MB', 'min' => 0, 'max' => 1_048_576, 'file_count' => 1, 'total_size_bytes' => 500_000],
                ['key' => '1_5_mb', 'label' => '1 - 5 MB', 'min' => 1_048_576, 'max' => 5_242_880, 'file_count' => 1, 'total_size_bytes' => 3_000_000],
                ['key' => '5_10_mb', 'label' => '5 - 10 MB', 'min' => 5_242_880, 'max' => 10_485_760, 'file_count' => 1, 'total_size_bytes' => 7_000_000],
                ['key' => '10_50_mb', 'label' => '10 - 50 MB', 'min' => 10_485_760, 'max' => 52_428_800, 'file_count' => 1, 'total_size_bytes' => 30_000_000],
                ['key' => '50_100_mb', 'label' => '50 - 100 MB', 'min' => 52_428_800, 'max' => 104_857_600, 'file_count' => 1, 'total_size_bytes' => 70_000_000],
                ['key' => '100_500_mb', 'label' => '100 - 500 MB', 'min' => 104_857_600, 'max' => 524_288_000, 'file_count' => 1, 'total_size_bytes' => 150_000_000],
                ['key' => '500_mb_1_gb', 'label' => '500 MB - 1 GB', 'min' => 524_288_000, 'max' => 1_073_741_824, 'file_count' => 0, 'total_size_bytes' => 0],
                ['key' => '1_5_gb', 'label' => '1 - 5 GB', 'min' => 1_073_741_824, 'max' => 5_368_709_120, 'file_count' => 0, 'total_size_bytes' => 0],
                ['key' => '5_10_gb', 'label' => '5 - 10 GB', 'min' => 5_368_709_120, 'max' => 10_737_418_240, 'file_count' => 0, 'total_size_bytes' => 0],
                ['key' => '10_gb_plus', 'label' => '10 GB+', 'min' => 10_737_418_240, 'max' => null, 'file_count' => 0, 'total_size_bytes' => 0],
            ],
            $musicBuckets,
        );

        // Non-music libraries are unchanged: library 1 still has the single "< 100 MB" bucket.
        $movie = $this->normalize($this->computeFor(1));
        $movieKeys = array_column($this->arrayAt($movie, 'size_distribution'), 'key');
        self::assertContains('under_100_mb', $movieKeys);
        self::assertNotContains('under_1_mb', $movieKeys);
    }

    // Helpers

    /**
     * Descends one level into the payload, asserting the level exists and is an
     * array. The payload is `array<mixed>` by contract, so every nested container
     * is `mixed`; narrowing here keeps the assertions honest instead of widening
     * the production return type to suit the test.
     *
     * @param array<mixed> $haystack
     * @return array<mixed>
     */
    private function arrayAt(array $haystack, string|int $key): array
    {
        self::assertArrayHasKey($key, $haystack);
        $value = $haystack[$key];
        self::assertIsArray($value);

        return $value;
    }

    /** @return array<string, mixed> */
    private function computeFor(int $libraryId): array
    {
        $result = $this->createService()->getStats($libraryId, false, 3600);
        self::assertTrue($result->isSuccess(), 'getStats must succeed');

        /** @var array<string, mixed> $value */
        $value = $result->getValue();

        return $value;
    }

    /**
     * Builds the real calculator/cache/service collaboration so this test pins the
     * payload produced by the production wiring.
     */
    private function createService(): LibraryStatisticsService
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        $calculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );

        return new LibraryStatisticsService(
            $logger,
            $calculator,
            new LibraryStatisticsCache($mainDatabase, $logger, new SqliteRunnerFactory()),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    /**
     * Replaces the clock-derived computed_at with a stable marker after asserting
     * it is a plausible ISO-8601 instant, so the payload can be pinned exactly.
     *
     * @param array<mixed> $stats
     * @return array<mixed>
     */
    private function normalize(array $stats): array
    {
        self::assertArrayHasKey('computed_at', $stats);
        self::assertIsString($stats['computed_at']);
        self::assertNotFalse(
            strtotime($stats['computed_at']),
            'computed_at must be a parseable instant',
        );
        $stats['computed_at'] = self::COMPUTED_AT_MARKER;

        self::assertIsInt($stats['recently_added_since'] ?? null);
        self::assertGreaterThan(time() - 31 * 86400, $stats['recently_added_since']);
        $stats['recently_added_since'] = self::SINCE_MARKER;

        foreach (['growth_weeks' => '/^\d{4}-\d{2}-\d{2}$/', 'growth_months' => '/^\d{4}-\d{2}$/'] as $growthKey => $keyPattern) {
            $totals = ['titles' => 0, 'files' => 0, 'bytes' => 0];
            foreach ($this->arrayAt($stats, $growthKey) as $period => $counts) {
                self::assertMatchesRegularExpression($keyPattern, (string) $period);
                if ($growthKey === 'growth_weeks') {
                    self::assertSame('1', date('N', (int) strtotime($period . ' UTC')), 'A week starts on a Monday.');
                }
                self::assertIsArray($counts);
                $totals['titles'] += Cast::toInt($counts[0] ?? 0);
                $totals['files'] += Cast::toInt($counts[1] ?? 0);
                $totals['bytes'] += Cast::toInt($counts[2] ?? 0);
            }
            $stats[$growthKey] = $totals;
        }

        foreach (['recently_added_titles', 'backdrop_titles'] as $listKey) {
            $titles = $this->arrayAt($stats, $listKey);
            foreach ($titles as $index => $title) {
                self::assertIsArray($title);
                self::assertIsInt($title['added_at']);
                $title['added_at'] = self::ADDED_AT_MARKER;
                $titles[$index] = $title;
            }
            $stats[$listKey] = $titles;
        }
        $backdrops = $this->arrayAt($stats, 'backdrop_titles');
        usort($backdrops, static fn(mixed $a, mixed $b): int => ((array) $a)['id'] <=> ((array) $b)['id']);
        $stats['backdrop_titles'] = $backdrops;

        return $stats;
    }

    private function seed(): void
    {
        // Two live libraries plus one deleted (which must never appear anywhere).
        $this->exec("INSERT INTO libraries (id, name, deleted_at) VALUES (1, 'Alpha', NULL)");
        $this->exec("INSERT INTO libraries (id, name, deleted_at) VALUES (2, 'Beta', NULL)");
        $this->exec("INSERT INTO libraries (id, name, deleted_at) VALUES (3, 'Deleted', CURRENT_TIMESTAMP)");

        // Library 1 carries a Servarr connection; library 2 deliberately does not.
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_manager_connection_id, deleted_at) VALUES (1, 1, '/m/alpha', 7, NULL)");
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_manager_connection_id, deleted_at) VALUES (2, 2, '/m/beta', NULL, NULL)");

        $this->seedTitle(1, 'Alpha One', '/m/alpha/one');
        $this->seedTitle(2, 'Alpha Two', '/m/alpha/two');
        $this->seedTitle(3, 'Beta One', '/m/beta/one');

        $this->exec("INSERT INTO connections (id, config_key, name, type, web_url) VALUES (8, 'plex-test', 'Plex', 'plex', 'http://plex.test:32400'), (7, 'radarr-test', 'Radarr', 'radarr', ''), (9, 'sonarr-test', 'Sonarr', 'sonarr', '')");
        // Every source date is seeded RELATIVE to now, never as a fixed date. The 30-day
        // counts compare against a window ending now, so fixed dates would pass today and
        // silently start failing 30 days from now. Alpha One's earliest date is Radarr's.
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, remote_added_at, created_at, updated_at) VALUES (1, 8, 'plex', 1, 'movie', 101, datetime('now', '-2 days'), '2026-07-01 00:00:00', '2026-07-01 00:00:00')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, remote_added_at, created_at, updated_at) VALUES (2, 8, 'plex', 1, 'movie', 102, datetime('now', '-1 days'), '2026-07-01 00:00:00', '2026-07-01 00:00:00')");

        // Alpha One is servarr-linked; Alpha Two is not (missing_media_manager_title_count = 1).
        // Beta One is linked but its library path has no connection.
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES (1, 1, 7, 'radarr', 100, datetime('now', '-6 days'), '2026-07-01 00:00:00', '2026-07-01 00:00:00')");
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES (2, 3, 9, 'sonarr', 300, datetime('now', '-5 days'), '2026-07-01 00:00:00', '2026-07-01 00:00:00')");

        // Library 1. Two folders, four files across three panel categories. No media
        // server holds a file here, so each is dated by its modification time, which is
        // seeded relative to now for the reason above.
        $this->seedFile(1, 1, 1, '/m/alpha/one/a.mkv', 'a.mkv', 'mkv', 1000, '-2 days');
        $this->seedFile(2, 1, 1, '/m/alpha/one/a.eng.srt', 'a.eng.srt', 'srt', 10, '-3 days');
        $this->seedFile(3, 1, 1, '/m/alpha/one/cover.jpg', 'cover.jpg', 'jpg', 1, '-4 days');
        $this->seedFile(4, 2, 1, '/m/alpha/two/b.mp4', 'b.mp4', 'mp4', 100, '-1 days');

        // Library 2. One folder, two files.
        $this->seedFile(5, 3, 2, '/m/beta/one/c.mkv', 'c.mkv', 'mkv', 2000, '-5 days');
        // Deliberately outside the 30-day window, so a broken window bound shows up.
        $this->seedFile(6, 3, 2, '/m/beta/one/c.eng.srt', 'c.eng.srt', 'srt', 0, '-400 days');

        // Library 10. A MUSIC library. Its paths carry media_type='music', so the
        // size distribution must use the finer sub-100 MB breakdown. Files are sized
        // to land one per fine bucket (and one above 100 MB) to pin the bucket keys,
        // labels and byte boundaries exactly. Sizes are in bytes; MiB = 1_048_576.
        $this->exec("INSERT INTO libraries (id, name, deleted_at) VALUES (10, 'Music', NULL)");
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_manager_connection_id, deleted_at, media_type) VALUES (10, 10, '/m/music', NULL, NULL, 'music')");
        $this->seedTitle(10, 'Music One', '/m/music/one');
        $this->seedTitle(11, 'Music Two', '/m/music/two');
        // Music One carries a Plex identity, Music Two deliberately carries none.
        // the pair pins queryRecentTitles()'s requirement that a title have somewhere
        // to route artwork from. Real music titles do get a Plex/Lidarr row.
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, remote_added_at, created_at, updated_at) VALUES (10, 8, 'plex', 2, 'artist', 201, datetime('now', '-1 days', '-1 hours'), '2026-07-01 00:00:00', '2026-07-01 00:00:00')");
        $this->seedFile(20, 10, 10, '/m/music/one/track.flac', 'track.flac', 'flac', 500_000, '-1 days');              // < 1 MB
        $this->seedFile(21, 10, 10, '/m/music/one/track2.flac', 'track2.flac', 'flac', 3_000_000, '-1 days');           // 1 - 5 MB
        $this->seedFile(22, 10, 10, '/m/music/one/track3.flac', 'track3.flac', 'flac', 7_000_000, '-1 days');           // 5 - 10 MB
        $this->seedFile(23, 11, 10, '/m/music/two/track4.flac', 'track4.flac', 'flac', 30_000_000, '-1 days');          // 10 - 50 MB
        $this->seedFile(24, 11, 10, '/m/music/two/track5.flac', 'track5.flac', 'flac', 70_000_000, '-1 days');          // 50 - 100 MB
        $this->seedFile(25, 11, 10, '/m/music/two/track6.flac', 'track6.flac', 'flac', 150_000_000, '-1 days');         // 100 - 500 MB

        // mediainfo_general_tracks exists only for the two video files in library 1's title 1
        // and library 2. Leaving two library-1 files "missing mediainfo".
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (1, 0, 1000)");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (4, 0, 100)");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (5, 0, 2000)");

        // Video tracks: distinct codecs, profiles, levels, frame rates, primaries, resolutions.
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format, format_profile, format_level, display_aspect_ratio, frame_rate, colour_primaries, width, height) VALUES (1, 'AVC', 'High', '4', '1.778', '23.976', 'BT.709', 1920, 1080)");
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format, format_profile, format_level, display_aspect_ratio, frame_rate, colour_primaries, width, height) VALUES (4, 'HEVC', 'Main 10', '5.1', '1.778', '25.000', 'BT.2020', 3840, 2160)");
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format, format_profile, format_level, display_aspect_ratio, frame_rate, colour_primaries, width, height) VALUES (5, 'AVC', 'High', '4', '1.778', '23.976', 'BT.709', 1920, 1080)");

        // Audio tracks: language + codec breakdowns, plus the audio-only data sets.
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format, language_normalized, format_commercial_if_any, channels, channel_layout, bit_rate_mode, bit_depth, sampling_rate, service_kind, \"default\", forced) VALUES (1, 'AC-3', 'en', 'Dolby Digital', '6', 'L R C LFE Ls Rs', 'CBR', '24', '48000', NULL, 1, NULL)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format, language_normalized, format_commercial_if_any, channels, channel_layout, bit_rate_mode, bit_depth, sampling_rate, service_kind, \"default\", forced) VALUES (4, 'AAC', 'ja', NULL, '2', 'L R', 'CBR', NULL, '48000', NULL, 0, NULL)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format, language_normalized, bit_rate_mode, sampling_rate, \"default\", forced) VALUES (5, 'AC-3', 'en', 'CBR', '48000', 1, NULL)");

        // Text tracks: one default, one forced. Both surface in service_kinds.
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, format, language_normalized, service_kind, \"default\", forced) VALUES (1, 'UTF-8', 'en', NULL, 1, NULL)");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, format, language_normalized, service_kind, \"default\", forced) VALUES (4, 'UTF-8', 'es', NULL, NULL, 1)");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, format, language_normalized, service_kind, \"default\", forced) VALUES (5, 'UTF-8', 'en', NULL, 1, NULL)");
    }

    private function seedTitle(int $id, string $title, string $titlePath): void
    {
        $metadata = match ($id) {
            1 => ['movie', 'released', 'PG-13', 'en', 2024, 'Studio A', '["Drama","Action"]'],
            2 => ['series', 'continuing', 'TV-14', 'ja', 2025, 'Studio B', '["Drama","Comedy"]'],
            default => ['movie', 'released', 'R', 'en', 2023, 'Studio A', '["Action"]'],
        };
        [$kind, $status, $certification, $language, $year, $studio, $genres] = $metadata;
        $this->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at)
             VALUES (%d, '%s', '%s', '%s', %d, '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $id,
            $title,
            $titlePath,
            $kind,
            $year,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_title_details (media_title_id, status, certification, original_language, studio, genres_json)
             VALUES (%d, '%s', '%s', '%s', '%s', '%s')",
            $id,
            $status,
            $certification,
            $language,
            $studio,
            $genres,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (%d, %d, '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $id,
            $id,
        ));
    }

    /**
     * The file's modification time is its added date, since no media server holds it. Its
     * created_at is the day the database was rebuilt, which dates nothing.
     *
     * @param string $mtimeOffset SQLite modifier relative to now, e.g. '-2 days'.
     */
    private function seedFile(
        int    $id,
        int    $mediaItemId,
        int    $libraryId,
        string $path,
        string $filename,
        string $extension,
        int    $size,
        string $mtimeOffset,
    ): void {
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES (%d, %d, %d, '%s', '%s', '%s', %d, CAST(strftime('%%s', 'now', '%s') AS INTEGER), '2026-08-13 00:00:00', NULL)",
            $id,
            $mediaItemId,
            $libraryId,
            $path,
            $filename,
            $extension,
            $size,
            $mtimeOffset,
        ));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'seed failed: ' . $sql . ' — ' . $this->db->lastErrorMsg());
    }
}
