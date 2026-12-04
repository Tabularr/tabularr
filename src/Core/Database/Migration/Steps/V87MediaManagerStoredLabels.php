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

/**
 * v86 to v87: stored text the app wrote with "Arr" or "Servarr" takes today's wording.
 *
 * Two default task presets carry the name and description their task had when the app
 * generated them, and a finished job's stage checklist carries the stage labels of its run.
 * The task monitor and the preset picker show both as stored. A value is rewritten only when
 * it equals the text the app wrote, so a name the user typed survives. See
 * docs/MEDIA_MANAGERS.md "The satellite tables".
 *
 * `jobs.progress_stages` is JSON written with escaped slashes. A stage label is rewritten
 * through its whole `"key":…,"label":…` token, so text elsewhere in the payload is untouched.
 */
final class V87MediaManagerStoredLabels implements MigrationStep
{
    private const string CATEGORY = self::class;

    /**
     * Per task id, the preset name and description the app generated, and today's.
     *
     * @var array<string, array{name: array{0: string, 1: string}, description: array{0: string, 1: string}}>
     */
    public const array GENERATED_PRESETS = [
        'rename-arr-media-files' => [
            'name'        => ['Default - Rename Arr Media Files', 'Default - Rename Files in Media Manager'],
            'description' => ['Rename media files using Arr metadata.', 'Rename media files using Sonarr/Radarr metadata.'],
        ],
        'update-arr-file-languages' => [
            'name'        => ['Default - Update Arr File Languages', 'Default - Update Media Manager File Languages'],
            'description' => ['Update Arr file language metadata.', 'Update Sonarr/Radarr file language metadata.'],
        ],
    ];

    /**
     * Stage tokens of `jobs.progress_stages`, old to new, spelled as the JSON stores them.
     *
     * @var array<string, string>
     */
    public const array STAGE_TOKENS = [
        '"key":"servarr","label":"Servarr"'                         => '"key":"servarr","label":"Managers"',
        '"key":"servarr","label":"Update Sonarr\/Radarr\/Lidarr"'   => '"key":"servarr","label":"Update media managers"',
        '"key":"media_servers","label":"Notify Plex\/Jellyfin\/Emby"' => '"key":"media_servers","label":"Update media servers"',
    ];

    public function targetVersion(): int
    {
        return 87;
    }

    public function describe(): string
    {
        return 'Renaming the stored default preset names and stage labels that named Arr or Servarr';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rewritten = $this->rewriteAll($db, $ddl);
        if ($rewritten->isFailure()) {
            $db->exec('ROLLBACK');
            return $rewritten;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored media manager labels renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function rewriteAll(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $presets = $this->renamePresets($db, $ddl);
        if ($presets->isFailure()) {
            return $presets;
        }

        return $this->renameStageTokens($db, $ddl);
    }

    /** @return Result<null> */
    private function renamePresets(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('task_presets', 'preset_name') || !$ddl->columnExists('task_presets', 'description')) {
            return Result::success('task_presets absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach (['preset_name' => 'name', 'description' => 'description'] as $column => $field) {
            $statement = $db->prepare(
                'UPDATE task_presets SET ' . $column . ' = :new WHERE task_id = :task_id AND ' . $column . ' = :old',
            );
            if ($statement === false) {
                return Result::databaseFailure(
                    'Could not prepare the rename for task_presets.' . $column . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }

            foreach (self::GENERATED_PRESETS as $taskId => $texts) {
                $statement->reset();
                $statement->bindValue(':task_id', $taskId, SQLITE3_TEXT);
                $statement->bindValue(':old', $texts[$field][0], SQLITE3_TEXT);
                $statement->bindValue(':new', $texts[$field][1], SQLITE3_TEXT);
                if ($statement->execute() === false) {
                    $statement->close();
                    return Result::databaseFailure(
                        'Could not rename the ' . $taskId . ' preset ' . $field . ': ' . $db->lastErrorMsg(),
                    )->withCategory(LogCategory::forClass(self::CATEGORY));
                }
            }
            $statement->close();
        }

        return Result::success('task_presets renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function renameStageTokens(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('jobs', 'progress_stages')) {
            return Result::success('jobs.progress_stages absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statement = $db->prepare(
            'UPDATE jobs SET progress_stages = replace(progress_stages, :old, :new)'
            . ' WHERE instr(progress_stages, :needle) > 0',
        );
        if ($statement === false) {
            return Result::databaseFailure(
                'Could not prepare the rename for jobs.progress_stages: ' . $db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach (self::STAGE_TOKENS as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            $statement->bindValue(':needle', $old, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $statement->close();
                return Result::databaseFailure(
                    'Could not rename a stage label in jobs.progress_stages: ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success('jobs.progress_stages renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
