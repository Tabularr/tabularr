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
 * v255 to v256: an unchanged Tabularr Default takes the colors the template now has, which read
 * well in the light theme.
 *
 * The number on the File Size and Overall Bit Rate bars is written in the `contrast` color, black
 * in the light theme and white in the dark one, where it took the row's dark gray before. The
 * marks for forced tracks, commentary, interlacing, a variable frame rate, and a missing ID take
 * `warning-icon`, and the hearing-impaired mark takes `info`, because the palette's amber, orange,
 * and cyan are too pale for an icon on a white row. A new install copies the template into an
 * ordinary style preset once, so this step rewrites a style preset named Tabularr Default only when
 * its stored text is exactly one of the forms a new install saved, because any other text means a
 * person changed it, and a person's preset is theirs. Every other style preset stays as it is.
 */
final class V256TabularrDefaultReadableColors implements MigrationStep
{
    public const string PRESET_NAME = 'Tabularr Default';

    /**
     * The SHA-256 of each `config_json` an unchanged Tabularr Default holds at v255. These are the
     * three texts {@see V251TabularrDefaultLeavesFileTypeIcons} writes from its three shipped forms,
     * the last of which is also what a new install saved from v251 on, because no step from v252 to
     * v255 touches a style preset.
     */
    public const array SHIPPED_FORMS = [
        '71f9f782706375eb870e8d7f5637de574f605426996afa15f08d5dd3b3ce836b',
        'd2c75f42e6d89d3aeaf0d2ee19d9c0a9ec0d7858701b136cd26667547e635b5f',
        'db2dcde7024a914d8e28f86995e792eff3441098c687637c5467a3d5e77f2681',
    ];

    /**
     * The colors each rule changes, by rule id, as `[decoration key, color it held, color it takes]`.
     * A rule takes its new color only while it holds the old one.
     */
    public const array NEW_COLORS = [
        'fsb_movie' => ['textColor', '', 'contrast'],
        'fsb_series' => ['textColor', '', 'contrast'],
        'fsb_album' => ['textColor', '', 'contrast'],
        'bb_movie' => ['textColor', '', 'contrast'],
        'bb_series' => ['textColor', '', 'contrast'],
        'bb_album' => ['textColor', '', 'contrast'],
        'tf_forced_text' => ['iconColor', 'style-amber', 'warning-icon'],
        'tf_forced_audio' => ['iconColor', 'style-amber', 'warning-icon'],
        'tf_commentary' => ['iconColor', 'style-orange', 'warning-icon'],
        'tf_sdh' => ['iconColor', 'style-cyan', 'info'],
        'pr_interlace' => ['iconColor', 'style-orange', 'warning-icon'],
        'pr_vfr' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_tvdb_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_tmdb_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_imdb_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_tvmaze_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_musicbrainz_artist_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_musicbrainz_release_group_id' => ['iconColor', 'style-amber', 'warning-icon'],
        'mid_title_musicbrainz_release_id' => ['iconColor', 'style-amber', 'warning-icon'],
    ];

    public function targetVersion(): int
    {
        return 256;
    }

    public function describe(): string
    {
        return 'Making the bar numbers and the marks of an unchanged Tabularr Default easier to read';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin giving Tabularr Default its new colors: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit giving Tabularr Default its new colors: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $logger->info('Tabularr Default writes the number on a bar in black or white and draws its warning marks in stronger colors, because the template it was saved from now does.', $category);
        }

        return Result::success('Tabularr Default holds the colors of its template, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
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
            $recolored = self::withNewColors($stored);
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
                'Save Tabularr Default with its new colors',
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
     * The stored text with the new colors when it is one of the shipped forms, and null for any
     * other text, which a person changed or which this step already rewrote.
     */
    private static function withNewColors(string $stored): ?string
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
            $change = is_array($rule) ? (self::NEW_COLORS[RowCast::string($rule['id'] ?? null)] ?? null) : null;
            if (!is_array($decoration) || $change === null || ($decoration[$change[0]] ?? null) !== $change[1]) {
                continue;
            }
            $decoration[$change[0]] = $change[2];
            $rule['decoration'] = $decoration;
            $styles[$index] = $rule;
        }
        $config['styles'] = $styles;

        return Json::encodeValue($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
