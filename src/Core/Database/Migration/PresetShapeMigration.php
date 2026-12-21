<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * Rewrites every saved preset of a kind through a {@see PresetShapeChange}. A migration step for
 * one calls this and nothing else. A preset that the change leaves alone keeps its bytes.
 */
final class PresetShapeMigration
{
    private function __construct() {}

    /** @return Result<null> */
    public static function apply(PresetShapeChange $change, SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists('ui_presets', 'config_json')) {
            return Result::success('No presets to rewrite.', LogLevel::Debug)->withCategory($category);
        }
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the preset migration: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $rewritten = self::rewrite($change, $db, $logger);
        if (is_string($rewritten)) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not rewrite the saved ' . $change->kind() . ' presets: ' . $rewritten)->withCategory($category);
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the preset migration: ' . $error)->withCategory($category);
        }

        return Result::success(sprintf('Rewrote %s to version %d.', CountFormatter::withNoun($rewritten, $change->kind() . ' preset', $change->kind() . ' presets'), $change->version()))->withCategory($category);
    }

    /** Rewrites the presets and returns how many changed, or what went wrong. */
    private static function rewrite(PresetShapeChange $change, SqliteConnection $db, LoggerInterface $logger): int|string
    {
        // As hex, so one preset whose bytes are no text cannot keep the rest from being read.
        $found = $db->querySingle('SELECT json_group_array(json_array(hex(kind), id, hex(config_json))) FROM ui_presets');
        $presets = $found === false ? null : Json::decodeValue(Cast::toString($found), $jsonError);
        if (!is_array($presets)) {
            return $found === false ? $db->lastErrorMsg() : 'the saved presets could not be read';
        }
        $update = $db->prepare('UPDATE ui_presets SET config_json = :config WHERE id = :id');
        if ($update === false) {
            $error = $db->lastErrorMsg();
            $logger->error('Could not prepare the preset migration: ' . $error, LogCategory::forClass(self::class));

            return $error;
        }

        $rewritten = 0;
        foreach ($presets as $preset) {
            [$kind, $id, $hex] = (is_array($preset) ? array_values($preset) : []) + ['', 0, ''];
            if ($kind !== strtoupper(bin2hex($change->kind()))) {
                continue;
            }
            $config = Json::decodeValue((string) hex2bin(Cast::toString($hex)), $jsonError);
            if (!is_array($config)) {
                $logger->warning('Preset ' . Cast::toInt($id) . ' could not be read and keeps its earlier form.', LogCategory::forClass(self::class));
                continue;
            }
            $converted = $change->convert($config);
            if ($converted === $config) {
                continue;
            }
            $encoded = Json::encodeValue($converted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === null) {
                return 'preset ' . Cast::toInt($id) . ' could not be encoded';
            }
            $update->bindValue(':config', $encoded, SQLITE3_TEXT);
            $update->bindValue(':id', Cast::toInt($id), SQLITE3_INTEGER);
            $result = $update->execute();
            if ($result === false) {
                return $db->lastErrorMsg();
            }
            $result->finalize();
            $update->reset();
            $rewritten++;
        }
        $update->close();

        return $rewritten;
    }
}
