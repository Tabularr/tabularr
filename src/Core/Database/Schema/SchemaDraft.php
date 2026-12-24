<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\MainConnection;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;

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
            foreach ($draft->alone as $table) {
                self::$statements[] = (string) preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', self::textOf($table));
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
            return $this->alone($match[1])->exec($query);
        }

        return !str_contains($query, 'CREATE TABLE') || parent::exec($query);
    }

    /** Answers which columns a table has from the database that got them. */
    #[\Override]
    public function query(string $query): SqliteResultSet|false
    {
        return preg_match('/^PRAGMA table_x?info\("(\w+)"\)$/', $query, $match) === 1 && isset($this->alone[$match[1]])
            ? $this->alone[$match[1]]->query($query)
            : parent::query($query);
    }

    private function alone(string $table): SqliteConnection
    {
        if (!isset($this->alone[$table])) {
            $this->alone[$table] = new SqliteConnection(':memory:');
            $this->alone[$table]->exec(self::textOf($this, $table));
        }

        return $this->alone[$table];
    }

    /** The statement SQLite keeps of a table, or of the one table a database holds. */
    private static function textOf(SqliteConnection $db, ?string $table = null): string
    {
        $statement = $db->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = COALESCE(:name, name) AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'");
        if ($statement === false) {
            return '';
        }
        $statement->bindValue(':name', $table, $table === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $result = $statement->execute();
        $row = $result === false ? false : $result->fetchArray(SQLITE3_NUM);
        $statement->close();

        return is_array($row) && is_string($row[0]) ? $row[0] : '';
    }
}
