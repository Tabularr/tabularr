<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * The public surface of the library statistics domain: decides whether to serve a
 * cached payload, recompute one, or aggregate several, and merges per-library
 * payloads into the "all libraries" view.
 *
 * It orchestrates only. {@see LibraryStatisticsCalculator} owns the queries and
 * {@see LibraryStatisticsCache} owns the persistence and staleness rules. This class
 * holds no run state, and the TTL arrives per call, because under FrankenPHP worker
 * mode an instance outlives the request that configured it.
 *
 * @see \Tests\Unit\Library\Statistics\LibraryStatisticsPayloadTest for the pinned
 *      payload contract these three classes must preserve between them.
 *
 * Not final, because the library controllers depend on this surface and their unit
 * tests double it. A class this repository only ever builds for real is final.
 */
class LibraryStatisticsService
{
    /**
     * Keys under video/audio/text holding list<array{...}> that the aggregator
     * merges and re-sorts. They describe how computed payloads are merged, which is
     * this class's job. The calculator never reads them.
     *
     * @var string[]
     */
    private const array VIDEO_LIST_KEYS = ['codecs', 'format_profiles', 'format_levels', 'display_aspect_ratios', 'frame_rates', 'colour_primaries', 'resolutions'];
    private const array AUDIO_LIST_KEYS = ['languages', 'codecs', 'format_commercials', 'channels', 'channel_layouts', 'bit_rate_modes', 'bit_depths', 'sampling_rates', 'service_kinds'];
    private const array TEXT_LIST_KEYS = ['languages', 'codecs', 'service_kinds'];
    private const array TITLE_LIST_KEYS = ['kinds', 'statuses', 'certifications', 'original_languages', 'release_years', 'studios', 'genres'];

    public function __construct(
        private readonly LoggerInterface             $logger,
        private readonly LibraryStatisticsCalculator $calculator,
        private readonly LibraryStatisticsCache      $cache,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Returns stats for one library, or for all libraries when $libraryId is null.
     *
     * Single-library stats are cached in `runtime.cache_library_statistics`, and a stale or missing
     * cache is recomputed. "All libraries" aggregates from the individual library caches
     * instead of running live queries.
     *
     * When $allowStale is true the method returns whatever is cached, past its TTL or not,
     * and marks the result with '_is_stale' => true so the caller can trigger a background
     * refresh. With no cache at all it returns an empty array with '_is_stale' => true, so
     * the page still renders.
     *
     * $ttlSeconds is a required per-call argument rather than instance state. It comes from
     * the `ui.library_stats_ttl_minutes` setting the panel re-reads on every request, and a
     * long-lived worker must not carry one request's choice into the next. It carries no
     * default, so the caller states the TTL rather than inheriting an unseen one.
     *
     * @return Result<array<mixed>>
     */
    public function getStats(?int $libraryId, bool $allowStale, int $ttlSeconds): Result
    {
        $this->logger->debug('getStats: libraryId=' . ($libraryId ?? 'ALL') . ' allowStale=' . ($allowStale ? '1' : '0'), LogCategory::forClass(self::class));

        if ($libraryId !== null) {
            $cached = $this->cache->load($libraryId, $ttlSeconds);
            if ($cached !== null) {
                return Result::successWithArray($cached, 'Stats loaded from cache lib=' . $libraryId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            if ($allowStale) {
                $stale = $this->cache->loadRaw($libraryId);
                if ($stale !== null) {
                    $stale['_is_stale'] = true;
                    return Result::successWithArray($stale, 'Stale stats served lib=' . $libraryId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
                return Result::successWithArray(['_is_stale' => true], 'No cache yet lib=' . $libraryId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            $stats = $this->calculator->computeLibraryStats($libraryId);
            if ($stats === null) {
                return Result::databaseFailure('The statistics of library ' . $libraryId . ' could not be read.')->withCategory(LogCategory::forClass(self::class));
            }
            $this->cache->save($libraryId, $stats)->log($this->resultHandler, __METHOD__);
            return Result::successWithArray($stats, 'Stats computed lib=' . $libraryId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // "All libraries" aggregates from the per-library caches, warming each as needed.
        $libraryIds = $this->calculator->getAllLibraryIds();
        if ($libraryIds === []) {
            if ($allowStale) {
                // Empty, and not stale. There is nothing to compute and nowhere to put a
                // result, because the payload belongs to a library, so with no
                // library rows a stats run has no cache to warm and this state can never
                // become fresh. Reporting it stale feeds the panel's spinner, the one-shot
                // compute POST and the libraryStatsReady push into a loop that launches a
                // stats worker every 170 ms for as long as /media stays open.
                return Result::successWithArray([], 'No libraries — empty stats, nothing to compute', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $stats = $this->calculator->computeStats(null);
            return Result::successWithArray($stats, 'Stats computed live (no libraries)', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $stats = $this->aggregateFromCaches($libraryIds, $allowStale, $ttlSeconds);
        return Result::successWithArray($stats, 'Stats aggregated from ' . count($libraryIds) . ' library caches', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The libraries a whole-library run will compute, in the order it will do them.
     *
     * Exposed so a caller can declare a progress stage per library before the work
     * starts. A checklist can only say what has not happened yet if the list is known
     * in advance.
     *
     * @return list<int>
     */
    public function statisticsLibraryIds(): array
    {
        return array_values($this->calculator->getAllLibraryIds());
    }

    /**
     * Computes stats for one library, or for all libraries when $libraryId is null, saves
     * the cache, and returns the computed stats array. It is meant for system-task callers,
     * so the work happens in a subprocess instead of blocking a web request.
     *
     * For all libraries it warms every individual library's cache and returns the aggregate
     * built from them, which is the view getStats(null) serves the next web request.
     * Aggregating here costs nothing, because the caches it reads were written moments ago
     * in the loop below.
     *
     * @param ?\Closure(): bool $shouldStop Stops between libraries without aggregating partial work.
     * @param ?\Closure(int $completed, int $total, int $libraryId, bool $saved): void $onProgress
     *        Called after each library is processed, the one library of a single-library
     *        computation included. Receives (completedCount, totalCount, libraryId, saved) so the
     *        caller can derive a percentage and check off the library that just finished, or say
     *        that its statistics could not be read or saved, in which case the figures it had
     *        before are kept.
     *
     * @return array<string, mixed>
     */
    public function computeAndSave(?int $libraryId, ?\Closure $onProgress = null, ?\Closure $shouldStop = null): array
    {
        if ($libraryId !== null) {
            $stats = $this->calculator->computeLibraryStats($libraryId);
            $saved = $stats !== null && $this->cache->save($libraryId, $stats)->log($this->resultHandler, __METHOD__)->isSuccess();
            if ($onProgress !== null) {
                $onProgress(1, 1, $libraryId, $saved);
            }

            return $stats ?? [];
        }

        // Warm all individual library caches so getStats(null) aggregates instantly.
        $libraryIds = $this->statisticsLibraryIds();
        $total = count($libraryIds);
        $completed = 0;
        foreach ($libraryIds as $id) {
            if ($shouldStop !== null && $shouldStop()) {
                return [];
            }
            // A library whose statistics could not be read keeps the figures it had, because
            // saving what a failed read left would show its files and titles as zero.
            $libStats = $this->calculator->computeLibraryStats($id);
            $saved = $libStats !== null && $this->cache->save($id, $libStats)->log($this->resultHandler, __METHOD__)->isSuccess();
            $completed++;
            if ($onProgress !== null) {
                // The id is the third argument, so a two-parameter callback still works
                // and a caller keeping a stage per library can check off the right row
                // instead of inferring it from a position in a count.
                $onProgress($completed, $total, $id, $saved);
            }
        }

        if ($libraryIds === []) {
            return [];
        }

        // allowStale with TTL 0 reads back the payloads just saved and never recomputes
        // one. A TTL here would be a second opinion on freshness for rows this method
        // wrote itself, and `ui.library_stats_ttl_minutes` is the panel's setting rather
        // than this task's.
        $aggregate = $this->aggregateFromCaches($libraryIds, true, 0);
        unset($aggregate['_is_stale']);

        return $aggregate;
    }

    /**
     * Aggregates stats from the per-library caches, warming any stale or missing cache on
     * the way. Additive fields are summed, format maps and growth periods are merged, the
     * shelf is the newest titles across every library by their added date, and the backdrop
     * pool is a random draw from every library's pool. `libraries` keeps each library's
     * figures and monthly growth, for the drawer's Libraries list and what each one added.
     *
     * @param int[] $libraryIds
     * @return array<string, mixed>
     */
    private function aggregateFromCaches(array $libraryIds, bool $allowStale, int $ttlSeconds): array
    {
        $anyStale = false;
        $allStats = [];
        foreach ($libraryIds as $id) {
            $r = $this->getStats($id, $allowStale, $ttlSeconds);
            if ($r->isSuccess()) {
                $data = $r->getValue();
                if (!empty($data['_is_stale'])) {
                    $anyStale = true;
                    unset($data['_is_stale']);
                }
                if ($data !== []) {
                    $allStats[$id] = $data;
                }
            }
        }

        if ($allStats === []) {
            $empty = $allowStale ? [] : $this->calculator->computeStats(null);
            if ($anyStale) {
                $empty['_is_stale'] = true;
            }
            return $empty;
        }

        $titleCount = 0;
        $fileCount = 0;
        $folderCount = 0;
        $totalSizeBytes = 0;
        $recentlyAdded30d = 0;
        $recentlyAddedTitleCount30d = 0;
        $enrichableFileCount = 0;
        $missingMediaInfo = 0;
        $missingMediaManagerTitleCount = 0;
        /** @var array<string, array<string, mixed>> $mediaServerCoverage */
        $mediaServerCoverage = [];
        /** @var array<string, array<string, mixed>> $mediaManagerCoverage */
        $mediaManagerCoverage = [];
        /** @var array<string, array<string, array<string, mixed>>> $metadataProviderCoverage */
        $metadataProviderCoverage = [];
        $titlesWithSubs = 0;
        $categoryStats = [];
        $trackStats = [];
        $titleStats = [];
        $sizeDistribution = [];
        $largestFileSizeBytes = 0;
        $recentTitles = [];
        $backdropTitles = [];
        /** @var array<string, array{0: int, 1: int, 2: int}> $growthWeeks */
        $growthWeeks = [];
        /** @var array<string, array{0: int, 1: int, 2: int}> $growthMonths */
        $growthMonths = [];
        $libraries = [];
        $undatedTitleCount = 0;
        $undatedFileCount = 0;
        $recentlyAddedSince = null;
        $oldestComputedAt = null;

        foreach ($allStats as $libraryId => $s) {
            /** @var array{
             *     title_count: int, file_count: int, folder_count: int, total_size_bytes: int,
             *     largest_file_size_bytes: int, recently_added_30d: int,
             *     recently_added_title_count_30d: int, enrichable_file_count: int, missing_mediainfo_count: int,
             *     missing_media_manager_title_count: int,
             *     titles_with_subs: int,
             *     size_distribution: list<array{key: string, label: string, min: int, max: int|null, file_count: int, total_size_bytes: int}>,
             *     title_stats: array<string, list<array{label: string, value: string, count: int}>>,
             *     category_stats: array<string, array{count: int, top10: array<string, int>}>,
             *     track_stats: array{video?: array{total: int, codecs: list<array{format: string, count: int}>}, audio?: array{total: int, languages: list<array{language: string, language_code?: string, count: int}>, codecs: list<array{format: string, count: int}>, unique_languages: int, unique_codecs: int}, text?: array{total: int, languages: list<array{language: string, language_code?: string, count: int}>, codecs: list<array{format: string, count: int}>, unique_languages: int, unique_codecs: int}},
             *     recently_added_titles: array<int, array<string, mixed>>, computed_at: string,
             *     backdrop_titles?: array<int, array<string, mixed>>,
             *     growth_weeks?: array<string, array<int, int>>, growth_months?: array<string, array<int, int>>,
             *     recently_added_since?: int,
             *     undated_title_count?: int, undated_file_count?: int
             * } $s */
            $titleCount += (int) ($s['title_count'] ?? 0);
            $fileCount += (int) ($s['file_count'] ?? 0);
            $folderCount += (int) ($s['folder_count'] ?? 0);
            $totalSizeBytes += (int) ($s['total_size_bytes'] ?? 0);
            $recentlyAdded30d += (int) ($s['recently_added_30d'] ?? 0);
            $recentlyAddedTitleCount30d += (int) ($s['recently_added_title_count_30d'] ?? 0);
            $enrichableFileCount += (int) ($s['enrichable_file_count'] ?? 0);
            $missingMediaInfo += (int) ($s['missing_mediainfo_count'] ?? 0);
            $missingMediaManagerTitleCount += (int) ($s['missing_media_manager_title_count'] ?? 0);
            $titlesWithSubs += (int) ($s['titles_with_subs'] ?? 0);
            $largestFileSizeBytes = max($largestFileSizeBytes, (int) ($s['largest_file_size_bytes'] ?? 0));
            // Coverage maps sum entry-wise. A library holding no titles of a service's
            // kind contributes no entry for it, which keeps a movies-only "All libraries"
            // view from growing an all-zero Sonarr row.
            $this->mergeCoverage($mediaServerCoverage, $s['media_server_coverage'] ?? null);
            $this->mergeCoverage($mediaManagerCoverage, $s['media_manager_coverage'] ?? null);
            $this->mergeProviderCoverage($metadataProviderCoverage, $s['metadata_provider_coverage'] ?? null);

            $libTitleStats = is_array($s['title_stats'] ?? null) ? $s['title_stats'] : [];
            foreach (self::TITLE_LIST_KEYS as $listKey) {
                $this->mergeList($titleStats, $listKey, $libTitleStats[$listKey] ?? [], 'value');
            }

            foreach ((array) ($s['size_distribution'] ?? []) as $bucket) {
                if (!is_array($bucket)) {
                    continue;
                }
                $key = Cast::toString($bucket['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                if (!isset($sizeDistribution[$key])) {
                    $sizeDistribution[$key] = [
                        'key' => $key,
                        'label' => Cast::toString($bucket['label'] ?? ''),
                        'min' => Cast::toInt($bucket['min'] ?? 0),
                        'max' => isset($bucket['max']) ? Cast::toInt($bucket['max']) : null,
                        'file_count' => 0,
                        'total_size_bytes' => 0,
                    ];
                }
                $sizeDistribution[$key]['file_count'] += Cast::toInt($bucket['file_count'] ?? 0);
                $sizeDistribution[$key]['total_size_bytes'] += Cast::toInt($bucket['total_size_bytes'] ?? 0);
            }

            // Merge per-category counts and top-N extension maps.
            foreach ((array) ($s['category_stats'] ?? []) as $cat => $catData) {
                if (!isset($categoryStats[$cat])) {
                    $categoryStats[$cat] = ['count' => 0, 'top10' => []];
                }
                $categoryStats[$cat]['count'] += (int) ($catData['count'] ?? 0);
                foreach ((array) ($catData['top10'] ?? []) as $ext => $cnt) {
                    $key = (string) $ext;
                    $categoryStats[$cat]['top10'][$key] = ($categoryStats[$cat]['top10'][$key] ?? 0) + (int) $cnt;
                }
            }

            // Merge track stats for video, audio and text.
            $libTrackStats = is_array($s['track_stats'] ?? null) ? $s['track_stats'] : [];
            foreach (['video', 'audio', 'text'] as $trackKind) {
                $libKind = $libTrackStats[$trackKind] ?? [];
                if (!isset($trackStats[$trackKind])) {
                    $trackStats[$trackKind] = ['total' => 0];
                }
                $trackStats[$trackKind]['total'] = Cast::toInt($trackStats[$trackKind]['total']) + Cast::toInt($libKind['total'] ?? 0);

                // Merge every list-typed key for this track kind.
                $listKeys = match ($trackKind) {
                    'video' => self::VIDEO_LIST_KEYS,
                    'audio' => self::AUDIO_LIST_KEYS,
                    'text' => self::TEXT_LIST_KEYS,
                };
                foreach ($listKeys as $listKey) {
                    $mergeKeyCol = match ($listKey) {
                        'languages' => 'language',
                        'codecs' => 'format',
                        default => 'label',
                    };
                    $this->mergeList($trackStats[$trackKind], $listKey, $libKind[$listKey] ?? [], $mergeKeyCol);
                }

                // Unique counts, for audio and text only.
                if ($trackKind !== 'video') {
                    if (!isset($trackStats[$trackKind]['unique_languages'])) {
                        $trackStats[$trackKind]['unique_languages'] = 0;
                    }
                    if (!isset($trackStats[$trackKind]['unique_codecs'])) {
                        $trackStats[$trackKind]['unique_codecs'] = 0;
                    }
                    $trackStats[$trackKind]['unique_languages'] = Cast::toInt($trackStats[$trackKind]['unique_languages']) + Cast::toInt($libKind['unique_languages'] ?? 0);
                    $trackStats[$trackKind]['unique_codecs'] = Cast::toInt($trackStats[$trackKind]['unique_codecs']) + Cast::toInt($libKind['unique_codecs'] ?? 0);
                }
            }

            $libTitles = is_array($s['recently_added_titles'] ?? null) ? $s['recently_added_titles'] : [];
            foreach ($libTitles as $title) {
                $recentTitles[] = $title;
            }
            foreach ((array) ($s['backdrop_titles'] ?? []) as $title) {
                $backdropTitles[] = $title;
            }

            $this->mergeGrowth($growthWeeks, $s['growth_weeks'] ?? null);
            $libraryMonths = [];
            $this->mergeGrowth($libraryMonths, $s['growth_months'] ?? null);
            $this->mergeGrowth($growthMonths, $libraryMonths);
            $libraries[] = [
                'library_id'       => $libraryId,
                'title_count'      => (int) ($s['title_count'] ?? 0),
                'file_count'       => (int) ($s['file_count'] ?? 0),
                'total_size_bytes' => (int) ($s['total_size_bytes'] ?? 0),
                'growth_months'    => $libraryMonths,
            ];
            $undatedTitleCount += Cast::toInt($s['undated_title_count'] ?? 0);
            $undatedFileCount += Cast::toInt($s['undated_file_count'] ?? 0);
            // Each library counted its 30 days back from its own run, so the merged window
            // starts at the earliest of them.
            $since = Cast::toInt($s['recently_added_since'] ?? 0);
            if ($since > 0 && ($recentlyAddedSince === null || $since < $recentlyAddedSince)) {
                $recentlyAddedSince = $since;
            }

            $computedAt = (string) ($s['computed_at'] ?? '');
            if ($computedAt !== '') {
                $ts = (int) strtotime($computedAt);
                if ($oldestComputedAt === null || $ts < (int) strtotime($oldestComputedAt)) {
                    $oldestComputedAt = $computedAt;
                }
            }
        }

        // Re-sort merged top10 maps and retain the stored payload cap.
        foreach ($categoryStats as &$catData) {
            arsort($catData['top10']);
            $catData['top10'] = array_slice($catData['top10'], 0, LibraryStatisticsCalculator::STORE_N, true);
        }
        unset($catData);

        // Re-sort merged track stat lists and retain the stored payload cap.
        foreach (['video', 'audio', 'text'] as $trackKind) {
            $listKeys = match ($trackKind) {
                'video' => self::VIDEO_LIST_KEYS,
                'audio' => self::AUDIO_LIST_KEYS,
                'text' => self::TEXT_LIST_KEYS,
            };
            foreach ($listKeys as $listKey) {
                $this->sortAndCap($trackStats[$trackKind], $listKey);
            }
        }

        foreach (self::TITLE_LIST_KEYS as $listKey) {
            $this->sortAndCap($titleStats, $listKey);
        }

        // Each library's list is newest first, and the merge orders them all by added date.
        usort($recentTitles, static fn(mixed $a, mixed $b): int
            => Cast::toInt(((array) $b)['added_at'] ?? 0) <=> Cast::toInt(((array) $a)['added_at'] ?? 0));
        $recentTitles = array_slice($recentTitles, 0, LibraryStatisticsCalculator::SHELF_N);
        shuffle($backdropTitles);
        $backdropTitles = array_slice($backdropTitles, 0, LibraryStatisticsCalculator::BACKDROP_CANDIDATES_N);
        ksort($growthWeeks);
        ksort($growthMonths);

        $subtitleCoveragePct = $titleCount > 0
            ? (int) round(($titlesWithSubs / $titleCount) * 100)
            : 0;

        $result = [
            'computed_at'                 => $oldestComputedAt ?? date('c'),
            'title_count'                 => $titleCount,
            'file_count'                  => $fileCount,
            'folder_count'                => $folderCount,
            'total_size_bytes'            => $totalSizeBytes,
            'average_file_size_bytes'     => $fileCount > 0 ? (int) round($totalSizeBytes / $fileCount) : 0,
            'largest_file_size_bytes'     => $largestFileSizeBytes,
            'size_distribution'           => array_values($sizeDistribution),
            'title_stats'                 => $titleStats,
            'category_stats'              => $categoryStats,
            'track_stats'                 => $trackStats,
            'subtitle_coverage_pct'       => $subtitleCoveragePct,
            'titles_with_subs'            => $titlesWithSubs,
            'recently_added_30d'          => $recentlyAdded30d,
            'recently_added_title_count_30d' => $recentlyAddedTitleCount30d,
            'recently_added_since'        => $recentlyAddedSince ?? 0,
            'growth_weeks'                => $growthWeeks,
            'growth_months'               => $growthMonths,
            'libraries'                   => $libraries,
            'undated_title_count'         => $undatedTitleCount,
            'undated_file_count'          => $undatedFileCount,
            'enrichable_file_count'       => $enrichableFileCount,
            'missing_mediainfo_count'     => $missingMediaInfo,
            'missing_media_manager_title_count' => $missingMediaManagerTitleCount,
            'media_server_coverage'       => $mediaServerCoverage,
            'media_manager_coverage'      => $mediaManagerCoverage,
            'metadata_provider_coverage'  => $metadataProviderCoverage,
            'recently_added_titles'       => $recentTitles,
            'backdrop_titles'             => $backdropTitles,
        ];
        if ($anyStale) {
            $result['_is_stale'] = true;
        }
        return $result;
    }

    /**
     * Adds one library's `{period: [titles, files, bytes]}` growth map into a running map. A
     * cached payload is `mixed` until read, so a malformed map adds nothing.
     *
     * @param array<string, array{0: int, 1: int, 2: int}> $target
     */
    private function mergeGrowth(array &$target, mixed $source): void
    {
        if (!is_array($source)) {
            return;
        }
        foreach ($source as $period => $counts) {
            $counts = is_array($counts) ? $counts : [];
            $target[(string) $period] ??= [0, 0, 0];
            foreach ([0, 1, 2] as $slot) {
                $target[(string) $period][$slot] += Cast::toInt($counts[$slot] ?? 0);
            }
        }
    }

    /**
     * Accumulates one library's `{service|type: {total, linked, …}}` coverage map into the
     * running all-libraries map, summing `total` and `linked` and carrying any other key
     * such as `kind` through from the first library that reports the entry.
     *
     * `$source` comes out of a cached payload, so it is `mixed` until proven otherwise. A
     * blob written before these keys existed contributes nothing, and the panel falls back
     * to the legacy aggregate rows until the stats are recomputed.
     *
     * @param array<string, array<string, mixed>> $target modified in place
     */
    private function mergeCoverage(array &$target, mixed $source): void
    {
        if (!is_array($source)) {
            return;
        }

        foreach ($source as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                continue;
            }
            $existing = $target[$key] ?? [];

            // Non-numeric fields such as `kind` come from whichever library reported the
            // entry first. They describe the service rather than the library.
            /** @var array<string, mixed> $merged */
            $merged = [];
            foreach ($existing === [] ? $entry : $existing as $field => $value) {
                if (is_string($field)) {
                    $merged[$field] = $value;
                }
            }
            $merged['total'] = Cast::toInt($existing['total'] ?? 0) + Cast::toInt($entry['total'] ?? 0);
            $merged['linked'] = Cast::toInt($existing['linked'] ?? 0) + Cast::toInt($entry['linked'] ?? 0);
            $target[$key] = $merged;
        }
    }

    /**
     * Accumulates one library's `{type: {kind: {total, linked}}}` metadata provider coverage into
     * the running all-libraries map, summing each kind of each provider type, so TMDB over a
     * Movies and a Series library holds both kinds and the panel picks those the settings name.
     *
     * @param array<string, array<string, array<string, mixed>>> $target modified in place
     */
    private function mergeProviderCoverage(array &$target, mixed $source): void
    {
        if (!is_array($source)) {
            return;
        }

        foreach ($source as $type => $byKind) {
            if (!is_string($type)) {
                continue;
            }
            $merged = $target[$type] ?? [];
            $this->mergeCoverage($merged, $byKind);
            $target[$type] = $merged;
        }
    }

    /**
     * Merges entries from $source into the list at $container[$listKey], keyed by
     * $keyColumn. Counts accumulate when the key already exists.
     *
     * @param array<string, mixed> $container modified in place
     * @param string $listKey
     * @param list<array<string, mixed>> $source
     */
    private function mergeList(array &$container, string $listKey, array $source, string $keyColumn): void
    {
        if (!isset($container[$listKey])) {
            $container[$listKey] = [];
        }
        /** @var list<array<string, mixed>> $target */
        $target = &$container[$listKey];

        /** @var array<string, int> $targetIndex */
        $targetIndex = [];
        foreach ($target as $index => $existing) {
            $targetIndex[Cast::toString($existing[$keyColumn] ?? '')] = $index;
        }

        foreach ($source as $entry) {
            $key = Cast::toString($entry[$keyColumn] ?? '');
            $count = Cast::toInt($entry['count'] ?? 0);
            if (array_key_exists($key, $targetIndex)) {
                $existingIndex = $targetIndex[$key];
                $target[$existingIndex]['count'] = Cast::toInt($target[$existingIndex]['count']) + $count;
                continue;
            }

            $target[] = $entry;
            $targetIndex[$key] = count($target) - 1;
        }
    }

    /**
     * Sorts a list by count desc and caps at STORE_N, updating $container[$listKey] in place.
     *
     * @param array<string, mixed> $container modified in place
     */
    private function sortAndCap(array &$container, string $listKey): void
    {
        if (!isset($container[$listKey])) {
            $container[$listKey] = [];
            return;
        }
        /** @var list<array{count: int}> $list */
        $list = &$container[$listKey];
        uasort(
            $list,
            static fn(array $a, array $b): int => $b['count'] <=> $a['count'],
        );
        $container[$listKey] = array_values(array_slice($list, 0, LibraryStatisticsCalculator::STORE_N));
    }
}
