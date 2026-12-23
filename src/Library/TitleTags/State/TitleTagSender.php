<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\ReadBackLabels;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\MediaServerPause;
use App\MediaServer\MediaServerService;

/**
 * Sends the sends that wait, and confirms each by the connection's answer or a read-back.
 *
 * Removals go before additions, so a link that lost and gained titles in one pass never leaves the
 * connection holding both states. A send is confirmed only by what the connection says it holds:
 *
 * | Connection | Confirmed by |
 * |---|---|
 * | Sonarr, Radarr, Lidarr | The editor's answer, which carries each item's tags. It is a read of those items. |
 * | Jellyfin, Emby | The gateway's read of each item after its write. It is a read of those items. |
 * | Plex | A read-back: one label query per library section, which lists the items that hold the label now. |
 *
 * A send whose answer or read-back does not hold the change stays owed and counts an attempt, and
 * {@see TitleTagSends::settle()} refuses it after the last attempt. A read-back that fails leaves
 * the send sent and not confirmed, and the next library read or tag refresh settles it, because
 * it is never retried at once (easy decision E7). It is never read as a removal.
 *
 * A held link sends nothing and its sends wait without using an attempt, and so do the sends of a
 * connection that is paused or unavailable. A title the app holds at another folder sends nothing,
 * with one Events line naming that folder.
 */
final class TitleTagSender
{
    /** How many sends one pair makes in one drain: a send and the one that corrects it. */
    private const int SENDS_PER_DRAIN = 2;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagSends $sends,
        private readonly TitleTagReads $reads,
        private readonly RemoteTagGatewayRegistry $gateways,
        private readonly RemoteTagConnectionResolver $connections,
        private readonly TitleTagSatelliteMirror $mirror,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly ResultHandler $resultHandler,
        private readonly MediaServerPause $pause,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ?ConnectionReach $reach = null,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Sends every waiting send, one batch of `$batchSize` at a time. A pair sends at most twice in
     * one drain, a send and the one that corrects it, and a third waits for the next drain, so two
     * titles that one item answers for, or a connection that undoes a send at once, never keep a
     * drain going.
     *
     * `$unanswered`, when given, is told of each connection sends failed for, and whether they met no
     * answer.
     *
     * @param (callable(int, int): void)|null $onBatch
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    public function drainAll(int $batchSize = SettingsRegistry::TITLE_TAG_PUSH_TASK_BATCH_SIZE, ?callable $onBatch = null, ?UnansweredSends $unanswered = null): Result
    {
        $sent = 0;
        $failed = 0;
        $held = 0;
        $claims = new DrainClaims();
        while (true) {
            $ready = $this->sends->claimReady($batchSize);
            if ($ready->isFailure()) {
                return $ready;
            }
            $rows = $ready->getValue();
            if ($rows === []) {
                break;
            }
            $again = array_values(array_filter($rows, static fn(array $row): bool => $claims->of($row['id']) >= self::SENDS_PER_DRAIN));
            if ($again !== []) {
                $waited = $this->sends->postpone(array_column($again, 'id'), 'The send was made twice in this sync, so it waits for the next one.');
                if ($waited->isFailure()) {
                    return $waited;
                }
                $rows = array_values(array_filter($rows, static fn(array $row): bool => $claims->of($row['id']) < self::SENDS_PER_DRAIN));
                if ($rows === []) {
                    continue;
                }
            }
            foreach ($rows as $row) {
                $claims->add($row['id']);
            }
            $batch = $this->send($rows, $unanswered);
            if ($batch->isFailure()) {
                return $batch;
            }
            $sent += $batch->getValue()['sent'];
            $failed += $batch->getValue()['failed'];
            $held += $batch->getValue()['held'];
            if ($onBatch !== null) {
                $onBatch($batch->getValue()['sent'], $batch->getValue()['failed']);
            }
        }

        return Result::successWithArray(
            ['sent' => $sent, 'failed' => $failed, 'held' => $held],
            self::drainSentence($sent, $failed, $held),
            $sent === 0 && $failed === 0 && $held === 0 ? LogLevel::Debug : LogLevel::Info,
        );
    }

    /**
     * Sends up to `$limit` waiting sends, those of `$firstMappingIds` first.
     *
     * @param list<int> $firstMappingIds
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    public function drain(int $limit, array $firstMappingIds = []): Result
    {
        $ready = $this->sends->claimReady($limit, $firstMappingIds);
        if ($ready->isFailure()) {
            return $ready;
        }
        if ($ready->getValue() === []) {
            return Result::successWithArray(['sent' => 0, 'failed' => 0, 'held' => 0], 'No tag sends wait.', LogLevel::Debug);
        }

        return $this->send($ready->getValue());
    }

    /**
     * Settles the sends left sent and not confirmed, which Sync Title Tags does after its reads,
     * because a read-back that failed is never retried at once (easy decision E7). A Plex send is
     * read back now; a send to a connection whose answer confirms goes again, since the write is
     * the same and its answer settles it.
     *
     * @param list<int>|null $connectionIds
     * @return Result<int> the sends settled or sent again
     */
    public function settleSent(?array $connectionIds = null): Result
    {
        $mappings = $this->mappingsById();
        if ($mappings->isFailure()) {
            return $mappings;
        }
        $links = $this->runner->fetchColumnList(
            "SELECT DISTINCT r.mapping_id FROM tag_mapping_titles r
               JOIN tag_mappings m ON m.id = r.mapping_id
              WHERE r.send_state = 'sent'
                AND (:connections IS NULL OR m.connection_id IN (SELECT value FROM json_each(:connections)))
              ORDER BY r.mapping_id",
            [':connections' => $connectionIds === null ? [null, SQLITE3_NULL] : [Json::encodeValue(array_values($connectionIds)) ?? '[]', SQLITE3_TEXT]],
            'links with sends left sent',
            LogCategory::forClass(self::class),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $settled = 0;
        // One link's sends are read at a time, because the sends of every link together are as many
        // as the library's titles times its links.
        foreach (array_map(RowCast::int(...), $links->getValue()) as $mappingId) {
            $mapping = $mappings->getValue()[$mappingId] ?? null;
            if ($mapping === null || HeldTagLink::isHeldRow($mapping)) {
                continue;
            }
            $gateway = $this->gateways->forProvider(RowCast::string($mapping['provider'] ?? null));
            $target = $this->connections->forMapping(RowCast::int($mapping['connection_id'] ?? null));
            if ($gateway === null || $target === null) {
                continue;
            }
            $sent = $this->runner->fetchAll(
                "SELECT id, media_title_id FROM tag_mapping_titles WHERE mapping_id = :mapping_id AND send_state = 'sent'",
                [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
                'sends left sent',
                LogCategory::forClass(self::class),
            );
            if ($sent->isFailure()) {
                return $sent;
            }
            $titles = [];
            foreach ($sent->getValue() as $row) {
                $titles[RowCast::int($row['media_title_id'] ?? null)] = RowCast::int($row['id'] ?? null);
            }
            if ($gateway->confirmsWrites()) {
                $again = $this->sends->sendAgain(array_values($titles));
                $again->log($this->resultHandler, __METHOD__);
                $settled += $again->isSuccess() ? $again->getValue() : 0;
                continue;
            }
            $items = $this->mirror->itemsFor($target->connectionId, false, array_keys($titles));
            if ($items->isFailure()) {
                continue;
            }
            $byTitle = [];
            foreach ($items->getValue() as $item) {
                $byTitle[$item->mediaTitleId][] = $item;
            }
            $label = $this->linkLabel($target->connectionId, $target->type, RowCast::string($mapping['remote_key'] ?? null));
            if ($label->isFailure()) {
                continue;
            }
            $tag = new RemoteTagIdentity($label->getValue(), $label->getValue());
            $this->confirmByReadBack($gateway, $target, $tag, $mappingId, $byTitle, array_keys($titles));
            $settled += count($titles);
        }

        return Result::successWithInt($settled, sprintf('%s left sent were settled.', CountFormatter::withNoun($settled, 'send', 'sends')), $settled === 0 ? LogLevel::Debug : LogLevel::Info);
    }

    /**
     * The first read after the update of each Plex, Jellyfin, and Emby connection named, or of
     * every one, over the titles whose items no read answered since, which Sync Title Tags runs
     * before it records its reads.
     *
     * A sync of a media server reads an item again only when it changed there, and the update left
     * every item unread. Without this read an item would stay unread until it changed, and the
     * first change a person made to it in the server would be recorded with no change, as the
     * first read after the update is. So each linked tag is read on those items as a send's
     * read-back reads it: Plex by one label query for each library section, Jellyfin and Emby by
     * the items' IDs. What it read is written into the satellite and recorded as a fresh read. A
     * connection any of whose links could not be read is left for the next run, and a title an
     * answer left out stays unread.
     *
     * The read goes one library section at a time and records each section's titles as soon as
     * every link of them is read, so a run that is stopped, or that reaches its time limit, keeps
     * what it read, and the next run reads the rest. `$keepGoing` is asked before each section.
     *
     * @param list<int>|null $connectionIds
     * @param (callable(): bool)|null $keepGoing
     * @return Result<array{read: int, waiting: int}> the titles read, and the connections whose read
     *     failed and waits for the next run
     */
    public function readUnreadServers(?array $connectionIds = null, ?callable $keepGoing = null): Result
    {
        $category = LogCategory::forClass(self::class);
        /* sql-identifier: ConnectionInUseSql builds the test from a literal column */
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT k.connection_id, k.media_title_id FROM tag_connection_items k
               JOIN connections c ON c.id = k.connection_id
              WHERE k.tags_read_at IS NULL
                AND c.type IN (SELECT value FROM json_each(:types))
                AND ' . ConnectionInUseSql::predicate('c.id') . '
                AND (:connections IS NULL OR k.connection_id IN (SELECT value FROM json_each(:connections)))
                AND EXISTS (SELECT 1 FROM tag_mappings m WHERE m.connection_id = k.connection_id AND m.enabled = 1)
              ORDER BY k.connection_id, k.media_title_id',
            [
                ':types' => [Json::encodeValue(array_map(static fn(MediaServerService $service): string => $service->value, MediaServerService::cases())) ?? '[]', SQLITE3_TEXT],
                ':connections' => $connectionIds === null ? [null, SQLITE3_NULL] : [Json::encodeValue(array_values($connectionIds)) ?? '[]', SQLITE3_TEXT],
            ],
            'titles unread since the update',
            $category,
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byConnection = [];
        foreach ($rows->getValue() as $row) {
            $byConnection[RowCast::int($row['connection_id'] ?? null)][] = RowCast::int($row['media_title_id'] ?? null);
        }

        $read = 0;
        $waiting = 0;
        foreach ($byConnection as $connectionId => $titleIds) {
            if ($keepGoing !== null && !$keepGoing()) {
                break;
            }
            $done = $this->readUnreadTitles($connectionId, $titleIds, $keepGoing);
            if ($done->isFailure()) {
                $this->logger->info(sprintf('The first read of connection %d since the update waits for the next sync: %s', $connectionId, $done->getMessage()), $category);
                $waiting++;
                continue;
            }
            $read += $done->getValue();
        }

        return Result::successWithArray(['read' => $read, 'waiting' => $waiting], sprintf('%s read for the first time since the update.', CountFormatter::withNoun($read, 'title', 'titles')), $read === 0 ? LogLevel::Debug : LogLevel::Info);
    }

    /**
     * Reads every linked tag of one media server on the titles named, one library section at a
     * time: one read of all the links for each section, each answer written into the satellite as
     * it comes, and a fresh read recorded for the titles each of whose items every link's answer
     * covered. A section
     * whose read fails ends the connection's read for this run, and what earlier sections read
     * stays recorded.
     *
     * @param list<int> $titleIds
     * @param (callable(): bool)|null $keepGoing
     * @return Result<int> the titles read
     */
    private function readUnreadTitles(int $connectionId, array $titleIds, ?callable $keepGoing): Result
    {
        $target = $this->connections->forMapping($connectionId);
        if ($target === null) {
            return Result::commandFailure('The connection is not usable.');
        }
        $paused = $this->pause->reason($connectionId, $target->name);
        if ($paused !== '') {
            return Result::commandFailure($paused);
        }
        $gateway = $this->gateways->forProvider($target->type);
        if ($gateway === null) {
            return Result::commandFailure('No remote tag support for ' . $target->type . '.');
        }
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $links = $this->runner->fetchAll(
            'SELECT m.remote_key FROM tag_mappings m
              WHERE m.connection_id = :connection_id AND m.enabled = 1 AND ' . HeldTagLink::isNotHeldSql('m') . '
              ORDER BY m.id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'links to read',
            LogCategory::forClass(self::class),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $tags = [];
        foreach ($links->getValue() as $link) {
            $label = $this->linkLabel($connectionId, $target->type, RowCast::string($link['remote_key'] ?? null));
            if ($label->isFailure()) {
                return $label;
            }
            $tags[$label->getValue()] = new RemoteTagIdentity($label->getValue(), $label->getValue());
        }

        $sections = [];
        $itemsOfTitle = [];
        foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE) as $chunk) {
            $items = $this->mirror->itemsFor($connectionId, false, $chunk);
            if ($items->isFailure()) {
                return $items;
            }
            foreach ($items->getValue() as $item) {
                $sections[$item->libraryId . '|' . $item->libraryType][] = $item;
                $itemsOfTitle[$item->mediaTitleId] = ($itemsOfTitle[$item->mediaTitleId] ?? 0) + 1;
            }
        }
        // A title with no item there has nothing to read, so it is read at once.
        $read = 0;
        $noItem = array_values(array_diff($titleIds, array_keys($itemsOfTitle)));
        if ($noItem !== []) {
            $recorded = $this->reads->record($connectionId, $noItem, true);
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $read += count($noItem);
        }

        $answeredItems = [];
        foreach ($sections as $items) {
            if ($keepGoing !== null && !$keepGoing()) {
                break;
            }
            $answered = $this->readSection($gateway, $target, array_values($tags), $items);
            if ($answered->isFailure()) {
                return $answered;
            }
            $labelsAnswered = $answered->getValue();
            $complete = [];
            foreach ($items as $item) {
                if (($labelsAnswered[$item->remoteId] ?? 0) !== count($tags)) {
                    continue;
                }
                $answeredItems[$item->mediaTitleId] = ($answeredItems[$item->mediaTitleId] ?? 0) + 1;
                if ($answeredItems[$item->mediaTitleId] === $itemsOfTitle[$item->mediaTitleId]) {
                    $complete[] = $item->mediaTitleId;
                }
            }
            if ($complete !== []) {
                $recorded = $this->reads->record($connectionId, $complete, true);
                if ($recorded->isFailure()) {
                    return $recorded;
                }
                $read += count($complete);
            }
        }

        return Result::successWithInt($read);
    }

    /**
     * Reads the tags on the items of one library section, writes each answer into the satellite as
     * it comes, and keeps for each item only how many of the tags were answered. An answer changes
     * nothing that another writer changed since the read began, as
     * {@see \App\Library\TitleTags\Remote\ReadBackLabels} says.
     *
     * @param list<RemoteTagIdentity> $tags
     * @param non-empty-list<RemoteTagItem> $items
     * @return Result<array<array-key, int>> each item's remote id to how many tags were answered for it
     */
    private function readSection(RemoteTagGateway $gateway, RemoteTagConnection $target, array $tags, array $items): Result
    {
        $started = $this->mirror->startReadBack(
            $target->connectionId,
            array_map(static fn(RemoteTagIdentity $tag): string => $tag->key, $tags),
            array_map(static fn(RemoteTagItem $item): string => $item->remoteId, $items),
        );
        if ($started->isFailure()) {
            return $started;
        }
        /** @var ReadBackLabels $labels */
        $labels = $started->getValue();
        $answered = [];
        $read = $gateway->readBackTags($target, $tags, $items, function (array $holdsByLabel) use ($labels, &$answered): Result {
            foreach ($holdsByLabel as $holds) {
                foreach (array_keys($holds) as $remoteId) {
                    $answered[$remoteId] = ($answered[$remoteId] ?? 0) + 1;
                }
            }
            $changes = $labels->changes($holdsByLabel);

            return $changes === []
                ? Result::successWithInt(0, 'The satellite holds what was read.', LogLevel::Debug)
                : $this->mediaWriteTransaction->run(fn(): Result => $this->mirror->writeReadBackChanges($labels, $changes))
                    ?? Result::databaseFailure('The read could not be written into the satellite.');
        });

        return $read->isFailure() ? $read : Result::successWithArray($answered);
    }

    /**
     * The key a link's sends and reads name its tag by: a media server's label as its catalog
     * spells it, which for a link keyed by a label's number is the label's name, and a Sonarr,
     * Radarr, or Lidarr link's own key.
     *
     * @return Result<string>
     */
    private function linkLabel(int $connectionId, string $provider, string $remoteKey): Result
    {
        if (ConnectionRole::forType($provider) !== ConnectionRole::MediaServer) {
            return Result::successWithString($remoteKey);
        }

        return TitleTagRemoteMatchesFactory::create($this->runner)->serverLabel($connectionId, $remoteKey);
    }

    /**
     * What a drain sent, what waits after a failure, and what waits on a held link.
     */
    public static function drainSentence(int $sent, int $failed, int $held): string
    {
        return sprintf('%s made, %d waiting after a failure.', CountFormatter::withNoun($sent, 'tag send', 'tag sends'), $failed)
            . ($held > 0 ? sprintf(' %s wait on a held link.', CountFormatter::format($held)) : '');
    }

    /**
     * @param list<array{id: int, mapping_id: int, media_title_id: int, operation: string}> $ready
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    private function send(array $ready, ?UnansweredSends $unanswered = null): Result
    {
        $mappings = $this->mappingsById();
        if ($mappings->isFailure()) {
            return $mappings;
        }
        $grouped = [];
        foreach ($ready as $row) {
            $grouped[$row['mapping_id']][$row['operation']][$row['media_title_id']] = $row['id'];
        }

        $sent = 0;
        $failed = 0;
        $held = 0;
        foreach ($grouped as $mappingId => $byOperation) {
            $mapping = $mappings->getValue()[$mappingId] ?? null;
            if ($mapping === null) {
                // The link is gone, turned off, or pulls only, so nothing is sent for it.
                $this->sends->clearForMapping($mappingId)->log($this->resultHandler, __METHOD__);
                continue;
            }
            if (HeldTagLink::isHeldRow($mapping)) {
                $held += $this->holdBack($mapping, RowCast::string($mapping['app_name'] ?? null), $byOperation);
                continue;
            }
            foreach ([RemoteTagOperation::Remove, RemoteTagOperation::Add] as $operation) {
                $rows = $byOperation[$operation->value] ?? [];
                if ($rows === []) {
                    continue;
                }
                $outcome = $this->sendOne($mapping, $operation, $rows, $unanswered);
                $sent += $outcome['sent'];
                $failed += $outcome['failed'];
                $held += $outcome['held'];
            }
        }

        return Result::successWithArray(['sent' => $sent, 'failed' => $failed, 'held' => $held], self::drainSentence($sent, $failed, $held));
    }

    /**
     * @param array<string, mixed> $mapping
     * @param array<int, int> $rows media_title_id to the send's row id
     * @return array{sent: int, failed: int, held: int}
     */
    private function sendOne(array $mapping, RemoteTagOperation $operation, array $rows, ?UnansweredSends $unanswered): array
    {
        $mappingId = RowCast::int($mapping['id'] ?? null);
        $connectionId = RowCast::int($mapping['connection_id'] ?? null);
        $provider = RowCast::string($mapping['provider'] ?? null);
        $gateway = $this->gateways->forProvider($provider);
        if ($gateway === null) {
            $this->sends->markFailed(array_values($rows), 'No remote tag support for ' . $provider . '.')->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        $target = $this->connections->forMapping(RowCast::int($mapping['connection_id'] ?? null));
        if ($target === null) {
            $this->sends->markFailed(array_values($rows), 'This link reaches no usable connection.')->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        // The satellite rows of a paused server name the earlier server's items.
        $paused = $this->pause->reason($target->connectionId, $target->name);
        if ($paused !== '') {
            $this->sends->postpone(array_values($rows), $paused)->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        $registered = $this->reach === null ? null : $this->connections->registryConnection($target->connectionId);
        if ($registered !== null && $this->reach !== null && $this->reach->outages([$registered]) !== []) {
            $this->sends->postpone(
                array_values($rows),
                sprintf('%s is unavailable, so its tag changes wait until it answers again.', $target->name),
            )->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => 0, 'held' => 0];
        }

        $isMediaManager = ConnectionRole::forType($provider) === ConnectionRole::MediaManager;
        $remoteKey = $this->linkLabel($target->connectionId, $provider, RowCast::string($mapping['remote_key'] ?? null));
        if ($remoteKey->isFailure()) {
            $this->sends->markFailed(array_values($rows), ReaderMessage::of($remoteKey))->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        $remoteKey = $remoteKey->getValue();
        $proposedName = $isMediaManager ? ServarrTagKey::nameOf($remoteKey) : null;
        $identity = $gateway->ensureRemoteTag(
            $target,
            $proposedName === null ? $remoteKey : '',
            $proposedName ?? RowCast::string($mapping['remote_name'] ?? null),
        );
        $identity->log($this->resultHandler, __METHOD__);
        if ($identity->isFailure()) {
            $this->sends->markFailed(array_values($rows), ReaderMessage::of($identity))->log($this->resultHandler, __METHOD__);
            $unanswered?->note($connectionId, ConnectionFailure::saysItGaveNothing($identity));

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        /** @var RemoteTagIdentity $tag */
        $tag = $identity->getValue();
        if ($proposedName !== null) {
            $stored = $this->storeFoundTag($mapping, $tag);
            if ($stored->isFailure()) {
                $this->sends->markFailed(array_values($rows), ReaderMessage::of($stored))->log($this->resultHandler, __METHOD__);

                return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
            }
        }
        if ($isMediaManager && self::namesAnotherTag($mapping, $tag)) {
            $this->recordName($target->connectionId, $tag);

            return ['sent' => 0, 'failed' => 0, 'held' => $this->holdBack($mapping, $tag->label, [$operation->value => $rows])];
        }

        $items = $this->mirror->itemsFor($target->connectionId, $isMediaManager, array_keys($rows));
        if ($items->isFailure()) {
            $this->sends->markFailed(array_values($rows), ReaderMessage::of($items))->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }
        $byTitle = [];
        foreach ($items->getValue() as $item) {
            $byTitle[$item->mediaTitleId][] = $item;
        }
        // A title with no item there has nothing to send, and the comparison owes it nothing.
        $noItem = array_diff_key($rows, $byTitle);
        if ($noItem !== []) {
            $this->sends->markFailed(array_values($noItem), 'The connection has no item of this title to tag.')->log($this->resultHandler, __METHOD__);
            $unanswered?->note($connectionId, false);
        }

        $errors = [];
        $gaveNothing = true;
        $accepted = [];
        $reported = [];
        $copies = [];
        foreach (array_chunk($items->getValue(), SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE) as $chunk) {
            $applied = $gateway->apply($target, $tag, $chunk, $operation);
            $applied->log($this->resultHandler, __METHOD__);
            if ($applied->isFailure()) {
                $errors[] = ReaderMessage::of($applied);
                $gaveNothing = $gaveNothing && ConnectionFailure::saysItGaveNothing($applied);
                continue;
            }
            /** @var RemoteTagApplyOutcome $outcome */
            $outcome = $applied->getValue();
            if ($outcome->error !== null) {
                $errors[] = $outcome->error;
                $gaveNothing = $gaveNothing && $outcome->unanswered;
            }
            foreach ($outcome->heldElsewhere as $mediaTitleId => $reason) {
                $copies[$mediaTitleId] = $reason;
            }
            foreach ($outcome->acceptedTitleIds as $mediaTitleId) {
                $accepted[$mediaTitleId] = true;
            }
            foreach ($outcome->reported as $state) {
                $reported[] = $state;
            }
        }

        $sentIds = [];
        $failedIds = [];
        foreach ($rows as $mediaTitleId => $rowId) {
            if (isset($copies[$mediaTitleId]) || isset($noItem[$mediaTitleId])) {
                continue;
            }
            if (isset($accepted[$mediaTitleId])) {
                $sentIds[] = $rowId;
            } else {
                $failedIds[] = $rowId;
            }
        }
        if ($sentIds !== []) {
            $this->sends->markSent($sentIds)->log($this->resultHandler, __METHOD__);
        }
        if ($failedIds !== []) {
            $this->sends->markFailed($failedIds, implode(' ', $errors) ?: 'The connection accepted nothing.')->log($this->resultHandler, __METHOD__);
            $unanswered?->note($connectionId, $errors !== [] && $gaveNothing);
        }
        if ($copies !== []) {
            $this->keepCopies($rows, $copies, $target, $tag, $operation);
        }

        $sentTitles = array_values(array_intersect(array_keys($rows), array_keys($accepted)));
        if ($sentTitles !== []) {
            if ($reported !== []) {
                $this->confirmByAnswer($target, $isMediaManager, $reported);
            } elseif (!$gateway->confirmsWrites()) {
                $this->confirmByReadBack($gateway, $target, $tag, $mappingId, $byTitle, $sentTitles);
            }
        }

        return ['sent' => count($sentIds), 'failed' => count($failedIds) + count($noItem), 'held' => 0];
    }

    /**
     * Writes the tags an answer reported into the satellite and records it as a read of those
     * items, which confirms every send it holds.
     *
     * @param list<\App\Library\TitleTags\Remote\RemoteTagItemState> $reported
     */
    private function confirmByAnswer(RemoteTagConnection $target, bool $isMediaManager, array $reported): void
    {
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $isMediaManager
                ? $this->mirror->writeReportedMediaManagerTags($target->connectionId, $reported)
                : $this->mirror->writeReportedLabels($target->connectionId, $reported),
        ) ?? Result::databaseFailure('The answer could not be written into the satellite.');
        $written->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return;
        }
        /** @var list<int> $titleIds */
        $titleIds = $written->getValue();
        $this->reads->record($target->connectionId, $titleIds, true)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Reads back which items hold the link's tag now, for a connection whose write answers no
     * state, writes it into the satellite, and confirms or counts each send.
     *
     * @param array<int, list<RemoteTagItem>> $byTitle
     * @param list<int> $sentTitles
     */
    private function confirmByReadBack(RemoteTagGateway $gateway, RemoteTagConnection $target, RemoteTagIdentity $tag, int $mappingId, array $byTitle, array $sentTitles): void
    {
        $items = [];
        foreach ($sentTitles as $titleId) {
            array_push($items, ...($byTitle[$titleId] ?? []));
        }
        $readBack = $gateway->readBack($target, $tag, $items);
        if ($readBack->isFailure()) {
            // The send stays sent and not confirmed, and the next read settles it.
            $this->logger->info(sprintf(
                'The tag %s sent to %s could not be read back, so the next sync confirms it: %s',
                LogText::name($tag->label),
                LogText::name($target->name),
                $readBack->getMessage(),
            ), LogCategory::forClass(self::class));

            return;
        }
        /** @var array<array-key, bool> $holds */
        $holds = $readBack->getValue();
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->mirror->writeReadBackLabel($target->connectionId, $tag->key, $holds),
        ) ?? Result::databaseFailure('The read-back could not be written into the satellite.');
        $written->log($this->resultHandler, __METHOD__);

        $heldByTitle = [];
        foreach ($sentTitles as $titleId) {
            $all = true;
            $any = false;
            $answered = false;
            foreach ($byTitle[$titleId] ?? [] as $item) {
                if (!array_key_exists($item->remoteId, $holds)) {
                    // An item missing from the answer is unread, not untagged.
                    $all = false;
                    continue;
                }
                $answered = true;
                $all = $all && $holds[$item->remoteId];
                $any = $any || $holds[$item->remoteId];
            }
            if ($answered) {
                $heldByTitle[$titleId] = ['all' => $all, 'any' => $any];
            }
        }
        $this->reads->confirmSends($mappingId, $heldByTitle)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<int, int> $rows
     * @param array<int, string> $copies
     */
    private function keepCopies(array $rows, array $copies, RemoteTagConnection $target, RemoteTagIdentity $tag, RemoteTagOperation $operation): void
    {
        $names = $this->titleNames(array_keys($copies));
        foreach ($copies as $mediaTitleId => $where) {
            $rowId = $rows[$mediaTitleId] ?? null;
            if ($rowId === null) {
                continue;
            }
            $reason = self::copyReason($target->name, $tag->label, $names[$mediaTitleId] ?? ('title ' . $mediaTitleId), $where, $operation);
            $this->sends->markCopy([$rowId], $reason)->log($this->resultHandler, __METHOD__);
            $this->logger->info($reason, LogCategory::forClass(self::class));
        }
    }

    /** The reason the send of a copy stores and its log line reads. */
    public static function copyReason(string $connectionName, string $tagLabel, string $titleName, string $where, RemoteTagOperation $operation): string
    {
        return sprintf(
            '%s was not sent to %s, because %s is a copy. %s Only the title in that folder sends tags to it.',
            $operation === RemoteTagOperation::Add ? 'Adding tag ' . $tagLabel : 'Removing tag ' . $tagLabel,
            $connectionName,
            $titleName,
            $where,
        );
    }

    /**
     * Whether the app answered another name for a link's tag id than the one the link was made on.
     *
     * @param array<string, mixed> $mapping
     */
    private static function namesAnotherTag(array $mapping, RemoteTagIdentity $tag): bool
    {
        $kept = RowCast::string($mapping['remote_name'] ?? null);

        return $kept !== ''
            && ctype_digit(RowCast::string($mapping['remote_key'] ?? null))
            && UnicodeLower::lower($kept) !== UnicodeLower::lower($tag->label);
    }

    /**
     * Stores the number and the name of the tag a link's first send found or made in place of the
     * name the link was keyed by. A tag another link on the connection holds is refused.
     *
     * @param array<string, mixed> $mapping
     * @return Result<int>
     */
    private function storeFoundTag(array $mapping, RemoteTagIdentity $tag): Result
    {
        $mappingId = RowCast::int($mapping['id'] ?? null);
        $outcome = $this->mediaWriteTransaction->run(function () use ($mapping, $mappingId, $tag): Result {
            $holder = $this->runner->fetchOne(
                'SELECT t.label FROM tag_mappings m JOIN tags t ON t.id = m.tag_id
                  WHERE m.connection_id = :connection_id AND m.remote_key = :remote_key AND m.id <> :id',
                [
                    ':connection_id' => [RowCast::int($mapping['connection_id'] ?? null), SQLITE3_INTEGER],
                    ':remote_key' => [$tag->key, SQLITE3_TEXT],
                    ':id' => [$mappingId, SQLITE3_INTEGER],
                ],
                'link holding the found tag',
                LogCategory::forClass(self::class),
            );
            if ($holder->isFailure()) {
                return $holder;
            }
            if ($holder->getValue() !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    '%s tag %s “%s” is already linked to %s here, so %s was not sent to it. Unlink one of the two links in the tag editor.',
                    RowCast::string($mapping['connection_name'] ?? null),
                    $tag->key,
                    LogText::name($tag->label),
                    RowCast::string($holder->getValue()['label'] ?? null),
                    RowCast::string($mapping['tag_label'] ?? null),
                ));
            }

            return $this->runner->execute(
                'UPDATE tag_mappings SET remote_key = :remote_key, remote_name = :remote_name, updated_at = :updated_at
                  WHERE id = :id AND remote_key = :was',
                [
                    ':remote_key' => [$tag->key, SQLITE3_TEXT],
                    ':remote_name' => [$tag->label, SQLITE3_TEXT],
                    ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                    ':id' => [$mappingId, SQLITE3_INTEGER],
                    ':was' => [RowCast::string($mapping['remote_key'] ?? null), SQLITE3_TEXT],
                ],
                'store the found tag on the link',
                LogCategory::forClass(self::class),
            );
        }) ?? Result::databaseFailure('The tag the send found could not be stored on its link.');

        return $outcome->log($this->resultHandler, __METHOD__)->withCategory(LogCategory::forClass(self::class));
    }

    /** Writes the name the app answered for a tag id into the catalog, which logs the Events row once per new name. */
    private function recordName(int $connectionId, RemoteTagIdentity $tag): void
    {
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->satellites->upsertMediaTags($connectionId, [['id' => (int) $tag->key, 'label' => $tag->label]]),
        ) ?? Result::databaseFailure('The connection tag name could not be recorded.');
        $written->log($this->resultHandler, __METHOD__);
    }

    /**
     * Keeps a held link's sends waiting with the reason, without using an attempt.
     *
     * @param array<string, mixed> $mapping
     * @param array<string, array<int, int>> $byOperation
     */
    private function holdBack(array $mapping, string $appName, array $byOperation): int
    {
        $ids = [];
        foreach ($byOperation as $rows) {
            array_push($ids, ...array_values($rows));
        }
        $reason = HeldTagLink::message(
            RowCast::string($mapping['tag_label'] ?? null),
            RowCast::string($mapping['connection_name'] ?? null),
            RowCast::string($mapping['remote_key'] ?? null),
            $appName,
            RowCast::string($mapping['remote_name'] ?? null),
            RowCast::bool($mapping['app_empty'] ?? null),
        );
        $this->sends->postpone($ids, $reason)->log($this->resultHandler, __METHOD__);

        return count($ids);
    }

    /**
     * @param list<int> $mediaTitleIds
     * @return array<int, string>
     */
    private function titleNames(array $mediaTitleIds): array
    {
        $fetched = $this->runner->fetchAll(
            'SELECT id, COALESCE(title, artist) AS title FROM media_titles WHERE id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [Json::encodeValue(array_values($mediaTitleIds)) ?? '[]', SQLITE3_TEXT]],
            'titles of copies',
            LogCategory::forClass(self::class),
        );
        $fetched->log($this->resultHandler, __METHOD__);
        if ($fetched->isFailure()) {
            return [];
        }
        $out = [];
        foreach ($fetched->getValue() as $row) {
            $name = trim(RowCast::string($row['title'] ?? null));
            if ($name !== '') {
                $out[RowCast::int($row['id'] ?? null)] = $name;
            }
        }

        return $out;
    }

    /** @return Result<array<int, array<string, mixed>>> */
    private function mappingsById(): Result
    {
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $fetched = $this->runner->fetchAll(
            'SELECT m.id, c.type AS provider, m.connection_id, m.remote_key, m.remote_name, m.tag_id,
                    m.direction, m.enabled, c.name AS connection_name, t.label AS tag_label, '
                . HeldTagLink::columnsSql('m') . '
               FROM tag_mappings m
               JOIN connections c ON c.id = m.connection_id
               JOIN tags t ON t.id = m.tag_id',
            [],
            'links for sends',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $out = [];
        foreach ($fetched->getValue() as $row) {
            if (!RowCast::bool($row['enabled'] ?? null)) {
                continue;
            }
            if (!in_array(RowCast::string($row['direction'] ?? null), ['outbound', 'bidirectional'], true)) {
                continue;
            }
            $out[RowCast::int($row['id'] ?? null)] = $row;
        }

        return Result::successWithArray($out);
    }
}
