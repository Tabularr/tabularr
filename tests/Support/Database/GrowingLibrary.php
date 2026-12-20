<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\MockObject\Stub;

/**
 * A library whose size is given by a few numbers, and how many rows a statement visits in it, so a
 * test tells a statement that reads the library once from one that searches it again for each row.
 *
 * {@see AXES} names what can grow. Growing one of them by a factor grows no table by more than that
 * factor, so a statement that reads each table a fixed number of times visits at most that many times
 * the rows, and one that searches the other rows of a title, a folder, or an identity for each row
 * visits more. The count is the same on every run and every machine, because it counts rows and
 * not time.
 *
 * Every table the statements read is covered by a TEMP view of the same name, whose WHERE calls a PHP
 * function once for each row SQLite reads. SQLite flattens such a view into the statement, so the
 * statement keeps its own joins and indexes. A view takes no `INDEXED BY`, which {@see visits()}
 * therefore takes out, and the planner then chooses by the statistics of a large library.
 */
final class GrowingLibrary
{
    /** What grows, with how many of it the small library holds. */
    public const array AXES = [
        'titles'   => 2,
        'episodes' => 3,
        'copies'   => 2,
        'tracks'   => 2,
        'credits'  => 2,
    ];

    private const string NOW = "'2026-01-01 00:00:00'";

    private int $visited = 0;

    private int $id = 0;

    private bool $covered = false;

    /** @var list<string> */
    private array $tables = [];

    private function __construct(public readonly SqliteConnection $db) {}

    /**
     * Each title is a series of one season, a film of one part with an extra, and an album. Each
     * episode, the film, the extra, and each track has `copies` files that are there and as many that
     * are gone, every file on a line of its own, and each video has a subtitle on a line that names it.
     * Each episode and the film are there in two parts too, each with an earlier version.
     * A file of two episodes, videos nothing identified, subtitles that name no one video, and an
     * episode whose every copy is gone stand beside them in as many copies.
     *
     * @param array<string, int> $sizes What differs from {@see AXES}.
     * @param Stub&LoggerInterface $logger
     */
    public static function of(array $sizes, LoggerInterface $logger): self
    {
        $db = new SqliteConnection(':memory:');
        $db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $main = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $library = new self($db);
        $library->exec('PRAGMA foreign_keys = OFF');
        $library->exec('BEGIN');
        $library->fill($sizes + self::AXES);
        $library->exec('COMMIT');
        LiveLibraryStatistics::installOn($db);

        return $library;
    }

    /**
     * How many rows `$sql` visits when it is read to its end.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    public function visits(string $sql, array $bindings = []): int
    {
        $this->cover();
        $statement = $this->db->prepare((string) preg_replace('/\s+INDEXED BY\s+\w+/i', '', $sql));
        Assert::assertNotFalse($statement, $this->db->lastErrorMsg() . ' in ' . $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $this->visited = 0;
        $rows = $statement->execute();
        Assert::assertNotFalse($rows, $this->db->lastErrorMsg() . ' in ' . $sql);
        while ($rows->fetchArray(SQLITE3_NUM) !== false) {
            continue;
        }
        $statement->close();

        return $this->visited;
    }

    /**
     * The lists of `$sql`'s own making that it reads again from the start for each row, which
     * {@see visits()} cannot count, because it counts the rows of the tables: a list written in the
     * statement as a subquery or a WITH table, or the values of a JSON text. The plan names each one as a
     * scan inside another loop or inside a subquery that runs for each row. A `NOT IN` over two columns
     * reads its list again for each row it does not hold, to look for a NULL, and no plan says so, so
     * the text is searched for one. A subquery the plan runs again for each row is no such list, because
     * {@see visits()} counts what it reads each time.
     *
     * @return list<string>
     */
    public function listsReadForEachRow(string $sql): array
    {
        $this->cover();
        $plan = $this->db->query('EXPLAIN QUERY PLAN ' . preg_replace('/\s+INDEXED BY\s+\w+/i', '', $sql));
        Assert::assertNotFalse($plan, $this->db->lastErrorMsg() . ' in ' . $sql);
        $forEachRow = [];
        $loops = [];
        $runAgain = [];
        $lists = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            [$id, $parent, $step] = [RowCast::int($row['id']), RowCast::int($row['parent']), RowCast::string($row['detail'])];
            $forEachRow[$id] = ($forEachRow[$parent] ?? false) || str_starts_with($step, 'CORRELATED ');
            if (preg_match('/^CO-ROUTINE (\S+)/', $step, $routine) === 1) {
                $runAgain[] = $routine[1];
            }
            if (preg_match('/^(SCAN|SEARCH) (?!CONSTANT ROW|\d+ CONSTANT ROWS)(\S+)/', $step, $loop) !== 1) {
                continue;
            }
            if ($loop[1] === 'SCAN' && (isset($loops[$parent]) || $forEachRow[$id]) && !in_array($loop[2], $runAgain, true) && !$this->isATable($loop[2], $sql)) {
                $lists[] = $loop[2];
            }
            $loops[$parent] = true;
        }
        if (preg_match('/\(\s*[\w.]+\s*,[^()]*\)\s+NOT\s+IN\s*\(\s*(?:SELECT|WITH)\b/i', $sql, $pair) === 1) {
            $lists[] = $pair[0];
        }

        return $lists;
    }

    /** Whether `$name` is a table of the library, or the alias `$sql` gives one. */
    private function isATable(string $name, string $sql): bool
    {
        $name = preg_replace('/^main\./', '', $name) ?? $name;

        return in_array($name, $this->tables, true) || array_any($this->tables, static fn(string $table): bool => preg_match('/\b' . $table . '"?\s+(?:AS\s+)?' . preg_quote($name, '/') . '\b/i', $sql) === 1);
    }

    private function cover(): void
    {
        if ($this->covered) {
            return;
        }
        $this->covered = true;
        $this->db->createFunction('row_visited', function (mixed $row): int {
            $this->visited++;

            return 1;
        }, 1);
        $tables = [];
        $read = $this->db->query("SELECT m.name AS name, (SELECT c.name FROM pragma_table_info(m.name) c ORDER BY c.pk = 0, c.cid LIMIT 1) AS first FROM main.sqlite_schema m
            WHERE m.type = 'table' AND m.name NOT LIKE 'sqlite_%' AND m.name NOT LIKE 'fts5_%' AND m.sql NOT LIKE 'CREATE VIRTUAL%'");
        Assert::assertNotFalse($read, $this->db->lastErrorMsg());
        while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tables[RowCast::string($row['name'])] = RowCast::string($row['first']);
        }
        $this->tables = array_keys($tables);
        foreach ($tables as $table => $column) {
            $this->exec("CREATE TEMP VIEW \"{$table}\" AS SELECT * FROM main.\"{$table}\" WHERE row_visited(\"{$column}\")");
        }
    }

    /** @param array<string, int> $sizes */
    private function fill(array $sizes): void
    {
        for ($person = 1; $person <= $sizes['credits']; $person++) {
            $this->insert('people', ['id' => $person, 'name' => "'P{$person}'"]);
        }
        for ($title = 1; $title <= $sizes['titles']; $title++) {
            $this->series($sizes, $title);
            $this->film($sizes, $title);
            $this->album($sizes, $title);
        }
    }

    /** @param array<string, int> $sizes */
    private function series(array $sizes, int $number): void
    {
        $folder = "/m/Show {$number}";
        $title = $this->title('series', $folder, $sizes);
        $season = $this->row('media_volumes', ['media_title_id' => $title, 'number' => 1]);
        $entries = [];
        for ($episode = 1; $episode <= $sizes['episodes']; $episode++) {
            $entries[] = $this->entry($season, $title, $episode, $sizes);
        }
        foreach ($entries as $entry) {
            $this->copies($sizes, $folder, $title, [$entry], 'mkv');
            $this->parts($sizes, $folder, $title, [$entry]);
        }
        $this->copies($sizes, $folder, $title, [$this->entry($season, $title, 1001, $sizes), $this->entry($season, $title, 1002, $sizes)], 'mkv');
        $this->copies($sizes, $folder, $title, [$this->entry($season, $title, 1003, $sizes)], 'mkv', goneOnly: true);
        $this->copies($sizes, $folder, $title, [], 'mkv');
        for ($copy = 0; $copy < $sizes['copies']; $copy++) {
            $this->file($this->line($title, 'companion', [$entries[0]]), $folder, 'srt', $sizes, false);
            $this->file($this->line($title, 'companion', []), $folder, 'nfo', $sizes, false);
        }
    }

    /** @param array<string, int> $sizes */
    private function film(array $sizes, int $number): void
    {
        $folder = "/m/Film {$number}";
        $title = $this->title('movie', $folder, $sizes);
        $this->copies($sizes, $folder, $title, [], 'mkv');
        $this->parts($sizes, $folder, $title, []);
        $extra = $this->row('media_title_extras', ['media_title_id' => $title, 'extra_key' => "'trailer'"]);
        for ($copy = 0; $copy < $sizes['copies']; $copy++) {
            $this->file($this->row('media_items', ['media_title_id' => $title, 'kind' => "'extra'", 'extra_key' => "'trailer'", 'media_title_extra_id' => $extra]), $folder, 'mkv', $sizes, false);
        }
    }

    /** @param array<string, int> $sizes */
    private function album(array $sizes, int $number): void
    {
        $folder = "/m/Album {$number}";
        $title = $this->title('album', $folder, $sizes);
        $disc = $this->row('media_volumes', ['media_title_id' => $title, 'number' => 1]);
        for ($track = 1; $track <= $sizes['episodes']; $track++) {
            $this->copies($sizes, $folder, $title, [$this->entry($disc, $title, $track, $sizes)], 'flac');
        }
    }

    /**
     * @param array<string, int> $sizes
     * @param list<int> $entries
     */
    private function copies(array $sizes, string $folder, int $title, array $entries, string $extension, bool $goneOnly = false): void
    {
        for ($copy = 0; $copy < $sizes['copies']; $copy++) {
            $this->file($this->line($title, 'media', $entries), $folder, $extension, $sizes, true);
            if ($goneOnly) {
                continue;
            }
            $video = $this->line($title, 'media', $entries);
            $this->file($video, $folder, $extension, $sizes, false);
            $this->file($this->row('media_items', ['media_title_id' => $title, 'kind' => "'companion'", 'video_item_id' => $video]), $folder, 'srt', $sizes, false);
        }
    }

    /**
     * One file in two parts, the first with a subtitle and each with an earlier version.
     *
     * @param array<string, int> $sizes
     * @param list<int> $entries
     */
    private function parts(array $sizes, string $folder, int $title, array $entries): void
    {
        $name = $this->id . ' part';
        $first = $this->line($title, 'media', $entries);
        $second = $this->line($title, 'media', $entries);
        $this->exec("UPDATE media_items SET part_number = 2 WHERE id = {$second}");
        foreach ([$first, $second] as $index => $line) {
            $this->file($line, $folder, 'mkv', $sizes, true);
            $this->file($line, $folder, 'mkv', $sizes, false, $name . ($index + 1));
        }
        $this->file($this->row('media_items', ['media_title_id' => $title, 'kind' => "'companion'", 'video_item_id' => $first]), $folder, 'srt', $sizes, false);
    }

    /** @param array<string, int> $sizes */
    private function title(string $kind, string $folder, array $sizes): int
    {
        $title = $this->row('media_titles', ['kind' => "'{$kind}'", 'title' => "'T'", 'title_path' => "'{$folder}'"]);
        for ($person = 1; $person <= $sizes['credits']; $person++) {
            $this->insert('media_title_people', ['media_title_id' => $title, 'person_id' => $person, 'role_kind' => "'actor'"]);
        }

        return $title;
    }

    /** @param array<string, int> $sizes */
    private function entry(int $volume, int $title, int $number, array $sizes): int
    {
        $entry = $this->row('media_entries', ['media_volume_id' => $volume, 'media_title_id' => $title, 'number' => $number]);
        for ($person = 1; $person <= $sizes['credits']; $person++) {
            $this->insert('media_entry_people', ['media_entry_id' => $entry, 'person_id' => $person, 'role_kind' => "'director'"]);
        }

        return $entry;
    }

    /** @param list<int> $entries */
    private function line(int $title, string $kind, array $entries): int
    {
        $line = $this->row('media_items', ['media_title_id' => $title, 'kind' => "'{$kind}'"]);
        foreach ($entries as $index => $entry) {
            $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ('
                . "{$entry}, {$line}, {$title}, " . ($index + 1) . ', ' . self::NOW . ')');
        }

        return $line;
    }

    /** @param array<string, int> $sizes */
    private function file(int $line, string $folder, string $extension, array $sizes, bool $gone, ?string $name = null): void
    {
        $id = ++$this->id;
        $name ??= (string) $id;
        $deleted = $gone ? "'2026-01-02 00:00:00', 'missing'" : 'NULL, NULL';
        $hash = $folder . ' ' . $id % 2;
        $this->exec('INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason) VALUES ('
            . "{$id}, {$line}, '{$folder}/{$name}.{$extension}', '{$name}.{$extension}', '{$extension}', 1000, 1, 'h{$hash}', " . self::NOW . ", {$deleted})");
        $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, overall_bit_rate, video_count, audio_count, text_count, created_at, updated_at) VALUES ('
            . "{$id}, 1, 1000, 60.0, 1000, {$sizes['tracks']}, {$sizes['tracks']}, {$sizes['tracks']}, " . self::NOW . ', ' . self::NOW . ')');
        for ($track = 0; $track < $sizes['tracks']; $track++) {
            $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, height, stream_size) VALUES ({$id}, {$track}, {$track}, 1080, 10)");
            $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, language_normalized, stream_size) VALUES ({$id}, {$track}, {$track}, 'AAC', 'en', 10)");
            $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, stream_kind_order, format, language_normalized, stream_size) VALUES ({$id}, {$track}, {$track}, 'SRT', 'en', 10)");
        }
    }

    /**
     * Inserts a row under an ID of its own, which it returns.
     *
     * @param array<string, int|string> $values
     */
    private function row(string $table, array $values): int
    {
        $id = ++$this->id;
        $this->insert($table, ['id' => $id] + $values);

        return $id;
    }

    /** @param array<string, int|string> $values Each value as the SQL that writes it. */
    private function insert(string $table, array $values): void
    {
        $values += ['created_at' => self::NOW, 'updated_at' => self::NOW];
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', $values) . ')');
    }

    private function exec(string $sql): void
    {
        Assert::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }
}
