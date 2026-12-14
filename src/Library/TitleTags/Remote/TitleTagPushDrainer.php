<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\MediaServerPause;

/**
 * Sends the queued pushes and mirrors what landed into the satellite column.
 *
 * Removes go before adds, so a mapping that lost and gained titles in one pass never
 * leaves the remote holding both states. Each chunk's mirror commits in its own
 * transaction before any owed push row clears, so a crash between two chunks leaves the
 * rest queued rather than lost.
 *
 * A row clears when the mapping's connection accepted the change for every satellite row
 * holding the title, or holds no copy of it. A row the connection took back on any of them is
 * refused, with one warning for the link and title, and is not sent again for the same intent.
 *
 * A held link sends nothing, and its rows wait without using an attempt. A Servarr app that
 * answers another name for the link's tag id when the push asks holds the link there and then,
 * as {@see HeldTagLink} says.
 */
final class TitleTagPushDrainer
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagOwedPushRepository $owedPushes,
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
     * Sends every queued push, one batch of `$batchSize` at a time.
     *
     * The loop terminates because each batch either deletes its rows or pushes their
     * `available_at` past now, so the ready set shrinks. A batch that claims exactly
     * the rows the previous one claimed made no progress and stops the loop, which is
     * what a failing delete would otherwise turn into a spin.
     *
     * `$onBatch` receives each batch's sent and failed counts, for a caller reporting
     * progress. The pushes of a held link count as `held` and not as failed, because they wait
     * for a person to look at the link rather than for an app that refused them.
     *
     * @param (callable(int, int): void)|null $onBatch
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    public function drainAll(
        int $batchSize = SettingsRegistry::TITLE_TAG_PUSH_TASK_BATCH_SIZE,
        ?callable $onBatch = null,
    ): Result {
        $sent = 0;
        $failed = 0;
        $held = 0;
        $previousIds = null;
        while (true) {
            $ready = $this->owedPushes->claimReady($batchSize);
            if ($ready->isFailure()) {
                return $ready;
            }
            $rows = $ready->getValue();
            if ($rows === []) {
                break;
            }
            $ids = array_map(static fn(array $row): int => $row['id'], $rows);
            if ($ids === $previousIds) {
                break;
            }
            $previousIds = $ids;

            $batch = $this->send($rows);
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
     * What a drain sent, what is still queued after a failure, and what waits on a held link. A
     * run that drains twice states it once, with what both sent and what the last one left.
     */
    public static function drainSentence(int $sent, int $failed, int $held): string
    {
        return sprintf('%s tag push(es) sent, %d still queued after a failure.', CountFormatter::format($sent), $failed)
            . ($held > 0 ? sprintf(' %s wait on a held link.', CountFormatter::format($held)) : '');
    }

    /**
     * Sends up to `$limit` queued pushes, those of `$firstMappingIds` before any other, which
     * {@see TitleTagOwedPushRepository::claimReady()} orders.
     *
     * @param list<int> $firstMappingIds
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    public function drain(int $limit, array $firstMappingIds = []): Result
    {
        $ready = $this->owedPushes->claimReady($limit, $firstMappingIds);
        if ($ready->isFailure()) {
            return $ready;
        }
        if ($ready->getValue() === []) {
            return Result::successWithArray(['sent' => 0, 'failed' => 0, 'held' => 0], 'No tag pushes queued.', LogLevel::Debug);
        }

        return $this->send($ready->getValue());
    }

    /**
     * Sends one claimed batch.
     *
     * @param list<array{id: int, mapping_id: int, media_title_id: int, operation: string}> $ready
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    private function send(array $ready): Result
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
                // The mapping is gone, disabled, or pulls only. Nothing is written to a
                // remote for a mapping the user did not leave pushing, so in all three cases
                // the queued rows are dropped rather than held.
                $this->owedPushes->deleteForMapping($mappingId)->log($this->resultHandler, __METHOD__);
                continue;
            }
            if (HeldTagLink::isHeldRow($mapping)) {
                $held += $this->holdBack($mapping, RowCast::string($mapping['app_name'] ?? null), $byOperation);
                continue;
            }

            // Removes first, so a mapping that lost and gained titles in the same pass does
            // not leave the remote carrying both states.
            foreach ([RemoteTagOperation::Remove, RemoteTagOperation::Add] as $operation) {
                $rows = $byOperation[$operation->value] ?? [];
                if ($rows === []) {
                    continue;
                }
                $outcome = $this->sendOne($mapping, $operation, $rows);
                $sent += $outcome['sent'];
                $failed += $outcome['failed'];
                $held += $outcome['held'];
            }
        }

        return Result::successWithArray(
            ['sent' => $sent, 'failed' => $failed, 'held' => $held],
            self::drainSentence($sent, $failed, $held),
        );
    }

    /**
     * @param array<string, mixed> $mapping
     * @param array<int, int> $rows media_title_id to owed push row id
     * @return array{sent: int, failed: int, held: int}
     */
    private function sendOne(array $mapping, RemoteTagOperation $operation, array $rows): array
    {
        $provider = RowCast::string($mapping['provider'] ?? null);
        $gateway = $this->gateways->forProvider($provider);
        if ($gateway === null) {
            $this->owedPushes->markFailed(array_values($rows), 'No remote tag support for ' . $provider . '.')
                ->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }

        $target = $this->connections->forMapping(RowCast::int($mapping['connection_id'] ?? null));
        $targets = $target === null ? [] : [$target];
        if ($targets === []) {
            $this->owedPushes->markFailed(array_values($rows), 'This mapping reaches no usable connection.')
                ->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }

        // The satellite rows of a paused server name the earlier server's items.
        $paused = $this->pause->reason($target->connectionId, $target->name);
        if ($paused !== '') {
            $this->owedPushes->postpone(array_values($rows), $paused)->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => count($rows), 'held' => 0];
        }

        // A connection the connection monitor holds unavailable is sent nothing, because the
        // request cannot succeed, and its pushes wait a backoff without counting an attempt.
        $registered = $this->reach === null ? null : $this->connections->registryConnection($target->connectionId);
        if ($registered !== null && $this->reach !== null && $this->reach->outages([$registered]) !== []) {
            $this->owedPushes->postpone(
                array_values($rows),
                sprintf('%s is unavailable, so its tag changes wait until it answers again.', $target->name),
            )->log($this->resultHandler, __METHOD__);

            return ['sent' => 0, 'failed' => 0, 'held' => 0];
        }

        $isMediaManager = ConnectionRole::forType($provider) === ConnectionRole::MediaManager;
        $acceptedBy = [];
        $revertedBy = [];
        $copies = [];
        $heldBy = [];
        $probed = 0;
        $errors = [];
        $revertedTag = null;

        foreach ($targets as $target) {
            // A Servarr link to a tag the app did not have yet is keyed by the tag's name, which
            // the gateway finds or makes by that name rather than read as a tag number.
            $remoteKey = RowCast::string($mapping['remote_key'] ?? null);
            $proposedName = $isMediaManager ? ServarrTagKey::nameOf($remoteKey) : null;
            $identity = $gateway->ensureRemoteTag(
                $target,
                $proposedName === null ? $remoteKey : '',
                $proposedName ?? RowCast::string($mapping['remote_name'] ?? null),
            );
            $identity->log($this->resultHandler, __METHOD__);
            if ($identity->isFailure()) {
                $errors[] = ReaderMessage::of($identity);
                continue;
            }
            /** @var RemoteTagIdentity $tag */
            $tag = $identity->getValue();
            if ($proposedName !== null) {
                $stored = $this->storeFoundTag($mapping, $tag);
                if ($stored->isFailure()) {
                    $errors[] = ReaderMessage::of($stored);
                    continue;
                }
            }
            if ($isMediaManager && self::namesAnotherTag($mapping, $tag)) {
                $this->recordName($target->connectionId, $tag);

                return ['sent' => 0, 'failed' => 0, 'held' => $this->holdBack($mapping, $tag->label, [$operation->value => $rows])];
            }

            $items = $this->mirror->itemsFor($target->connectionId, $isMediaManager, array_keys($rows));
            if ($items->isFailure()) {
                $errors[] = ReaderMessage::of($items);
                continue;
            }
            $probed++;
            foreach ($items->getValue() as $item) {
                $heldBy[$item->mediaTitleId] = ($heldBy[$item->mediaTitleId] ?? 0) + 1;
            }

            foreach (array_chunk($items->getValue(), SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE) as $chunk) {
                $applied = $gateway->apply($target, $tag, $chunk, $operation);
                $applied->log($this->resultHandler, __METHOD__);
                if ($applied->isFailure()) {
                    $errors[] = ReaderMessage::of($applied);
                    continue;
                }
                /** @var RemoteTagApplyOutcome $outcome */
                $outcome = $applied->getValue();
                if ($outcome->error !== null) {
                    $errors[] = $outcome->error;
                }
                foreach ($outcome->heldElsewhere as $mediaTitleId => $reason) {
                    $copies[$mediaTitleId] = [$target, $tag, $reason];
                }
                if ($outcome->acceptedTitleIds === []) {
                    continue;
                }

                // The mirror succeeds before the owed pushes clear, because a satellite column still
                // describing the state before the push is what makes the next inbound sweep
                // undo the change the user just made.
                $written = $this->mediaWriteTransaction->run(
                    fn(): Result => $this->mirror->mirrorOutcome(
                        $isMediaManager,
                        $target->connectionId,
                        $outcome,
                        $tag->key,
                        $operation,
                    ),
                ) ?? Result::databaseFailure('The satellite mirror transaction failed.');
                $written->log($this->resultHandler, __METHOD__);
                if ($written->isFailure()) {
                    $errors[] = ReaderMessage::of($written);
                    continue;
                }
                foreach ($outcome->keptTitleIds() as $mediaTitleId) {
                    $acceptedBy[$mediaTitleId] = ($acceptedBy[$mediaTitleId] ?? 0) + 1;
                }
                foreach ($outcome->revertedTitleIds as $mediaTitleId) {
                    $revertedBy[$mediaTitleId] = $target;
                    $revertedTag = $tag;
                }
            }
        }

        // A title counts as sent when every satellite row holding it took the change.
        //
        // A title the connection does not hold is dropped rather than retried, because the
        // mapping cannot reach it and the difference pass will not ask again. That is only
        // knowable when the connection answered, so a connection that could not be probed
        // keeps the row.
        $allProbed = $probed === count($targets);
        $done = [];
        $sentCount = 0;
        $stillOwed = [];
        $refused = [];
        $unsentCopies = [];
        foreach ($rows as $mediaTitleId => $owedPushId) {
            if (isset($copies[$mediaTitleId])) {
                $unsentCopies[$mediaTitleId] = $owedPushId;
                continue;
            }
            if (isset($revertedBy[$mediaTitleId])) {
                $refused[$mediaTitleId] = $owedPushId;
                continue;
            }
            $holders = $heldBy[$mediaTitleId] ?? 0;
            if ($holders > 0 && ($acceptedBy[$mediaTitleId] ?? 0) === $holders) {
                $done[] = $owedPushId;
                $sentCount++;
                continue;
            }
            if ($holders === 0 && $allProbed) {
                $done[] = $owedPushId;
                continue;
            }
            $stillOwed[] = $owedPushId;
        }

        if ($done !== []) {
            $this->owedPushes->delete($done)->log($this->resultHandler, __METHOD__);
        }
        if ($stillOwed !== []) {
            $this->owedPushes->markFailed($stillOwed, implode(' ', $errors) ?: 'The remote accepted nothing.')
                ->log($this->resultHandler, __METHOD__);
        }
        if ($refused !== [] && $revertedTag !== null) {
            $this->refuse($refused, $revertedBy, $revertedTag, $operation);
        }
        if ($unsentCopies !== []) {
            $this->keepCopies($unsentCopies, $copies, $operation);
        }

        return ['sent' => $sentCount, 'failed' => count($stillOwed), 'held' => 0];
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
     * Stores the number and the name of the tag a link's first push found or made in place of the
     * name the link was keyed by, so the link is held like any other when the app later shows
     * another name for that number. A tag another link on the connection already holds is
     * refused, because two links would then mean one app tag.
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
        }) ?? Result::databaseFailure('The tag the push found could not be stored on its link.');

        return $outcome->log($this->resultHandler, __METHOD__)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the name the app answered for a tag id into the catalog, which can come before the
     * next catalog read. The catalog write logs the Events row, once per new name.
     */
    private function recordName(int $connectionId, RemoteTagIdentity $tag): void
    {
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->satellites->upsertMediaTags($connectionId, [['id' => (int) $tag->key, 'label' => $tag->label]]),
        ) ?? Result::databaseFailure('The connection tag name could not be recorded.');
        $written->log($this->resultHandler, __METHOD__);
    }

    /**
     * Keeps a held link's queued pushes owed with the reason, without using an attempt, and
     * returns how many.
     *
     * @param array<string, mixed> $mapping
     * @param array<string, array<int, int>> $byOperation operation to media_title_id to owed push row id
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
        $this->owedPushes->postpone($ids, $reason)->log($this->resultHandler, __METHOD__);

        return count($ids);
    }

    /**
     * Marks the rows a connection took back as refused and logs one warning per title.
     *
     * The warning appears once per link and title, because a refused row is not sent again
     * until the title's intent for the tag changes.
     *
     * @param array<int, int> $refused media_title_id to owed push row id
     * @param array<int, RemoteTagConnection> $revertedBy media_title_id to the connection that reverted it
     */
    private function refuse(array $refused, array $revertedBy, RemoteTagIdentity $tag, RemoteTagOperation $operation): void
    {
        $names = $this->titleNames(array_keys($refused));
        foreach ($refused as $mediaTitleId => $owedPushId) {
            $reason = self::refusalReason($revertedBy[$mediaTitleId]->name, $tag->label, $names[$mediaTitleId] ?? ('title ' . $mediaTitleId), $operation);
            $this->owedPushes->markRefused([$owedPushId], $reason)->log($this->resultHandler, __METHOD__);
            $this->logger->warning($reason, LogCategory::forClass(self::class));
        }
    }

    /**
     * Marks the rows of copies as refused and logs which folder the remote holds the item at.
     *
     * A copy writes nothing to the remote, and its row is not sent again until the title's
     * intent for the tag changes, so the line appears once per link and title.
     *
     * @param array<int, int> $unsent media_title_id to owed push row id
     * @param array<int, array{RemoteTagConnection, RemoteTagIdentity, string}> $copies
     */
    private function keepCopies(array $unsent, array $copies, RemoteTagOperation $operation): void
    {
        $names = $this->titleNames(array_keys($unsent));
        foreach ($unsent as $mediaTitleId => $owedPushId) {
            [$target, $tag, $where] = $copies[$mediaTitleId];
            $reason = self::copyReason($target->name, $tag->label, $names[$mediaTitleId] ?? ('title ' . $mediaTitleId), $where, $operation);
            $this->owedPushes->markRefused([$owedPushId], $reason, copy: true)->log($this->resultHandler, __METHOD__);
            $this->logger->info($reason, LogCategory::forClass(self::class));
        }
    }

    /** The reason the row of a copy stores and its log line reads. */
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

    /** The reason a refused row stores and its Events warning reads. */
    public static function refusalReason(string $connectionName, string $tagLabel, string $titleName, RemoteTagOperation $operation): string
    {
        return $operation === RemoteTagOperation::Add
            ? sprintf('%s removed tag %s from %s again as soon as it was added, usually by an auto tagging rule. The add is not sent again until the tag changes on this title.', $connectionName, $tagLabel, $titleName)
            : sprintf('%s added tag %s back to %s as soon as it was removed, usually by an auto tagging rule. The removal is not sent again until the tag changes on this title.', $connectionName, $tagLabel, $titleName);
    }

    /**
     * @param list<int> $mediaTitleIds
     * @return array<int, string>
     */
    private function titleNames(array $mediaTitleIds): array
    {
        $placeholders = [];
        $bindings = [];
        foreach ($mediaTitleIds as $index => $id) {
            $placeholder = ':title' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
        }

        /* sql-identifier: a run of named placeholders, one per bound id */
        $fetched = $this->runner->fetchAll(
            'SELECT id, COALESCE(title, artist) AS title FROM media_titles WHERE id IN (' . implode(', ', $placeholders) . ')',
            $bindings,
            'refused push titles',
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
            'mappings for drain',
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
