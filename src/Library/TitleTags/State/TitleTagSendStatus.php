<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\HeldTagLink;

/**
 * Reads the sends each link owes, for the pages and the task that report them. It writes nothing;
 * {@see TitleTagSends} owns the sends.
 */
final class TitleTagSendStatus
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The sends one link still owes, waiting or sent and not confirmed, whether or not their
     * backoff has passed.
     *
     * @return Result<int>
     */
    public function pendingForMapping(int $mappingId): Result
    {
        return $this->runner->fetchScalarInt(
            "SELECT COUNT(*) FROM tag_mapping_titles WHERE mapping_id = :mapping_id AND send_state IN ('waiting', 'sent')",
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'pending sends of a link',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Each send of one title, for the sections of Edit Title Tags: the link, the operation, its
     * state, and the stored line of a send that failed, was refused, or is a copy's.
     *
     * @return Result<list<array{mapping_id: int, operation: string, state: string, reason: string}>>
     */
    public function sendsForTitle(int $mediaTitleId): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT mapping_id, send_operation, send_state, last_error FROM tag_mapping_titles
              WHERE media_title_id = :title AND send_state IS NOT NULL ORDER BY mapping_id',
            [':title' => [$mediaTitleId, SQLITE3_INTEGER]],
            'sends of a title',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
            'operation' => RowCast::string($row['send_operation'] ?? null),
            'state' => RowCast::string($row['send_state'] ?? null),
            'reason' => RowCast::string($row['last_error'] ?? null),
        ], $read->getValue()), 'Sends of the title loaded.', LogLevel::Debug);
    }

    /**
     * What each link owes, within the chosen connections: the sends that wait or were sent and
     * are not confirmed (`pending`), those of them whose last attempt failed, those whose attempts
     * are spent, those refused, the last error, and those that wait on a held link with its reason.
     *
     * @param list<int>|null $connectionIds null covers every connection
     * @return Result<array<int, array{pending: int, failed: int, stuck: int, refused: int, last_error: string, waiting: int, waiting_reason: string}>>
     */
    public function statusByMapping(?array $connectionIds = null): Result
    {
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $fetched = $this->runner->fetchAll(
            "SELECT p.mapping_id,
                    SUM(CASE WHEN p.send_state IN ('waiting', 'sent') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN p.send_state IN ('waiting', 'sent') AND COALESCE(p.last_error, '') <> '' AND NOT held.is_held THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN p.send_state = 'waiting' AND p.attempts >= :max_attempts THEN 1 ELSE 0 END) AS stuck,
                    SUM(CASE WHEN p.send_state IN ('refused', 'copy') THEN 1 ELSE 0 END) AS refused,
                    COALESCE(MAX(CASE WHEN p.send_state IN ('waiting', 'sent') THEN p.last_error END), '') AS last_error,
                    SUM(CASE WHEN p.send_state IN ('waiting', 'sent') AND held.is_held THEN 1 ELSE 0 END) AS waiting,
                    held.tag_label, held.connection_name, held.remote_key, held.remote_name, held.app_name, held.app_empty
               FROM tag_mapping_titles p
               JOIN tag_mappings m ON m.id = p.mapping_id
               JOIN (SELECT m.id AS mapping_id, " . HeldTagLink::isHeldSql('m') . ' AS is_held,
                            t.label AS tag_label, c.name AS connection_name, m.remote_key, m.remote_name, '
                . HeldTagLink::columnsSql('m') . '
                       FROM tag_mappings m
                       JOIN connections c ON c.id = m.connection_id
                       JOIN tags t ON t.id = m.tag_id) held ON held.mapping_id = p.mapping_id
              WHERE p.send_state IS NOT NULL
                AND (:connection_ids IS NULL OR m.connection_id IN (SELECT value FROM json_each(:connection_ids)))
              GROUP BY p.mapping_id',
            [
                ':max_attempts' => [SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, SQLITE3_INTEGER],
                ':connection_ids' => $connectionIds === null ? [null, SQLITE3_NULL] : [Json::encodeValue(array_values($connectionIds)) ?? '[]', SQLITE3_TEXT],
            ],
            'sends by link',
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
     * What each link of one connection holds and owes, for the tag editor's count line: the
     * titles it confirmed holding the tag on, and the sends that wait or were sent and are not
     * confirmed, keyed by link.
     *
     * @param list<int> $mappingIds
     * @return Result<array<int, array{holds: int, waits: int, refused: int}>>
     */
    public function countsByMapping(array $mappingIds): Result
    {
        if ($mappingIds === []) {
            return Result::successWithArray([]);
        }
        $fetched = $this->runner->fetchAll(
            "SELECT mapping_id,
                    SUM(CASE WHEN confirmed IN (1, 2) THEN 1 ELSE 0 END) AS holds,
                    SUM(CASE WHEN send_state IN ('waiting', 'sent') THEN 1 ELSE 0 END) AS waits,
                    SUM(CASE WHEN send_state IN ('refused', 'copy') THEN 1 ELSE 0 END) AS refused
               FROM tag_mapping_titles WHERE mapping_id IN (SELECT value FROM json_each(:ids))
              GROUP BY mapping_id",
            [':ids' => [Json::encodeValue(array_values($mappingIds)) ?? '[]', SQLITE3_TEXT]],
            'counts by link',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $out = [];
        foreach ($fetched->getValue() as $row) {
            $out[RowCast::int($row['mapping_id'] ?? null)] = [
                'holds' => RowCast::int($row['holds'] ?? null),
                'waits' => RowCast::int($row['waits'] ?? null),
                'refused' => RowCast::int($row['refused'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * How many titles Keep New Name would add to the app tag a held link's number names now: the
     * titles the tag is on for here that the link reaches and that it did not confirm holding the
     * tag on any item, as the comparison would owe once the link is kept. A link that is off or
     * only pulls sends nothing, so it counts none.
     *
     * @return Result<int>
     */
    public static function addsOnceKept(SqliteStatementRunner $runner, int $mappingId): Result
    {
        /* sql-identifier: TitleTagMappingScopeSql builds the reach from a literal column */
        return $runner->fetchScalarInt(
            'SELECT COUNT(*) FROM tag_mappings m
               JOIN media_title_tags t ON t.tag_id = m.tag_id
              WHERE m.id = :mapping_id AND m.enabled = 1 AND m.direction IN (\'outbound\', \'bidirectional\') AND ' . \App\Library\TitleTags\Remote\TitleTagMappingScopeSql::reachesTitle('t.media_title_id') . '
                AND NOT EXISTS (SELECT 1 FROM tag_mapping_exclusions hidden WHERE hidden.mapping_id = m.id AND hidden.media_title_id = t.media_title_id)
                AND NOT EXISTS (SELECT 1 FROM tag_mapping_titles r WHERE r.mapping_id = m.id AND r.media_title_id = t.media_title_id AND r.confirmed IN (1, 2))',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'adds once a link is kept',
            LogCategory::forClass(self::class),
        );
    }
}
