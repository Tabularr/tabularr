<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * A title that no media manager and no media server dates takes the oldest modified time of its
 * files as its added date, as a file with no server date already takes its own.
 *
 * The step replaces the triggers that keep `media_titles.added_at` with the ones
 * {@see CurrentSchema::currentAddedDateStatements()} makes, which also watch the file chain, and fills
 * every title that has no date with {@see CurrentSchema::titleAddedDateSql()}. A title a source
 * dates keeps its date, because the sources still win. One transaction covers it all, so a
 * failure changes nothing, and a second run finds every title it can date dated and changes
 * nothing.
 */
final class V327TitleAddedDatesFromFiles implements MigrationStep
{
    public function targetVersion(): int
    {
        return 327;
    }

    public function describe(): string
    {
        return 'Dating each title no media manager or media server dates by its files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin dating titles by their files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $error = $this->applyInTransaction($db);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not date titles by their files: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit dating titles by their files: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Titles no source dates are dated by their files.')->withCategory(LogCategory::forClass(self::class));
    }

    /** The error that stopped the step, or null when every statement ran. */
    private function applyInTransaction(SqliteConnection $db): ?string
    {
        $statements = [];
        foreach (CurrentSchema::TITLE_ADDED_DATE_TRIGGERS as $trigger) {
            $statements[] = "DROP TRIGGER IF EXISTS {$trigger}";
        }
        $statements = [
            ...$statements,
            ...CurrentSchema::currentAddedDateStatements(),
            'UPDATE media_titles SET added_at = ' . CurrentSchema::titleAddedDateSql() . ' WHERE added_at IS NOT ' . CurrentSchema::titleAddedDateSql(),
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: the trigger names, currentAddedDateStatements() and titleAddedDateSql() are literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }
}
