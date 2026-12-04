<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v213 to v214: the tables that hold what NFO files say, which arrive empty.
 *
 * `media_title_names` is rebuilt with every row and id, because a name from an NFO file has no
 * connection and SQLite changes a column's NOT NULL by a rebuild alone. Its search index keeps its
 * rows, which name the ids, and the rebuild makes the triggers that keep it again.
 */
final class V214NfoTables implements MigrationStep
{
    private const string NAME_COLUMNS = 'id, media_title_id, connection_id, kind, language, name, name_normalized';

    public function targetVersion(): int
    {
        return 214;
    }

    public function describe(): string
    {
        return 'Adding the tables for NFO files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (NfoSchema::ddl() as $sql) {
            /* sql-identifier: NfoSchema::ddl() returns only application-owned literal DDL */
            if ($db->exec($sql) === false) {
                return self::failure('Could not add the NFO tables: ' . $db->lastErrorMsg());
            }
        }
        if ($db->querySingle("SELECT \"notnull\" FROM pragma_table_info('media_title_names') WHERE name = 'connection_id'") !== 1) {
            return Result::success('NFO tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $rebuilt = $this->rebuildTitleNames($db);
        if ($rebuilt->isFailure()) {
            $db->exec('ROLLBACK');

            return $rebuilt;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('NFO tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private function rebuildTitleNames(SqliteConnection $db): Result
    {
        $before = $db->querySingle('SELECT COUNT(*) FROM media_title_names');
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_title_names'");
        $analyzed = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") === 1;
        $triggers = array_values(array_filter(
            GeneralSearchIndexSchema::ddl(),
            static fn(string $sql): bool => str_contains($sql, 'CREATE TRIGGER') && str_contains($sql, ' ON media_title_names '),
        ));

        $statements = [
            ...($analyzed ? [
                'DROP TABLE IF EXISTS temp.v214_statistics',
                "CREATE TEMP TABLE v214_statistics AS SELECT tbl, idx, stat FROM sqlite_stat1 WHERE tbl = 'media_title_names'",
            ] : []),
            'DROP TABLE IF EXISTS media_title_names_v214',
            CurrentSchema::titleNamesDdl('media_title_names_v214'),
            '/* plan-audit-allow */ INSERT INTO media_title_names_v214 (' . self::NAME_COLUMNS . ') SELECT ' . self::NAME_COLUMNS . ' FROM media_title_names',
            'DROP TABLE media_title_names',
            'ALTER TABLE media_title_names_v214 RENAME TO media_title_names',
            ...CurrentSchema::TITLE_NAME_INDEXES,
            ...$triggers,
            ...($analyzed ? [
                'INSERT INTO sqlite_stat1 (tbl, idx, stat) SELECT tbl, idx, stat FROM temp.v214_statistics',
                'DROP TABLE temp.v214_statistics',
            ] : []),
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: literal DDL from this class and the schema classes' own constants */
            if ($db->exec($sql) === false) {
                return self::failure('Could not rebuild media_title_names: ' . $db->lastErrorMsg());
            }
        }
        if (is_int($sequence)) {
            $kept = $db->exec(
                "INSERT INTO sqlite_sequence (name, seq) SELECT 'media_title_names', 0
                  WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'media_title_names')",
            ) && $db->exec('UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = 'media_title_names'");
            if (!$kept) {
                return self::failure('Could not keep the media_title_names sequence: ' . $db->lastErrorMsg());
            }
        }
        if (!is_int($before) || $db->querySingle('SELECT COUNT(*) FROM media_title_names') !== $before) {
            return self::failure('The media_title_names rebuild did not keep every row.');
        }

        return Result::success('media_title_names rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
