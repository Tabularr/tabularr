<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\ResultHandler;
use App\MediaServer\FolderWatchStatusStore;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;

/**
 * The media servers Tabularr can read, and which of them a timed read can confirm a change on.
 *
 * {@see MediaServerOwedReads} goes by it to record and to read, and {@see RenamedSeriesReads} to say
 * on a page when a server is read again. It asks no server and sends nothing, so a page can take it
 * where it cannot take the first, which reaches the requests for library scans.
 *
 * @phpstan-type ReadableServer = array{service: MediaServerService, label: string, key: string, scanRequests: ScanRequests, watchStatus: FolderWatchStatus, connection: Connection}
 */
class ReadableMediaServers
{
    public function __construct(
        private readonly MediaServerOwedReadRepository $repository,
        private readonly MediaServerUnmatchedSyncRepository $unmatchedSyncs,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly FolderWatchStatusStore $folderWatchStatus,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Every enabled media-server connection the no-match check does not hold, by its
     * `connections`-table id.
     *
     * @return array<int, ReadableServer>
     */
    public function byId(): array
    {
        $held = $this->unmatchedSyncs->listMisses()->log($this->resultHandler, __METHOD__);
        $heldKeys = $held->isSuccess() ? $held->getValue() : [];

        $watchStatuses = $this->folderWatchStatus->statuses();
        $serviceByKey = [];
        foreach (MediaServerService::cases() as $service) {
            foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
                if (!isset($heldKeys[$connection->id])) {
                    $serviceByKey[$connection->id] = [
                        'service'      => $service,
                        'label'        => $connection->name,
                        'key'          => $connection->id,
                        'scanRequests' => $connection->scanRequests,
                        'watchStatus'  => $watchStatuses[$connection->id] ?? FolderWatchStatus::Unknown,
                        'connection'   => $connection,
                    ];
                }
            }
        }
        if ($serviceByKey === []) {
            return [];
        }

        $ids = $this->repository->connectionIds(array_map(strval(...), array_keys($serviceByKey)))->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return [];
        }
        $services = [];
        foreach ($ids->getValue() as $configKey => $connectionId) {
            $service = $serviceByKey[$configKey] ?? null;
            if ($service !== null) {
                $services[$connectionId] = $service;
            }
        }

        return $services;
    }

    /**
     * The connections a timed read can confirm a change on, by their `connections`-table ids, for a
     * change Tabularr made or for one a scan found, as {@see canRead()} says.
     *
     * @return list<int>
     */
    public function confirming(bool $appChange): array
    {
        return array_keys(array_filter($this->byId(), static fn(array $server): bool => self::canRead($server['scanRequests'], $server['watchStatus'], $appChange)));
    }

    /**
     * Reads a miss only when the server can learn about that change.
     * | Scan requests | Folder watch | App origin | Discovery origin |
     * |---|---|---|---|
     * | Off | Yes, Some, Unknown | Yes | Yes |
     * | Off | No | No | No |
     * | This App's Changes | Yes, Some, Unknown | Yes | Yes |
     * | This App's Changes | No | Yes | No |
     * | All Changes | Yes, Some, No, Unknown | Yes | Yes |
     * The no-match check excludes the connection before this rule.
     * An unasked server that does not watch lists a discovered change only after its next
     * library scan, so the miss waits on that scan rather than on the clock.
     */
    public static function canRead(ScanRequests $requests, FolderWatchStatus $watch, bool $appChange): bool
    {
        return $requests === ScanRequests::All
            || $watch !== FolderWatchStatus::No
            || ($appChange && $requests === ScanRequests::App);
    }
}
