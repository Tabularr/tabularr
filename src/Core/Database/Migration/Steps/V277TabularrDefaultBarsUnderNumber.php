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
 * v276 to v277: an unchanged Tabularr Default draws its file size and bitrate bars under the
 * number, as the template now does.
 *
 * The three File Size bars and three Overall Bit Rate bars took the Behind Number form, with the
 * number in the `contrast` color so it read on the fill. They now take Under Number, a thin bar in
 * the full color under the number, and the number takes the row's own text color again, because it
 * sits on the row as the numbers beside it do. A new install copies the template into an ordinary
 * style preset once, so this step rewrites a style preset named Tabularr Default only when its
 * stored text is exactly one of the forms V265 leaves, because any other text means a person
 * changed it, and a person's preset is theirs. Every other style preset stays as it is.
 */
final class V277TabularrDefaultBarsUnderNumber implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    /**
     * The SHA-256 of each `config_json` an unchanged Tabularr Default holds at v276. These are the
     * three texts {@see V265TabularrDefaultLeavesTvdbRatingTmdb} writes from its three shipped
     * forms, the last of which is also what a new install saved from v265 on, because no step from
     * v266 to v276 changes the text of a Tabularr Default.
     */
    public const array SHIPPED_FORMS = [
        'dcccb7e9615fc008b116f1f3ce9b8794d5f5e699a8cc75ab24f554141ef94d9b',
        'c39a0801a5c2b85e0854dce3f5c4b4f0561eacfd9140b880499cd9ebf92e404f',
        'e1c2caf5c762b0e3a68d8248e998500dea50c71d8b59a6a98af73977ffe6b895',
    ];

    /** The rules whose bar moves under the number, by rule id. */
    public const array BARS = ['fsb_movie', 'fsb_series', 'fsb_album', 'bb_movie', 'bb_series', 'bb_album'];

    public function targetVersion(): int
    {
        return 277;
    }

    public function describe(): string
    {
        return 'Drawing the size and bitrate bars of an unchanged Tabularr Default under the number';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin moving the bars of Tabularr Default under the number: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit moving the bars of Tabularr Default under the number: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default draws its file size and bitrate bars under the number, in the row\'s own text color, because the template it was saved from now does.', $category);
        }

        return Result::success('Tabularr Default holds the bars of its template, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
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
            $moved = self::withBarsUnderNumber($stored);
            if ($moved === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$moved, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save Tabularr Default with its bars under the number',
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
     * The stored text with its six bars under the number when it is one of the shipped forms, and
     * null for any other text, which a person changed or which this step already rewrote.
     */
    private static function withBarsUnderNumber(string $stored): ?string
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
            if (!is_array($rule) || !in_array(RowCast::string($rule['id'] ?? null), self::BARS, true) || !is_array($display) || ($display['form'] ?? null) !== 'behind') {
                continue;
            }
            $display['form'] = 'under';
            $decoration['display'] = $display;
            $decoration['textColor'] = '';
            $rule['decoration'] = $decoration;
            $styles[$index] = $rule;
        }
        $config['styles'] = $styles;

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
