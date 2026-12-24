<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\ProviderYears;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v376 to v377: stores two values the pages worked out at every read, and mends three small records.
 *
 * - `mediainfo_track_figures` holds what the media table reads of all of a file's tracks, see
 *   {@see MediaInfoTrackFigures}, for every file that holds MediaInfo.
 * - `media_title_provider_years` holds the year the metadata providers give each title, see
 *   {@see ProviderYears}, with the triggers that keep it.
 * - The rows that wait on New Subtitles only because Tabularr's own work put them there, which
 *   version 0.2.0-beta listed and nothing lists now, are deleted. {@see MADE_BY_TABULARR} names them,
 *   and a row a person checked or ignored, or that nothing tells apart, stays.
 * - Only the writes to the owed reads of the media managers are counted for the owed work ledger, so a
 *   library scan, which writes rows of other reasons, leaves the stored count of Unplaced Albums as it is.
 * - `media_subtitle_checks.track_number` holds the number a checked subtitle track has in the video of
 *   its check, so the check of a track without a UID is found again once that very video is restored.
 *   It is filled where the check's own row on the page, or the video its key names, still says it, and
 *   stays empty otherwise.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run writes the same values.
 */
final class V377StoredFigures implements MigrationStep
{
    /**
     * The start of a subquery that finds the row `v` a task of Tabularr's gave a file it made from a
     * file of its run, by the `added` event of the run, which names that file in `made_from`. The id
     * that follows names the file, which can have a newer row than `v` at the same path, as after its
     * date was set or a task rewrote it. A file a rename or a move brought into the library names no
     * file, and a script task is a person's own.
     */
    private const string MADE_FROM_A_FILE = "(SELECT 1 FROM media_files f JOIN media_files v ON v.file_path = f.file_path JOIN media_file_events e ON e.new_media_file_id = v.id
                     WHERE e.kind = 'added' AND json_extract(e.details_json, '$.made_from') IS NOT NULL
                       AND NOT EXISTS (SELECT 1 FROM script_tasks s WHERE s.task_key = e.task_key) AND f.id = ";

    /** The id of the video a track row `n` was first listed in, or last changed in, which its key names. */
    private const string VIDEO_OF_KEY = 'CAST(substr(n.subtitle_hash, 7) AS INTEGER)';

    /**
     * The condition of a row `n` of `media_new_subtitles` that waits only because Tabularr's own work
     * put it on the page. It is told apart by what it and the records of its file hold:
     *
     * - A subtitle Extract Subtitles wrote, unless its video or the subtitle itself was replaced
     *   from outside since a person checked it.
     * - A track inside a video a task made, by its source, when it was listed after the video its key
     *   names came, because a track that was a subtitle file before it was embedded keeps the earlier
     *   time of the file. A track of a cut video stays when the title holds a track from outside in a
     *   video a task made, or a subtitle file a run was the first to see, because it can be a later
     *   part of that one. A track of a video a script task made stays too.
     * - A subtitle file a task made from another, by the event of its run, when it was listed as the
     *   file came. One cut from a subtitle that waited keeps that one's earlier time.
     *
     * A row a person checked or ignored always stays. So does a waiting row nothing tells apart: a
     * subtitle file a task wrote that was renamed since, a track a task retimed after a person
     * checked it, and a file a run was the first to see, which arrived from outside.
     */
    private const string MADE_BY_TABULARR = "(n.checked_at IS NULL AND n.ignored_at IS NULL AND n.source_kind IN ('extraction', 'task') AND CASE
            WHEN n.source_kind = 'extraction' THEN n.reason_kind NOT IN ('video_changed', 'subtitle_replaced')
            WHEN n.track_number IS NOT NULL THEN n.reason_kind IN ('new', 'video_cut')
                AND n.listed_at >= (SELECT v.created_at FROM media_files v WHERE v.id = " . self::VIDEO_OF_KEY . ')
                AND NOT EXISTS (SELECT 1 FROM media_file_events e JOIN script_tasks s ON s.task_key = e.task_key WHERE e.new_media_file_id = ' . self::VIDEO_OF_KEY . ")
                AND (n.reason_kind = 'new' OR NOT EXISTS (
                    SELECT 1 FROM media_items own JOIN media_items other ON other.media_title_id = own.media_title_id
                      JOIN media_new_subtitles o ON o.media_item_id = other.id
                     WHERE own.id = n.media_item_id AND CASE WHEN o.track_number IS NULL
                           THEN o.source_kind = 'task' AND NOT EXISTS " . self::MADE_FROM_A_FILE . "o.media_file_id)
                           ELSE o.source_kind NOT IN ('task', 'extraction')
                                AND EXISTS (SELECT 1 FROM media_file_events made WHERE made.new_media_file_id = CAST(substr(o.subtitle_hash, 7) AS INTEGER)) END))
            ELSE n.reason_kind = 'new' AND EXISTS " . self::MADE_FROM_A_FILE . "n.media_file_id
                       AND n.listed_at BETWEEN v.created_at AND datetime(v.created_at, '+10 minutes'))
        END)";

    /**
     * The number of the track of the check `media_subtitle_checks` holds in the video of the check: from
     * the row of the page that names the check, while its file is that video, and else from the check's
     * key, which names a video and the track's number in it, while that video is the one of the check.
     */
    private const string TRACK_OF_CHECK = "COALESCE(
            (SELECT n.track_number FROM media_new_subtitles n JOIN media_files f ON f.id = n.media_file_id
              WHERE n.media_subtitle_check_id = media_subtitle_checks.id AND n.track_number IS NOT NULL
                AND f.edge_hash = media_subtitle_checks.video_edge_hash AND f.file_size = media_subtitle_checks.video_size LIMIT 1),
            (SELECT CAST(substr(subtitle_hash, instr(subtitle_hash, ':order:') + 7) AS INTEGER) FROM media_files f
              WHERE subtitle_hash LIKE 'track:%:order:%' AND f.id = CAST(substr(subtitle_hash, 7) AS INTEGER)
                AND f.edge_hash = media_subtitle_checks.video_edge_hash AND f.file_size = media_subtitle_checks.video_size))";

    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool, only?: non-empty-list<string>}>
     */
    private const array COUNTED = [
        'media_title_provider_years' => ['columns' => null, 'inserts' => true],
        'mediainfo_track_figures' => ['columns' => null, 'inserts' => true],
        'scan_owed_work_items' => ['columns' => ['reason', 'subject_path', 'attempts'], 'inserts' => true, 'changed' => true, 'only' => ['reason', 'media-manager-read']],
    ];

    public function targetVersion(): int
    {
        return 377;
    }

    public function describe(): string
    {
        return 'Storing the figures of each file\'s tracks and the year the metadata providers give each title';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin storing the figures: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ($this->statements($ddl) as $what => $statements) {
            foreach ($statements as $sql) {
                /* sql-identifier: every statement is a literal of this step or of the schema classes it names */
                if ($db->exec($sql) === false) {
                    $error = $db->lastErrorMsg();
                    $db->exec('ROLLBACK');

                    return Result::databaseFailure('Could not ' . $what . ': ' . $error)->withCategory($category);
                }
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the stored figures: ' . $error)->withCategory($category);
        }

        return Result::success('The figures of each file\'s tracks and the years of the metadata providers are stored.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The statements of the step, by what they do. The tables are filled before their writes are counted.
     *
     * @return array<string, list<string>>
     */
    private function statements(SchemaDdlOperations $ddl): array
    {
        $statements = [
            'store the figures of each file\'s tracks' => [MediaInfoTrackFigures::DDL, MediaInfoTrackFigures::writeSql('1 = 1')],
            'store the years of the metadata providers' => [
                ProviderYears::DDL,
                ProviderYears::writeSql('IN (SELECT media_title_id FROM metadataprovider_titles)'),
                ...ProviderYears::triggers(),
            ],
            'delete the subtitles Tabularr\'s own work listed' => [
                'DELETE FROM media_new_subtitles WHERE id IN (SELECT n.id FROM media_new_subtitles n WHERE ' . self::MADE_BY_TABULARR . ')',
            ],
            'count the owed reads of the media managers alone' => [
                ...array_map(static fn(string $event): string => 'DROP TRIGGER IF EXISTS app_table_changes_scan_owed_work_items_' . $event, ['updated', 'deleted', 'inserted']),
                ...TableChangeCounts::statements(self::COUNTED),
            ],
        ];
        if (!$ddl->columnExists('media_subtitle_checks', 'track_number')) {
            $statements['keep the number of each checked track'] = [
                'ALTER TABLE media_subtitle_checks ADD COLUMN track_number INTEGER',
                "UPDATE media_subtitle_checks SET track_number = " . self::TRACK_OF_CHECK . " WHERE subtitle_kind = 'track'",
            ];
        }

        return $statements;
    }
}
