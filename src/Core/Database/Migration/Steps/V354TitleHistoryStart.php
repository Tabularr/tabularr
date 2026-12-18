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

/**
 * v353 to v354: the database records when its Title History began, so a title Tabularr found before
 * then says that its history starts at that date rather than that nothing changed since Tabularr
 * found it, and shows no first folder, which the history never saw. See docs/MEDIA_IDENTITY.md
 * "Title History".
 *
 * Step 331 created the history empty and wrote no date. The history began when that step ran, which
 * nothing recorded, so this step takes the first row of the history, which no row comes before, and
 * the time of this update when the history has no row. That may be later than the true start, but
 * never earlier, so a title never claims a history Tabularr did not keep. A pre-update backup is no
 * witness, because its row is written after the steps, and a database restored from before step 331
 * keeps the rows of backups made after it. A database with no title records no date, because every
 * title it finds from now on has its whole history. A second run finds the row and changes nothing.
 */
final class V354TitleHistoryStart implements MigrationStep
{
    public function targetVersion(): int
    {
        return 354;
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
        if ($db->querySingle('SELECT COUNT(*) FROM media_title_history_starts') !== 0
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

        $statement = $db->prepare('INSERT INTO media_title_history_starts (id, began_at) VALUES (1, :at)');
        if ($statement === false) {
            return Result::databaseFailure('Could not record the start of the Title History: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $statement->bindValue(':at', min($moments), SQLITE3_INTEGER);
        if ($statement->execute() === false) {
            return Result::databaseFailure('Could not record the start of the Title History: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The Title History records when it began.', LogLevel::Debug)->withCategory($category);
    }
}
