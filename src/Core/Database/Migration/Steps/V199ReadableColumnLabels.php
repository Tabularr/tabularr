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
 * Renames the headers of saved column presets that read as a field's internal name. A column
 * preset stores the label its column had when it was saved, so a label the user typed is left
 * alone and only the one the builder filled in changes.
 */
final class V199ReadableColumnLabels implements MigrationStep
{
    /** @var array<string, array{old: string, new: string}> field key => the label it had and the one it has */
    private const array LABELS = [
        'rating_rt_critic'        => ['old' => 'Rating Rt Critic', 'new' => 'Rotten Tomatoes Critics'],
        'rating_rt_audience'      => ['old' => 'Rating Rt Audience', 'new' => 'Rotten Tomatoes Audience'],
        'originally_available_at' => ['old' => 'Originally Available At', 'new' => 'Originally Available'],
    ];

    public function targetVersion(): int
    {
        return 199;
    }

    public function describe(): string
    {
        return 'Giving the Rotten Tomatoes and Originally Available columns of saved presets readable headers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $changed = 0;
        foreach (self::LABELS as $field => ['old' => $old, 'new' => $new]) {
            $statement = $db->prepare(<<<'SQL'
                UPDATE ui_presets SET config_json = (
                    SELECT json_group_array(json(entry.value)) FROM (
                        SELECT CASE WHEN json_extract(value, '$.label') = :old AND json_extract(value, '$.key') LIKE :key ESCAPE '\'
                                    THEN json_set(value, '$.label', :new) ELSE value END AS value
                        FROM json_each(ui_presets.config_json) ORDER BY key
                    ) entry)
                WHERE kind = 'column' AND json_valid(config_json) AND json_type(config_json) = 'array'
                  AND NOT EXISTS (SELECT 1 FROM json_each(ui_presets.config_json) WHERE type <> 'object')
                  AND EXISTS (SELECT 1 FROM json_each(ui_presets.config_json)
                              WHERE json_extract(value, '$.label') = :old AND json_extract(value, '$.key') LIKE :key ESCAPE '\')
                SQL);
            if ($statement === false) {
                return Result::databaseFailure('Could not prepare the column label rewrite: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            $statement->bindValue(':key', '%.' . str_replace('_', '\_', $field), SQLITE3_TEXT);
            $result = $statement->execute();
            if ($result === false) {
                $error = $db->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not rewrite column labels: ' . $error)->withCategory(LogCategory::forClass(self::class));
            }
            $result->finalize();
            $statement->close();
            $changed += $db->changes();
        }
        $logger->info('Gave readable headers to saved column presets, ' . $changed . ' changes.', LogCategory::forClass(self::class));

        return Result::success('Saved column presets name the Rotten Tomatoes and Originally Available columns readably.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
