<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * v361 to v362: a lyrics file of an album names the line of the song its file name begins with, as a
 * library scan of this version names it, so it goes with its song and the song's History lists it,
 * as docs/MEDIA_IDENTITY.md "A side file has a line of its own" says.
 *
 * A lyrics file is a side file with a subtitle's extension, such as `01 - Tide.lrc`, whose line names
 * no song. Its song is the live audio or video file of the same album, in the same folder or, for a
 * lyrics file in a `Subs` folder, in the folder above, whose name without its extension is a part of
 * the lyrics file's name that ends before a dot, a hyphen, an underscore, or a space, the longest
 * such name winning, as the scan reads it. Two songs whose names are as long leave the lyrics file
 * naming none, so nothing goes with one song by a guess. The names are compared in their own letter
 * case, because the step cannot ask the folder whether it ignores case as the scan does, so a lyrics
 * file whose name differs from its song's in letter case alone is left for the next scan of its album.
 *
 * The trigger the update fires gives the lyrics file's line the song's links and part, and keeps the
 * links it drops in the link history. The read comes in the order of the lyrics files' lines, and each
 * line is given its song as soon as its rows end, so the step holds the names of one lyrics file at a
 * time however many a library holds. One transaction covers it, so a failure changes nothing, and a
 * second run finds no lyrics file left to give its song.
 */
final class V362LyricsFilesOnTheirSongsLines implements MigrationStep
{
    /** The extensions of a subtitle or a lyrics file, as {@see \App\Core\Files\FileTypeService} named them when the step shipped. */
    private const string LYRICS_EXTENSIONS = "'srt', 'ass', 'ssa', 'vtt', 'sub', 'idx', 'sup', 'pgs', 'smi', 'sbv', 'dfxp', 'ttml', 'lrc'";

    /** The extensions of a video or audio file, as {@see \App\Core\Files\FileTypeService::primaryMediaExtensions()} named them when the step shipped. */
    private const string MEDIA_EXTENSIONS = "'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg', 'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb',
        '3gp', '3g2', 'ogv', 'dv', 'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd',
        'wv', 'ape', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'";

    /** The name of a song's file `sf` without its extension, as the scan reads it. */
    private const string SONG_STEM = 'substr(sf.filename, 1, length(sf.filename) - length(sf.file_extension) - 1)';

    public function targetVersion(): int
    {
        return 362;
    }

    public function describe(): string
    {
        return 'Giving each lyrics file the line of its song';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin giving each lyrics file its song: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->giveLyricsTheirSongs(new SqliteStatementRunner($db, $logger));
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the songs of the lyrics files: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $logger->info('Lyrics files given the line of their song: ' . $done->getValue(), $category);

        return Result::success('Each lyrics file names the line of its song.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The lyrics files and the songs of their folders are listed first, and each lyrics file is paired
     * only with the songs whose name without its extension is a part of its own name that ends before
     * a separator, so the read costs each lyrics file a few lookups however many songs its folder
     * holds. A write changes only the line whose rows the read has passed, so the lists taken before
     * the first write are the ones a read at any later point would take.
     *
     * @return Result<int> The lines of lyrics files given their song.
     */
    private function giveLyricsTheirSongs(SqliteStatementRunner $runner): Result
    {
        $category = LogCategory::forClass(self::class);
        $listed = $this->listLyricsAndSongs($runner);
        if ($listed->isFailure()) {
            return $listed;
        }
        /** @var array{line: int, length: int, songs: array<int, true>} $named */
        $named = ['line' => 0, 'length' => 0, 'songs' => []];
        $given = 0;
        /** @var Result<int>|null $failed */
        $failed = null;
        $give = static function (int $line, int $song) use ($runner, $category, &$given): ?Result {
            if ($line === 0 || $song === 0) {
                return null;
            }
            $pointed = $runner->execute(
                'UPDATE media_items SET video_item_id = :song WHERE id = :line AND video_item_id IS NULL',
                [':song' => [$song, SQLITE3_INTEGER], ':line' => [$line, SQLITE3_INTEGER]],
                'V362LyricsFilesOnTheirSongsLines give the song',
                $category,
            );
            if ($pointed->isFailure()) {
                return $pointed;
            }
            $given += $pointed->getValue();

            return null;
        };
        // The recursive part lists each place in a lyrics file's name, and the separators among them
        // end the parts a song's name can be. CROSS JOIN keeps the lyrics files outside, because SQLite
        // otherwise reads every listed song first.
        $pairs = $runner->fetchUntil(
            "WITH RECURSIVE cut(line, title, name, folder, at) AS (
                 SELECT line, title, name, folder, 2 FROM temp.v362_lyrics WHERE length(name) >= 2
                 UNION ALL
                 SELECT line, title, name, folder, at + 1 FROM cut WHERE at < length(name)
             )
             SELECT /* bulk-read-allow: the lyrics files that name no song, each with the songs of its folder whose name starts its own, one lyrics file after another */
                    c.line, c.at - 1 AS length, s.line AS song
               FROM cut c
              CROSS JOIN temp.v362_songs s ON s.folder = c.folder AND s.stem = substr(c.name, 1, c.at - 1) AND s.title = c.title
              WHERE substr(c.name, c.at, 1) IN ('.', '-', '_', ' ')
              ORDER BY c.line",
            [],
            'V362LyricsFilesOnTheirSongsLines pairs',
            static function (array $row) use (&$named, &$failed, $give): bool {
                $line = RowCast::int($row['line'] ?? null);
                if ($line !== $named['line']) {
                    $failed = $give($named['line'], self::onlySong($named['songs']));
                    if ($failed !== null) {
                        return false;
                    }
                    $named = ['line' => $line, 'length' => 0, 'songs' => []];
                }
                $length = RowCast::int($row['length'] ?? null);
                $song = RowCast::int($row['song'] ?? null);
                if ($length > $named['length']) {
                    $named['length'] = $length;
                    $named['songs'] = [$song => true];
                } elseif ($length === $named['length']) {
                    $named['songs'][$song] = true;
                }

                return true;
            },
            $category,
        );
        if ($pairs->isFailure()) {
            return $pairs;
        }
        if ($failed !== null) {
            return $failed;
        }
        $failed = $give($named['line'], self::onlySong($named['songs']));
        if ($failed !== null) {
            return $failed;
        }
        foreach (['DROP TABLE temp.v362_lyrics', 'DROP TABLE temp.v362_songs'] as $sql) {
            $dropped = $runner->execute($sql, [], 'V362LyricsFilesOnTheirSongsLines lists', $category);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithInt($given);
    }

    /**
     * Lists in two temporary tables the live lyrics files of albums whose lines name no song, each
     * with the folder its song is looked for in, and the live songs of those folders with their names
     * without the extension, keyed on the folder and that name. SQLite keeps both out of PHP's memory,
     * and they go with the step's transaction when it rolls back.
     *
     * @return Result<null>
     */
    private function listLyricsAndSongs(SqliteStatementRunner $runner): Result
    {
        $statements = [
            'DROP TABLE IF EXISTS temp.v362_lyrics',
            'DROP TABLE IF EXISTS temp.v362_songs',
            'CREATE TEMP TABLE v362_lyrics (line INTEGER NOT NULL, title INTEGER NOT NULL, name TEXT NOT NULL, folder TEXT NOT NULL)',
            "INSERT INTO temp.v362_lyrics (line, title, name, folder)
             SELECT l.id, l.media_title_id, lf.filename,
                    CASE WHEN lower(substr(lf.directory, -5)) = '/subs' THEN substr(lf.directory, 1, length(lf.directory) - 5) ELSE lf.directory END
               FROM media_items l
               JOIN media_titles t ON t.id = l.media_title_id AND t.kind = 'album'
               JOIN media_files lf ON lf.media_item_id = l.id AND lf.deleted_at IS NULL
              WHERE l.kind = 'companion' AND l.video_item_id IS NULL
                AND lower(lf.file_extension) IN (" . self::LYRICS_EXTENSIONS . ')',
            'CREATE TEMP TABLE v362_songs (folder TEXT NOT NULL, stem TEXT NOT NULL, title INTEGER NOT NULL, line INTEGER NOT NULL)',
            'INSERT INTO temp.v362_songs (folder, stem, title, line)
             SELECT sf.directory, ' . self::SONG_STEM . ", s.media_title_id, s.id
               FROM media_files sf
               JOIN media_items s ON s.id = sf.media_item_id AND s.kind = 'media'
              WHERE sf.deleted_at IS NULL
                AND lower(sf.file_extension) IN (" . self::MEDIA_EXTENSIONS . ')
                AND sf.directory IN (SELECT folder FROM temp.v362_lyrics)',
            'CREATE INDEX temp.idx_v362_songs_stem ON v362_songs(folder, stem)',
        ];
        foreach ($statements as $sql) {
            $done = $runner->execute($sql, [], 'V362LyricsFilesOnTheirSongsLines lists', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The lyrics files and their songs are listed.', LogLevel::Debug);
    }

    /**
     * The line of the one song a lyrics file's name begins with, or 0 when two songs' names as long
     * begin it, because then the step cannot tell which song the lyrics are of.
     *
     * @param array<int, true> $songs the lines of the songs whose names are the longest that begin the lyrics file's
     */
    private static function onlySong(array $songs): int
    {
        return count($songs) === 1 ? array_key_first($songs) : 0;
    }
}
