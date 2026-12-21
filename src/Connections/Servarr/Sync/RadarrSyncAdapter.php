<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\MediaManager\MediaManagerSyncStats;

/**
 * Radarr's part of the sync. A movie is a title, so {@see ServarrItemReconcile} looks each one
 * up alone, and Radarr holds nothing below a movie, so this adapter adds nothing to it.
 */
final class RadarrSyncAdapter implements ServarrItemSyncAdapter
{
    public function __construct(
        private readonly ServarrBulkClient       $servarrBulkClient,
        private readonly ServarrItemClient       $servarrItemClient,
        private readonly ServarrFilesClient      $servarrFilesClient,
        private readonly ServarrItemMapper       $mapper,
        private readonly ServarrItemReconcile    $items,
    ) {}

    public function types(): array
    {
        return ['radarr'];
    }

    public function walksCatalog(): bool
    {
        return false;
    }

    public function listCatalog(ServarrContext $context): ServarrCatalog
    {
        return $this->servarrBulkClient->getAllItemsByPath($context);
    }

    public function lookUpItem(ServarrContext $context, int $itemId): Result
    {
        return $this->servarrItemClient->findItem($context, $itemId);
    }

    /** @return array<int, ServarrApiFile> */
    public function listFiles(ServarrContext $context, int $itemId): array
    {
        return $this->servarrFilesClient->getFiles($context, $itemId);
    }

    public function mapItem(ServarrContext $context, array $apiItem): array
    {
        $mappedData = $this->mapper->mapApiItemToTitleData($context, $apiItem);

        return [$mappedData, ($context->getDbId() ?? 0) > 0 ? $this->mapper->mapApiItemToServarrTitleData($context, $apiItem, $mappedData) : null];
    }

    public function reconcile(ServarrSyncPass $pass, array $groups, WorkProgressListener $progress): void
    {
        $this->items->reconcile($pass, $this, $groups, $progress);
    }

    public function syncEntries(ServarrContext $context, int $mediaTitleId, array $apiItem, MediaManagerSyncStats $stats): void {}

    public function keepFileWrites(ServarrContext $context, array $fileWrites): array
    {
        return $fileWrites;
    }

    public function placeListedFiles(int $mediaTitleId, int $connectionId, string $titlePath, array $listed, MediaManagerSyncStats $stats): void {}
}
