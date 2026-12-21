<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * A media manager whose items are titles, as a Sonarr series and a Radarr movie are, so
 * {@see ServarrItemReconcile} looks each title up alone and asks the adapter for what differs
 * between apps: how an item maps to a title's row, what the app holds below an item, and what
 * happens to the files the app listed.
 *
 * @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository
 * @phpstan-import-type ServarrApiItem from ServarrItemMapper
 * @phpstan-import-type MappedTitleData from ServarrItemMapper
 */
interface ServarrItemSyncAdapter extends ServarrSyncAdapter
{
    /**
     * The file records of one series or movie.
     *
     * @return array<int, ServarrApiFile>
     */
    public function listFiles(ServarrContext $context, int $itemId): array;

    /**
     * The item as the fields Tabularr compares with the title it holds, and as the title's
     * media manager row. The row may read the app's quality profile, so it is built before any
     * write transaction opens.
     *
     * @param ServarrApiItem $apiItem
     * @return array{MappedTitleData, MediaManagerTitleData|null} the row is null for a context with no connection
     */
    public function mapItem(ServarrContext $context, array $apiItem): array;

    /**
     * Writes what the app holds below the item before its files are read, such as a series'
     * episodes and seasons. An app that holds nothing below its items writes nothing.
     *
     * @param ServarrApiItem $apiItem
     */
    public function syncEntries(ServarrContext $context, int $mediaTitleId, array $apiItem, MediaManagerSyncStats $stats): void;

    /**
     * The file writes the item's files may make, with those left out that must not be written,
     * or null when that could not be told, so no file is written.
     *
     * @param list<array{id: int, size: int, title_id: int, data: array<string, mixed>}> $fileWrites
     * @return list<array{id: int, size: int, title_id: int, data: array<string, mixed>}>|null
     */
    public function keepFileWrites(ServarrContext $context, array $fileWrites): ?array;

    /**
     * Acts on the files the app listed for the title after a read that did not fail, such as
     * putting each file on the episode the app has it on.
     *
     * @param array{files: list<int>, records: list<string>, whole: bool} $listed
     */
    public function placeListedFiles(int $mediaTitleId, int $connectionId, string $titlePath, array $listed, MediaManagerSyncStats $stats): void;
}
