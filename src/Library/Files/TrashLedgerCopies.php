<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;

/**
 * The copies still in the trash, read from both ledgers, and the writes Delete, Forget and File
 * Cleanup make to them. A row is keyed `file:<media_file_id>` or `copy:<task_trash_copies.id>`,
 * because the two ledgers' ids overlap.
 */
class TrashLedgerCopies
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The copies still in the trash that match the filters, from both ledgers. A selection names
     * rows by key, and an empty selection matches nothing.
     *
     * @param list<string>|null $selectedKeys
     * @return Result<list<array<string, mixed>>> Each row holds `kind`, `row_id`, `media_file_id`,
     *         `trash_path`, `trash_volume` and `file_size`.
     */
    public function activeCopies(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): Result
    {
        [$where, $bindings] = TrashLedgerQuery::filters($search, TrashLedgerState::InTrash, $source, $taskKey);
        if ($selectedKeys !== null) {
            $json = Json::encodeValue($selectedKeys);
            if ($json === null) {
                return Result::invalidArgumentFailure('Could not encode selected trash files.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            $where .= " AND (l.kind || ':' || l.row_id) IN (SELECT value FROM json_each(:selected_keys))";
            $bindings[':selected_keys'] = [$json, SQLITE3_TEXT];
        }

        /* bulk-read-allow: one row per copy still in the trash, which Delete must read whole and which retention and Delete keep small. */
        /* sql-identifier: the predicate is built from literals and bound values */
        return $this->runner->fetchAll(
            TrashLedgerQuery::LEDGER . ' SELECT l.kind, l.row_id, l.media_file_id, l.trash_path, l.trash_volume, l.file_size FROM ledger l WHERE ' . $where,
            $bindings,
            'active trash copies',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks a deleted file's copy as gone from the trash, with the reason. The entry stays as
     * the record that the file was trashed.
     *
     * @return Result<null>
     */
    public function markCopyRemoved(int $mediaFileId, string $reason): Result
    {
        $written = $this->runner->execute(
            'UPDATE media_file_trash_entries SET deleted_at = :now, deleted_reason = :reason '
            . 'WHERE media_file_id = :id AND deleted_at IS NULL',
            [
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':reason' => [$reason, SQLITE3_TEXT],
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'mark trash copy removed',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return Result::databaseFailure('Could not mark trash copy removed.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Trash copy marked removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Up to `$limit` copies still in the trash with no volume recorded, in key order after the
     * row `$afterKind` and `$afterId` name. A pass pages through every such copy, so copies that
     * never get a volume cannot hide the ones after them.
     *
     * @return Result<list<array<string, mixed>>> Each row holds `kind`, `row_id` and `trash_path`.
     */
    public function withoutVolume(int $limit, string $afterKind = '', int $afterId = 0): Result
    {
        /* bulk-read-allow: bounded by $limit, and only rows written before volumes were recorded match. */
        return $this->runner->fetchAll(
            TrashLedgerQuery::LEDGER . ' SELECT l.kind, l.row_id, l.trash_path FROM ledger l '
            . 'WHERE l.removed_at IS NULL AND l.trash_volume IS NULL '
            . 'AND (l.kind > :after_kind OR (l.kind = :after_kind AND l.row_id > :after_id)) '
            . 'ORDER BY l.kind, l.row_id LIMIT :limit',
            [
                ':after_kind' => [$afterKind, SQLITE3_TEXT],
                ':after_id' => [$afterId, SQLITE3_INTEGER],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'trash copies without a volume',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Records the volume a copy is on, for a row that has none.
     *
     * @return Result<int> The rows written.
     */
    public function recordVolume(string $kind, int $rowId, string $volume): Result
    {
        $sql = $kind === TrashLedgerQuery::KIND_COPY
            ? 'UPDATE task_trash_copies SET trash_volume = :volume WHERE id = :id AND trash_volume IS NULL'
            : 'UPDATE media_file_trash_entries SET trash_volume = :volume WHERE media_file_id = :id AND trash_volume IS NULL';

        return $this->runner->execute(
            $sql,
            [':volume' => [$volume, SQLITE3_TEXT], ':id' => [$rowId, SQLITE3_INTEGER]],
            'record trash copy volume',
            LogCategory::forClass(self::class),
        );
    }
}
