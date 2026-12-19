<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Query\FilterValueConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A rule on a per-file count of rows, read once grouped by file, finds the files its field's
 * expression finds, over files of random tracks, some MediaInfo never read.
 */
final class CalculatedFieldRowsTest extends TestCase
{
    private const int FILES = 120;

    private const array VALUES = ['-1', '0', '1', '2', '3', '1.5', '0.5', '99', '-4000', '5000'];

    /** The joins a field's expression reads, which the table's query makes for it. */
    private const string JOINS = ' LEFT JOIN media_items mi ON mi.id = mf.media_item_id LEFT JOIN media_titles mt ON mt.id = mi.media_title_id';

    private static SqliteConnection $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new SqliteConnection(':memory:');
        $main = new class (self::$db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::exec('PRAGMA foreign_keys = OFF');
        mt_srand(20261126);
        $languages = [null, 'eng', 'jpn', 'fra'];
        $titles = [null, '', 'Commentary', 'director commentary', 'SDH', 'English (hearing impaired)', 'Main'];
        $formats = [null, 'AAC', 'AC-3', 'SRT', 'PGS'];
        $now = "'2026-01-01 00:00:00'";
        for ($title = 1; $title <= 12; $title++) {
            self::exec("INSERT INTO media_titles (id, kind, title, title_path, created_at, updated_at) VALUES ({$title}, 'album', 'T{$title}', '/m/T{$title}', {$now}, {$now})");
        }
        for ($person = 1; $person <= 8; $person++) {
            self::exec("INSERT INTO people (id, name, created_at, updated_at) VALUES ({$person}, 'P{$person}', {$now}, {$now})");
        }
        $roles = ['actor', 'director', 'writer', 'composer'];
        for ($credit = 0; $credit < 40; $credit++) {
            self::exec('INSERT OR IGNORE INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES ('
                . mt_rand(1, 12) . ', ' . mt_rand(1, 8) . ", '" . $roles[mt_rand(0, 3)] . "', {$now}, {$now})");
        }
        for ($id = 1; $id <= self::FILES; $id++) {
            $item = $id % 9 === 0 ? 'NULL' : (string) $id;
            if ($item !== 'NULL') {
                $title = mt_rand(1, 12);
                self::exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, 'media', {$now}, {$now})");
                for ($entry = mt_rand(0, 2); $entry > 0; $entry--) {
                    $entryId = $id * 10 + $entry;
                    self::exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entryId}, {$entryId}, {$title}, {$entry}, {$now}, {$now})");
                    self::exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$id}, {$title}, {$entry}, {$now})");
                    for ($credit = mt_rand(0, 3); $credit > 0; $credit--) {
                        self::exec('INSERT OR IGNORE INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES ('
                            . $entryId . ', ' . mt_rand(1, 8) . ", '" . $roles[mt_rand(0, 3)] . "', {$now}, {$now})");
                    }
                }
            }
            self::exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$item}, '/m/{$id}.mkv', '{$id}.mkv', 'mkv', " . mt_rand(1000, 9000) . ", 1, {$now})");
            $analyzed = mt_rand(0, 4);
            if ($analyzed > 0) {
                self::exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count) VALUES (' . $id . ', 1, 1, ' . ($analyzed === 1 ? 'NULL' : '1') . ')');
            }
            foreach (['mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_video_tracks'] as $table) {
                for ($track = mt_rand(0, 3); $track > 0; $track--) {
                    $language = self::sql($languages[mt_rand(0, 3)]);
                    $title = self::sql($titles[mt_rand(0, 6)]);
                    $format = self::sql($formats[mt_rand(0, 4)]);
                    $columns = $table === 'mediainfo_video_tracks'
                        ? ['media_file_id' => $id, 'hdr_format' => self::sql([null, '', 'Dolby Vision', 'HDR10'][mt_rand(0, 3)]), 'stream_kind_order' => $track, 'stream_size' => self::streamSize()]
                        : ['media_file_id' => $id, 'language_normalized' => $language, 'title' => $title, 'format' => $format, '"default"' => mt_rand(0, 1), '"forced"' => mt_rand(0, 1), 'stream_kind_order' => $track, 'stream_size' => self::streamSize()];
                    self::exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', $columns) . ')');
                }
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function fields(): iterable
    {
        foreach (['calc_general.language_count_all', 'calc_video.track_count', 'calc_video.hdr_track_count', 'calc_audio.language_count',
            'calc_audio.undefined_language_count', 'calc_audio.format_count', 'calc_audio.default_count', 'calc_audio.forced_count',
            'calc_audio.commentary_count', 'calc_text.language_count', 'calc_text.undefined_language_count', 'calc_text.format_count',
            'calc_text.forced_count', 'calc_text.default_count', 'calc_text.sdh_count',
            'calc_people.credit_count', 'calc_people.role_count', 'calc_general.container_overhead_bytes'] as $key) {
            [$source, $field] = explode('.', $key, 2);
            yield $key => [$source, $field];
        }
    }

    #[DataProvider('fields')]
    public function testTheGroupedCountFindsWhatTheExpressionFinds(string $source, string $field): void
    {
        self::assertTrue(CalculatedFieldCatalog::perFileRows($source, $field) !== null || CalculatedFieldCatalog::valueRows($source, $field) !== null);
        $expression = CalculatedFieldCatalog::expression($source, $field);
        self::assertNotNull($expression);
        $values = [];
        $read = self::$db->query('SELECT mf.id, CAST((' . $expression . ') AS REAL) FROM media_files mf' . self::JOINS . ' ORDER BY mf.id');
        self::assertNotFalse($read, self::$db->lastErrorMsg());
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $values[RowCast::int($row[0])] = $row[1];
        }
        self::assertCount(self::FILES, $values);
        self::assertNotSame([null], array_values(array_unique($values, SORT_REGULAR)));

        foreach (['eq', 'neq', 'gt', 'gte', 'lt', 'lte'] as $operator) {
            foreach ([...array_map(static fn(string $value): array => [$value], self::VALUES), ['0', '2']] as $ruleValues) {
                $condition = FilterValueConditions::buildCalculatedFieldCondition($source, $field, $operator, $ruleValues, new SqlPlaceholderAllocator());
                self::assertNotNull($condition);
                $statement = self::$db->prepare('SELECT mf.id FROM media_files mf' . self::JOINS . ' WHERE ' . $condition->sql . ' ORDER BY mf.id');
                self::assertNotFalse($statement, self::$db->lastErrorMsg());
                foreach ($condition->bindings as $name => [$value, $type]) {
                    $statement->bindValue($name, $value, $type);
                }
                $found = [];
                $result = $statement->execute();
                self::assertNotFalse($result);
                while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                    $found[] = RowCast::int($row[0]);
                }
                $expected = array_keys(array_filter($values, static fn(mixed $value): bool => self::passes($value, $operator, $ruleValues)));
                self::assertSame($expected, $found, "{$source}.{$field} {$operator} " . implode(',', $ruleValues));
            }
        }
    }

    /** @param list<string> $ruleValues */
    private static function passes(mixed $value, string $operator, array $ruleValues): bool
    {
        if ($operator === 'neq') {
            return !self::passes($value, 'eq', $ruleValues);
        }
        if ($value === null) {
            return false;
        }
        $number = RowCast::float($value);
        if ($operator === 'eq') {
            return in_array($number, array_map(floatval(...), $ruleValues), true);
        }
        $target = (float) $ruleValues[0];

        return match ($operator) {
            'gt'  => $number > $target,
            'gte' => $number >= $target,
            'lt'  => $number < $target,
            default => $number <= $target,
        };
    }

    /** A stream's size, or none as MediaInfo leaves a track it cannot size. */
    private static function streamSize(): string
    {
        return mt_rand(0, 2) === 0 ? 'NULL' : (string) mt_rand(10, 3000);
    }

    private static function sql(?string $value): string
    {
        return $value === null ? 'NULL' : "'" . str_replace("'", "''", $value) . "'";
    }

    private static function exec(string $sql): void
    {
        self::assertTrue(self::$db->exec($sql), self::$db->lastErrorMsg() . "\n" . $sql);
    }
}
