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
 * v251 to v252: the Media Table's Titles view is called Posters, as Sonarr, Radarr, and Lidarr call
 * the same grid of cards, so the stored names of its choices follow.
 *
 * The size of its cards, `ui.titles_card_size`, becomes `ui.posters_card_size`, and the column
 * preset it remembers, `media_table.last_titles_column_preset_id`, becomes
 * `media_table.last_posters_column_preset_id`. A row already under the new key wins, and the old row
 * goes either way, because `setting_key` is unique across deleted rows too. The view the table
 * opened in last, `media_table.last_view`, the view it opens with, `ui.default_view_mode`, and the
 * view a tag workspace opens in each hold `posters` where they held `titles`, so the table opens in
 * the view a person chose. A workspace whose stored settings are not valid JSON is left as it is.
 */
final class V252PostersView implements MigrationStep
{
    /** Each key the view's settings were stored under, and its new key. */
    public const array RENAMED_KEYS = [
        'ui.titles_card_size' => 'ui.posters_card_size',
        'media_table.last_titles_column_preset_id' => 'media_table.last_posters_column_preset_id',
    ];

    /** The settings whose value names a view of the Media Table. */
    public const array VIEW_KEYS = ['media_table.last_view', 'ui.default_view_mode'];

    /**
     * A setting as it is stored now, for one read from a settings file, which may be older than
     * this step: the key under its new name, and `posters` where a view setting holds `titles`.
     * A file written after this step holds neither, so its settings pass as they are.
     *
     * @return array{string, string}
     */
    public static function currentSetting(string $key, string $value): array
    {
        $key = self::RENAMED_KEYS[$key] ?? $key;

        return [$key, in_array($key, self::VIEW_KEYS, true) && $value === 'titles' ? 'posters' : $value];
    }

    public function targetVersion(): int
    {
        return 252;
    }

    public function describe(): string
    {
        return 'Storing the choices of the Media Table\'s Posters view, which was called Titles, under its new name';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $statements = [];
        if ($ddl->columnExists('app_settings', 'setting_key')) {
            foreach (self::RENAMED_KEYS as $old => $new) {
                $keys = [':old_key' => $old, ':new_key' => $new];
                $statements[] = [
                    "UPDATE app_settings SET setting_key = :new_key, updated_at = CURRENT_TIMESTAMP
                     WHERE setting_key = :old_key AND NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :new_key)",
                    $keys,
                ];
                $statements[] = ['DELETE FROM app_settings WHERE setting_key = :old_key', $keys];
            }
            foreach (self::VIEW_KEYS as $key) {
                $statements[] = [
                    "UPDATE app_settings SET setting_value = 'posters', updated_at = CURRENT_TIMESTAMP
                     WHERE setting_key = :key AND setting_value = 'titles'",
                    [':key' => $key],
                ];
            }
        }
        if ($ddl->columnExists('ui_presets', 'config_json')) {
            $statements[] = [
                "UPDATE ui_presets SET config_json = json_set(config_json, '$.view', 'posters'), updated_at = CURRENT_TIMESTAMP
                 WHERE kind = 'tag_workspace' AND json_valid(config_json) AND json_extract(config_json, '$.view') = 'titles'",
                [],
            ];
        }
        if ($statements === []) {
            return Result::success('No table holds a choice of the Posters view.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $changed = 0;
        foreach ($statements as [$sql, $bindings]) {
            $ran = $this->run($db, $sql, $bindings);
            if ($ran->isFailure()) {
                $db->exec('ROLLBACK');
                return $ran;
            }
            $changed += (int) $ran->getValue();
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Stored the choices of the Posters view under its new name, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('The Posters view keeps the choices of the Titles view.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs one statement and returns how many rows it changed.
     *
     * @param array<string, string> $bindings
     * @return Result<int>
     */
    private function run(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the Posters view migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not migrate the choices of the Posters view: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Migrated a choice of the Posters view.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
