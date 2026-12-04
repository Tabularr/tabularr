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
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;

/**
 * v263 to v264: a subtitle file's row on the New Subtitles page takes the language its name
 * claims as {@see SubtitleLanguageFromName} reads it now, which skips the sub-labels of
 * {@see \App\Core\Utils\SubtitleNameLabels}, so `Movie.en.commentary.srt` is English where it
 * named no language before.
 *
 * A file's row always holds the language its file name claims, because every write of the row
 * reads the name again, so the step reads each file row's name and writes only the rows whose
 * stored language differs from the answer. A track's row takes its language from MediaInfo and
 * is never touched, and a second run changes nothing.
 */
final class V264NewSubtitleLanguagesBehindLabels implements MigrationStep
{
    /** The SQL function this step registers, which answers the language a file name claims. */
    private const string LANGUAGE_FUNCTION = 'tabularr_v264_subtitle_language';

    private const string FILES = 'UPDATE media_new_subtitles AS n
        SET language = named.language
        FROM (SELECT ns.id, ' . self::LANGUAGE_FUNCTION . '(mf.filename) AS language
                FROM media_new_subtitles ns
                JOIN media_files mf ON mf.id = ns.media_file_id
               WHERE ns.track_number IS NULL) AS named
        WHERE named.id = n.id AND n.language IS NOT named.language';

    public function __construct(
        private readonly SubtitleLanguageFromName $languages = new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
    ) {}

    public function targetVersion(): int
    {
        return 264;
    }

    public function describe(): string
    {
        return 'Reading the language of each new subtitle behind its forced, commentary, or other label';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $registered = $db->createFunction(
            self::LANGUAGE_FUNCTION,
            fn(mixed $name): ?string => is_string($name) ? $this->languages->resolve(basename(str_replace('\\', '/', $name))) : null,
            1,
            \Pdo\Sqlite::DETERMINISTIC,
        );
        if (!$registered) {
            return Result::databaseFailure('Could not register the subtitle language function: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->exec(self::FILES) === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not read the languages of the new subtitles again: ' . $error)->withCategory($category);
        }
        $changed = $db->changes();
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if ($changed > 0) {
            $logger->info(sprintf('%s new subtitles have the language their file name claims behind a label.', CountFormatter::format($changed)), $category);
        }

        return Result::success('The new subtitles have the languages their file names claim.', LogLevel::Debug)->withCategory($category);
    }
}
