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
 * v129 to v130: a rename rule set stores `match_mode` and `occurrence` instead of `use_regex`.
 *
 * Every rename preset and every rename task plan that holds `use_regex` gets `match_mode`
 * `regex` when the flag was on and `literal` when it was off, plus `occurrence` `all`, so it
 * replaces as it did. Each document is rewritten in place with SQLite's JSON functions.
 */
final class V130RenameMatchMode implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The new fields for the rule set at `$.rules`, read from its `use_regex` as PHP casts it to bool. */
    private const string REWRITE = "json_remove(json_set(%1\$s,
            '$.rules.match_mode', CASE
                WHEN json_type(%1\$s, '$.rules.use_regex') = 'true' THEN 'regex'
                WHEN json_type(%1\$s, '$.rules.use_regex') IN ('integer', 'real')
                     AND json_extract(%1\$s, '$.rules.use_regex') != 0 THEN 'regex'
                WHEN json_type(%1\$s, '$.rules.use_regex') = 'text'
                     AND json_extract(%1\$s, '$.rules.use_regex') NOT IN ('', '0') THEN 'regex'
                ELSE 'literal' END,
            '$.rules.occurrence', 'all'), '$.rules.use_regex')";

    public function targetVersion(): int
    {
        return 130;
    }

    public function describe(): string
    {
        return 'Storing the rename match choice and occurrences in place of the regex flag';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $presets = $this->rewrite(
            $db,
            'UPDATE ui_presets SET config_json = ' . sprintf(self::REWRITE, 'config_json') . "
              WHERE kind = 'rename' AND json_valid(config_json)
                AND json_type(config_json, '$.rules.use_regex') IS NOT NULL",
            'rename presets',
        );
        $plans = $presets->isFailure() ? $presets : $this->rewrite(
            $db,
            'UPDATE jobs SET plan_json = ' . sprintf(self::REWRITE, 'plan_json') . "
              WHERE task_id IN ('rename-paths', 'rename-from-template') AND json_valid(plan_json)
                AND json_type(plan_json, '$.rules.use_regex') IS NOT NULL",
            'rename task plans',
        );
        if ($plans->isFailure()) {
            $db->exec('ROLLBACK');
            return $plans;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf('Rewrote %d rename presets and %d rename task plans to the match choice.', $presets->getValue(), $plans->getValue()), LogCategory::forClass(self::CATEGORY));
        return Result::success('Rename rule sets store the match choice.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Runs one rewrite and returns how many documents it changed.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteConnection $db, string $sql, string $what): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the rewrite of ' . $what . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not rewrite ' . $what . ': ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Rewrote ' . $what . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
