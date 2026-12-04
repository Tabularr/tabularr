<?php

declare(strict_types=1);

namespace App\Core\Notices;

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

/**
 * The `notices` table: dismissals the user made and refreshes an upgrade left owed.
 *
 * The table lives in the main database next to `jobs`, so wiping `runtime.db` brings back
 * no dismissed message. It holds tens of rows, so {@see all()} reads the whole table in one
 * query and filters it by the kind's prefix in PHP. There is no per-key lookup.
 */
class NoticeRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Every row of `$kind`, keyed on its key without the prefix.
     *
     * @return Result<array<string, Notice>>
     */
    public function all(NoticeKind $kind): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT notice_key, fingerprint, payload_json, raised_at, dismissed_at FROM notices',
            [],
            'all',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $notices = [];
        foreach ($fetchResult->getValue() as $row) {
            if (!str_starts_with(RowCast::string($row['notice_key'] ?? null), $kind->prefix())) {
                continue;
            }
            $notice = Notice::fromRow($row, $kind);
            $notices[$notice->key] = $notice;
        }

        return Result::successWithArray(
            $notices,
            'Notices loaded: ' . $kind->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Records that the user dismissed `$key` at `$fingerprint`, stamped now.
     *
     * An existing row takes the new fingerprint and stamp and keeps its payload and raised stamp.
     *
     * @return Result<int> the number of rows written
     */
    public function dismiss(NoticeKind $kind, string $key, string $fingerprint = ''): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO notices (notice_key, fingerprint, dismissed_at)
             VALUES (:key, :fingerprint, :dismissed_at)
             ON CONFLICT (notice_key) DO UPDATE SET
                 fingerprint  = excluded.fingerprint,
                 dismissed_at = excluded.dismissed_at',
            [
                ':key'          => [$kind->storedKey($key), SQLITE3_TEXT],
                ':fingerprint'  => [$fingerprint, SQLITE3_TEXT],
                ':dismissed_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'dismiss ' . $kind->storedKey($key),
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Records `$key` as raised now, unless a row for it already exists.
     *
     * An existing row is left as it is, so raising twice neither moves the stamp nor brings
     * back a dismissed notice.
     *
     * @return Result<int> 1 when the row was written, 0 when it already existed
     */
    public function raise(NoticeKind $kind, string $key, ?string $payloadJson = null): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO notices (notice_key, payload_json, raised_at)
             VALUES (:key, :payload_json, :raised_at)',
            [
                ':key'          => [$kind->storedKey($key), SQLITE3_TEXT],
                ':payload_json' => [$payloadJson, $payloadJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':raised_at'    => [DbClock::now(), SQLITE3_TEXT],
            ],
            'raise ' . $kind->storedKey($key),
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Replaces the payload of the row for `$key`, leaving its stamps alone.
     *
     * @return Result<int> the number of rows written, 0 when there is no such row
     */
    public function updatePayload(NoticeKind $kind, string $key, ?string $payloadJson): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE notices SET payload_json = :payload_json WHERE notice_key = :key',
            [
                ':key'          => [$kind->storedKey($key), SQLITE3_TEXT],
                ':payload_json' => [$payloadJson, $payloadJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'updatePayload ' . $kind->storedKey($key),
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Removes the row for `$key`.
     *
     * @return Result<int> the number of rows removed
     */
    public function resolve(NoticeKind $kind, string $key): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM notices WHERE notice_key = :key',
            [':key' => [$kind->storedKey($key), SQLITE3_TEXT]],
            'resolve ' . $kind->storedKey($key),
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Removes every row of `$kind`.
     *
     * @return Result<int> the number of rows removed
     */
    public function reset(NoticeKind $kind): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM notices WHERE substr(notice_key, 1, :length) = :prefix',
            [
                ':length' => [strlen($kind->prefix()), SQLITE3_INTEGER],
                ':prefix' => [$kind->prefix(), SQLITE3_TEXT],
            ],
            'reset ' . $kind->value,
            LogCategory::forClass(self::CATEGORY),
        );
    }
}
