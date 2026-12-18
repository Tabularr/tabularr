<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\Web\Models\MediaQueryState;
use App\Web\PresetPreview\EverySourceVisible;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * A filter and a style with the same rule find the same files, over 80 files of odd values in
 * every text, number, and date column of the file, MediaInfo, and title sources. The filter's
 * SQL is the answer, and a style on a date is answered by its own group, as the table answers it.
 */
final class FilterStyleAgreementTest extends TestCase
{
    private const int FILES = 80;
    private static SqliteConnection $db;

    private const array TEXTS = [
        null, '', ' ', 'Alpha', 'alpha', 'ALPHA', ' Alpha ', 'Ä', 'ä', 'Émile', 'émile', 'EMILE', 'a%b', 'a_b', 'axb', 'a\\b', '100%',
        "it's", '日本語', 'ß', 'SS', 'İstanbul', 'istanbul', '10', '9', '-1', '1e3', '0', 'NaN', '[]', '2024-03-10 02:30:00',
        '2024-01-01T00:00:00Z', '2023-12-31', 'Alpha Beta', "tab\there", "nl\nx", 'ﬁle', 'Ǆ', 'ǅ',
    ];
    private const array INTS = [null, 0, -1, 1, 2, 5, 10, 24, 1000, 1080, 1700000000, 4000000000, 9007199254740993, PHP_INT_MAX, PHP_INT_MIN + 1, -5000000000];
    private const array REALS = [null, 0.0, -0.5, 1.5, 23.976, 2.0, 1e300, -1e300, 5400.25, 0.1];
    private const array DATES = [
        null, '', '2024-03-10 02:30:00', '2024-03-10 10:30:00', '2024-11-03 01:30:00', '2023-12-31 23:59:59', '2024-01-01 00:00:00',
        '2024-01-01T00:00:00Z', '2024-01-01 00:00:00 UTC', 'UTC 2024-01-01 00:00:00', '2024-01-01', '2024-01-01T05:00:00+05:00', 'garbage', '1970-01-01 00:00:00',
        '9999-12-31 23:59:59', '2024-02-29', '2024-06-15 12:00:00',
    ];
    /** The dates the app writes itself, DbClock's text. */
    private const array APP_DATES = [null, '2024-03-10 02:30:00', '2024-03-10 10:30:00', '2024-11-03 01:30:00', '2023-12-31 23:59:59', '2024-01-01 00:00:00', '1970-01-01 00:00:00', '9999-12-31 23:59:59', '2024-06-15 12:00:00'];
    private const array RULE_VALUES = [
        'Alpha', 'alpha', 'ä', 'Ä', 'émile', 'É', 'a%b', 'a_b', '%', '_', '\\', "it's", '日本', 'ß', 'ss', 'i', 'İ', ' Alpha', 'Alpha ', 'ﬁ', 'ǅ',
        '0', '1', '-1', '2', '10', '1.5', '-0.5', '1e3', '1000', '1080', '24', '23.976', '9007199254740993', '9007199254740992', '99999999999999999999', '1e20', '-1e20',
        '4GB', '1 GiB', '1.5k', '90m', '1h 30m', '5400.25', '2024', '2024-01', '2024-01-01', '2023-12-31', '2024-03-10', '2024-01-01 00:00:00', '1700000000', 'today',
        '+5', '.5', '5.', ' 5 ', '0x10',
    ];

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
        self::exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure(self::$db);
        mt_srand(20261125);
        self::seed();
    }

    public function testAStyleMarksTheFilesTheFilterFinds(): void
    {
        $sources = ['file', 'general', 'title'];
        $report = [];
        $checked = 0;
        $skipTypes = ['presence', 'id_map', 'name_map', 'title_tag_set', 'resolution', 'filename'];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', $key, 2);
            if (!in_array($source, $sources, true) || in_array($meta['type'] ?? '', $skipTypes, true) || ($meta['json_blob'] ?? false)) {
                continue;
            }
            if (MediaColumnReferenceCatalog::holdsJsonNameList($source, $field) || MediaColumnReferenceCatalog::holdsJsonNameKeys($source, $field) || in_array($field, ['person', 'actors', 'directors', 'writers', 'producers', 'tag_count', 'title_tags', 'library_id'], true)) {
                continue;
            }
            $cells = $this->cells($key);
            if ($cells === null) {
                continue;
            }
            foreach (Cast::toStringList($meta['operators'] ?? []) as $operator) {
                foreach (in_array($operator, ['is_null', 'is_not_null'], true) ? [[]] : array_map(static fn(string $v): array => [$v], self::RULE_VALUES) as $values) {
                    $rule = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values, 'connector' => 'and', 'enabled' => true];
                    if (FilterRuleReader::matchesNothing(FilterRuleReader::read($rule))) {
                        continue;
                    }
                    $sql = $this->filterIds($rule);
                    $style = self::style($source, $field, $operator, $values);
                    self::answerGroups($style, $key, array_keys($cells));
                    $marked = [];
                    foreach ($cells as $id => $raw) {
                        if ($style->evaluate($key, $raw, $id) !== null) {
                            $marked[] = $id;
                        }
                    }
                    $checked++;
                    $onlySql = array_values(array_diff($sql, $marked));
                    $onlyStyle = array_values(array_diff($marked, $sql));
                    if ($onlySql !== [] || $onlyStyle !== []) {
                        $report[] = sprintf("%s [%s] %s %s | filter only: %s | style only: %s", $key, Cast::toString($meta['type'] ?? '?'), $operator, json_encode($values, JSON_UNESCAPED_UNICODE), self::shown($cells, $onlySql), self::shown($cells, $onlyStyle));
                    }
                }
            }
        }
        self::assertGreaterThan(10000, $checked);
        self::assertSame([], array_slice($report, 0, 20), count($report) . ' rules differ');
    }

    /** @return array<int, string|int|float|null>|null */
    private function cells(string $key): ?array
    {
        $state = self::state([]);
        $query = (new MediaTableQueryBuilder())->buildRowsByIdQuery($state, range(1, self::FILES), [$key]);
        $result = (new SqliteStatementRunner(self::$db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'probe', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $cells = [];
        foreach ($result->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $col = 'col_' . str_replace('.', '_', $key);
            if (!array_key_exists($col, $row)) {
                $col = str_starts_with($key, 'file.') ? substr($key, 5) : $col;
            }
            if (!array_key_exists($col, $row)) {
                return null;
            }
            $value = $row[$col];
            $cells[$id] = is_string($value) || is_int($value) || is_float($value) ? $value : null;
        }
        ksort($cells);

        return $cells;
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function filterIds(array $rule): array
    {
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery(self::state([$rule]));
        $result = (new SqliteStatementRunner(self::$db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'probe', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);
        $ids = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue())));
        sort($ids);

        return $ids;
    }

    /** @param list<array<string, mixed>> $rules */
    private static function state(array $rules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $rules;

        return $state;
    }

    /** @param list<string> $values */
    private static function style(string $source, string $field, string $operator, array $values): StyleEvaluator
    {
        $preset = new UiPreset(1, 'style', 'Style', false, false, ['version' => 1, 'styles' => [[
            'id' => 's', 'columns' => [['source' => $source, 'field' => $field]], 'operator' => $operator, 'values' => $values, 'decoration' => ['icon' => 'fa-star'],
        ]]], '', '');

        return new StyleEvaluator([$preset], new EverySourceVisible());
    }

    /** @param list<int> $ids */
    private static function answerGroups(StyleEvaluator $style, string $key, array $ids): void
    {
        foreach ($style->whenGroupsFor([$key]) as $groupKey => $group) {
            $query = (new \App\Web\Query\StyleWhenQueryBuilder(new \App\Web\Query\FilterConditionBuilder()))->build($group['rules'], $group['cell_source'], $ids);
            $matches = [];
            if ($query !== null) {
                $result = (new SqliteStatementRunner(self::$db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'probe', 'Test');
                self::assertTrue($result->isSuccess(), $result->getMessage());
                foreach ($result->getValue() as $row) {
                    $id = RowCast::int($row['media_file_id'] ?? null);
                    $track = RowCast::nullableInt($row['track'] ?? null);
                    if ($track === null) {
                        $matches[$id] = true;
                    } else {
                        $matches[$id] = [$track => true];
                    }
                }
            }
            $style->applyWhenMatches($groupKey, $matches);
        }
    }

    private static function exec(string $sql): void
    {
        self::assertTrue(self::$db->exec($sql), self::$db->lastErrorMsg() . "\n" . $sql);
    }

    /**
     * The first few cells of `$ids`, for the failure message.
     *
     * @param array<int, string|int|float|null> $cells
     * @param list<int> $ids
     */
    private static function shown(array $cells, array $ids): string
    {
        $shown = [];
        foreach (array_slice($ids, 0, 4) as $id) {
            $shown[] = var_export($cells[$id] ?? null, true);
        }

        return implode(', ', $shown);
    }

    /** @param list<mixed> $pool */
    private static function pick(array $pool): mixed
    {
        return $pool[mt_rand(0, count($pool) - 1)];
    }

    private static function seed(): void
    {
        self::exec('PRAGMA foreign_keys = OFF');
        self::exec('PRAGMA ignore_check_constraints = ON');
        for ($id = 1; $id <= self::FILES; $id++) {
            $title = $id % 7 === 0 ? null : (int) ceil($id / 2);
            if ($title !== null && $id % 2 === 1) {
                self::fill('media_titles', ['id' => $title, 'kind' => 'movie', 'title_path' => "/m/T{$title}"]);
                self::fill('media_title_details', ['media_title_id' => $title]);
                self::fill('media_items', ['id' => $title, 'media_title_id' => $title, 'kind' => 'media', 'video_item_id' => null, 'extra_key' => null, 'media_title_extra_id' => null]);
            }
            self::fill('media_files', ['id' => $id, 'media_item_id' => $title !== null && (self::$titleMade[$title] ?? false) ? $title : null, 'file_path' => "/m/T{$id}/f{$id}.mkv", 'filename' => "f{$id}.mkv", 'library_id' => 1, 'deleted_at' => null]);
            if ($id % 5 !== 0) {
                self::fill('mediainfo_general_tracks', ['media_file_id' => $id, 'derivation_version' => MediaInfoDerivation::VERSION]);
            }
        }
    }

    /** @var array<int, bool> */
    private static array $titleMade = [];

    /** A reference to a random text of `$kind`, or NULL for an empty one, as the app writes it. */
    private static function sharedString(int $kind): ?int
    {
        $text = self::pick(self::TEXTS);
        if (!is_string($text) || $text === '') {
            return null;
        }
        self::exec('INSERT INTO shared_strings (kind, hash, value) VALUES (' . $kind . ', ' . SharedStrings::hash($text) . ", '" . str_replace("'", "''", $text) . "')");

        return self::$db->lastInsertRowID();
    }

    /** @param array<string, int|string|null> $values */
    private static function fill(string $table, array $values): void
    {
        if ($table === 'media_titles') {
            self::$titleMade[Cast::toInt($values['id'])] = true;
        }
        $columns = [];
        $result = self::$db->query("PRAGMA table_info('{$table}')");
        self::assertNotFalse($result);
        while ($column = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = Cast::toString($column['name']);
            $type = strtoupper(Cast::toString($column['type']));
            $required = Cast::toInt($column['notnull']) === 1;
            if (array_key_exists($name, $values)) {
                $columns[$name] = $values[$name];
                continue;
            }
            if ((Cast::toInt($column['pk']) === 1 && $name === 'id') || str_starts_with($name, 'deleted') || str_starts_with($name, 'missing')) {
                continue;
            }
            $value = match (true) {
                SharedStrings::referenceKind($table, $name) !== null => self::sharedString(Cast::toInt(SharedStrings::referenceKind($table, $name))),
                str_ends_with($name, '_at') => self::pick(self::APP_DATES),
                str_contains($name, 'date') => self::pick(self::DATES),
                str_contains($type, 'INT') => self::pick(self::INTS),
                str_contains($type, 'REAL') || str_contains($type, 'NUM') => self::pick(self::REALS),
                default => self::pick(self::TEXTS),
            };
            if ($value === null && $required) {
                $value = str_contains($type, 'INT') || str_contains($type, 'REAL') ? 0 : 'x';
            }
            $columns[$name] = $value;
        }
        $names = implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', array_keys($columns)));
        $sql = implode(', ', array_map(
            static fn(mixed $value): string => match (true) {
                $value === null => 'NULL',
                is_int($value) => (string) $value,
                is_float($value) => var_export($value, true),
                default => "'" . str_replace("'", "''", Cast::toString($value)) . "'",
            },
            $columns,
        ));
        self::exec("INSERT INTO {$table} ({$names}) VALUES ({$sql})");
    }
}
