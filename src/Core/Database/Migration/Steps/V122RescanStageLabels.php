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
 * v121 to v122: a finished job's stage checklist says Rescan in where it said Update.
 *
 * The task monitor shows `jobs.progress_stages_json` as stored, so a run from before the
 * rename would keep the old labels beside new runs. A label is rewritten through its whole
 * `"key":…,"label":…` token, so text elsewhere in the payload is untouched. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
final class V122RescanStageLabels implements MigrationStep
{
    private const string CATEGORY = self::class;

    /**
     * Stage tokens of `jobs.progress_stages_json`, old to new, spelled as the JSON stores them.
     *
     * @var array<string, string>
     */
    public const array STAGE_TOKENS = [
        '"key":"servarr","label":"Update media managers"'      => '"key":"servarr","label":"Rescan in Media Managers"',
        '"key":"media_servers","label":"Update media servers"' => '"key":"media_servers","label":"Rescan in Media Servers"',
    ];

    public function targetVersion(): int
    {
        return 122;
    }

    public function describe(): string
    {
        return 'Renaming the stored stage labels that said Update media managers or Update media servers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('jobs', 'progress_stages_json')) {
            return Result::success('jobs.progress_stages_json absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $renamed = $this->renameStageTokens($db);
        if ($renamed->isFailure()) {
            $db->exec('ROLLBACK');
            return $renamed;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored stage labels renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function renameStageTokens(SqliteConnection $db): Result
    {
        $statement = $db->prepare(
            'UPDATE jobs SET progress_stages_json = replace(progress_stages_json, :old, :new)'
            . ' WHERE instr(progress_stages_json, :needle) > 0',
        );
        if ($statement === false) {
            return Result::databaseFailure(
                'Could not prepare the rename for jobs.progress_stages_json: ' . $db->lastErrorMsg(),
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
                    'Could not rename a stage label in jobs.progress_stages_json: ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success('jobs.progress_stages_json renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
