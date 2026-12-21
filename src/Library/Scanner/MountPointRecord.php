<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * The mounts a scan saw inside a library path, each with the type and source the mount table
 * named.
 *
 * A share mounted by hand or by a systemd unit leaves an ordinary empty folder when it
 * unmounts, and nothing in `/etc/fstab` says a share belongs there. This record does, so
 * {@see ShareMountPoints} reads that empty folder as a share that is away. A row is removed only
 * once its folder is gone, which is how the person says the share is gone for good. Rows live in `runtime.db`, because they describe this machine, and losing
 * them costs only the protection until a scan sees the mount again.
 */
class MountPointRecord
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
     * Adds each mount not recorded yet, and rewrites one whose type or source changed.
     *
     * @param array<string, array{0: string, 1: string}> $mounts Each mount point, mapped to its type and source.
     * @return Result<int> The number of rows written.
     */
    public function recordSeen(array $mounts): Result
    {
        if ($mounts === []) {
            return Result::successWithInt(0, 'No mounts to record.', LogLevel::Debug);
        }

        $recorded = $this->rows();
        if ($recorded->isFailure()) {
            return $recorded;
        }
        $known = $recorded->getValue();

        $written = 0;
        foreach ($mounts as $point => [$type, $source]) {
            if (($known[$point] ?? null) === [$type, $source]) {
                continue;
            }
            $result = $this->runner->execute(
                'INSERT INTO "runtime"."scan_mount_points" (mount_point, filesystem, source, first_seen_at)
                 VALUES (:point, :type, :source, :now)
                 ON CONFLICT(mount_point) DO UPDATE SET filesystem = excluded.filesystem, source = excluded.source',
                [
                    ':point'  => [$point, SQLITE3_TEXT],
                    ':type'   => [$type, SQLITE3_TEXT],
                    ':source' => [$source, SQLITE3_TEXT],
                    ':now'    => [DbClock::now(), SQLITE3_TEXT],
                ],
                'recordSeen',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written++;
        }

        return Result::successWithInt($written, 'Recorded ' . CountFormatter::withNoun($written, 'mount point', 'mount points') . '.', LogLevel::Debug);
    }

    /**
     * Removes recorded mount points, once their folders are gone.
     *
     * @param list<string> $points
     * @return Result<int> The number of rows removed.
     */
    public function forget(array $points): Result
    {
        $removed = 0;
        foreach ($points as $point) {
            $result = $this->runner->execute(
                'DELETE FROM "runtime"."scan_mount_points" WHERE mount_point = :point',
                [':point' => [$point, SQLITE3_TEXT]],
                'forget',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $removed++;
        }

        return Result::successWithInt($removed, 'Forgot ' . CountFormatter::withNoun($removed, 'mount point', 'mount points') . '.', LogLevel::Debug);
    }

    /**
     * Every recorded mount point.
     *
     * @return Result<list<string>>
     */
    public function points(): Result
    {
        $rows = $this->rows();
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_keys($rows->getValue()), 'Mount points read.', LogLevel::Debug);
    }

    /**
     * Every row, keyed by mount point.
     *
     * @return Result<array<string, array{0: string, 1: string}>>
     */
    private function rows(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT mount_point, filesystem, source FROM "runtime"."scan_mount_points"',
            [],
            'rows',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $recorded = [];
        foreach ($rows->getValue() as $row) {
            $point = RowCast::string($row['mount_point'] ?? null);
            if ($point !== '') {
                $recorded[$point] = [RowCast::string($row['filesystem'] ?? null), RowCast::string($row['source'] ?? null)];
            }
        }

        return Result::successWithArray($recorded, 'Mount point rows read.', LogLevel::Debug);
    }
}
