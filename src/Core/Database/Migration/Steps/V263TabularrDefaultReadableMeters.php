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
 * v262 to v263: an unchanged Tabularr Default lights the middle of its meters in `warning-icon`,
 * as the template now does.
 *
 * The completion meter and the match score meter run from red through amber to green, and the
 * palette's amber stands out too little on a white row, so the template's middle color is the
 * warning icon's deeper amber, which holds 3 to 1 there. A new install copies the template into an
 * ordinary style preset once, so this step rewrites a style preset named Tabularr Default only
 * when its stored text is exactly one of the forms V260 leaves, because any other text means a
 * person changed it, and a person's preset is theirs. Every other style preset stays as it is.
 */
final class V263TabularrDefaultReadableMeters implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    /**
     * The SHA-256 of each `config_json` an unchanged Tabularr Default holds at v262. These are the
     * three texts {@see V260TabularrDefaultStylesProviderFacts} writes from its three shipped forms,
     * the last of which is also what a new install saved at v260, v261, and v262, because V261
     * and V262 touch no style preset.
     */
    public const array SHIPPED_FORMS = [
        'd4af2c2e91ca8ed445dcc7d25a68a5de4a3f2c887563b89bf763802214211723',
        'cbf31f36c12cd360f62388e2dc505171d1062afa165686ea77e60813afd21883',
        '35cb0aa2c831d699cc7ece1dce33a6f5e9ba68931ca58827a5bf11ff10dc6dc9',
    ];

    /** The meter rules whose scale changes. */
    public const array METERS = ['cm', 'msm'];

    /** The scale each meter holds when nobody changed it. */
    public const array OLD_SCALE = ['style-red', 'style-amber', 'style-green'];

    /** The scale each meter takes. */
    public const array NEW_SCALE = ['style-red', 'warning-icon', 'style-green'];

    public function targetVersion(): int
    {
        return 263;
    }

    public function describe(): string
    {
        return 'Making the meters of an unchanged Tabularr Default easier to read';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin giving the meters of Tabularr Default their new color: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit giving the meters of Tabularr Default their new color: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default lights the middle of its meters in a deeper amber, because the template it was saved from now does.', $category);
        }

        return Result::success('Tabularr Default holds the meter colors of its template, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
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
            $recolored = self::withNewMeters($stored);
            if ($recolored === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$recolored, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save Tabularr Default with its new meter color',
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
     * The stored text with the new meter scale when it is one of the shipped forms, and null for
     * any other text, which a person changed or which this step already rewrote.
     */
    private static function withNewMeters(string $stored): ?string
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
            $decoration = is_array($rule) ? ($rule['decoration'] ?? null) : null;
            $display = is_array($decoration) ? ($decoration['display'] ?? null) : null;
            if (!is_array($display) || !in_array(RowCast::string($rule['id'] ?? null), self::METERS, true) || ($display['scale'] ?? null) !== self::OLD_SCALE) {
                continue;
            }
            $display['scale'] = self::NEW_SCALE;
            $decoration['display'] = $display;
            $rule['decoration'] = $decoration;
            $styles[$index] = $rule;
        }
        $config['styles'] = $styles;

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
