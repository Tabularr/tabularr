<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;

/**
 * v128 to v129: `notices` replaces `health_dismissals`.
 *
 * Every dismissal is copied with the health prefix before its key, keeping its fingerprint
 * and stamp, and the old table is dropped. One transaction covers the copy and the drop, so
 * a failure leaves the old table whole for the retry. See
 * docs/HEALTH.md "Notices".
 */
final class V129Notices implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 129;
    }

    public function describe(): string
    {
        return 'Moving health dismissals into the notices table';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $applied = $this->applySteps($db);
        if ($applied->isFailure()) {
            $db->exec('ROLLBACK');
            return $applied;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return $applied;
    }

    /** @return Result<null> */
    private function applySteps(SqliteConnection $db): Result
    {
        /* sql-identifier: noticesDdl() returns a literal */
        if ($db->exec(CurrentSchema::noticesDdl()) === false) {
            return Result::databaseFailure('Could not create notices: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $exists = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'health_dismissals'");
        if ($exists !== 1) {
            return Result::success('health_dismissals is already gone.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $copy = $db->prepare(
            'INSERT OR IGNORE INTO notices (notice_key, fingerprint, dismissed_at)
             SELECT :prefix || issue_key, fingerprint, dismissed_at FROM health_dismissals',
        );
        if ($copy === false) {
            return Result::databaseFailure('Could not prepare the dismissal copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $copy->bindValue(':prefix', NoticeKind::Health->prefix(), SQLITE3_TEXT);
        $result = $copy->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $copy->close();
            return Result::databaseFailure('Could not copy the health dismissals: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $copied = $db->changes();
        $result->finalize();
        // The statement reads health_dismissals, so it closes before the drop.
        $copy->close();

        if ($db->exec('DROP TABLE health_dismissals') === false) {
            return Result::databaseFailure('Could not drop health_dismissals: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success(sprintf('Moved %d health dismissals into notices.', $copied))->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
