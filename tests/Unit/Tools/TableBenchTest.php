<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use PHPUnit\Framework\TestCase;
use TableBenchCases;
use TableBenchCompare;
use TableBenchJudge;
use TableBenchPlan;
use TableBenchReport;
use TableBenchRetention;
use TableBenchRunFile;

require_once __DIR__ . '/../../../tools/table-bench-core.php';

/**
 * The pure half of `tools/table-bench.php`, which decides what a run measures and what a
 * reader is told about it.
 *
 * A case key that changes between runs makes `compare` report every case as missing and
 * added, and a verdict that flags nothing hides the regression the benchmark exists for,
 * so both are pinned here.
 */
final class TableBenchTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private const array CATALOG = [
        'video.format' => [
            'key' => 'video.format', 'source' => 'video', 'field' => 'format', 'type' => 'text', 'value_type' => 'enum',
            'operators' => ['eq', 'neq', 'is_null', 'is_not_null', 'contains', 'not_contains'],
        ],
        'file.file_size' => [
            'key' => 'file.file_size', 'source' => 'file', 'field' => 'file_size', 'type' => 'bytes', 'value_type' => 'free',
            'operators' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null'],
        ],
        'video.default' => [
            'key' => 'video.default', 'source' => 'video', 'field' => 'default', 'type' => 'boolean', 'value_type' => 'bool_select',
            'operators' => ['eq', 'is_null', 'is_not_null'],
        ],
        'video.resolution' => [
            'key' => 'video.resolution', 'source' => 'video', 'field' => 'resolution', 'type' => 'resolution', 'value_type' => 'static_enum',
            'operators' => ['eq', 'neq', 'is_null', 'is_not_null'], 'static_values' => ['4K', '1080p', '720p'],
        ],
    ];

    public function testTheQuickProfileMeasuresIsNotNullAndTheFirstValueOperatorWithAnAbsentValue(): void
    {
        $cases = TableBenchCases::filterCases(self::CATALOG, ['video.format' => ['present' => 'HEVC']], 'quick', ['flat']);
        $keys = array_column($cases, 'key');

        self::assertContains('filter:flat:none:video.format:is_not_null:none', $keys);
        self::assertContains('filter:flat:none:video.format:eq:absent', $keys);
        self::assertNotContains('filter:flat:none:video.format:eq:present', $keys);
        self::assertNotContains('filter:flat:none:video.format:neq:absent', $keys);
        self::assertContains('filter:flat:none:video.default:eq:true', $keys);
        self::assertNotContains('filter:flat:none:video.default:eq:false', $keys);
        self::assertContains('filter:flat:none:video.resolution:eq:present', $keys);
    }

    public function testTheStandardProfileMeasuresEveryOperatorWithBothValueClasses(): void
    {
        $cases = TableBenchCases::filterCases(self::CATALOG, ['video.format' => ['present' => 'HEVC']], 'standard', ['flat']);
        $keys = array_column($cases, 'key');

        self::assertContains('filter:flat:none:video.format:neq:absent', $keys);
        self::assertContains('filter:flat:none:video.format:eq:present', $keys);
        self::assertContains('filter:flat:none:video.format:contains:present', $keys);
        self::assertContains('filter:flat:none:video.default:eq:false', $keys);
        self::assertNotContains('filter:flat:none:file.file_size:eq:present', $keys, 'a field without a sampled value has no present case');
        self::assertContains('filter:flat:none:file.file_size:lte:absent', $keys);
    }

    public function testAFilterCaseCarriesItsRuleAsTempFilters(): void
    {
        $cases = TableBenchCases::filterCases(self::CATALOG, ['video.format' => ['present' => 'HEVC']], 'standard', ['flat', 'folder']);
        $byKey = array_column($cases, null, 'key');
        $case = $byKey['filter:folder:empty:video.format:eq:present'];

        self::assertSame('folder', $case['view']);
        self::assertSame('empty', $case['cache']);
        self::assertSame(
            [['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['HEVC'], 'connector' => 'and', 'enabled' => true]],
            self::rulesOf($case),
        );
    }

    public function testAnAbsentValueIsOutOfRangeForTheOperator(): void
    {
        $bytes = self::CATALOG['file.file_size'];

        self::assertSame('999999999999', TableBenchCases::absentValue($bytes, 'gt'));
        self::assertSame('-999999999999', TableBenchCases::absentValue($bytes, 'lte'));
        self::assertSame('-987654321', TableBenchCases::absentValue($bytes, 'eq'));
        self::assertSame(TableBenchCases::ABSENT_ID, TableBenchCases::absentValue(['type' => 'id_map'], 'eq'));
        self::assertSame(TableBenchCases::ABSENT_TEXT, TableBenchCases::absentValue(self::CATALOG['video.format'], 'contains'));
    }

    public function testAStaticEnumPrefersTheCommonResolutionAndOtherwiseTheFirstKey(): void
    {
        self::assertSame('1080p', TableBenchCases::staticEnumValue(self::CATALOG['video.resolution']));
        self::assertSame('linked', TableBenchCases::staticEnumValue(['static_values' => ['linked' => 'Linked', 'missing' => 'Missing']]));
        self::assertNull(TableBenchCases::staticEnumValue(['static_values' => []]));
    }

    public function testADuplicatedOperatorIsMeasuredOnce(): void
    {
        $operators = TableBenchCases::operatorsToMeasure(['operators' => ['eq', 'neq', 'is_null', 'eq', 'gt', 'is_null']], false);

        self::assertSame(['eq', 'neq', 'is_null', 'gt'], $operators);
    }

    public function testEveryCombinationNamesAFieldAndOperatorTheCatalogOffers(): void
    {
        $catalog = MediaTableMetadata::filterFields();
        foreach (TableBenchCases::COMBINATIONS as $name => $specs) {
            foreach ($specs as [$source, $field, $operator]) {
                $key = $source . '.' . $field;
                self::assertArrayHasKey($key, $catalog, $name . ' names a field the filter catalog does not have');
                $operators = $catalog[$key]['operators'];
                self::assertIsArray($operators);
                self::assertContains($operator, $operators, $name . ' uses an operator ' . $key . ' does not offer');
            }
        }
    }

    public function testACombinationWithoutASampledValueIsSkippedWithTheReason(): void
    {
        $cases = TableBenchCases::comboCases(MediaTableMetadata::filterFields(), []);
        $byKey = array_column($cases, null, 'key');

        self::assertSame('the library has no value for file.file_extension', $byKey['combo:flat:none:extension-and-video-format']['skip']);
        self::assertArrayNotHasKey('skip', $byKey['combo:flat:none:monitored-and-missing-from-plex']);
    }

    public function testAnOrCombinationKeepsItsConnector(): void
    {
        $values = ['audio.language' => ['present' => 'eng'], 'text.language' => ['present' => 'eng']];
        $cases = array_column(TableBenchCases::comboCases(MediaTableMetadata::filterFields(), $values), null, 'key');
        $rules = self::rulesOf($cases['combo:flat:none:audio-or-subtitle-language']);

        self::assertSame(['and', 'or'], array_column($rules, 'connector'));
    }

    public function testEveryContextFilterLoadsInEachModeAndViewAndPerLibraryWhereAsked(): void
    {
        $byKey = array_column(TableBenchCases::contextCases([['id' => 2, 'name' => 'Dual']]), null, 'key');

        foreach (array_keys(TableBenchCases::CONTEXT_MODES) as $mode) {
            foreach (['flat:none', 'folder:empty'] as $view) {
                self::assertArrayHasKey('context:' . $view . ':height-480-or-less:' . $mode, $byKey);
                self::assertArrayHasKey('context:' . $view . ':first-audio-japanese-library-2:' . $mode, $byKey);
            }
        }
        self::assertArrayNotHasKey('context:flat:none:height-480-or-less-library-2:title', $byKey);
        self::assertSame('title', self::paramOf($byKey['context:flat:none:under-five-minutes:title'], 'additional_files'));
        self::assertArrayNotHasKey('additional_files', (array) $byKey['context:flat:none:under-five-minutes:matches']['params']);
        self::assertSame('2', self::paramOf($byKey['context:folder:empty:first-audio-japanese-library-2:folder'], 'library_ids'));
        self::assertSame(['lte'], array_column(self::rulesOf($byKey['context:flat:none:height-480-or-less:folder']), 'operator'));
    }

    public function testAnUnscopedContextFilterLoadsItsSecondPageWithTheKeptMatchSet(): void
    {
        $byKey = array_column(TableBenchCases::contextCases([['id' => 2, 'name' => 'Dual']]), null, 'key');

        $scroll = $byKey['context:flat:none:under-five-minutes:title:scroll'];
        self::assertSame('2', self::paramOf($scroll, 'page'));
        self::assertSame('title', self::paramOf($scroll, 'additional_files'));
        self::assertTrue($scroll['known_total']);
        self::assertTrue($scroll['keeps_match_set']);
        self::assertArrayHasKey('context:folder:filled:height-480-or-less:matches:scroll', $byKey);
        self::assertArrayNotHasKey('context:flat:none:first-audio-japanese-library-2:title:scroll', $byKey);
        self::assertArrayNotHasKey('keeps_match_set', $byKey['context:flat:none:under-five-minutes:title']);
    }

    public function testTheBroadFlatFilterLoadsDeepPagesInEveryMode(): void
    {
        $byKey = array_column(TableBenchCases::contextCases([]), null, 'key');
        foreach (array_keys(TableBenchCases::CONTEXT_MODES) as $mode) {
            foreach (['10', '50', 'middle'] as $position) {
                $case = $byKey['context:flat:none:under-five-minutes:' . $mode . ':page-' . $position];
                self::assertTrue($case['known_total']);
                self::assertTrue($case['keeps_match_set']);
                self::assertSame($position === 'middle', $case['middle_page']);
                self::assertSame($position === 'middle' ? '1' : $position, self::paramOf($case, 'page'));
            }
        }
    }

    public function testTheMiddlePageContainsTheMiddleFile(): void
    {
        self::assertSame(631, TableBenchCases::middlePage(252221, 200));
        self::assertSame(794, TableBenchCases::middlePage(317332, 200));
        self::assertSame(1, TableBenchCases::middlePage(0, 200));
        self::assertSame(1, TableBenchCases::middlePage(199, 200));
        self::assertSame(2, TableBenchCases::middlePage(400, 200));
    }

    public function testEveryContextFilterNamesACatalogFieldAndOperator(): void
    {
        $catalog = MediaTableMetadata::filterFields();
        foreach (TableBenchCases::CONTEXT_FILTERS as $name => $filter) {
            foreach ($filter['rules'] as [$source, $field, $operator]) {
                $key = $source . '.' . $field;
                self::assertArrayHasKey($key, $catalog, $name . ' names a field the filter catalog does not have');
                $operators = $catalog[$key]['operators'];
                self::assertIsArray($operators);
                self::assertContains($operator, $operators, $name . ' uses an operator ' . $key . ' does not offer');
            }
        }
    }

    public function testTheLoadMatrixCoversEveryViewAndCacheStateAndMarksDeepPages(): void
    {
        $cases = TableBenchCases::scenarioCases([['id' => 3, 'name' => 'Kids']], '/media/tv/Show', [['size', 'desc']]);
        $byKey = array_column($cases, null, 'key');

        foreach (['baseline:flat:empty', 'baseline:flat:filled', 'baseline:folder:empty', 'baseline:folder:filled', 'scope:folder:filled:library-3', 'scope:flat:empty:path', 'scope:flat:filled:path', 'sort:flat:filled:size-desc', 'sort:folder:filled:size-desc'] as $key) {
            self::assertArrayHasKey($key, $byKey);
            self::assertSame('scenario', $byKey[$key]['kind']);
        }
        self::assertSame('3', self::paramOf($byKey['scope:flat:empty:library-3'], 'library_ids'));
        self::assertTrue($byKey['deep:flat:none:page-' . TableBenchCases::DEEP_PAGE]['known_total']);
        self::assertArrayNotHasKey('sort:folder:empty:size-desc', $byKey);
        // An unfiltered flat total is cached, scoped or not, so no such case may claim it is not.
        self::assertArrayNotHasKey('baseline:flat:none', $byKey);
        self::assertArrayNotHasKey('scope:flat:none:library-3', $byKey);
        self::assertArrayNotHasKey('sort:flat:none:size-desc', $byKey);
    }

    /**
     * A flat case that never touches the cache counts on every load, so its ratio is taken
     * against the unfiltered flat load that counts too, never against a cache hit.
     */
    public function testAnUncachedFlatCaseIsMeasuredAgainstTheBaselineThatCounts(): void
    {
        self::assertSame('baseline:flat:empty', TableBenchCases::baselineKey(['view' => 'flat', 'cache' => 'none']));
        self::assertSame('baseline:flat:filled', TableBenchCases::baselineKey(['view' => 'flat', 'cache' => 'filled']));
        self::assertSame('baseline:folder:empty', TableBenchCases::baselineKey(['view' => 'folder', 'cache' => 'empty']));
    }

    /**
     * An unknown key normalizes to the file path, which the load matrix skips, so a renamed
     * column would drop its sort case from every run without a word.
     */
    public function testEverySortTheLoadMatrixMeasuresIsASortableColumn(): void
    {
        $sortKeys = array_column(array_filter(
            MediaColumnReferenceCatalog::columns(),
            static fn(array $column): bool => (bool) ($column['sortable'] ?? false),
        ), 'sort_key', 'key');

        foreach (TableBenchCases::SORTS as [$key, $dir]) {
            self::assertArrayHasKey($key, $sortKeys, $key . ' is not a sortable column');
            self::assertSame($sortKeys[$key], MediaTableMetadata::normalizeSortKey($key));
            self::assertContains($dir, ['asc', 'desc']);
        }
    }

    /**
     * The table's context lists its filter presets as {@see UiPreset} objects, and a run that read
     * only arrays measured no preset at all while it reported success.
     */
    public function testThePresetsOfTheTableContextBecomeCasesWhetherListedAsObjectsOrArrays(): void
    {
        $listed = [
            new UiPreset(12, 'filter', 'HDR', false, false, [], '', ''),
            ['id' => 14, 'name' => 'Subtitles'],
            new UiPreset(0, 'filter', 'Unsaved', false, false, [], '', ''),
            ['id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID, 'name' => 'Show All'],
            ['id' => MediaTableMetadata::DEFAULT_FILTER_PRESET_ID, 'name' => 'Default'],
            'not a preset',
        ];

        self::assertSame(
            [['id' => '12', 'name' => 'HDR'], ['id' => '14', 'name' => 'Subtitles']],
            TableBenchCases::presetsOf($listed),
        );
    }

    public function testEveryCaseKeyOfAFullRunOnTheRealCatalogIsUnique(): void
    {
        $catalog = MediaTableMetadata::filterFields();
        $cases = array_merge(
            TableBenchCases::scenarioCases([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']], '/x', [['size', 'desc']]),
            TableBenchCases::presetCases([['id' => '9', 'name' => 'HDR']]),
            TableBenchCases::comboCases($catalog, []),
            TableBenchCases::contextCases([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']]),
            TableBenchCases::filterCases($catalog, [], 'full', ['flat', 'folder']),
        );
        $keys = [];
        foreach ($cases as $case) {
            self::assertIsString($case['key']);
            $keys[$case['key']] = true;
        }

        self::assertGreaterThan(count($catalog) * 2, count($cases));
        self::assertCount(count($cases), $keys);
    }

    public function testPatternsKeepMatchingCases(): void
    {
        $cases = TableBenchCases::filterCases(self::CATALOG, [], 'quick', ['flat']);

        $kept = TableBenchCases::filterByPatterns($cases, ['filter:*:video.format:*']);

        self::assertSame(['filter:flat:none:video.format:is_not_null:none', 'filter:flat:none:video.format:eq:absent'], array_column($kept, 'key'));
        self::assertCount(count($cases), TableBenchCases::filterByPatterns($cases, []));
    }

    public function testAPlanFlagsATableScanButNotAnIndexWalk(): void
    {
        self::assertSame(['full-scan:mf'], TableBenchPlan::flags(['SCAN mf']));
        self::assertSame([], TableBenchPlan::flags(['SCAN mf USING INDEX idx_media_files_sort_filename', 'SCAN CONSTANT ROW', 'SCAN (subquery-1)', 'SEARCH mv USING INDEX x (media_file_id=?)']));
        self::assertSame(
            ['automatic-index', 'correlated-subquery', 'temp-b-tree'],
            TableBenchPlan::flags(['CORRELATED SCALAR SUBQUERY 3', 'USE TEMP B-TREE FOR ORDER BY', 'SEARCH t USING AUTOMATIC COVERING INDEX (id=?)']),
        );
        self::assertSame(['count full-scan:mv'], TableBenchPlan::caseFlags(['count' => ['SCAN mv'], 'data' => ['SEARCH mf USING INTEGER PRIMARY KEY (rowid=?)']]));
    }

    public function testAPlanFlagTheBaselineAlsoRaisesIsNotShownAsTheCasesOwn(): void
    {
        $baseline = self::caseResult('baseline:flat:empty', 'scenario', 1.0, [1.0], 1, ['data temp-b-tree']);
        $case = self::caseResult('filter:flat:none:a:eq:absent', 'filter', 1.0, [1.0], 1, ['data temp-b-tree', 'count full-scan:mv']);

        self::assertSame(['count full-scan:mv'], TableBenchPlan::beyondBaseline($case, $baseline));
        self::assertSame(['data temp-b-tree'], TableBenchPlan::beyondBaseline($baseline, $baseline));
        self::assertSame(['data temp-b-tree', 'count full-scan:mv'], TableBenchPlan::beyondBaseline($case, null));
    }

    public function testAVerdictFlagsBudgetsAndHeavyCases(): void
    {
        $baseline = self::caseResult('baseline:flat:empty', 'scenario', 50.0, [40.0]);
        $heavy = self::caseResult('filter:flat:none:a:eq:absent', 'filter', 900.0, [800.0]);
        $cheapButRelative = self::caseResult('filter:flat:none:b:eq:absent', 'filter', 90.0, [80.0]);
        $scope = self::caseResult('scope:flat:none:library-1', 'scenario', 900.0, [800.0]);
        $slow = self::caseResult('filter:flat:none:c:eq:absent', 'filter', 4000.0, [1200.0]);

        $verdicts = TableBenchJudge::verdicts([$baseline, $heavy, $cheapButRelative, $scope, $slow], []);

        self::assertSame([], $verdicts['baseline:flat:empty']);
        self::assertSame(['heavy'], $verdicts['filter:flat:none:a:eq:absent']);
        self::assertSame([], $verdicts['filter:flat:none:b:eq:absent'], 'a cheap case is not heavy however large its ratio');
        self::assertSame(['heavy'], $verdicts['scope:flat:none:library-1'], 'a scope that costs more than the whole library is a finding');
        self::assertSame(['over-budget-hot', 'over-budget-cold', 'heavy'], $verdicts['filter:flat:none:c:eq:absent']);
        self::assertSame(40.0, TableBenchJudge::hotMs(self::caseResult('x', 'filter', 50.0, [60.0, 40.0])));
    }

    public function testTheBaselineRatioReadsTheQueryTimeSoTheConstantPayloadCannotHideAHeavyFilter(): void
    {
        $baseline = self::caseResult('baseline:flat:empty', 'scenario', 130.0, [120.0]) + ['query' => ['ms' => 20.0]];
        $filter = self::caseResult('filter:flat:none:a:eq:absent', 'filter', 360.0, [350.0]) + ['query' => ['ms' => 250.0]];

        self::assertEqualsWithDelta(12.5, TableBenchJudge::ratio($filter, $baseline), 0.001);
        self::assertSame(['heavy'], TableBenchJudge::verdict($filter, $baseline, []));
        self::assertEqualsWithDelta(350.0 / 120.0, TableBenchJudge::ratio(self::caseResult('f', 'filter', 360.0, [350.0]), $baseline), 0.001);
    }

    public function testAFailedCaseIsItsStatusAndASkippedOneIsNothing(): void
    {
        self::assertSame(['rejected'], TableBenchJudge::verdict(['kind' => 'filter', 'status' => 'rejected'], null, []));
        self::assertSame([], TableBenchJudge::verdict(['kind' => 'filter', 'status' => 'skipped'], null, []));
    }

    public function testACompareNeedsBothTheRelativeAndTheAbsoluteChange(): void
    {
        $meta = self::meta('snap');
        $old = [
            self::caseResult('a', 'filter', 100.0, [100.0]),
            self::caseResult('b', 'filter', 10.0, [10.0]),
            self::caseResult('c', 'filter', 1000.0, [1000.0]),
            self::caseResult('d', 'filter', 400.0, [400.0]),
        ];
        $new = [
            self::caseResult('a', 'filter', 100.0, [200.0]),
            self::caseResult('b', 'filter', 10.0, [40.0]),
            self::caseResult('c', 'filter', 1000.0, [1300.0]),
            self::caseResult('d', 'filter', 400.0, [100.0]),
        ];

        $comparison = TableBenchCompare::compare($meta, $old, $meta, $new);

        self::assertSame(['a'], array_column($comparison['regressions'], 'key'));
        self::assertSame(['d'], array_column($comparison['improvements'], 'key'));
        self::assertSame(4, $comparison['compared']);
        self::assertSame(1, TableBenchCompare::exitCode($comparison));
    }

    public function testACompareReportsRowCountsPlansAndCasesThatStoppedLoading(): void
    {
        $meta = self::meta('snap');
        $old = [
            self::caseResult('a', 'filter', 100.0, [100.0], 10, ['count full-scan:mf']),
            self::caseResult('b', 'filter', 100.0, [100.0]),
            ['key' => 'c', 'kind' => 'filter', 'status' => 'error'],
            self::caseResult('gone', 'filter', 100.0, [100.0]),
        ];
        $new = [
            self::caseResult('a', 'filter', 100.0, [100.0], 11, []),
            ['key' => 'b', 'kind' => 'filter', 'status' => 'error'],
            self::caseResult('c', 'filter', 100.0, [100.0]),
            self::caseResult('new', 'filter', 100.0, [100.0]),
        ];

        $comparison = TableBenchCompare::compare($meta, $old, $meta, $new);

        self::assertSame([['key' => 'a', 'old' => 10, 'new' => 11]], $comparison['count_changes']);
        self::assertSame([['key' => 'a', 'gained' => [], 'lost' => ['count full-scan:mf']]], $comparison['plan_changes']);
        self::assertSame(['b'], $comparison['broke']);
        self::assertSame(['c'], $comparison['fixed']);
        self::assertSame(['gone'], $comparison['missing']);
        self::assertSame(['new'], $comparison['added']);
        self::assertSame(1, TableBenchCompare::exitCode($comparison));
    }

    public function testRunsOfDifferentSnapshotsOrSettingsAreIncomparable(): void
    {
        $results = [self::caseResult('a', 'filter', 100.0, [100.0])];
        $other = self::meta('snap');
        $other['settings']['per_page'] = '100';

        $bySnapshot = TableBenchCompare::compare(self::meta('one'), $results, self::meta('two'), $results);
        $bySetting = TableBenchCompare::compare(self::meta('snap'), $results, $other, $results);

        self::assertSame(2, TableBenchCompare::exitCode($bySnapshot));
        self::assertStringContainsString('different libraries', $bySnapshot['incomparable'][0]);
        self::assertSame(['setting per_page differs (200, 100)'], $bySetting['incomparable']);
    }

    public function testAClonedSnapshotStaysComparableAndTheMigrationIsNoted(): void
    {
        $results = [self::caseResult('a', 'filter', 100.0, [100.0])];
        $original = self::meta('2026-09-22');
        $original['snapshot']['user_version_at_run'] = 81;
        $clone = self::meta('schema-82');
        $clone['snapshot']['lineage'] = '2026-09-22';
        $clone['snapshot']['user_version_at_run'] = 82;

        $comparison = TableBenchCompare::compare($original, $results, $clone, $results);

        self::assertSame([], $comparison['incomparable']);
        self::assertSame([
            'the baseline ran at schema 81 and this run at schema 82',
            'the runs used snapshots 2026-09-22 and schema-82, cloned from one library',
        ], $comparison['notes']);
        self::assertSame(0, TableBenchCompare::exitCode($comparison));
    }

    public function testAQuickRunAgainstAStandardBaselineComparesOnlyTheOverlap(): void
    {
        $standard = self::meta('snap') + ['profile' => 'standard'];
        $quick = self::meta('snap') + ['profile' => 'quick'];
        $old = [self::caseResult('a', 'filter', 100.0, [100.0]), self::caseResult('only-in-standard', 'filter', 100.0, [100.0])];
        $new = [self::caseResult('a', 'filter', 100.0, [100.0])];

        $comparison = TableBenchCompare::compare($standard, $old, $quick, $new);

        self::assertSame([], $comparison['missing']);
        self::assertSame(['the runs selected different cases, so only the 1 both measured are compared'], $comparison['notes']);
        self::assertSame(['only-in-standard'], TableBenchCompare::compare($standard, $old, $standard, $new)['missing']);
    }

    public function testAConfirmationKeepsTheFasterSampleSoAOneOffSlowdownIsNotARegression(): void
    {
        $meta = self::meta('snap') + ['method' => TableBenchCases::METHOD_VERSION];
        $baseline = TableBenchRunFile::line('meta', $meta) . TableBenchRunFile::line('case', self::caseResult('a', 'filter', 100.0, [100.0]) + ['query' => ['ms' => 100.0]]);
        $slow = TableBenchRunFile::line('meta', $meta)
            . TableBenchRunFile::line('case', self::caseResult('a', 'filter', 400.0, [400.0]) + ['query' => ['ms' => 400.0]])
            . TableBenchRunFile::line('confirm', ['key' => 'a', 'status' => 'ok', 'cold' => ['ms' => 110.0], 'hot' => [['ms' => 105.0]], 'query' => ['ms' => 105.0]]);

        $old = TableBenchRunFile::parse($baseline);
        $new = TableBenchRunFile::parse($slow);

        self::assertTrue($new['results'][0]['confirmed']);
        self::assertSame(105.0, TableBenchJudge::hotMs($new['results'][0]));
        self::assertSame(110.0, TableBenchJudge::coldMs($new['results'][0]));
        self::assertSame([], TableBenchCompare::compare($old['meta'], $old['results'], $new['meta'], $new['results'])['regressions']);
    }

    public function testRunsMeasuredByDifferentMethodsAreIncomparable(): void
    {
        $results = [self::caseResult('a', 'filter', 100.0, [100.0])];

        $comparison = TableBenchCompare::compare(self::meta('s') + ['method' => 1], $results, self::meta('s') + ['method' => 2], $results);

        self::assertSame(['the runs measured cases differently, with method versions 1 and 2'], $comparison['incomparable']);
    }

    public function testAnUnchangedRunExitsCleanly(): void
    {
        $results = [self::caseResult('a', 'filter', 100.0, [100.0])];

        self::assertSame(0, TableBenchCompare::exitCode(TableBenchCompare::compare(self::meta('s'), $results, self::meta('s'), $results)));
    }

    public function testARunFileRoundTripsAndAnUnfinishedOneHasNoEnd(): void
    {
        $contents = TableBenchRunFile::line('meta', ['run_id' => 'r1'])
            . TableBenchRunFile::line('case', self::caseResult('a', 'filter', 1.0, [1.0]))
            . "not json\n";

        $unfinished = TableBenchRunFile::parse($contents);
        $finished = TableBenchRunFile::parse($contents . TableBenchRunFile::line('end', ['duration_s' => 3.5]));

        self::assertSame('r1', $unfinished['meta']['run_id']);
        self::assertSame(['a'], array_column($unfinished['results'], 'key'));
        self::assertNull($unfinished['end']);
        self::assertSame(['duration_s' => 3.5], $finished['end']);
    }

    public function testTheReportListsAFlaggedCaseWithItsPlan(): void
    {
        $meta = self::meta('snap') + ['run_id' => 'r1', 'profile' => 'quick'];
        $flagged = self::caseResult('filter:flat:none:a:eq:absent', 'filter', 900.0, [800.0], 0, ['count full-scan:mf']);
        $flagged['plans'] = ['count' => ['SCAN mf']];
        $flagged['rule'] = ['field' => 'video.format'];
        $flagged['params'] = ['temp_filters' => '[{"source":"a"}]'];
        $results = [self::caseResult('baseline:flat:empty', 'scenario', 50.0, [40.0]), $flagged, ['key' => 'x', 'kind' => 'filter', 'status' => 'rejected', 'message' => 'bad | value']];

        $report = TableBenchReport::render($meta, $results, null, []);

        self::assertStringContainsString('The run did not finish', $report);
        self::assertStringContainsString('### `filter:flat:none:a:eq:absent`', $report);
        self::assertStringContainsString('  SCAN mf', $report);
        self::assertStringContainsString('| `x` | rejected | bad \\| value |', $report);
        self::assertStringContainsString('| 3 | 2 | 1 | 1 | 0 | 0 | unfinished |', $report);
        self::assertStringContainsString('| `video` | 1 | 1 | 800 | 800 |', $report);
    }

    public function testTheComparisonReportNamesEachSection(): void
    {
        $meta = self::meta('snap');
        $comparison = TableBenchCompare::compare($meta, [self::caseResult('a', 'filter', 100.0, [100.0])], $meta, [self::caseResult('a', 'filter', 100.0, [300.0])]);

        $text = TableBenchReport::renderComparison('old', 'new', $comparison);

        self::assertStringContainsString('| `a` | hot | 100 | 300 | 3.00× |', $text);
        self::assertStringContainsString('Every compared case returned the same number of rows.', $text);
    }

    /**
     * @param list<float> $hot
     * @param list<string> $planFlags
     * @return array<string, mixed>
     */
    private static function caseResult(string $key, string $kind, float $cold, array $hot, int $rows = 10, array $planFlags = []): array
    {
        $parts = explode(':', $key);

        return [
            'key'        => $key,
            'kind'       => $kind,
            'view'       => $parts[1] ?? 'flat',
            'cache'      => $parts[2] ?? 'none',
            'status'     => 'ok',
            'cold'       => ['ms' => $cold],
            'hot'        => array_map(static fn(float $ms): array => ['ms' => $ms], $hot),
            'total_rows' => $rows,
            'plan_flags' => $planFlags,
        ];
    }

    /**
     * @param array<string, mixed> $case
     * @return array<mixed>
     */
    private static function rulesOf(array $case): array
    {
        $rules = json_decode(self::paramOf($case, 'temp_filters'), true);
        self::assertIsArray($rules);

        return $rules;
    }

    /** @param array<string, mixed> $case */
    private static function paramOf(array $case, string $name): string
    {
        $params = $case['params'];
        self::assertIsArray($params);
        $value = $params[$name] ?? null;
        self::assertIsString($value);

        return $value;
    }

    /** @return array{snapshot: array<string, mixed>, commit: string, settings: array<string, mixed>} */
    private static function meta(string $snapshot): array
    {
        return [
            'snapshot' => ['name' => $snapshot, 'live_files' => 5],
            'commit'   => 'abc',
            'settings' => ['per_page' => '200', 'sort' => 'filename', 'dir' => 'asc', 'host' => 'box', 'os_family' => 'Windows'],
        ];
    }

    public function testSnapshotsLiveUnderTheSystemTempAndNotTheDataRoot(): void
    {
        self::assertSame('S:/Windows/Temp/tabularr-bench-snapshots', TableBenchRetention::snapshotRoot('S:\\Windows\\Temp\\'));
        self::assertSame('/tmp/tabularr-bench-snapshots', TableBenchRetention::snapshotRoot('/tmp'));
    }

    public function testASnapshotIdlePastTheLimitIsRemovedAndAUsedOneStays(): void
    {
        $now = 1_800_000_000;
        $day = 86_400;
        $limit = TableBenchRetention::SNAPSHOT_IDLE_DAYS * $day;

        self::assertSame(
            ['2026-09-22'],
            TableBenchRetention::idleSnapshots(['2026-09-22' => $now - $limit - 1, 'weekly' => $now - $day, 'edge' => $now - $limit], $now),
        );
    }

    public function testARunFolderGoesOnlyWhenNoSnapshotUsesItAndItIsOld(): void
    {
        $now = 1_800_000_000;
        $old = $now - TableBenchRetention::RUN_KEEP_DAYS * 86_400 - 1;

        self::assertSame(
            ['gone-old'],
            TableBenchRetention::expiredRunFolders(
                ['gone-old' => $old, 'gone-new' => $now - 86_400, 'lineage' => $old, 'live' => $old],
                ['live', 'lineage'],
                $now,
            ),
        );
    }
}
