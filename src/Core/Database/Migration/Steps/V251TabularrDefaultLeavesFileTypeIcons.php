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
 * v250 to v251: the File Type Icons rule leaves a Tabularr Default that nobody has changed.
 *
 * The Tabularr Default template no longer holds the rule with the id `fti`, which puts a file
 * type's icon before every file name, but a new install copies the template into an ordinary
 * style preset once, so an install made before then keeps the rule. This step takes the rule
 * out of a style preset named Tabularr Default only when its stored text is exactly one of the
 * forms a new install saved, because any other text means a person changed it, and a person's
 * preset is theirs. Every other style preset, Essentials included, stays as it is, and the File
 * Type Icons template still offers the rule.
 */
final class V251TabularrDefaultLeavesFileTypeIcons implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    public const string RULE_ID = 'fti';

    /**
     * The SHA-256 of each `config_json` a new install saved for Tabularr Default while the
     * template held the rule, as the update leaves it at v250. The template held the rule in
     * three versions, and each hash is the text the starter seeder of that version saved,
     * brought forward by every step up to v250. The test fixtures under
     * tests/Fixtures/Styles/TabularrDefaultWithFileTypeIcons/ hold the three texts.
     */
    public const array SHIPPED_FORMS = [
        '0fb1560f98ce77070dae9d041f895c5ca8a3ed8a46951c8a714345cf2a6a7523',
        '6f3cbe59ae2906bd7a0aebfe3f91ff11f267eeb90b1d9f87e7262d1d0fac1375',
        '999350a132092a3d657f44b8f8e33bca18d5ac6542d5f2fabd3169b4f05c3925',
    ];

    public function targetVersion(): int
    {
        return 251;
    }

    public function describe(): string
    {
        return 'Taking the File Type Icons rule out of an unchanged Tabularr Default';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin taking File Type Icons out of Tabularr Default: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit taking File Type Icons out of Tabularr Default: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default no longer puts an icon before every file name, because the template it was saved from no longer does.', $category);
        }

        return Result::success('Tabularr Default holds no File Type Icons rule it did not choose.', LogLevel::Debug)->withCategory($category);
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
            $kept = self::withoutTheRule($stored);
            if ($kept === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$kept, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save Tabularr Default without File Type Icons',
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
     * The stored text without the rule when it is one of the shipped forms, and null for any
     * other text, which a person changed or which this step already rewrote.
     */
    private static function withoutTheRule(string $stored): ?string
    {
        if (!in_array(hash('sha256', $stored), self::SHIPPED_FORMS, true)) {
            return null;
        }
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !is_array($config['styles'] ?? null)) {
            return null;
        }
        $config['styles'] = array_values(array_filter(
            $config['styles'],
            static fn(mixed $rule): bool => !is_array($rule) || ($rule['id'] ?? null) !== self::RULE_ID,
        ));

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
