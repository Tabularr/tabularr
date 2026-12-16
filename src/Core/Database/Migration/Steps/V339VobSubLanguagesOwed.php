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
 * v338 to v339: adds `media_new_subtitles.owes_languages`, which marks a VobSub file that New
 * Subtitles listed before it named every language of such a file.
 *
 * Its `language` holds the language of the file name, and the other languages are in the file, on a
 * disk that may be away while the database updates. So the step marks each such row and reads no
 * file, and Read New Subtitles, which the background runner starts by itself, reads the files and
 * clears the marks. The row keeps its check and its ignoring, because only the language changes. The
 * column is added and the rows are marked one after the other, so a step that was stopped between the
 * two marks the rows when it runs again.
 */
final class V339VobSubLanguagesOwed implements MigrationStep
{
    public function targetVersion(): int
    {
        return 339;
    }

    public function describe(): string
    {
        return 'Marking the VobSub subtitles whose languages are read next';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('media_new_subtitles', 'owes_languages', CurrentSchema::NEW_SUBTITLE_OWES_LANGUAGES);
        $marked = $db->exec("UPDATE media_new_subtitles SET owes_languages = 1
            WHERE track_number IS NULL AND media_file_id IN (SELECT id FROM media_files WHERE lower(file_extension) = 'idx')");
        if (!$ddl->columnExists('media_new_subtitles', 'owes_languages') || $marked === false || $db->exec(CurrentSchema::NEW_SUBTITLE_OWES_LANGUAGES_INDEX) === false) {
            return Result::databaseFailure('Could not mark the VobSub subtitles whose languages are read next: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The VobSub subtitles whose languages are read next are marked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
