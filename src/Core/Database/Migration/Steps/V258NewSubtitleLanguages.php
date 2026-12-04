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
 * v257 to v258: a row of the New Subtitles page that names no language gets the language a new
 * row of its kind would get, so the page's Language filter and its settings Languages to List
 * and List Subtitles with No Language read it as the language the row shows.
 *
 * Step 255 added the `language` column and left it empty on every row listed before it. A
 * subtitle file's row takes the language its file name claims, read by the same
 * {@see SubtitleLanguageFromName} that gives a newly listed file its language, and a track's row
 * takes the language MediaInfo stored for that track, uppercased as a newly listed track's is.
 * A row keeps no language when neither its file name nor its track says one, and a row that names a language
 * is never touched, so a second run changes nothing.
 */
final class V258NewSubtitleLanguages implements MigrationStep
{
    /** The SQL function this step registers, which answers the language a file name claims. */
    private const string LANGUAGE_FUNCTION = 'tabularr_v258_subtitle_language';

    private const string FILES = 'UPDATE media_new_subtitles
        SET language = (SELECT ' . self::LANGUAGE_FUNCTION . '(mf.filename) FROM media_files mf WHERE mf.id = media_new_subtitles.media_file_id)
        WHERE language IS NULL AND track_number IS NULL';

    private const string TRACKS = "UPDATE media_new_subtitles
        SET language = (SELECT nullif(upper(trim(ifnull(tt.language_normalized, ''))), '')
                          FROM mediainfo_text_tracks tt
                         WHERE tt.media_file_id = media_new_subtitles.media_file_id AND tt.stream_order = media_new_subtitles.track_number
                         ORDER BY tt.id LIMIT 1)
        WHERE language IS NULL AND track_number IS NOT NULL";

    public function __construct(
        private readonly SubtitleLanguageFromName $languages = new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
    ) {}

    public function targetVersion(): int
    {
        return 258;
    }

    public function describe(): string
    {
        return 'Filling in the language of each new subtitle listed before languages were stored';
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
        $before = self::unnamed($db);
        foreach ([self::FILES, self::TRACKS] as $sql) {
            if ($before === null || $db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not fill in the languages of the new subtitles: ' . $error)->withCategory($category);
            }
        }
        $after = self::unnamed($db);
        if ($after === null || $db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if ($before > $after) {
            $logger->info(sprintf('%s new subtitles listed before languages were stored now have their language, and %s name no language.', CountFormatter::format($before - $after), CountFormatter::format($after)), $category);
        }

        return Result::success('The new subtitles have their languages.', LogLevel::Debug)->withCategory($category);
    }

    /** How many rows name no language, or null when the count fails. */
    private static function unnamed(SqliteConnection $db): ?int
    {
        $count = $db->querySingle('SELECT COUNT(*) FROM media_new_subtitles WHERE language IS NULL');

        return is_int($count) ? $count : null;
    }
}
