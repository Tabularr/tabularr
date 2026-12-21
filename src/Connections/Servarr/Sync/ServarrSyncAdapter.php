<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * One media manager's part of the sync: it lists the app's catalog, looks up one item, maps an
 * item to the data of a title's media manager row, lists an item's files, and reconciles the
 * pass's titles of its connections with what the app holds.
 *
 * The shared reconcile, {@see \App\Connections\Servarr\Services\ServarrSyncService}, picks the
 * titles, opens the pass, hands each adapter the titles of its connections grouped by the app's
 * address, and then records the pass's verdicts, merges, and settles the owed reads. What an
 * adapter decides about a title it writes into the pass, {@see ServarrSyncPass}.
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-type ServarrSyncGroup = array{context: ServarrContext, titles: list<MediaTitleRow>}
 */
interface ServarrSyncAdapter
{
    /** @return list<string> the connection types the adapter syncs */
    public function types(): array;

    /**
     * Whether the adapter walks its catalog for all of its titles together, as Lidarr walks its
     * artists to find the albums, rather than looking each title up alone. The reconcile runs
     * such an adapter after the others, once their catalogs are dropped, so two catalogs the size
     * of a library are never held at once.
     */
    public function walksCatalog(): bool;

    /** Every item the app holds, a series, a movie, or an artist, keyed by the app's path of it. */
    public function listCatalog(ServarrContext $context): ServarrCatalog;

    /**
     * One item the app holds, a series, a movie, or an artist, by its ID.
     *
     * @return Result<array<string, mixed>>
     */
    public function lookUpItem(ServarrContext $context, int $itemId): Result;

    /**
     * The file records of one item: a series' or a movie's files, or an artist's track files.
     *
     * @return array<int|string, mixed>
     */
    public function listFiles(ServarrContext $context, int $itemId): array;

    /**
     * Reconciles the pass's titles of this adapter's connections, one group for each address
     * the pass reaches, in the order the pass met them.
     *
     * @param list<ServarrSyncGroup> $groups
     */
    public function reconcile(ServarrSyncPass $pass, array $groups, WorkProgressListener $progress): void;
}
