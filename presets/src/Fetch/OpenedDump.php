<?php

declare(strict_types=1);

namespace PresetSite\Fetch;

use PDO;
use PDOException;
use PresetSite\Backup\Dump;

/**
 * A dump of the preset website, opened: every row read into a database of this machine's memory, and
 * checked to be whole and to belong together.
 *
 * It runs on the operator's own machine, which needs no MariaDB for it.
 */
final class OpenedDump
{
    /** Each column of a table whose value is a row of another table, with that table and its key. */
    private const array BELONGS = [
        ['versions', 'preset', 'presets', 'id'],
        ['drawings', 'preset', 'presets', 'id'],
        ['release_results', 'preset', 'presets', 'id'],
        ['presets', 'author', 'people', 'github_id'],
        ['decisions', 'person', 'people', 'github_id'],
        ['ratings', 'person', 'people', 'github_id'],
        ['ratings', 'community', 'presets', 'id'],
        ['person_downloads', 'person', 'people', 'github_id'],
        ['totals', 'community', 'presets', 'id'],
        ['reports', 'community', 'presets', 'id'],
    ];

    /** A line no longer than the longest drawing makes one, and no more text and rows than this machine has room for. */
    public const int LINE_BYTES = 33_554_432;
    public const int TEXT_BYTES = 8_589_934_592;
    public const int KEPT_BYTES = 1_073_741_824;

    /** A table's making, which ends with the line and does nothing else. */
    private const string CREATE = '/^CREATE TABLE `(\w+)` \(([^;]+)\)(?: [A-Z_ ]+=\w+)*;$/D';

    /** The lines that hold nothing: those the site itself writes, and no other statement. */
    private const string EMPTY = '/^(?:|--[ -~]*|SET (?:NAMES utf8mb4|FOREIGN_KEY_CHECKS = [01]|autocommit = [01]);|COMMIT;|DROP TABLE IF EXISTS `\w+`;)$/D';

    /** How many problems are named at once. */
    private const int MOST_PROBLEMS = 20;

    /** @var array<string, int> How many rows each table holds. */
    private array $rows = [];

    /** How many bytes of values are in memory. */
    private int $kept = 0;

    private function __construct(
        private readonly PDO $database,
    ) {}

    /**
     * Opens a dump, or answers why it cannot be read whole. A compressed file can hold far more than it is
     * large, so what is read of it has limits.
     */
    public static function open(string $path, int $mostLine = self::LINE_BYTES, int $mostText = self::TEXT_BYTES, int $mostKept = self::KEPT_BYTES): self|string
    {
        $file = gzopen($path, 'rb');
        if ($file === false) {
            return 'The dump cannot be opened.';
        }
        $database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $dump     = new self($database);
        $end      = '';
        $bytes    = 0;
        $database->beginTransaction();
        while (!gzeof($file)) {
            $line   = self::line($file, $mostLine);
            $bytes += strlen($line ?? '');
            if ($line === null || $bytes > $mostText || $dump->kept > $mostKept) {
                return 'The dump holds more than a backup can.';
            }
            $end = str_starts_with($line, Dump::END) ? $line : $end;
            if (!$dump->take($line)) {
                return 'The dump holds a line that cannot be read: ' . Program::plain($line, 60);
            }
        }
        gzclose($file);
        $database->commit();
        $holds = Dump::END . $dump->rows() . ' rows in ' . count($dump->rows) . ' tables.';

        return match (true) {
            $end === ''     => 'The dump has no end, so it was not written or fetched whole.',
            $end !== $holds => 'The dump says “' . Program::plain($end) . "” and holds “{$holds}”.",
            default         => $dump,
        };
    }

    /**
     * What is wrong with what it holds.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach (self::BELONGS as [$table, $column, $other, $key]) {
            if (!isset($this->rows[$table], $this->rows[$other])) {
                $problems[] = "The table {$table} or {$other} is missing.";
                continue;
            }
            $alone = $this->number("SELECT COUNT(*) FROM {$table} t WHERE t.{$column} IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$other} o WHERE o.{$key} = t.{$column})");
            if ($alone > 0) {
                $problems[] = "Rows of {$table} that belong to no row of {$other}: {$alone}.";
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        $lost = $this->number("SELECT COUNT(*) FROM presets p WHERE p.public_number IS NOT NULL AND NOT EXISTS (SELECT 1 FROM versions v WHERE v.preset = p.id AND v.number = p.public_number AND v.state = 'approved')");
        if ($lost > 0) {
            $problems[] = "Public presets without an approved version: {$lost}.";
        }
        $statement = $this->database->query('SELECT preset, number, json FROM versions');
        foreach ($statement === false ? [] : $statement as $row) {
            if (is_array($row) && !is_array(json_decode(is_string($row['json'] ?? null) ? $row['json'] : '', true))) {
                $problems[] = 'The file of version ' . self::text($row['number'] ?? '') . ' of ' . self::text($row['preset'] ?? '') . ' is not JSON.';
            }
            if (count($problems) === self::MOST_PROBLEMS) {
                return [...$problems, 'And perhaps more.'];
            }
        }
        foreach (Dump::EMPTY as $table) {
            if (($this->rows[$table] ?? 0) > 0) {
                $problems[] = "The table {$table} should be empty in a backup.";
            }
        }

        return $problems;
    }

    /** How many rows it holds in all. */
    public function rows(): int
    {
        return array_sum($this->rows);
    }

    public function tables(): int
    {
        return count($this->rows);
    }

    /** The version of its tables. */
    public function version(): int
    {
        return $this->number('SELECT MAX(version) FROM schema_versions');
    }

    /** How many presets are public in it. */
    public function public(): int
    {
        return $this->number('SELECT COUNT(*) FROM presets WHERE public_number IS NOT NULL');
    }

    /** When the latest preset in it was sent, or empty. */
    public function latest(): string
    {
        $statement = $this->database->query('SELECT MAX(sent_at) FROM versions');

        return $statement === false ? '' : self::text($statement->fetchColumn());
    }

    /**
     * The values of a row as they were before they became SQL, or null when they cannot be read.
     *
     * @return list<string|int|null>|null
     */
    public static function values(string $sql): ?array
    {
        $values = [];
        $length = strlen($sql);
        for ($at = 0; $at < $length; $at += 2) {
            if ($sql[$at] === "'") {
                $end = self::end($sql, $at + 1);
                if ($end === null) {
                    return null;
                }
                $values[] = self::unescaped(substr($sql, $at + 1, $end - $at - 1));
                $at       = $end + 1;
            } elseif (preg_match('/\G(?:NULL|-?\d+)/', $sql, $m, 0, $at) === 1) {
                $values[] = $m[0] === 'NULL' ? null : (int) $m[0];
                $at      += strlen($m[0]);
            } else {
                return null;
            }
            if ($at < $length && substr($sql, $at, 2) !== ', ') {
                return null;
            }
        }

        return $values;
    }

    /** Where a quoted text ends. A drawing is megabytes of it, so it is looked for step by step and not by a pattern. */
    private static function end(string $sql, int $at): ?int
    {
        for (;;) {
            $at += strcspn($sql, "'\\", $at);
            if ($at >= strlen($sql)) {
                return null;
            }
            if ($sql[$at] === "'" && ($sql[$at + 1] ?? '') !== "'") {
                return $at;
            }
            $at += 2;
        }
    }

    /** A quoted text as it was, by what MariaDB's own client escapes. */
    private static function unescaped(string $text): string
    {
        return strtr($text, ['\\\\' => '\\', "\\'" => "'", '\\"' => '"', '\\0' => "\0", '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\b' => "\x08", '\\Z' => "\x1A", "''" => "'"]);
    }

    /** Takes a line of the dump, and answers whether it is one of its own. */
    private function take(string $line): bool
    {
        if (preg_match(self::CREATE, $line, $m) === 1) {
            return $this->create($m[1], $m[2]);
        }
        if (preg_match('/^INSERT INTO `(\w+)` \(((?:`\w+`(?:, )?)+)\) VALUES \(/', $line, $m) === 1) {
            return str_ends_with($line, ');') && $this->insert($m[1], array_map(static fn(string $name): string => trim($name, '`'), explode(', ', $m[2])), self::values(substr($line, strlen($m[0]), -2)));
        }

        return preg_match(self::EMPTY, $line) === 1;
    }

    private function create(string $table, string $sql): bool
    {
        if (isset($this->rows[$table]) || preg_match_all('/(?:^|,) +`(\w+)` [a-z]/', $sql, $m) < 1) {
            return false;
        }
        try {
            $this->database->exec("CREATE TABLE \"{$table}\" (" . self::names($m[1]) . ')');
        } catch (PDOException) {
            return false;
        }
        $this->rows[$table] = 0;

        return true;
    }

    /**
     * @param list<string>               $columns
     * @param list<string|int|null>|null $values
     */
    private function insert(string $table, array $columns, ?array $values): bool
    {
        if (!isset($this->rows[$table]) || $values === null || count($columns) !== count($values)) {
            return false;
        }
        // How a preset looks is drawn again by any release, so its text is not kept in memory.
        $drawing = $table === 'drawings' ? array_search('html', $columns, true) : false;
        if ($drawing !== false) {
            $values[$drawing] = strlen((string) $values[$drawing]);
        }
        $this->kept += array_sum(array_map(static fn(string|int|null $value): int => 16 + strlen((string) $value), $values));
        try {
            $this->database->prepare("INSERT INTO \"{$table}\" (" . self::names($columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute($values);
        } catch (PDOException) {
            return false;
        }
        $this->rows[$table]++;

        return true;
    }

    /**
     * @param list<string> $columns
     */
    private static function names(array $columns): string
    {
        return '"' . implode('", "', $columns) . '"';
    }

    /**
     * One line, or null for one that is longer than a line can be.
     *
     * @param resource $file
     */
    private static function line($file, int $most): ?string
    {
        $line = '';
        do {
            $part  = gzgets($file, 1_048_576);
            $line .= (string) $part;
        } while ($part !== false && !str_ends_with($part, "\n") && strlen($line) <= $most);

        return strlen($line) > $most ? null : rtrim($line, "\n");
    }

    private function number(string $sql): int
    {
        $statement = $this->database->query($sql);

        return $statement === false ? 0 : (int) self::text($statement->fetchColumn());
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? Program::plain((string) $value) : '';
    }
}
