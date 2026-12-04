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
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Moves every Edit Tracks preset to a version 2 track recipe.
 *
 * The four seeded presets get their version 2 recipe and description. Any other preset whose
 * recipe is not version 2 gets the empty recipe, which leaves every track as it is. Job
 * preset snapshots keep the recipe the run used.
 */
final class V115TrackRecipeVersionTwo implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 115;
    }

    public function describe(): string
    {
        return 'Moving Edit Tracks presets to version 2 track recipes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the track recipe migration: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $error = $this->rewrite($db, $logger);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not migrate Edit Tracks presets: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the track recipe migration: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Edit Tracks presets use version 2 track recipes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** Returns the database error, or null once every preset holds a version 2 recipe. */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger): ?string
    {
        foreach (self::seeds() as $name => [$description, $recipe]) {
            $recipeJson = Json::encodeValue($recipe);
            if ($recipeJson === null) {
                return 'Could not encode task_presets.options_json: ' . json_last_error_msg();
            }
            $error = $this->execute(
                $db,
                $logger,
                "UPDATE task_presets
                    SET options_json = json_set(options_json, '$.track_recipe', json(:recipe)),
                        description = :description
                  WHERE task_id = 'edit-tracks' AND preset_name = :name AND json_valid(options_json)
                    AND json_extract(options_json, '$.track_recipe.version') IS NOT 2",
                [':recipe' => $recipeJson, ':description' => $description, ':name' => $name],
            );
            if ($error !== null) {
                return $error;
            }
        }

        $emptied = $db->querySingle(
            "SELECT json_group_array(preset_name) FROM task_presets
              WHERE task_id = 'edit-tracks'
                AND (NOT json_valid(options_json) OR json_extract(options_json, '$.track_recipe.version') IS NOT 2)",
        );
        foreach (Json::decodeArrayOrEmpty(Cast::toString($emptied)) as $name) {
            $logger->info('Edit Tracks preset "' . Cast::toString($name) . '" held a version 1 recipe and is now empty.', LogCategory::forClass(self::CATEGORY));
        }

        return $this->execute(
            $db,
            $logger,
            "UPDATE task_presets
                SET options_json = json_set(CASE WHEN json_valid(options_json) THEN options_json ELSE '{}' END,
                                            '$.track_recipe', json(:recipe))
              WHERE task_id = 'edit-tracks'
                AND (NOT json_valid(options_json) OR json_extract(options_json, '$.track_recipe.version') IS NOT 2)",
            [':recipe' => '{"version":2}'],
        );
    }

    /**
     * The seeded presets as `CurrentSchema` writes them at this version, by name.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    private static function seeds(): array
    {
        return [
            'English audio first' => ['Puts English audio first and makes the first audio track the default.', ['version' => 2, 'audio' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']]]],
                'default' => ['mode' => 'first'],
            ]]],
            'English then Japanese audio' => ['Keeps English and Japanese audio with English first, and keeps every audio track when neither is present.', ['version' => 2, 'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['en', 'ja'], 'if_none_match' => 'keep_all'],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en', 'ja']]]],
            ]]],
            'Forced subtitles default' => ['Puts forced subtitles first and makes the forced subtitle the default.', ['version' => 2, 'text' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]],
                'default' => ['mode' => 'forced'],
            ]]],
            'English subtitles default' => ['Puts English subtitles first and makes the first subtitle the default.', ['version' => 2, 'text' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']]]],
                'default' => ['mode' => 'first'],
            ]]],
        ];
    }

    /** @param array<string, string> $bindings */
    private function execute(SqliteConnection $db, LoggerInterface $logger, string $sql, array $bindings): ?string
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            $logger->error('Could not prepare the track recipe migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::CATEGORY));
            return $db->lastErrorMsg();
        }
        foreach ($bindings as $key => $value) {
            $statement->bindValue($key, $value, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        $error = $result === false ? $db->lastErrorMsg() : null;
        if ($result !== false) {
            $result->finalize();
        }
        $statement->close();

        return $error;
    }
}
