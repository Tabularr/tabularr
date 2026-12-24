<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\MainConnection;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Utils\RowCast;

/**
 * The tables of {@see CurrentSchema} that get columns after they are made, each written whole.
 *
 * SQLite reads every table, index, and trigger of a database again for each column that is added
 * to one of its tables. An empty database has no rows to keep, so nothing needs a column added
 * later, but the current shape says most columns that way, because a database that exists needs
 * them so. With 170 such columns that took about nine tenths of the time of a new database.
 *
 * So the shape is drafted first, in memory. The draft makes the tables and nothing else, and adds
 * a column to a table in a database that holds only that table, which costs almost nothing. What
 * SQLite then says of the table is the statement that makes it with every column, in the same
 * order and the same words. {@see CurrentSchema::create()} runs those statements before the rest,
 * which then finds each column there.
 */
final class SchemaDraft extends SqliteConnection implements MainConnection
{
    /** @var array<string, SqliteConnection> a database for each table a column was added to, by its name */
    private array $alone = [];

    /** @var list<string>|null */
    private static ?array $statements = null;

    private function __construct()
    {
        parent::__construct(':memory:');
    }

    /**
     * The statements that make each of those tables whole. The current shape is the code's own, so
     * a process drafts it once.
     *
     * @return list<string>
     */
    public static function wholeTables(SchemaDdlOperations $ddl): array
    {
        if (self::$statements === null) {
            $draft = new self();
            new CurrentSchema($draft, $ddl->on($draft))->ensure();
            self::$statements = [];
            foreach ($draft->alone as $name => $table) {
                self::$statements[] = (string) preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', self::tablesOf($table)[$name] ?? '');
                $table->close();
            }
            $draft->close();
        }

        return self::$statements;
    }

    #[\Override]
    public function getDb(): SqliteConnection
    {
        return $this;
    }

    /** Makes a table, adds a column to a table on its own, and passes by an index, a trigger, or a row, which hold no column. */
    #[\Override]
    public function exec(string $query): bool
    {
        if (preg_match('/^ALTER TABLE "(\w+)" ADD COLUMN /', $query, $match) === 1) {
            /* sql-identifier: a statement CurrentSchema and SchemaDdlOperations built from their own literals */
            return $this->alone($match[1])->exec($query);
        }

        /* sql-identifier: a statement CurrentSchema built from its own literals */
        return !str_contains($query, 'CREATE TABLE') || parent::exec($query);
    }

    /** Answers which columns a table has from the database that got them. */
    #[\Override]
    public function query(string $query): SqliteResultSet|false
    {
        $alone = preg_match('/^PRAGMA table_x?info\("(\w+)"\)$/', $query, $match) === 1 ? $this->alone[$match[1]] ?? null : null;

        /* sql-identifier: a PRAGMA SchemaDdlOperations built with a quoted name */
        return $alone === null ? parent::query($query) : $alone->query($query);
    }

    private function alone(string $table): SqliteConnection
    {
        if (!isset($this->alone[$table])) {
            $made = self::tablesOf($this)[$table] ?? '';
            $this->alone[$table] = new SqliteConnection(':memory:');
            /* sql-identifier: the text SQLite keeps of a table CurrentSchema made */
            $this->alone[$table]->exec($made);
        }

        return $this->alone[$table];
    }

    /** @return array<string, string> the statement SQLite keeps of each table a database holds, by its name */
    private static function tablesOf(SqliteConnection $db): array
    {
        $result = $db->query("SELECT name, sql FROM sqlite_master WHERE type = 'table'");
        $tables = [];
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $tables[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }

        return $tables;
    }
}
