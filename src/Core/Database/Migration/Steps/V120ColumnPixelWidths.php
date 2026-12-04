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
 * Rewrites every named column width in a column preset to the pixel width it renders.
 *
 * A column width is `auto`, `max-content` or a pixel width. The names `tiny` through
 * `extra-large` and their aliases were a second spelling of five pixel widths, and
 * `fit-content` a second spelling of `max-content`. Every other width is left as stored.
 */
final class V120ColumnPixelWidths implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** Each retired spelling, lowercased, and the width it becomes. */
    private const array WIDTHS = [
        'tiny'        => '30px',
        'small'       => '90px',
        'medium'      => '160px',
        'large'       => '300px',
        'extra-large' => '600px',
        'extra large' => '600px',
        'xlarge'      => '600px',
        'xl'          => '600px',
        'fit-content' => 'max-content',
        'fit content' => 'max-content',
    ];

    public function targetVersion(): int
    {
        return 120;
    }

    public function describe(): string
    {
        return 'Storing column preset widths as pixel widths';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the column width migration: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $error = $this->rewrite($db, $logger);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not migrate column preset widths: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the column width migration: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Column presets store pixel widths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Returns the database error, or null once no column preset holds a retired width.
     * Each width is set in place with json_set, so the rest of the document keeps its bytes.
     */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger): ?string
    {
        $width = "lower(trim(json_extract(entry.value, '$.width')))";
        $found = $db->querySingle(
            "SELECT json_group_array(json_array(preset.id, preset.name, CAST(entry.key AS INTEGER), $width))
               FROM ui_presets AS preset, json_each(preset.config_json) AS entry
              WHERE preset.kind = 'column' AND json_valid(preset.config_json)
                AND json_type(preset.config_json) = 'array' AND entry.type = 'object'
                AND $width IN ('" . implode("', '", array_keys(self::WIDTHS)) . "')",
        );
        if ($found === false) {
            return $db->lastErrorMsg();
        }

        $named = [];
        foreach (Json::decodeArrayOrEmpty(Cast::toString($found)) as $match) {
            if (!is_array($match)) {
                continue;
            }
            [$id, $name, $index, $stored] = array_values($match) + [0, '', 0, ''];
            $error = $this->setWidth($db, $logger, Cast::toInt($id), Cast::toInt($index), self::WIDTHS[Cast::toString($stored)] ?? 'auto');
            if ($error !== null) {
                return $error;
            }
            $named[Cast::toString($name)] = true;
        }
        foreach (array_keys($named) as $name) {
            $logger->info('Column preset "' . Cast::toString($name) . '" now stores pixel widths.', LogCategory::forClass(self::CATEGORY));
        }

        return null;
    }

    private function setWidth(SqliteConnection $db, LoggerInterface $logger, int $id, int $index, string $width): ?string
    {
        $statement = $db->prepare("UPDATE ui_presets SET config_json = json_set(config_json, :path, :width) WHERE id = :id");
        if ($statement === false) {
            $logger->error('Could not prepare the column width migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::CATEGORY));
            return $db->lastErrorMsg();
        }
        $statement->bindValue(':path', '$[' . $index . '].width', SQLITE3_TEXT);
        $statement->bindValue(':width', $width, SQLITE3_TEXT);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $result = $statement->execute();
        $error = $result === false ? $db->lastErrorMsg() : null;
        if ($result !== false) {
            $result->finalize();
        }
        $statement->close();

        return $error;
    }
}
