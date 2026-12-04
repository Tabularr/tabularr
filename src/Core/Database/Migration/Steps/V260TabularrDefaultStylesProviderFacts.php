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
 * v259 to v260: an unchanged Tabularr Default styles the provider facts V259 keeps, as the template
 * now does.
 *
 * V259 gives each TMDB season and episode a rating and each TMDB and TheTVDB title its production
 * countries. The template's star rule names the two ratings after the TMDB title's rating, and its
 * country flag rule names each provider's production countries after its origin countries. A new
 * install copies the template into an ordinary style preset once, so this step rewrites a style
 * preset named Tabularr Default only when its stored text is exactly one of the forms V256 leaves,
 * because any other text means a person changed it, and a person's preset is theirs. Every other
 * style preset stays as it is.
 */
final class V260TabularrDefaultStylesProviderFacts implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    /**
     * The SHA-256 of each `config_json` an unchanged Tabularr Default holds at v259. These are the
     * three texts {@see V256TabularrDefaultReadableColors} writes from its three shipped forms, the
     * last of which is also what a new install saved from v256 to v259, because V257 to V259 touch
     * no style preset.
     */
    public const array SHIPPED_FORMS = [
        'f3b575f3e6285742244e6a9556b0e1b217ebed13abfe88caacbc2cf8faa47aa1',
        '067d523b0eb3168dabe39a26b5833e7f54d8c15fbb4c1ebdde574d5411234768',
        '6a8bbdd69abbbe3e107b96c717a0a0937d8de86984afecad03e6acd690b203c8',
    ];

    /**
     * The columns each rule takes, as `[rule id, [source, field] they follow, list of [source, field]]`:
     * the stars on a rating from 0 to 10, and the country flags.
     */
    public const array NEW_COLUMNS = [
        ['rs_10', ['themoviedb_title', 'rating_tmdb'], [['themoviedb_volume', 'rating_tmdb'], ['themoviedb_entry', 'rating_tmdb']]],
        ['country_flags', ['thetvdb_title', 'origin_countries'], [['thetvdb_title', 'production_countries']]],
        ['country_flags', ['themoviedb_title', 'origin_countries'], [['themoviedb_title', 'production_countries']]],
    ];

    public function targetVersion(): int
    {
        return 260;
    }

    public function describe(): string
    {
        return 'Giving an unchanged Tabularr Default the styles of the new provider facts';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin giving Tabularr Default its new columns: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit giving Tabularr Default its new columns: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default draws stars on a TMDB season\'s and episode\'s rating and flags on a title\'s production countries, because the template it was saved from now does.', $category);
        }

        return Result::success('Tabularr Default holds the columns of its template, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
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
            $styled = self::withNewColumns($stored);
            if ($styled === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$styled, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save Tabularr Default with its new columns',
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
     * The stored text with each rule's new columns after the column they follow when it is one of
     * the shipped forms, and null for any other text, which a person changed or which this step
     * already rewrote.
     */
    private static function withNewColumns(string $stored): ?string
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
            if (!is_array($rule) || !is_array($rule['columns'] ?? null)) {
                continue;
            }
            $id = RowCast::string($rule['id'] ?? null);
            $columns = [];
            foreach ($rule['columns'] as $column) {
                $columns[] = $column;
                $at = is_array($column) ? [$column['source'] ?? null, $column['field'] ?? null] : null;
                foreach (self::NEW_COLUMNS as [$ruleId, $after, $added]) {
                    if ($ruleId !== $id || $at !== $after) {
                        continue;
                    }
                    foreach ($added as [$source, $field]) {
                        $columns[] = ['source' => $source, 'field' => $field];
                    }
                }
            }
            $rule['columns'] = $columns;
            $styles[$index] = $rule;
        }
        $config['styles'] = $styles;

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
