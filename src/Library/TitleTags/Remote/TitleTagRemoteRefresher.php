<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagReads;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\MediaServerPause;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerTagRepository;

/**
 * Refreshes the local copy of what a remote application says about its own tags.
 *
 * This is the tag-only read the sync needs, not a metadata sync. Each read rewrites the
 * connection's tag catalog, drops the catalog rows the app no longer answers with, and
 * recounts how many titles here carry each tag. Sonarr, Radarr and Lidarr answer every tag's
 * membership in one request, so their `mediamanager_titles.tags_json` column is rewritten
 * outright and a tag removed remotely disappears locally. Plex answers membership one label
 * and one section per request, so a Plex read is the catalog alone, and the
 * `mediaserver_titles.labels_json` the Plex sync writes stands for membership. A Sonarr, Radarr
 * or Lidarr read also stores each tag's roles and the app's auto tagging rules.
 *
 * A connection that cannot be read fails alone, and its local copy is left as it was. A
 * Sonarr, Radarr, or Lidarr that answers with no tags at all is counted, so its links are held
 * once it has answered that way twice in a row.
 */
final class TitleTagRemoteRefresher
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly RemoteTagGatewayRegistry $gateways,
        private readonly RemoteTagConnectionResolver $connections,
        private readonly TitleTagSatelliteMirror $mirror,
        private readonly MediaManagerSatelliteRepository $mediaManagerSatelliteRepository,
        private readonly MediaServerTagRepository $tagRepository,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly MediaServerPause $pause,
        private readonly TitleTagReads $reads,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The connections an enabled link reaches, which a reconcile reads whatever their mode.
     *
     * A link that only pushes needs an accurate remote picture too, because the reconcile
     * compares against it.
     *
     * @return Result<list<int>>
     */
    public function linkedConnectionIds(): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT DISTINCT connection_id FROM tag_mappings WHERE enabled = 1 ORDER BY connection_id',
            [],
            'linked connections',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $ids = [];
        foreach ($fetched->getValue() as $row) {
            $ids[] = RowCast::int($row['connection_id'] ?? null);
        }

        return Result::successWithArray($ids, sprintf('%s.', CountFormatter::withNoun(count($ids), 'linked connection', 'linked connections')), LogLevel::Debug);
    }

    /** The connection of the registry a connection id names, as {@see RemoteTagConnectionResolver::registryConnection()} finds it. */
    public function registryConnection(int $connectionId): ?Connection
    {
        return $this->connections->registryConnection($connectionId);
    }

    /**
     * Reads one connection whether or not a link names it, and updates its catalog, its
     * title counts and, for Sonarr, Radarr and Lidarr, every title's tag column. A complete read
     * is recorded as a read of every title, unless `$recordRead` is false, as in a dry run, which
     * changes no title and owes no send.
     *
     * @return Result<array{tags: int, rows: int}> catalog size and satellite rows changed
     */
    public function refreshConnection(int $connectionId, bool $recordRead = true): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT type, name FROM connections WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'connection to refresh',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue()[0] ?? null;
        if ($row === null) {
            return Result::invalidArgumentFailure(sprintf('Connection %d does not exist.', $connectionId), LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $type = strtolower(RowCast::string($row['type'] ?? null));
        $name = RowCast::string($row['name'] ?? null);
        $gateway = $this->gateways->forProvider($type);
        if ($gateway === null) {
            return Result::invalidArgumentFailure(sprintf('%s has no tags Tabularr syncs.', LogText::name($name)), LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $target = $this->connections->forMapping($connectionId);
        if ($target === null) {
            return Result::commandFailure(sprintf('%s is off or has no address or key.', LogText::name($name)))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $paused = $this->pause->reason($connectionId, $name);
        if ($paused !== '') {
            return Result::dependencyFailure($paused, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $snapshot = $gateway->readSnapshot($target);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        /** @var RemoteTagSnapshot $value */
        $value = $snapshot->getValue();

        $applied = $this->apply($target, $value, $recordRead);
        if ($applied->isFailure()) {
            return $applied;
        }

        return Result::successWithArray(
            ['tags' => count($value->catalog), 'rows' => $applied->getValue()],
            sprintf('Read %s from %s.', CountFormatter::withNoun(count($value->catalog), 'tag', 'tags'), LogText::name($target->name)),
            LogLevel::Debug,
        );
    }

    /**
     * Writes one snapshot in one transaction: the catalog, its prune, its roles and rules, the
     * satellite column and the title counts, so a reader never sees a catalog whose counts
     * belong to another read.
     *
     * @return Result<int> satellite rows changed
     */
    private function apply(RemoteTagConnection $target, RemoteTagSnapshot $snapshot, bool $recordRead): Result
    {
        $mediaManager = ConnectionRole::forType($target->type) === ConnectionRole::MediaManager;
        $outcome = $this->mediaWriteTransaction->run(function () use ($mediaManager, $target, $snapshot, $recordRead): Result {
            $catalog = $this->writeCatalog($mediaManager, $target, $snapshot);
            if ($catalog->isFailure()) {
                return $catalog;
            }
            if ($mediaManager) {
                $described = $this->writeRolesAndRules($target, $snapshot);
                if ($described->isFailure()) {
                    return $described;
                }
            }

            $rows = $snapshot->complete
                ? $this->rewriteMediaManagerColumn($target, $snapshot)
                : Result::successWithInt(0, 'Tabularr\'s own sync writes the satellite column.', LogLevel::Debug);
            if ($rows->isFailure()) {
                return $rows;
            }

            // A complete snapshot read every item's tags, so it is a read of the whole connection,
            // recorded in the same transaction as the column it wrote.
            if ($snapshot->complete && $recordRead) {
                $read = $this->reads->recordInTransaction($target->connectionId, null, true);
                if ($read->isFailure()) {
                    return $read;
                }
            }

            $counted = $mediaManager
                ? $this->mediaManagerSatelliteRepository->refreshMediaTagTitleCounts($target->connectionId)
                : $this->tagRepository->refreshLabelTitleCounts($target->connectionId);
            if ($counted->isFailure()) {
                return $counted;
            }

            return $rows;
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag refresh transaction failed.');
    }

    /**
     * Upserts the snapshot's catalog and drops the rows the app no longer answers with, so
     * nothing offers a tag that was deleted remotely. A failed upsert returns before the
     * prune, so the transaction rolls back rather than prune a catalog that did not update.
     *
     * @return Result<int> catalog rows dropped
     */
    private function writeCatalog(bool $mediaManager, RemoteTagConnection $target, RemoteTagSnapshot $snapshot): Result
    {
        $keepIds = [];
        foreach ($snapshot->catalog as $identity) {
            $keepIds[] = $identity->catalogId();
        }

        if ($mediaManager) {
            $tags = [];
            foreach ($snapshot->catalog as $identity) {
                $tags[] = ['id' => (int) $identity->catalogId(), 'label' => $identity->label];
            }
            $written = $this->mediaManagerSatelliteRepository->upsertMediaTags($target->connectionId, $tags);
            if ($written->isFailure()) {
                return $written;
            }
            $pruned = $this->mediaManagerSatelliteRepository->pruneMediaTags($target->connectionId, $keepIds);
            if ($pruned->isFailure()) {
                return $pruned;
            }
            // An app that answers with no tags at all twice in a row has lost them, so its
            // numbered links are held from that answer on, as HeldTagLink says.
            $answered = $this->mediaManagerSatelliteRepository->recordTagCatalogAnswer($target->connectionId, $snapshot->catalog === []);

            return $answered->isFailure() ? $answered : $pruned;
        }

        $service = MediaServerService::tryFrom($target->type);
        if ($service === null) {
            return Result::invalidArgumentFailure(sprintf('%s has no tag catalog here.', LogText::name($target->name)), LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $namesByTagId = [];
        foreach ($snapshot->catalog as $identity) {
            $namesByTagId[$identity->catalogId()] = $identity->label;
        }
        $written = $this->tagRepository->upsertLabels($target->connectionId, $service, $namesByTagId);
        if ($written->isFailure()) {
            return $written;
        }

        return $this->tagRepository->pruneLabels($target->connectionId, $keepIds);
    }

    /**
     * Stores what each catalog tag drives in the app, and the app's auto tagging rules when the
     * snapshot read them. A tag the snapshot gives no roles is stored with none.
     *
     * @return Result<int> rows changed
     */
    private function writeRolesAndRules(RemoteTagConnection $target, RemoteTagSnapshot $snapshot): Result
    {
        $rolesByTagId = [];
        foreach ($snapshot->catalog as $identity) {
            $rolesByTagId[$identity->catalogId()] = $snapshot->roles[$identity->key] ?? [];
        }
        $roles = $this->mediaManagerSatelliteRepository->writeMediaTagRoles($target->connectionId, $rolesByTagId);
        if ($roles->isFailure() || $snapshot->rules === null) {
            return $roles;
        }

        $rules = $this->mediaManagerSatelliteRepository->replaceAutoTagRules($target->connectionId, $snapshot->rules);
        if ($rules->isFailure()) {
            return $rules;
        }

        return Result::successWithInt(
            $roles->getValue() + $rules->getValue(),
            sprintf('Stored the tag roles and %s of %s.', CountFormatter::withNoun(count($snapshot->rules), 'auto tagging rule', 'auto tagging rules'), LogText::name($target->name)),
            LogLevel::Debug,
        );
    }

    /**
     * Rewrites the whole `tags` column of one connection from a complete snapshot.
     *
     * Only the rows whose value changes are written, so a refresh that finds nothing new costs
     * one read and no writes.
     *
     * @return Result<int>
     */
    private function rewriteMediaManagerColumn(RemoteTagConnection $target, RemoteTagSnapshot $snapshot): Result
    {
        $current = $this->mirror->mediaManagerTagsByRemoteId($target->connectionId);
        if ($current->isFailure()) {
            return $current;
        }

        $desired = [];
        foreach ($snapshot->membership as $tagKey => $remoteIds) {
            foreach ($remoteIds as $remoteId) {
                $desired[$remoteId][] = (int) $tagKey;
            }
        }

        $changes = [];
        foreach ($current->getValue() as $remoteId => $stored) {
            $wanted = $desired[$remoteId] ?? [];
            sort($wanted);
            if ($wanted !== $stored) {
                $changes[$remoteId] = $wanted;
            }
        }

        return $this->mirror->writeMediaManagerTags($target->connectionId, $changes);
    }
}
