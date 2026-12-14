<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DueTime;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Reads and writes `tag_owed_pushes`, the intent behind an outbound tag mapping.
 *
 * A row is unique per mapping and title and holds the latest intent, so enqueuing a remove
 * over a pending add replaces it rather than queueing both. Nothing here logs a `Result`,
 * because callers do.
 *
 * A refused row records a push the remote took back before answering. It is never claimed,
 * counted as pending or revived by the same intent, so a rule in the app that strips a tag
 * does not draw the same push on every reconcile. A different intent replaces it.
 */
final class TitleTagOwedPushRepository
{
    /** The attempt count of a refused row, which no retry reaches. */
    public const int REFUSED_ATTEMPTS = SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS + 1;

    /** The attempt count of a copy's refused row, which reads as refused everywhere else. */
    public const int COPY_ATTEMPTS = self::REFUSED_ATTEMPTS + 1;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records one intent per mapping and title, replacing whatever was pending.
     *
     * The attempt counter and the backoff reset on replacement, because a new intent has not
     * failed yet and inheriting an exhausted row's state would leave it unsent. A refused row
     * with the same operation is kept as it is.
     *
     * @param list<array{mapping_id: int, media_title_id: int, operation: RemoteTagOperation}> $rows
     * @return Result<int> rows written
     */
    public function enqueue(array $rows): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0, 'Nothing to enqueue.', LogLevel::Debug);
        }

        // One entry per mapping and title, last intent winning. The upsert says the same
        // thing across statements, and a pair repeated inside one multi-row VALUES list is a
        // second write to a row the same statement inserted, which some SQLite builds
        // refuse.
        $usable = [];
        foreach ($rows as $row) {
            if ($row['mapping_id'] < 1 || $row['media_title_id'] < 1) {
                continue;
            }
            $usable[$row['mapping_id'] . ':' . $row['media_title_id']] = $row;
        }
        $usable = array_values($usable);
        if ($usable === []) {
            return Result::successWithInt(0, 'Nothing to enqueue.', LogLevel::Debug);
        }

        // Many rows per statement rather than one statement per row. A first outbound sync on
        // a large library queues tens of thousands of rows, and one commit per row is what
        // makes that minutes.
        $now = DbClock::now();
        $written = 0;
        foreach (array_chunk($usable, SettingsRegistry::TITLE_TAG_OWED_PUSH_INSERT_ROWS) as $chunk) {
            $tuples = [];
            $bindings = [':now' => [$now, SQLITE3_TEXT]];
            foreach ($chunk as $index => $row) {
                $tuples[] = sprintf('(:mapping%d, :title%d, :operation%d, 0, NULL, :now, :now, :now)', $index, $index, $index);
                $bindings[':mapping' . $index] = [$row['mapping_id'], SQLITE3_INTEGER];
                $bindings[':title' . $index] = [$row['media_title_id'], SQLITE3_INTEGER];
                $bindings[':operation' . $index] = [$row['operation']->value, SQLITE3_TEXT];
            }

            /* sql-identifier: a run of named placeholders, one per bound row */
            $result = $this->runner->execute(
                'INSERT INTO tag_owed_pushes
                     (mapping_id, media_title_id, operation, attempts, last_error,
                      available_at, created_at, updated_at)
                 VALUES ' . implode(', ', $tuples) . '
                 ON CONFLICT(mapping_id, media_title_id) DO UPDATE SET
                     operation    = excluded.operation,
                     attempts     = 0,
                     last_error   = NULL,
                     available_at = excluded.available_at,
                     updated_at   = excluded.updated_at
                 WHERE NOT (tag_owed_pushes.attempts >= :refused AND tag_owed_pushes.operation = excluded.operation)',
                $bindings + [':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER]],
                'enqueue tag push',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written += $result->getValue();
        }

        return Result::successWithInt($written, sprintf('%s tag push(es) queued.', CountFormatter::format($written)), LogLevel::Debug);
    }

    /**
     * Rows whose backoff has elapsed and whose attempts are not exhausted, lowest mapping id
     * first, so one mapping's chunk stays together.
     *
     * The rows of `$firstMappingIds` come before every other row, in the same order among
     * themselves, so a save that just made a link sends that link's pushes within its limit
     * whatever older pushes wait. Every other caller passes none and keeps the plain order.
     *
     * @param list<int> $firstMappingIds
     * @return Result<list<array{id: int, mapping_id: int, media_title_id: int, operation: string}>>
     */
    public function claimReady(int $limit, array $firstMappingIds = []): Result
    {
        $first = SqlFragment::inList('mapping_id', $firstMappingIds, new SqlPlaceholderAllocator());
        /* sql-identifier: a placeholder list from SqlFragment::inList, every value bound */
        $fetched = $this->runner->fetchAll(
            'SELECT id, mapping_id, media_title_id, operation
               FROM tag_owed_pushes
              WHERE ' . DueTime::condition('available_at', ':now', SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS * SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS)->sql . ' AND attempts < :max_attempts
              ORDER BY CASE WHEN ' . $first->sql . ' THEN 0 ELSE 1 END, mapping_id, operation, id
              LIMIT :limit',
            [
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':max_attempts' => [SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, SQLITE3_INTEGER],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
                ...$first->bindings,
            ],
            'claimReady',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $out[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
                'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                'operation' => RowCast::string($row['operation'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * @param list<int> $ids
     * @return Result<int>
     */
    public function delete(array $ids): Result
    {
        return $this->byIds($ids, 'DELETE FROM tag_owed_pushes WHERE id IN (%s)', [], 'delete tag push rows');
    }

    /**
     * Records a failed attempt and pushes the row's next try out.
     *
     * The delay grows with the attempt count, so a remote that is down is retried a few times
     * over half an hour rather than on every drain.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function markFailed(array $ids, string $error): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_owed_pushes
                SET attempts     = attempts + 1,
                    last_error   = :error,
                    available_at = datetime(:now, '+' || ((attempts + 1) * :backoff) || ' seconds'),
                    updated_at   = :now
              WHERE id IN (%s)",
            [
                ':error' => [mb_substr($error, 0, 500), SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':backoff' => [SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, SQLITE3_INTEGER],
            ],
            'mark tag push failed',
        );
    }

    /**
     * Puts rows off for one backoff without counting an attempt, for a connection that is paused,
     * with the reason a status line shows.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function postpone(array $ids, string $reason): Result
    {
        return $this->byIds(
            $ids,
            "UPDATE tag_owed_pushes
                SET last_error   = :error,
                    available_at = datetime(:now, '+' || :backoff || ' seconds'),
                    updated_at   = :now
              WHERE id IN (%s)",
            [
                ':error' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':backoff' => [SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, SQLITE3_INTEGER],
            ],
            'postpone tag push',
        );
    }

    /**
     * Marks rows whose push the remote took back, or the rows of a copy that sends nothing,
     * with the reason a status line shows.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function markRefused(array $ids, string $reason, bool $copy = false): Result
    {
        return $this->byIds(
            $ids,
            'UPDATE tag_owed_pushes
                SET attempts = :refused, last_error = :error, updated_at = :now
              WHERE id IN (%s)',
            [
                ':refused' => [$copy ? self::COPY_ATTEMPTS : self::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
                ':error' => [mb_substr($reason, 0, 500), SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'mark tag push refused',
        );
    }

    /**
     * One mapping's refused rows, keyed by title.
     *
     * @return Result<array<int, array{id: int, operation: string}>>
     */
    public function refusedForMapping(int $mappingId): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT id, media_title_id, operation FROM tag_owed_pushes
              WHERE mapping_id = :mapping_id AND attempts >= :refused',
            [
                ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                ':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
            ],
            'refusedForMapping',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)] = [
                'id' => RowCast::int($row['id'] ?? null),
                'operation' => RowCast::string($row['operation'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * One title's refused rows. `copy` marks a row the title never sent because it is a copy,
     * and `reason` is the stored line.
     *
     * @return Result<list<array{mapping_id: int, operation: string, copy: bool, reason: string}>>
     */
    public function refusedForTitle(int $mediaTitleId): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT mapping_id, operation, attempts, last_error FROM tag_owed_pushes WHERE media_title_id = :title AND attempts >= :refused ORDER BY mapping_id',
            [':title' => [$mediaTitleId, SQLITE3_INTEGER], ':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER]],
            'refused tag pushes for title',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
            'operation' => RowCast::string($row['operation'] ?? null),
            'copy' => RowCast::int($row['attempts'] ?? null) >= self::COPY_ATTEMPTS,
            'reason' => RowCast::string($row['last_error'] ?? null),
        ], $read->getValue()), 'Refused tag pushes loaded.', LogLevel::Debug)->withCause($read);
    }

    /**
     * One title's rows still queued for the named mappings, refused rows left out.
     *
     * @param list<int> $mappingIds
     * @return Result<list<array{id: int, mapping_id: int, operation: string}>>
     */
    public function queuedForTitle(int $mediaTitleId, array $mappingIds): Result
    {
        if ($mappingIds === []) {
            return Result::successWithArray([]);
        }
        $placeholders = [];
        $bindings = [
            ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
        ];
        foreach (array_values($mappingIds) as $index => $id) {
            $placeholder = ':mapping' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
        }

        /* sql-identifier: a run of named placeholders, one per bound mapping id */
        $fetched = $this->runner->fetchAll(
            'SELECT id, mapping_id, operation FROM tag_owed_pushes
              WHERE media_title_id = :media_title_id AND attempts < :refused
                AND mapping_id IN (' . implode(', ', $placeholders) . ')
              ORDER BY id',
            $bindings,
            'queuedForTitle',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $out[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
                'operation' => RowCast::string($row['operation'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * Rows still queued for one mapping, whether or not their backoff has elapsed.
     *
     * @return Result<int>
     */
    public function pendingForMapping(int $mappingId): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT COUNT(*) AS pending FROM tag_owed_pushes WHERE mapping_id = :mapping_id AND attempts < :refused',
            [
                ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                ':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
            ],
            'pendingForMapping',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithInt(RowCast::int($fetched->getValue()[0]['pending'] ?? null));
    }

    /**
     * Deletes a pair's queued or refused intent.
     *
     * @return Result<int>
     */
    public function deleteForPair(int $mappingId, int $mediaTitleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_owed_pushes WHERE mapping_id = :mapping_id AND media_title_id = :title_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'delete tag push for pair',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function deleteForMapping(int $mappingId): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_owed_pushes WHERE mapping_id = :mapping_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'delete tag push rows for mapping',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Pending counts and last error per mapping, within the chosen connections.
     *
     * A refused row counts only under `refused`, and its reason is not the mapping's last error.
     * The rows of a held link count under `waiting` and not under `failed`, because they wait
     * for a person to look at the link rather than for an app that refused them, and
     * `waiting_reason` says why the link is held, built from the link as the drain builds it. A
     * row the app refused before the hold still waits out its retry delay, so the drain has not
     * reached it and its own error is that older refusal.
     *
     * @param list<int>|null $connectionIds Null covers every connection.
     * @return Result<array<int, array{pending: int, failed: int, stuck: int, refused: int, last_error: string, waiting: int, waiting_reason: string}>>
     */
    public function statusByMapping(?array $connectionIds = null): Result
    {
        $connectionIdsJson = Json::encodeValue($connectionIds);
        if ($connectionIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode connection_ids as JSON: ' . json_last_error_msg());
        }

        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $fetched = $this->runner->fetchAll(
            'SELECT p.mapping_id,
                    SUM(CASE WHEN p.attempts < :refused THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN p.attempts < :refused AND p.last_error IS NOT NULL AND p.last_error != :empty AND NOT held.is_held THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN p.attempts >= :max_attempts AND p.attempts < :refused THEN 1 ELSE 0 END) AS stuck,
                    SUM(CASE WHEN p.attempts >= :refused THEN 1 ELSE 0 END) AS refused,
                    COALESCE(MAX(CASE WHEN p.attempts < :refused THEN p.last_error END), :empty) AS last_error,
                    SUM(CASE WHEN p.attempts < :refused AND held.is_held THEN 1 ELSE 0 END) AS waiting,
                    held.tag_label, held.connection_name, held.remote_key, held.remote_name,
                    held.app_name, held.app_empty
               FROM tag_owed_pushes p
               JOIN tag_mappings m ON m.id = p.mapping_id
               JOIN (SELECT m.id AS mapping_id, ' . HeldTagLink::isHeldSql('m') . ' AS is_held,
                            t.label AS tag_label, c.name AS connection_name, m.remote_key, m.remote_name, '
                . HeldTagLink::columnsSql('m') . '
                       FROM tag_mappings m
                       JOIN connections c ON c.id = m.connection_id
                       JOIN tags t ON t.id = m.tag_id) held ON held.mapping_id = p.mapping_id
              WHERE (:connection_ids IS NULL OR m.connection_id IN (SELECT value FROM json_each(:connection_ids)))
              GROUP BY p.mapping_id',
            [
                ':max_attempts' => [SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, SQLITE3_INTEGER],
                ':refused' => [self::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
                ':empty' => ['', SQLITE3_TEXT],
                ':connection_ids' => $connectionIds === null ? [null, SQLITE3_NULL] : [$connectionIdsJson, SQLITE3_TEXT],
            ],
            'statusByMapping',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $out = [];
        foreach ($fetched->getValue() as $row) {
            $waiting = RowCast::int($row['waiting'] ?? null);
            $out[RowCast::int($row['mapping_id'] ?? null)] = [
                'pending' => RowCast::int($row['pending'] ?? null),
                'failed' => RowCast::int($row['failed'] ?? null),
                'stuck' => RowCast::int($row['stuck'] ?? null),
                'refused' => RowCast::int($row['refused'] ?? null),
                'last_error' => RowCast::string($row['last_error'] ?? null),
                'waiting' => $waiting,
                'waiting_reason' => $waiting === 0 ? '' : HeldTagLink::message(
                    RowCast::string($row['tag_label'] ?? null),
                    RowCast::string($row['connection_name'] ?? null),
                    RowCast::string($row['remote_key'] ?? null),
                    RowCast::string($row['app_name'] ?? null),
                    RowCast::string($row['remote_name'] ?? null),
                    RowCast::bool($row['app_empty'] ?? null),
                ),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * @param list<int> $ids
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    private function byIds(array $ids, string $sqlTemplate, array $bindings, string $context): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithInt(0, 'No rows named.', LogLevel::Debug);
        }

        $changed = 0;
        foreach (array_chunk($ids, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $chunkBindings = $bindings;
            foreach ($chunk as $index => $id) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $chunkBindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }
            /* sql-identifier: a run of named placeholders, one per bound row */
            $result = $this->runner->execute(
                sprintf($sqlTemplate, implode(', ', $placeholders)),
                $chunkBindings,
                $context,
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $changed += $result->getValue();
        }

        return Result::successWithInt($changed);
    }
}
