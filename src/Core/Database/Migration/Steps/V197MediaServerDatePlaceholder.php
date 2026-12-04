<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v196 to v197: clears the `0001-01-01` that Jellyfin and Emby give an item with no date.
 *
 * Rows stored before the Jellyfin family reader refused that date keep year 1, and the merge
 * keeps a stored date no source replaces. The step clears a date or year below 1000 on the
 * family's media server rows, and the merged entry and title values those rows gave. The merged
 * updates run first, because they find their rows through the media server rows they clear.
 * The constants are copies as v197 shipped them. One transaction covers the step, and a second
 * run changes nothing.
 */
final class V197MediaServerDatePlaceholder implements MigrationStep
{
    /** The `mediaserver_*.service` values the Jellyfin family reader writes. */
    private const string JELLYFIN_SERVICE = 'jellyfin';
    private const string EMBY_SERVICE = 'emby';

    /** The first year the Jellyfin family reader keeps. */
    private const int FIRST_YEAR = 1000;

    /** The key of the media server entry update in {@see statements()}. */
    private const string ENTRY_ROWS = 'the media server entry dates';

    /** The key of the media server title update in {@see statements()}. */
    private const string TITLE_ROWS = 'the media server title dates';

    public function targetVersion(): int
    {
        return 197;
    }

    public function describe(): string
    {
        return 'Clearing the year 1 date Jellyfin and Emby gave items with no date';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);

        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not start clearing the media server dates: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $changes = [];
        foreach ($this->statements() as $what => $sql) {
            $statement = $db->prepare($sql);
            if ($statement === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not prepare to clear ' . $what . ': ' . $message)->withCategory($category);
            }
            $statement->bindValue(':jellyfin', self::JELLYFIN_SERVICE, SQLITE3_TEXT);
            $statement->bindValue(':emby', self::EMBY_SERVICE, SQLITE3_TEXT);
            $statement->bindValue(':first_year', self::FIRST_YEAR, SQLITE3_INTEGER);
            if ($statement->execute() === false) {
                return $this->rollBack($db, 'Could not clear ' . $what);
            }
            $statement->close();
            $changes[$what] = $db->changes();
        }

        if (!$db->exec('COMMIT')) {
            return $this->rollBack($db, 'Could not commit the cleared media server dates');
        }

        $entries = $changes[self::ENTRY_ROWS];
        $titles = $changes[self::TITLE_ROWS];
        $message = sprintf('Cleared a date below year 1000 on %d media server entries and %d media server titles.', $entries, $titles);
        if ($entries + $titles > 0) {
            $logger->info($message, $category);
        }

        return Result::success($message, LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<null> */
    private function rollBack(SqliteConnection $db, string $failure): Result
    {
        $message = $db->lastErrorMsg();
        $db->exec('ROLLBACK');

        return Result::databaseFailure($failure . ': ' . $message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The five updates by what they clear. Each merged value is cleared only where it is below
     * 1000 and a family row of the same entry or title holds the placeholder.
     *
     * @return array<string, string>
     */
    private function statements(): array
    {
        $family = 'service IN (:jellyfin, :emby)';
        $below = static fn(string $column): string => "($column GLOB '[0-9][0-9][0-9][0-9]*' AND CAST(substr($column, 1, 4) AS INTEGER) < :first_year)";
        $placeholderTitles = "SELECT media_title_id FROM mediaserver_titles
                               WHERE $family AND media_title_id IS NOT NULL
                                 AND (year < :first_year OR {$below('originally_available_at')})";

        return [
            'the merged entry dates' => "UPDATE media_entries SET release_date = NULL
                 WHERE {$below('release_date')}
                   AND id IN (SELECT media_entry_id FROM mediaserver_entries
                               WHERE $family AND media_entry_id IS NOT NULL AND {$below('originally_available_at')})",
            'the merged title dates' => "UPDATE media_title_details SET release_date = NULL
                 WHERE {$below('release_date')} AND media_title_id IN ($placeholderTitles)",
            'the merged title years' => "UPDATE media_titles SET release_year = NULL
                 WHERE release_year < :first_year AND id IN ($placeholderTitles)",
            self::ENTRY_ROWS => "UPDATE mediaserver_entries SET originally_available_at = NULL
                 WHERE $family AND {$below('originally_available_at')}",
            self::TITLE_ROWS => "UPDATE mediaserver_titles
                   SET year = CASE WHEN year < :first_year THEN NULL ELSE year END,
                       originally_available_at = CASE WHEN {$below('originally_available_at')} THEN NULL ELSE originally_available_at END
                 WHERE $family AND (year < :first_year OR {$below('originally_available_at')})",
        ];
    }
}
