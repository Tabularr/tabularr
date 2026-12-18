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
use App\Core\Utils\RowCast;

/**
 * v351 to v352: the database records when its Title History began, so a title Tabularr found before
 * then says that its history starts at that date rather than that nothing changed since Tabularr
 * found it, and shows no first folder, which the history never saw. See docs/MEDIA_IDENTITY.md
 * "Title History".
 *
 * Step 331 created the history empty and wrote no date. The history began when that step ran,
 * which nothing recorded, so this step takes the earliest of two moments at or before it: the first
 * row of the history, and the pre-update backup Tabularr made before the update that brought the
 * database from below version 331, whose name says the version it was made from. With neither, the
 * history began with this update. A database with no title records no date, because every title it
 * finds from now on has its whole history. A second run finds the row and changes nothing.
 */
final class V352TitleHistoryStart implements MigrationStep
{
    /** The version whose step created the Title History. */
    private const int HISTORY_VERSION = 331;

    /** The name of a pre-update backup, as BackupService wrote it when the step shipped, with the version it was made from. */
    private const string PRE_UPDATE_NAME = '/^pre_update_.+_from_v(\d+)_\d{8}_\d{6}$/';

    public function targetVersion(): int
    {
        return 352;
    }

    public function describe(): string
    {
        return 'Recording when the Title History began';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec(CurrentSchema::TITLE_HISTORY_START) === false) {
            return Result::databaseFailure('Could not create the start of the Title History: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->querySingle('SELECT COUNT(*) FROM media_title_history_start') !== 0
            || $db->querySingle('SELECT EXISTS (SELECT 1 FROM media_titles)') !== 1) {
            return Result::success('The Title History needs no start.', LogLevel::Debug)->withCategory($category);
        }

        $moments = [time()];
        if ($ddl->columnExists('media_title_events', 'at')) {
            $first = $db->querySingle('SELECT MIN(at) FROM media_title_events');
            if (is_int($first)) {
                $moments[] = $first;
            }
        }
        $backup = $this->updateBackupBeforeTheHistory($db, $ddl);
        if ($backup !== null) {
            $moments[] = $backup;
        }

        $statement = $db->prepare('INSERT INTO media_title_history_start (id, began_at) VALUES (1, :at)');
        if ($statement === false) {
            return Result::databaseFailure('Could not record the start of the Title History: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $statement->bindValue(':at', min($moments), SQLITE3_INTEGER);
        if ($statement->execute() === false) {
            return Result::databaseFailure('Could not record the start of the Title History: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The Title History records when it began.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * When the newest pre-update backup made from a version below 331 was made, in Unix seconds,
     * which is the update that created the history unless a later update came from below 331 too,
     * or null when no such backup is listed.
     */
    private function updateBackupBeforeTheHistory(SqliteConnection $db, SchemaDdlOperations $ddl): ?int
    {
        if (!$ddl->columnExists('system_backups', 'backup_name')) {
            return null;
        }
        $rows = $db->query("SELECT backup_name, created_at FROM system_backups WHERE backup_name LIKE 'pre\\_update\\_%' ESCAPE '\\'");
        if ($rows === false) {
            return null;
        }
        $backups = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $newest = null;
        foreach ($backups === false ? [] : $backups as $row) {
            if (preg_match(self::PRE_UPDATE_NAME, RowCast::string($row['backup_name'] ?? null), $match) !== 1 || (int) $match[1] >= self::HISTORY_VERSION) {
                continue;
            }
            $made = strtotime(RowCast::string($row['created_at'] ?? null) . ' UTC');
            if ($made !== false && ($newest === null || $made > $newest)) {
                $newest = $made;
            }
        }

        return $newest;
    }
}
