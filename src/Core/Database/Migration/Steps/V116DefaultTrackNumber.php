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
 * Moves Default track in every Edit Tracks preset to the Track number mode.
 *
 * A forced track is never the default. The seeded preset "Forced subtitles default" existed
 * to make it one, so it is deleted while it still uses the Forced track mode and no schedule
 * names it. First track and every other use of Forced track become Track number 1, which
 * picks the first track that is not forced.
 */
final class V116DefaultTrackNumber implements MigrationStep
{
    private const string CATEGORY = self::class;
    private const string SEED_NAME = 'Forced subtitles default';
    private const string USES_FORCED = "task_id = 'edit-tracks' AND json_valid(options_json)
        AND json_extract(options_json, '$.track_recipe.text.default.mode') = 'forced'";
    private const array KINDS = ['video', 'audio', 'text'];

    public function targetVersion(): int
    {
        return 116;
    }

    public function describe(): string
    {
        return 'Moving Default track in Edit Tracks presets to Track number';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the default track migration: ' . $db->lastErrorMsg())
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
            return Result::databaseFailure('Could not commit the default track migration: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Edit Tracks presets pick the default track by number.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** Returns the database error, or null once no preset uses First track or Forced track. */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger): ?string
    {
        $error = $this->execute(
            $db,
            $logger,
            'DELETE FROM task_presets
              WHERE preset_name = :name AND ' . self::USES_FORCED . '
                AND id NOT IN (SELECT preset_id FROM schedule_task_presets)',
            [':name' => self::SEED_NAME],
        );
        if ($error !== null) {
            return $error;
        }

        $moved = $db->querySingle('SELECT json_group_array(preset_name) FROM task_presets WHERE ' . self::USES_FORCED);
        foreach (Json::decodeArrayOrEmpty(Cast::toString($moved)) as $name) {
            $logger->info('Edit Tracks preset "' . Cast::toString($name) . '" made the forced subtitle the default and now uses Track number 1.', LogCategory::forClass(self::CATEGORY));
        }

        foreach (self::KINDS as $kind) {
            $error = $this->execute(
                $db,
                $logger,
                "UPDATE task_presets
                    SET options_json = json_set(options_json, '$.track_recipe.$kind.default', json(:default))
                  WHERE task_id = 'edit-tracks' AND json_valid(options_json)
                    AND json_extract(options_json, '$.track_recipe.$kind.default.mode') IN ('first', 'forced')",
                [':default' => '{"mode":"position","position":1}'],
            );
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /** @param array<string, string> $bindings */
    private function execute(SqliteConnection $db, LoggerInterface $logger, string $sql, array $bindings): ?string
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            $logger->error('Could not prepare the default track migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::CATEGORY));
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
