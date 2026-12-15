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
 * v333 to v334: an Audio Review or Languages Overview column preset saved from its template and never
 * changed limits one column to a fixed width, as the templates now do.
 *
 * Auto widens Commercial Name to 460 pixels over a file with several audio tracks, and TMDB Spoken
 * Languages to 460 over one title with many languages, so each one has the width its usual values need.
 *
 * As in {@see V333ColumnWidthsLeftToAuto}, a preset is rewritten only when it has a name its template
 * had and its config is the one an install holds of that template after schema steps 275 to 333,
 * compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes, because
 * any other preset is one a person made or changed. Every other column and every other setting stays,
 * and so do the name and the description. A starter preset that follows its template is left to
 * {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V334TwoWideColumnsGetALimit implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /**
     * By each name a template had, the SHA-256 of the canonical text of the one config an install
     * holds of it, the column that gets a fixed width, and that width. Every version of the two
     * templates git history shipped ends as that config after schema steps 275 to 333.
     *
     * @var array<string, array{form: string, column: string, width: string}>
     */
    private const array SHIPPED_FORMS = [
        'Audio Review' => ['form' => 'd9a0e3a284c27535ff4f1f39d069731d3574e8c7e411c8858f4bf49861d37623', 'column' => 'audio.format_commercial_if_any', 'width' => '260px'],
        'Audio review' => ['form' => 'd9a0e3a284c27535ff4f1f39d069731d3574e8c7e411c8858f4bf49861d37623', 'column' => 'audio.format_commercial_if_any', 'width' => '260px'],
        'Languages Overview' => ['form' => '10b23860e47b3db2824f7e02fcc5e213a5918fee5473fc526b4c3869e50c5aaa', 'column' => 'themoviedb_title.spoken_languages', 'width' => '200px'],
    ];

    public function targetVersion(): int
    {
        return 334;
    }

    public function describe(): string
    {
        return 'Limiting two wide columns of the unchanged column presets saved from their templates';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin limiting the wide columns of the saved column presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the limited columns of the saved column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info($count === 1
                ? 'A column preset saved from its template limits its widest column as the template does, because nobody changed it.'
                : $count . ' column presets saved from their templates limit their widest column as the templates do, because nobody changed them.', $category);
        }

        return Result::success('The column presets saved from their templates have the templates\' widths, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged column preset saved from a template and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json, source_json FROM ui_presets WHERE kind = 'column' ORDER BY id",
            [],
            'Read the column presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $fixed = self::fixed(RowCast::string($row['name'] ?? null), $stored, RowCast::string($row['source_json'] ?? null));
            if ($fixed === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$fixed, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a column preset with its template\'s widths',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Limited the wide columns of the unchanged column presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config a preset takes, or null for a preset this step leaves as it is: one whose config is
     * not the form an install holds of its template, and a starter preset that follows its template.
     */
    private static function fixed(string $name, string $stored, string $source): ?string
    {
        $limit = self::SHIPPED_FORMS[$name] ?? null;
        if ($limit === null || self::isFollowingStarter($source)) {
            return null;
        }
        $columns = Json::decodeValue($stored, $problem);
        if (!is_array($columns) || hash('sha256', V313TemplateCopiesTakeTheirFixes::canonical('column', $columns)) !== $limit['form']) {
            return null;
        }
        foreach ($columns as $place => $column) {
            if (is_array($column) && ($column['key'] ?? null) === $limit['column']) {
                $column['width'] = $limit['width'];
                $columns[$place] = $column;
            }
        }

        return Json::encodeValue($columns, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }
}
