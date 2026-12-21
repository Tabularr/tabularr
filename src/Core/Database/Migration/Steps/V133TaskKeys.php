<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * v132 to v133: every stored task id becomes the task's permanent key.
 *
 * The seven tables that store a task rename `task_id` to `task_key` and rewrite each value
 * through a frozen map, in one transaction. The map also covers the ids the 2026-10-01
 * renames left on stored rows and the ids the Check tasks plan proposes, so history,
 * processed-file markers and presets stay attached to their task. A row whose id has no key
 * belongs to a removed task and is deleted, and the step logs how many rows each table lost.
 * The pinned tasks setting takes keys the same way. See docs/TASK_ENGINE.md "Task identity".
 */
final class V133TaskKeys implements MigrationStep
{
    private const string CATEGORY = self::class;

    /**
     * The tables that store a task, in the order removed rows are deleted, with whether the
     * rewrite replaces a colliding row. A marker or a staged output is unique per task and
     * file, so the row of the id rewritten last wins, and current ids are rewritten last.
     *
     * @var array<string, bool>
     */
    private const array TABLES = [
        'staged_outputs'       => true,
        'schedules'            => false,
        'task_presets'         => false,
        'job_preset_snapshots' => false,
        'media_file_events'    => false,
        'task_processed_files' => true,
        'jobs'                 => false,
    ];

    /** The setting that lists the pinned tasks. */
    private const string PINNED_TASKS = 'task_picker.pinned_tasks';

    /** @var array<string, string> Ids the 2026-10-01 renames left on stored rows, to their successor's key. */
    private const array RENAMED_IDS = [
        'find-audio-with-minimum-timestamp'   => '3fbf06e9',
        'find-foreign-subtitles'              => '1a61c5be',
        'find-multiple-audio'                 => '8b06341c',
        'find-video-with-minimum-timestamp'   => '2e9d5a3e',
        'fix-frame-count'                     => '229f8faa',
        'fix-stream-size'                     => 'aaaae92c',
        'fix-truncated'                       => '8721b91f',
        'fix-corrupt'                         => '0714303e',
        'rename-tba'                          => 'b5c1ca5e',
        'rename-title-directory'              => '79c42c09',
        'clean-video-subtitles'               => 'd306d14d',
        'clean-subtitles'                     => '4b48ea81',
        'convert-ass-subtitles'               => '5ae46524',
        'convert-vtt-subtitles'               => '4f522198',
        'fix-video-subtitles'                 => '2b024fe0',
        'fix-subtitles'                       => 'dca621c0',
        'trim-subtitles-mkv'                  => 'bc92b037',
        'convert-ass-tracks-to-srt'           => '5ae46524',
        'convert-vtt-tracks-to-srt'           => '4f522198',
    ];

    /** @var array<string, string> Ids the Check tasks plan gives two tasks, to their key. */
    private const array CHECK_PLAN_IDS = [
        'check-video-truncation'              => '0efa4f47',
        'check-subtitle-languages'            => '1a61c5be',
    ];

    /** @var array<string, string> Every id a task carried at schema 132, to its key. */
    public const array TASK_KEYS = [
        'accept-staged'                       => '484d8c6c',
        'add-blank-forced-subtitle-tracks'    => 'e14e526a',
        'add-locking-tags'                    => '5184af5c',
        'check-video-integrity'               => '0c099b81',
        'clean-embedded-subtitles'            => 'd306d14d',
        'clean-subtitle-files'                => '4b48ea81',
        'clean-track-titles'                  => '247a092a',
        'convert-ass-to-srt'                  => '5ae46524',
        'convert-subtitles'                   => 'a5f62764',
        'convert-to-mkv'                      => '4c0462e8',
        'convert-to-mp4'                      => 'e40c0c9c',
        'convert-vtt-to-srt'                  => '4f522198',
        'copy-files'                          => '24498c2a',
        'delete-title'                        => 'b03d51b3',
        'edit-tracks'                         => 'c89a360c',
        'embed-subtitles'                     => '22da6dcb',
        'extract-audio'                       => '180b9ff0',
        'extract-subtitles'                   => 'df956d14',
        'extract-video'                       => 'f3dfaf96',
        'find'                                => 'dc94e641',
        'find-aac-sbr-audio'                  => '59edbadc',
        'find-abnormal-episode-bitrate'       => 'fb40e011',
        'find-abnormal-episode-size'          => '3c52d11c',
        'find-abnormal-episode-time'          => 'b7aeb8e3',
        'find-audio-start-offsets'            => '3fbf06e9',
        'find-cabac-video'                    => '77848a6f',
        'find-high-bitrate'                   => 'b0da4d1d',
        'find-high-fps'                       => '07afb6bc',
        'find-large-audio'                    => 'e0f5e254',
        'find-low-video-bitrate'              => 'a1cde7de',
        'find-mislabeled-subtitle-languages'  => '1a61c5be',
        'find-missing-english-subtitles'      => '4b2a5646',
        'find-mixed-audio-language'           => 'e6079b05',
        'find-mixed-release-groups'           => '7d7227cb',
        'find-mixed-resolution'               => '5b39c7e4',
        'find-mixed-video-quality'            => '4ae5171c',
        'find-multiple-audio-tracks'          => '8b06341c',
        'find-truncated'                      => '0efa4f47',
        'find-untracked-episode-files'        => '15b5854f',
        'find-upgradable-format-score'        => 'c15d4521',
        'find-video-start-offsets'            => '2e9d5a3e',
        'fix-audio-delay'                     => '0add3a7e',
        'fix-embedded-subtitles'              => '2b024fe0',
        'fix-incompatible-aac'                => '44b898bb',
        'fix-is-streamable'                   => '03f0ea67',
        'fix-subtitle-files'                  => 'dca621c0',
        'import-files'                        => '70f261a3',
        'move-files'                          => '61183c70',
        'move-to-trash'                       => 'cb0081ea',
        'rebuild-frame-count-metadata'        => '229f8faa',
        'rebuild-track-size-metadata'         => 'aaaae92c',
        'remove-non-english-audio'            => '3bb18fdb',
        'remove-non-english-subtitles'        => '5cf91dee',
        'remux'                               => '48523bc2',
        'rename-from-mediainfo'               => 'fa5b0d84',
        'rename-from-template'                => 'edf12298',
        'rename-media-manager-files'          => 'cff71ed8',
        'rename-paths'                        => 'ee3206ea',
        'rename-subtitles'                    => '007417ad',
        'rename-temporary-episode-names'      => 'b5c1ca5e',
        'repair-duration-mismatch'            => '8721b91f',
        'repair-unreadable-containers'        => '0714303e',
        'rescan-in-media-manager'             => 'eb7dd9e5',
        'rescan-in-media-servers'             => '3cde026f',
        'shorten-filenames'                   => '180674e4',
        'show-custom-format-score'            => '4517b819',
        'split-multi-episode-file'            => '0dd0c39e',
        'strip-special-characters'            => 'd40f1014',
        'sync-title-folder-name'              => '79c42c09',
        'system-backfill-release-facts'       => '05b7ea32',
        'system-database-backup'              => '8edff3d9',
        'system-database-optimize'            => 'a5f0a296',
        'system-deep-scan-and-update'         => '46b98506',
        'system-emby-sync'                    => '17fdcb5c',
        'system-file-cleanup'                 => 'aa11a5b7',
        'system-force-absolute-numbers'       => '0f412423',
        'system-force-emby'                   => 'b299c95a',
        'system-force-jellyfin'               => '73a56416',
        'system-force-plex'                   => '035ebe58',
        'system-force-servarr'                => '0a44d5f0',
        'system-jellyfin-sync'                => '506e6fc9',
        'system-library-scan'                 => 'bb3ab062',
        'system-library-stats'                => '02abd637',
        'system-maintenance'                  => '748b6b6d',
        'system-measure-directories'          => '82ba9f5d',
        'system-media-server-read-follow-up'  => 'aaae34bd',
        'system-mediainfo-refresh'            => '3dd385ff',
        'system-mediainfo-sync'               => 'a3596770',
        'system-metadata-merge'               => 'ea85805a',
        'system-plex-sync'                    => 'e2c0a608',
        'system-rebuild-music-credits'        => 'e6bac94b',
        'system-restore-completion'           => '8e1ef84d',
        'system-scan-and-update'              => 'df67aee3',
        'system-support-export'               => 'a7825133',
        'system-support-logs-export'          => 'd1f1d7e4',
        'system-title-tag-reconcile'          => '15411cb5',
        'system-tool-install'                 => '34c8eda0',
        'system-update-apply'                 => 'a41edb3f',
        'system-update-check'                 => '67c2f357',
        'trim-subtitles-to-video-duration'    => 'bc92b037',
        'update-media-manager-file-languages' => '1d5e6e3f',
        'upload-files'                        => 'b985d9d8',
        'upload-subtitles'                    => '8dd9d4f9',
    ];

    /** The key a stored task id maps to, or null when the id belongs to a removed task. */
    public static function keyFor(string $id): ?string
    {
        return self::TASK_KEYS[$id] ?? self::RENAMED_IDS[$id] ?? self::CHECK_PLAN_IDS[$id] ?? null;
    }

    public function targetVersion(): int
    {
        return 133;
    }

    public function describe(): string
    {
        return 'Storing every task by its permanent key';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $converted = $this->convertAll($db, $ddl, $logger);
        if ($converted->isFailure()) {
            $db->exec('ROLLBACK');
            return $converted;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Tasks are stored by key.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function convertAll(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $tables = [];
        foreach (self::TABLES as $table => $replace) {
            $ddl->renameColumnIfExists($table, 'task_id', 'task_key');
            if (!$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            $tables[] = $table;
            $rewritten = $this->rewrite($db, $table, $replace);
            if ($rewritten->isFailure()) {
                return $rewritten;
            }
        }

        $staged = $this->stageKeys($db);
        if ($staged->isFailure()) {
            return $staged;
        }
        if (in_array('task_presets', $tables, true) && $ddl->columnExists('schedule_task_presets', 'preset_id')) {
            $unlinked = $this->deleteRemoved($db, 'schedule_task_presets', self::UNLINK_REMOVED_PRESETS, $logger);
            if ($unlinked->isFailure()) {
                return $unlinked;
            }
        }
        foreach ($tables as $table) {
            $where = $table === 'jobs' && in_array('staged_outputs', $tables, true)
                ? self::REMOVED_JOB
                : self::REMOVED_ROW;
            $deleted = $this->deleteRemoved($db, $table, $where, $logger);
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }
        $db->exec('DROP TABLE IF EXISTS temp.v133_task_keys');

        return $this->convertPinnedTasks($db, $ddl);
    }

    /** A row whose task is not in the staged key list. */
    private const string REMOVED_ROW = 'task_key IS NOT NULL AND task_key NOT IN (SELECT task_key FROM temp.v133_task_keys)';

    /** A job of a removed task that no staged output holds, since that reference restricts the delete. */
    private const string REMOVED_JOB = self::REMOVED_ROW . ' AND id NOT IN (SELECT job_id FROM staged_outputs)';

    /** A schedule's link to a preset of a removed task, since that reference restricts the delete. */
    private const string UNLINK_REMOVED_PRESETS = 'preset_id IN (SELECT id FROM task_presets WHERE ' . self::REMOVED_ROW . ')';

    /**
     * Rewrites every id in one table to its key: renamed ids first, then current ids.
     *
     * @return Result<null>
     */
    private function rewrite(SqliteConnection $db, string $table, bool $replace): Result
    {
        $statement = $db->prepare(
            'UPDATE' . ($replace ? ' OR REPLACE ' : ' ') . SqlIdentifier::quote($table)
            . ' SET task_key = :key WHERE task_key = :id',
        );
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the task key rewrite for ' . $table . ': ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ([self::RENAMED_IDS, self::CHECK_PLAN_IDS, self::TASK_KEYS] as $map) {
            foreach ($map as $id => $key) {
                $statement->reset();
                $statement->bindValue(':id', $id, SQLITE3_TEXT);
                $statement->bindValue(':key', $key, SQLITE3_TEXT);
                if ($statement->execute() === false) {
                    $statement->close();
                    return Result::databaseFailure('Could not rewrite the task ID ' . $id . ' in ' . $table . ': ' . $db->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::CATEGORY));
                }
            }
        }
        $statement->close();

        return Result::success($table . ' stores task keys.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Fills `temp.v133_task_keys` with every key the map holds, for the removed-row deletes.
     *
     * @return Result<null>
     */
    private function stageKeys(SqliteConnection $db): Result
    {
        if ($db->exec('CREATE TEMP TABLE IF NOT EXISTS v133_task_keys (task_key TEXT PRIMARY KEY)') === false) {
            return Result::databaseFailure('Could not create the task key list: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $insert = $db->prepare('INSERT OR IGNORE INTO temp.v133_task_keys (task_key) VALUES (:key)');
        if ($insert === false) {
            return Result::databaseFailure('Could not prepare the task key list: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach (self::TASK_KEYS as $key) {
            $insert->reset();
            $insert->bindValue(':key', $key, SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $insert->close();
                return Result::databaseFailure('Could not fill the task key list: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $insert->close();

        return Result::success('Task keys staged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Deletes the rows of removed tasks from one table and logs how many it lost.
     *
     * @return Result<null>
     */
    private function deleteRemoved(SqliteConnection $db, string $table, string $where, LoggerInterface $logger): Result
    {
        if ($db->exec('DELETE FROM ' . SqlIdentifier::quote($table) . ' WHERE ' . $where) === false) {
            return Result::databaseFailure('Could not delete the rows of removed tasks from ' . $table . ': ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $message = $table . ' lost ' . CountFormatter::withNoun($db->changes(), 'row', 'rows') . ' of removed tasks.';
        if ($db->changes() > 0) {
            $logger->info($message, LogCategory::forClass(self::CATEGORY));
        } else {
            $logger->debug($message, LogCategory::forClass(self::CATEGORY));
        }

        return Result::success($message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rewrites the pinned tasks setting from `task_ids` to `task_keys`, dropping a removed task.
     *
     * @return Result<null>
     */
    private function convertPinnedTasks(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_value')) {
            return Result::success('app_settings absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $select = $db->prepare('SELECT id, setting_value FROM app_settings WHERE setting_key = :setting');
        if ($select === false) {
            return Result::databaseFailure('Could not prepare the read of the pinned tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $select->bindValue(':setting', self::PINNED_TASKS, SQLITE3_TEXT);
        $rows = $select->execute();
        if ($rows === false) {
            $select->close();
            return Result::databaseFailure('Could not read the pinned tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $select->close();

        $update = $db->prepare('UPDATE app_settings SET setting_value = :value WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the pinned tasks rewrite: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (!is_array($row) || !is_string($row['setting_value'] ?? null) || !is_int($row['id'] ?? null)) {
                continue;
            }
            $update->reset();
            $update->bindValue(':value', self::pinnedTasksWithKeys($row['setting_value']), SQLITE3_TEXT);
            $update->bindValue(':id', $row['id'], SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not rewrite the pinned tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $update->close();

        return Result::success('Pinned tasks store keys.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The pinned tasks document with its ids replaced by keys. A document without ids is kept. */
    private static function pinnedTasksWithKeys(string $value): string
    {
        $document = Json::decodeObjectOrEmpty($value);
        if (!array_key_exists('task_ids', $document)) {
            return $value;
        }
        $keys = [];
        foreach (is_array($document['task_ids'] ?? null) ? $document['task_ids'] : [] as $id) {
            $key = is_string($id) ? self::keyFor($id) : null;
            if ($key !== null && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        unset($document['task_ids']);
        $document['task_keys'] = $keys;

        return Json::encodeValue($document) ?? '{"order":"alphabetical","task_keys":[]}';
    }
}
