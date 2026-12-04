<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\MediaManager\Models\MonitorTarget;

/**
 * `media_file_unmonitored_items` records the media manager items a trash unmonitored, one
 * row per trashed file and item.
 *
 * A row exists only for an item that was monitored and that the trash switched off, so a
 * restore that monitors it again never monitors something the user had left unmonitored.
 * One Lidarr album covers many files, so the album is monitored again only when the last of
 * those files leaves this table. {@see release()} answers that.
 */
class TrashUnmonitorRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that trashing this file unmonitored these items.
     *
     * @param list<int> $remoteIds
     * @return Result<null>
     */
    public function record(int $mediaFileId, int $connectionId, MonitorTarget $target, array $remoteIds): Result
    {
        $now = DbClock::now();
        foreach (array_values(array_unique($remoteIds)) as $remoteId) {
            $written = $this->runner->execute(
                'INSERT OR IGNORE INTO media_file_unmonitored_items
                    (media_file_id, connection_id, target, remote_id, unmonitored_at)
                 VALUES (:media_file_id, :connection_id, :target, :remote_id, :unmonitored_at)',
                [
                    ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':target' => [$target->value, SQLITE3_TEXT],
                    ':remote_id' => [$remoteId, SQLITE3_INTEGER],
                    ':unmonitored_at' => [$now, SQLITE3_TEXT],
                ],
                'record',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Recorded the unmonitored items of media file ' . $mediaFileId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Forgets this file's rows and returns the items no other trashed file still holds.
     *
     * Those are the items a restore may monitor again. An album another trashed track still
     * names stays unmonitored, because monitoring it would have Lidarr search for that track.
     *
     * @return Result<list<array{connection_id: int, target: MonitorTarget, remote_id: int}>>
     */
    public function release(int $mediaFileId): Result
    {
        $released = $this->transactions->runImmediate(function () use ($mediaFileId): array|false {
            $rows = $this->runner->fetchAll(
                'SELECT connection_id, target, remote_id FROM media_file_unmonitored_items WHERE media_file_id = :id',
                [':id' => [$mediaFileId, SQLITE3_INTEGER]],
                'release read',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($rows->isFailure()) {
                return false;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM media_file_unmonitored_items WHERE media_file_id = :id',
                [':id' => [$mediaFileId, SQLITE3_INTEGER]],
                'release delete',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($deleted->isFailure()) {
                return false;
            }

            $free = [];
            foreach ($rows->getValue() as $row) {
                $target = MonitorTarget::tryFrom(RowCast::string($row['target'] ?? ''));
                if ($target === null) {
                    continue;
                }
                $item = [
                    'connection_id' => RowCast::int($row['connection_id'] ?? 0),
                    'target' => $target,
                    'remote_id' => RowCast::int($row['remote_id'] ?? 0),
                ];
                $held = $this->runner->exists(
                    'SELECT 1 FROM media_file_unmonitored_items
                     WHERE connection_id = :connection_id AND target = :target AND remote_id = :remote_id',
                    [
                        ':connection_id' => [$item['connection_id'], SQLITE3_INTEGER],
                        ':target' => [$target->value, SQLITE3_TEXT],
                        ':remote_id' => [$item['remote_id'], SQLITE3_INTEGER],
                    ],
                    'release held',
                    LogCategory::forClass(self::CATEGORY),
                );
                if ($held->isFailure()) {
                    return false;
                }
                if (!$held->getValue()) {
                    $free[] = $item;
                }
            }

            return $free;
        }, 'release unmonitored items');

        if ($released === false) {
            return Result::databaseFailure('Could not release the unmonitored items of media file ' . $mediaFileId . '.')
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        /** @var list<array{connection_id: int, target: MonitorTarget, remote_id: int}> $released */
        return Result::successWithArray($released, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
