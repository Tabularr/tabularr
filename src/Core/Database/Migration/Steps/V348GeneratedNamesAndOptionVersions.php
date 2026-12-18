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
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;

/**
 * v347 to v348: a name Tabularr made from a task's label is stored as what made it and the text
 * around the label, so a renamed task gives its new label to every such name without a step, and
 * every saved set of task options records the version of the options it was written in, so a
 * changed default reaches the saved ones without a step.
 *
 * `task_presets`, `schedules`, and `triggers` gain `name_kind`, `name_prefix`, and `name_suffix`.
 * The step marks the names that are still the app's: a preset named `Default - <label>`,
 * `Schedule - <label> - <stamp>`, or `Preset - <label> - <stamp>`, a seeded system schedule named
 * after its task, and a trigger named `<source>: <label>`, numbered from 2, where `<label>` is the
 * task's label at this version or one it had at a released version or before an earlier rename
 * step, and `<source>` a name the trigger wizard gives the trigger's source. Every other name is one a person gave, keeps no kind, and is never changed.
 * {@see \App\Tasks\Naming\GeneratedNameSync} writes the drawn names from then on.
 *
 * `task_presets`, `schedules`, `triggers`, `jobs`, and `job_preset_snapshots` gain
 * `options_version`, 0 for every row here, which is the options as this version reads them.
 * {@see \App\Tasks\Execution\SavedTaskOptions} reads a row through the defaults that changed after
 * its version.
 *
 * The labels and source names are copied from this version, because a step's behavior never
 * changes after it ships. One transaction covers the step, and a second run finds the columns and
 * marks the same names again.
 */
final class V348GeneratedNamesAndOptionVersions implements MigrationStep
{
    /** Every task's label at this version, by key. */
    public const array LABELS = [
        '007417ad' => 'Rename Subtitle Files',
        '02abd637' => 'Update Library Statistics',
        '035ebe58' => 'Get Latest from Plex',
        '03f0ea67' => 'Fix IsStreamable',
        '05b7ea32' => 'Re-read Release Facts',
        '0714303e' => 'Repair Files Missing Audio or Video',
        '07c478db' => 'Record Trash Drives',
        '09d9afa7' => 'Export Table View as CSV',
        '0a44d5f0' => 'Get Latest from Media Managers',
        '0add3a7e' => 'Fix Audio Sync Delay',
        '0c099b81' => 'Check Video Integrity',
        '0dd0c39e' => 'Split Multi-Episode Files',
        '0efa4f47' => 'Check Video Truncation',
        '0f412423' => 'Re-read Absolute Numbers',
        '15411cb5' => 'Sync Title Tags',
        '15b5854f' => 'Find Untracked Episode Files',
        '1708a5da' => 'Write .plexmatch Files',
        '17fdcb5c' => 'Get Latest from All Emby Libraries',
        '180674e4' => 'Shorten Long Paths for Windows',
        '180b9ff0' => 'Extract Audio',
        '1a61c5be' => 'Check Actual Subtitle Language',
        '1bc47f76' => 'Mark Commentary Tracks',
        '1cd7fc9a' => 'Move Episodes into Season Folders',
        '1d5e6e3f' => 'Set Audio Languages in Media Manager',
        '1ef99d2f' => 'Record File Checksums',
        '20c92dd9' => 'Lock Titles and Summaries in Media Servers',
        '229f8faa' => 'Rebuild Frame Count Metadata',
        '22da6dcb' => 'Embed Subtitles',
        '24498c2a' => 'Copy Files',
        '247a092a' => 'Remove Words from Track Titles',
        '2522e26c' => 'Get Latest from TMDB',
        '2546dd68' => 'Rebuild Episode Matches',
        '278169b7' => 'Write ReplayGain Tags',
        '2b024fe0' => 'Fix Embedded Subtitles',
        '2e9d5a3e' => 'Find Video Start Offsets',
        '3294319a' => 'Name Tracks from MediaInfo',
        '344efb6d' => 'Read Detailed MediaInfo',
        '34c8eda0' => 'Install External Tools',
        '364c2758' => 'Edit Subtitle Files',
        '397a792f' => 'Restore File Version',
        '3b3ffe32' => 'Rename Files to Episode Order',
        '3bb18fdb' => 'Remove Audio in Other Languages',
        '3c52d11c' => 'Find Abnormal Episode Size',
        '3dd385ff' => 'Re-read MediaInfo',
        '3fbf06e9' => 'Find Audio Start Offsets',
        '3fc27da9' => 'Add Titles Back to Media Manager',
        '44b898bb' => 'Fix AAC 5.1 Channel Layout',
        '4517b819' => 'Show Custom Format Score',
        '46b98506' => 'Deep Scan & Update',
        '47b73511' => 'Cover Burned-in Subtitles',
        '484d8c6c' => 'Accept Staged Output',
        '48523bc2' => 'Remux',
        '49e33208' => 'Set File Titles from Media Titles',
        '49f1f2b8' => 'Remove ASS Tags from SRT Files',
        '4ae5171c' => 'Find Mixed Video Quality',
        '4b48ea81' => 'Clean Subtitle Files',
        '4c0462e8' => 'Convert to MKV',
        '4f522198' => 'Convert Embedded VTT to SRT',
        '506e6fc9' => 'Get Latest from All Jellyfin Libraries',
        '5184af5c' => 'Add Release Group Tags',
        '54415b89' => 'Record Trash Moves',
        '54e25720' => 'Compress Update Backups',
        '55d2172f' => 'Read Audio for Subtitle Checks',
        '56b77da5' => 'Restore Watch History',
        '56e572fc' => 'Convert Dolby Vision Profile 7 to 8.1',
        '57ce6efd' => 'Remove Audio Tracks',
        '5819ec84' => 'Join Video Parts',
        '5ae46524' => 'Convert Embedded ASS to SRT',
        '5b39c7e4' => 'Find Mixed Resolution',
        '5cf91dee' => 'Remove Subtitles in Other Languages',
        '5e7bdd12' => 'Delete Provider Details',
        '5eb1adbc' => 'Fix ASS Black Screen',
        '61183c70' => 'Move Files',
        '67054a09' => 'Embed Cover Art in Music Files',
        '67c2f357' => 'Check for Updates',
        '6e993606' => 'Fetch Other Orders',
        '6f3d725e' => 'Restore Watch History After Renames',
        '70f261a3' => 'Import Files',
        '7338df0c' => 'Remove .plexmatch Files',
        '73a56416' => 'Get Latest from Jellyfin',
        '748b6b6d' => 'Prune History and Logs',
        '7587aec0' => 'Write NFO Files',
        '79c42c09' => 'Rename Title Folders to Match Media Manager',
        '79e7bc1a' => 'Set Episode Order in Media Servers',
        '7a631241' => 'Restore Backup Copy',
        '7c1de84a' => 'Get Latest from NFO Files',
        '7d7227cb' => 'Find Mixed Release Groups',
        '82ba9f5d' => 'Measure Folder Sizes',
        '82dce7a0' => 'Clean Up After Media Manager Upgrades',
        '86b07fbf' => 'Ask the Subtitle Manager',
        '8721b91f' => 'Repair Duration Mismatch',
        '874df7b5' => 'Check Files Against Checksums',
        '8b800b18' => 'Remove Dolby Vision Layer',
        '8dd9d4f9' => 'Upload Subtitles',
        '8e1ef84d' => 'Finish Restores',
        '8edff3d9' => 'Back Up Database',
        '8ee24614' => 'Remove Subtitle Tracks',
        '8f33f57a' => 'Get Recent Changes from Managers and Servers',
        '92a9f0b3' => 'Get Latest from TVDB',
        'a0c5135a' => 'Add AC3 Track from DTS or TrueHD',
        'a3596770' => 'Read Missing MediaInfo',
        'a37d48ec' => 'Rebuild File Added Dates',
        'a41edb3f' => 'Install Update',
        'a5f0a296' => 'Optimize Databases',
        'a5f62764' => 'Convert Subtitle Files',
        'a7825133' => 'Export Support Database',
        'a7e6fd3d' => 'Empty Trash',
        'a858a242' => 'Save Posters',
        'aa11a5b7' => 'Clean Up Tabularr Data',
        'aaaae92c' => 'Rebuild Track Size Metadata',
        'aaae34bd' => 'Finish Media Server Reads',
        'ae01d58d' => 'Add Streaming Service Tags',
        'afd4e3e8' => 'Matcher Calibration',
        'b03d51b3' => 'Delete Title',
        'b055f6c7' => 'Find Duplicate Episode Files',
        'b299c95a' => 'Get Latest from Emby',
        'b3fc5052' => 'Retime Embedded Subtitles',
        'b4631100' => 'Purge Scanned Data',
        'b54ea11e' => 'Find Duplicate Movie Files',
        'b5c1ca5e' => 'Rename Temporary Episode Titles',
        'b7aeb8e3' => 'Find Abnormal Episode Duration',
        'b985d9d8' => 'Upload Files',
        'bb3ab062' => 'Library Scan',
        'bb911f39' => 'Write Artwork Files',
        'bc2eaf70' => 'Look for New Orders',
        'bc92b037' => 'Trim Embedded Subtitles to Video Duration',
        'c15d4521' => 'Find Upgradable Format Score',
        'c1ea4d0a' => 'Clear Connection Data',
        'c3c0d7e8' => 'Find Mixed Streaming Platforms',
        'c4b90b07' => 'Remove Image Tracks',
        'c68ca265' => 'Remove Release Leftover Files',
        'c89a360c' => 'Edit Tracks',
        'cb0081ea' => 'Move to Trash',
        'cc2632c1' => 'Remove Empty Title Folders',
        'cdcdeb71' => 'Find Renamed Title Folders',
        'ced1521b' => 'Find Tracks Longer Than Video',
        'cf3a9da4' => 'Set Languages of Undetermined Audio Tracks',
        'cff71ed8' => 'Rename Files in Media Manager',
        'd1f1d7e4' => 'Export Support Logs',
        'd306d14d' => 'Clean Embedded Subtitles',
        'd40f1014' => 'Replace Special Characters in Filenames',
        'd6082dac' => 'Mark New Subtitles as Checked',
        'dc7f9e6d' => 'Rename Title Folders from Template',
        'dca621c0' => 'Fix Subtitle Files',
        'dd26fdf5' => 'Get Recent Changes from Metadata Providers',
        'de89cee9' => 'Set Languages of Undetermined Subtitle Tracks',
        'df67aee3' => 'Scan & Update',
        'df956d14' => 'Extract Subtitles',
        'e14e526a' => 'Add Blank Forced Subtitle Tracks',
        'e2c0a608' => 'Get Latest from All Plex Libraries',
        'e40c0c9c' => 'Convert to MP4',
        'e4fe9391' => 'Retime Subtitle Files',
        'e6079b05' => 'Find Mixed Audio Language',
        'e6bac94b' => 'Rebuild Music Credits',
        'ea79ef4f' => 'Read New Subtitles',
        'ea85805a' => 'Rebuild Title Metadata',
        'eaed39c0' => 'Save Watch History',
        'eb7dd9e5' => 'Ask Connections to Rescan',
        'edf12298' => 'Rename from Template',
        'ee3206ea' => 'Rename Files',
        'ee4009d0' => 'Add Stereo AAC Track',
        'ee46c31f' => 'Find Unrecorded Trash Files',
        'ee821e77' => 'Find Low Bitrate for Resolution',
        'f1a3180f' => 'Export Library List',
        'f3dfaf96' => 'Extract Video',
        'f40cb90c' => 'List Library File History',
        'f57a4307' => 'Remove ASS Tags from Embedded SRT',
        'f716a4f8' => 'Unlock Titles and Summaries in Media Servers',
        'f728f9a2' => 'Change Media Location',
        'f75a07c5' => 'Find Interlaced Videos',
        'f85b4440' => 'Check Keyframe Gaps',
        'f87fd7d4' => 'Check Browser Stream Skips',
        'f9075c79' => 'Set Languages of Undetermined Subtitle Files',
        'fa5b0d84' => 'Rename from MediaInfo',
        'fb40e011' => 'Find Abnormal Episode Bitrate',
    ];

    /**
     * The labels each task had before this version that a released version or an earlier rename
     * step named it by, by key, so a name Tabularr made under an earlier label is marked too and
     * takes the label the task has now.
     */
    public const array EARLIER_LABELS = [
        '007417ad' => ['Rename Subtitles'],
        '0714303e' => ['Repair Unreadable Containers'],
        '07c478db' => ['Find Trash Folders', 'Record Trash Volumes'],
        '09d9afa7' => ['Export as CSV', 'Export Table as CSV'],
        '0dd0c39e' => ['Split Multi-Episode File'],
        '17fdcb5c' => ['Sync Emby Metadata'],
        '180674e4' => ['Shorten Long Filenames', 'Shorten Filenames'],
        '1d5e6e3f' => ['Update Media Manager File Languages'],
        '20c92dd9' => ['Lock Titles and Summaries in Plex', 'Lock Metadata in Plex', 'Lock Episode Titles and Summaries in Plex'],
        '247a092a' => ['Clean Track Titles'],
        '397a792f' => ['Restore File'],
        '3b3ffe32' => ['Rename to Episode Order'],
        '3bb18fdb' => ['Remove Non-English Audio'],
        '3fc27da9' => ['Add to Media Manager'],
        '44b898bb' => ['Fix Incompatible AAC'],
        '4f522198' => ['Convert VTT to SRT'],
        '506e6fc9' => ['Sync Jellyfin Metadata'],
        '5184af5c' => ['Add Locking Tags'],
        '5ae46524' => ['Convert ASS to SRT'],
        '5cf91dee' => ['Remove Non-English Subtitles'],
        '5eb1adbc' => ['Fix ASS Subtitle Playback'],
        '6f3d725e' => ['Put Watch History Back'],
        '748b6b6d' => ['System Maintenance'],
        '79c42c09' => ['Sync Title Folder Name'],
        '79e7bc1a' => ['Set Episode Order in Plex', 'Set Episode Order'],
        '82ba9f5d' => ['Measure Directory Sizes'],
        '82dce7a0' => ['Clean Up After Upgrades', 'Upgrade Replacement Cleanup'],
        '8e1ef84d' => ['Restore Completion'],
        '8f33f57a' => ['Sync Recent Changes'],
        '92a9f0b3' => ['Get Latest from TheTVDB'],
        'a3596770' => ['Sync MediaInfo'],
        'a5f62764' => ['Convert Subtitles'],
        'a7825133' => ['Create Support Export'],
        'aa11a5b7' => ['File Cleanup'],
        'aaae34bd' => ['Media Server Follow-Up Reads'],
        'b3fc5052' => ['Sync Embedded Subtitles'],
        'b5c1ca5e' => ['Rename Temporary Episode Names'],
        'bb911f39' => ['Export Artwork'],
        'bc92b037' => ['Trim Subtitles to Video Duration'],
        'cdcdeb71' => ['Title Folder Report'],
        'd40f1014' => ['Strip Special Characters'],
        'dd26fdf5' => ['Refresh Metadata Providers'],
        'e2c0a608' => ['Sync Plex Metadata'],
        'e4fe9391' => ['Sync Subtitle Files'],
        'ea85805a' => ['Rebuild Canonical Metadata'],
        'f40cb90c' => ['List Library Files'],
        'f716a4f8' => ['Unlock Titles and Summaries in Plex', 'Unlock Metadata in Plex', 'Unlock Episode Titles and Summaries in Plex'],
    ];

    /** The names the trigger wizard gave each source at this version, by source. */
    public const array SOURCE_LABELS = [
        'bazarr' => ['Bazarr'],
        'lidarr' => ['Lidarr'],
        'radarr' => ['Radarr'],
        'script' => ['Custom Webhook', 'Custom Command'],
        'sonarr' => ['Sonarr'],
    ];

    /** The start of the system key of a connection's tag sync schedule, which is named after the connection. */
    private const string TAG_SYNC_KEY_PREFIX = 'title-tag-sync:';

    /** The time a preset name ends with, as `gmdate('Ymd-His')` writes it. */
    private const string STAMP = '\d{8}-\d{6}';

    /** The columns of a generated name, which every table that holds one gains. */
    private const array NAME_COLUMNS = [
        'name_kind'   => 'TEXT',
        'name_prefix' => "TEXT NOT NULL DEFAULT ''",
        'name_suffix' => "TEXT NOT NULL DEFAULT ''",
    ];

    /** The tables that hold a generated name, with their name column. */
    private const array NAME_TABLES = ['task_presets' => 'preset_name', 'schedules' => 'schedule_name', 'triggers' => 'name'];

    /** The tables that store a task's options. */
    private const array OPTION_TABLES = ['task_presets', 'schedules', 'triggers', 'jobs', 'job_preset_snapshots'];

    public function targetVersion(): int
    {
        return 348;
    }

    public function describe(): string
    {
        return 'Marking the names Tabularr made from a task\'s name, and the version of each saved set of task options';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (array_keys(self::NAME_TABLES) as $table) {
            if (!$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            foreach (self::NAME_COLUMNS as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        foreach (self::OPTION_TABLES as $table) {
            if ($ddl->columnExists($table, 'task_key')) {
                $ddl->addColumnIfMissing($table, 'options_version', 'INTEGER NOT NULL DEFAULT 0');
            }
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $marked = 0;
        $failure = null;
        foreach (self::NAME_TABLES as $table => $nameColumn) {
            if (!$ddl->columnExists($table, 'name_kind')) {
                continue;
            }
            $done = self::markTable($runner, $table, $nameColumn, $category);
            if (is_string($done)) {
                $failure = $done;
                break;
            }
            $marked += $done;
        }
        if ($failure !== null) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure($failure)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success($marked . ' names Tabularr made from a task\'s name follow the task.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The generated name a row's name is, as `[kind, prefix, suffix]`, or null when a person gave it.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function generated(string $table, array $row): ?array
    {
        $key = RowCast::string($row['task_key'] ?? null);
        $label = self::LABELS[$key] ?? '';
        if ($label === '') {
            return null;
        }
        foreach ([$label, ...self::EARLIER_LABELS[$key] ?? []] as $named) {
            $quoted = preg_quote($named, '/');
            $generated = match ($table) {
                'task_presets' => self::presetName(RowCast::string($row['preset_name'] ?? null), $named, $quoted),
                'schedules'    => RowCast::string($row['kind'] ?? null) === 'system'
                    && !str_starts_with(RowCast::string($row['system_key'] ?? null), self::TAG_SYNC_KEY_PREFIX)
                    && RowCast::string($row['schedule_name'] ?? null) === $named ? ['task', '', ''] : null,
                'triggers'     => self::triggerName(RowCast::string($row['name'] ?? null), RowCast::string($row['source'] ?? null), $quoted),
                default        => null,
            };
            if ($generated !== null) {
                return $generated;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    private static function presetName(string $name, string $label, string $quoted): ?array
    {
        if ($name === 'Default - ' . $label) {
            return ['default', 'Default - ', ''];
        }
        foreach (['schedule' => 'Schedule - ', 'preset' => 'Preset - '] as $kind => $prefix) {
            if (preg_match('/^' . preg_quote($prefix, '/') . $quoted . '( - ' . self::STAMP . ')$/', $name, $match) === 1) {
                return [$kind, $prefix, $match[1]];
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    private static function triggerName(string $name, string $source, string $quoted): ?array
    {
        $name = trim($name);
        foreach (self::SOURCE_LABELS[$source] ?? [] as $sourceLabel) {
            $prefix = $sourceLabel . ': ';
            if (preg_match('/^' . preg_quote($prefix, '/') . $quoted . '((?: [2-9]| [1-9][0-9]+)?)$/', $name, $match) === 1) {
                return ['trigger', $prefix, $match[1]];
            }
        }

        return null;
    }

    /** @return int|string the number of names marked, or the failure */
    private static function markTable(SqliteStatementRunner $runner, string $table, string $nameColumn, string $category): int|string
    {
        $columns = match ($table) {
            'schedules' => 'id, task_key, kind, system_key, schedule_name',
            'triggers'  => 'id, task_key, source, name',
            default     => 'id, task_key, ' . $nameColumn,
        };
        /* sql-identifier: $table and $columns come from the step's own constants */
        $read = $runner->fetchAll('SELECT ' . $columns . ' FROM ' . $table . ' ORDER BY id', [], 'Read the names of ' . $table, $category);
        if ($read->isFailure()) {
            return 'Could not read ' . $table . ': ' . $read->getMessage();
        }
        $marked = 0;
        foreach ($read->getValue() as $fetchedRow) {
            $row = Cast::toStringKeyedArray($fetchedRow);
            $generated = self::generated($table, $row);
            if ($generated === null) {
                continue;
            }
            /* sql-identifier: $table comes from the step's own constants */
            $done = $runner->execute(
                'UPDATE ' . $table . ' SET name_kind = :kind, name_prefix = :prefix, name_suffix = :suffix WHERE id = :id',
                [
                    ':kind'   => [$generated[0], SQLITE3_TEXT],
                    ':prefix' => [$generated[1], SQLITE3_TEXT],
                    ':suffix' => [$generated[2], SQLITE3_TEXT],
                    ':id'     => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                ],
                'Mark a name Tabularr made in ' . $table,
                $category,
            );
            if ($done->isFailure()) {
                return 'Could not mark a name in ' . $table . ': ' . $done->getMessage();
            }
            $marked++;
        }

        return $marked;
    }
}
