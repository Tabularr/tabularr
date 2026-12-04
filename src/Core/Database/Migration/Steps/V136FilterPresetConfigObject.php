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
 * v135 to v136: a filter preset stores `{rules, filter_context}` instead of a bare rule list.
 *
 * Each stored list becomes the `rules` of an object whose default Filter context is Matching
 * files, written ''. A config that is not valid JSON or not a list held no readable rules and
 * becomes an empty list.
 */
final class V136FilterPresetConfigObject implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 136;
    }

    public function describe(): string
    {
        return 'Storing each filter preset as its rules and its default Filter context';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('ui_presets', 'config_json')) {
            return Result::success('ui_presets absent.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // One statement, so the rewrite is atomic. A preset already in the new shape is left
        // alone, which makes a second run change nothing.
        $statement = $db->prepare(
            "UPDATE ui_presets
                SET config_json = json_object(
                        'rules', CASE WHEN json_valid(config_json) AND json_type(config_json) = 'array'
                                      THEN json(config_json) ELSE json_array() END,
                        'filter_context', '')
              WHERE kind = 'filter'
                AND NOT (json_valid(config_json)
                         AND json_type(config_json) = 'object'
                         AND json_type(config_json, '$.rules') IS 'array')",
        );
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the rewrite of filter presets: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not rewrite filter presets: ' . $error)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        $logger->info(sprintf('Rewrote %d filter presets to hold their rules and default Filter context.', $changed), LogCategory::forClass(self::CATEGORY));
        return Result::success('Filter presets store their default Filter context.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
