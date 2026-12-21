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
use App\Core\Utils\CountFormatter;

/**
 * v125 to v126: a media server title row of a series stores `series` where it stored `show`.
 *
 * `show` is Plex's word, which the adapters copied into `mediaserver_titles.library_type`.
 * From v126 they write the title kind `media_titles.kind` stores, so the winning row pairs the
 * two columns by equality. `mediaserver_libraries.library_type` mirrors each server's own
 * library list and keeps its word. See docs/MEDIA_KINDS.md "The kind-spelling rule".
 */
final class V126MediaServerSeriesLibraryType implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The `library_type` a series title row stored before v126. */
    public const string PREVIOUS = 'show';

    /** The `library_type` a series title row stores from v126, the series title kind. */
    public const string CURRENT = 'series';

    public function targetVersion(): int
    {
        return 126;
    }

    public function describe(): string
    {
        return 'Storing series as the library type of a media server series title row';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('mediaserver_titles', 'library_type')) {
            return Result::success('mediaserver_titles.library_type absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statement = $db->prepare('UPDATE mediaserver_titles SET library_type = :current WHERE library_type = :previous');
        if ($statement === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not prepare the rewrite of mediaserver_titles.library_type: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->bindValue(':current', self::CURRENT, SQLITE3_TEXT);
        $statement->bindValue(':previous', self::PREVIOUS, SQLITE3_TEXT);
        if ($statement->execute() === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not rewrite mediaserver_titles.library_type: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->close();
        $rewritten = $db->changes();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success(
            sprintf('Stored series as the library type of %s.', CountFormatter::withNoun($rewritten, 'media server title row', 'media server title rows')),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
