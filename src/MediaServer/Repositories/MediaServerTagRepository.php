<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Core\Utils\UnicodeLower;
use App\MediaServer\MediaServerService;

/**
 * Writes the `mediaserver_labels` and `mediaserver_collections` lookups, which map a
 * connection's remote tag id to its name. The two tables share one shape, and a label also
 * carries how many titles here carry it.
 */
class MediaServerTagRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $sqliteTransactionRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->sqliteTransactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts label names keyed on (connection_id, remote_tag_id). A blank id or name is
     * skipped.
     *
     * @param array<array-key, string> $namesByTagId
     * @return Result<int> labels written
     */
    public function upsertLabels(int $connectionId, MediaServerService $service, array $namesByTagId): Result
    {
        return $this->upsertTagLookup('mediaserver_labels', $connectionId, $service, $namesByTagId);
    }

    /**
     * @param array<int, string> $namesByTagId
     * @return Result<int> collections written
     */
    public function upsertCollections(int $connectionId, MediaServerService $service, array $namesByTagId): Result
    {
        return $this->upsertTagLookup('mediaserver_collections', $connectionId, $service, $namesByTagId);
    }

    /**
     * Drops the label catalog rows of one connection whose ids its server no longer lists.
     *
     * An empty `$keepIds` empties the connection's catalog, which is what a server with no
     * labels answers.
     *
     * @param list<string> $keepIds
     * @return Result<int> rows deleted
     */
    public function pruneLabels(int $connectionId, array $keepIds): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $placeholders = [];
        foreach (array_values($keepIds) as $index => $id) {
            $placeholder = ':keep' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_TEXT];
        }
        $keepSql = $placeholders === []
            ? ''
            : ' AND remote_tag_id NOT IN (' . implode(', ', $placeholders) . ')';

        /* sql-identifier: a run of named placeholders, one per bound label id */
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM mediaserver_labels WHERE connection_id = :connection_id' . $keepSql,
            $bindings,
            'pruneLabels',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Recounts, for each label of one connection, the titles here whose `labels_json` carries
     * it.
     *
     * A label is stored by name, and the server folds its case, so the names are compared
     * without case. Only rows whose count changes are written, and a title carrying the label
     * on two items counts once. A connection with no label in its catalog reads nothing more.
     *
     * @return Result<int> rows whose count changed
     */
    public function refreshLabelTitleCounts(int $connectionId): Result
    {
        return $this->sqliteTransactionRunner->runSavepoint(
            fn(): Result => $this->writeLabelTitleCounts($connectionId),
            'refreshLabelTitleCounts',
        );
    }

    /**
     * Recounts exact spellings and writes the catalog atomically.
     * @return Result<int>
     */
    private function writeLabelTitleCounts(int $connectionId): Result
    {
        $catalog = $this->sqliteStatementRunner->fetchAll(
            'SELECT remote_tag_id, name FROM mediaserver_labels WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'label count catalog',
            LogCategory::forClass(self::class),
        );
        if ($catalog->isFailure()) {
            return $catalog;
        }
        if ($catalog->getValue() === []) {
            return Result::successWithInt(0, 'No label to count.', LogLevel::Debug);
        }

        $labels = $this->sqliteStatementRunner->fetchAll(
            "SELECT j.value AS name, json_group_array(DISTINCT m.media_title_id) AS titles_json
               FROM mediaserver_titles m
               JOIN json_each(CASE WHEN json_valid(m.labels_json) THEN m.labels_json ELSE '[]' END) j
              WHERE m.connection_id = :connection_id
              GROUP BY j.value",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'label title groups',
            LogCategory::forClass(self::class),
        );
        if ($labels->isFailure()) {
            return $labels;
        }

        // Each exact spelling is folded once. Title ids remain distinct across its case variants.
        /** @var array<string, array<int, true>> $titlesByName */
        $titlesByName = [];
        foreach ($labels->getValue() as $label) {
            $name = UnicodeLower::lower(RowCast::string($label['name'] ?? null));
            $titlesJson = RowCast::string($label['titles_json'] ?? null);
            $titleIds = trim($titlesJson) === '' ? [] : Json::decodeValue($titlesJson, $jsonError);
            if (!is_array($titleIds)) {
                $this->logger->warning(StoredJsonProblem::row('mediaserver_titles label aggregate', 'titles_json', $connectionId . ':label=' . $name, $jsonError ?? 'Expected an array or object.', 'no title IDs'), LogCategory::forClass(self::class));
                $titleIds = [];
            }
            foreach ($titleIds as $titleId) {
                $titlesByName[$name][RowCast::int($titleId)] = true;
            }
        }

        $stmt = $this->db->prepare(
            'UPDATE mediaserver_labels SET title_count = :title_count
              WHERE connection_id = :connection_id AND remote_tag_id = :remote_tag_id
                AND title_count IS NOT :title_count',
        );
        if ($stmt === false) {
            return Result::databaseFailure('refreshLabelTitleCounts prepare failed: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $changed = 0;
        try {
            foreach ($catalog->getValue() as $label) {
                $name = UnicodeLower::lower(RowCast::string($label['name'] ?? null));
                $stmt->reset();
                $stmt->clear();
                $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
                $stmt->bindValue(':remote_tag_id', RowCast::string($label['remote_tag_id'] ?? null), SQLITE3_TEXT);
                $stmt->bindValue(':title_count', count($titlesByName[$name] ?? []), SQLITE3_INTEGER);
                $written = $this->sqliteStatementRunner->executeWrite($stmt, 'refreshLabelTitleCounts', LogCategory::forClass(self::class));
                if ($written === false) {
                    return Result::databaseFailure('refreshLabelTitleCounts failed: ' . $this->db->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::class));
                }
                $written->finalize();
                $changed += $this->db->changes();
            }
        } finally {
            $stmt->close();
        }

        return Result::successWithInt($changed, 'Label title counts refreshed.', LogLevel::Debug);
    }

    /**
     * Writes one lookup's rows. A failed write stops there and returns the failure, so a
     * caller that prunes afterwards can roll back rather than prune a lookup that did not
     * update.
     *
     * @param array<array-key, string> $namesByTagId
     * @return Result<int> rows written
     */
    private function upsertTagLookup(string $table, int $connectionId, MediaServerService $service, array $namesByTagId): Result
    {
        if ($namesByTagId === []) {
            return Result::successWithInt(0, 'No ' . $table . ' rows to write.', LogLevel::Debug);
        }
        $stmt = $this->db->prepare(
            'INSERT INTO ' . SqlIdentifier::quote($table) . ' (connection_id, service, remote_tag_id, name)
             VALUES (:connection_id, :service, :remote_tag_id, :name)
             ON CONFLICT(connection_id, remote_tag_id) DO UPDATE SET name = excluded.name WHERE name IS NOT excluded.name',
        );
        if ($stmt === false) {
            return Result::databaseFailure('upsertTagLookup(' . $table . ') prepare failed: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $written = 0;
        foreach ($namesByTagId as $tagId => $name) {
            $remoteTagId = trim((string) $tagId);
            if ($remoteTagId === '' || trim($name) === '') {
                continue;
            }
            $stmt->reset();
            $stmt->clear();
            $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
            $stmt->bindValue(':service', $service->value, SQLITE3_TEXT);
            $stmt->bindValue(':remote_tag_id', $remoteTagId, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'upsertTagLookup', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'The %s row %s of connection %d could not be written: %s',
                    $table,
                    LogText::name($name),
                    $connectionId,
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $written++;
        }

        return Result::successWithInt($written, sprintf('%s written.', CountFormatter::withNoun($written, $table . ' row', $table . ' rows')), LogLevel::Debug);
    }
}
