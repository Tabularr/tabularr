<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Presets\UiPreset;
use App\Web\Models\MediaQueryState;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\StyleWhenQueryBuilder;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * A date with no time is a whole day of the app's zone, in every form a rule compiles to and in
 * a style's own condition.
 *
 * Each case seeds one file for a moment around the day's two ends, and the same moment in every
 * kind of date column: a Unix time, DbClock text, text with a zone word, and a calculated date.
 */
final class FilterDateExecutionTest extends TestCase
{
    private const string ZONE = 'America/Los_Angeles';

    /** The columns that hold an instant, with how each stores it. */
    private const array INSTANT_FIELDS = [
        'file.file_mtime'            => 'epoch',
        'calc_file.added_at'         => 'epoch',
        'title.added_at'             => 'epoch',
        'file.created_at'            => 'canonical',
        'plex_title.remote_added_at' => 'canonical',
        'mediamanager_file.remote_added_at' => 'canonical',
        'general.encoded_date'       => 'worded',
        'audio.encoded_date'         => 'worded',
    ];

    private SqliteConnection $db;
    private MainDatabase $main;
    /** @var array<int, int> file id => instant */
    private array $instants = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->main = new class ($this->db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class))))->create();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec('PRAGMA ignore_check_constraints = ON');
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (2, 'radarr', 'radarr', 'radarr', 1), (3, 'plex', 'plex', 'plex', 1)");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private static function utc(int $hour, int $minute, int $second, int $month, int $day, int $year): int
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setDate($year, $month, $day)->setTime($hour, $minute, $second)->getTimestamp();
    }

    /** @return array<string, array{string, int, int}> a day, its first second, and the next day's */
    public static function days(): array
    {
        return [
            'a day of 24 hours' => ['2025-08-31', self::utc(7, 0, 0, 8, 31, 2025), self::utc(7, 0, 0, 9, 1, 2025)],
            'a day of 23 hours' => ['2025-03-09', self::utc(8, 0, 0, 3, 9, 2025), self::utc(7, 0, 0, 3, 10, 2025)],
            'a day of 25 hours' => ['2025-11-02', self::utc(7, 0, 0, 11, 2, 2025), self::utc(8, 0, 0, 11, 3, 2025)],
        ];
    }

    /** @return array<string, array{string, int, int}> a month or a year, its first second, and the next one's */
    public static function spans(): array
    {
        return self::days() + [
            'a month'                           => ['2025-01', self::utc(8, 0, 0, 1, 1, 2025), self::utc(8, 0, 0, 2, 1, 2025)],
            'a month that loses an hour'        => ['2025-03', self::utc(8, 0, 0, 3, 1, 2025), self::utc(7, 0, 0, 4, 1, 2025)],
            'a month that ends in January'      => ['2025-12', self::utc(8, 0, 0, 12, 1, 2025), self::utc(8, 0, 0, 1, 1, 2026)],
            'a year'                            => ['2025', self::utc(8, 0, 0, 1, 1, 2025), self::utc(8, 0, 0, 1, 1, 2026)],
        ];
    }

    #[DataProvider('spans')]
    public function testADateWithNoTimeIsItsWholeDaysInEveryFormOfARule(string $date, int $from, int $before): void
    {
        $this->seed([$from - 86400, $from - 1, $from, $from + 1, intdiv($from + $before, 2), $before - 1, $before, $before + 86400]);

        foreach (array_keys(self::INSTANT_FIELDS) as $key) {
            foreach (self::expectations($from, $before) as $operator => $holds) {
                $expected = array_keys(array_filter($this->instants, $holds));
                foreach ($this->answers($key, $operator, [FilterValueParser::dateInZone($date, new \DateTimeZone(self::ZONE))]) as $form => $ids) {
                    self::assertSame($expected, $ids, "{$key} {$operator} {$date}, {$form}");
                }
            }
        }
    }

    /** A value with a time is that second, in the app's zone, as a day beside it in a list is a day. */
    #[DataProvider('days')]
    public function testAValueWithATimeStaysExact(string $date, int $from, int $before): void
    {
        $noon = $before - 12 * 3600;
        $this->seed([$from, $noon - 1, $noon, $noon + 1, $before, $before + 3600]);
        $zone = new \DateTimeZone(self::ZONE);
        $time = FilterValueParser::dateInZone($date . ' 12:00', $zone);
        $next = FilterValueParser::dateInZone(date('Y-m-d', (int) strtotime($date . ' +1 day')), $zone);

        foreach (array_keys(self::INSTANT_FIELDS) as $key) {
            foreach (self::expectations($noon, $noon + 1) as $operator => $holds) {
                $expected = array_keys(array_filter($this->instants, $holds));
                foreach ($this->answers($key, $operator, [$time]) as $form => $ids) {
                    self::assertSame($expected, $ids, "{$key} {$operator} {$time}, {$form}");
                }
            }
            foreach (['eq' => true, 'neq' => false] as $operator => $listed) {
                $expected = array_keys(array_filter($this->instants, static fn(int $at): bool => ($at === $noon || $at >= $before) === $listed));
                foreach ($this->answers($key, $operator, [$time, $next]) as $form => $ids) {
                    self::assertSame($expected, $ids, "{$key} {$operator} a list, {$form}");
                }
            }
        }
    }

    /**
     * A release date is the day its text starts with, in every zone, whatever time a service sent
     * with it. A bare date in a column of instants is the day it names too.
     */
    public function testAStoredDayMatchesByItsText(): void
    {
        $days = [1 => '2025-08-30', 2 => '2025-08-31', 3 => '2025-09-01', 4 => null, 5 => '2025-08-31 00:00:00', 6 => '2025-08-31T23:30:00Z', 7 => '2025-08-30T04:00:00Z', 8 => '2025-09-01 00:00:00'];
        $bare = [4 => null] + array_filter($days, static fn(?string $day): bool => $day !== null && strlen($day) === 10);
        ksort($bare);
        $this->seed(array_fill(0, 8, 0));
        foreach ($days as $id => $date) {
            $stored = $date === null ? 'NULL' : "'{$date}'";
            $this->exec("UPDATE media_title_details SET release_date = {$stored} WHERE media_title_id = {$id}");
            $this->exec("UPDATE mediainfo_general_tracks SET encoded_date = {$stored} WHERE media_file_id = {$id}");
        }
        $expected = ['eq' => [2, 5, 6], 'neq' => [1, 3, 4, 7, 8], 'lt' => [1, 7], 'lte' => [1, 2, 5, 6, 7], 'gt' => [3, 8], 'gte' => [2, 3, 5, 6, 8]];
        foreach (['America/Los_Angeles', 'UTC', 'Pacific/Kiritimati'] as $zone) {
            $value = FilterValueParser::dateInZone('2025-08-31', new \DateTimeZone($zone));
            foreach ($expected as $operator => $ids) {
                foreach ($this->answers('title.release_date', $operator, [$value], $zone, $days) as $form => $found) {
                    self::assertSame($ids, $found, "{$operator} in {$zone}, {$form}");
                }
                foreach ($this->answers('general.encoded_date', $operator, [$value], $zone, $days) as $form => $found) {
                    $known = array_keys($bare);
                    self::assertSame(array_values(array_intersect($ids, $known)), array_values(array_intersect($found, $known)), "a bare date, {$operator} in {$zone}, {$form}");
                }
            }
        }
    }

    /** A release date is in the month and the year its text starts with, in every zone. */
    public function testAStoredDayIsInItsMonthAndYearByItsText(): void
    {
        $days = [1 => '2024-12-31', 2 => '2025-01-01', 3 => '2025-01-31T23:30:00Z', 4 => '2025-02-01', 5 => '2025-12-31', 6 => '2026-01-01 00:00:00', 7 => null];
        $this->seed(array_fill(0, 7, 0));
        foreach ($days as $id => $date) {
            $this->exec('UPDATE media_title_details SET release_date = ' . ($date === null ? 'NULL' : "'{$date}'") . " WHERE media_title_id = {$id}");
        }
        $expected = [
            '2025-01' => ['eq' => [2, 3], 'neq' => [1, 4, 5, 6, 7], 'lt' => [1], 'lte' => [1, 2, 3], 'gt' => [4, 5, 6], 'gte' => [2, 3, 4, 5, 6]],
            '2025'    => ['eq' => [2, 3, 4, 5], 'neq' => [1, 6, 7], 'lt' => [1], 'lte' => [1, 2, 3, 4, 5], 'gt' => [6], 'gte' => [2, 3, 4, 5, 6]],
        ];
        foreach (['America/Los_Angeles', 'UTC', 'Pacific/Kiritimati'] as $zone) {
            foreach ($expected as $value => $operators) {
                foreach ($operators as $operator => $ids) {
                    $values = [FilterValueParser::dateInZone((string) $value, new \DateTimeZone($zone))];
                    foreach ($this->answers('title.release_date', $operator, $values, $zone, $days) as $form => $found) {
                        self::assertSame($ids, $found, "{$operator} {$value} in {$zone}, {$form}");
                    }
                }
            }
        }
    }

    /** A list of a month and an instant holds both, and 9999 ends past every date a column holds. */
    public function testAMonthStandsBesideAnInstantAndTheLastYearIsWhole(): void
    {
        $march = self::utc(8, 0, 0, 3, 1, 2025);
        $noon = self::utc(12, 0, 0, 6, 1, 2025);
        $this->seed([$march - 1, $march, $noon, $noon + 1, self::utc(12, 0, 0, 6, 1, 9999)]);
        foreach (array_keys(self::INSTANT_FIELDS) as $key) {
            foreach ($this->answers($key, 'eq', ['2025-03[' . self::ZONE . ']', (string) $noon]) as $form => $ids) {
                self::assertSame([2, 3], $ids, "{$key}, {$form}");
            }
            foreach (['eq' => [5], 'lt' => [1, 2, 3, 4], 'lte' => [1, 2, 3, 4, 5], 'gt' => [], 'gte' => [5]] as $operator => $expected) {
                foreach ($this->answers($key, $operator, ['9999[' . self::ZONE . ']']) as $form => $ids) {
                    self::assertSame($expected, $ids, "{$key} {$operator} 9999, {$form}");
                }
            }
        }
    }

    /**
     * A MediaInfo value of several dates, as `2016-09-23 02:57:26 UTC / 2016-09-22T20:44:43Z UTC`,
     * is the first date it shows, in every form of a rule.
     */
    public function testAValueOfSeveralDatesIsItsFirst(): void
    {
        $dates = [
            1 => '2025-08-30 22:00:00 UTC / 2025-08-31T10:00:00Z UTC',
            2 => '2025-08-31 10:00:00 UTC / 2025-08-30T10:00:00Z UTC',
            3 => '2025-09-01 01:00:00 UTC / 2018-10-15',
            4 => 'not a date / 2025-08-31 10:00:00 UTC',
        ];
        $this->seed(array_fill(0, 4, 0));
        foreach ($dates as $id => $date) {
            $this->exec("UPDATE mediainfo_general_tracks SET encoded_date = '{$date}' WHERE media_file_id = {$id}");
        }
        foreach (['eq' => [2], 'neq' => [1, 3, 4], 'lt' => [1], 'lte' => [1, 2], 'gt' => [3], 'gte' => [2, 3]] as $operator => $expected) {
            foreach ($this->answers('general.encoded_date', $operator, ['2025-08-31[UTC]'], 'UTC', $dates) as $form => $ids) {
                self::assertSame($expected, $ids, "{$operator}, {$form}");
            }
        }
    }

    /** A file with no date is on no day, so it is in `neq` alone. */
    public function testAFileWithNoDateIsNotOnTheDay(): void
    {
        $this->seed([0]);
        $this->exec('UPDATE mediainfo_general_tracks SET encoded_date = NULL');
        foreach (['eq' => [], 'neq' => [1], 'lt' => [], 'lte' => [], 'gt' => [], 'gte' => []] as $operator => $expected) {
            foreach ($this->answers('general.encoded_date', $operator, ['2025-08-31[UTC]'], 'UTC', [1 => null]) as $form => $ids) {
                self::assertSame($expected, $ids, "{$operator}, {$form}");
            }
        }
    }

    /** @return array<string, \Closure(int): bool> */
    private static function expectations(int $from, int $before): array
    {
        return [
            'eq'  => static fn(int $at): bool => $at >= $from && $at < $before,
            'neq' => static fn(int $at): bool => $at < $from || $at >= $before,
            'lt'  => static fn(int $at): bool => $at < $from,
            'lte' => static fn(int $at): bool => $at < $before,
            'gt'  => static fn(int $at): bool => $at >= $before,
            'gte' => static fn(int $at): bool => $at >= $from,
        ];
    }

    /**
     * The files a rule finds in each form, the style evaluator's included.
     *
     * @param list<string> $values
     * @param array<int, string|null>|null $stored What the column stores by file, where a test wrote it.
     * @return array<string, list<int>>
     */
    private function answers(string $key, string $operator, array $values, string $zone = self::ZONE, ?array $stored = null): array
    {
        [$source, $field] = explode('.', $key, 2);
        $rule = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values, 'connector' => 'and', 'enabled' => true];

        return [
            'filter'    => $this->idsOf(self::state($rule)),
            'key set'   => $this->keySetIds($rule),
            'Only When' => $this->whenIds($rule),
            'style'     => $this->styleIds($source, $field, $operator, $values, $zone, $stored),
        ];
    }

    /**
     * The files a style marks. A style on a date is decided by its own group, which the page
     * answers through the filter compiler after the resolver writes the app's zone onto its
     * values, as `StyleWhenMatcher` does.
     *
     * @param list<string> $values
     * @param array<int, string|null>|null $stored
     * @return list<int>
     */
    private function styleIds(string $source, string $field, string $operator, array $values, string $zone, ?array $stored): array
    {
        // A style stores the date as it was typed.
        $typed = array_map(static fn(string $value): string => (string) preg_replace('/\[.*\]$/', '', $value), $values);
        $preset = new UiPreset(1, 'style', 'Style', false, false, ['version' => 1, 'styles' => [[
            'id' => 's', 'columns' => [['source' => $source, 'field' => $field]], 'operator' => $operator, 'values' => $typed, 'decoration' => ['icon' => 'fa-star'],
        ]]], '', '');
        $evaluator = new StyleEvaluator([$preset], new MediaServerGroupVisibility(StubConnectionRegistry::withTypes('plex', 'radarr')->providers()));
        $groups = $evaluator->whenGroupsFor(["{$source}.{$field}"]);
        self::assertCount(1, $groups, 'A style on a date is decided by its own group.');
        foreach ($groups as $key => $group) {
            $rules = array_map(static fn(array $rule): array => ['values' => array_map(
                static fn(mixed $value): string => FilterValueParser::dateInZone(Cast::toString($value), new \DateTimeZone($zone)),
                Cast::toStringList($rule['values'] ?? []),
            )] + $rule, $group['rules']);
            $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build($rules, $group['cell_source'], array_keys($this->instants));
            self::assertNotNull($query);
            $evaluator->applyWhenMatches($key, array_fill_keys($this->fetchIds($query->sql, $query->bindings, 'media_file_id'), true));
        }
        $ids = [];
        foreach ($this->instants as $id => $instant) {
            $value = $stored === null ? self::stored(self::INSTANT_FIELDS["{$source}.{$field}"], $instant) : $stored[$id];
            if ($evaluator->evaluate("{$source}.{$field}", $value, $id) !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function keySetIds(array $rule): array
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);
        $factory = new SqliteRunnerFactory();
        $clock = new SystemMonotonicClock();
        $state = self::state($rule);
        $probe = new ConnectionChangeProbe($this->main, $factory, $logger, $handler);
        $shared = \Tests\Support\Web\SharedQuerySetsFixture::store($this->main, $logger);
        $rollups = new CalculatedRollupMaterializer($clock, $this->main, $factory, $logger, $handler, new MediaTableQueryBuilder(), $probe, $shared);
        $rollups->materializeForRequest($state, []);
        $sets = new FilterSetMaterializer($clock, $this->main, $factory, $logger, $handler, new FilterConditionBuilder(), $probe, $shared);
        $offered = (new FilterConditionBuilder())->collectFilterSetSources([$rule], $state->useMaterializedCalcRollups);
        $sets->materializeForRequest($state);
        self::assertCount(count($offered), $state->materializedFilterSets, json_encode($rule, JSON_THROW_ON_ERROR) . ' lost its key set');
        $ids = $this->idsOf($state);
        $sets->dropKeptSets();
        $rollups->cleanup();

        return $ids;
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function whenIds(array $rule): array
    {
        $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build([$rule], null, array_keys($this->instants));
        self::assertNotNull($query);

        return $this->fetchIds($query->sql, $query->bindings, 'media_file_id');
    }

    /** @return list<int> */
    private function idsOf(MediaQueryState $state): array
    {
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);

        return $this->fetchIds($query->sql, $query->bindings, 'id');
    }

    /**
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     * @return list<int>
     */
    private function fetchIds(string $sql, array $bindings, string $column): array
    {
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($sql, $bindings, 'filter date', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $sql);
        $ids = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row[$column] ?? null), $result->getValue())));
        sort($ids);

        return $ids;
    }

    /** @param array<string, mixed> $rule */
    private static function state(array $rule): MediaQueryState
    {
        return MediaQueryState::forFilterRules([$rule]);
    }

    /**
     * One file with a title for each instant.
     *
     * @param list<int> $instants
     */
    private function seed(array $instants): void
    {
        foreach ($instants as $index => $at) {
            $id = $index + 1;
            $this->instants[$id] = $at;
            $canonical = self::stored('canonical', $at);
            $worded = self::stored('worded', $at);
            $this->insert('media_titles', ['id' => $id, 'kind' => 'movie', 'title' => "T{$id}", 'title_path' => "/m/T{$id}", 'added_at' => $at]);
            $this->insert('media_title_details', ['media_title_id' => $id, 'release_date' => $canonical]);
            $this->insert('media_items', ['id' => $id, 'media_title_id' => $id]);
            $this->insert('media_files', ['id' => $id, 'media_item_id' => $id, 'file_path' => "/m/T{$id}/a.mkv", 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_mtime' => $at, 'created_at' => $canonical]);
            $this->insert('mediainfo_general_tracks', ['media_file_id' => $id, 'encoded_date' => $worded]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'encoded_date' => $worded]);
            $this->insert('mediaserver_titles', ['media_title_id' => $id, 'connection_id' => 3, 'service' => 'plex', 'remote_id' => "t{$id}", 'remote_added_at' => $canonical]);
            $this->insert('mediamanager_files', ['media_file_id' => $id, 'connection_id' => 2, 'service' => 'radarr', 'remote_file_id' => $id, 'remote_added_at' => $canonical]);
        }
    }

    /**
     * One row of `$table`, with a blank in every other column that takes no NULL.
     *
     * @param array<string, int|string> $values
     */
    private function insert(string $table, array $values): void
    {
        $result = $this->db->query("PRAGMA table_info('{$table}')");
        self::assertNotFalse($result);
        $known = [];
        while ($column = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = Cast::toString($column['name']);
            $known[] = $name;
            if (Cast::toInt($column['notnull']) === 1 && Cast::toInt($column['pk']) === 0 && !array_key_exists($name, $values)) {
                $values[$name] = str_contains(strtoupper(Cast::toString($column['type'])), 'TEXT') ? '' : 0;
            }
        }
        $values = array_intersect_key($values, array_flip($known));
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES ('
            . implode(', ', array_map(static fn(int|string $value): string => is_int($value) ? (string) $value : "'{$value}'", $values)) . ')');
    }

    /** An instant as a column of this kind stores it. */
    private static function stored(string $kind, int $at): string
    {
        return match ($kind) {
            'canonical' => gmdate('Y-m-d H:i:s', $at),
            'worded'    => gmdate('Y-m-d H:i:s', $at) . ' UTC',
            default     => (string) $at,
        };
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . "\n" . $sql);
    }
}
