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
 * v194 to v195: clears the year 1 that Lidarr's `0001-01-01` gave an album with no release date.
 *
 * Rows stored before the Lidarr reader refused that date keep year 1, and the merge keeps a
 * stored year no source replaces. The step clears a year or date below 1000 on Lidarr's rows,
 * the album titles and their details, so a media server or a metadata provider dates the album
 * or it has no year. The constants are copies as v195 shipped them. One transaction covers the
 * step, and a second run changes nothing.
 */
final class V195AlbumYearPlaceholder implements MigrationStep
{
    /** The `media_titles.kind` of a music title. */
    private const string ALBUM_KIND = 'album';

    /** The `mediamanager_titles.service` of a Lidarr row. */
    private const string LIDARR_SERVICE = 'lidarr';

    /** The first year the Lidarr reader keeps. */
    private const int FIRST_YEAR = 1000;

    public function targetVersion(): int
    {
        return 195;
    }

    public function describe(): string
    {
        return 'Clearing the year 1 Lidarr gave albums with no release date';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);

        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not start clearing the album years: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $cleared = 0;
        foreach ($this->statements() as $what => [$sql, $bindings]) {
            $statement = $db->prepare($sql);
            if ($statement === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not prepare to clear ' . $what . ': ' . $message)->withCategory($category);
            }
            foreach ($bindings as $name => [$value, $type]) {
                $statement->bindValue($name, $value, $type);
            }
            if ($statement->execute() === false) {
                return $this->rollBack($db, 'Could not clear ' . $what);
            }
            $statement->close();
            $cleared = $db->changes();
        }

        if (!$db->exec('COMMIT')) {
            return $this->rollBack($db, 'Could not commit the cleared album years');
        }

        $message = sprintf('Cleared a year below 1000 on %d albums.', $cleared);
        if ($cleared > 0) {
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
     * The three updates by what they clear. The album titles come last, so the count after the
     * loop is the number of albums that lost a year.
     *
     * @return array<string, array{string, array<string, array{int|string, int}>}>
     */
    private function statements(): array
    {
        $firstYear = [':first_year' => [self::FIRST_YEAR, SQLITE3_INTEGER]];
        $album = [':kind' => [self::ALBUM_KIND, SQLITE3_TEXT]];

        return [
            "Lidarr's album years" => [
                "UPDATE mediamanager_titles SET year = NULL, release_date = NULL
                  WHERE service = :service
                    AND (year < :first_year
                         OR (release_date GLOB '[0-9][0-9][0-9][0-9]*' AND CAST(substr(release_date, 1, 4) AS INTEGER) < :first_year))",
                [':service' => [self::LIDARR_SERVICE, SQLITE3_TEXT]] + $firstYear,
            ],
            'the album release dates' => [
                "UPDATE media_title_details SET release_date = NULL
                  WHERE release_date GLOB '[0-9][0-9][0-9][0-9]*' AND CAST(substr(release_date, 1, 4) AS INTEGER) < :first_year
                    AND media_title_id IN (SELECT id FROM media_titles WHERE kind = :kind)",
                $album + $firstYear,
            ],
            'the album years' => [
                'UPDATE media_titles SET release_year = NULL WHERE kind = :kind AND release_year < :first_year',
                $album + $firstYear,
            ],
        ];
    }
}
