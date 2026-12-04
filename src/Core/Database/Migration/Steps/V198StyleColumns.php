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
 * v197 to v198: a style names the columns it decorates in a list, and carries Only When rules.
 *
 * Up to v197 a style named one column under `source` and `field`. Each becomes the list's one
 * entry, and the Only When rules start empty, so every preset draws what it drew. A preset
 * already in the new shape keeps its bytes.
 */
final class V198StyleColumns implements MigrationStep
{
    /** The style config version from v198. */
    private const int VERSION = 2;

    public function targetVersion(): int
    {
        return 198;
    }

    public function describe(): string
    {
        return 'Giving every saved style a list of columns';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists('ui_presets', 'config_json')) {
            return Result::success('No presets to rewrite.', LogLevel::Debug)->withCategory($category);
        }
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the style column migration: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $rewritten = $this->rewrite($db, $logger);
        if (is_string($rewritten)) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not rewrite the saved styles: ' . $rewritten)->withCategory($category);
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the style column migration: ' . $error)->withCategory($category);
        }
        if ($rewritten > 0) {
            $logger->info(sprintf('Style presets now list their columns: %d presets rewritten.', $rewritten), $category);
        }

        return Result::success('Every saved style lists its columns.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * A style preset config in the v198 shape. The settings bundle import calls this for a
     * bundle written before v198.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public static function withColumns(array $config): array
    {
        if (!is_array($config['styles'] ?? null)) {
            return $config;
        }
        $config['version'] = self::VERSION;
        foreach ($config['styles'] as $index => $style) {
            if (!is_array($style) || array_key_exists('columns', $style)) {
                continue;
            }
            $converted = [];
            foreach ($style as $key => $value) {
                if ($key === 'source') {
                    $converted['columns'] = [['source' => $value, 'field' => $style['field'] ?? '']];
                } elseif ($key !== 'field') {
                    $converted[$key] = $value;
                }
            }
            $config['styles'][$index] = $converted + ['when' => []];
        }

        return $config;
    }

    /** Rewrites every style preset and returns how many changed, or the database error. */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger): int|string
    {
        $found = $db->querySingle("SELECT json_group_array(json_array(id, json(config_json))) FROM ui_presets WHERE kind = 'style' AND json_valid(config_json)");
        if ($found === false) {
            return $db->lastErrorMsg();
        }
        $statement = $db->prepare('UPDATE ui_presets SET config_json = :config WHERE id = :id');
        if ($statement === false) {
            $error = $db->lastErrorMsg();
            $logger->error('Could not prepare the style column migration: ' . $error, LogCategory::forClass(self::class));

            return $error;
        }
        $rewritten = 0;
        foreach (Json::decodeArrayOrEmpty(Cast::toString($found)) as $row) {
            [$id, $config] = (is_array($row) ? array_values($row) : []) + [0, null];
            if (!is_array($config)) {
                continue;
            }
            $converted = self::withColumns($config);
            if ($converted === $config) {
                continue;
            }
            $encoded = Json::encodeValue($converted);
            if ($encoded === null) {
                $statement->close();

                return 'preset ' . Cast::toInt($id) . ' could not be encoded';
            }
            $statement->bindValue(':config', $encoded, SQLITE3_TEXT);
            $statement->bindValue(':id', Cast::toInt($id), SQLITE3_INTEGER);
            $result = $statement->execute();
            if ($result === false) {
                $error = $db->lastErrorMsg();
                $statement->close();

                return $error;
            }
            $result->finalize();
            $statement->reset();
            $rewritten++;
        }
        $statement->close();

        return $rewritten;
    }
}
