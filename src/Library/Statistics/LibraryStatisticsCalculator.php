<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Config\Model\LibraryKind;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Exclusions\EnrichmentScopePredicate;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\VideoResolution;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\FieldValueNames;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Every aggregation query behind the library statistics payload: core counts,
 * per-category extension breakdowns, track-level video/audio/text breakdowns, the weekly
 * growth buckets, the shelf of recently added titles and the pool of backdrop titles.
 *
 * This is the computation half of the statistics domain. It knows nothing about caching
 * or staleness, and it runs the queries and returns a payload every time it is asked.
 * {@see \App\Library\Statistics\LibraryStatisticsCache} decides when that is worth
 * doing, and {@see \App\Library\Statistics\LibraryStatisticsService} orchestrates
 * the two.
 *
 * It holds the statistics queries over the library. The cache holds a statement runner over
 * the same connection, which reads and writes only the stored payloads.
 *
 * Computation is expensive: a full-library sweep, plus a live Servarr probe per cover for
 * the recent titles. That is why a caller reaches it through the cache rather than
 * directly.
 */
final class LibraryStatisticsCalculator
{
    /**
     * How many entries any breakdown list keeps. It is public because the aggregator in
     * LibraryStatisticsService re-caps merged lists and agrees with the cap applied here.
     * The two are halves of one payload contract.
     */
    public const int TOP_N = 10;

    /**
     * How many entries a breakdown list holds in the stored payload.
     * {@see TOP_N} is how many the panel displays; deliberate live breakdowns use
     * {@see SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS} instead.
     * Storing more than we display makes the "All Libraries" merge exact: a
     * value ranked eleventh in each library can still rank in the global top ten.
     * One hundred was chosen from measured cardinalities on 2026-08-02: 22 of
     * 26 dimensions fit completely while the payload remains below roughly
     * 80 KB per library. Uncapped storage is not viable because title studios
     * alone measured 18,000 groups and about 1.3 MB of JSON.
     */
    public const int STORE_N = 100;

    /**
     * How many recently added titles the library band's shelf can show: a row across a 4K
     * screen at its narrowest poster, 50 px and its gap, with the rest a scroll away on a
     * narrower one.
     */
    public const int SHELF_N = 60;

    /** How many titles with artwork the band picks its backdrop from, one per visit. */
    public const int BACKDROP_POOL_N = 24;

    /**
     * How many titles a library keeps as candidates for the backdrop pool. The web tier keeps the
     * candidates that have a wide image, see \App\Web\Services\TitleArtworkUrls, and draws the
     * pool from them, so twice the pool leaves room for titles with only a poster.
     */
    public const int BACKDROP_CANDIDATES_N = self::BACKDROP_POOL_N * 2;

    /**
     * Leaves a film's extras and their side files out of the track breakdowns, so a library's
     * resolutions and languages count its films rather than their trailers. SQLite reads the few extras once
     * into a list, and the video sweep of a large library took 640 ms with it and
     * 600 ms without.
     */
    private const string FEATURES_ONLY = 'COALESCE(mf.media_item_id, 0) NOT IN (SELECT mi_x.id FROM media_items mi_x WHERE mi_x.media_title_extra_id IS NOT NULL) AND ';

    private const int MEBIBYTE = 1_048_576;
    private const int GIBIBYTE = 1_073_741_824;

    /**
     * One `media_titles` column per `title_stats` list key, for every breakdown that is a
     * plain column. genres is a JSON array and is tallied separately. One map means the
     * consolidated sweep in {@see queryTitleAggregates()} selects the columns it folds out,
     * and a new dimension is one entry rather than one more query.
     *
     * @var array<string, string>
     */
    private const array TITLE_BREAKDOWN_COLUMNS = [
        'kinds'              => 'kind',
        'statuses'           => 'status',
        'certifications'     => 'certification',
        'original_languages' => 'original_language',
        'release_years'      => 'release_year',
        'studios'            => 'studio',
    ];

    /** The tuple column that marks a cover image stored as a video track, 1 for a cover. */
    private const string COVER_IMAGE_TUPLE_COLUMN = 'cover_image';

    /**
     * The `mediainfo_*` columns one grouped sweep of each track table must carry so
     * every breakdown in the payload can be folded out of it in PHP.
     * {@see queryTrackTuples()} explains why this beats a query per dimension.
     *
     * @var array<string, list<string>>
     */
    private const array TRACK_TUPLE_COLUMNS = [
        'mediainfo_video_tracks' => ['format', 'format_profile', 'format_level', 'display_aspect_ratio', 'frame_rate', 'colour_primaries', 'width', 'height'],
        'mediainfo_audio_tracks' => ['format', 'format_commercial_if_any', 'channels', 'channel_layout', 'bit_rate_mode', 'bit_depth', 'sampling_rate', 'language_normalized', 'service_kind', 'default', 'forced'],
        'mediainfo_text_tracks'  => ['format', 'language_normalized', 'service_kind', 'default', 'forced'],
    ];

    /**
     * One column per `track_stats` list key, per track table. The video entries are the
     * plain-column breakdowns alone, because codecs, resolutions, languages and service
     * kinds have shapes of their own and are built by dedicated tallies.
     *
     * @var array<string, array<string, string>>
     */
    private const array TRACK_COLUMN_BREAKDOWNS = [
        'mediainfo_video_tracks' => [
            'format_profiles'       => 'format_profile',
            'format_levels'         => 'format_level',
            'display_aspect_ratios' => 'display_aspect_ratio',
            'frame_rates'           => 'frame_rate',
            'colour_primaries'      => 'colour_primaries',
        ],
        'mediainfo_audio_tracks' => [
            'format_commercials' => 'format_commercial_if_any',
            'channels'           => 'channels',
            'channel_layouts'    => 'channel_layout',
            'bit_rate_modes'     => 'bit_rate_mode',
            'bit_depths'         => 'bit_depth',
            'sampling_rates'     => 'sampling_rate',
        ],
        'mediainfo_text_tracks' => [],
    ];

    /**
     * @var list<array{key: string, label: string, min: int, max: int|null}>
     */
    private const array SIZE_BUCKETS = [
        ['key' => 'under_100_mb', 'label' => '< 100 MB', 'min' => 0, 'max' => 100 * self::MEBIBYTE],
        ['key' => '100_500_mb', 'label' => '100 - 500 MB', 'min' => 100 * self::MEBIBYTE, 'max' => 500 * self::MEBIBYTE],
        ['key' => '500_mb_1_gb', 'label' => '500 MB - 1 GB', 'min' => 500 * self::MEBIBYTE, 'max' => self::GIBIBYTE],
        ['key' => '1_5_gb', 'label' => '1 - 5 GB', 'min' => self::GIBIBYTE, 'max' => 5 * self::GIBIBYTE],
        ['key' => '5_10_gb', 'label' => '5 - 10 GB', 'min' => 5 * self::GIBIBYTE, 'max' => 10 * self::GIBIBYTE],
        ['key' => '10_15_gb', 'label' => '10 - 15 GB', 'min' => 10 * self::GIBIBYTE, 'max' => 15 * self::GIBIBYTE],
        ['key' => '15_20_gb', 'label' => '15 - 20 GB', 'min' => 15 * self::GIBIBYTE, 'max' => 20 * self::GIBIBYTE],
        ['key' => '20_gb_plus', 'label' => '20 GB+', 'min' => 20 * self::GIBIBYTE, 'max' => null],
    ];

    /**
     * Music files are routinely far smaller than 100 MB (a track is a few MB), so
     * the single "< 100 MB" bucket collapses almost the whole library into one row.
     * This set splits that sub-100 MB range into meaningful steps for music
     * libraries; everything from 100 MB up mirrors {@see SIZE_BUCKETS}.
     *
     * @var list<array{key: string, label: string, min: int, max: int|null}>
     */
    private const array MUSIC_SIZE_BUCKETS = [
        ['key' => 'under_1_mb', 'label' => '< 1 MB', 'min' => 0, 'max' => self::MEBIBYTE],
        ['key' => '1_5_mb', 'label' => '1 - 5 MB', 'min' => self::MEBIBYTE, 'max' => 5 * self::MEBIBYTE],
        ['key' => '5_10_mb', 'label' => '5 - 10 MB', 'min' => 5 * self::MEBIBYTE, 'max' => 10 * self::MEBIBYTE],
        ['key' => '10_50_mb', 'label' => '10 - 50 MB', 'min' => 10 * self::MEBIBYTE, 'max' => 50 * self::MEBIBYTE],
        ['key' => '50_100_mb', 'label' => '50 - 100 MB', 'min' => 50 * self::MEBIBYTE, 'max' => 100 * self::MEBIBYTE],
        ['key' => '100_500_mb', 'label' => '100 - 500 MB', 'min' => 100 * self::MEBIBYTE, 'max' => 500 * self::MEBIBYTE],
        ['key' => '500_mb_1_gb', 'label' => '500 MB - 1 GB', 'min' => 500 * self::MEBIBYTE, 'max' => self::GIBIBYTE],
        ['key' => '1_5_gb', 'label' => '1 - 5 GB', 'min' => self::GIBIBYTE, 'max' => 5 * self::GIBIBYTE],
        ['key' => '5_10_gb', 'label' => '5 - 10 GB', 'min' => 5 * self::GIBIBYTE, 'max' => 10 * self::GIBIBYTE],
        ['key' => '10_gb_plus', 'label' => '10 GB+', 'min' => 10 * self::GIBIBYTE, 'max' => null],
    ];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                           $mainDatabase,
        private readonly LanguageUtils            $languageUtils,
        private readonly LoggerInterface          $logger,
        SqliteRunnerFactory                       $sqliteRunnerFactory,
        private readonly ExtensionGroupService    $extensionGroupService,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return int[] Active, non-deleted library IDs, work folders left out */
    public function getAllLibraryIds(): array
    {
        $fetchResult = $this->runner->fetchColumnList(
            'SELECT id FROM libraries WHERE deleted_at IS NULL AND kind = :kind ORDER BY id',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'getAllLibraryIds',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? [] : $fetchResult->getValue();
    }

    /**
     * The statistics of one library, or null when a read of them failed, so the caller keeps the
     * figures it had rather than save the ones a failed read left at zero or empty.
     *
     * @return array<string, mixed>|null
     */
    public function computeLibraryStats(int $libraryId): ?array
    {
        $reads = new ReadFailures();
        $stats = $this->compute($reads, $libraryId);

        return $reads->failed() ? null : $stats;
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-impure
     */
    public function computeStats(?int $libraryId): array
    {
        return $this->compute(new ReadFailures(), $libraryId);
    }

    /**
     * {@see computeStats()}, each read noting in `$reads` whether it failed, because each answers a
     * failed read with no rows or zero so the rest of the statistics are still computed.
     *
     * @return array<string, mixed>
     */
    private function compute(ReadFailures $reads, ?int $libraryId): array
    {
        [$libCond, $params] = self::libraryScope($libraryId);

        // A music library uses a finer sub-100 MB breakdown, because a track is a few MB
        // and one "< 100 MB" bucket would swallow nearly the whole library.
        $sizeBuckets = $libraryId !== null && $this->libraryIsMusic($reads, $libraryId)
            ? self::MUSIC_SIZE_BUCKETS
            : self::SIZE_BUCKETS;

        // One grouped sweep of media_files covers every file-level number.
        $fileAggregates = $this->queryFileAggregates($reads, $libCond, $params, $sizeBuckets);
        $fileCount = $fileAggregates['file_count'];
        $totalSizeBytes = $fileAggregates['total_size_bytes'];
        $averageFileSizeBytes = $fileCount > 0 ? (int) round($totalSizeBytes / $fileCount) : 0;

        // Distinct parent directories (file_path minus filename). Not foldable into the
        // sweep above: COUNT(DISTINCT …) inside a GROUP BY counts per group, not overall.
        $folderCount = $this->queryScalar(
            $reads,
            "SELECT COUNT(DISTINCT SUBSTR(mf.file_path, 1, MAX(1, LENGTH(mf.file_path) - LENGTH(mf.filename) - 1)))
             FROM media_files mf
             WHERE {$libCond}mf.deleted_at IS NULL",
            $params,
        );

        // Weekly growth and the 30-day counts, dated by the sources rather than by
        // created_at. See LibraryAddedDates.
        $growth = $this->queryGrowth($reads, $libCond, $params, LibraryAddedDates::recentSince());

        // One grouped sweep of the scope's titles covers the title breakdowns, the three
        // coverage maps and every title-grain count.
        $titleAggregates = $this->queryTitleAggregates($reads, $libCond, $params);
        $titleCount = $titleAggregates['title_count'];
        $mediaServerCoverage = $titleAggregates['media_server_coverage'];

        $categoryStats = $this->buildCategoryStats($fileAggregates['extension_counts'], self::STORE_N);

        // Track-level statistics: video/audio/text format+language breakdowns.
        $trackStats = $this->computeTrackStats($reads, $libCond . self::FEATURES_ONLY, $params, self::STORE_N);

        // Subtitle coverage: titles with at least one text track vs total titles
        $titlesWithSubs = $this->queryScalar(
            $reads,
            "SELECT COUNT(DISTINCT mi.media_title_id)
             FROM media_items mi
             INNER JOIN media_files mf ON mf.media_item_id = mi.id
             INNER JOIN mediainfo_text_tracks mt ON mt.media_file_id = mf.id
             WHERE {$libCond}mf.deleted_at IS NULL",
            $params,
        );
        $subtitleCoveragePct = $titleCount > 0
            ? (int) round(($titlesWithSubs / $titleCount) * 100)
            : 0;

        $recentTitles = $this->queryArtworkTitles($reads, $libraryId, false, self::SHELF_N);
        $backdropTitles = $this->queryArtworkTitles($reads, $libraryId, true, self::BACKDROP_CANDIDATES_N);

        return [
            'computed_at'                 => date('c'),
            'title_count'                 => $titleCount,
            'file_count'                  => $fileCount,
            'folder_count'                => (int) $folderCount,
            'total_size_bytes'            => $totalSizeBytes,
            'average_file_size_bytes'     => $averageFileSizeBytes,
            'largest_file_size_bytes'     => $fileAggregates['largest_file_size_bytes'],
            'size_distribution'           => $fileAggregates['size_distribution'],
            'title_stats'                 => $titleAggregates['title_stats'],
            'category_stats'              => $categoryStats,
            'track_stats'                 => $trackStats,
            'subtitle_coverage_pct'       => $subtitleCoveragePct,
            'titles_with_subs'            => (int) $titlesWithSubs,
            'recently_added_30d'          => $growth['recent_files'],
            'recently_added_title_count_30d' => $growth['recent_titles'],
            'recently_added_since'        => $growth['since'],
            'growth_weeks'                => $growth['weeks'],
            'growth_months'               => $growth['months'],
            'undated_title_count'         => $growth['undated_titles'],
            'undated_file_count'          => $growth['undated_files'],
            'enrichable_file_count'       => $fileAggregates['enrichable_file_count'],
            'missing_mediainfo_count'     => $fileAggregates['missing_mediainfo_count'],
            'missing_media_manager_title_count' => $titleAggregates['missing_media_manager_title_count'],
            'media_server_coverage'       => $mediaServerCoverage,
            'media_manager_coverage'      => $titleAggregates['media_manager_coverage'],
            'metadata_provider_coverage'  => $titleAggregates['metadata_provider_coverage'],
            'recently_added_titles'       => $recentTitles,
            'backdrop_titles'             => $backdropTitles,
        ];
    }

    /**
     * Every file-level aggregate in one grouped sweep of `media_files`.
     *
     * Taken separately these numbers cost six sweeps, for the count, the total size, the
     * largest file, the size buckets, the missing-mediainfo count and the extension counts.
     * Each carries the same `library_id` and `deleted_at` scope and therefore the same table
     * read, and on a large library that read rather than the arithmetic is the whole
     * cost. One `GROUP BY extension, size-bucket` emits a few dozen rows that all six numbers
     * fold out of in PHP.
     *
     * The missing-mediainfo count and its denominator, the enrichable count, read
     * {@see EnrichmentScopePredicate}, the predicate the gap fill selects its candidates with.
     * A file the Tier-B rules skip is never probed, so counting it as missing would leave the
     * number above zero for ever.
     *
     * @param array<string, mixed> $params
     * @param list<array{key: string, label: string, min: int, max: int|null}> $buckets
     * @return array{
     *     file_count: int, total_size_bytes: int, largest_file_size_bytes: int,
     *     enrichable_file_count: int, missing_mediainfo_count: int,
     *     extension_counts: array<array-key, int>,
     *     size_distribution: list<array{key: string, label: string, min: int, max: int|null, file_count: int, total_size_bytes: int}>
     * }
     */
    private function queryFileAggregates(ReadFailures $reads, string $libCond, array $params, array $buckets): array
    {
        $cases = [];
        foreach ($buckets as $bucket) {
            $condition = 'mf.file_size >= ' . $bucket['min'];
            if ($bucket['max'] !== null) {
                $condition .= ' AND mf.file_size < ' . $bucket['max'];
            }
            $cases[] = "WHEN {$condition} THEN '" . $bucket['key'] . "'";
        }

        // Two copies from one allocator, because each placeholder is bound once.
        $policy = $this->exclusionPolicyFactory->current();
        $allocator = new SqlPlaceholderAllocator('x');
        $enrichable = EnrichmentScopePredicate::covers($policy, $allocator);
        $missingScope = EnrichmentScopePredicate::covers($policy, $allocator);

        $sql = "SELECT /* bulk-read-allow: a few dozen rows, one per extension and size bucket */ LOWER(mf.file_extension) AS ext,
                       CASE " . implode(' ', $cases) . " END AS bucket_key,
                       COUNT(*) AS file_count,
                       COALESCE(SUM(mf.file_size), 0) AS total_size_bytes,
                       COALESCE(MAX(mf.file_size), 0) AS largest_file_size_bytes,
                       SUM(CASE WHEN {$enrichable->sql} THEN 1 ELSE 0 END) AS enrichable_files,
                       SUM(CASE WHEN {$missingScope->sql} AND NOT EXISTS (
                           SELECT 1 FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id
                       ) THEN 1 ELSE 0 END) AS missing_mediainfo
                FROM media_files mf
                WHERE {$libCond}mf.deleted_at IS NULL
                GROUP BY ext, bucket_key";

        /* sql-identifier: the library predicate is built by libraryScope() and the enrichment scope by EnrichmentScopePredicate, both over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll(
            $sql,
            $this->toBindings($params) + $enrichable->bindings + $missingScope->bindings,
            'queryFileAggregates',
            LogCategory::forClass(self::class),
        ));

        $fileCount = 0;
        $totalSizeBytes = 0;
        $largest = 0;
        $enrichableFiles = 0;
        $missingMediaInfo = 0;
        /** @var array<string, int> $extensionCounts */
        $extensionCounts = [];
        /** @var array<string, array{file_count: int, total_size_bytes: int}> $bucketTotals */
        $bucketTotals = [];

        if ($fetchResult->isSuccess()) {
            foreach ($fetchResult->getValue() as $row) {
                $count = RowCast::int($row['file_count'] ?? 0);
                $fileCount += $count;
                $totalSizeBytes += RowCast::int($row['total_size_bytes'] ?? 0);
                $largest = max($largest, RowCast::int($row['largest_file_size_bytes'] ?? 0));
                $enrichableFiles += RowCast::int($row['enrichable_files'] ?? 0);
                $missingMediaInfo += RowCast::int($row['missing_mediainfo'] ?? 0);

                // A NULL or empty extension is the absence of a category rather than a
                // category, so it is skipped.
                $extension = $row['ext'] ?? null;
                if (is_string($extension) && $extension !== '') {
                    $extensionCounts[$extension] = ($extensionCounts[$extension] ?? 0) + $count;
                }

                // A NULL bucket key means the row's size matched no bucket, which happens
                // for a NULL file_size. It contributes to the totals and to no bucket.
                $bucketKey = RowCast::string($row['bucket_key'] ?? '');
                if ($bucketKey !== '') {
                    if (!isset($bucketTotals[$bucketKey])) {
                        $bucketTotals[$bucketKey] = ['file_count' => 0, 'total_size_bytes' => 0];
                    }
                    $bucketTotals[$bucketKey]['file_count'] += $count;
                    $bucketTotals[$bucketKey]['total_size_bytes'] += RowCast::int($row['total_size_bytes'] ?? 0);
                }
            }
        }

        // `ORDER BY cnt DESC, ext ASC` is the tie order buildCategoryStats() fills its
        // top-N slots in, and it is kept here because the ordering happens in PHP.
        $extensionCounts = $this->rankCounts($extensionCounts, PHP_INT_MAX);

        $distribution = [];
        foreach ($buckets as $bucket) {
            $distribution[] = [
                ...$bucket,
                'file_count' => $bucketTotals[$bucket['key']]['file_count'] ?? 0,
                'total_size_bytes' => $bucketTotals[$bucket['key']]['total_size_bytes'] ?? 0,
            ];
        }

        return [
            'file_count' => $fileCount,
            'total_size_bytes' => $totalSizeBytes,
            'largest_file_size_bytes' => $largest,
            'enrichable_file_count' => $enrichableFiles,
            'missing_mediainfo_count' => $missingMediaInfo,
            'extension_counts' => $extensionCounts,
            'size_distribution' => $distribution,
        ];
    }

    /**
     * Every title-grain aggregate in one grouped sweep of the scope's titles.
     *
     * The reasoning is {@see queryFileAggregates()}'s. The seven title breakdowns, the three
     * coverage maps, the missing-Servarr count and the title count all walk the identical
     * join from media_titles through media_items to media_files, twelve times over. The
     * join is the cost, so it is paid once and the dimensions are folded out in PHP.
     *
     * Each coverage column is the condition the media table's Link filter of that source
     * compiles to, {@see \App\Web\Query\LinkedRowFilterConditions::buildPresenceCondition()},
     * so a row's "not linked" or "not matched" link lists the titles counted here.
     *
     * The scope CTE keeps `title_count` correct. It counts DISTINCT `media_title_id` over
     * the scope's live files, so a title id with no `media_titles` row still counts while
     * contributing to no breakdown. That is why there is a LEFT JOIN and a `has_title`
     * discriminator rather than an INNER JOIN, which would shrink the number.
     *
     * @param array<string, mixed> $params
     * @return array{
     *     title_count: int, missing_media_manager_title_count: int,
     *     title_stats: array<string, list<array{label: string, value: string, count: int}>>,
     *     media_server_coverage: array<string, array{total: int, linked: int}>,
     *     media_manager_coverage: array<string, array{kind: string, total: int, linked: int}>,
     *     metadata_provider_coverage: array<string, array<string, array{total: int, linked: int}>>
     * }
     */
    private function queryTitleAggregates(ReadFailures $reads, string $libCond, array $params): array
    {
        $serviceColumns = [];
        foreach (MediaServerService::cases() as $service) {
            $serviceColumns[] = 'EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = mt.id AND '
                . MediaServerWinningRow::linkedPredicate('pt', $service)
                . ') AS ' . $service->value . '_linked';
        }
        $providerColumns = [];
        foreach (MetadataProviderColumnGroups::types() as $type) {
            $providerColumns[] = MetadataProviderWinningRow::linkedExists('mt.id', $type) . ' AS ' . $type . '_provider_linked';
        }

        $groupedColumns = ['mt.id IS NOT NULL', 'mt.kind', 'mtd.status', 'mtd.certification',
            'mtd.original_language', ShownTitleIdentity::titleYearSql(), 'mtd.studio', 'mtd.genres_json',
            'media_manager_linked', ...array_map(
                static fn(MediaServerService $s): string => $s->value . '_linked',
                MediaServerService::cases(),
            ), ...array_map(
                static fn(string $type): string => $type . '_provider_linked',
                MetadataProviderColumnGroups::types(),
            )];

        $sql = "WITH scoped_titles AS (
                    SELECT DISTINCT mi.media_title_id AS id
                    FROM media_items mi
                    INNER JOIN media_files mf ON mf.media_item_id = mi.id
                    WHERE {$libCond}mf.deleted_at IS NULL AND mi.media_title_id IS NOT NULL
                )
                SELECT MIN(mt.id) AS media_title_id, mt.id IS NOT NULL AS has_title,
                       mt.kind, mtd.status, mtd.certification, mtd.original_language,
                       " . ShownTitleIdentity::titleYearSql() . " AS release_year, mtd.studio, mtd.genres_json,
                       EXISTS (
                           SELECT 1 FROM mediamanager_titles st
                           WHERE st.media_title_id = mt.id AND COALESCE(CAST(st.remote_id AS INTEGER), 0) > 0
                             AND " . ConnectionInUseSql::predicate('st.connection_id') . "
                       ) AS media_manager_linked,
                       " . implode(",\n                       ", [...$serviceColumns, ...$providerColumns]) . ",
                       COUNT(*) AS cnt
                FROM scoped_titles s
                LEFT JOIN media_titles mt ON mt.id = s.id
                LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
                GROUP BY " . implode(', ', $groupedColumns);

        $titleCount = 0;
        $missingMediaManager = 0;
        $coveredTotal = 0;
        /** @var array<string, int> $serviceLinked */
        $serviceLinked = [];
        /** @var array<string, array<string, int>> $providerLinked The titles each provider type matched, by title kind. */
        $providerLinked = [];
        /** @var array<string, array{total: int, linked: int}> $byKind */
        $byKind = [];
        /** @var array<string, array<string, int>> $dimensionCounts */
        $dimensionCounts = [];
        /** @var array<int|string, int> $genreCounts */
        $genreCounts = [];
        // Folded a row at a time, because a library can have as many rows as it has titles and they
        // took about 1 MB of memory for each 1,000 of them when they were held together.
        $fold = function (array $row) use (&$titleCount, &$missingMediaManager, &$coveredTotal, &$serviceLinked, &$providerLinked, &$byKind, &$dimensionCounts, &$genreCounts): bool {
            $count = RowCast::int($row['cnt'] ?? 0);
            $titleCount += $count;
            if (RowCast::int($row['has_title'] ?? 0) !== 1) {
                return true;
            }

            $coveredTotal += $count;
            $linked = RowCast::int($row['media_manager_linked'] ?? 0) === 1;
            if (!$linked) {
                $missingMediaManager += $count;
            }

            $kind = RowCast::string($row['kind'] ?? '');
            if (!isset($byKind[$kind])) {
                $byKind[$kind] = ['total' => 0, 'linked' => 0];
            }
            $byKind[$kind]['total'] += $count;
            if ($linked) {
                $byKind[$kind]['linked'] += $count;
            }

            foreach (MediaServerService::cases() as $service) {
                if (RowCast::int($row[$service->value . '_linked'] ?? 0) === 1) {
                    $serviceLinked[$service->value] = ($serviceLinked[$service->value] ?? 0) + $count;
                }
            }

            foreach (MetadataProviderColumnGroups::types() as $type) {
                if (RowCast::int($row[$type . '_provider_linked'] ?? 0) === 1) {
                    $providerLinked[$type][$kind] = ($providerLinked[$type][$kind] ?? 0) + $count;
                }
            }

            foreach (self::TITLE_BREAKDOWN_COLUMNS as $listKey => $column) {
                // `<col> IS NOT NULL AND CAST(<col> AS TEXT) != ''` is the breakdown's
                // filter, and it is why a bare COALESCE is not enough.
                $value = $row[$column] ?? null;
                if ($value === null) {
                    continue;
                }
                $text = Cast::toString($value);
                if ($text === '') {
                    continue;
                }
                $dimensionCounts[$listKey][$text] = ($dimensionCounts[$listKey][$text] ?? 0) + $count;
            }

            foreach ($this->decodeGenres($row['genres_json'] ?? null, RowCast::int($row['media_title_id'] ?? null)) as $genre) {
                $genreCounts[$genre] = ($genreCounts[$genre] ?? 0) + $count;
            }

            return true;
        };
        /* sql-identifier: the library predicate is built by libraryScope() over bound values, and the grouped columns are this class's own literals */
        $folded = $reads->noted($this->runner->fetchUntil(
            $sql,
            $this->toBindings($params),
            'queryTitleAggregates',
            $fold,
            LogCategory::forClass(self::class),
        ));
        if ($folded->isFailure()) {
            // A read that failed partway counts nothing, as one that failed at its start does.
            $titleCount = $missingMediaManager = $coveredTotal = 0;
            $serviceLinked = $providerLinked = $byKind = $dimensionCounts = $genreCounts = [];
        }

        $titleStats = [];
        foreach (array_keys(self::TITLE_BREAKDOWN_COLUMNS) as $listKey) {
            $column = self::TITLE_BREAKDOWN_COLUMNS[$listKey];
            $titleStats[$listKey] = [];
            foreach ($this->rankCounts($dimensionCounts[$listKey] ?? [], self::STORE_N) as $value => $count) {
                $titleStats[$listKey][] = [
                    'label' => $this->formatTitleBreakdownLabel($column, (string) $value),
                    'value' => (string) $value,
                    'count' => $count,
                ];
            }
        }
        $titleStats['genres'] = [];
        foreach ($this->rankCounts($genreCounts, self::STORE_N) as $value => $count) {
            $titleStats['genres'][] = ['label' => (string) $value, 'value' => (string) $value, 'count' => $count];
        }

        $mediaServerCoverage = [];
        foreach (MediaServerService::cases() as $service) {
            $mediaServerCoverage[$service->value] = [
                'total'  => $coveredTotal,
                'linked' => $serviceLinked[$service->value] ?? 0,
            ];
        }

        // A media manager type joins only while a connection of it is in use, so a Sonarr that is
        // off leaves the list as a media server that is off does, rather than showing every
        // series as not linked to it.
        $typesInUse = $this->connectionTypesInUse($reads);
        $mediaManagerCoverage = [];
        foreach (ConnectionRole::MediaManager->types() as $type) {
            $kind = ConnectionTypes::find($type)?->libraryKind?->titleKind();
            if ($kind === null || !isset($byKind[$kind]) || !in_array($type, $typesInUse, true)) {
                continue;
            }
            $mediaManagerCoverage[$type] = ['kind' => $kind] + $byKind[$kind];
        }

        // A metadata provider is counted for each kind it holds records of that the scope holds,
        // movies and series for TMDB and TheTVDB and never albums, so a music library gets no
        // provider entry. Which of those kinds Explore Library shows is the Movie Matching and
        // Series Matching settings' choice, made when the panel draws, so saving either setting
        // changes the rows without counting again. A provider joins only while a connection of
        // it is in use, as a media manager does.
        $metadataProviderCoverage = [];
        foreach (MetadataProviderColumnGroups::types() as $type) {
            if (!in_array($type, $typesInUse, true)) {
                continue;
            }
            $coverage = [];
            foreach (MetadataProviderColumnGroups::titleKinds($type) as $kind) {
                if (isset($byKind[$kind])) {
                    $coverage[$kind] = ['total' => $byKind[$kind]['total'], 'linked' => $providerLinked[$type][$kind] ?? 0];
                }
            }
            if ($coverage !== []) {
                $metadataProviderCoverage[$type] = $coverage;
            }
        }

        return [
            'title_count' => $titleCount,
            'missing_media_manager_title_count' => $missingMediaManager,
            'title_stats' => $titleStats,
            'media_server_coverage' => $mediaServerCoverage,
            'media_manager_coverage' => $mediaManagerCoverage,
            'metadata_provider_coverage' => $metadataProviderCoverage,
        ];
    }

    /**
     * The types of the connections in use, by the rule of {@see ConnectionInUseSql}, so a type
     * none of whose connections is in use is left out. A read that fails leaves out every type,
     * because a row at 0% would send a person to every title as not linked.
     *
     * @return list<string>
     */
    private function connectionTypesInUse(ReadFailures $reads): array
    {
        $fetched = $reads->noted($this->runner->fetchAll(
            'SELECT DISTINCT type FROM connections WHERE id IN ' . ConnectionInUseSql::IN_USE_IDS,
            [],
            'connectionTypesInUse',
            LogCategory::forClass(self::class),
        ));

        return $fetched->isFailure() ? [] : array_map(static fn(array $row): string => strtolower(RowCast::string($row['type'] ?? '')), $fetched->getValue());
    }

    /**
     * The distinct genre labels of one `media_title_details.genres_json` blob, mirroring what
     * `json_each` + `COUNT(DISTINCT mt.id)` yielded: a genre repeated inside one
     * title's array still counts that title once.
     *
     * @return list<string>
     */
    private function decodeGenres(mixed $genres, int $titleId): array
    {
        if (!is_string($genres) || $genres === '') {
            return [];
        }

        $decoded = Json::decodeValue($genres, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $this->logger->warning(StoredJsonProblem::row('media_title_details', 'genres_json', $titleId, $jsonError ?? 'Expected an array or object.', 'no genres'), LogCategory::forClass(self::class));
        }
        if (!is_array($decoded)) {
            return [];
        }

        $labels = [];
        foreach (Cast::toNonEmptyStringList($decoded) as $label) {
            $labels[$label] = $label;
        }

        return array_values($labels);
    }

    /**
     * `ORDER BY count DESC, value ASC LIMIT n` over a map of value to count. It is the PHP
     * half of every breakdown whose grouping happens once rather than per dimension.
     *
     * The tie-break reproduces SQLite's own value ordering, which is why `$values` is worth
     * passing. SQLite orders by storage class, putting numbers before text and comparing
     * numbers numerically, so a REAL column ranks 9 before 10 while a TEXT column ranks
     * '10' before '9'. Comparing the raw value gets both right, and comparing the
     * stringified array key would re-text every numeric column. A caller whose dimension
     * was ordered by `CAST(… AS TEXT)`, which the title breakdowns are, passes no `$values`
     * and gets the text ordering it had.
     *
     * The keys are `int|string` rather than `string`, because PHP casts a numeric-string
     * array key to int. A release year lands as `2024`, and a `string`-typed comparator
     * would fatal on it under strict_types.
     *
     * @param array<array-key, int> $counts
     * @param array<array-key, mixed> $values raw value per key, for the tie-break
     * @return array<array-key, int>
     */
    private function rankCounts(array $counts, int $limit, array $values = []): array
    {
        $ranking = $counts;
        uksort($counts, static function (int|string $a, int|string $b) use ($ranking, $values): int {
            $byCount = $ranking[$b] <=> $ranking[$a];
            if ($byCount !== 0) {
                return $byCount;
            }

            $aValue = $values[$a] ?? (string) $a;
            $bValue = $values[$b] ?? (string) $b;
            $aNumeric = is_int($aValue) || is_float($aValue);
            $bNumeric = is_int($bValue) || is_float($bValue);
            if ($aNumeric !== $bNumeric) {
                return $aNumeric ? -1 : 1;
            }

            return $aNumeric
                ? ($aValue <=> $bValue)
                : strcmp(Cast::toString($aValue), Cast::toString($bValue));
        });

        return array_slice($counts, 0, $limit, true);
    }

    /**
     * The file predicate for one library, or for every library with the work folders left
     * out, and its bindings. A file outside every library counts toward every library.
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    private static function libraryScope(?int $libraryId): array
    {
        if ($libraryId !== null) {
            return ['mf.library_id = :lib_id AND ', [':lib_id' => $libraryId]];
        }

        return [
            '(mf.library_id IS NULL OR mf.library_id NOT IN (SELECT id FROM libraries WHERE kind = :work_folder_kind)) AND ',
            [':work_folder_kind' => LibraryKind::WorkFolder->value],
        ];
    }

    /**
     * Live single-dimension breakdown for the values modal. It never reads
     * or writes the statistics cache, so the all-libraries result is exact.
     *
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    public function computeBreakdown(string $dimension, ?int $libraryId): array
    {
        $reads = new ReadFailures();
        [$libCond, $params] = self::libraryScope($libraryId);
        $trackCond = $libCond . self::FEATURES_ONLY;

        return match ($dimension) {
            'title.kinds' => $this->computeTitleBreakdown($reads, 'kind', $libCond, $params),
            'title.statuses' => $this->computeTitleBreakdown($reads, 'status', $libCond, $params),
            'title.certifications' => $this->computeTitleBreakdown($reads, 'certification', $libCond, $params),
            'title.original_languages' => $this->computeTitleBreakdown($reads, 'original_language', $libCond, $params),
            'title.release_years' => $this->computeTitleBreakdown($reads, 'release_year', $libCond, $params),
            'title.studios' => $this->computeTitleBreakdown($reads, 'studio', $libCond, $params),
            'title.genres' => $this->computeGenreBreakdown($reads, $libCond, $params),
            'video.codecs' => $this->computeFormatBreakdown($reads, 'mediainfo_video_tracks', $trackCond, $params),
            'video.format_profiles' => $this->computeColumnBreakdown($reads, 'mediainfo_video_tracks', 'format_profile', $trackCond, $params),
            'video.format_levels' => $this->computeColumnBreakdown($reads, 'mediainfo_video_tracks', 'format_level', $trackCond, $params),
            'video.resolutions' => $this->computeResolutionBreakdown($reads, $trackCond, $params),
            'video.display_aspect_ratios' => $this->computeColumnBreakdown($reads, 'mediainfo_video_tracks', 'display_aspect_ratio', $trackCond, $params),
            'video.frame_rates' => $this->computeColumnBreakdown($reads, 'mediainfo_video_tracks', 'frame_rate', $trackCond, $params),
            'video.colour_primaries' => $this->computeColumnBreakdown($reads, 'mediainfo_video_tracks', 'colour_primaries', $trackCond, $params),
            'audio.languages' => $this->computeLanguageBreakdown($reads, 'mediainfo_audio_tracks', $trackCond, $params),
            'audio.codecs' => $this->computeFormatBreakdown($reads, 'mediainfo_audio_tracks', $trackCond, $params),
            'audio.format_commercials' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'format_commercial_if_any', $trackCond, $params),
            'audio.channels' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'channels', $trackCond, $params),
            'audio.channel_layouts' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'channel_layout', $trackCond, $params),
            'audio.bit_rate_modes' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'bit_rate_mode', $trackCond, $params),
            'audio.bit_depths' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'bit_depth', $trackCond, $params),
            'audio.sampling_rates' => $this->computeColumnBreakdown($reads, 'mediainfo_audio_tracks', 'sampling_rate', $trackCond, $params),
            'audio.service_kinds' => $this->computeServiceKindBreakdown($reads, 'mediainfo_audio_tracks', $trackCond, $params),
            'text.languages' => $this->computeLanguageBreakdown($reads, 'mediainfo_text_tracks', $trackCond, $params),
            'text.codecs' => $this->computeFormatBreakdown($reads, 'mediainfo_text_tracks', $trackCond, $params),
            'text.service_kinds' => $this->computeServiceKindBreakdown($reads, 'mediainfo_text_tracks', $trackCond, $params),
            default => $this->computeExtensionBreakdown($reads, $dimension, $libCond, $params),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeTitleBreakdown(ReadFailures $reads, string $column, string $libCond, array $params): array
    {
        $rows = $this->queryTitleBreakdown($reads, $column, $libCond, $params, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS);
        $quotedColumn = self::titleColumnSql($column);
        /* sql-identifier: the column is one of queryTitleBreakdown()'s allowed names, quoted above */
        $uniqueValues = $this->queryScalar(
            $reads,
            "SELECT COUNT(DISTINCT {$quotedColumn})
             FROM media_titles mt
             LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
             INNER JOIN media_items mi ON mi.media_title_id = mt.id
             INNER JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE {$libCond}mf.deleted_at IS NULL
               AND {$quotedColumn} IS NOT NULL
               AND CAST({$quotedColumn} AS TEXT) != ''",
            $params,
        );

        return [
            'rows' => $this->toLabelCountRows($rows, 'label'),
            'unique_values' => $uniqueValues,
            'base_total' => $this->queryTitleTotal($reads, $libCond, $params),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeGenreBreakdown(ReadFailures $reads, string $libCond, array $params): array
    {
        $rows = $this->queryGenreBreakdown($reads, $libCond, $params, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS);
        $uniqueValues = $this->queryScalar(
            $reads,
            "SELECT COUNT(DISTINCT CAST(genre.value AS TEXT))
             FROM media_titles mt
             LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
             INNER JOIN media_items mi ON mi.media_title_id = mt.id
             INNER JOIN media_files mf ON mf.media_item_id = mi.id
             INNER JOIN json_each(CASE WHEN json_valid(mtd.genres_json) THEN mtd.genres_json ELSE '[]' END) genre
             WHERE {$libCond}mf.deleted_at IS NULL AND CAST(genre.value AS TEXT) != ''",
            $params,
        );

        return [
            'rows' => $this->toLabelCountRows($rows, 'label'),
            'unique_values' => $uniqueValues,
            'base_total' => $this->queryTitleTotal($reads, $libCond, $params),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeFormatBreakdown(ReadFailures $reads, string $table, string $libCond, array $params): array
    {
        $alias = $this->tableAlias($table);
        $groups = $this->queryTrackValueGroups($reads, $table, "{$alias}.format", $libCond, $params);
        $values = self::groupsWithAValue($groups, allowEmptyString: true);

        return [
            'rows'          => $this->toLabelCountRows(
                array_slice($values, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS),
                'label',
            ),
            'unique_values' => count($values),
            'base_total'    => self::sumGroupCounts($groups),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeColumnBreakdown(ReadFailures $reads, string $table, string $column, string $libCond, array $params): array
    {
        $alias = $this->tableAlias($table);
        $groups = $this->queryTrackValueGroups($reads, $table, "{$alias}.\"{$column}\"", $libCond, $params);
        $values = self::groupsWithAValue($groups, allowEmptyString: false);

        return [
            'rows'          => $this->toLabelCountRows(
                array_slice($values, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS),
                'label',
            ),
            'unique_values' => count($values),
            'base_total'    => self::sumGroupCounts($groups),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeLanguageBreakdown(ReadFailures $reads, string $table, string $libCond, array $params): array
    {
        $alias = $this->tableAlias($table);
        // COALESCE puts the NULL tracks in the 'und' bucket, so every group carries a
        // value and the group count is the distinct-value count.
        $groups = $this->queryTrackValueGroups(
            $reads,
            $table,
            "COALESCE({$alias}.language_normalized, 'und')",
            $libCond,
            $params,
        );

        $rows = [];
        foreach (array_slice($groups, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS) as $group) {
            $code = $group['value'] ?? 'und';
            $rows[] = [
                'label' => $this->languageUtils->getNameFromIso2($code) ?? $code,
                // The raw language_normalized value behind the friendly name, or 'und'
                // for the NULL bucket. The display name is not the filter's currency, and
                // reverse-mapping it would be lossy.
                'value' => $code,
                'count' => $group['count'],
            ];
        }

        return [
            'rows'          => $rows,
            'unique_values' => count($groups),
            'base_total'    => self::sumGroupCounts($groups),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeResolutionBreakdown(ReadFailures $reads, string $libCond, array $params): array
    {
        $allRows = $this->queryResolutionBreakdown($reads, $libCond, $params, PHP_INT_MAX);
        return [
            'rows' => $this->toLabelCountRows(array_slice($allRows, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS), 'label'),
            'unique_values' => count($allRows),
            'base_total' => $this->queryTrackTotal($reads, 'mediainfo_video_tracks', $libCond, $params),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeServiceKindBreakdown(ReadFailures $reads, string $table, string $libCond, array $params): array
    {
        $allRows = $this->queryServiceKindBreakdown($reads, $table, $libCond, $params, PHP_INT_MAX);
        return [
            'rows' => $this->toLabelCountRows(array_slice($allRows, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS), 'label'),
            'unique_values' => count($allRows),
            'base_total' => $this->queryTrackTotal($reads, $table, $libCond, $params),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int}
     */
    private function computeExtensionBreakdown(ReadFailures $reads, string $dimension, string $libCond, array $params): array
    {
        $prefix = 'files.extensions.';
        if (!str_starts_with($dimension, $prefix)) {
            return $this->emptyBreakdown();
        }

        $category = substr($dimension, strlen($prefix));
        if (!in_array($category, FileTypeService::PANEL_CATEGORIES, true)) {
            return $this->emptyBreakdown();
        }

        $counts = [];
        foreach ($this->queryAllExtensionCounts($reads, $libCond, $params) as $extension => $count) {
            if ($this->extensionGroupService->panelCategoryOf((string) $extension) === $category) {
                $counts[$extension] = $count;
            }
        }

        $rows = [];
        foreach (array_slice($counts, 0, SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS, true) as $extension => $count) {
            $rows[] = ['label' => (string) $extension, 'value' => (string) $extension, 'count' => $count];
        }

        return [
            'rows' => $rows,
            'unique_values' => count($counts),
            'base_total' => array_sum($counts),
        ];
    }

    /**
     * Normalizes a query result into modal rows. `value` is the filter's currency. A query
     * that formats its label, as the title kinds, statuses and original languages do,
     * carries the raw value separately, and everywhere else the label is the stored
     * value.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{label: string, value: string, count: int}>
     */
    private function toLabelCountRows(array $rows, string $labelKey): array
    {
        $result = [];
        foreach ($rows as $row) {
            $label = Cast::toString($row[$labelKey] ?? '');
            $result[] = [
                'label' => $label,
                'value' => Cast::toString($row['value'] ?? $label),
                'count' => Cast::toInt($row['count'] ?? 0),
            ];
        }
        return $result;
    }

    /** @param array<string, mixed> $params */
    private function queryTitleTotal(ReadFailures $reads, string $libCond, array $params): int
    {
        return $this->queryScalar(
            $reads,
            "SELECT COUNT(DISTINCT mi.media_title_id)
             FROM media_items mi
             INNER JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE {$libCond}mf.deleted_at IS NULL",
            $params,
        );
    }

    /** @param array<string, mixed> $params */
    private function queryTrackTotal(ReadFailures $reads, string $table, string $libCond, array $params): int
    {
        $alias = $this->tableAlias($table);
        return $this->queryScalar(
            $reads,
            "SELECT COUNT(*) FROM {$table} {$alias}
             INNER JOIN media_files mf ON mf.id = {$alias}.media_file_id
             WHERE {$libCond}mf.deleted_at IS NULL",
            $params,
        );
    }

    /** @return array{rows: list<array{label: string, value: string, count: int}>, unique_values: int, base_total: int} */
    private function emptyBreakdown(): array
    {
        return ['rows' => [], 'unique_values' => 0, 'base_total' => 0];
    }

    /**
     * Returns one count per non-empty extension, ordered by count descending.
     * buildCategoryStats() reads it rather than running one query per category.
     *
     * @param array<string, mixed> $params
     * @return array<string, int>
     */
    private function queryAllExtensionCounts(ReadFailures $reads, string $libCond, array $params): array
    {
        return $this->queryKeyValue(
            $reads,
            "SELECT LOWER(mf.file_extension) AS ext, COUNT(*) AS cnt
             FROM media_files mf
             WHERE {$libCond}mf.deleted_at IS NULL AND mf.file_extension != ''
             GROUP BY LOWER(mf.file_extension)
             ORDER BY cnt DESC, ext ASC",
            'ext',
            'cnt',
            $params,
        );
    }

    /**
     * Categorizes a map of extension to count into per-panel-category stats. It iterates
     * the already sorted input, so the top10 slots fill in count order.
     *
     * @param array<array-key, int> $allExtCounts One count per extension, sorted descending.
     *        An all-digit extension arrives as an int key, because PHP casts a
     *        numeric-string key.
     * The `top10` field is a legacy key name, and it holds up to STORE_N entries.
     *
     * @return array<string, array{count: int, top10: array<string, int>}>
     */
    private function buildCategoryStats(array $allExtCounts, int $limit): array
    {
        $cats = [];
        foreach (FileTypeService::PANEL_CATEGORIES as $cat) {
            $cats[$cat] = ['count' => 0, 'top10' => []];
        }

        foreach ($allExtCounts as $ext => $cnt) {
            $cat = $this->extensionGroupService->panelCategoryOf((string) $ext);
            if ($cat === null || !array_key_exists($cat, $cats)) {
                continue; // text, torrent, disc, playlist and other are not in the panel
            }
            $cats[$cat]['count'] += $cnt;
            if (count($cats[$cat]['top10']) < $limit) {
                $cats[$cat]['top10'][(string) $ext] = $cnt;
            }
        }

        return $cats;
    }

    /**
     * A library is treated as music for the size-distribution breakdown when any of
     * its paths is a music path (media_type is a per-path attribute on library_paths).
     * All Libraries, which passes a null id, is never music, because it is merged per
     * library upstream.
     */
    private function libraryIsMusic(ReadFailures $reads, int $libraryId): bool
    {
        $fetchResult = $reads->noted($this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM library_paths
             WHERE library_id = :lib_id AND deleted_at IS NULL AND media_type = :music',
            [':lib_id' => [$libraryId, SQLITE3_INTEGER], ':music' => [MediaKind::Music->value, SQLITE3_TEXT]],
            'libraryIsMusic',
            LogCategory::forClass(self::class),
        ));
        return $fetchResult->isSuccess() && $fetchResult->getValue() > 0;
    }

    /**
     * `mtd` for a column `media_title_details` holds, else `mt`. See
     * docs/MEDIA_IDENTITY.md "Identity and resolved metadata".
     */
    private static function titleColumnAlias(string $column): string
    {
        return in_array($column, ['status', 'certification', 'original_language', 'studio'], true) ? 'mtd' : 'mt';
    }

    /**
     * The SQL of one title column a breakdown counts, quoted. The year is the one a person sees,
     * which reads the provider's year where the title has none of its own.
     */
    private static function titleColumnSql(string $column): string
    {
        return $column === 'release_year' ? ShownTitleIdentity::titleYearSql() : (string) SqlIdentifier::quote(self::titleColumnAlias($column) . '.' . $column);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{label: string, value: string, count: int}>
     */
    private function queryTitleBreakdown(ReadFailures $reads, string $column, string $libCond, array $params, int $limit): array
    {
        $allowed = ['kind', 'status', 'certification', 'original_language', 'release_year', 'studio'];
        if (!in_array($column, $allowed, true)) {
            return [];
        }

        $quotedColumn = self::titleColumnSql($column);
        // Each title gives its value once, whatever its number of files, because a value such as the
        // Year is worked out by a lookup, which a join of the files would repeat for every file.
        $sql = "SELECT CAST(value AS TEXT) AS val, COUNT(*) AS cnt
                FROM (SELECT {$quotedColumn} AS value
                      FROM media_titles mt
                      LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
                      WHERE mt.id IN (SELECT mi.media_title_id
                                      FROM media_files mf
                                      INNER JOIN media_items mi ON mi.id = mf.media_item_id
                                      WHERE {$libCond}mf.deleted_at IS NULL))
                WHERE value IS NOT NULL
                  AND CAST(value AS TEXT) != ''
                GROUP BY value
                ORDER BY cnt DESC, val ASC
                LIMIT " . $limit;
        /* sql-identifier: the column is quoted above and the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll(
            $sql,
            $this->toBindings($params),
            'queryTitleBreakdown',
            LogCategory::forClass(self::class),
        ));
        if ($fetchResult->isFailure()) {
            return [];
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $value = RowCast::string($row['val'] ?? '');
            $rows[] = [
                'label' => $this->formatTitleBreakdownLabel($column, $value),
                'value' => $value,
                'count' => RowCast::int($row['cnt'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{label: string, value: string, count: int}>
     */
    private function queryGenreBreakdown(ReadFailures $reads, string $libCond, array $params, int $limit): array
    {
        $sql = "SELECT CAST(genre.value AS TEXT) AS val, COUNT(DISTINCT mt.id) AS cnt
                FROM media_titles mt
                LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
                INNER JOIN media_items mi ON mi.media_title_id = mt.id
                INNER JOIN media_files mf ON mf.media_item_id = mi.id
                INNER JOIN json_each(CASE WHEN json_valid(mtd.genres_json) THEN mtd.genres_json ELSE '[]' END) genre
                WHERE {$libCond}mf.deleted_at IS NULL
                  AND CAST(genre.value AS TEXT) != ''
                GROUP BY CAST(genre.value AS TEXT)
                ORDER BY cnt DESC, val ASC
                LIMIT " . $limit;
        /* sql-identifier: the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll(
            $sql,
            $this->toBindings($params),
            'queryGenreBreakdown',
            LogCategory::forClass(self::class),
        ));
        if ($fetchResult->isFailure()) {
            return [];
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $value = RowCast::string($row['val'] ?? '');
            $rows[] = [
                'label' => $value,
                'value' => $value,
                'count' => RowCast::int($row['cnt'] ?? 0),
            ];
        }

        return $rows;
    }

    private function formatTitleBreakdownLabel(string $column, string $value): string
    {
        if ($column === 'original_language') {
            return $this->languageUtils->getNameFromIso2($value) ?? strtoupper($value);
        }

        return FieldValueNames::nameOf('title.' . $column, $value);
    }

    /**
     * Converts a flat array<string, mixed> param map into the runner binding
     * spec array<string, array{0: mixed, 1: int}>, auto-detecting the SQLite
     * type from the PHP type.
     *
     * @param array<string, mixed> $params
     * @return array<string, array{0: mixed, 1: int}>
     */
    private function toBindings(array $params): array
    {
        $bindings = [];
        foreach ($params as $key => $value) {
            $bindings[$key] = [$value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT];
        }
        return $bindings;
    }

    /** @param array<string, mixed> $params */
    private function queryScalar(ReadFailures $reads, string $sql, array $params = []): int
    {
        /* sql-identifier: every caller's statement is a literal over the library predicate and bound values */
        $result = $reads->noted($this->runner->fetchScalarInt(
            $sql,
            $this->toBindings($params),
            'queryScalar',
            LogCategory::forClass(self::class),
        ));
        return $result->isFailure() ? 0 : $result->getValue();
    }

    /** @param array<string, mixed> $params
     * @return array<string, int>
     */
    private function queryKeyValue(ReadFailures $reads, string $sql, string $keyCol, string $valueCol, array $params = []): array
    {
        /* sql-identifier: every caller's statement is a literal over the library predicate and bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll(
            $sql,
            $this->toBindings($params),
            'queryKeyValue',
            LogCategory::forClass(self::class),
        ));
        if ($fetchResult->isFailure()) {
            return [];
        }
        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $k = RowCast::string($row[$keyCol] ?? '');
            if ($k !== '') {
                $map[$k] = RowCast::int($row[$valueCol] ?? 0);
            }
        }
        return $map;
    }

    /**
     * The library band's weekly and monthly growth, and its 30-day counts, from one grouped
     * sweep of the scope's titles and one of its files.
     *
     * A week is keyed by its Monday and a month by `YYYY-MM`, and each holds `[titles, files,
     * bytes]` added in it. The sweeps group by both, so a week that spans two months splits
     * across them and every month is exact, and the chart sums months into years. A title or
     * a file no source dates is counted as undated rather than placed in a period.
     *
     * @param array<string, mixed> $params
     * @return array{weeks: array<string, array{0: int, 1: int, 2: int}>,
     *     months: array<string, array{0: int, 1: int, 2: int}>, undated_titles: int,
     *     undated_files: int, recent_titles: int, recent_files: int, since: int}
     */
    private function queryGrowth(ReadFailures $reads, string $libCond, array $params, int $since): array
    {
        $titleSql = 'SELECT ' . LibraryAddedDates::weekStartSql('t.added_at') . ' AS week, '
                            . LibraryAddedDates::monthSql('t.added_at') . " AS month,
                            COUNT(*) AS item_count,
                            0 AS byte_count,
                            SUM(CASE WHEN t.added_at >= :since THEN 1 ELSE 0 END) AS recent_count
                     FROM (SELECT " . LibraryAddedDates::TITLE_SQL . " AS added_at
                           FROM media_items mi
                           INNER JOIN media_files mf ON mf.media_item_id = mi.id
                           INNER JOIN media_titles mt ON mt.id = mi.media_title_id
                           WHERE {$libCond}mf.deleted_at IS NULL
                           GROUP BY mt.id) t
                     GROUP BY week, month";
        $fileSql = 'SELECT ' . LibraryAddedDates::weekStartSql('f.added_at') . ' AS week, '
                           . LibraryAddedDates::monthSql('f.added_at') . " AS month,
                           COUNT(*) AS item_count,
                           COALESCE(SUM(f.file_size), 0) AS byte_count,
                           SUM(CASE WHEN f.added_at >= :since THEN 1 ELSE 0 END) AS recent_count
                    FROM (SELECT mf.file_size, " . LibraryAddedDates::FILE_SQL . " AS added_at
                          FROM media_files mf
                          WHERE {$libCond}mf.deleted_at IS NULL) f
                    GROUP BY week, month";

        /** @var array<string, array{0: mixed, 1: int}> $bindings */
        $bindings = [':since' => [$since, SQLITE3_INTEGER]] + $this->toBindings($params);

        $periods = ['week' => [], 'month' => []];
        $undated = [0, 0];
        $recent = [0, 0];
        foreach ([0 => $titleSql, 1 => $fileSql] as $slot => $sql) {
            /* sql-identifier: the library predicate is built by libraryScope() over bound values, and the date expressions are LibraryAddedDates constants */
            $fetchResult = $reads->noted($this->runner->fetchAll($sql, $bindings, 'queryGrowth', LogCategory::forClass(self::class)));
            if ($fetchResult->isFailure()) {
                continue;
            }
            foreach ($fetchResult->getValue() as $row) {
                $count = RowCast::int($row['item_count'] ?? 0);
                $recent[$slot] += RowCast::int($row['recent_count'] ?? 0);
                if (RowCast::string($row['week'] ?? '') === '') {
                    $undated[$slot] += $count;
                    continue;
                }
                foreach (['week', 'month'] as $period) {
                    $key = RowCast::string($row[$period] ?? '');
                    $periods[$period][$key] ??= [0, 0, 0];
                    $periods[$period][$key][$slot] += $count;
                    if ($slot === 1) {
                        $periods[$period][$key][2] += RowCast::int($row['byte_count'] ?? 0);
                    }
                }
            }
        }
        ksort($periods['week']);
        ksort($periods['month']);

        return [
            'weeks' => $periods['week'],
            'months' => $periods['month'],
            'undated_titles' => $undated[0],
            'undated_files' => $undated[1],
            'recent_titles' => $recent[0],
            'recent_files' => $recent[1],
            'since' => $since,
        ];
    }

    /**
     * Titles a media manager, a media server or a metadata provider's artwork holds, or an album
     * whose own folder holds its cover art, so the artwork route can draw them: the newest by
     * {@see LibraryAddedDates} for the shelf, or a random draw for the backdrop candidates. The web
     * tier asks \App\Web\Services\TitleArtworkUrls for each title's images when it shows them.
     * An album's cover is an image named in {@see ArtworkSourceRepository::FOLDER_COVER_NAMES} in
     * the album folder, or a music file whose MediaInfo records a cover, as the authority reads it.
     *
     * @return list<array{id: int, title: string, title_path: string, kind: string, added_at: int|null, media_manager_remote_id: int|null}>
     */
    private function queryArtworkTitles(ReadFailures $reads, ?int $libraryId, bool $random, int $limit): array
    {
        [$libCond, $params] = self::libraryScope($libraryId);
        // Every media server the artwork route can read from is a source here, so a library
        // served only by Jellyfin or Emby still has recent titles.
        $serverLinked = [];
        foreach (MediaServerService::cases() as $service) {
            $serverLinked[] = '(' . MediaServerWinningRow::linkedPredicate('pt', $service) . ')';
        }
        $anyServerLinked = implode(' OR ', $serverLinked);
        $coverNames = SqlFragment::placeholders(ArtworkSourceRepository::FOLDER_COVER_NAMES, new SqlPlaceholderAllocator('cover'), SQLITE3_TEXT);
        $pick = $random
            ? 'ORDER BY RANDOM()'
            : 'HAVING added_at IS NOT NULL ORDER BY added_at DESC, mt.id DESC';
        $order = $random ? '' : 'ORDER BY picked.added_at DESC, mt.id DESC';

        // Keep the Servarr id in the persisted diagnostics payload.
        $sql = "SELECT /* bulk-read-allow: the titles the inner query picked, at most :lim */ mt.id, mt.title, mt.title_path, mt.kind, picked.added_at, mmt.remote_id
                FROM (
                    SELECT mt.id AS title_id, " . LibraryAddedDates::TITLE_SQL . " AS added_at
                    FROM media_items mi
                    INNER JOIN media_files mf ON mf.media_item_id = mi.id
                    INNER JOIN media_titles mt ON mt.id = mi.media_title_id
                    WHERE {$libCond}mf.deleted_at IS NULL
                      AND (
                          EXISTS (
                              SELECT 1 FROM mediamanager_titles mm
                              WHERE mm.media_title_id = mt.id AND mm.remote_id IS NOT NULL
                                AND " . ConnectionInUseSql::predicate('mm.connection_id') . "
                          )
                          OR EXISTS (
                              SELECT 1
                              FROM mediaserver_titles pt
                              WHERE pt.media_title_id = mt.id
                                AND ({$anyServerLinked})" . MediaServerWinningRow::inUsePredicate('pt') . "
                          )
                          OR EXISTS (
                              SELECT 1 FROM metadataprovider_titles mp
                              WHERE mp.media_title_id = mt.id
                                AND (mp.poster_path IS NOT NULL OR mp.backdrop_path IS NOT NULL OR mp.banner_path IS NOT NULL)
                                AND " . ConnectionInUseSql::predicate('mp.connection_id') . "
                          )
                          OR (mt.kind = :album_kind AND EXISTS (
                              SELECT 1 FROM media_items ci
                              INNER JOIN media_files cf ON cf.media_item_id = ci.id AND cf.deleted_at IS NULL
                              LEFT JOIN mediainfo_music_tags ct ON ct.media_file_id = cf.id
                              WHERE ci.media_title_id = mt.id
                                AND ((LOWER(cf.filename) IN (" . $coverNames->sql . ") AND cf.file_path = mt.title_path || '/' || cf.filename) OR ct.cover = 1)
                          ))
                      )
                    GROUP BY mt.id
                    {$pick}
                    LIMIT :lim
                ) picked
                INNER JOIN media_titles mt ON mt.id = picked.title_id
                LEFT JOIN mediamanager_titles mmt ON mmt.id = " . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . "
                {$order}";

        /** @var array<string, array{0: mixed, 1: int}> $bindings */
        $bindings = [':lim' => [$limit, SQLITE3_INTEGER], ':album_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]] + $coverNames->bindings + $this->toBindings($params);

        /* sql-identifier: the library predicate is built by libraryScope() over bound values, the media-server predicates are built from the service enum, and the order is one of two literals */
        $fetchResult = $reads->noted($this->runner->fetchAll($sql, $bindings, 'queryArtworkTitles', LogCategory::forClass(self::class)));
        if ($fetchResult->isFailure()) {
            return [];
        }

        $titles = [];
        foreach ($fetchResult->getValue() as $row) {
            $titles[] = [
                'id'               => RowCast::int($row['id'] ?? 0),
                'title'            => RowCast::string($row['title'] ?? ''),
                'title_path'       => RowCast::string($row['title_path'] ?? ''),
                'kind'             => RowCast::string($row['kind'] ?? ''),
                'added_at'         => isset($row['added_at']) ? RowCast::int($row['added_at']) : null,
                'media_manager_remote_id' => isset($row['remote_id']) ? RowCast::int($row['remote_id']) : null,
            ];
        }

        return $titles;
    }

    /**
     * Computes per-track-kind statistics.
     *
     * Video: codecs, the plain-column breakdowns and resolutions.
     * Audio / Text: language and codec breakdowns plus unique-language and
     *   unique-codec counts, and (audio) the channel/bitrate/service-kind sets.
     *
     * One grouped sweep per track table feeds all of it. See {@see queryTrackTuples()}.
     *
     * @param array<string, bool|float|int|string> $params
     * @return array<string, array<string, mixed>>
     */
    private function computeTrackStats(ReadFailures $reads, string $libCond, array $params, int $limit): array
    {
        return [
            'video' => $this->computeTrackStatsFor($reads, 'mediainfo_video_tracks', $libCond, $params, $limit),
            'audio' => $this->computeTrackStatsFor($reads, 'mediainfo_audio_tracks', $libCond, $params, $limit),
            'text'  => $this->computeTrackStatsFor($reads, 'mediainfo_text_tracks', $libCond, $params, $limit),
        ];
    }

    /**
     * Every statistic for one `mediainfo_*` table, folded out of a single grouped
     * sweep of it.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function computeTrackStatsFor(ReadFailures $reads, string $table, string $libCond, array $params, int $limit): array
    {
        $tuples = $this->queryTrackTuples($reads, $table, $libCond, $params);

        $total = 0;
        foreach ($tuples as $tuple) {
            $total += $tuple['count'];
        }

        $result = ['total' => $total];

        if ($table === 'mediainfo_video_tracks') {
            $result['codecs'] = $this->tallyFormats($tuples, $limit);
            foreach (self::TRACK_COLUMN_BREAKDOWNS[$table] as $listKey => $column) {
                $result[$listKey] = $this->tallyColumn($tuples, $column, $limit);
            }
            $result['resolutions'] = $this->tallyResolutions($tuples, $limit);

            return $result;
        }

        $result['languages'] = $this->tallyLanguages($tuples, $limit);
        $result['codecs'] = $this->tallyFormats($tuples, $limit);
        $result['unique_languages'] = $this->countDistinctNonNull($tuples, 'language_normalized');
        $result['unique_codecs'] = $this->countDistinctNonNull($tuples, 'format');

        foreach (self::TRACK_COLUMN_BREAKDOWNS[$table] as $listKey => $column) {
            $result[$listKey] = $this->tallyColumn($tuples, $column, $limit);
        }
        $result['service_kinds'] = $this->tallyServiceKinds($tuples, $limit);

        return $result;
    }

    /**
     * One grouped sweep of a `mediainfo_*` table: every column the payload breaks
     * down, grouped together, with the row count per distinct combination.
     *
     * Taken separately the dimensions cost one query each, fourteen for audio and eight
     * apiece for video and text, and each re-walks the same join from a `mediainfo_*` table
     * to media_files for the same scope. That join is the cost: on a large library
     * each of those queries measured within noise of the others whatever it grouped by.
     * Grouping on the whole tuple collapses them into one sweep whose result is small
     * enough to fold in PHP. Across all eleven libraries that is 10,000 video rows, 1,700
     * audio and 484 text, against hundreds of thousands of table rows in each.
     *
     * @param array<string, mixed> $params
     * @return list<array{count: int, values: array<string, mixed>}>
     */
    private function queryTrackTuples(ReadFailures $reads, string $table, string $libCond, array $params): array
    {
        $alias = $this->tableAlias($table);
        $columns = self::TRACK_TUPLE_COLUMNS[$table] ?? [];
        if ($alias === '' || $columns === []) {
            return [];
        }

        $selected = implode(', ', array_map(
            static fn(string $column): string => "{$alias}.\"{$column}\"",
            $columns,
        ));
        $grouped = $selected;
        if ($table === 'mediainfo_video_tracks') {
            // A cover image stored as a video track has no resolution, so the tally tells it apart.
            $columns[] = self::COVER_IMAGE_TUPLE_COLUMN;
            $cover = 'CASE WHEN ' . MainVideoStream::sqlCondition($alias) . ' THEN 0 ELSE 1 END';
            $selected .= ', ' . $cover . ' AS ' . self::COVER_IMAGE_TUPLE_COLUMN;
            $grouped .= ', ' . $cover;
        }

        $sql = "SELECT /* bulk-read-allow: one row per distinct track tuple, about 10,000 across eleven libraries */ {$selected}, COUNT(*) AS cnt
                FROM {$table} {$alias}
                INNER JOIN media_files mf ON mf.id = {$alias}.media_file_id
                WHERE {$libCond}mf.deleted_at IS NULL
                GROUP BY {$grouped}";

        /* sql-identifier: the table, alias and columns come from TRACK_TUPLE_COLUMNS, and the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll($sql, $this->toBindings($params), 'queryTrackTuples', LogCategory::forClass(self::class)));
        if ($fetchResult->isFailure()) {
            return [];
        }

        $tuples = [];
        foreach ($fetchResult->getValue() as $row) {
            $values = [];
            foreach ($columns as $column) {
                $values[$column] = $row[$column] ?? null;
            }
            $tuples[] = ['count' => RowCast::int($row['cnt'] ?? 0), 'values' => $values];
        }

        return $tuples;
    }

    /**
     * `GROUP BY format`, excluding NULL and keeping the empty string, as the codec query
     * does.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @return list<array{format: string, count: int}>
     */
    private function tallyFormats(array $tuples, int $limit): array
    {
        $rows = [];
        foreach ($this->tallyValues($tuples, 'format', false, $limit) as $entry) {
            /** @var string $format */
            $format = $entry['value'];
            $rows[] = ['format' => $format, 'count' => $entry['count']];
        }

        return $rows;
    }

    /**
     * `GROUP BY <column>` with the column query's `IS NOT NULL AND != ''` filter.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @return list<array{label: string, count: int}>
     */
    private function tallyColumn(array $tuples, string $column, int $limit): array
    {
        $rows = [];
        foreach ($this->tallyValues($tuples, $column, true, $limit) as $entry) {
            /** @var string $label */
            $label = $entry['value'];
            $rows[] = ['label' => $label, 'count' => $entry['count']];
        }

        return $rows;
    }

    /**
     * Tallies one tuple column into ranked `(value, count)` entries.
     *
     * `value` is the value SQLite handed back rather than a string. A REAL or NUMERIC
     * `mediainfo_*` column yields a float or an int, and the persisted payload carries
     * those raw types, so a frame-rate list holds `23.976` beside `25`. The grouping key is
     * the stringified value, which is the identity
     * {@see \App\Library\Statistics\LibraryStatisticsService::mergeList()} uses when
     * it merges these lists across libraries, and the first raw value seen for a key is
     * what is emitted, so the payload's types survive the grouping happening in PHP rather
     * than in SQL.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @param bool $skipEmpty whether a stringly-empty value is excluded (`!= ''`)
     * @return list<array{value: mixed, count: int}>
     */
    private function tallyValues(array $tuples, string $column, bool $skipEmpty, int $limit): array
    {
        /** @var array<array-key, int> $counts */
        $counts = [];
        /** @var array<array-key, mixed> $representatives */
        $representatives = [];

        foreach ($tuples as $tuple) {
            $value = $tuple['values'][$column] ?? null;
            if ($value === null) {
                continue;
            }
            $key = Cast::toString($value);
            if ($skipEmpty && $key === '') {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + $tuple['count'];
            if (!array_key_exists($key, $representatives)) {
                $representatives[$key] = $value;
            }
        }

        $entries = [];
        foreach ($this->rankCounts($counts, $limit, $representatives) as $key => $count) {
            $entries[] = ['value' => $representatives[$key], 'count' => $count];
        }

        return $entries;
    }

    /**
     * `GROUP BY language_normalized` with NULL folded into the `und` bucket, then
     * resolved to a display name.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @return list<array{language: string, language_code: string, count: int}>
     */
    private function tallyLanguages(array $tuples, int $limit): array
    {
        $counts = [];
        foreach ($tuples as $tuple) {
            $language = $tuple['values']['language_normalized'] ?? null;
            $key = $language === null ? 'und' : Cast::toString($language);
            $counts[$key] = ($counts[$key] ?? 0) + $tuple['count'];
        }

        $rows = [];
        foreach ($this->rankCounts($counts, $limit) as $code => $count) {
            $code = (string) $code;
            $rows[] = [
                'language' => $this->languageUtils->getNameFromIso2($code) ?? $code,
                // The raw language_normalized value behind the friendly name (or 'und' for
                // the NULL bucket). The panel filters on this: the display name is not the
                // filter's currency, and reverse-mapping it in the view would be lossy.
                'language_code' => $code,
                'count'         => $count,
            ];
        }

        return $rows;
    }

    /**
     * The distinct non-NULL values of one tuple column. It is the `COUNT(DISTINCT …)`
     * behind the unique-language and unique-codec numbers, without a query each.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     */
    private function countDistinctNonNull(array $tuples, string $column): int
    {
        $seen = [];
        foreach ($tuples as $tuple) {
            $value = $tuple['values'][$column] ?? null;
            if ($value !== null) {
                $seen[Cast::toString($value)] = true;
            }
        }

        return count($seen);
    }

    /**
     * The video streams' sizes collapsed to their {@see VideoResolution} labels, a cover image
     * left out.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @return list<array{label: string, count: int}>
     */
    private function tallyResolutions(array $tuples, int $limit): array
    {
        $labelCounts = [];
        foreach ($tuples as $tuple) {
            $width = $tuple['values']['width'] ?? null;
            $height = $tuple['values']['height'] ?? null;
            if ($width === null || $height === null || Cast::toInt($tuple['values'][self::COVER_IMAGE_TUPLE_COLUMN] ?? 0) === 1) {
                continue;
            }
            $label = VideoResolution::label(Cast::toInt($width), Cast::toInt($height), Cast::toFloatOrNull($tuple['values']['frame_rate'] ?? null));
            if ($label === null) {
                continue;
            }
            $labelCounts[$label] = ($labelCounts[$label] ?? 0) + $tuple['count'];
        }

        $rows = [];
        foreach ($this->rankCounts($labelCounts, $limit) as $label => $count) {
            $rows[] = ['label' => (string) $label, 'count' => $count];
        }

        return $rows;
    }

    /**
     * Service-kind abbreviations (space-separated in one column) expanded to labels,
     * plus the Default / Forced flag counts as rows of the same data set.
     *
     * @param list<array{count: int, values: array<string, mixed>}> $tuples
     * @return list<array{label: string, value: string, count: int}>
     */
    private function tallyServiceKinds(array $tuples, int $limit): array
    {
        $counts = [];
        $labels = [];
        $defaultCount = 0;
        $forcedCount = 0;

        foreach ($tuples as $tuple) {
            $count = $tuple['count'];
            $serviceKind = $tuple['values']['service_kind'] ?? null;
            if ($serviceKind !== null && Cast::toString($serviceKind) !== '') {
                foreach (ServiceKind::splitAbbreviations(Cast::toString($serviceKind)) as $abbreviation) {
                    $counts[$abbreviation] = ($counts[$abbreviation] ?? 0) + $count;
                    $labels[$abbreviation] = ServiceKind::label($abbreviation);
                }
            }
            if (Cast::toInt($tuple['values']['default'] ?? 0) === 1) {
                $defaultCount += $count;
            }
            if (Cast::toInt($tuple['values']['forced'] ?? 0) === 1) {
                $forcedCount += $count;
            }
        }

        if ($defaultCount > 0) {
            $counts['__default__'] = $defaultCount;
            $labels['__default__'] = 'Default';
        }
        if ($forcedCount > 0) {
            $counts['__forced__'] = $forcedCount;
            $labels['__forced__'] = 'Forced';
        }

        $rows = [];
        foreach ($this->rankCounts($counts, $limit, $labels) as $value => $count) {
            $rows[] = ['label' => $labels[$value], 'value' => (string) $value, 'count' => $count];
        }

        return $rows;
    }

    /**
     * Returns the SQL alias used for the given mediainfo_* table.
     */
    private function tableAlias(string $table): string
    {
        return match ($table) {
            'mediainfo_video_tracks' => 'mv',
            'mediainfo_audio_tracks' => 'ma',
            'mediainfo_text_tracks' => 'mt',
            default => '',
        };
    }

    /**
     * Every distinct value of one mediainfo_* expression, with its track count, over
     * the live files in scope. It is the single pass behind a format, column or language
     * breakdown.
     *
     * One pass is the point. A breakdown needs three numbers: the top values, how many
     * distinct values there are, and how many tracks the percentages are out of. Asking SQL
     * for each separately runs this join three times, and the join is the expensive part.
     * It visits `media_files` by rowid once per track, in an order uncorrelated with rowid,
     * so its working set is the whole table however large the page cache is. On a
     * 138,400-file library, video codecs read about 660 MB per request as three passes.
     *
     * Nothing is filtered or capped here, because the caller's own value predicate is what
     * separates a missing value from a present one and the totals count both. The group set
     * is small: the widest dimension on that library is `frame_rate` at 2,543 groups,
     * against a display cap of
     * {@see SettingsRegistry::LIBRARY_STATS_BREAKDOWN_MAX_ROWS}.
     *
     * $valueExpr is composed here from a fixed alias and a column name that reached us
     * through {@see computeBreakdown()}'s match arms, never from a request.
     *
     * @param array<string, mixed> $params
     * @return list<array{value: string|null, count: int}> Ordered count desc, value asc.
     */
    private function queryTrackValueGroups(ReadFailures $reads, string $table, string $valueExpr, string $libCond, array $params): array
    {
        $alias = $this->tableAlias($table);

        $sql = "SELECT /* bulk-read-allow: one row per distinct value, 2,543 at most on a 138,400-file library */ {$valueExpr} AS val, COUNT(*) AS cnt
                FROM {$table} {$alias}
                INNER JOIN media_files mf ON mf.id = {$alias}.media_file_id
                WHERE {$libCond}mf.deleted_at IS NULL
                GROUP BY {$valueExpr}
                ORDER BY cnt DESC, val ASC";

        /* sql-identifier: the table, alias and value expression come from this class's own maps, and the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll(
            $sql,
            $this->toBindings($params),
            'queryTrackValueGroups',
            LogCategory::forClass(self::class),
        ));
        if ($fetchResult->isFailure()) {
            return [];
        }

        $groups = [];
        foreach ($fetchResult->getValue() as $row) {
            $raw = $row['val'] ?? null;
            $groups[] = [
                // Not RowCast::nullableString(), because it trims and maps '' to null, and
                // both would be wrong here. The empty string is a value a format breakdown
                // reports and a column breakdown suppresses, so the two stay separable from
                // an absent value all the way to the caller.
                'value' => $raw === null ? null : (is_scalar($raw) ? (string) $raw : ''),
                'count' => RowCast::int($row['cnt'] ?? 0),
            ];
        }

        return $groups;
    }

    /**
     * The groups that carry a value, in the shape {@see toLabelCountRows()} reads.
     *
     * `$allowEmptyString` is the one place the breakdown families differ. A format
     * breakdown counts `''` as a format and a column breakdown does not, which is what
     * their own `COUNT(DISTINCT …)` statements encoded.
     *
     * @param list<array{value: string|null, count: int}> $groups
     * @return list<array{label: string, count: int}>
     */
    private static function groupsWithAValue(array $groups, bool $allowEmptyString): array
    {
        $out = [];
        foreach ($groups as $group) {
            $value = $group['value'];
            if ($value === null || (!$allowEmptyString && $value === '')) {
                continue;
            }
            $out[] = ['label' => $value, 'count' => $group['count']];
        }
        return $out;
    }

    /**
     * Tracks across every group, valued or not. It is the denominator a breakdown's
     * percentages are taken against, which a separate `COUNT(*)` would return.
     *
     * @param list<array{value: string|null, count: int}> $groups
     */
    private static function sumGroupCounts(array $groups): int
    {
        $total = 0;
        foreach ($groups as $group) {
            $total += $group['count'];
        }
        return $total;
    }

    /**
     * Resolution breakdown: queries the distinct sizes and frame rates of the video streams,
     * a cover image left out, resolves each to its {@see VideoResolution} label, and returns
     * capped (label, count) pairs.
     *
     * @param array<string, mixed> $params
     * @return list<array{label: string, count: int}>
     */
    private function queryResolutionBreakdown(ReadFailures $reads, string $libCond, array $params, int $limit): array
    {
        $sql = "SELECT /* bulk-read-allow: one row per distinct resolution */ mv.width, mv.height, mv.frame_rate, COUNT(*) AS cnt
                FROM mediainfo_video_tracks mv
                INNER JOIN media_files mf ON mf.id = mv.media_file_id
                WHERE {$libCond}mf.deleted_at IS NULL AND mv.width IS NOT NULL AND mv.height IS NOT NULL AND " . MainVideoStream::sqlCondition('mv') . "
                GROUP BY mv.width, mv.height, mv.frame_rate
                ORDER BY cnt DESC, mv.width ASC, mv.height ASC";

        /* sql-identifier: the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll($sql, $this->toBindings($params), 'queryResolutionBreakdown', LogCategory::forClass(self::class)));
        if ($fetchResult->isFailure()) {
            return [];
        }

        // Aggregate counts by resolved label in PHP.
        $labelCounts = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var array{width: int|null, height: int|null, frame_rate: float|int|null, cnt: int} $row */
            $label = VideoResolution::label($row['width'], $row['height'], $row['frame_rate'] === null ? null : (float) $row['frame_rate']) ?? VideoResolution::BELOW_EVERY_TIER;
            $labelCounts[$label] = ($labelCounts[$label] ?? 0) + (int) $row['cnt'];
        }

        // Sort desc after collapsing every width/height pair, then cap labels.
        arsort($labelCounts);
        $labelCounts = array_slice($labelCounts, 0, $limit, true);

        $rows = [];
        foreach ($labelCounts as $label => $cnt) {
            $rows[] = ['label' => $label, 'count' => $cnt];
        }

        return $rows;
    }

    /**
     * Service kind breakdown for a mediainfo_* table (audio or text).
     *
     * Queries all distinct non-null service_kind values, splits each
     * space-separated abbreviation string, tallies each individual
     * abbreviation, and expands to full labels via ServiceKind.
     * Also adds Default / Forced counts as rows in the same data set.
     *
     * @param array<string, mixed> $params
     * @return list<array{label: string, value: string, count: int}>
     */
    private function queryServiceKindBreakdown(ReadFailures $reads, string $table, string $libCond, array $params, int $limit): array
    {
        $alias = $this->tableAlias($table);

        // Get all distinct service_kind values.
        $sql = "SELECT /* bulk-read-allow: one row per distinct service kind */ {$alias}.service_kind, COUNT(*) AS cnt
                FROM {$table} {$alias}
                INNER JOIN media_files mf ON mf.id = {$alias}.media_file_id
                WHERE {$libCond}mf.deleted_at IS NULL AND {$alias}.service_kind IS NOT NULL AND {$alias}.service_kind != ''
                GROUP BY {$alias}.service_kind";

        /* sql-identifier: the table and alias come from this class's own maps, and the library predicate is built by libraryScope() over bound values */
        $fetchResult = $reads->noted($this->runner->fetchAll($sql, $this->toBindings($params), 'queryServiceKindBreakdown', LogCategory::forClass(self::class)));
        if ($fetchResult->isFailure()) {
            return [];
        }

        // Split space-separated abbreviations and retain the raw filter value.
        $counts = [];
        $labels = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var array{service_kind: string, cnt: int} $row */
            $cnt = (int) $row['cnt'];
            foreach (ServiceKind::splitAbbreviations($row['service_kind']) as $abbreviation) {
                $counts[$abbreviation] = ($counts[$abbreviation] ?? 0) + $cnt;
                $labels[$abbreviation] = ServiceKind::label($abbreviation);
            }
        }

        // Add Default / Forced counts.
        $defaultCount = $this->queryBoolCount($reads, $table, 'default', $libCond, $params);
        if ($defaultCount > 0) {
            $counts['__default__'] = $defaultCount;
            $labels['__default__'] = 'Default';
        }

        $forcedCount = $this->queryBoolCount($reads, $table, 'forced', $libCond, $params);
        if ($forcedCount > 0) {
            $counts['__forced__'] = $forcedCount;
            $labels['__forced__'] = 'Forced';
        }

        // Sort desc and cap at the requested limit.
        $rows = [];
        foreach ($this->rankCounts($counts, $limit, $labels) as $value => $count) {
            $rows[] = ['label' => $labels[$value], 'value' => (string) $value, 'count' => $count];
        }

        return $rows;
    }

    /**
     * Counts rows where a boolean column is TRUE (1).
     *
     * @param array<string, mixed> $params
     */
    private function queryBoolCount(ReadFailures $reads, string $table, string $column, string $libCond, array $params): int
    {
        $alias = $this->tableAlias($table);

        return $this->queryScalar(
            $reads,
            "SELECT COUNT(*) FROM {$table} {$alias}
             INNER JOIN media_files mf ON mf.id = {$alias}.media_file_id
             WHERE {$libCond}mf.deleted_at IS NULL AND {$alias}.\"{$column}\" = 1",
            $params,
        );
    }
}
