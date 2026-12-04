<?php

declare(strict_types=1);

namespace PresetSite\Backup;

use PresetSite\Database\Database;
use PresetSite\Host\HostConfig;

/**
 * The night's dump of the database, as one compressed file of SQL above the web root.
 *
 * It is a picture of one moment. What lasts a day or less is left out with the keys that could read a
 * scrambled address, so a dump holds no more of a visitor than the page about privacy says.
 */
final readonly class Dump
{
    /** The folder of the dumps, beside the config. */
    public const string FOLDER = HostConfig::FOLDER . '/backup';

    /** How many nights are kept. */
    public const int NIGHTS = 14;

    /** A dump's file name. */
    public const string NAME = '~^presets-\d{4}-\d{2}-\d{2}\.sql\.gz$~D';

    /** The tables whose rows are left out. A repair needs them there and empty. */
    public const array EMPTY = ['bursts', 'burst_people', 'drafts', 'draft_drawings', 'limits', 'limit_keys', 'report_keys', 'sessions', 'sign_ins'];

    /** The columns that are left out of a row: a scrambled address, whose key is not in it either. */
    private const array BLANK = ['reports' => ['reporter' => '']];

    /** What the last line starts with. A file without it was not written whole. */
    public const string END = '-- Complete: ';

    /** How much of a dump is read at once, and more than its last line takes. */
    private const int STEP = 1_048_576;
    private const int TAIL = 200;

    private const string FULL = 'The file could not be written. The disk may be full.';

    public function __construct(
        private string $root,
        private Database $database,
        private int $now,
    ) {}

    /** Writes the night's dump and deletes those that are kept no longer. */
    public function write(): Outcome
    {
        $folder = $this->root . '/' . self::FOLDER;
        $name   = 'presets-' . gmdate('Y-m-d', $this->now) . '.sql.gz';
        $part   = $folder . '/' . $name . '.part';
        Folders::removeParts($folder);
        $file   = Folders::make($folder) ? gzopen($part, 'wb6') : false;
        if ($file === false) {
            return Outcome::bad(self::FULL);
        }
        chmod($part, 0o600);
        $isWritten = $this->database->snapshot(fn(): bool => $this->put($file));
        // What was written last can be lost when the file is closed, and no answer of closing it says so.
        if (!gzclose($file) || !$isWritten || !self::isWhole($part) || !rename($part, $folder . '/' . $name)) {
            unlink($part);

            return Outcome::bad(self::FULL);
        }
        foreach (array_slice(self::names($folder), 0, -self::NIGHTS) as $old) {
            Folders::remove($folder . '/' . $old);
        }

        return Outcome::good($name . ', ' . number_format((int) filesize($folder . '/' . $name)) . ' bytes');
    }

    /** Whether a dump can be read to its last line. */
    public static function isWhole(string $path): bool
    {
        $file = is_file($path) && filesize($path) > 0 ? gzopen($path, 'rb') : false;
        if ($file === false) {
            return false;
        }
        $tail = '';
        while (!gzeof($file)) {
            $part = gzread($file, self::STEP);
            if ($part === false || $part === '') {
                break;
            }
            $tail = substr($tail . $part, -self::TAIL);
        }
        gzclose($file);
        $start = strrpos($tail, "\n" . self::END);

        return $start !== false && preg_match('/^\d+ rows in \d+ tables\.\n$/D', substr($tail, $start + 1 + strlen(self::END))) === 1;
    }

    /** The newest dump of a tree, or null. */
    public static function newest(string $root): ?string
    {
        $names = self::names($root . '/' . self::FOLDER);

        return $names === [] ? null : $names[count($names) - 1];
    }

    /**
     * The dumps of a folder, the oldest first.
     *
     * @return list<string>
     */
    public static function names(string $folder): array
    {
        return Folders::names($folder, self::NAME);
    }

    /** The day a dump or an export was made, by its name. */
    public static function day(string $name): string
    {
        return substr($name, strlen('presets-'), strlen('2026-01-01'));
    }

    /**
     * Writes every table, and answers whether all of it was written.
     *
     * @param resource $file
     */
    private function put($file): bool
    {
        $isWritten = true;
        $write     = static function (string $line) use ($file, &$isWritten): void {
            $isWritten = $isWritten && gzwrite($file, $line . "\n") === strlen($line) + 1;
        };
        $tables = array_map(static fn(array $row): string => (string) (array_values($row)[0] ?? ''), $this->database->rows('SHOW TABLES'));
        sort($tables);
        $found = 0;
        $write('-- presets.tabularr.com, ' . gmdate('Y-m-d H:i:s', $this->now) . ' UTC. Import it into an empty database, with a user that may change tables.');
        $write('SET NAMES utf8mb4;');
        $write('SET FOREIGN_KEY_CHECKS = 0;');
        // Each table is one change, which a repair of thousands of rows is quicker with.
        $write('SET autocommit = 0;');
        foreach ($tables as $table) {
            $shown = $this->database->row("SHOW CREATE TABLE `{$table}`");
            $write('DROP TABLE IF EXISTS `' . $table . '`;');
            $write(str_replace("\n", ' ', (string) (array_values($shown ?? [])[1] ?? '')) . ';');
            if (in_array($table, self::EMPTY, true)) {
                continue;
            }
            $this->database->each("SELECT * FROM `{$table}`", function (array $row) use ($write, $table, &$found): void {
                $row     = array_replace($row, array_intersect_key(self::BLANK[$table] ?? [], $row));
                $columns = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', array_keys($row)));
                $write('INSERT INTO `' . $table . '` (' . $columns . ') VALUES (' . implode(', ', array_map($this->literal(...), $row)) . ');');
                $found++;
            });
            $write('COMMIT;');
        }
        $write('SET autocommit = 1;');
        $write('SET FOREIGN_KEY_CHECKS = 1;');
        $write(self::END . $found . ' rows in ' . count($tables) . ' tables.');

        return $isWritten;
    }

    /** A value as SQL, on one line. */
    private function literal(string|int|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value)  => (string) $value,
            default         => $this->database->quote($value),
        };
    }
}
