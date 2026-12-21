<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrHistoryImports;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * The reconcile of the adapters whose items are titles, Sonarr's series and Radarr's movies. It
 * looks each title up alone, in the order the pass met it, writes the title's row, asks the
 * adapter for what the app holds below the item, and writes the item's files. It logs under the
 * sync's own category, so a person who filters the log by it sees every line of a sync.
 *
 * A title is looked up by the ID its connection stored, then by the ID in its folder's name, and
 * then, on a partial pass, in the history of the import that wrote its files, before the app's
 * whole catalog, so a new title never sends its neighbors to a download the size of the library.
 * A whole-library pass takes the catalog first, which costs one request rather than one for each
 * title. Each title decides alone, so a title without either ID costs one catalog download per
 * pass, shared by every such title.
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-import-type ServarrSyncGroup from ServarrSyncAdapter
 * @phpstan-import-type TitleVerdicts from ServarrSyncPass
 * @phpstan-import-type ServarrApiItem from ServarrItemMapper
 * @phpstan-import-type MappedTitleData from ServarrItemMapper
 */
final class ServarrItemReconcile
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrContextProcessor $servarrContextProcessor,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrFetchFailureTracker $fetchFailures,
        private readonly ServarrLookupClient     $servarrLookupClient,
        private readonly ServarrHistoryLookup    $historyLookup,
        private readonly ServarrSyncWrites       $writes,
        private readonly ServarrFileSync         $files,
        private readonly ServarrTitleVerdicts    $verdicts,
        /**
         * The series or the movie that a run renaming the title's files read after its library scan, which the
         * read of the title takes rather than asking again. Optional for the tests, and the container names it.
         */
        private readonly ?ServarrRunTitleReads $runReads = null,
    ) {}

    /**
     * Looks each title of the groups up and writes what the app holds, then warns of the items
     * the app holds below an unmatched title and judges each connection's titles without a match
     * while the catalogs are still held.
     *
     * @param list<ServarrSyncGroup> $groups
     */
    public function reconcile(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, array $groups, WorkProgressListener $progress): void
    {
        // A partial pass fetches each title holding a remote ID its own connection stored by that
        // ID. Only the titles without one take the folder ID lookup and then the catalog.
        if ($pass->allowTargetedLookup) {
            $this->logLookupRoutes($pass, $groups);
        }

        /** @var array<int, true> $connectionIds the connections this call judged a title of */
        $connectionIds = [];
        foreach ($groups as $group) {
            foreach ($group['titles'] as $titleRow) {
                $connectionId = $this->reconcileTitle($pass, $adapter, $titleRow, $progress);
                if ($connectionId !== null) {
                    $connectionIds[$connectionId] = true;
                }
            }
        }

        $addresses = array_fill_keys(array_map(static fn(array $group): string => ServarrSyncNames::addressKey($group['context']), $groups), true);
        foreach ($pass->foundInHistory as $typeKey => [$name, $found]) {
            if (!isset($addresses[$typeKey])) {
                continue;
            }
            $this->logger->verbose(sprintf(
                isset($pass->bulkMaps[$typeKey])
                    ? 'Found %s in the history of %s, and its catalog was downloaded for the titles the history did not name.'
                    : 'Found %s in the history of %s, so its catalog was not downloaded.',
                CountFormatter::withNoun($found, 'title', 'titles'),
                LogText::name($name),
            ), LogCategory::forClass(ServarrSyncService::class));
        }
        $verdicts = array_intersect_key($pass->titleVerdicts, $connectionIds);
        $this->warnIfItemsSitBelowATitle($pass, $verdicts);
        // Where Sonarr or Radarr has none of the titles of a folder, its catalog tells whether it has
        // them under another path, so the verdict is taken while the catalogs are still held.
        foreach ($verdicts as $connectionId => $verdict) {
            $typeKey = ServarrSyncNames::addressKey($verdict['context']);
            $pass->titleVerdicts[$connectionId]['judged'] = $this->verdicts->judgeTitlesWithoutAMatch(
                $pass,
                $verdict,
                ($pass->bulkMapFailed[$typeKey] ?? true) ? null : ($pass->bulkMaps[$typeKey] ?? null),
            );
        }
    }

    /**
     * Reconciles one title: looks it up, records a title the app has no item for, or writes the
     * item the app holds. Returns the connection whose verdicts the title joined, or null for a
     * title left for the next scan of its library.
     *
     * @param MediaTitleRow $titleRow
     */
    private function reconcileTitle(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, array $titleRow, WorkProgressListener $progress): ?int
    {
        $titlePath = (string) ($titleRow['title_path'] ?? '');
        $context = $pass->contexts[(int) ($titleRow['id'] ?? 0)];

        $this->writes->writeCatalogsOnce($pass, $context);

        $lookup = $this->findItem($pass, $adapter, $context, $titleRow, $titlePath);
        if ($lookup->leftOwed) {
            $pass->unansweredTitleIds[(int) $titleRow['id']] = true;
            $pass->completeTitle($progress, basename($titlePath));
            return null;
        }
        $apiItem = $lookup->item;
        if ($apiItem !== null && !$lookup->byStoredId && $this->yieldsToTitleAtServiceSpelling($pass, $context, $apiItem, $titlePath)) {
            $apiItem = null;
        }

        $verdictConnectionId = $context->getDbId() ?? 0;
        $pass->titleVerdicts[$verdictConnectionId] ??= ['context' => $context, 'matched' => 0, 'failed' => 0, 'unmatched' => [], 'others' => []];

        if ($apiItem === null || $lookup->failedCatalog) {
            $this->recordNoItem($pass, $context, $titleRow, $titlePath, $lookup, $verdictConnectionId);
        } else {
            $this->writeItem($pass, $adapter, $context, $titleRow, $titlePath, $apiItem, $verdictConnectionId);
        }
        $pass->completeTitle($progress, basename($titlePath));

        return $verdictConnectionId;
    }

    /**
     * The lookup routes: the stored ID, then on a whole-library pass the catalog and the folder's
     * ID, and on a partial pass the folder's ID, the history, and the catalog. A title outside
     * the pass's catalog fence that neither ID nor the history finds is left owed.
     *
     * The failure counter is read before the title's lookups, because every client collapses a
     * failed fetch to null, so a null item means no such item only when the counter has not moved.
     *
     * @param MediaTitleRow $titleRow
     */
    private function findItem(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, ServarrContext $context, array $titleRow, string $titlePath): ServarrItemLookup
    {
        $typeKey = ServarrSyncNames::addressKey($context);
        $lookupFailuresBefore = $this->fetchFailures->count();
        $apiItem = null;
        $consultedFailedBulkMap = false;
        // Set when the lookup by the folder's id was skipped, because a title it might have
        // found is then no answer about the title.
        $lookupSkipped = false;

        // The read bypasses the item cache, which outlives a pass. A stored id the service
        // answers with a 404 is no failure, and the title falls through to the folder id
        // and the catalog, as does one whose read failed. So does one the service now holds
        // at another folder, because the id then names another title, as every id does once
        // the service's database was built again, and the other routes find a title by its
        // folder.
        $storedId = $pass->allowTargetedLookup ? self::storedRemoteId($titleRow, $context) : 0;
        if ($storedId > 0) {
            $kept = $this->runReads?->recall($context, $titlePath);
            $read = $kept !== null && Cast::toInt($kept['id'] ?? 0) === $storedId
                ? Result::successWithArray($kept, 'The run read the item after its library scan.', LogLevel::Debug)
                : $adapter->lookUpItem($context, $storedId)->log($this->resultHandler, __METHOD__);
            if ($read->isSuccess()) {
                $apiItem = $read->getValue();
                $servicePath = Cast::toString($apiItem['path'] ?? '');
                if ($servicePath !== '' && !$pass->titlePath($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
                    $this->logger->debug(
                        'The stored ID ' . $storedId . ' names an item this connection now holds at ' . LogText::path($servicePath)
                        . ', not at this title, so the other lookups decide: ' . LogText::name(basename($titlePath)),
                        LogCategory::forClass(ServarrSyncService::class),
                    );
                    $apiItem = null;
                } else {
                    $this->logger->debug('Targeted ID fetch for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));
                }
            }
        }
        $readByStoredId = $apiItem !== null;

        if ($pass->preferBulkPathLookup) {
            // A full-library scan takes the bulk map first, avoiding per-title API calls.
            if ($apiItem === null) {
                $this->loadCatalog($pass, $adapter, $context);
                $consultedFailedBulkMap = $pass->bulkMapFailed[$typeKey];
                $apiItem = $this->findInBulkMap($pass, $pass->bulkMaps[$typeKey], $context, $titlePath);
                if ($apiItem !== null) {
                    $this->logger->debug('Bulk path match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));
                }
            }

            if ($apiItem === null) {
                $apiItem = $this->lookupByExternalId($pass, $context, $titlePath, $lookupSkipped);
            }

            return new ServarrItemLookup($apiItem, $readByStoredId, $consultedFailedBulkMap, $lookupSkipped, $lookupFailuresBefore);
        }

        // A partial or path scan prefers a targeted or external call before the bulk fallback.
        if ($apiItem === null) {
            $apiItem = $this->lookupByExternalId($pass, $context, $titlePath, $lookupSkipped);
        }

        // A title neither id found is looked for in the record of the import that wrote
        // its files, before the whole catalog is downloaded. The history is read once a
        // connection, and a read that failed is no answer about the title, so the
        // failures it counted are left out of this title's verdict.
        if ($apiItem === null && $pass->allowTargetedLookup) {
            if (!isset($pass->historyImports[$typeKey])) {
                $historyFailuresBefore = $this->fetchFailures->count();
                $pass->historyImports[$typeKey] = $this->historyLookup->recentImports($context);
                $lookupFailuresBefore += $this->fetchFailures->count() - $historyFailuresBefore;
            }
            $itemFailuresBefore = $this->fetchFailures->count();
            $apiItem = $this->lookupInHistory($pass, $adapter, $pass->historyImports[$typeKey], $context, $titlePath);
            $lookupFailuresBefore += $this->fetchFailures->count() - $itemFailuresBefore;
            if ($apiItem !== null) {
                $pass->foundInHistory[$typeKey] = [ServarrSyncNames::connectionName($context), ($pass->foundInHistory[$typeKey][1] ?? 0) + 1];
            }
        }

        if ($apiItem === null && !$pass->catalogFence->holds($titlePath)) {
            // A scan over selected paths downloads no catalog for a title outside the
            // libraries it holds whole, so the title stays owed for the next run that
            // covers its library, and nothing is concluded.
            $this->logger->verbose('Left for the next scan of its library, because a scan over selected paths downloads no catalog: ' . LogText::path($titlePath), LogCategory::forClass(ServarrSyncService::class));

            return new ServarrItemLookup(null, leftOwed: true);
        }

        if ($apiItem === null) {
            $this->loadCatalog($pass, $adapter, $context);
            $consultedFailedBulkMap = $pass->bulkMapFailed[$typeKey];
            $apiItem = $this->findInBulkMap($pass, $pass->bulkMaps[$typeKey], $context, $titlePath);
            if ($apiItem !== null) {
                $this->logger->debug('Bulk path fallback match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));
            }
        }

        return new ServarrItemLookup($apiItem, $readByStoredId, $consultedFailedBulkMap, $lookupSkipped, $lookupFailuresBefore);
    }

    /** Lists the app's catalog once for its address in the pass, and whether that read failed. */
    private function loadCatalog(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, ServarrContext $context): void
    {
        $typeKey = ServarrSyncNames::addressKey($context);
        if (isset($pass->bulkMaps[$typeKey])) {
            return;
        }
        $bulkFailuresBefore = $this->fetchFailures->count();
        $pass->bulkMaps[$typeKey] = $adapter->listCatalog($context);
        $pass->bulkMapFailed[$typeKey] = $this->fetchFailures->count() !== $bulkFailuresBefore;
        $this->logger->verbose(sprintf(
            'Bulk map loaded for %s: %s items.',
            $context->getType(),
            CountFormatter::format(count($pass->bulkMaps[$typeKey])),
        ), LogCategory::forClass(ServarrSyncService::class));
    }

    /**
     * Records a title the lookup found no item for. Two different things land here: the
     * service answered and has no such item, or the service did not answer. Only the first is
     * recorded as a probe, because a row written while Sonarr was down marks this title already
     * asked and retires its owed read, turning an outage into permanent data loss. The failure
     * tracker is the bracket the freshness stamps use.
     *
     * @param MediaTitleRow $titleRow
     */
    private function recordNoItem(ServarrSyncPass $pass, ServarrContext $context, array $titleRow, string $titlePath, ServarrItemLookup $lookup, int $verdictConnectionId): void
    {
        $consultedFailedBulkMap = $lookup->failedCatalog;
        $this->logger->verbose(
            ($consultedFailedBulkMap ? 'Bulk catalog lookup failed for: ' : 'API lookup returned null for: ') . LogText::path($titlePath),
            LogCategory::forClass(ServarrSyncService::class),
        );
        $service = ServarrSyncNames::connectionLabel($context);
        if (!$consultedFailedBulkMap && !$lookup->skipped && $this->fetchFailures->count() === $lookup->failuresBefore) {
            $pass->unmatchedTitleIds[] = (int) $titleRow['id'];
            $pass->releasedConnectionOf[(int) $titleRow['id']] = $verdictConnectionId;
            $pass->releasingContexts[$verdictConnectionId] = $context;
            $pass->titleVerdicts[$verdictConnectionId]['unmatched'][(int) $titleRow['id']] = $titlePath;
            $pass->stats->noteNotListed(basename($titlePath), $service, libraryFolder: $pass->libraryFolderOf($titlePath));

            return;
        }
        $verdicts = $pass->titleVerdicts[$verdictConnectionId];
        $verdicts['failed']++;
        $verdicts['others'][$pass->libraryFolderOf($titlePath)] = true;
        $pass->titleVerdicts[$verdictConnectionId] = $verdicts;
        $pass->answeredInPart[$verdictConnectionId] = true;
        $pass->unansweredTitleIds[(int) $titleRow['id']] = true;
        $reason = match (true) {
            $consultedFailedBulkMap => $service . "'s list of its titles could not be read",
            $lookup->skipped => $service . ' was asked no more lookups in this pass after one went unanswered',
            default => $service . ' did not answer',
        };
        $pass->stats->noteFailure(basename($titlePath), $reason);
    }

    /**
     * Writes the item the app holds at the title: the title's media manager row, what the app
     * holds below the item, and the item's files.
     *
     * @param MediaTitleRow $titleRow
     * @param array<string, mixed> $apiItem
     */
    private function writeItem(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, ServarrContext $context, array $titleRow, string $titlePath, array $apiItem, int $verdictConnectionId): void
    {
        $stats = $pass->stats;
        // A matched title carries a freshness stamp, so an earlier unmatched row is stale
        // and must not stand for an answer the service no longer gives.
        $pass->matchedTitleIds[] = (int) $titleRow['id'];
        $verdicts = $pass->titleVerdicts[$verdictConnectionId];
        $verdicts['matched']++;
        $verdicts['others'][$pass->libraryFolderOf($titlePath)] = true;
        $pass->titleVerdicts[$verdictConnectionId] = $verdicts;

        // The row's mapping touches the network through the quality-profile lookup, so it is
        // built before the write transaction opens. The writer lock is never held over HTTP.
        /** @var ServarrApiItem $apiItem */
        [$mappedData, $servarrTitleData] = $adapter->mapItem($context, $apiItem);
        $now = DbClock::now();
        $mediaTitleId = (int) $titleRow['id'];

        $connectionId = $context->getDbId();
        $resolvedConnectionId = ($connectionId !== null && $connectionId > 0) ? $connectionId : 0;

        // A title synced before is compared with what it held, on a quick pass as on a force
        // one, so a changed title whose own data did not move counts unchanged unless its
        // media manager row, such as its monitored state, or one of its files changed.
        $changedDiffs = $this->getChangedTitleDiffs($titleRow, $mappedData);
        $changedFields = array_keys($changedDiffs);
        $syncedBefore = ($titleRow['remote_updated_at'] ?? null) !== null;
        $isChanged = !(($pass->forceCompare || $syncedBefore) && $changedDiffs === []);
        $rowChanged = $servarrTitleData !== null && !$this->writes->holdsTitleRow($mediaTitleId, $resolvedConnectionId, $servarrTitleData);

        // One atomic source write per title. Canonical title metadata, including
        // external IDs, is materialized only after all source writes commit. A row
        // that already holds the answer and its freshness stamp is not written again, as a
        // Lidarr album's is not, so a sync of an unchanged library writes no title row. The
        // stamp it keeps is still withdrawn below when a later fetch for the title fails.
        $sourceWriteSucceeded = $this->mediaWriteTransaction->run(function () use (
            $resolvedConnectionId,
            $servarrTitleData,
            $mediaTitleId,
            $now,
            $rowChanged
        ): bool {
            if ($resolvedConnectionId > 0 && $servarrTitleData !== null && $rowChanged) {
                $upsertResult = $this->servarrTitleRepository->upsertTitle(
                    $mediaTitleId,
                    $resolvedConnectionId,
                    $servarrTitleData,
                    $now,
                );
                $this->resultHandler->log($upsertResult, __METHOD__);
                if ($upsertResult->isFailure()) {
                    return false;
                }
            }
            return true;
        });

        if ($sourceWriteSucceeded !== true || $resolvedConnectionId < 1 || $servarrTitleData === null) {
            $this->logger->error(sprintf(
                'Source title write failed; canonical merge skipped: media_title_id=%d path="%s"',
                $mediaTitleId,
                LogText::path($titlePath),
            ), LogCategory::forClass(ServarrSyncService::class));
            $stats->noteFailure(basename($titlePath), "Tabularr could not save what it read, which the line above names");
            $pass->answeredInPart[$context->getDbId() ?? 0] = true;
            $pass->unansweredTitleIds[$mediaTitleId] = true;
            return;
        }
        $pass->syncedTitleIds[$mediaTitleId] = true;
        $pass->writtenConnectionIds[$resolvedConnectionId] = true;

        if ($isChanged) {
            $this->logger->verbose(sprintf(
                'Refreshed source title="%s" media_title_id=%d source=mediamanager_titles changed_fields=%s changed_values=%s',
                LogText::name(RowCast::string($mappedData['title'] ?? basename($titlePath))),
                $mediaTitleId,
                $changedFields === [] ? 'none' : implode(',', $changedFields),
                $this->formatChangedFieldDiffs($changedDiffs),
            ), ConsoleLabel::SUCCESS, 'ServarrSyncService');
        } elseif ($rowChanged) {
            $this->logger->verbose('Refreshed the media manager row of title="' . LogText::name(RowCast::string($mappedData['title'] ?? basename($titlePath))) . '" media_title_id=' . $mediaTitleId . ' without canonical changes.', LogCategory::forClass(ServarrSyncService::class));
        } else {
            $this->logger->debug('No source diff detected; the source row already holds it: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));
        }
        $stats->recordSyncedTitle($mediaTitleId, $isChanged || $rowChanged);
        if ($stats->carriesRenamedTag($resolvedConnectionId, Cast::toPositiveIntList($mappedData['tags'] ?? null))) {
            $stats->changedRows()->title($mediaTitleId);
        }

        // What the app holds below the item and its files are written whether or not the title
        // data changed. The row above carries a freshness stamp, this run's or the one it already
        // held, so a fetch failure from here on withdraws it. Otherwise the title looks synced
        // while its entries and files are missing, and quick sync never returns.
        $fetchFailuresBefore = $this->fetchFailures->count();
        $adapter->syncEntries($context, $mediaTitleId, $apiItem, $stats);
        $listed = isset($apiItem['id'])
            ? $this->files->syncFiles(
                $pass,
                $context,
                static fn(): array => $adapter->listFiles($context, (int) $apiItem['id']),
                mediaTitleId: $mediaTitleId,
                keep: static fn(array $fileWrites): ?array => $adapter->keepFileWrites($context, $fileWrites),
            )
            : null;
        if ($listed !== null && $this->fetchFailures->count() === $fetchFailuresBefore) {
            $adapter->placeListedFiles($mediaTitleId, $resolvedConnectionId, $titlePath, $listed, $stats);
        }
        $this->writes->withdrawStampIfFetchFailed($mediaTitleId, $resolvedConnectionId, $fetchFailuresBefore, $titlePath);
        if ($this->fetchFailures->count() !== $fetchFailuresBefore) {
            $pass->answeredInPart[$context->getDbId() ?? 0] = true;
            $pass->unansweredTitleIds[$mediaTitleId] = true;
        }
    }

    /**
     * Logs at verbose how many titles of each connection start at each lookup route. A stored
     * id or a folder id that misses falls through to the next route, so the counts are where
     * each title starts rather than where it matched.
     *
     * @param list<ServarrSyncGroup> $groups
     */
    private function logLookupRoutes(ServarrSyncPass $pass, array $groups): void
    {
        /** @var array<string, array{int, int, int}> $routes typeKey to its stored id, folder id and catalog counts */
        $routes = [];
        foreach (array_merge(...array_column($groups, 'titles')) as $titleRow) {
            $context = $pass->contexts[$titleRow['id']];
            $typeKey = ServarrSyncNames::addressKey($context);
            $routes[$typeKey] ??= [0, 0, 0];
            $route = match (true) {
                self::storedRemoteId($titleRow, $context) > 0 => 0,
                $this->servarrContextProcessor->extractExternalId($titleRow['title_path'], $context->getIdType()) !== null => 1,
                default => 2,
            };
            $routes[$typeKey][$route]++;
        }

        foreach ($routes as $typeKey => [$byStoredId, $byFolderId, $byCatalog]) {
            $this->logger->verbose(sprintf(
                'Lookup routes for %s: %s by stored ID, %s by folder ID, %s by catalog.',
                $typeKey,
                CountFormatter::format($byStoredId),
                CountFormatter::format($byFolderId),
                CountFormatter::format($byCatalog),
            ), LogCategory::forClass(ServarrSyncService::class));
        }
    }

    /**
     * The remote id the title's own connection stored, or 0. The stored id is the winning
     * satellite row's, which is the lowest connection id's, and an id another connection of
     * the same type stored names an item on that server.
     *
     * @param MediaTitleRow $titleRow
     */
    private static function storedRemoteId(array $titleRow, ServarrContext $context): int
    {
        $remoteId = (int) ($titleRow['remote_id'] ?? 0);
        $connectionId = $context->getDbId();

        return $connectionId !== null && $remoteId > 0 && $titleRow['connection_id'] === $connectionId ? $remoteId : 0;
    }

    /**
     * Looks a local title path up in a bulk catalog keyed by the service's paths.
     *
     * The translation runs on the one path being asked about rather than on the catalog. A
     * full Radarr pull is tens of thousands of items, 38,000 on the production server, and
     * re-keying that into local paths builds a second index over the whole library to answer
     * one question per title. Mapping the question costs one pass over the rules.
     *
     * Without it the bulk map is pure cost on a mapped setup: the local title path can never
     * equal a remote key, so every title falls through to a per-title lookup call, 1019 of
     * them in the measured pass, after paying for the bulk pull.
     *
     * @return array<string, mixed>|null
     */
    private function findInBulkMap(ServarrSyncPass $pass, ServarrCatalog $bulkMap, ServarrContext $context, string $titlePath): ?array
    {
        foreach ($pass->pathMapper($context)->toRemoteCandidates($titlePath) as $candidate) {
            $item = $bulkMap->get(PathNormalizer::servicePathKey($candidate));
            if ($item !== null) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Whether a title the service holds only in another spelling leaves the item to a title
     * that stands at the service's own spelling.
     *
     * The path keys compose to NFC, so on Linux and Windows a folder copied from a Mac in
     * decomposed form matches the series Sonarr holds at the composed folder beside it. Both
     * titles would carry one series id, and removing the copy from Sonarr would remove the
     * series. The title at the exact spelling keeps the item, and the other goes unmatched.
     *
     * @param array<string, mixed> $apiItem
     */
    private function yieldsToTitleAtServiceSpelling(ServarrSyncPass $pass, ServarrContext $context, array $apiItem, string $titlePath): bool
    {
        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '') {
            return false;
        }
        $spellings = $pass->titlePath($context)->otherSpellingsOf($servicePath, $titlePath);
        if ($spellings === []) {
            return false;
        }

        $held = $this->mediaManagerSatelliteRepository->holdsTitleAmongPaths($spellings);
        $this->resultHandler->log($held, __METHOD__);
        if (!$held->isSuccess() || $held->getValue() !== true) {
            return false;
        }

        $this->logger->debug(sprintf(
            '%s holds %s at %s, where another title stands, so this title in another spelling stays unmatched.',
            ServarrSyncNames::connectionName($context),
            Cast::toString($apiItem['title'] ?? ''),
            LogText::path($servicePath),
        ), LogCategory::forClass(ServarrSyncService::class));

        return true;
    }

    /**
     * The external-id fallback, refused for an item the service holds at another path.
     *
     * The id comes from the title's own folder name, `{tvdb-N}` or `{tmdb-N}`, and the service
     * answers with whatever item carries it, which need not be an item it holds under this
     * folder. A Sonarr pointed at one root adopted a title in another library that merely
     * carries the same tag, and the lab measured the same shape on the Plex side, where two
     * shows both bound to a family Plex has never scanned.
     *
     * The answer itself says where the service holds the item, so it is the answer this checks.
     * {@see ServarrTitlePath::serviceHoldsTitleAt()} requires the item's own path to translate to this title
     * path, which is the same statement the bulk path match makes, reached by the id rather
     * than by the path. A series or movie the service does not hold and only finds in its
     * metadata service is no item of its, as {@see ServarrLookupClient::getCatalogItem()} says,
     * so its title goes on to the catalog, as a title without an id in its folder name does.
     *
     * The path-mapping test above is unchanged and still refuses a title outside the
     * connection's mapped roots before any call is made.
     *
     * The record is the library's own where the client can ask for it, so a Sonarr series
     * read here carries its alternate titles; see {@see ServarrLookupClient::getCatalogItem()}.
     *
     * A Radarr that cannot reach TMDB answers each lookup by TMDB ID with an error after about
     * five seconds, which on lab guest 649 on 2026-11-30 cost a first scan 11 minutes over 112
     * movies, so the first lookup a connection does not answer turns its lookups off for the rest
     * of the pass, and the log says so once. The other titles go straight to the history and the
     * catalog, which answer without TMDB, and `$skipped` tells the caller that a title was not
     * asked, so one that neither of those finds stays owed rather than recorded as unmatched.
     *
     * @param bool $skipped set to true when the lookup was not asked because its connection's lookups are off
     * @return array<string, mixed>|null
     */
    private function lookupByExternalId(ServarrSyncPass $pass, ServarrContext $context, string $titlePath, bool &$skipped): ?array
    {
        $skipped = false;
        $externalId = $this->servarrContextProcessor->extractExternalId($titlePath, $context->getIdType());
        if ($externalId === null) {
            return null;
        }
        $name = ServarrSyncNames::connectionLabel($context);
        if (isset($pass->lookupsOff[$name])) {
            $skipped = true;
            return null;
        }

        if (!$pass->pathMapper($context)->coversLocalPath($titlePath)) {
            $this->logger->debug(
                'External ID ' . $externalId . ' found in a path this connection does not map, treating as unmatched: '
                . LogText::name(basename($titlePath)),
                LogCategory::forClass(ServarrSyncService::class),
            );
            return null;
        }

        $failuresBefore = $this->fetchFailures->count();
        $apiItem = $this->servarrLookupClient->getCatalogItem($context, $externalId, LogLevel::Notice);
        if ($apiItem === null) {
            if ($this->fetchFailures->count() !== $failuresBefore) {
                $pass->unansweredLookups[$name] = ($pass->unansweredLookups[$name] ?? 0) + 1;
                $pass->lookupsOff[$name] = true;
                $idLabel = ServarrLookupClient::idLabel($context->getIdType());
                $this->logger->notice(sprintf(
                    '%s did not answer a lookup by %s ID, so this pass asks it no more lookups by %s ID and looks for the other %s in its history and its catalog.',
                    LogText::name($name),
                    LogText::name($idLabel),
                    LogText::name($idLabel),
                    ServarrSyncNames::pluralEntity($context),
                ), LogCategory::forClass(ServarrSyncService::class));
            }

            return null;
        }

        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '' || !$pass->titlePath($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
            $this->logger->debug(
                'External ID ' . $externalId . ' names an item this connection holds at ' . ($servicePath !== '' ? LogText::path($servicePath) : 'no folder')
                . ', not at this title, treating as unmatched: ' . LogText::name(basename($titlePath)),
                LogCategory::forClass(ServarrSyncService::class),
            );
            return null;
        }

        $this->logger->debug('External ID fallback match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));

        return $apiItem;
    }

    /**
     * The item the connection's recent history names under this title's folder, read by its id,
     * or null when the history names no item there, names more than one, or names one the
     * service no longer holds at this folder.
     *
     * The id comes from the record of the import that wrote the title's files, which
     * {@see ServarrHistoryImports} indexes by every folder above each file. The item is read
     * again by its id, so it is the record the service holds now, and it is believed only
     * when its own path translates to this title, the test {@see lookupByExternalId()} makes
     * of an id taken from a folder name. A series moved since its import, or deleted and added
     * again under another id, is therefore left to the catalog, which the caller downloads.
     *
     * @return array<string, mixed>|null
     */
    private function lookupInHistory(ServarrSyncPass $pass, ServarrItemSyncAdapter $adapter, ServarrHistoryImports $imports, ServarrContext $context, string $titlePath): ?array
    {
        $itemId = $imports->soleItemUnder($pass->pathMapper($context)->toRemoteCandidates($titlePath));
        if ($itemId < 1) {
            return null;
        }

        $read = $adapter->lookUpItem($context, $itemId)->log($this->resultHandler, __METHOD__);
        if (!$read->isSuccess()) {
            return null;
        }
        $apiItem = $read->getValue();
        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '' || !$pass->titlePath($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
            $this->logger->debug(
                'The history names ' . LogText::name($context->getEntityLabel()) . ' ' . $itemId . ' under ' . LogText::name(basename($titlePath))
                . ', which the service now holds at ' . ($servicePath !== '' ? LogText::path($servicePath) : 'no folder') . ', so the catalog decides.',
                LogCategory::forClass(ServarrSyncService::class),
            );
            return null;
        }

        $this->logger->debug('History match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(ServarrSyncService::class));

        return $apiItem;
    }

    /**
     * Warns once per unmatched title folder that the service holds items strictly below.
     *
     * Such a folder, `TV/Kids` holding the series `TV/Kids/Bluey`, holds titles of its own that
     * the path's Title Folders setting read as one title, and a Title Folder Exception fixes it.
     * A title is unmatched only after its connection's bulk map answered, so a connection whose
     * map failed or was never loaded has no unmatched titles and stays quiet.
     *
     * @param array<int, TitleVerdicts> $titleVerdicts
     */
    private function warnIfItemsSitBelowATitle(ServarrSyncPass $pass, array $titleVerdicts): void
    {
        /** @var array<string, true> $warned */
        $warned = [];
        foreach ($titleVerdicts as $verdicts) {
            $context = $verdicts['context'];
            $typeKey = ServarrSyncNames::addressKey($context);
            $bulkMap = $pass->bulkMaps[$typeKey] ?? null;
            if ($verdicts['unmatched'] === [] || $bulkMap === null || count($bulkMap) === 0 || ($pass->bulkMapFailed[$typeKey] ?? true)) {
                continue;
            }

            $below = self::itemsBelowEachFolder($bulkMap);
            foreach ($verdicts['unmatched'] as $titlePath) {
                foreach ($pass->pathMapper($context)->toRemoteCandidates($titlePath) as $candidate) {
                    $key = PathNormalizer::servicePathKey($candidate);
                    if (!isset($below[$key]) || isset($warned[$typeKey . '|' . $key])) {
                        continue;
                    }
                    $warned[$typeKey . '|' . $key] = true;

                    [$count, $exampleKey] = $below[$key];
                    $label = $context->getEntityLabel();
                    $this->logger->warning(sprintf(
                        '%s holds %s below %s, such as %s, and Tabularr reads that folder as one title. '
                        . 'Set where its titles are with a Title Folder Exception on its library path, under '
                        . NameMark::of(SettingsPath::Libraries->value) . '.',
                        ServarrSyncNames::connectionName($context),
                        CountFormatter::withNoun($count, $label, $label === 'series' ? $label : $label . 's'),
                        LogText::path(PathNormalizer::normalize($titlePath)),
                        LogText::path(self::pathBelow(Cast::toString($bulkMap->get($exampleKey)['path'] ?? ''), PathNormalizer::normalize($candidate))),
                    ), LogCategory::forClass(ServarrSyncService::class));
                    break;
                }
            }
        }
    }

    /**
     * Each folder above an item of the bulk map, keyed as the map is, with how many items sit
     * below it and the key of the first one.
     *
     * @return array<string, array{int, string}>
     */
    private static function itemsBelowEachFolder(ServarrCatalog $bulkMap): array
    {
        $below = [];
        foreach ($bulkMap->pathKeys() as $itemKey) {
            $folder = $itemKey;
            while (($cut = strrpos($folder, '/')) !== false && $cut > 0) {
                $folder = substr($folder, 0, $cut);
                $below[$folder] ??= [0, $itemKey];
                $below[$folder][0]++;
            }
        }

        return $below;
    }

    /** The part of a service path below `$root`, or the whole path when it lies elsewhere. */
    private static function pathBelow(string $path, string $root): string
    {
        $path = PathNormalizer::normalize($path);
        $root = rtrim($root, '/');

        return PathNormalizer::isUnderRemoteRoot($path, $root) && strlen($path) > strlen($root)
            ? substr($path, strlen($root) + 1)
            : $path;
    }

    /**
     * Returns field-level diffs between DB row and mapped API data.
     *
     * @param MediaTitleRow $titleRow
     * @param MappedTitleData $mappedData
     * @return array<string, array{old:mixed,new:mixed}>
     */
    private function getChangedTitleDiffs(array $titleRow, array $mappedData): array
    {
        $compareFields = [
            'connection_id', 'remote_id', 'title', 'release_date', 'release_year',
            'original_language', 'status',
            'duration', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'slug', 'certification',
        ];

        $changedFields = [];

        foreach ($compareFields as $field) {
            $dbValue = $titleRow[$field] ?? null;
            $newValue = $mappedData[$field] ?? null;

            // The comparison is loose, because the database may return strings for integers.
            // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators
            if ($dbValue != $newValue) {
                $changedFields[$field] = ['old' => $dbValue, 'new' => $newValue];
            }
        }

        // Tags are compared as normalized integer arrays, so a difference of order or type
        // does not trigger a write.
        $dbTagsRaw = $titleRow['tags'] ?? null;
        $jsonError = null;
        $dbTags = is_string($dbTagsRaw) ? Json::decodeValue($dbTagsRaw, $jsonError) : null;
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'tags_json', 'media_title_id=' . RowCast::int($titleRow['id'] ?? null) . ':connection_id=' . RowCast::int($titleRow['connection_id'] ?? null), $jsonError, 'no tags'), LogCategory::forClass(ServarrSyncService::class));
        }
        $newTags = $mappedData['tags'] ?? [];

        if (!is_array($dbTags)) {
            $dbTags = [];
        }
        if (!is_array($newTags)) {
            $newTags = [];
        }

        $dbTags = array_values(array_unique(array_map(static fn(mixed $id): int => Cast::toInt($id), $dbTags)));
        $newTags = array_values(array_unique(array_map(static fn(mixed $id): int => Cast::toInt($id), $newTags)));
        $dbTags = array_values(array_filter($dbTags, static fn(int $id): bool => $id > 0));
        $newTags = array_values(array_filter($newTags, static fn(int $id): bool => $id > 0));
        sort($dbTags);
        sort($newTags);

        if ($dbTags !== $newTags) {
            $changedFields['tags'] = ['old' => $dbTags, 'new' => $newTags];
        }

        // Genres are compared as normalized string arrays, so noise in order or casing does
        // not trigger a write.
        $dbGenresRaw = $titleRow['genres'] ?? null;
        $jsonError = null;
        $dbGenres = is_string($dbGenresRaw) ? Json::decodeValue($dbGenresRaw, $jsonError) : null;
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'genres_json', 'media_title_id=' . RowCast::int($titleRow['id'] ?? null) . ':connection_id=' . RowCast::int($titleRow['connection_id'] ?? null), $jsonError, 'no genres'), LogCategory::forClass(ServarrSyncService::class));
        }
        $newGenres = $mappedData['genres'] ?? [];

        if (!is_array($dbGenres)) {
            $dbGenres = [];
        }
        if (!is_array($newGenres)) {
            $newGenres = [];
        }

        $normalizeGenreList = static function (array $values): array {
            $normalized = [];
            foreach ($values as $value) {
                $name = trim(Cast::toString($value));
                if ($name !== '') {
                    $normalized[] = $name;
                }
            }
            $normalized = array_values(array_unique($normalized));
            sort($normalized, SORT_NATURAL | SORT_FLAG_CASE);
            return $normalized;
        };

        $dbGenres = $normalizeGenreList($dbGenres);
        $newGenres = $normalizeGenreList($newGenres);

        if ($dbGenres !== $newGenres) {
            $changedFields['genres'] = ['old' => $dbGenres, 'new' => $newGenres];
        }

        return $changedFields;
    }

    /**
     * @param array<string, array{old:mixed,new:mixed}> $changedDiffs
     */
    private function formatChangedFieldDiffs(array $changedDiffs): string
    {
        if ($changedDiffs === []) {
            return 'none';
        }

        $parts = [];
        foreach ($changedDiffs as $field => $diff) {
            $parts[] = $field . '['
                . $this->formatScalarForLog($diff['old'] ?? null)
                . ' => '
                . $this->formatScalarForLog($diff['new'] ?? null)
                . ']';
        }

        return implode('; ', $parts);
    }

    private function formatScalarForLog(mixed $value): string
    {
        if (is_array($value)) {
            $encoded = Json::encodeDisplayValue($value);
            return $encoded === null ? '[array]' : $this->truncateForLog($encoded);
        }

        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $this->truncateForLog(Cast::toString($value));
    }

    private function truncateForLog(string $value): string
    {
        $max = 140;
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max) . '...';
    }
}
