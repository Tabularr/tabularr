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
use App\Core\Files\FolderCase;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v358 to v359: a video or audio file a task added beside its source has a line of versions of its
 * own, and a side file whose name differs from its video's only in letter case names that video in
 * a folder that ignores case, as docs/MEDIA_IDENTITY.md "A line per file" and "A side file has a line
 * of its own" say.
 *
 * The version before registered a converted copy a task kept beside its original on the original's
 * line, so {@see FileLineageSplit} runs again on every item, with side files apart, and the live file
 * that came first keeps the item's ID, so the source keeps its side files, its checks, and every
 * reference to its line, and each copy gets a line of its own with the same links. The step before
 * gave a lone side file the video whose name starts its own in exact letters only, while a scan
 * compares the names without case in a folder that ignores case, so each side file's line that still
 * names no video and links nothing is given the video of its folder whose name starts its own without
 * case, where the folder ignores case as {@see FolderCase} asks it, the longest such name, and no
 * video on a tie. One transaction covers it, so a failure changes nothing, and a second run finds
 * nothing to change.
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
        return 'Giving each copy a task kept its own line of versions';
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
        $logger->info('Each copy a task kept has its own line of versions: ' . (Json::encodeDisplayValue($done->getValue()) ?? ''), $category);

        return Result::success('Each copy a task kept has its own line of versions.', LogLevel::Debug)->withCategory($category);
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
        $given = $this->giveLoneSideFilesTheirVideosWithoutCase($runner);
        if ($given->isFailure()) {
            return $given;
        }

        return Result::successWithArray([...$split->getValue(), 'lone_side_files_given_their_video_without_case' => $given->getValue()]);
    }

    /**
     * Names the video of each side file's line that names none and links no episode, when a live
     * video file of the same series or movie title, in the same folder or the folder above a `Subs`
     * folder, has a name that, without its extension, starts the side file's name before a dot in any
     * letter case, and the side file's folder ignores case, the longest such name winning and no video
     * on a tie, as a scan names a side file's video there. The trigger the update fires gives the side
     * file's line the video's links, part, and extra, and moves its new subtitles and their checks to
     * the video's line.
     *
     * @return Result<int> The lines of side files given their video.
     */
    private function giveLoneSideFilesTheirVideosWithoutCase(SqliteStatementRunner $runner): Result
    {
        $category = LogCategory::forClass(self::class);
        // The read streams its rows and keeps only each side file's longest name, so its memory is a
        // few numbers for each lone side file, and nothing is written until the read has ended.
        /** @var array<int, array{length: int, videos: array<int, true>}> $best */
        $best = [];
        /** @var array<string, bool> $ignores */
        $ignores = [];
        $pairs = $runner->fetchUntil(
            "SELECT /* bulk-read-allow: the side files no video or episode holds, each with the videos of its folder */
                    s.id AS side_line, sf.filename AS side_name, sf.directory AS side_folder, v.id AS video_line, vf.filename AS video_name, vf.file_extension AS video_extension
               FROM media_items s
               JOIN media_titles t ON t.id = s.media_title_id AND t.kind IN ('series', 'movie')
               JOIN media_files sf ON sf.media_item_id = s.id AND sf.deleted_at IS NULL
               JOIN media_files vf ON vf.directory IN (sf.directory, CASE WHEN lower(substr(sf.directory, -5)) = '/subs' THEN substr(sf.directory, 1, length(sf.directory) - 5) END)
                AND vf.deleted_at IS NULL AND vf.id <> sf.id
                AND (vf.file_extension = '' OR lower(vf.file_extension) IN (" . self::MEDIA_EXTENSIONS . "))
                AND length(vf.filename) - length(vf.file_extension) < length(sf.filename)
               JOIN media_items v ON v.id = vf.media_item_id AND v.media_title_id = s.media_title_id AND v.kind <> 'companion'
              WHERE s.kind = 'companion' AND s.video_item_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM media_entry_items l WHERE l.media_item_id = s.id)",
            [],
            'V359SongIdentities lone side files',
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
                'V359SongIdentities lone side file',
                $category,
            );
            if ($pointed->isFailure()) {
                return $pointed;
            }
            $given += $pointed->getValue();
        }

        return Result::successWithInt($given);
    }

    /** Whether the folder `$folder` ignores letter case, as the scan asks it of the side file `$name` there. */
    private function ignoresCase(string $folder, string $name): bool
    {
        return $this->folderIgnoresCase !== null ? ($this->folderIgnoresCase)($folder, $name) : FolderCase::ignoresCase($folder, [$name]);
    }
}
