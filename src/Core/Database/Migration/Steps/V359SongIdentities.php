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
use App\Core\Files\CueSheet;
use App\Core\Files\FolderCase;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * v358 to v359: a video or audio file a task added beside its source has a line of versions of its
 * own, and a side file whose name differs from its video's only in letter case names that video in
 * a folder that ignores case, as docs/MEDIA_IDENTITY.md "A line per file" and "A side file has a line
 * of its own" say.
 *
 * The version before registered an audio or video file a task added beside its source, as the audio
 * track Extract Audio writes beside its video, on the source's line, so {@see FileLineageSplit} runs
 * again on every item, with side files apart, and the live file that came first keeps the item's ID,
 * so the source keeps its side files, its checks, and every reference to its line, and each copy gets
 * a line of its own with the same links. The step before named a side file's video only where the
 * letters matched exactly, while a scan compares the names without case in a folder that ignores
 * case, so each side file's line that still names no video, whatever it links, is given the video of
 * its folder whose name starts its own, compared without case where the folder ignores case as
 * {@see FolderCase} asks it, the longest such name, and no video on a tie. A whole album in one file
 * then gets every track its cue sheet lists, as docs/MEDIA_IDENTITY.md "A whole album in one file"
 * says, after the links it has and without deleting one, because a scan of the version before linked
 * such a file to one track at most. One transaction covers it, so a failure changes nothing, and a
 * second run finds nothing to change.
 */
final class V359SongIdentities implements MigrationStep
{
    /**
     * The extensions of a video or audio file, as {@see \App\Core\Files\FileTypeService::primaryMediaExtensions()}
     * named them when the step shipped, the same list {@see FileLineageSplit} reads.
     */
    private const string MEDIA_EXTENSIONS = "'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg', 'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb',
        '3gp', '3g2', 'ogv', 'dv', 'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd',
        'wv', 'ape', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'";

    /**
     * @param (\Closure(string, string): bool)|null $folderIgnoresCase Whether the folder, the first
     *        argument, ignores letter case, read from the file named by the second; a test answers it.
     */
    public function __construct(private readonly ?\Closure $folderIgnoresCase = null) {}

    public function targetVersion(): int
    {
        return 359;
    }

    public function describe(): string
    {
        return 'Giving each file a task added beside its source its own line of versions';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin giving each copy its line: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->applyInTransaction($db, $logger);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the lines of the copies: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $logger->info('Each file a task added beside its source has its own line of versions: ' . (Json::encodeDisplayValue($done->getValue()) ?? ''), $category);

        return Result::success('Each file a task added beside its source has its own line of versions.', LogLevel::Debug)->withCategory($category);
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
        // The trigger would move a check with every subtitle row it names, also onto a line whose
        // video never had the check's bytes, so the split places the checks itself.
        if ($db->exec('DROP TRIGGER IF EXISTS media_new_subtitles_follow_file') === false) {
            return Result::databaseFailure('Could not set the trigger of the new subtitles aside: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $split = (new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: true, scope: FileLineageSplit::SCOPE_ALL, firstFileKeepsItem: true))
            ->run(DbClock::now());
        if ($split->isFailure()) {
            return Result::databaseFailure('Could not give each copy its own line: ' . $split->getMessage())->withCategory($category);
        }
        if ($db->exec(CurrentSchema::currentNewSubtitlesFollowFileTrigger()) === false) {
            return Result::databaseFailure('Could not restore the trigger of the new subtitles: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $given = $this->giveSideFilesTheirVideosAsAScanNamesThem($runner);
        if ($given->isFailure()) {
            return $given;
        }
        $cued = $this->linkWholeAlbumFiles($runner, DbClock::now());
        if ($cued->isFailure()) {
            return $cued;
        }

        return Result::successWithArray([
            ...$split->getValue(),
            'side_files_given_their_video' => $given->getValue(),
            'whole_album_files_given_their_tracks' => $cued->getValue(),
        ]);
    }

    /**
     * Names the video of each side file's line that names none, whatever it links, when a live video
     * file of the same series or movie title, in the same folder or the folder above a `Subs` folder,
     * has a name that, without its extension, starts the side file's name before a dot, compared
     * without case where the side file's folder ignores case, the longest such name winning and no
     * video on a tie, as a scan names a side file's video. The step before compared the letters
     * exactly and named no video for a side file its split had put on a line of its own that holds
     * its episodes, as a subtitle whose name differs from its video's only in case. The trigger the
     * update fires gives the side file's line the video's links, part, and extra, keeps the links it
     * drops in the link history, and moves its new subtitles and their checks to the video's line.
     *
     * @return Result<int> The lines of side files given their video.
     */
    private function giveSideFilesTheirVideosAsAScanNamesThem(SqliteStatementRunner $runner): Result
    {
        $category = LogCategory::forClass(self::class);
        // The read streams its rows and keeps only each side file's longest name, so its memory is a
        // few numbers for each side file that names no video, and nothing is written until the read has ended.
        /** @var array<int, array{length: int, videos: array<int, true>}> $best */
        $best = [];
        /** @var array<string, bool> $ignores */
        $ignores = [];
        $pairs = $runner->fetchUntil(
            "SELECT /* bulk-read-allow: the side files that name no video, each with the videos of its folder */
                    s.id AS side_line, sf.filename AS side_name, sf.directory AS side_folder, v.id AS video_line, vf.filename AS video_name, vf.file_extension AS video_extension
               FROM media_items s
               JOIN media_titles t ON t.id = s.media_title_id AND t.kind IN ('series', 'movie')
               JOIN media_files sf ON sf.media_item_id = s.id AND sf.deleted_at IS NULL
               JOIN media_files vf ON vf.directory IN (sf.directory, CASE WHEN lower(substr(sf.directory, -5)) = '/subs' THEN substr(sf.directory, 1, length(sf.directory) - 5) END)
                AND vf.deleted_at IS NULL AND vf.id <> sf.id
                AND (vf.file_extension = '' OR lower(vf.file_extension) IN (" . self::MEDIA_EXTENSIONS . "))
                AND length(vf.filename) - length(vf.file_extension) < length(sf.filename)
               JOIN media_items v ON v.id = vf.media_item_id AND v.media_title_id = s.media_title_id AND v.kind <> 'companion'
              WHERE s.kind = 'companion' AND s.video_item_id IS NULL",
            [],
            'V359SongIdentities side files that name no video',
            function (array $row) use (&$best, &$ignores): bool {
                $sideName = RowCast::string($row['side_name'] ?? null);
                $videoName = RowCast::string($row['video_name'] ?? null);
                $extension = RowCast::string($row['video_extension'] ?? null);
                $stem = $extension === '' ? $videoName : substr($videoName, 0, -strlen($extension) - 1);
                $folder = RowCast::string($row['side_folder'] ?? null);
                $ignores[$folder] ??= $this->ignoresCase($folder, $sideName);
                if ($stem === '' || !str_starts_with(FolderCase::key($sideName, $ignores[$folder]), FolderCase::key($stem, $ignores[$folder]) . '.')) {
                    return true;
                }
                $side = RowCast::int($row['side_line'] ?? null);
                $video = RowCast::int($row['video_line'] ?? null);
                $length = strlen($stem);
                if (!isset($best[$side]) || $length > $best[$side]['length']) {
                    $best[$side] = ['length' => $length, 'videos' => [$video => true]];
                } elseif ($length === $best[$side]['length']) {
                    $best[$side]['videos'][$video] = true;
                }

                return true;
            },
            $category,
        );
        if ($pairs->isFailure()) {
            return $pairs;
        }
        $given = 0;
        foreach ($best as $side => $named) {
            if (count($named['videos']) !== 1) {
                continue;
            }
            $pointed = $runner->execute(
                'UPDATE media_items SET video_item_id = :video WHERE id = :side AND video_item_id IS NULL',
                [':video' => [array_key_first($named['videos']), SQLITE3_INTEGER], ':side' => [$side, SQLITE3_INTEGER]],
                'V359SongIdentities side file given its video',
                $category,
            );
            if ($pointed->isFailure()) {
                return $pointed;
            }
            $given += $pointed->getValue();
        }

        return Result::successWithInt($given);
    }

    /**
     * Links each whole-album file of an album to the tracks of its cue sheet, as
     * {@see \App\Library\Identity\MusicTagIdentityRefiner} does in a scan: a sheet beside the file in
     * its folder that lists two tracks or more for it, by its name, its name with another extension,
     * or the sheet's own name, compared without case where the folder ignores case. A sheet that
     * cannot be read, a file two sheets describe, and a sheet that lists a track twice link nothing.
     * A file keeps every link it holds, so only a file that links nothing or the sheet's first tracks
     * is given the rest.
     *
     * @return Result<int> The files given their tracks.
     */
    private function linkWholeAlbumFiles(SqliteStatementRunner $runner, string $now): Result
    {
        $category = LogCategory::forClass(self::class);
        /** @var array<int, array{sheets: list<array{path: string, name: string, line: int}>, audio: array<string, list<array{id: int, name: string, line: int}>>}> $albums */
        $albums = [];
        $read = $runner->fetchUntil(
            "SELECT /* bulk-read-allow: the files of the albums that hold a cue sheet, a few in a library */
                    i.media_title_id AS title_id, f.id AS file_id, f.file_path AS path, f.filename AS name, f.file_extension AS extension, f.media_item_id AS line_id
               FROM media_files f
               JOIN media_items i ON i.id = f.media_item_id
              WHERE f.deleted_at IS NULL AND (lower(f.file_extension) = 'cue' OR (i.kind = 'media' AND lower(f.file_extension) IN (" . self::MEDIA_EXTENSIONS . ")))
                AND i.media_title_id IN (SELECT ci.media_title_id FROM media_files c JOIN media_items ci ON ci.id = c.media_item_id
                                          JOIN media_titles t ON t.id = ci.media_title_id AND t.kind = 'album'
                                         WHERE c.deleted_at IS NULL AND lower(c.file_extension) = 'cue')
              ORDER BY i.media_title_id, f.id",
            [],
            'V359SongIdentities album files',
            static function (array $row) use (&$albums): bool {
                $title = RowCast::int($row['title_id'] ?? null);
                $path = PathNormalizer::normalize(RowCast::string($row['path'] ?? null));
                $file = ['id' => RowCast::int($row['file_id'] ?? null), 'name' => RowCast::string($row['name'] ?? null), 'line' => RowCast::int($row['line_id'] ?? null)];
                $albums[$title] ??= ['sheets' => [], 'audio' => []];
                if (strtolower(RowCast::string($row['extension'] ?? null)) === 'cue') {
                    $albums[$title]['sheets'][] = ['path' => $path, 'name' => $file['name'], 'line' => $file['line']];
                } else {
                    $albums[$title]['audio'][dirname($path)][] = $file;
                }

                return true;
            },
            $category,
        );
        if ($read->isFailure()) {
            return $read;
        }
        $linked = 0;
        foreach ($albums as $title => $album) {
            $plans = [];
            $contested = [];
            foreach ($album['sheets'] as $sheetFile) {
                $folder = dirname($sheetFile['path']);
                if (!isset($album['audio'][$folder])) {
                    continue;
                }
                $sheet = CueSheet::read($sheetFile['path']);
                if ($sheet->isFailure()) {
                    continue;
                }
                $ignoresCase = $this->ignoresCase($folder, $sheetFile['name']);
                $key = static fn(string $name): string => FolderCase::key($name, $ignoresCase);
                $described = [];
                foreach ($album['audio'][$folder] as $file) {
                    $tracks = $sheet->getValue()->fileFor($file['name'], $sheetFile['name'], $key);
                    $numbers = array_column($tracks ?? [], 'number');
                    if ($tracks === null || count($tracks) < 2 || count($numbers) !== count(array_unique($numbers))) {
                        continue;
                    }
                    if (isset($plans[$file['id']])) {
                        $contested[$file['id']] = true;
                    }
                    $described[$file['id']] = ['line' => $file['line'], 'tracks' => $tracks, 'disc' => $sheet->getValue()->disc, 'sheet_line' => $sheetFile['line']];
                }
                foreach ($described as $fileId => $plan) {
                    $plans[$fileId] = $plan + ['alone' => count($described) === 1];
                }
            }
            foreach (array_diff_key($plans, $contested) as $plan) {
                $done = $this->linkToTracks($runner, $title, $plan, $now);
                if ($done->isFailure()) {
                    return $done;
                }
                $linked += $done->getValue();
            }
        }

        return Result::successWithInt($linked);
    }

    /**
     * Links one whole-album file's line to its tracks, made where the album has none, names them, and
     * names the file in its sheet's line where the sheet describes it alone.
     *
     * @param array{line: int, tracks: list<array{number: int, title: ?string}>, disc: int, sheet_line: int, alone: bool} $plan
     * @return Result<int> 1 where the file's links changed, else 0.
     */
    private function linkToTracks(SqliteStatementRunner $runner, int $title, array $plan, string $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $volume = $runner->execute(
            'INSERT OR IGNORE INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (:title, :disc, :now, :now)',
            [':title' => [$title, SQLITE3_INTEGER], ':disc' => [$plan['disc'], SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'V359SongIdentities disc',
            $category,
        );
        if ($volume->isFailure()) {
            return $volume;
        }
        $entries = [];
        foreach ($plan['tracks'] as $track) {
            $bindings = [':title' => [$title, SQLITE3_INTEGER], ':disc' => [$plan['disc'], SQLITE3_INTEGER], ':number' => [$track['number'], SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]];
            $made = $runner->execute(
                'INSERT OR IGNORE INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
                 SELECT v.id, :title, :number, :now, :now FROM media_volumes v WHERE v.media_title_id = :title AND v.number = :disc',
                $bindings,
                'V359SongIdentities track',
                $category,
            );
            $entry = $made->isFailure() ? $made : $runner->fetchScalarInt(
                'SELECT COALESCE((SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id
                                   WHERE v.media_title_id = :title AND v.number = :disc AND e.number = :number), 0)',
                [':title' => $bindings[':title'], ':disc' => $bindings[':disc'], ':number' => $bindings[':number']],
                'V359SongIdentities track to link',
                $category,
            );
            if ($entry->isFailure() || $entry->getValue() < 1) {
                return Result::databaseFailure('Could not find a track of a cue sheet: ' . $entry->getMessage())->withCategory($category);
            }
            $entries[] = $entry->getValue();
            if ($track['title'] !== null) {
                $named = $runner->execute(
                    'UPDATE media_entries SET name = :name, updated_at = :now WHERE id = :entry AND name IS NULL',
                    [':name' => [$track['title'], SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':entry' => [$entry->getValue(), SQLITE3_INTEGER]],
                    'V359SongIdentities track name',
                    $category,
                );
                if ($named->isFailure()) {
                    return $named;
                }
            }
        }
        $current = $runner->fetchColumnList(
            'SELECT media_entry_id FROM media_entry_items WHERE media_item_id = :line ORDER BY position',
            [':line' => [$plan['line'], SQLITE3_INTEGER]],
            'V359SongIdentities links',
            $category,
        );
        if ($current->isFailure()) {
            return $current;
        }
        // A file linked to the first tracks of its sheet, as a scan links a whole-album file whose tags
        // name its first track, takes the rest. A file linked otherwise keeps its links, which the next
        // scan that reads it decides by its sheet, because the update deletes no link.
        $held = array_map(RowCast::int(...), $current->getValue());
        $changed = $held !== $entries && array_slice($entries, 0, count($held)) === $held;
        foreach ($changed ? array_slice($entries, count($held), null, true) : [] as $index => $entry) {
            $done = $runner->execute(
                'INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (:entry, :line, :title, :position, :now)',
                [
                    ':entry' => [$entry, SQLITE3_INTEGER], ':line' => [$plan['line'], SQLITE3_INTEGER], ':title' => [$title, SQLITE3_INTEGER],
                    ':position' => [$index + 1, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT],
                ],
                'V359SongIdentities link',
                $category,
            );
            if ($done->isFailure()) {
                return $done;
            }
        }
        if ($plan['alone']) {
            $named = $runner->execute(
                "UPDATE media_items SET video_item_id = :video, updated_at = :now WHERE id = :sheet AND kind = 'companion' AND video_item_id IS NOT :video",
                [':video' => [$plan['line'], SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ':sheet' => [$plan['sheet_line'], SQLITE3_INTEGER]],
                'V359SongIdentities sheet',
                $category,
            );
            if ($named->isFailure()) {
                return $named;
            }
        }

        return Result::successWithInt($changed ? 1 : 0);
    }

    /** Whether the folder `$folder` ignores letter case, as the scan asks it of the side file `$name` there. */
    private function ignoresCase(string $folder, string $name): bool
    {
        return $this->folderIgnoresCase !== null ? ($this->folderIgnoresCase)($folder, $name) : FolderCase::ignoresCase($folder, [$name]);
    }
}
