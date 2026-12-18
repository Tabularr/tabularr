<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v264 to v265: an unchanged Tabularr Default no longer names TheTVDB's Rating TMDB, as the
 * template no longer does.
 *
 * TheTVDB gives no TMDB rating and no collection, so the TheTVDB Title group leaves both fields
 * out, and a style column that names one is a column this version does not know, which the Style
 * Preset Builder would report each time a person opens the preset. A new install copies the
 * template into an ordinary style preset once, so this step rewrites a style preset named Tabularr
 * Default only when its stored text is exactly one of the forms V263 leaves, because any other
 * text means a person changed it, and a person's preset is theirs. Every other style preset stays
 * as it is.
 */
final class V265TabularrDefaultLeavesTvdbRatingTmdb implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    /**
     * The SHA-256 of each `config_json` an unchanged Tabularr Default holds at v264. These are the
     * three texts {@see V263TabularrDefaultReadableMeters} writes from its three shipped forms, the
     * last of which is also what a new install saved at v263 and v264, because V264 touches no
     * style preset.
     */
    public const array SHIPPED_FORMS = [
        '560f19a9627ced7d2cad85c2281702e992c5daad1aa46544b261326c4ae0df66',
        'f49b5770b381ea67f4c9aaf77ea30f672627e8987d435cc690f2336d69e27be9',
        '1edd51f29e6960b8b680944dfa6fe25c159fbbb5abb1abafe6a7d833b8c67ce1',
    ];

    /** The columns, as `source.field`, that no group of this version offers any more. */
    public const array GONE_COLUMNS = ['thetvdb_title.rating_tmdb', 'thetvdb_title.collection'];

    public function targetVersion(): int
    {
        return 265;
    }

    public function describe(): string
    {
        return 'Taking a TVDB rating that TVDB never gives out of an unchanged Tabularr Default';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin taking the TVDB rating out of Tabularr Default: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit taking the TVDB rating out of Tabularr Default: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default no longer names a TMDB rating of TVDB, because TVDB gives none and the template it was saved from no longer names it.', $category);
        }

        return Result::success('Tabularr Default names only the columns this version offers, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged Tabularr Default and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, config_json FROM ui_presets WHERE kind = 'style' AND name = :name ORDER BY id",
            [':name' => [self::PRESET_NAME, SQLITE3_TEXT]],
            'Read the Tabularr Default style presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $rewritten = self::withoutGoneColumns($stored);
            if ($rewritten === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$rewritten, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save Tabularr Default without the TVDB rating',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Rewrote the unchanged Tabularr Default presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The stored text without the gone columns when it is one of the shipped forms, and null for
     * any other text, which a person changed or which this step already rewrote.
     */
    private static function withoutGoneColumns(string $stored): ?string
    {
        if (!in_array(hash('sha256', $stored), self::SHIPPED_FORMS, true)) {
            return null;
        }
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !is_array($config['styles'] ?? null)) {
            return null;
        }
        $styles = $config['styles'];
        foreach ($styles as $index => $rule) {
            $columns = is_array($rule) ? ($rule['columns'] ?? null) : null;
            if (!is_array($columns)) {
                continue;
            }
            $kept = array_values(array_filter(
                $columns,
                static fn(mixed $column): bool => !is_array($column)
                    || !in_array(RowCast::string($column['source'] ?? null) . '.' . RowCast::string($column['field'] ?? null), self::GONE_COLUMNS, true),
            ));
            if (count($kept) !== count($columns)) {
                $rule['columns'] = $kept;
                $styles[$index] = $rule;
            }
        }
        $config['styles'] = $styles;

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
