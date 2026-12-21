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
use App\Core\Utils\DbClock;

/**
 * v210 to v211: an audio file's row in `media_file_releases` loses the facts read from its name.
 *
 * It deletes the source, resolution, quality name, streaming service, release group, edition,
 * proper, repack, and version of every file with an audio extension. They are parts of track
 * titles, such as the group `Round` of `Merry-Go-Round.mp3`, and `ReleaseFactsParser` reads none
 * from such a name. A row with an edit or an override keeps everything, notes and revisions
 * stay everywhere, and a video or any other file is left alone. Nothing brings the values back.
 */
final class V211AudioReleaseFacts implements MigrationStep
{
    /** @var list<string> `FileTypeService::extensionsIn('audio')` at this version. */
    public const array AUDIO_EXTENSIONS = [
        'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka',
        'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd', 'wv', 'ape', 'mp2',
    ];

    public function targetVersion(): int
    {
        return 211;
    }

    public function describe(): string
    {
        return 'Emptying the release details that were read from the names of music files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $stmt = $db->prepare(
            "UPDATE media_file_releases
                SET source = NULL, resolution = NULL, quality_name = NULL, streaming_service = NULL,
                    release_group = NULL, edition = NULL, proper = 0, repack = 0, version = NULL,
                    updated_at = :now
              WHERE edited_at IS NULL
                AND overrides_json IN ('', '[]')
                AND (
                    source IS NOT NULL OR resolution IS NOT NULL OR quality_name IS NOT NULL
                    OR streaming_service IS NOT NULL OR release_group IS NOT NULL
                    OR edition IS NOT NULL OR proper <> 0 OR repack <> 0 OR version IS NOT NULL
                )
                AND EXISTS (
                    SELECT 1 FROM media_files mf
                     WHERE mf.id = media_file_releases.media_file_id
                       AND lower(mf.file_extension) IN (SELECT value FROM json_each(:extensions))
                )",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Could not empty the release facts of audio files: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $stmt->bindValue(':now', DbClock::now(), SQLITE3_TEXT);
        $stmt->bindValue(':extensions', '["' . implode('","', self::AUDIO_EXTENSIONS) . '"]', SQLITE3_TEXT);
        if ($stmt->execute() === false) {
            return Result::databaseFailure('Could not empty the release facts of audio files: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $emptied = $db->changes();
        if ($emptied > 0) {
            $logger->info(sprintf('Release details read from the names of %s are emptied.', CountFormatter::withNoun($emptied, 'music file', 'music files')), $category);
        }

        return Result::success('Audio files hold no release facts read from their names.', LogLevel::Debug)->withCategory($category);
    }
}
