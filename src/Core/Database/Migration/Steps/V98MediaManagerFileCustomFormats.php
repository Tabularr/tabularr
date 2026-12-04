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
 * v97 to v98: a file's custom formats move from `mediamanager_files.custom_formats_json` into
 * the `mediamanager_file_custom_formats` join table.
 *
 * Each JSON id becomes a row naming the `servarr_custom_formats` row of the file's connection,
 * with its list position, so a one-format filter seeks an index instead of reading all
 * 630,000 file rows of the reference library. An id with no `servarr_custom_formats` row
 * cannot be named, so it is dropped and counted in the log. The next media manager sync
 * writes the format before the file, so it returns then. A row whose file or connection is
 * gone is dropped too, as V92 does.
 *
 * `mediamanager_files` is rebuilt without the column, because `DROP COLUMN` leaves every page
 * of the table in place. The rebuild carries the AUTOINCREMENT sequence and the table's
 * `sqlite_stat1` rows, and the join table is created after it, so dropping the old table
 * cascades into nothing. One `BEGIN IMMEDIATE` transaction covers the step. See
 * docs/DATABASE.md "Schema and migrations", session 5D.
 */
final class V98MediaManagerFileCustomFormats implements MigrationStep
{
    private const string CATEGORY = self::class;

    private const string FILES_DDL = 'CREATE TABLE mediamanager_files_v98 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_file_id TEXT NOT NULL,
                remote_added_at TEXT,
                release_group TEXT,
                languages_json TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                edition TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )';

    private const string FILES_COLUMNS = 'id, media_file_id, connection_id, service, remote_file_id, remote_added_at,'
        . ' release_group, languages_json, quality_name, quality_source, quality_resolution,'
        . ' custom_format_score, quality_cutoff_not_met, edition, created_at, updated_at';

    /** @var list<string> */
    private const array FILES_INDEXES = [
        'CREATE UNIQUE INDEX idx_mediamanager_files_media_file_id ON mediamanager_files(media_file_id)',
        'CREATE INDEX idx_mediamanager_files_remote_file_id ON mediamanager_files(remote_file_id)',
    ];

    private const string LINKS_DDL = 'CREATE TABLE mediamanager_file_custom_formats (
                mediamanager_file_id INTEGER NOT NULL,
                servarr_custom_format_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (mediamanager_file_id, servarr_custom_format_id),
                FOREIGN KEY(mediamanager_file_id) REFERENCES mediamanager_files(id) ON DELETE CASCADE,
                FOREIGN KEY(servarr_custom_format_id) REFERENCES servarr_custom_formats(id) ON DELETE CASCADE
            )';

    private const string LINKS_INDEX = 'CREATE INDEX idx_mediamanager_file_custom_formats_format'
        . ' ON mediamanager_file_custom_formats(servarr_custom_format_id, mediamanager_file_id)';

    /** Every id of every valid list, with the lookup row it names when one exists. */
    private const string IDS_SQL = 'SELECT f.id AS mediamanager_file_id, s.id AS servarr_custom_format_id,'
        . ' CAST(j.key AS INTEGER) + 1 AS position'
        . ' FROM mediamanager_files f'
        . " JOIN json_each(CASE WHEN json_valid(f.custom_formats_json) THEN f.custom_formats_json ELSE '[]' END) j"
        . ' LEFT JOIN servarr_custom_formats s ON s.connection_id = f.connection_id AND s.custom_format_id = j.value';

    public function targetVersion(): int
    {
        return 98;
    }

    public function describe(): string
    {
        return 'Moving each file\'s custom formats into the mediamanager_file_custom_formats join table';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('mediamanager_files', 'custom_formats_json')) {
            return Result::success('Custom formats already moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $moved = $this->move($db);
        if ($moved->isFailure()) {
            $db->exec('ROLLBACK');
            return $moved;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info($moved->getValue(), LogCategory::forClass(self::CATEGORY));

        return Result::success('Custom formats moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Stages the rows, rebuilds `mediamanager_files`, fills the join table and returns the
     * summary line for the log.
     *
     * @return Result<string>
     */
    private function move(SqliteConnection $db): Result
    {
        $hasStatistics = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") === 1;
        $statistics = $hasStatistics
            ? $db->querySingle("SELECT COALESCE(json_group_array(json_array(idx, stat)), '[]') FROM sqlite_stat1 WHERE tbl = 'mediamanager_files'")
            : '[]';
        if (!is_string($statistics)) {
            return Result::databaseFailure('Could not read the statistics of mediamanager_files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $staged = $db->exec(
            'CREATE TEMP TABLE v98_custom_formats AS SELECT mediamanager_file_id, servarr_custom_format_id, MIN(position) AS position'
            . ' FROM (' . self::IDS_SQL . ') WHERE servarr_custom_format_id IS NOT NULL'
            . ' GROUP BY mediamanager_file_id, servarr_custom_format_id',
        );
        if ($staged === false) {
            return Result::databaseFailure('Could not stage the custom formats: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $ids = $db->querySingle('SELECT COUNT(*) FROM (' . self::IDS_SQL . ')');
        $unnamed = $db->querySingle('SELECT COUNT(*) FROM (' . self::IDS_SQL . ') WHERE servarr_custom_format_id IS NULL');
        $invalid = $db->querySingle('SELECT COUNT(*) FROM mediamanager_files WHERE custom_formats_json IS NOT NULL AND NOT json_valid(custom_formats_json)');
        $files = $db->querySingle('SELECT COUNT(*) FROM mediamanager_files');
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'mediamanager_files'");
        if (!is_int($ids) || !is_int($unnamed) || !is_int($invalid) || !is_int($files)) {
            return Result::databaseFailure('Could not count the custom formats: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rebuilt = $db->exec(self::FILES_DDL)
            && $db->exec('/* plan-audit-allow */ INSERT INTO mediamanager_files_v98 (' . self::FILES_COLUMNS . ')'
                . ' SELECT ' . self::FILES_COLUMNS . ' FROM mediamanager_files f'
                . ' WHERE EXISTS (SELECT 1 FROM media_files p WHERE p.id = f.media_file_id)'
                . ' AND EXISTS (SELECT 1 FROM connections p WHERE p.id = f.connection_id)')
            && $db->exec('DROP TABLE mediamanager_files')
            && $db->exec('ALTER TABLE mediamanager_files_v98 RENAME TO mediamanager_files');
        if (!$rebuilt) {
            return Result::databaseFailure('Could not rebuild mediamanager_files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (is_int($sequence)) {
            $carried = $db->exec("INSERT INTO sqlite_sequence (name, seq) SELECT 'mediamanager_files', 0"
                    . " WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'mediamanager_files')")
                && $db->exec('UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = 'mediamanager_files'");
            if (!$carried) {
                return Result::databaseFailure('Could not carry the sequence of mediamanager_files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        foreach (self::FILES_INDEXES as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not index mediamanager_files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        $linked = $db->exec(self::LINKS_DDL)
            && $db->exec('/* plan-audit-allow */ INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, servarr_custom_format_id, position)'
                . ' SELECT mediamanager_file_id, servarr_custom_format_id, position FROM temp.v98_custom_formats'
                . ' WHERE mediamanager_file_id IN (SELECT id FROM mediamanager_files)'
                . ' ORDER BY mediamanager_file_id, servarr_custom_format_id')
            && $db->exec(self::LINKS_INDEX)
            && $db->exec('DROP TABLE temp.v98_custom_formats');
        if (!$linked) {
            return Result::databaseFailure('Could not fill mediamanager_file_custom_formats: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $restored = $this->restoreStatistics($db, $statistics);
        if ($restored->isFailure()) {
            return $restored;
        }
        if ($hasStatistics && $db->exec('ANALYZE mediamanager_file_custom_formats') === false) {
            return Result::databaseFailure('Could not analyze mediamanager_file_custom_formats: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rows = $db->querySingle('SELECT COUNT(*) FROM mediamanager_file_custom_formats');
        $kept = $db->querySingle('SELECT COUNT(*) FROM mediamanager_files');

        return Result::successWithString(sprintf(
            'Moved %d custom format IDs into %d mediamanager_file_custom_formats rows, and kept %d of %d mediamanager_files rows. Dropped %d IDs with no servarr_custom_formats row and %d lists that were not JSON.',
            $ids,
            is_int($rows) ? $rows : 0,
            is_int($kept) ? $kept : 0,
            $files,
            $unnamed,
            $invalid,
        ), 'Custom formats moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Writes back the statistics `DROP TABLE` deleted. Both indexes are rebuilt under the same
     * names on the same columns, so a row still describes its index. A row naming an index
     * the table no longer has is left out.
     *
     * @return Result<null>
     */
    private function restoreStatistics(SqliteConnection $db, string $json): Result
    {
        $rows = json_decode($json, true);
        if (!is_array($rows) || $rows === []) {
            return Result::success('No statistics to carry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $insert = $db->prepare(
            "INSERT INTO sqlite_stat1 (tbl, idx, stat) SELECT 'mediamanager_files', :idx, :stat"
            . " WHERE :idx IS NULL OR EXISTS (SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediamanager_files' AND name = :idx)",
        );
        if ($insert === false) {
            return Result::databaseFailure('Could not prepare the statistics copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($rows as $row) {
            $index = is_array($row) && is_string($row[0] ?? null) ? $row[0] : null;
            $stat = is_array($row) && is_string($row[1] ?? null) ? $row[1] : '';
            $insert->reset();
            $insert->bindValue(':idx', $index, $index === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->bindValue(':stat', $stat, SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $insert->close();
                return Result::databaseFailure('Could not copy the statistics of mediamanager_files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $insert->close();

        return Result::success('Statistics carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
