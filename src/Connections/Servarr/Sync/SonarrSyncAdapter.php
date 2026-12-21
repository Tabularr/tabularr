<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\SonarrFilePlacer;

/**
 * Sonarr's part of the sync. A series is a title, so {@see ServarrItemReconcile} looks each one
 * up alone, and this adapter adds what Sonarr holds below a series, its episodes and seasons,
 * puts the files Sonarr listed on the episodes it has them on, and leaves out a file whose
 * record Sonarr still holds for the file that was there before a rename outside Sonarr. It logs
 * under the sync's own category, so a person who filters the log by it sees every line of a sync.
 *
 * @phpstan-import-type ServarrApiItem from ServarrItemMapper
 * @phpstan-type ServarrEpisodeItem = array{
 *     id?: int,
 *     seasonNumber?: int,
 *     episodeNumber?: int,
 *     absoluteEpisodeNumber?: int,
 *     title?: string,
 *     runtime?: int,
 *     airDate?: string,
 *     monitored?: bool,
 *     overview?: string,
 *     episodeFileId?: int
 * }
 */
final class SonarrSyncAdapter implements ServarrItemSyncAdapter
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrBulkClient       $servarrBulkClient,
        private readonly ServarrItemClient       $servarrItemClient,
        private readonly ServarrFilesClient      $servarrFilesClient,
        private readonly SonarrEpisodeClient     $sonarrEpisodeClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly AbsoluteEpisodeLinks    $absoluteLinks,
        private readonly SonarrFilePlacer        $filePlacer,
        private readonly ServarrItemMapper       $mapper,
        private readonly ServarrItemReconcile    $items,
    ) {}

    public function types(): array
    {
        return ['sonarr'];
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

    /**
     * Writes the series' episodes and then its seasons, because the episodes create a volume for
     * every season that has episodes and the seasons add the ones Sonarr lists with none.
     */
    public function syncEntries(ServarrContext $context, int $mediaTitleId, array $apiItem, MediaManagerSyncStats $stats): void
    {
        if (!isset($apiItem['id'])) {
            return;
        }
        $this->syncEpisodes($context, $mediaTitleId, (int) $apiItem['id'], $stats);
        $this->syncSeasons($context, $mediaTitleId, $apiItem, $stats);
    }

    public function keepFileWrites(ServarrContext $context, array $fileWrites): ?array
    {
        return $this->withoutRecordsOfOtherFiles($fileWrites);
    }

    /**
     * Drops the file rows of a series Sonarr no longer lists, after a read of the series whole,
     * and puts the files it listed on the episodes it has them on.
     */
    public function placeListedFiles(int $mediaTitleId, int $connectionId, string $titlePath, array $listed, MediaManagerSyncStats $stats): void
    {
        if ($listed['whole']) {
            $this->dropFilesNoLongerListed($mediaTitleId, $connectionId, $listed, $stats, basename($titlePath));
        }
        $this->placeFiles($mediaTitleId, $titlePath, $listed['files'], $stats);
    }

    /**
     * Fetches every episode from Sonarr for the given series and upserts them into the
     * mediamanager_entries satellite, creating the canonical volume and entry ordinals when they
     * do not exist.
     *
     * Creating them is the point. An unaired or not-yet-downloaded episode has no file and
     * therefore no entry, and without one the Entries Missing and Completion columns have
     * nothing to subtract from. {@see MediaManagerSatelliteRepository::upsertEpisode()} says why this
     * is scoped to Sonarr.
     *
     * An episode Sonarr lists no longer keeps its row and loses the record of its file, because
     * TheTVDB can give an episode another number, and Sonarr then has the file on the new one.
     *
     * The videos a scan found named in absolute numbers before these episodes carried them join them
     * once they are written, see {@see AbsoluteEpisodeLinks}.
     */
    private function syncEpisodes(ServarrContext $context, int $mediaTitleId, int $servarrSeriesId, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return;
        }

        $episodes = $this->sonarrEpisodeClient->getEpisodes($context, $servarrSeriesId);
        if ($episodes === []) {
            return;
        }
        $now = DbClock::now();

        // One transaction for the whole series' episodes, so the commit count is one rather
        // than one per episode.
        $this->mediaWriteTransaction->run(function () use ($episodes, $mediaTitleId, $connectionId, $now, $stats): bool {
            foreach ($episodes as $ep) {
                /** @var ServarrEpisodeItem $ep */
                $absoluteNumber = isset($ep['absoluteEpisodeNumber']) && (int) $ep['absoluteEpisodeNumber'] > 0
                    ? (int) $ep['absoluteEpisodeNumber']
                    : null;
                $stats->changedRows()->entry($this->mediaManagerSatelliteRepository->upsertEpisode($mediaTitleId, $connectionId, [
                    'remote_id' => (int) ($ep['id'] ?? 0) ?: null,
                    'season'             => isset($ep['seasonNumber']) ? (int) $ep['seasonNumber'] : null,
                    'episode'            => isset($ep['episodeNumber']) ? (int) $ep['episodeNumber'] : null,
                    'name'               => ($ep['title'] ?? '') !== '' ? (string) $ep['title'] : null,
                    // Sonarr reports whole minutes and this stores seconds.
                    'duration'           => Cast::toInt($ep['runtime'] ?? null) > 0 ? Cast::toFloat($ep['runtime'] ?? null) * 60.0 : null,
                    // The broadcast day in the network's own calendar, which TheTVDB and the
                    // media servers show. `airDateUtc` is an instant whose UTC day is often the
                    // day before or after.
                    'air_date'           => ($ep['airDate'] ?? '') !== '' ? (string) $ep['airDate'] : null,
                    'monitored'          => isset($ep['monitored']) ? (bool) $ep['monitored'] : null,
                    'absolute_number'    => $absoluteNumber,
                    'summary'            => ($ep['overview'] ?? '') !== '' ? (string) $ep['overview'] : null,
                    // The record of the file Sonarr has on the episode, 0 where it has none, which
                    // places a file Sonarr manages on the episode Sonarr links it to.
                    'remote_file_id'     => Cast::toInt($ep['episodeFileId'] ?? null),
                ], $now, true));
            }
            $dropped = $this->mediaManagerSatelliteRepository->dropFileRecordsExcept($mediaTitleId, $connectionId, array_values(array_filter(array_map(
                static fn(array $ep): string => isset($ep['seasonNumber'], $ep['episodeNumber']) ? Cast::toInt($ep['seasonNumber']) . ':' . Cast::toInt($ep['episodeNumber']) : '',
                $episodes,
            ))), $now);
            if ($dropped->isFailure()) {
                $this->resultHandler->log($dropped, __METHOD__);

                return false;
            }
            foreach ($dropped->getValue() as $entryId) {
                $stats->changedRows()->entry($entryId);
            }
            $linked = $this->absoluteLinks->linkTitle($mediaTitleId, $now);
            if ($linked->isFailure()) {
                $this->resultHandler->log($linked, __METHOD__);

                return false;
            }
            foreach ($linked->getValue() as $entryId) {
                $stats->changedRows()->entry($entryId);
            }
            return true;
        });
    }

    /**
     * Upserts the mediamanager_volumes satellite from the Sonarr series payload's `seasons[]`,
     * with each season's `monitored` flag, its number, and three figures of its `statistics`,
     * creating the canonical media_volumes row when the season has none yet. The series payload
     * carries all of it, so no read is added.
     *
     * Sonarr-only, as its caller is. {@see syncEpisodes()} runs first and has created a
     * volume for every season that has episodes, so this adds the season Sonarr lists with no
     * episode records, an announced but empty season, which otherwise has nothing to hang its
     * `monitored` flag on.
     *
     * @param ServarrApiItem $apiItem
     */
    private function syncSeasons(ServarrContext $context, int $mediaTitleId, array $apiItem, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return;
        }
        $seasons = $apiItem['seasons'] ?? null;
        if (!is_array($seasons)) {
            return;
        }
        $now = DbClock::now();
        $this->mediaWriteTransaction->run(function () use ($seasons, $mediaTitleId, $connectionId, $now, $stats): bool {
            foreach ($seasons as $season) {
                if (!is_array($season) || !isset($season['seasonNumber'])) {
                    continue;
                }
                $volumeId = $this->mediaManagerSatelliteRepository->findOrCreateVolumeId(
                    $mediaTitleId,
                    (int) $season['seasonNumber'],
                    $now,
                );
                if ($volumeId < 1) {
                    continue;
                }
                $statistics = is_array($season['statistics'] ?? null) ? $season['statistics'] : [];
                $written = $this->mediaManagerSatelliteRepository->upsertVolume(
                    $volumeId,
                    $connectionId,
                    isset($season['monitored']) ? (bool) $season['monitored'] : null,
                    $now,
                    [
                        'volume_number'       => (int) $season['seasonNumber'],
                        'episode_file_count'  => Cast::toIntOrNull($statistics['episodeFileCount'] ?? null),
                        'total_episode_count' => Cast::toIntOrNull($statistics['totalEpisodeCount'] ?? null),
                        'size_on_disk'        => Cast::toIntOrNull($statistics['sizeOnDisk'] ?? null),
                    ],
                );
                if ($written) {
                    $stats->changedRows()->volume($volumeId);
                }
            }
            return true;
        });
    }

    /**
     * Leaves out the files whose path Sonarr still lists for the file that was there before a rename
     * outside Sonarr, see {@see SonarrFilePlacer::withAnotherFilesRecord()}, so nothing takes that
     * record for theirs until Sonarr has read the folder again. Null when the database did not say which
     * files those are, so no file is put on an episode by a record that may be another file's.
     *
     * @param list<array{id: int, size: int, title_id: int, data: array<string, mixed>}> $fileWrites
     * @return list<array{id: int, size: int, title_id: int, data: array<string, mixed>}>|null
     */
    private function withoutRecordsOfOtherFiles(array $fileWrites): ?array
    {
        $others = $this->filePlacer->withAnotherFilesRecord(array_column($fileWrites, 'size', 'id'))->log($this->resultHandler, __METHOD__);
        if ($others->isFailure()) {
            return null;
        }
        if ($others->getValue() === []) {
            return $fileWrites;
        }
        $this->logger->verbose(sprintf(
            'Sonarr has not read %s since a rename outside Sonarr, so each goes by its own name until then.',
            CountFormatter::withNoun(count($others->getValue()), 'file', 'files'),
        ), LogCategory::forClass(ServarrSyncService::class));

        return array_values(array_filter($fileWrites, static fn(array $write): bool => !in_array($write['id'], $others->getValue(), true)));
    }

    /**
     * Puts the files this read of Sonarr found on the episodes Sonarr has them on, {@see SonarrFilePlacer},
     * and records what moved, so the merge after the sync matches the series again.
     *
     * @param list<int> $fileIds
     */
    private function placeFiles(int $mediaTitleId, string $titlePath, array $fileIds, MediaManagerSyncStats $stats): void
    {
        $placed = $this->filePlacer->place($mediaTitleId, $titlePath, $fileIds)->log($this->resultHandler, __METHOD__);
        if ($placed->isFailure()) {
            return;
        }
        foreach ($placed->getValue()['files'] as $fileId) {
            $stats->recordChangedFile($fileId, $mediaTitleId);
        }
        foreach ($placed->getValue()['entries'] as $entryId) {
            $stats->changedRows()->entry($entryId);
        }
    }

    /**
     * Deletes the file rows of a series that Sonarr no longer lists, after a read of the series
     * whole, so a file whose record Sonarr dropped while the file stays on disk is one Sonarr does
     * not manage again: its own file name is its evidence, and Choose Episodes offers it. A row whose
     * file record Sonarr still lists stays, whatever path Sonarr gives it, because Sonarr keeps a
     * record's ID when it renames or moves the file and the library scan sees the new path later.
     * Each file counts as changed, so the merge after the sync matches the series again. Only the
     * `mediamanager_files` rows go.
     *
     * @param array{files: list<int>, records: list<string>, whole: bool} $listed The media file ids of the files Sonarr
     *        listed and the ids of every file record it listed.
     * @param string $folderName The series folder's name, for the log.
     */
    private function dropFilesNoLongerListed(int $mediaTitleId, int $connectionId, array $listed, MediaManagerSyncStats $stats, string $folderName): void
    {
        $dropped = null;
        $written = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $connectionId, $listed, &$dropped): bool {
            $dropped = $this->mediaManagerSatelliteRepository->deleteFileRowsOfTitleExcept($mediaTitleId, $connectionId, $listed['files'], $listed['records'])->log($this->resultHandler, __METHOD__);

            return $dropped->isSuccess();
        });
        if ($written !== true || $dropped === null || $dropped->isFailure()) {
            return;
        }
        foreach ($dropped->getValue() as $fileId) {
            $stats->recordChangedFile($fileId, $mediaTitleId);
        }
        if ($dropped->getValue() !== []) {
            $one = count($dropped->getValue()) === 1;
            $this->logger->info(sprintf(
                'Sonarr no longer lists %s in %s, so Tabularr no longer counts %s.',
                CountFormatter::withNoun(count($dropped->getValue()), 'file', 'files'),
                LogText::name($folderName),
                $one ? 'it as a file Sonarr manages' : 'them as files Sonarr manages',
            ), LogCategory::forClass(ServarrSyncService::class));
        }
    }
}
