<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v95 to v96: the last main-database names outside the schema naming standard.
 *
 * `media_title_tags.source_type` becomes `source_kind`, `ui_presets.type` becomes `kind`, and
 * `tag_push_outbox` becomes `tag_pushes`. Each is a rename in place, so every row and every
 * stored value stays as it is. The indexes that carried an old name are recreated under the
 * new one, and each keeps its `sqlite_stat1` row. See
 * docs/DATABASE.md "Schema and migrations".
 */
final class V96RemainingSchemaNames implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** @var array<string, string> retired index name to its replacement's CREATE statement */
    public const array INDEXES = [
        'idx_ui_presets_type_hidden'  => 'CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_hidden  ON ui_presets(kind, is_hidden)',
        'idx_ui_presets_type_default' => 'CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_default ON ui_presets(kind, is_default)',
        'idx_ui_presets_type_system'  => 'CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_system  ON ui_presets(kind, is_system)',
        'idx_tag_push_outbox_ready'   => 'CREATE INDEX IF NOT EXISTS idx_tag_pushes_ready ON tag_pushes(available_at, mapping_id)',
    ];

    /** @var array<string, array{0: string, 1: string}> retired index name to its replacement's table and name */
    private const array REPLACEMENTS = [
        'idx_ui_presets_type_hidden'  => ['ui_presets', 'idx_ui_presets_kind_hidden'],
        'idx_ui_presets_type_default' => ['ui_presets', 'idx_ui_presets_kind_default'],
        'idx_ui_presets_type_system'  => ['ui_presets', 'idx_ui_presets_kind_system'],
        'idx_tag_push_outbox_ready'   => ['tag_pushes', 'idx_tag_pushes_ready'],
    ];

    public function targetVersion(): int
    {
        return 96;
    }

    public function describe(): string
    {
        return 'Renaming the title tag source, the preset kind, and the tag push table';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->renameColumnIfExists('media_title_tags', 'source_type', 'source_kind');
        $ddl->renameColumnIfExists('ui_presets', 'type', 'kind');
        $ddl->renameTableIfExists('tag_push_outbox', 'tag_pushes');

        $renamed = $ddl->columnExists('media_title_tags', 'source_kind')
            && $ddl->columnExists('ui_presets', 'kind')
            && $ddl->columnExists('tag_pushes', 'operation');
        if (!$renamed) {
            return Result::databaseFailure('Could not rename the remaining schema names: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statistics = $this->retiredIndexStatistics($db);
        foreach (self::INDEXES as $retired => $create) {
            /* sql-identifier: a literal CREATE INDEX statement from the constant above */
            if (!$db->exec('DROP INDEX IF EXISTS ' . SqlIdentifier::quote($retired)) || !$db->exec($create)) {
                return Result::databaseFailure('Could not recreate the index replacing ' . $retired . ': ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        $carried = $this->carryStatistics($db, $statistics);
        if ($carried->isFailure()) {
            return $carried;
        }

        return Result::success('Remaining schema names renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The `sqlite_stat1` row of each retired index, read before `DROP INDEX` deletes it. Its
     * replacement indexes the same columns under their new names, so the row stays true.
     *
     * @return array<string, string> retired index name to its stat
     */
    private function retiredIndexStatistics(SqliteConnection $db): array
    {
        if (!$this->hasStatistics($db)) {
            return [];
        }
        // The names are this step's constants, so they are written into the statement.
        $json = $db->querySingle("SELECT COALESCE(json_group_object(idx, stat), '{}') FROM sqlite_stat1 WHERE idx IN ('"
            . implode("', '", array_keys(self::REPLACEMENTS)) . "')");
        $rows = is_string($json) ? json_decode($json, true) : null;

        $statistics = [];
        foreach (is_array($rows) ? $rows : [] as $retired => $stat) {
            if (is_string($retired) && is_string($stat)) {
                $statistics[$retired] = $stat;
            }
        }

        return $statistics;
    }

    /**
     * Writes each retired index's statistics back under its replacement, and moves the rows of
     * `tag_push_outbox` to `tag_pushes`, because `ALTER TABLE ... RENAME TO` leaves them under
     * the old name. Without them the planner treats these indexes as unanalyzed until the
     * weekly optimize runs ANALYZE.
     *
     * @param array<string, string> $statistics retired index name to its stat
     * @return Result<null>
     */
    private function carryStatistics(SqliteConnection $db, array $statistics): Result
    {
        if (!$this->hasStatistics($db)) {
            return Result::success('No statistics table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $moved = $db->exec("UPDATE sqlite_stat1
               SET tbl = 'tag_pushes', idx = replace(idx, 'sqlite_autoindex_tag_push_outbox_', 'sqlite_autoindex_tag_pushes_')
             WHERE tbl = 'tag_push_outbox'");
        $delete = $db->prepare('DELETE FROM sqlite_stat1 WHERE idx = :idx');
        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if (!$moved || $delete === false || $insert === false) {
            return Result::databaseFailure('Could not carry the index statistics: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ($statistics as $retired => $stat) {
            [$table, $index] = self::REPLACEMENTS[$retired];
            $delete->reset();
            $delete->bindValue(':idx', $index, SQLITE3_TEXT);
            $insert->reset();
            $insert->bindValue(':tbl', $table, SQLITE3_TEXT);
            $insert->bindValue(':idx', $index, SQLITE3_TEXT);
            $insert->bindValue(':stat', $stat, SQLITE3_TEXT);
            if ($delete->execute() === false || $insert->execute() === false) {
                $delete->close();
                $insert->close();
                return Result::databaseFailure('Could not carry the statistics of ' . $index . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $delete->close();
        $insert->close();

        return Result::success('Statistics carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    private function hasStatistics(SqliteConnection $db): bool
    {
        return $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") === 1;
    }
}
