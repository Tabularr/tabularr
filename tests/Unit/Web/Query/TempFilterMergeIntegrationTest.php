<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\MediaInfo\MainVideoStream;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\TempFilterRuleParser;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\StubConnectionRegistry;

/**
 * Covers the seam between the three units a temporary filter crosses:
 * raw `temp_filters` JSON to TempFilterRuleParser to MediaFilterRuleResolver (merge) to
 * MediaQueryState::$filterRules to MediaTableQueryBuilder (join planning + WHERE).
 *
 * The whole point of merging temporary rules into the single resolved rule list is that
 * every downstream consumer picks them up with no changes of its own. That claim is only
 * worth anything if something proves it, and each unit passing in isolation does not: the
 * `1 = 0` Servarr tag bug lived in exactly this kind of untested seam, where the resolver
 * and the query builder were each green while disagreeing about field names.
 */
final class TempFilterMergeIntegrationTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private function resolver(): MediaFilterRuleResolver
    {
        $repo = self::createStub(MediaManagerLookupRepository::class);
        $repo->method('loadTagMapsByType')->willReturn(Result::successWithArray(['radarr' => [77 => 'x265']], 't'));
        $repo->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([2 => 'radarr'], 'n'));

        return new MediaFilterRuleResolver(
            $repo,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
    }

    /**
     * Drive the real chain: JSON string in, populated MediaQueryState out.
     *
     * @param list<UiPreset> $presets
     */
    private function stateFromTempFilters(string $json, array $presets = [], string $presetId = MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID): MediaQueryState
    {
        $parser = new TempFilterRuleParser(self::createStub(LoggerInterface::class));

        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->tempFiltersRaw = $json;

        // This mirrors what MediaTableContextResolver builds and MediaTableService assigns.
        $state->filterRules = $this->resolver()->resolveFilterRulesWithErrorsFromContext([
            'filter_presets'            => $presets,
            'resolved_filter_preset_id' => $presetId,
            'temp_filter_rules'         => $parser->parse($state->tempFiltersRaw),
        ])['rules'];

        return $state;
    }

    /**
     * The COUNT query the repository would actually run for this state.
     *
     * Deliberately the public `buildCountQuery()` rather than reaching into the private
     * `resolveDependencies()` / `buildWhere()` pair: those two are halves of one answer,
     * and a temp filter is only safe if the joins the WHERE needs are in the SAME
     * statement. Testing them separately can pass while the compiled query references an
     * un-joined table. Which is the shape of the bug this file exists for. The COUNT
     * query is where both land, so both are asserted against one string.
     *
     * @param string[] $visibleColumnKeys
     */
    private function countQuery(MediaQueryState $state, array $visibleColumnKeys = []): BuiltQuery
    {
        return (new MediaTableQueryBuilder())->buildCountQuery($state, $visibleColumnKeys);
    }

    /**
     * The values bound to the query's placeholders, with the SQLITE3_* type tag dropped.
     *
     * @return list<int|float|string|null>
     */
    private function boundValues(BuiltQuery $query): array
    {
        return array_values(array_map(
            static fn(array $binding): int|float|string|null => $binding[0],
            $query->bindings,
        ));
    }

    public function testTempFilterRuleReachesTheCompiledWhereWithBoundValues(): void
    {
        $state = $this->stateFromTempFilters('[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]');

        $query = $this->countQuery($state);

        self::assertStringContainsString('mediainfo_video_tracks', $query->sql);
        // The value is bound, never inlined (MediaQueryMustBindValuesRule's whole point).
        self::assertStringNotContainsString('AV1', $query->sql);
        self::assertContains('AV1', $this->boundValues($query));
    }

    public function testTempFilterOnASatelliteSourceDrivesJoinPlanning(): void
    {
        // A mediamanager_file rule must switch the servarr joins on for the COUNT query, even
        // though no servarr column is visible. Otherwise the filter would reference an
        // un-joined table. This is the "consumers work untouched" claim, proven.
        $unfiltered = $this->countQuery($this->stateFromTempFilters(''))->sql;
        self::assertStringNotContainsString('mediamanager_files mmf', $unfiltered);
        self::assertStringNotContainsString('mediamanager_titles mmt', $unfiltered);

        $sql = $this->countQuery($this->stateFromTempFilters(
            '[{"source":"mediamanager_file","field":"quality_name","operator":"eq","values":["WEBDL-1080p"]}]',
        ))->sql;

        self::assertStringContainsString(
            'LEFT JOIN mediamanager_files mmf',
            $sql,
            'A mediamanager_file temp rule must put mediamanager_files into the same statement its WHERE references.',
        );
        self::assertStringNotContainsString('LEFT JOIN mediamanager_titles mmt', $sql);
    }

    public function testTempFilterLookupNormalizationSurvivesIntoTheSql(): void
    {
        // End-to-end proof of the name to id resolution the "1 = 0" bug broke: the rule value
        // is the human name, and the compiled SQL carries the resolved remote id + the
        // connection scoping for that instance type.
        $state = $this->stateFromTempFilters(
            '[{"source":"mediamanager_title","field":"tags","operator":"eq","values":["x265"]}]',
        );

        $sql = $this->countQuery($state)->sql;

        self::assertStringContainsString("LIKE '%,77,%'", $sql);
        self::assertStringContainsString('_sst.connection_id IN (2)', $sql);
        self::assertStringNotContainsString('1 = 0', $sql);
    }

    public function testTempFilterAndsWithAnActivePresetInOneWhereClause(): void
    {
        $preset = new UiPreset(
            id: 7,
            type: 'filter',
            name: 'MKV only',
            isSystem: false,
            isHidden: false,
            config: ['rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]], 'additional_files' => ''],
            createdAt: '',
            updatedAt: '',
        );

        $state = $this->stateFromTempFilters(
            '[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]',
            [$preset],
            '7',
        );

        $query = $this->countQuery($state);

        // Both constraints present, AND-ed, with both values bound.
        self::assertStringContainsString('mediainfo_video_tracks', $query->sql);
        self::assertStringContainsString('file_extension', $query->sql);
        $bound = $this->boundValues($query);
        self::assertContains('AV1', $bound);
        self::assertContains('mkv', $bound);
        // No OR on either side to a single AND-group, never an OR expression. The test that a video
        // track is no cover image holds an OR of its own, inside its NOT.
        self::assertStringContainsString(MainVideoStream::sqlCondition('_fmv'), $query->sql);
        self::assertStringNotContainsString(' OR ', str_replace(MainVideoStream::sqlCondition('_fmv'), '', $query->sql));
    }

    public function testMalformedTempFiltersLeavesTheQueryUnfiltered(): void
    {
        $state = $this->stateFromTempFilters('[{"source":');

        self::assertSame([], $state->filterRules);

        $query = $this->countQuery($state);
        self::assertStringNotContainsString('mediamanager_files mmf', $query->sql);
        // No rule survived, so nothing narrows the count beyond the soft-delete guard.
        self::assertSame(' WHERE mf.deleted_at IS NULL', substr($query->sql, (int) strpos($query->sql, ' WHERE ')));
        self::assertSame([], $query->bindings);
    }
}
