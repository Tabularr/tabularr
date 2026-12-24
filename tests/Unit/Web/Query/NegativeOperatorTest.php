<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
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
use App\MediaInfo\MediaInfoDerivation;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\MetadataProvider\Details\DetailRole;
use App\Web\Models\MediaQueryState;
use App\Web\PresetPreview\EverySourceVisible;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\StyleWhenQueryBuilder;
use App\Web\Query\TrackFilterConditions;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\StubConnectionRegistry;

/**
 * A negative operator is the complement of its positive form on every field, in every form a
 * rule compiles to: the filter's own SQL, the key set a table request reads it from, and a
 * style's Only When. So it matches a file with no value, and `is_not_null` drops those files.
 * On a video, audio, or subtitle track it is the complement among the files MediaInfo has read,
 * because a read file with no track of a kind has none, while the tracks of a file MediaInfo has
 * not read, files 3 and 4 here, are unknown.
 *
 * | file | holds |
 * |------|-------------------------------------------------------------------|
 * | 1 | every satellite row, each column filled with `Alpha` or 2 |
 * | 2 | every satellite row, each column empty |
 * | 3 | a title with no satellite row |
 * | 4 | no item, so no title |
 * | 5 | every row filled with `Other` or 3, with `Alpha` beside it in each list |
 *
 * Files 1 and 5 lie in the library folders 2 and 3, and the others in none.
 */
final class NegativeOperatorTest extends TestCase
{
    private const array FILES = [1, 2, 3, 4, 5];

    /** The files MediaInfo has read, which hold a general row. */
    private const array READ = [1, 2, 5];
    private const string NOW = '2024-01-01 00:00:00';

    /** The values tried for a positive rule, whose first match is the value under test. */
    private const array VALUES = [
        'Alpha', '2', '1', '2024-01-01', '2024-01-01 00:00:00', 'linked', 'analyzed', 'aired', 'season', 'id', 'sure', 'matched', '480p', '4K', 'movie',
        'alpha', 'a1.mkv', 'a1.nfo', 'read', 'mkv', '/m/T1', '/m/T1/a1.mkv', 'a1', '640', '480', '1001', '3', '4', '5', '6', '7', '8', '9', '0', '12', '50', '100', 'unknown', 'unparsed', 'good', 'MKV Video', 'T1', '/m',
    ];

    /**
     * The fields no file of the library holds a tried value of, which prove the rule on files
     * without one alone.
     */
    private const array UNMATCHED = [
        'calc_file.parse_state', 'calc_file.duplicate_group_size', 'calc_title.missing_entry_count', 'calc_volume.missing_entry_count',
        'calc_general.container_overhead_bytes', 'calc_audio.default_count', 'calc_audio.forced_count', 'calc_audio.commentary_count',
        'calc_text.forced_count', 'calc_text.default_count', 'calc_text.sdh_count',
        'calc_file.version_count', 'calc_file.video_filename', 'calc_file.directory_file_count', 'calc_file.directory_extension_count',
        'mediamanager_title.artist_remote_id',
    ];

    /** The sources with no field that asks for a missing value, or whose fields every file has. */
    private const array ALWAYS_VALUED = ['calc_people', 'calc_entry'];

    private static SqliteConnection $db;
    /** @var array<string, int> */
    private static array $remoteIds = [];
    private static MainDatabase $main;

    public static function setUpBeforeClass(): void
    {
        self::$db = new SqliteConnection(':memory:');
        self::$main = new class (self::$db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema(self::$main, new SchemaDdlOperations(self::$main, self::createStub(LoggerInterface::class))))->create();
        self::exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure(self::$db);
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db->close();
    }

    /**
     * The files a negative rule on `$source` can decide: all of them, but on a track only the
     * files MediaInfo has read.
     *
     * @param list<int> $files
     * @return list<int>
     */
    private static function decidable(string $source, array $files): array
    {
        return isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$source]) ? array_values(array_intersect($files, self::READ)) : $files;
    }

    /** @return array<string, array{string}> */
    public static function sources(): array
    {
        $sources = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            $source = Cast::toString($group['group'] ?? '');
            $sources[$source] = [$source];
        }

        return $sources;
    }

    #[DataProvider('sources')]
    public function testANegativeOperatorMatchesEveryFileItsPositiveFormDoesNot(string $source): void
    {
        $unmatched = [];
        foreach (self::fields($source) as $field => $meta) {
            $operators = Cast::toStringList($meta['operators'] ?? []);
            foreach (['neq' => 'eq', 'not_contains' => 'contains', 'has_none' => 'has_any'] as $negative => $positive) {
                if (!in_array($negative, $operators, true)) {
                    continue;
                }
                [$value, $matched] = $this->firstMatchingValue($source, $field, $positive);
                if ($matched === []) {
                    $unmatched[] = "{$source}.{$field}";
                }
                $expected = self::decidable($source, array_values(array_diff(self::FILES, $matched)));
                foreach ($this->answers(self::rule($source, $field, $negative, [$value])) as $form => $ids) {
                    self::assertSame($expected, $ids, "{$source}.{$field} {$negative} \"{$value}\", {$form}");
                }
            }
        }

        self::assertSame(array_values(array_intersect(self::UNMATCHED, $unmatched)), array_values(array_unique($unmatched)), 'no file holds a tried value');
    }

    /** A file without a value is in every negative rule and in no other one that takes a value. */
    #[DataProvider('sources')]
    public function testAFileWithNoValueMatchesTheNegativeOperatorsAlone(string $source): void
    {
        $checked = 0;
        foreach (self::fields($source) as $field => $meta) {
            $operators = Cast::toStringList($meta['operators'] ?? []);
            if (!in_array('is_not_null', $operators, true) || ($meta['type'] ?? '') === 'presence') {
                continue;
            }
            $without = array_values(array_diff(self::FILES, $this->filterIds(self::rule($source, $field, 'is_not_null', []))));
            foreach ($operators as $operator) {
                if ($without === [] || in_array($operator, ['is_null', 'is_not_null'], true)) {
                    continue;
                }
                $value = $this->firstMatchingValue($source, $field, $operators[0])[0];
                $kept = array_values(array_intersect($without, $this->filterIds(self::rule($source, $field, $operator, [$value]))));
                $expected = FilterValueConditions::isNegativeOperator($operator) ? self::decidable($source, $without) : [];
                // A tag count of none is a count, so a comparison with a number reads it.
                if ($field !== 'tag_count') {
                    self::assertSame($expected, $kept, "{$source}.{$field} {$operator} \"{$value}\"");
                    $checked++;
                }
            }
        }

        self::assertSame(in_array($source, self::ALWAYS_VALUED, true), $checked === 0, $checked . ' checks');
    }

    /** A numeric and a text comparison of two fields keep a file that has neither or only one of them. */
    public function testNotEqualKeepsAFileMissingEitherComparedField(): void
    {
        $checked = 0;
        $fields = [];
        foreach (array_keys(MediaTableMetadata::filterFields()) as $key) {
            [$source, $field] = explode('.', $key, 2);
            $described = FieldComparisonCatalog::field($source, $field);
            if ($described !== null) {
                $fields[$described['domain']][] = ['source' => $source, 'field' => $field];
            }
        }
        foreach ($fields as $domain => $operands) {
            $left = $operands[0];
            foreach (array_slice($operands, 1) as $right) {
                $compare = ['compare_to' => $right] + self::rule($left['source'], $left['field'], 'eq', []);
                // The resolver's own key makes a comparison invalid, so it matches nothing.
                unset($compare['resolved_lookup']);
                $equal = $this->filterIds($compare);
                $different = array_values(array_diff(self::FILES, $equal));
                foreach ($this->answers(['operator' => 'neq'] + $compare) as $form => $ids) {
                    self::assertSame($different, $ids, "{$domain}: {$left['source']}.{$left['field']} and {$right['source']}.{$right['field']}, {$form}");
                }
                $checked++;
            }
        }

        self::assertGreaterThan(100, $checked);
    }

    /** @return array<string, array{string, string}> */
    public static function lists(): array
    {
        return [
            'a title list'          => ['title', 'genres'],
            'a media manager list'  => ['mediamanager_title', 'genres'],
            'a media server list'   => ['plex_title', 'collections'],
            'a provider list'       => ['themoviedb_title', 'genres'],
            'a person'              => ['people', 'person'],
            'a person in one role'  => ['people', 'actor'],
            'a title person'        => ['title', 'directors'],
            'an alternate title'    => ['mediamanager_title', 'alternate_titles'],
            'a tag'                 => ['mediamanager_title', 'tags'],
            'a custom format'       => ['mediamanager_file', 'custom_formats'],
            'an audio track'        => ['audio', 'language'],
            'two entries of a file' => ['entry', 'name'],
        ];
    }

    #[DataProvider('lists')]
    public function testANegativeRuleOnAListDropsAFileWhoseListHoldsTheValueBesideAnother(string $source, string $field): void
    {
        self::assertSame([1, 5], $this->filterIds(self::rule($source, $field, 'eq', ['Alpha'])));
        foreach ($this->answers(self::rule($source, $field, 'neq', ['Alpha'])) as $form => $ids) {
            self::assertSame(self::decidable($source, [2, 3, 4]), $ids, $form);
        }
    }

    /**
     * A list is stored as `["Other","Alpha"]`, and a rule reads its values, never the brackets
     * around them or the comma between two. An empty list and a missing one hold no value at all.
     */
    #[DataProvider('lists')]
    public function testAListRuleNeverReadsTheBracketsOrTheCommaOfAStoredList(string $source, string $field): void
    {
        $operators = Cast::toStringList(self::fields($source)[$field]['operators'] ?? []);
        $checked = 0;
        foreach (['[', ']', '"', ',', '","', '[]'] as $value) {
            foreach (['contains' => 'not_contains', 'eq' => 'neq'] as $positive => $negative) {
                if (!in_array($positive, $operators, true) || FilterRuleReader::matchesNothing(FilterRuleReader::read(self::rule($source, $field, $positive, [$value])))) {
                    continue;
                }
                foreach ($this->answers(self::rule($source, $field, $positive, [$value])) as $form => $ids) {
                    self::assertSame([], $ids, "{$source}.{$field} {$positive} \"{$value}\", {$form}");
                }
                foreach ($this->answers(self::rule($source, $field, $negative, [$value])) as $form => $ids) {
                    self::assertSame(self::decidable($source, self::FILES), $ids, "{$source}.{$field} {$negative} \"{$value}\", {$form}");
                }
                $checked++;
            }
        }
        self::assertGreaterThan(0, $checked, "{$source}.{$field}");
    }

    public function testAPersonFieldIsEmptyWithoutACredit(): void
    {
        foreach ([['people', 'person'], ['people', 'actor'], ['title', 'person'], ['title', 'writers']] as [$source, $field]) {
            foreach ($this->answers(self::rule($source, $field, 'is_null', [])) as $form => $ids) {
                self::assertSame([2, 3, 4], $ids, "{$source}.{$field}, {$form}");
            }
            self::assertSame([1, 5], $this->filterIds(self::rule($source, $field, 'is_not_null', [])));
        }
    }

    /**
     * `is_null` finds every file `is_not_null` leaves out, one with no row included, in every
     * form, and a style marks the empty cell. A track rule asks about a track that is there.
     */
    #[DataProvider('sources')]
    public function testIsEmptyFindsEveryFileIsNotEmptyLeavesOut(string $source): void
    {
        $checked = 0;
        foreach (self::fields($source) as $field => $meta) {
            $operators = Cast::toStringList($meta['operators'] ?? []);
            if (!in_array('is_null', $operators, true) || !in_array('is_not_null', $operators, true) || ($meta['type'] ?? '') === 'presence') {
                continue;
            }
            $checked++;
            $expected = in_array($source, ['video', 'audio', 'text'], true) && $field !== 'resolution'
                ? array_diff([2], $this->filterIds(self::rule($source, $field, 'is_not_null', [])))
                : array_diff(self::FILES, $this->filterIds(self::rule($source, $field, 'is_not_null', [])));
            foreach ($this->answers(self::rule($source, $field, 'is_null', [])) as $form => $ids) {
                self::assertSame(array_values($expected), $ids, "{$source}.{$field} is_null, {$form}");
            }
            // A style on a date is the Only When answer above, which the database gives.
            if (($meta['type'] ?? '') !== 'unix_timestamp') {
                $style = self::style($source, $field, 'is_null');
                self::assertNotNull($style->evaluate("{$source}.{$field}", null, 1), "{$source}.{$field} is_null, style");
                self::assertSame(FilterValueConditions::holdsEmptyText($meta), $style->evaluate("{$source}.{$field}", '', 1) !== null, "{$source}.{$field} is_null on empty text, style");
                self::assertNull($style->evaluate("{$source}.{$field}", 'Alpha', 1), "{$source}.{$field} is_null, style");
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    /** @return array<string, array{string, string, string}> */
    public static function rowsAFileHasSeveralOf(): array
    {
        return [
            'an episode'              => ['entry', 'name', 'UPDATE media_entries SET name = NULL WHERE id = 51'],
            'a media manager episode' => ['mediamanager_entry', 'title', 'UPDATE mediamanager_entries SET title = NULL WHERE media_entry_id = 51'],
            'a media server episode'  => ['plex_entry', 'title', "UPDATE mediaserver_entries SET title = NULL WHERE media_entry_id = 51 AND service = 'plex'"],
            'a media server file'     => ['plex_file', 'edition_title', "UPDATE mediaserver_files SET edition_title = NULL WHERE media_file_id = 5 AND remote_library_id = 'Alpha' AND service = 'plex'"],
        ];
    }

    /** A file of two rows matches while either has no value, as it did before files without a row joined it. */
    #[DataProvider('rowsAFileHasSeveralOf')]
    public function testIsEmptyFindsAFileOneOfWhoseRowsHasNoValue(string $source, string $field, string $emptyOne): void
    {
        self::exec('SAVEPOINT one_empty');
        try {
            self::assertSame([2, 3, 4], $this->filterIds(self::rule($source, $field, 'is_null', [])));
            self::exec($emptyOne);
            foreach ($this->answers(self::rule($source, $field, 'is_null', [])) as $form => $ids) {
                self::assertSame([2, 3, 4, 5], $ids, $form);
            }
            self::assertSame([1, 5], $this->filterIds(self::rule($source, $field, 'is_not_null', [])));
        } finally {
            self::exec('ROLLBACK TO one_empty');
            self::exec('RELEASE one_empty');
        }
    }

    /**
     * A probe waits for a search and for the rules beside it, and finds what it finds alone. A rule
     * joined by OR is a group of its own.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<int> $expected
     */
    #[DataProvider('emptyBesideOthers')]
    public function testIsEmptyBesideASearchAndOtherRules(string $search, array $rules, array $expected): void
    {
        $state = self::state($rules[0]);
        $state->filterRules = $rules;
        $state->q = $search;

        self::assertSame([$expected, $expected], [self::idsOf($state), self::idsOf($state, true)]);
        $sql = (new MediaTableQueryBuilder())->buildAllIdsQuery($state)->sql;
        // A rule that reads a table of its own is not waited for, because it would be asked twice.
        $waits = $search !== '' || array_any($rules, static fn(array $rule): bool => $rule['operator'] !== 'is_null' && $rule['source'] === 'file');
        self::assertSame($waits, str_contains($sql, 'CASE WHEN'), $sql);
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, list<int>}> */
    public static function emptyBesideOthers(): iterable
    {
        foreach ([['entry', 'name'], ['plex_file', 'edition_title'], ['themoviedb_entry', 'name']] as [$source, $field]) {
            $empty = self::rule($source, $field, 'is_null', []);
            $avi = self::rule('file', 'file_extension', 'eq', ['avi']);
            yield "{$source} alone" => ['', [$empty], [2, 3, 4]];
            yield "{$source} and a search" => ['a3', [$empty], [3]];
            yield "{$source} and a rule" => ['', [$empty, self::rule('title', 'title', 'eq', ['Bare'])], [3]];
            yield "{$source} after a rule" => ['', [$avi, self::rule('title', 'studio', 'is_null', []), $empty], [2, 3, 4]];
            yield "{$source}, a rule, and a search" => ['a2', [$empty, $avi], [2]];
            yield "{$source} or a rule, and a search" => ['a5', [['connector' => 'or'] + $empty, $avi], [5]];
        }
    }

    /** Another server's row says nothing about the server a rule names. */
    public function testIsEmptyReadsTheRowsOfTheServerItNames(): void
    {
        self::exec('SAVEPOINT one_server');
        try {
            self::exec("DELETE FROM mediaserver_files WHERE media_file_id = 1 AND service = 'plex'");
            self::assertSame([1, 2, 3, 4], $this->filterIds(self::rule('plex_file', 'edition_title', 'is_null', [])));
            self::assertSame([2, 3, 4], $this->filterIds(self::rule('emby_file', 'edition_title', 'is_null', [])));
        } finally {
            self::exec('ROLLBACK TO one_server');
            self::exec('RELEASE one_server');
        }
    }

    /** A numbered track, the last one, and Same name a track, which must be there to hold another value. */
    public function testANegativeRuleOnOneTrackNeedsTheTrack(): void
    {
        foreach ([1, 'last'] as $track) {
            self::assertSame([2, 5], $this->filterIds(['track' => $track] + self::rule('audio', 'title', 'neq', ['Alpha'])), (string) $track);
        }
    }

    #[DataProvider('sources')]
    public function testAStyleMarksAnEmptyValueOfEveryColumnAsTheFilterKeepsIt(string $source): void
    {
        $checked = 0;
        foreach (self::fields($source) as $field => $meta) {
            // A style on a date is decided by the database, as a filter is.
            if (($meta['type'] ?? '') === 'unix_timestamp') {
                continue;
            }
            foreach (array_intersect(['neq', 'not_contains'], Cast::toStringList($meta['operators'] ?? [])) as $operator) {
                $value = self::readableValue($source, $field, $operator);
                $evaluator = self::style($source, $field, $operator, $value);
                foreach ([null, ''] as $empty) {
                    self::assertNotNull($evaluator->evaluate("{$source}.{$field}", $empty, 1), "{$source}.{$field} {$operator}");
                }
                self::assertNull($evaluator->evaluate("{$source}.{$field}", $value, 1), "{$source}.{$field} {$operator}");
                $checked++;
            }
        }
        // Every source has a field with a negative operator, a Yes or No field's `≠` included.
        self::assertGreaterThan(0, $checked);
    }

    /** A negative style whose value cannot be read marks nothing, as a filter with it finds nothing. */
    public function testAStyleWhoseValueCannotBeReadMarksNothing(): void
    {
        $checked = 0;
        foreach (array_keys(MediaTableMetadata::filterFields()) as $key) {
            [$source, $field] = explode('.', $key, 2);
            $read = FilterRuleReader::read(self::rule($source, $field, 'neq', ['Alpha']));
            if (!FilterRuleReader::matchesNothing($read)) {
                continue;
            }
            foreach ([null, '', '5', 'Alpha'] as $value) {
                self::assertNull(self::style($source, $field, 'neq')->evaluate($key, $value, 1), $key);
            }
            $checked++;
        }
        self::assertGreaterThan(200, $checked);
    }

    /** A style with no value marks nothing either, under any operator. */
    public function testAStyleWithNoValueMarksNothing(): void
    {
        foreach ([['file', 'filename', 'not_contains', 'a.mkv'], ['title', 'title_tags', 'has_none', ['x']], ['file', 'file_size', 'neq', '5']] as [$source, $field, $operator, $value]) {
            $style = static fn(array $values): StyleEvaluator => new StyleEvaluator(
                [new UiPreset(1, 'style', 'S', false, false, ['version' => 2, 'styles' => [[
                    'id' => 's', 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]], 'operator' => $operator, 'values' => $values, 'when' => [], 'decoration' => ['fillColor' => 'style-red'],
                ]]], '', '')],
                new EverySourceVisible(),
            );
            self::assertNull($style([])->evaluate($source . '.' . $field, $value, 1), $field);
            self::assertNull($style([''])->evaluate($source . '.' . $field, $value, 1), $field);
            self::assertNotNull($style(['1'])->evaluate($source . '.' . $field, $value, 1), $field);
        }
    }

    private static function readableValue(string $source, string $field, string $operator): string
    {
        $readable = array_find(
            self::VALUES,
            static fn(string $value): bool => !FilterRuleReader::matchesNothing(FilterRuleReader::read(self::rule($source, $field, $operator, [$value]))),
        );
        self::assertNotNull($readable, "{$source}.{$field} {$operator} reads none of the values");

        return $readable;
    }

    public function testAStyleReadsAWholeListForANegativeRule(): void
    {
        $evaluator = self::style('title', 'genres', 'neq');

        self::assertNull($evaluator->evaluate('title.genres', 'Other', 1, 1, 2, ['Alpha', 'Other']));
        self::assertNotNull($evaluator->evaluate('title.genres', 'Other', 1, 0, 2, ['Other', 'Third']));
        self::assertNotNull(self::style('title', 'genres', 'eq')->evaluate('title.genres', 'Alpha', 1, 0, 2, ['Alpha', 'Other']));
    }

    /**
     * The rule's files in each form a rule compiles to.
     *
     * @param array<string, mixed> $rule
     * @return array<string, list<int>>
     */
    private function answers(array $rule): array
    {
        return [
            'filter'     => $this->filterIds($rule),
            'every file' => self::idsOf(self::state($rule), true),
            'key set'    => $this->keySetIds($rule),
            'Only When'  => $this->whenIds($rule),
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function filterIds(array $rule): array
    {
        return self::idsOf(self::state($rule));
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
        $probe = new ConnectionChangeProbe(self::$main, $factory, $logger, $handler);
        $shared = \Tests\Support\Web\SharedQuerySetsFixture::store(self::$main, $logger);
        $rollups = new CalculatedRollupMaterializer($clock, self::$main, $factory, $logger, $handler, new MediaTableQueryBuilder(), $probe, $shared);
        $rollups->materializeForRequest($state, []);
        $sets = new FilterSetMaterializer($clock, self::$main, $factory, $logger, $handler, new FilterConditionBuilder(), $probe, $shared);
        $offered = (new FilterConditionBuilder())->collectFilterSetSources([$rule], $state->useMaterializedCalcRollups);
        $sets->materializeForRequest($state);
        self::assertCount(count($offered), $state->materializedFilterSets, json_encode($rule, JSON_THROW_ON_ERROR) . ' lost its key set');
        $ids = self::idsOf($state);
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
        $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build([$rule], null, self::FILES);
        self::assertNotNull($query);

        return self::fetchIds($query->sql, $query->bindings, 'media_file_id');
    }

    /** @return list<int> */
    private static function idsOf(MediaQueryState $state, bool $everyFile = false): array
    {
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state, $everyFile);

        return self::fetchIds($query->sql, $query->bindings, 'id');
    }

    /**
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     * @return list<int>
     */
    private static function fetchIds(string $sql, array $bindings, string $column): array
    {
        $result = (new SqliteStatementRunner(self::$db, self::createStub(LoggerInterface::class)))->fetchAll($sql, $bindings, 'negative operator', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $sql);
        $ids = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row[$column] ?? null), $result->getValue())));
        sort($ids);

        return $ids;
    }

    /**
     * The first tried value the positive form matches some but not every file by, and its files.
     *
     * @return array{string, list<int>}
     */
    private function firstMatchingValue(string $source, string $field, string $operator): array
    {
        $taken = null;
        foreach (self::VALUES as $value) {
            $rule = self::rule($source, $field, $operator, [$value]);
            if (FilterRuleReader::matchesNothing(FilterRuleReader::read($rule))) {
                continue;
            }
            $ids = $this->filterIds($rule);
            if ($ids !== [] && $ids !== self::FILES) {
                return [$value, $ids];
            }
            $taken ??= $value;
        }
        self::assertNotNull($taken, "{$source}.{$field} reads none of the values");

        return [$taken, $this->filterIds(self::rule($source, $field, $operator, [$taken]))];
    }

    /** @param array<string, mixed> $rule */
    private static function state(array $rule): MediaQueryState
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
        $state->filterRules = [$rule];

        return $state;
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $operator, array $values): array
    {
        return [
            'source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values, 'connector' => 'and', 'enabled' => true,
            // A tag named Alpha, as the resolver embeds it.
            'resolved_lookup' => $values === ['Alpha']
                ? ['tag_ids' => [2], 'ids_by_type' => ['sonarr' => [2]], 'connection_ids_by_type' => ['sonarr' => [2]]]
                : [],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function fields(string $source): array
    {
        $fields = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            if (str_starts_with($key, $source . '.')) {
                $fields[substr($key, strlen($source) + 1)] = Cast::toStringKeyedArray($meta);
            }
        }

        return $fields;
    }

    private static function style(string $source, string $field, string $operator, string $value = 'Alpha'): StyleEvaluator
    {
        $preset = new UiPreset(1, 'style', 'Style', false, false, ['version' => 1, 'styles' => [[
            'id' => 's', 'columns' => [['source' => $source, 'field' => $field]], 'operator' => $operator, 'values' => [$value], 'decoration' => ['icon' => 'fa-star'],
        ]]], '', '');

        // Both providers keep Detailed, so their Details groups are there to style.
        $connections = StubConnectionRegistry::of([
            ...array_map(StubConnectionRegistry::connection(...), ['radarr', 'sonarr', 'plex', 'jellyfin', 'emby']),
            ...array_map(static fn(string $type): Connection => new Connection($type, $type, $type, true, 'localhost', 1, false, '', 'test', '', detailsKept: DetailsKept::Detailed), ['themoviedb', 'thetvdb']),
        ]);

        $libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/m', 'movie', 1, null, false, readNfo: true)])]);

        return new StyleEvaluator([$preset], new MediaServerGroupVisibility(new ProviderAvailability($connections, $libraries)));
    }

    private static function exec(string $sql): void
    {
        self::assertTrue(self::$db->exec($sql), self::$db->lastErrorMsg() . "\n" . $sql);
    }

    private static function seed(): void
    {
        self::exec('PRAGMA foreign_keys = OFF');
        self::exec('PRAGMA ignore_check_constraints = ON');
        foreach ([1 => 'radarr', 2 => 'sonarr', 3 => 'plex', 4 => 'jellyfin', 5 => 'emby', 6 => 'themoviedb', 7 => 'thetvdb'] as $id => $type) {
            self::exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES ({$id}, '{$type}', '{$type}', '{$type}', 1)");
        }
        self::exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (2, 2, 0, 'Alpha'), (3, 2, 0, 'Other')");
        // People 4 and 5 bear the names of 2 and 3 for the credits TheTVDB's connection writes.
        foreach ([4 => 'Alpha', 5 => 'Other'] as $id => $name) {
            self::fill('people', null, ['id' => $id, 'name' => $name]);
        }
        foreach ([2 => 'Alpha', 3 => 'Other'] as $id => $name) {
            self::fill('people', null, ['id' => $id, 'name' => $name]);
            self::fill('mediamanager_custom_formats', null, ['id' => $id, 'connection_id' => 2, 'remote_id' => $id, 'name' => $name]);
            self::fill('tags', null, ['id' => $id, 'tag_key' => strtolower($name), 'label' => $name]);
        }
        foreach ([3 => 'plex', 4 => 'jellyfin', 5 => 'emby'] as $connection => $service) {
            foreach (['Alpha', 'Other'] as $library) {
                self::fill('mediaserver_libraries', null, ['connection_id' => $connection, 'service' => $service, 'remote_library_id' => $library, 'title' => $library]);
            }
        }

        // Files 1 and 5 lie in the folders 2 and 3 of their libraries, and the others in no library folder.
        foreach ([2 => '/m/T1', 3 => '/m/T5'] as $id => $folder) {
            self::fill('libraries', null, ['id' => $id, 'name' => "Library {$id}", 'deleted_at' => null]);
            self::fill('library_paths', null, ['id' => $id, 'library_id' => $id, 'path' => $folder, 'deleted_at' => null]);
        }
        foreach ([1 => 'Alpha', 2 => null, 5 => 'Other'] as $file => $word) {
            self::seedFile($file, $word);
        }
        self::fill('media_titles', null, ['id' => 3, 'kind' => 'series', 'title' => 'Bare', 'title_path' => '/m/T3']);
        self::fill('media_items', null, ['id' => 3, 'media_title_id' => 3, 'kind' => 'media']);
        self::fill('media_files', null, ['id' => 3, 'media_item_id' => 3, 'file_path' => '/m/T3/a3.avi', 'filename' => 'a3.avi', 'file_extension' => 'avi', 'file_size' => 7]);
        self::fill('media_files', null, ['id' => 4, 'file_path' => '/n/loose/a4.avi', 'filename' => 'a4.avi', 'file_extension' => 'avi', 'file_size' => 7]);
    }

    /** File `$id` of title `$id`, with a row in every satellite, filled with `$word` or empty. */
    private static function seedFile(int $id, ?string $word): void
    {
        $title = ['media_title_id' => $id];
        self::fill('media_titles', $word, ['id' => $id, 'kind' => $word === 'Alpha' ? 'movie' : 'series', 'title' => $word ?? '', 'title_path' => "/m/T{$id}"]);
        self::fill('media_title_details', $word, $title);
        self::fill('media_items', $word, ['id' => $id, 'kind' => 'media', 'video_item_id' => null, 'extra_key' => null, 'media_title_extra_id' => null] + $title);
        self::fill('media_files', $word, ['id' => $id, 'media_item_id' => $id, 'file_path' => "/m/T{$id}/a{$id}.mkv", 'filename' => "a{$id}.mkv", 'file_extension' => $word === 'Alpha' ? 'mkv' : 'avi', 'library_id' => $word === 'Alpha' ? 2 : 3]);
        self::fill('media_volumes', $word, ['id' => $id, 'number' => $id] + $title);
        // The last file holds two entries, the second of which holds what the first file's does.
        foreach ($word === 'Other' ? ['Other', 'Alpha'] : [$word] as $position => $entryWord) {
            $entry = $id * 10 + $position;
            self::fill('media_entries', $entryWord, ['id' => $entry, 'media_volume_id' => $id, 'number' => $position + 1] + $title);
            self::fill('media_entry_items', $word, ['media_entry_id' => $entry, 'media_item_id' => $id, 'position' => $position + 1] + $title);
            self::fill('mediamanager_entries', $entryWord, ['media_entry_id' => $entry, 'connection_id' => 2, 'service' => 'sonarr']);
            foreach ([3 => 'plex', 4 => 'jellyfin', 5 => 'emby'] as $connection => $service) {
                self::fill('mediaserver_entries', $entryWord, ['media_entry_id' => $entry, 'connection_id' => $connection, 'service' => $service]);
            }
        }
        foreach (['mediainfo_general_tracks', 'mediainfo_music_tags', 'media_file_releases'] as $table) {
            self::fill($table, $word, ['media_file_id' => $id] + ($table === 'mediainfo_general_tracks' ? ['derivation_version' => MediaInfoDerivation::VERSION] : []));
        }
        // The download a subtitle manager recorded for the file, which New Subtitles listed.
        self::fill('media_new_subtitles', $word, ['media_item_id' => $id, 'media_file_id' => $id, 'track_number' => null, 'subtitle_hash' => 'hash' . $id, 'source_kind' => 'bazarr']);
        self::fill('media_subtitle_downloads', $word, ['subtitle_hash' => 'hash' . $id, 'connection_id' => 1, 'outcome' => 'found', 'provider' => $word ?? '', 'score' => $word === null ? null : ($word === 'Alpha' ? 2 : 3)]);
        foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
            self::fill($table, $word, ['media_file_id' => $id, 'stream_kind_order' => 0, 'width' => $word === null ? null : 640, 'height' => $word === null ? null : 480]);
            if ($word === 'Other') {
                self::fill($table, 'Alpha', ['media_file_id' => $id, 'stream_kind_order' => 1, 'title' => 'Third', 'width' => 3840, 'height' => 2160]);
            }
        }
        self::assertTrue(self::$db->exec(MediaInfoTrackFigures::writeSql('g.media_file_id = ' . $id)));
        self::fill('mediamanager_titles', $word, ['connection_id' => 2, 'service' => 'sonarr'] + $title);
        self::fill('mediamanager_volumes', $word, ['media_volume_id' => $id, 'connection_id' => 2, 'service' => 'sonarr']);
        self::fill('mediamanager_files', $word, ['id' => $id, 'media_file_id' => $id, 'connection_id' => 2, 'service' => 'sonarr']);
        foreach ([3 => 'plex', 4 => 'jellyfin', 5 => 'emby'] as $connection => $service) {
            $row = ['connection_id' => $connection, 'service' => $service, 'remote_library_id' => $word ?? 'None', 'matched_another_work' => 0];
            self::fill('mediaserver_titles', $word, $row + $title);
            self::fill('mediaserver_volumes', $word, ['media_volume_id' => $id] + $row);
            self::fill('mediaserver_files', $word, ['media_file_id' => $id] + $row);
            if ($word === 'Other') {
                self::fill('mediaserver_files', 'Alpha', ['media_file_id' => $id, 'remote_library_id' => 'Alpha'] + $row);
            }
        }
        foreach ([6 => 'themoviedb', 7 => 'thetvdb'] as $connection => $type) {
            $row = ['connection_id' => $connection, 'service' => $type];
            self::fill('metadataprovider_titles', $word, $row + $title + ['match_kind' => 'id', 'match_method' => $word, 'episode_order' => 'aired', 'episodes_fetched_at' => self::NOW]);
            // What the episode map works out for the provider row lives in a table of its own.
            $providerRow = Cast::toInt(self::$db->querySingle("SELECT id FROM metadataprovider_titles WHERE media_title_id = {$id} AND connection_id = {$connection}"));
            self::fill('metadataprovider_episode_map_titles', $word, ['provider_title_id' => $providerRow]);
            self::fill('metadataprovider_volumes', $word, $row + $title + ['season_number' => $id, 'joined' => 1]);
            self::fill('metadataprovider_entries', $word, $row + $title + ['season_number' => $id, 'episode_number' => 1]);
            self::fill('metadataprovider_entry_matches', $word, ['media_entry_id' => $id * 10, 'service' => $type, 'state' => $word === 'Alpha' ? 'sure' : 'review', 'joined' => 1]);
            if ($word !== null) {
                self::seedDetails($id, $connection, $word === 'Other' ? ['Other', 'Alpha'] : ['Alpha']);
            }
            foreach ($word === null ? [] : ($word === 'Alpha' ? [2 => 'Alpha'] : [3 => 'Other', 2 => 'Alpha']) as $number => $name) {
                self::seedDetailLinks($connection, $type, $id, $number, $name);
            }
        }
        if ($word !== null) {
            self::fill('nfo_files', $word, ['id' => $id, 'file_path' => "/m/T{$id}/a{$id}.nfo", 'role_kind' => 'episode', 'state_kind' => $word === 'Alpha' ? 'read' : 'too_large', 'locked' => 0, 'numbers_differ' => 0, 'written_hash' => null] + $title);
        }
        self::fill('nfo_titles', $word, ['nfo_file_id' => $id, 'is_winner' => 1, 'tags_json' => $word === null ? null : '["' . $word . '"]'] + $title);
        self::fill('nfo_volumes', $word, ['nfo_file_id' => $id, 'role_kind' => 'series', 'volume_number' => $id, 'is_winner' => 1, 'speaks' => 1] + $title);
        self::fill('nfo_entries', $word, ['nfo_file_id' => $id, 'position' => 1, 'media_entry_id' => $id * 10, 'is_winner' => 1] + $title);
        foreach ($word === null ? [] : ($word === 'Alpha' ? [2 => 'Alpha'] : [3 => 'Other', 2 => 'Alpha']) as $number => $name) {
            foreach (['actor', 'director', 'writer', 'producer', 'composer', 'performer', 'conductor', 'lyricist', 'arranger', 'remixer', 'mixer', 'crew'] as $role) {
                self::fill('media_title_people', null, ['person_id' => $number, 'role_kind' => $role, 'connection_id' => 2, 'sort_order' => $number] + $title);
            }
            foreach (['alternate', 'translation'] as $kind) {
                self::fill('media_title_names', null, ['connection_id' => 2, 'kind' => $kind, 'name' => $name, 'name_normalized' => strtolower($name)] + $title);
            }
            self::fill('media_title_tags', null, ['tag_id' => $number, 'source_kind' => 'manual'] + $title);
            self::fill('mediamanager_file_custom_formats', null, ['mediamanager_file_id' => $id, 'mediamanager_custom_format_id' => $number, 'position' => $number]);
        }
    }

    /**
     * One name in each Details list of title `$titleId` on a provider connection. A lookup row
     * is made once per name and provider, and the ratings, which both providers share, once.
     */
    private static function seedDetailLinks(int $connectionId, string $type, int $titleId, int $number, string $name): void
    {
        $lookup = $connectionId * 10 + $number;
        $link = ['media_title_id' => $titleId, 'connection_id' => $connectionId, 'position' => $number];
        self::exec("INSERT OR IGNORE INTO metadataprovider_keywords (id, service, provider_keyword_id, name) VALUES ({$lookup}, '{$type}', '{$number}', '{$name}')");
        self::exec("INSERT OR IGNORE INTO metadataprovider_companies (id, service, provider_company_id, name) VALUES ({$lookup}, '{$type}', '{$number}', '{$name}')");
        self::exec("INSERT OR IGNORE INTO metadataprovider_lists (id, service, provider_list_id, name) VALUES ({$lookup}, '{$type}', '{$number}', '{$name}')");
        self::exec("INSERT OR IGNORE INTO metadataprovider_ratings (id, country, rating, label) VALUES ({$number}, 'US', '{$name}', '{$name}')");
        self::fill('metadataprovider_title_keywords', null, ['keyword_id' => $lookup] + $link);
        self::fill('metadataprovider_title_companies', null, ['company_id' => $lookup, 'role' => 'production'] + $link);
        self::fill('metadataprovider_title_lists', null, ['list_id' => $lookup] + $link);
        self::fill('metadataprovider_title_ratings', null, ['media_title_id' => $titleId, 'connection_id' => $connectionId, 'rating_id' => $number]);
    }

    /**
     * The Detailed rows of one title's row of one provider connection, one item of each list for
     * each of `$words`, so the last file holds what the first file's does beside its own.
     *
     * @param non-empty-list<string> $words
     */
    private static function seedDetails(int $titleId, int $connection, array $words): void
    {
        $row = Cast::toInt(self::$db->querySingle("SELECT id FROM metadataprovider_titles WHERE media_title_id = {$titleId} AND connection_id = {$connection}"));
        foreach ($words as $position => $word) {
            foreach (['metadataprovider_releases', 'metadataprovider_trailers', 'metadataprovider_awards', 'metadataprovider_inspirations'] as $table) {
                self::fill($table, $word, ['provider_title_id' => $row, 'position' => $position]);
            }
            self::fill('media_title_names', null, ['media_title_id' => $titleId, 'connection_id' => $connection, 'kind' => 'alternate', 'name' => $word, 'name_normalized' => strtolower($word)]);
            foreach (DetailRole::values() as $role) {
                // A title holds one credit of a person in a role, so each connection credits people of its own.
                self::fill('media_title_people', null, ['media_title_id' => $titleId, 'person_id' => ($word === 'Other' ? 3 : 2) + ($connection === 7 ? 2 : 0), 'role_kind' => $role, 'provider_connection_id' => $connection, 'sort_order' => $position]);
            }
        }
        self::fill('metadataprovider_links', $words[0], ['provider_title_id' => $row]);
    }

    /**
     * The names of the columns that hold a Yes or No field, which every table that holds one
     * names as the field.
     *
     * @return array<string, true>
     */
    private static function yesOrNoColumns(): array
    {
        $names = [];
        foreach (MediaTableMetadata::filterFields() as $meta) {
            if (($meta['type'] ?? '') === 'boolean') {
                $names[Cast::toString($meta['field'])] = true;
            }
        }

        return $names;
    }

    /**
     * One row of `$table` with `$values`, and `$word`, its number, or 1 or 0 in a Yes or No
     * column, in every other column that can be empty, or nothing in them.
     *
     * @param array<string, int|string|null> $values
     */
    private static function fill(string $table, ?string $word, array $values): void
    {
        $number = $word === 'Other' ? 3 : 2;
        // A Yes or No column holds 1 or 0, so the Alpha file is Yes and the Other file is No.
        $yesOrNo = self::yesOrNoColumns();
        $columns = [];
        $result = self::$db->query("PRAGMA table_info('{$table}')");
        self::assertNotFalse($result);
        while ($column = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = Cast::toString($column['name']);
            $type = strtoupper(Cast::toString($column['type']));
            $text = str_contains($type, 'TEXT') || $type === '';
            $required = Cast::toInt($column['notnull']) === 1;
            if (array_key_exists($name, $values)) {
                $columns[$name] = $values[$name];
            } elseif (Cast::toInt($column['pk']) === 1 && $name === 'id') {
                continue;
            } elseif (preg_match('/^remote_(\w+_)?id$/', $name) === 1) {
                $columns[$name] = self::$remoteIds[$table] = (self::$remoteIds[$table] ?? 0) + 1;
            } elseif ($word === null || str_starts_with($name, 'deleted') || str_starts_with($name, 'missing')) {
                if (!$required) {
                    continue;
                }
                $columns[$name] = $text ? (str_ends_with($name, '_at') ? self::NOW : "{$name} " . implode(' ', $values)) : 0;
            } else {
                $columns[$name] = match (true) {
                    $name === 'tags_json' => $word === 'Other' ? '[3,2]' : '[2]',
                    $name === 'metadata_sources_json' => $word === 'Other' ? '{"Other":2,"Alpha":1}' : '{"Alpha":1}',
                    str_ends_with($name, '_json') => $word === 'Other' ? '["Other","Alpha"]' : '["Alpha"]',
                    $text && preg_match('/(_at|date|_aired)$/', $name) === 1 => $word === 'Other' ? '2023-01-01 00:00:00' : self::NOW,
                    $text => $word,
                    isset($yesOrNo[$name]) => $word === 'Other' ? 0 : 1,
                    default => $number,
                };
            }
        }
        $names = implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', array_keys($columns)));
        $sql = implode(', ', array_map(
            static fn(int|string|null $value): string => $value === null ? 'NULL' : (is_int($value) ? (string) $value : "'" . str_replace("'", "''", $value) . "'"),
            $columns,
        ));
        self::exec("INSERT INTO {$table} ({$names}) VALUES ({$sql})");
    }
}
