<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * The entry points of a media-server sync. Each picks the adapter of the connection type from
 * {@see MediaServerAdapters}, builds that adapter's options from the request, and hands the
 * pass to {@see MediaServerSyncPipeline}, which has the rules for the scope, the sweep and the
 * watermark.
 *
 * A sync outside a library scan, through {@see syncAll()}, {@see syncScopedForPaths()}, or
 * {@see syncConnection()}, then hands what it wrote to {@see MediaServerSyncStatistics}, which
 * refreshes the planner statistics of the tables it grew, as a scan does after its own media
 * server pass. A scan's pass, {@see syncForScan()}, leaves that to the scan.
 *
 * @phpstan-import-type MediaServerLibraryMark from MediaServerSyncPipeline
 */
// Not final: the sync task tests double it.
class MediaServerSync
{
    public function __construct(
        private readonly MediaServerSyncPipeline $pipeline,
        private readonly MediaServerAdapters     $adapters,
        private readonly LoggerInterface         $logger,
        private readonly ?MediaServerSyncStatistics $statistics = null,
    ) {}

    /**
     * Syncs every enabled connection of one media server type. Returns a per-connection stats
     * summary, which is empty when no connection of the type is enabled.
     *
     * @return array<string, MediaServerSyncStats>
     */
    public function syncAll(MediaServerService $service, MediaServerSyncRequest $request = new MediaServerSyncRequest()): array
    {
        $adapter = $this->adapterFor($service);
        if ($adapter === null) {
            return [];
        }

        $stats = $this->pipeline->syncAll($adapter, $service, $adapter->optionsFor($request), $request->sweep, $request->respectWatermark, $request->progress, $request->musicSections);
        $this->statistics?->afterSync($stats);

        return $stats;
    }

    /**
     * Syncs only the libraries that overlap a scan's touched paths, across every enabled
     * connection of one media server type. Each connection also reads its own titles from
     * `$request->pendingTitlePaths` and `$request->feedTitles`, and its walk heeds its own cover
     * in `$request->walkCovers`.
     *
     * @param list<string> $scopePaths
     * @return array<string, MediaServerSyncStats>
     */
    public function syncScopedForPaths(MediaServerService $service, array $scopePaths, MediaServerSyncRequest $request): array
    {
        $adapter = $this->adapterFor($service);
        if ($adapter === null) {
            return [];
        }

        $stats = $this->pipeline->syncScopedForPaths(
            $adapter,
            $service,
            $adapter->optionsFor($request),
            $scopePaths,
            $request->sweep,
            $request->respectWatermark,
            $request->progress,
            $request->musicSections,
            $request->deferredMerge,
            $request->pendingTitlePaths,
            $request->mayGoOn,
            $request->feedTitles,
            $request->walkCovers,
        );
        $this->statistics?->afterSync($stats);

        return $stats;
    }

    /**
     * A library scan's pass over one media server type, which is the one way a scan reads a
     * media server. `$paths` are the scan's own paths for the pass, inside the scan's fence, and
     * each connection also reads the owed reads `$owedReads` took for it and the paths `$fill`
     * owes it, kept inside the same fence, with its change feed's titles from
     * `$request->feedTitles`, kept inside it too. A fence over selected paths never lets the pass
     * walk, probe, or count a library, as {@see MediaServerSyncPipeline::syncScopedForPaths()}
     * says. `$request->pendingTitlePaths` is not read, because the owed reads come from
     * `$owedReads` and `$fill`.
     *
     * @return array<string, MediaServerSyncStats>
     */
    public function syncForScan(MediaServerService $service, ScanPaths $paths, MediaServerSyncRequest $request, MediaServerOwedReadBatch $owedReads, MediaServerScanFill $fill): array
    {
        return $this->syncForScanReading($service, $paths, $request, self::pendingTitlePaths($service, $owedReads, $fill, $paths->fence));
    }

    /**
     * The pass {@see syncForScan()} makes, with the owed titles each connection reads already
     * resolved by {@see pendingTitlePaths()}, which is how a wave 2 lane reads them, because the
     * owed reads and the fills are the scanning process's record. Each connection's titles are
     * kept inside the fence of `$paths` again.
     *
     * @param array<string, list<string>> $pendingTitlePaths
     * @return array<string, MediaServerSyncStats>
     */
    public function syncForScanReading(MediaServerService $service, ScanPaths $paths, MediaServerSyncRequest $request, array $pendingTitlePaths): array
    {
        $adapter = $this->adapterFor($service);
        if ($adapter === null) {
            return [];
        }
        $pendingTitlePaths = array_filter(
            array_map($paths->fence->keep(...), $pendingTitlePaths),
            static fn(array $titlePaths): bool => $titlePaths !== [],
        );

        return $this->pipeline->syncScopedForPaths(
            $adapter,
            $service,
            $adapter->optionsFor($request),
            $paths->paths,
            $request->sweep,
            $request->respectWatermark,
            $request->progress,
            $request->musicSections,
            $request->deferredMerge,
            $pendingTitlePaths,
            $request->mayGoOn,
            $request->feedTitles,
            $request->walkCovers,
            $paths->fence,
        );
    }

    /**
     * The titles each connection of the service reads for the owed reads a scan took and the
     * libraries it fills, keyed by config key, kept inside the scan's fence. Each list joins only
     * its own connection's scope, so a server added after a library's first scan fills that
     * library and no other server reads it again.
     *
     * @return array<string, list<string>>
     */
    public static function pendingTitlePaths(MediaServerService $service, MediaServerOwedReadBatch $owedReads, MediaServerScanFill $fill, ScanFence $fence): array
    {
        $paths = $owedReads->titlePathsByConnection($service);
        foreach ($fill->scopePathsFor($service) as $key => $fillPaths) {
            $paths[$key] = array_values(array_unique([...($paths[$key] ?? []), ...$fillPaths]));
        }
        $kept = [];
        foreach ($paths as $key => $connectionPaths) {
            $inside = $fence->keep($connectionPaths);
            if ($inside !== []) {
                $kept[$key] = $inside;
            }
        }

        return $kept;
    }

    /**
     * Walks one connection, limited to the libraries that overlap `$scopePaths` when it is
     * not null.
     *
     * @param list<string>|null $scopePaths
     */
    public function syncConnection(Connection $connection, MediaServerSyncRequest $request = new MediaServerSyncRequest(), ?array $scopePaths = null): MediaServerSyncStats
    {
        $service = MediaServerService::tryFrom($connection->type);
        if ($service === null) {
            $this->logger->error('Connection ' . $connection->id . ' has type "' . $connection->type . '", which no media server sync supports.', LogCategory::forClass(self::class));
        }
        $adapter = $service === null ? null : $this->adapterFor($service);
        if ($adapter === null) {
            $stats = new MediaServerSyncStats();
            $stats->incrementPagesFailed();
            return $stats;
        }

        $stats = $this->pipeline->syncConnection(
            $adapter,
            $connection,
            $adapter->optionsFor($request),
            $scopePaths,
            $request->sweep,
            $request->respectWatermark,
            $request->progress,
            $request->musicSections,
            $request->deferredMerge,
            $request->mayGoOn,
            cover: $request->walkCovers[$connection->id] ?? null,
        );
        $this->statistics?->afterSync([$stats]);

        return $stats;
    }

    /**
     * Each library of the connection that holds one of `$titlePaths`, with its freshness mark
     * and the paths it holds, or null when the server could not say. See
     * {@see MediaServerSyncPipeline::libraryMarks()}.
     *
     * @param list<string> $titlePaths
     * @return array<string, MediaServerLibraryMark>|null
     */
    public function libraryMarks(Connection $connection, array $titlePaths): ?array
    {
        $service = MediaServerService::tryFrom($connection->type);
        $adapter = $service === null ? null : $this->adapterFor($service);

        return $adapter === null ? null : $this->pipeline->libraryMarks($adapter, $connection, $titlePaths);
    }

    /**
     * The adapter of the type, typed to take any options. Every caller hands it only the
     * options it built itself with `optionsFor()`, which keeps each adapter on its own types.
     *
     * @return MediaServerSyncAdapter<object, object>|null
     * @phpstan-ignore return.unusedType (the same binding, seen from the declaration)
     */
    private function adapterFor(MediaServerService $service): ?MediaServerSyncAdapter
    {
        $adapter = $this->adapters->forType($service->value);
        if ($adapter === null) {
            $this->logger->error('No sync adapter serves ' . LogText::name($service->label()) . '.', LogCategory::forClass(self::class));
        }

        // @phpstan-ignore return.type (PHPStan cannot bind the options type of an adapter read from the registry's <*, *>)
        return $adapter;
    }
}
