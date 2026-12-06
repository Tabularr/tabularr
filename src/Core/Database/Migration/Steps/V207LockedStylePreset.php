<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v206 to v207: no style preset is built in.
 *
 * Up to v206 an install held a locked style preset named Default with no styles. It is deleted,
 * and a saved choice that named it keeps its other styles, or is None when it named no other.
 * One that holds styles becomes an ordinary preset. It is hidden, because All Styles left it
 * out, and a choice that names it keeps it on.
 */
final class V207LockedStylePreset implements MigrationStep
{
    /**
     * The settings that name style presets by id, with the value each holds for no styles.
     *
     * @var array<string, string>
     */
    private const array SELECTIONS = [
        'ui.default_style_presets' => '__none__',
        'media_table.last_style_preset_ids' => '',
    ];

    public function targetVersion(): int
    {
        return 207;
    }

    public function describe(): string
    {
        return 'Removing the locked style preset';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin removing the locked style preset: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $error = $this->rewrite(new SqliteStatementRunner($db, $logger), $logger, $category);
        if ($error !== null) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not remove the locked style preset: ' . $error)->withCategory($category);
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit removing the locked style preset: ' . $error)->withCategory($category);
        }

        return Result::success('No style preset is locked.', LogLevel::Debug)->withCategory($category);
    }

    /** The first database error, or null. */
    private function rewrite(SqliteStatementRunner $runner, LoggerInterface $logger, string $category): ?string
    {
        $read = $runner->fetchAll("SELECT id, name, is_system, config_json FROM ui_presets WHERE kind = 'style' ORDER BY id", [], 'Read the style presets', $category);
        if ($read->isFailure()) {
            return $read->getMessage();
        }
        $removed = [];
        $kept = [];
        $names = [];
        foreach ($read->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $name = RowCast::string($row['name'] ?? null);
            if (RowCast::int($row['is_system'] ?? null) !== 1) {
                $names[mb_strtolower($name)] = true;
            } elseif (self::holdsNothing(RowCast::string($row['config_json'] ?? null))) {
                $removed[] = $id;
            } else {
                $kept[$id] = $name;
            }
        }

        foreach ($kept as $id => $name) {
            $free = self::freeName($name, $names);
            $names[mb_strtolower($free)] = true;
            $saved = $runner->execute(
                'UPDATE ui_presets SET is_system = 0, is_hidden = 1, name = :name WHERE id = :id',
                [':name' => [$free, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                'Unlock a style preset',
                $category,
            );
            if ($saved->isFailure()) {
                return $saved->getMessage();
            }
            $logger->info('The locked style preset "' . LogText::name($name) . '" holds styles, so it is now the hidden preset "' . $free . '".', $category);
        }

        foreach ($removed as $id) {
            $deleted = $runner->execute('DELETE FROM ui_presets WHERE id = :id', [':id' => [$id, SQLITE3_INTEGER]], 'Delete the locked style preset', $category);
            if ($deleted->isFailure()) {
                return $deleted->getMessage();
            }
        }
        if ($removed === []) {
            return null;
        }
        $logger->info('The locked style preset with no styles is gone.', $category);
        $ids = array_map(strval(...), $removed);

        return $this->dropFromSettings($runner, $ids, $category) ?? $this->dropFromWorkspaces($runner, $ids, $category);
    }

    /**
     * @param list<string> $removed
     */
    private function dropFromSettings(SqliteStatementRunner $runner, array $removed, string $category): ?string
    {
        foreach (self::SELECTIONS as $key => $none) {
            $read = $runner->fetchOne('SELECT setting_value FROM app_settings WHERE setting_key = :key', [':key' => [$key, SQLITE3_TEXT]], 'Read a style choice', $category);
            if ($read->isFailure()) {
                return $read->getMessage();
            }
            $value = RowCast::string(($read->getValue() ?? [])['setting_value'] ?? null);
            $ids = array_map(trim(...), explode(',', $value));
            $left = array_values(array_diff($ids, $removed));
            if ($left === $ids) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE app_settings SET setting_value = :value WHERE setting_key = :key',
                [':value' => [$left === [] ? $none : implode(',', $left), SQLITE3_TEXT], ':key' => [$key, SQLITE3_TEXT]],
                'Save a style choice',
                $category,
            );
            if ($saved->isFailure()) {
                return $saved->getMessage();
            }
        }

        return null;
    }

    /**
     * @param list<string> $removed
     */
    private function dropFromWorkspaces(SqliteStatementRunner $runner, array $removed, string $category): ?string
    {
        $read = $runner->fetchAll("SELECT id, config_json FROM ui_presets WHERE kind = 'tag_workspace' ORDER BY id", [], 'Read the tag workspaces', $category);
        if ($read->isFailure()) {
            return $read->getMessage();
        }
        foreach ($read->getValue() as $row) {
            $config = Json::decodeValue(RowCast::string($row['config_json'] ?? null), $problem);
            if (!is_array($config) || !is_array($config['style_preset_ids'] ?? null)) {
                continue;
            }
            $ids = $config['style_preset_ids'];
            $left = array_values(array_filter($ids, static fn(mixed $id): bool => !is_scalar($id) || !in_array(trim((string) $id), $removed, true)));
            if (count($left) === count($ids)) {
                continue;
            }
            $config['style_preset_ids'] = $left;
            $encoded = Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $id = RowCast::int($row['id'] ?? null);
            if ($encoded === null) {
                return 'tag workspace ' . $id . ' could not be encoded';
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config WHERE id = :id',
                [':config' => [$encoded, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                'Save a tag workspace',
                $category,
            );
            if ($saved->isFailure()) {
                return $saved->getMessage();
            }
        }

        return null;
    }

    /** Whether a preset's config holds nothing but a version. One that cannot be read is kept. */
    private static function holdsNothing(string $configJson): bool
    {
        $config = Json::decodeValue($configJson, $problem);

        return is_array($config) && ($config['styles'] ?? []) === [] && array_diff(array_keys($config), ['version', 'styles']) === [];
    }

    /**
     * @param array<string, bool> $taken the names in lower case
     */
    private static function freeName(string $name, array $taken): string
    {
        $free = $name;
        for ($suffix = 1; isset($taken[mb_strtolower($free)]); $suffix++) {
            $free = $name . ' (' . $suffix . ')';
        }

        return $free;
    }
}
