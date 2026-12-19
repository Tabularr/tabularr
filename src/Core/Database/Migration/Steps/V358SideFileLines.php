<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v357 to v358: each side file, a subtitle, an NFO file, a poster, or a cue sheet, has a line of
 * versions of its own, and `media_items.kind` says only what a line's file is, `media`, `companion`,
 * or `extra`, as docs/MEDIA_IDENTITY.md "A side file has a line of its own" says.
 *
 * SQLite cannot change a CHECK in place, so `media_items` is rebuilt with every ID, every row, and
 * the AUTOINCREMENT high-water mark kept, a `title`, `entry`, or `dedicated` item becoming a `media`
 * line, and with the new column `video_item_id`. The triggers that name the table are set aside for
 * the rebuild and made again as they were, and every index of the table is made again with the same
 * name, columns, and condition. {@see FileLineageSplit} then runs again on every item with side files
 * apart, which splits what the writers of the version before met since its own split, and gives each
 * side file on an item with a video a line of its own that names the video whose name starts its own,
 * or no video where none does, so nothing goes with one copy of an episode by a guess. A side file
 * the version before kept on its title's item, apart from its video's, is given the video in its
 * folder whose name starts its own the same way. A line that
 * holds no video or audio file at all becomes a `companion` line. A check stays on the line of the
 * video it was made on, and a new subtitle names the line of the video its file goes with, as both
 * did when the side file rode that line. One transaction covers it, so a failure changes nothing,
 * and a second run finds the column and changes nothing.
 */
final class V358SideFileLines implements MigrationStep
{
    /** The table as this step makes it, under a name of its own until it takes the place of the old one. */
    private const string ITEMS_DDL = "CREATE TABLE media_items_v357 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                kind TEXT NOT NULL DEFAULT 'media' CHECK (kind IN ('media', 'companion', 'extra')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                extra_key TEXT,
                media_title_extra_id INTEGER REFERENCES media_title_extras(id),
                video_item_id INTEGER REFERENCES media_items(id) ON DELETE SET NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id),
                CHECK (CASE kind WHEN 'media' THEN extra_key IS NULL WHEN 'extra' THEN extra_key IS NOT NULL ELSE 1 END),
                CHECK ((extra_key IS NULL) = (media_title_extra_id IS NULL)),
                CHECK (video_item_id IS NULL OR kind = 'companion')
            )";

    /** The indexes of the table, as the version before held them, and the new one of the video's line. */
    private const array INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_media_items_lookup ON media_items(media_title_id, part_number)',
        "CREATE INDEX IF NOT EXISTS idx_media_items_extra_key ON media_items(media_title_id, extra_key) WHERE kind = 'extra'",
        'CREATE INDEX IF NOT EXISTS idx_media_items_title_extra ON media_items(media_title_extra_id)',
        'CREATE INDEX IF NOT EXISTS idx_media_items_video ON media_items(video_item_id) WHERE video_item_id IS NOT NULL',
    ];

    /**
     * The extensions of a video or audio file, as {@see \App\Core\Files\FileTypeService::primaryMediaExtensions()}
     * named them when the step shipped, the same list {@see FileLineageSplit} reads.
     */
    private const string MEDIA_EXTENSIONS = "'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg', 'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb',
        '3gp', '3g2', 'ogv', 'dv', 'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd',
        'wv', 'ape', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'";

    /** The name of a video file `vf` without its extension, as {@see self::giveLoneSideFilesTheirVideos()} compares it. */
    private const string VIDEO_STEM = "CASE vf.file_extension WHEN '' THEN vf.filename ELSE substr(vf.filename, 1, length(vf.filename) - length(vf.file_extension) - 1) END";

    public function targetVersion(): int
    {
        return 358;
    }

    public function describe(): string
    {
        return 'Giving each side file its own line of versions';
    }

    /**
     * Foreign keys are off for the rebuild, because dropping `media_items` with them on deletes or
     * refuses every file and link that names an item.
     *
     * @return Result<null>
     */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($ddl->columnExists('media_items', 'video_item_id')) {
            return Result::success('Each side file has its own line already.', LogLevel::Debug)->withCategory($category);
        }
        $foreignKeys = $db->querySingle('PRAGMA foreign_keys') === 1;
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = OFF') === false) {
            return Result::databaseFailure('Could not turn foreign keys off: ' . $db->lastErrorMsg())->withCategory($category);
        }
        try {
            if ($db->exec('BEGIN IMMEDIATE') === false) {
                return Result::databaseFailure('Could not begin giving each side file its line: ' . $db->lastErrorMsg())->withCategory($category);
            }
            $done = $this->applyInTransaction($db, $logger);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
            if ($db->exec('COMMIT') === false) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not keep the lines of the side files: ' . $db->lastErrorMsg())->withCategory($category);
            }
        } finally {
            if ($foreignKeys) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
        $logger->info('Each side file has its own line of versions: ' . (Json::encodeDisplayValue($done->getValue()) ?? ''), $category);

        return Result::success('Each side file has its own line of versions.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The step's work, inside the caller's transaction.
     *
     * @return Result<array<string, int>>
     */
    private function applyInTransaction(SqliteConnection $db, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $runner = new SqliteStatementRunner($db, $logger);
        // The triggers are read to the end before any is dropped, so the schema does not change under the read.
        $triggers = [];
        $read = $runner->fetchUntil(
            "SELECT /* bulk-read-allow: the triggers of the schema, a few dozen */ name, sql FROM sqlite_master
              WHERE type = 'trigger' AND (sql LIKE '%media_items%' OR name = 'media_new_subtitles_follow_file') ORDER BY name",
            [],
            'V358SideFileLines triggers',
            static function (array $row) use (&$triggers): bool {
                $triggers[] = $row;

                return true;
            },
            $category,
        );
        if ($read->isFailure()) {
            return $read;
        }
        $kept = [];
        foreach ($triggers as $row) {
            $name = RowCast::string($row['name'] ?? null);
            // The trigger of the new subtitles is made again in its current form after the split,
            // because the split places the checks itself, and the form before reads no video's line.
            if ($name !== 'media_new_subtitles_follow_file') {
                $kept[] = RowCast::string($row['sql'] ?? null);
            }
            /* sql-identifier: a trigger name sqlite_master holds, quoted */
            if ($db->exec('DROP TRIGGER IF EXISTS "' . str_replace('"', '""', $name) . '"') === false) {
                return Result::databaseFailure('Could not set a trigger aside: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        $before = RowCast::int($db->querySingle('SELECT COUNT(*) FROM media_items'));
        $highWater = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_items'");
        $statements = [
            'DROP TABLE IF EXISTS media_items_v357',
            self::ITEMS_DDL,
            "INSERT INTO media_items_v357 (id, media_title_id, part_number, kind, created_at, updated_at, extra_key, media_title_extra_id)
             SELECT id, media_title_id, part_number, CASE kind WHEN 'extra' THEN 'extra' ELSE 'media' END, created_at, updated_at, extra_key, media_title_extra_id
               FROM media_items",
            'DROP TABLE media_items',
            'ALTER TABLE media_items_v357 RENAME TO media_items',
            ...self::INDEXES,
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: literal DDL of this step */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not rebuild the lines of versions: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        if (is_int($highWater)) {
            $sequence = $runner->execute("UPDATE sqlite_sequence SET seq = MAX(seq, :seq) WHERE name = 'media_items'", [':seq' => [$highWater, SQLITE3_INTEGER]], 'V358SideFileLines sequence', $category);
            if ($sequence->isFailure()) {
                return $sequence;
            }
        }
        $after = RowCast::int($db->querySingle('SELECT COUNT(*) FROM media_items'));
        if ($after !== $before) {
            return Result::databaseFailure(sprintf('The rebuild kept %d lines of %d.', $after, $before))->withCategory($category);
        }

        $split = (new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: true, scope: FileLineageSplit::SCOPE_ALL))->run(DbClock::now());
        if ($split->isFailure()) {
            return Result::databaseFailure('Could not give each side file its own line: ' . $split->getMessage())->withCategory($category);
        }
        $companions = $runner->execute(
            "UPDATE media_items SET kind = 'companion'
              WHERE kind <> 'companion'
                AND EXISTS (SELECT 1 FROM media_files f WHERE f.media_item_id = media_items.id)
                AND NOT EXISTS (SELECT 1 FROM media_files f WHERE f.media_item_id = media_items.id
                                   AND (f.file_extension = '' OR lower(f.file_extension) IN (" . self::MEDIA_EXTENSIONS . ')))',
            [],
            'V358SideFileLines kinds',
            $category,
        );
        if ($companions->isFailure()) {
            return $companions;
        }

        foreach ([...$kept, CurrentSchema::currentNewSubtitlesFollowFileTrigger(), ...CurrentSchema::sideFileLineTriggers()] as $sql) {
            /* sql-identifier: the triggers the database held, and CurrentSchema's own literals */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not make a trigger again: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        $given = $this->giveLoneSideFilesTheirVideos($runner);
        if ($given->isFailure()) {
            return $given;
        }

        return Result::successWithArray([
            ...$split->getValue(),
            'lines_of_side_files_alone' => $companions->getValue(),
            'lone_side_files_given_their_video' => $given->getValue(),
            'lines' => $after,
        ]);
    }

    /**
     * Names the video of each side file's line that names none and links no episode, when a live
     * video file of the same series or movie title, in the same folder or the folder above a `Subs`
     * folder, has a name that, without its extension, starts the side file's name before a dot, the
     * longest such name winning, as a scan names a side file's video. A track's cover beside its
     * music file stays with the album, as a scan leaves it.
     *
     * The version before kept a side file of a video that no episode was known for, such as a
     * subtitle of an episode named by its air date, on its title's item rather than on its video's,
     * so the split, which reads one item at a time, met the two apart. A scan of this version gives
     * such a side file its video when it finds it, and this gives the side files of a library the
     * version before scanned the same. Two lines whose videos' names are as long leave the side file
     * naming none, so nothing goes with one copy of an episode by a guess. The trigger the update
     * fires gives the side file's line the video's links, part, and extra, and moves its new
     * subtitles and their checks to the video's line.
     *
     * The side files and the videos of their folders are listed first, and each side file is paired
     * only with the videos whose name without its extension is a part of its own name that ends before
     * a dot, so the read costs each side file a few lookups however many files its folder holds. The
     * read comes in the order of the side files' lines and each line is given its video as soon as its
     * rows end, so the step holds the names of one side file at a time however many side files a
     * library holds. A write changes only the line whose rows the read has passed, and the links the
     * trigger adds are that line's, so the lists taken before the first write are the ones a read at
     * any later point would take.
     *
     * @return Result<int> The lines of side files given their video.
     */
    private function giveLoneSideFilesTheirVideos(SqliteStatementRunner $runner): Result
    {
        $category = LogCategory::forClass(self::class);
        /** @var array{side: int, length: int, videos: array<int, true>} $named */
        $named = ['side' => 0, 'length' => 0, 'videos' => []];
        $given = 0;
        /** @var Result<int>|null $failed */
        $failed = null;
        $give = static function (int $side, int $video) use ($runner, $category, &$given): ?Result {
            if ($side === 0 || $video === 0) {
                return null;
            }
            $pointed = $runner->execute(
                'UPDATE media_items SET video_item_id = :video WHERE id = :side AND video_item_id IS NULL',
                [':video' => [$video, SQLITE3_INTEGER], ':side' => [$side, SQLITE3_INTEGER]],
                'V358SideFileLines lone side file',
                $category,
            );
            if ($pointed->isFailure()) {
                return $pointed;
            }
            $given += $pointed->getValue();

            return null;
        };
        $listed = $this->listLoneSideFiles($runner);
        if ($listed->isFailure()) {
            return $listed;
        }
        // Each lone side file is paired only with the videos whose name without its extension is a
        // part of its own name that ends before a dot, which the recursive part lists one dot at a
        // time and the index of the listed videos finds, so a folder of thousands of episodes costs
        // each side file a few lookups rather than a read of the whole folder. CROSS JOIN keeps the
        // side files' names outside, because SQLite otherwise reads every listed video first.
        $pairs = $runner->fetchUntil(
            "WITH RECURSIVE dots(side_line, title, name, folder, above, at) AS (
                 SELECT side_line, title, name, folder, above, instr(name, '.') FROM temp.v358_lone WHERE instr(name, '.') > 0
                 UNION ALL
                 SELECT side_line, title, name, folder, above, at + instr(substr(name, at + 1), '.') FROM dots WHERE instr(substr(name, at + 1), '.') > 0
             )
             SELECT /* bulk-read-allow: the side files no video or episode holds, each with the videos of its folder whose name starts its own, one side file after another */
                    d.side_line, d.name AS side_name, v.line AS video_line, v.name AS video_name
               FROM dots d
              CROSS JOIN temp.v358_videos v ON v.folder IN (d.folder, d.above) AND v.stem = substr(d.name, 1, d.at - 1) AND v.title = d.title
              ORDER BY d.side_line",
            [],
            'V358SideFileLines lone side files',
            static function (array $row) use (&$named, &$failed, $give): bool {
                $side = RowCast::int($row['side_line'] ?? null);
                if ($side !== $named['side']) {
                    $failed = $give($named['side'], self::onlyVideo($named['videos']));
                    if ($failed !== null) {
                        return false;
                    }
                    $named = ['side' => $side, 'length' => 0, 'videos' => []];
                }
                $sideName = RowCast::string($row['side_name'] ?? null);
                $videoName = RowCast::string($row['video_name'] ?? null);
                $dot = strrpos($videoName, '.');
                $stem = $dot === false ? $videoName : substr($videoName, 0, $dot);
                if ($stem === '' || !str_starts_with($sideName, $stem . '.')) {
                    return true;
                }
                $video = RowCast::int($row['video_line'] ?? null);
                $length = strlen($stem);
                if ($length > $named['length']) {
                    $named['length'] = $length;
                    $named['videos'] = [$video => true];
                } elseif ($length === $named['length']) {
                    $named['videos'][$video] = true;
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
        $failed = $give($named['side'], self::onlyVideo($named['videos']));
        if ($failed !== null) {
            return $failed;
        }
        foreach (['DROP TABLE temp.v358_lone', 'DROP TABLE temp.v358_videos'] as $sql) {
            $dropped = $runner->execute($sql, [], 'V358SideFileLines lone side files', $category);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithInt($given);
    }

    /**
     * Lists in two temporary tables the side files no video or episode holds, in a series or a movie,
     * with their folder and the folder above a `Subs` folder, and the live videos of those folders
     * with their names without the extension, keyed on the folder and that name. SQLite keeps both
     * out of PHP's memory, and they go with the step's transaction when it rolls back.
     *
     * @return Result<null>
     */
    private function listLoneSideFiles(SqliteStatementRunner $runner): Result
    {
        $statements = [
            'DROP TABLE IF EXISTS temp.v358_lone',
            'DROP TABLE IF EXISTS temp.v358_videos',
            'CREATE TEMP TABLE v358_lone (side_line INTEGER NOT NULL, title INTEGER NOT NULL, name TEXT NOT NULL, folder TEXT NOT NULL, above TEXT)',
            "INSERT INTO temp.v358_lone (side_line, title, name, folder, above)
             SELECT s.id, s.media_title_id, sf.filename, sf.directory,
                    CASE WHEN lower(substr(sf.directory, -5)) = '/subs' THEN substr(sf.directory, 1, length(sf.directory) - 5) END
               FROM media_items s
               JOIN media_titles t ON t.id = s.media_title_id AND t.kind IN ('series', 'movie')
               JOIN media_files sf ON sf.media_item_id = s.id AND sf.deleted_at IS NULL
              WHERE s.kind = 'companion' AND s.video_item_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM media_entry_items l WHERE l.media_item_id = s.id)",
            'CREATE TEMP TABLE v358_videos (folder TEXT NOT NULL, stem TEXT NOT NULL, title INTEGER NOT NULL, line INTEGER NOT NULL, name TEXT NOT NULL)',
            "INSERT INTO temp.v358_videos (folder, stem, title, line, name)
             SELECT vf.directory, " . self::VIDEO_STEM . ", v.media_title_id, v.id, vf.filename
               FROM media_files vf
               JOIN media_items v ON v.id = vf.media_item_id AND v.kind <> 'companion'
              WHERE vf.deleted_at IS NULL
                AND (vf.file_extension = '' OR lower(vf.file_extension) IN (" . self::MEDIA_EXTENSIONS . "))
                AND vf.directory IN (SELECT folder FROM temp.v358_lone UNION SELECT above FROM temp.v358_lone WHERE above IS NOT NULL)",
            'CREATE INDEX temp.idx_v358_videos_stem ON v358_videos(folder, stem)',
        ];
        foreach ($statements as $sql) {
            $done = $runner->execute($sql, [], 'V358SideFileLines lone side files', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The lone side files are listed.', LogLevel::Debug);
    }

    /**
     * The line of the one video a side file's name begins with, or 0 when no video's name or more
     * than one as long begins it, because then the step cannot tell which video the side file is of.
     *
     * @param array<int, true> $videos the lines of the videos whose names are the longest that begin the side file's
     */
    private static function onlyVideo(array $videos): int
    {
        return count($videos) === 1 ? array_key_first($videos) : 0;
    }
}
