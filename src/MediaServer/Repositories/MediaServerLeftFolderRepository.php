<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The folders that titles left whole when Tabularr renamed or moved them, or asked Sonarr or Radarr
 * to, kept as rows of the owed work ledger under {@see OwedWorkLedger::LEFT_FOLDER} for each media
 * server that can go on listing a file there.
 *
 * Plex finds a moved video by its contents and keeps the old path of one that has an identical copy
 * elsewhere beside the new path. A rename reads nothing of Plex to find that out. The row waits
 * instead until a read Tabularr makes of the server anyway sees a file under the old folder, as Scan
 * & Update does with every file, which {@see noteListed()} marks, and then
 * {@see \App\MediaServer\Notify\LeftFolderDuty} asks about that one folder. A row no read marked goes
 * after {@see SettingsRegistry::MEDIASERVER_LEFT_FOLDER_DAYS}.
 */
class MediaServerLeftFolderRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down that a title's folder went whole from one path to another. An earlier folder of the
     * title points at the new path from then on, and a folder a title came back to is left no more. Rows
     * past their time go for every connection, because one that was removed writes nothing again.
     *
     * @param string $connectionKey the connection's config key
     * @return Result<null>
     */
    public function record(string $connectionKey, string $from, string $to, ?string $now = null): Result
    {
        $now ??= DbClock::now();

        return $this->ledger->write(function (int $seq) use ($connectionKey, $from, $to, $now): Result {
            $of = [':reason' => [OwedWorkLedger::LEFT_FOLDER, SQLITE3_TEXT], ':source' => [$connectionKey, SQLITE3_TEXT]];
            $steps = [
                ['DELETE FROM scan_owed_work_items WHERE reason = :reason AND ((source = :source AND subject_path = :to) OR written_at < :before)', [
                    ':to'     => [$to, SQLITE3_TEXT],
                    ':before' => [DbClock::fromTimestamp((DbClock::parse($now) ?? 0) - 86400 * SettingsRegistry::MEDIASERVER_LEFT_FOLDER_DAYS), SQLITE3_TEXT],
                ]],
                ['UPDATE scan_owed_work_items SET detail = :to WHERE reason = :reason AND source = :source AND detail = :from', [
                    ':to'   => [$to, SQLITE3_TEXT],
                    ':from' => [$from, SQLITE3_TEXT],
                ]],
                ['INSERT INTO scan_owed_work_items (reason, source, subject_path, detail, written_at, written_seq)
                  VALUES (:reason, :source, :from, :to, :now, :seq)
                  ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET detail = excluded.detail, due_at = NULL, written_at = excluded.written_at, written_seq = excluded.written_seq', [
                    ':from' => [$from, SQLITE3_TEXT],
                    ':to'   => [$to, SQLITE3_TEXT],
                    ':now'  => [$now, SQLITE3_TEXT],
                    ':seq'  => [$seq, SQLITE3_INTEGER],
                ]],
            ];
            foreach ($steps as [$sql, $bindings]) {
                $written = $this->runner->execute($sql, $of + $bindings, 'write down a folder a title left', self::category());
                if ($written->isFailure()) {
                    return $written;
                }
            }

            /** @var Result<null> */
            return Result::success('Folder a title left written down.', LogLevel::Debug)->withCategory(self::category());
        }, 'write down a folder a title left');
    }

    /**
     * The folders the connection's titles left that no read saw a file at yet.
     *
     * @param int $connectionId the connection's row ID, which a sync pass names it by
     * @return Result<list<string>>
     */
    public function unseen(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT o.subject_path FROM scan_owed_work_items o JOIN connections c ON c.config_key = o.source
              WHERE o.reason = :reason AND c.id = :connection AND o.due_at IS NULL',
            [':reason' => [OwedWorkLedger::LEFT_FOLDER, SQLITE3_TEXT], ':connection' => [$connectionId, SQLITE3_INTEGER]],
            'folders titles left',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['subject_path'] ?? null), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * A read of the connection saw a file at the folder.
     *
     * @return Result<null>
     */
    public function noteListed(int $connectionId, string $folder, ?string $now = null): Result
    {
        return $this->change(
            'UPDATE scan_owed_work_items SET due_at = :now WHERE reason = :reason AND subject_path = :folder
                AND source = (SELECT config_key FROM connections WHERE id = :connection)',
            [':now' => [$now ?? DbClock::now(), SQLITE3_TEXT], ':folder' => [$folder, SQLITE3_TEXT], ':connection' => [$connectionId, SQLITE3_INTEGER]],
        );
    }

    /**
     * The folders a read saw a file at, the longest seen first.
     *
     * @return Result<list<array{connection: string, from: string, to: string}>>
     */
    public function listed(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT source, subject_path, detail FROM scan_owed_work_items WHERE reason = :reason AND due_at IS NOT NULL ORDER BY due_at, id',
            [':reason' => [OwedWorkLedger::LEFT_FOLDER, SQLITE3_TEXT]],
            'folders titles left that a server lists',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'connection' => RowCast::string($row['source'] ?? null),
            'from'       => RowCast::string($row['subject_path'] ?? null),
            'to'         => RowCast::string($row['detail'] ?? null),
        ], $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The folder waits for the next read that sees a file there, because the server has not moved
     * every file of the title yet.
     *
     * @return Result<null>
     */
    public function wait(string $connectionKey, string $folder): Result
    {
        return $this->change('UPDATE scan_owed_work_items SET due_at = NULL WHERE reason = :reason AND source = :source AND subject_path = :folder', [':source' => [$connectionKey, SQLITE3_TEXT], ':folder' => [$folder, SQLITE3_TEXT]]);
    }

    /**
     * Nothing is left to ask about the folder.
     *
     * @return Result<null>
     */
    public function forget(string $connectionKey, string $folder): Result
    {
        return $this->change('DELETE FROM scan_owed_work_items WHERE reason = :reason AND source = :source AND subject_path = :folder', [':source' => [$connectionKey, SQLITE3_TEXT], ':folder' => [$folder, SQLITE3_TEXT]]);
    }

    /**
     * @param array<string, array{int|string, int}> $bindings
     * @return Result<null>
     */
    private function change(string $sql, array $bindings): Result
    {
        /* sql-identifier: every caller in this class gives static SQL */
        $changed = $this->runner->execute($sql, [':reason' => [OwedWorkLedger::LEFT_FOLDER, SQLITE3_TEXT]] + $bindings, 'folder a title left', self::category());
        if ($changed->isFailure()) {
            return $changed;
        }

        /** @var Result<null> */
        return Result::success('Folder a title left updated.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
