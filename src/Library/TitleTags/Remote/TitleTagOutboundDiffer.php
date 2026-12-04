<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\MediaServer\MediaServerService;

/**
 * Compares what an outbound mapping wants against what the remote currently holds and
 * queues the difference.
 *
 * The rule is declarative: a mapped title's remote tag set contains the mapping's
 * remote tag if and only if the title carries the local tag from an owner other than
 * that same mapping. Everything the drain lost, everything someone changed by hand in
 * the remote application, and every owed push row that exhausted its attempts converges
 * here, so the push is self-healing rather than dependent on a queue that was never
 * allowed to fail.
 *
 * The comparison reads the satellite column, so it is only truthful after
 * {@see TitleTagRemoteRefresher} has run in the same pass.
 *
 * A difference whose owed push row the remote refused with the same operation is not queued again.
 * A refused row whose pair no longer differs is deleted, so a later refusal warns again.
 */
final class TitleTagOutboundDiffer
{
    /** The temporary tables one connection's comparison works in, dropped before it and after. */
    private const array OWED_TABLE_DROPS = [
        'DROP TABLE IF EXISTS temp.owe_values',
        'DROP TABLE IF EXISTS temp.owe_held',
    ];

    /** The values naming each link's tag, and the titles whose copy of the app holds it. */
    private const array OWED_TABLES = [
        'CREATE TEMP TABLE owe_values (value TEXT NOT NULL, mapping_id INTEGER NOT NULL,
            PRIMARY KEY (value, mapping_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE owe_held (mapping_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL,
            PRIMARY KEY (mapping_id, media_title_id)) WITHOUT ROWID',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagOwedPushRepository $owedPushes,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Queues one row per (mapping, title) whose two sides disagree, for the links of the given
     * connections, or of every connection when `$connectionIds` is null.
     *
     * @param list<int>|null $connectionIds
     * @return Result<array{add: int, remove: int}>
     */
    public function enqueueDifferences(bool $dryRun = false, ?array $connectionIds = null): Result
    {
        $differences = $this->differences($connectionIds);
        if ($differences->isFailure()) {
            return $differences;
        }

        $adds = 0;
        $removes = 0;
        $rows = [];
        $settled = $differences->getValue()['settled'];
        foreach ($differences->getValue()['differences'] as $row) {
            $operation = RemoteTagOperation::tryFrom($row['operation']);
            if ($operation === null) {
                continue;
            }
            $operation === RemoteTagOperation::Add ? $adds++ : $removes++;
            $rows[] = [
                'mapping_id' => $row['mapping_id'],
                'media_title_id' => $row['media_title_id'],
                'operation' => $operation,
            ];
        }

        // One transaction for the whole enqueue. A first sync on a large library queues tens
        // of thousands of rows, and one commit per row is what makes that minutes rather than
        // seconds.
        if (!$dryRun && ($rows !== [] || $settled !== [])) {
            $queued = $this->mediaWriteTransaction->run(function () use ($rows, $settled): Result {
                $deleted = $this->owedPushes->delete($settled);

                return $deleted->isFailure() ? $deleted : $this->owedPushes->enqueue($rows);
            });
            if (!$queued instanceof Result) {
                return Result::databaseFailure('The outbound tag difference transaction failed.');
            }
            if ($queued->isFailure()) {
                return $queued;
            }
        }

        // The remove count leads when there is one. A mapping onto a remote tag that already
        // had members takes it off every title not tagged here, and that is the number the
        // user reads before the sync runs.
        $message = $removes > 0
            ? sprintf('%s tag(s) to remove and %d to add on the remote application(s).', CountFormatter::format($removes), $adds)
            : sprintf('%s tag(s) to add on the remote application(s).', CountFormatter::format($adds));

        return Result::successWithArray(
            ['add' => $adds, 'remove' => $removes],
            $message,
            $rows === [] ? LogLevel::Debug : LogLevel::Verbose,
        );
    }

    /**
     * The pairs to queue, and the refused owed push rows whose pair agrees again.
     *
     * @param list<int>|null $connectionIds
     * @return Result<array{differences: list<array{mapping_id: int, media_title_id: int, operation: string}>, settled: list<int>}>
     */
    private function differences(?array $connectionIds): Result
    {
        $connectionIdsJson = Json::encodeValue($connectionIds);
        if ($connectionIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode connection_ids as JSON: ' . json_last_error_msg());
        }

        // `operation` is what the mapping owes under the echo-loop rule, and the two
        // predicates say what the refreshed satellite column carries. A row survives only
        // where one connection the mapping reaches disagrees with the local state. A held link
        // owes nothing, because the titles carrying its tag id carry another tag.
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $mappings = $this->runner->fetchAll(
            "SELECT m.id, m.connection_id, m.remote_key, m.tag_id, c.type
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.enabled = 1 AND m.direction IN ('outbound', 'bidirectional')
                AND " . HeldTagLink::isNotHeldSql('m') . "
                AND (:connection_ids IS NULL OR m.connection_id IN (SELECT value FROM json_each(:connection_ids)))
              ORDER BY m.id",
            [':connection_ids' => $connectionIds === null ? [null, SQLITE3_NULL] : [$connectionIdsJson, SQLITE3_TEXT]],
            'outbound mappings',
            LogCategory::forClass(self::class),
        );
        if ($mappings->isFailure()) {
            return $mappings;
        }
        $byConnection = [];
        foreach ($mappings->getValue() as $mapping) {
            $byConnection[RowCast::int($mapping['connection_id'] ?? null)][] = $mapping;
        }
        $matches = TitleTagRemoteMatchesFactory::create($this->runner);
        $out = ['differences' => [], 'settled' => []];
        foreach ($byConnection as $links) {
            $owed = self::owedRowsOfLinks($this->runner, $matches, $links);
            if ($owed->isFailure()) {
                return $owed;
            }
            foreach ($links as $mapping) {
                $settledRows = $this->settle($mapping, $owed->getValue()[RowCast::int($mapping['id'] ?? null)] ?? [], $out);
                if ($settledRows->isFailure()) {
                    return $settledRows;
                }
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * Adds one link's differences to `$out`, leaving out a pair the app refused with the same
     * operation, and adds the refused rows whose pair agrees again to its settled rows.
     *
     * @param array<string, mixed> $mapping
     * @param list<array<string, mixed>> $rows what the link owes
     * @param array{differences: list<array{mapping_id: int, media_title_id: int, operation: string}>, settled: list<int>} $out
     * @return Result<null>
     */
    private function settle(array $mapping, array $rows, array &$out): Result
    {
        $refused = $this->owedPushes->refusedForMapping(RowCast::int($mapping['id'] ?? null));
        if ($refused->isFailure()) {
            return $refused;
        }
        $settled = $refused->getValue();
        foreach ($rows as $row) {
            $mediaTitleId = RowCast::int($row['media_title_id'] ?? null);
            $operation = RowCast::string($row['operation'] ?? null);
            $refusal = $settled[$mediaTitleId] ?? null;
            unset($settled[$mediaTitleId]);
            if ($refusal !== null && $refusal['operation'] === $operation) {
                continue;
            }
            $out['differences'][] = [
                'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
                'media_title_id' => $mediaTitleId,
                'operation' => $operation,
            ];
        }
        foreach ($settled as $refusal) {
            $out['settled'][] = $refusal['id'];
        }

        return Result::success('The link\'s differences were added.', LogLevel::Debug);
    }

    /**
     * How many titles here a held link would put into the app tag that holds its number now,
     * once a person keeps the link under the new name: the adds it would owe that the app tag
     * lacks. A link that does not send would add none.
     *
     * @return Result<int>
     */
    public static function addsOnceKept(SqliteStatementRunner $runner, int $mappingId): Result
    {
        $mapping = $runner->fetchOne(
            "SELECT m.id, m.connection_id, m.remote_key, m.tag_id, c.type
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.id = :id AND m.enabled = 1 AND m.direction IN ('outbound', 'bidirectional')",
            [':id' => [$mappingId, SQLITE3_INTEGER]],
            'held link before keeping',
            LogCategory::forClass(self::class),
        );
        if ($mapping->isFailure()) {
            return $mapping;
        }
        if ($mapping->getValue() === null) {
            return Result::successWithInt(0, 'The link sends nothing.', LogLevel::Debug);
        }
        $owed = self::owedRowsOfLinks($runner, TitleTagRemoteMatchesFactory::create($runner), [$mapping->getValue()]);
        if ($owed->isFailure()) {
            return $owed;
        }
        $rows = $owed->getValue()[$mappingId] ?? [];
        $adds = count(array_filter($rows, static fn(array $row): bool => RowCast::string($row['operation'] ?? null) === RemoteTagOperation::Add->value));

        return Result::successWithInt($adds, 'Adds once kept counted.', LogLevel::Debug);
    }

    /**
     * The titles each link of one connection owes a push, each with its operation, whether or not
     * a link is held, because the caller asks the held test.
     *
     * A title owes an add only when it holds the link's tag here, and a remove only when its copy
     * of the app holds the link's tag, so those two kinds of title are the only ones a link asks.
     * One pass over the connection's copy of the app finds the second kind for every link of the
     * connection at once, and each link then asks those titles and the titles that hold its tag
     * here, rather than every title of the library one link at a time, which took 44 seconds for
     * 183 links on a library of 69,556 titles. The question each title is asked is the same, so a
     * title outside the two kinds, which owes nothing, is the only one left out.
     *
     * @param list<array<string, mixed>> $mappings rows with `id`, `connection_id`, `remote_key`, `tag_id`, and the connection's `type`, all of one connection
     * @return Result<array<int, list<array<string, mixed>>>> the rows each link owes, by link id
     */
    private static function owedRowsOfLinks(SqliteStatementRunner $runner, TitleTagRemoteMatches $matches, array $mappings): Result
    {
        if ($mappings === []) {
            return Result::successWithArray([], 'No link to compare.', LogLevel::Debug);
        }
        $connectionId = RowCast::int($mappings[0]['connection_id'] ?? null);
        $mediaServer = MediaServerService::tryFrom(RowCast::string($mappings[0]['type'] ?? null)) !== null;
        foreach ([...self::OWED_TABLE_DROPS, ...self::OWED_TABLES] as $sql) {
            /* sql-identifier: every statement is a literal on this class */
            $made = $runner->execute($sql, [], 'owed setup', LogCategory::forClass(self::class));
            if ($made->isFailure()) {
                return $made;
            }
        }

        $valuesByLink = [];
        foreach ($mappings as $mapping) {
            $mappingId = RowCast::int($mapping['id'] ?? null);
            $values = $matches->values($connectionId, $mediaServer, RowCast::string($mapping['remote_key'] ?? null));
            if ($values->isFailure()) {
                return $values;
            }
            $valuesByLink[$mappingId] = $values->getValue();
            $valuesJson = Json::encodeValue($values->getValue());
            if ($valuesJson === null) {
                return Result::invalidJsonFailure('Could not encode values as JSON: ' . json_last_error_msg());
            }
            $inserted = $runner->execute(
                'INSERT OR IGNORE INTO temp.owe_values (value, mapping_id) SELECT value, :mapping_id FROM json_each(:values)',
                [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':values' => [$valuesJson, SQLITE3_TEXT]],
                'owed link values',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        // The titles whose copy of the app holds a link's tag, matched exactly as remoteHoldsTag() matches.
        [$satellite, $column] = $mediaServer ? ['mediaserver_titles', 'labels_json'] : ['mediamanager_titles', 'tags_json'];
        /* sql-identifier: the satellite and its column are one of two literal pairs chosen above */
        $held = $runner->execute(
            "INSERT OR IGNORE INTO temp.owe_held (mapping_id, media_title_id)
             SELECT v.mapping_id, s.media_title_id
               FROM {$satellite} s
               CROSS JOIN json_each(COALESCE(s.{$column}, '[]')) j
               CROSS JOIN temp.owe_values v ON v.value = CAST(j.value AS TEXT)
              WHERE s.connection_id = :connection_id AND s.media_title_id IS NOT NULL",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'titles the linked service holds a linked tag on',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }

        $owed = [];
        foreach ($mappings as $mapping) {
            $mappingId = RowCast::int($mapping['id'] ?? null);
            $allocator = new SqlPlaceholderAllocator();
            $holds = TitleTagMappingScopeSql::remoteHoldsTag('mt.id', $mediaServer, $valuesByLink[$mappingId], $allocator);
            $lacks = TitleTagMappingScopeSql::remoteLacksTag('mt.id', $mediaServer, $valuesByLink[$mappingId], $allocator);
            $sql = 'SELECT m.id AS mapping_id, mt.id AS media_title_id, '
                . TitleTagMappingScopeSql::owedOperation('mt.id') . " AS operation
                   FROM tag_mappings m
                   CROSS JOIN (SELECT owner.media_title_id AS id FROM media_title_tags owner WHERE owner.tag_id = :tag_id
                               UNION
                               SELECT app.media_title_id FROM temp.owe_held app WHERE app.mapping_id = :mapping_id) candidate
                   JOIN media_titles mt ON mt.id = candidate.id
                  WHERE m.id = :mapping_id
                    AND " . TitleTagMappingScopeSql::reachesTitle('mt.id') . '
                    AND ' . TitleTagMappingScopeSql::owedChangesRemote('mt.id', $holds, $lacks);
            /* sql-identifier: TitleTagMappingScopeSql builds every fragment in $sql from literal columns */
            $rows = $runner->fetchAll(
                $sql,
                [
                    ':mapping_id' => [$mappingId, SQLITE3_INTEGER],
                    ':tag_id' => [RowCast::int($mapping['tag_id'] ?? null), SQLITE3_INTEGER],
                ] + $holds->bindings + $lacks->bindings,
                'outbound tag differences',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $owed[$mappingId] = $rows->getValue();
        }

        foreach (self::OWED_TABLE_DROPS as $sql) {
            /* sql-identifier: every statement is a literal on this class */
            $dropped = $runner->execute($sql, [], 'owed teardown', LogCategory::forClass(self::class));
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithArray($owed, 'Compared one connection\'s links.', LogLevel::Debug);
    }
}
