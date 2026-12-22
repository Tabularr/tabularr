<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * The writes every adapter of the media manager sync makes about a title and a connection: the
 * freshness stamps a failed fetch withdraws, the tag and custom format catalogs, and the check
 * of whether a title's row already holds what was read. It logs under the sync's own category,
 * so a person who filters the log by it sees every line of a sync.
 *
 * @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository
 */
final class ServarrSyncWrites
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrTagClient        $servarrTagClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrFetchFailureTracker $fetchFailures,
        private readonly ServarrCustomFormatClient $customFormatClient,
    ) {}

    /**
     * Writes the connection's tag and custom format catalogs the first time the pass reaches it,
     * once for each connection rather than once for each address, because two connections can
     * reach one app and a tag link of either is held only while its own catalog names the app's
     * tags as they are now. The tag list is cached by address, so the second connection costs no
     * request.
     */
    public function writeCatalogsOnce(ServarrSyncPass $pass, ServarrContext $context): void
    {
        $catalogKey = ServarrSyncNames::addressKey($context) . '|' . ($context->getDbId() ?? 0);
        if (isset($pass->tagCatalogSynced[$catalogKey])) {
            return;
        }
        $allTags = $this->servarrTagClient->getAllTags($context);
        $tagConnectionId = $context->getDbId() ?? 0;
        if ($tagConnectionId > 0) {
            $this->writeTagCatalog($tagConnectionId, $allTags, $pass->stats);
        }
        $this->syncCustomFormatCatalog($context, $pass->stats);
        $pass->tagCatalogSynced[$catalogKey] = true;
    }

    /**
     * Withdraws a title's freshness stamp when any Servarr fetch failed while syncing its
     * components, so the next quick sync retries it instead of treating the gap as final.
     *
     * `$failuresBefore` is the tracker reading taken before the title's component fetches,
     * which is the snapshot-and-compare the Plex section walk does with its failed-page
     * counter. {@see ServarrFetchFailureTracker} says why an empty response and a failed one
     * are otherwise indistinguishable here.
     */
    public function withdrawStampIfFetchFailed(int $mediaTitleId, int $connectionId, int $failuresBefore, string $titlePath): void
    {
        if ($this->fetchFailures->count() === $failuresBefore) {
            return;
        }
        if (!$this->withdrawStamps([$mediaTitleId], $connectionId)) {
            return;
        }

        $this->logger->warning(sprintf(
            'Incomplete sync for media_title_id=%d ("%s"). A Servarr fetch failed, so its satellite data may be missing rows. The freshness stamp is withdrawn. The next quick sync retries it.',
            $mediaTitleId,
            LogText::path($titlePath),
        ), LogCategory::forClass(ServarrSyncService::class));
    }

    /**
     * Withdraws candidate titles' stamps after a shared artist fetch fails, keeping both consumers retryable.
     * @param list<int> $mediaTitleIds
     */
    public function withdrawStampsIfFetchFailed(array $mediaTitleIds, int $connectionId, int $failuresBefore, string $scopeLabel): void
    {
        if ($mediaTitleIds === [] || $this->fetchFailures->count() === $failuresBefore) {
            return;
        }
        if (!$this->withdrawStamps($mediaTitleIds, $connectionId)) {
            return;
        }

        $this->logger->warning(self::incompleteLine(count($mediaTitleIds), $scopeLabel), LogCategory::forClass(ServarrSyncService::class));
    }

    /**
     * Clears the freshness stamp for each title in one transaction.
     * {@see MediaManagerTitleRepository::markTitleSyncIncomplete()} is a plain statement, so it is
     * safe inside this boundary, and SQLite has no nested BEGIN.
     * Returns true only when the withdrawal transaction commits.
     *
     * @param list<int> $mediaTitleIds
     */
    private function withdrawStamps(array $mediaTitleIds, int $connectionId): bool
    {
        $written = $this->mediaWriteTransaction->run(function () use ($mediaTitleIds, $connectionId): bool {
            foreach ($mediaTitleIds as $mediaTitleId) {
                $result = $this->servarrTitleRepository->markTitleSyncIncomplete($mediaTitleId, $connectionId)
                    ->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    return false;
                }
            }
            return true;
        });
        if ($written !== true) {
            $this->logger->error(
                'Freshness stamp withdrawal failed for connection ' . $connectionId . '. The stamps remain unchanged.',
                LogCategory::forClass(ServarrSyncService::class),
            );
            return false;
        }
        return true;
    }

    /**
     * Writes one connection's tag catalog in its own transaction and logs a failed write,
     * which leaves the catalog as it was without failing the sync.
     *
     * @param array<int, array<string, mixed>> $tags
     */
    public function writeTagCatalog(int $connectionId, array $tags, MediaManagerSyncStats $stats): void
    {
        $held = $this->mediaManagerSatelliteRepository->mediaTagNames($connectionId);
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->mediaManagerSatelliteRepository->upsertMediaTags($connectionId, $tags),
        );
        if ($written instanceof Result) {
            $written->log($this->resultHandler, __METHOD__);
            if ($written->isSuccess()) {
                $stats->recordRenamedTags($connectionId, self::renamedIds($held, $tags, 'label'));
            }
            return;
        }
        $this->logger->warning('The tag catalog of connection ' . $connectionId . ' could not be written.', LogCategory::forClass(ServarrSyncService::class));
    }

    /**
     * The ids of a catalog whose stored name differs from the one the service just listed.
     *
     * @param array<int, string> $held the stored names by id
     * @param array<array-key, array<string, mixed>> $listed
     * @return list<int>
     */
    private static function renamedIds(array $held, array $listed, string $nameKey): array
    {
        $renamed = [];
        foreach ($listed as $item) {
            $id = Cast::toInt($item['id'] ?? 0);
            $name = trim(Cast::toString($item[$nameKey] ?? ''));
            if ($name !== '' && isset($held[$id]) && $held[$id] !== $name) {
                $renamed[] = $id;
            }
        }

        return $renamed;
    }

    /**
     * Reads GET /customformat once per connection, upserts id, name and the rename flag, and
     * prunes the ids the connection no longer lists.
     *
     * A failure is logged and the file walk still runs. Stored flags keep their last value.
     * The file-embedded arrays that follow omit the flag so they cannot reset it to 0.
     */
    private function syncCustomFormatCatalog(ServarrContext $context, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return;
        }

        $listed = $this->customFormatClient->list($context)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return;
        }

        $payload = [];
        foreach ($listed->getValue() as $format) {
            $id = Cast::toInt($format['id'] ?? 0);
            $name = trim(Cast::toString($format['name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $payload[] = [
                'id' => $id,
                'name' => $name,
                'include_when_renaming' => Cast::toBool($format['includeCustomFormatWhenRenaming'] ?? false) ? 1 : 0,
            ];
        }
        $held = $this->mediaManagerSatelliteRepository->customFormatNames($connectionId);
        // The catalog answered in full, so an id it left out is gone from this connection.
        // Copies made for a second connection of the same type are pruned here too.
        $written = $this->mediaWriteTransaction->run(function () use ($connectionId, $payload): bool {
            $this->mediaManagerSatelliteRepository->upsertServarrCustomFormats($connectionId, $payload);
            $this->mediaManagerSatelliteRepository->pruneServarrCustomFormats(
                $connectionId,
                array_map(static fn(array $format): int => $format['id'], $payload),
            );
            return true;
        });
        if ($written === true) {
            $stats->recordRenamedCustomFormats($connectionId, self::renamedIds($held, $payload, 'name'));
        }
    }

    /**
     * Whether the row for this title and connection already holds `$data` and its freshness
     * stamp. A failed read answers false, so the title counts as changed rather than hiding one.
     *
     * @param MediaManagerTitleData $data
     */
    public function holdsTitleRow(int $mediaTitleId, int $connectionId, array $data): bool
    {
        if ($mediaTitleId < 1 || $connectionId < 1) {
            return false;
        }
        $held = $this->servarrTitleRepository->holdsTitle($mediaTitleId, $connectionId, $data);
        $this->resultHandler->log($held, __METHOD__);

        return $held->isSuccess() && $held->getValue() === true;
    }

    /** The warning of the titles a failed Servarr fetch left with satellite data that may miss rows. */
    private static function incompleteLine(int $titles, string $scopeLabel): string
    {
        return sprintf(
            'Incomplete sync for %s under %s. A Servarr fetch failed, so %s satellite data may be missing rows. Freshness stamps are withdrawn. The next quick sync retries %s.',
            CountFormatter::withNoun($titles, 'title', 'titles'),
            LogText::name($scopeLabel),
            CountFormatter::noun($titles, 'its', 'their'),
            CountFormatter::noun($titles, 'it', 'them'),
        );
    }
}
