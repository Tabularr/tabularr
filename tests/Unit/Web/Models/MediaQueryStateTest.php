<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterMembership;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaQueryStateTest extends TestCase
{
    public function testOnlyStatesWhoseDependenciesHavePersistentInvalidationArePersistable(): void
    {
        $plain = MediaQueryState::forFilterRules([]);
        $plain->path = '/lib/Show';
        $plain->activeLibraryIds = [1, 2];
        $plain->type = 'series';
        self::assertTrue($plain->isPersistable());
        foreach (['filterRules' => [['source' => 'general', 'field' => 'duration']],
            'filterMembership' => new FilterMembership(AdditionalFiles::WholeTitle),
            'q' => '12345', 'taskResultJobId' => 1] as $input => $value) {
            $state = clone $plain;
            $state->{$input} = $value;
            self::assertFalse($state->isPersistable(), $input);
        }
    }

    /** @param list<string> $expected */
    #[DataProvider('styleSentinels')]
    public function testStyleSentinelsIgnoreCaseAndWhitespace(string $raw, array $expected): void
    {
        self::assertSame($expected, $this->stateFor(['style_preset_ids' => $raw])->activeStylePresetIds);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function styleSentinels(): iterable
    {
        yield 'lowercase all' => ['__all__', ['__all__']];
        yield 'uppercase all' => ['__ALL__', ['__all__']];
        yield 'mixed all with whitespace' => ['  __AlL__  ', ['__all__']];
        yield 'lowercase none' => ['__none__', []];
        yield 'uppercase none' => ['__NONE__', []];
        yield 'mixed none with whitespace' => ['  __NoNe__  ', []];
    }

    public function testSortPresenceIgnoresWhitespaceAndPreservesAnExplicitSort(): void
    {
        self::assertFalse($this->stateFor(['sort' => '   '])->sortExplicit);
        self::assertTrue($this->stateFor(['sort' => 'file.filename'])->sortExplicit);
    }

    public function testPresetIdentifiersPreserveSystemNamesAndNormalizeCustomNames(): void
    {
        foreach (['default', '__none__'] as $id) {
            $state = $this->stateFor([
                'filter_preset_id' => '  ' . strtoupper($id) . '  ',
                'column_preset_id' => '  ' . strtoupper($id) . '  ',
                'style_preset_ids' => '  STYLE-12  ',
            ]);

            self::assertSame($id, $state->filterPresetId);
            self::assertSame($id, $state->columnPresetId);
            self::assertSame(['style12'], $state->activeStylePresetIds);
        }

        $state = $this->stateFor(['filter_preset_id' => ' A-B_12 ', 'column_preset_id' => ' C.D_34 ']);
        self::assertSame('ab12', $state->filterPresetId);
        self::assertSame('cd34', $state->columnPresetId);
    }

    public function testOffsetDistinguishesPagedAndUnpagedRequests(): void
    {
        $state = $this->stateFor(['page' => '3']);
        self::assertSame(2 * MediaTableMetadata::GRID_BLOCK_ROWS, $state->offset());
        self::assertSame(0, MediaQueryState::forFilterRules([])->offset());
    }

    public function testCacheFingerprintIncludesEveryRowScopeAndSortsLibraryIds(): void
    {
        $plain = $this->stateFor([]);
        foreach ([
            'view' => 'tree',
            'q' => 'fake search',
            'path' => '/fake',
            'directChildrenOnly' => true,
            'type' => 'episode',
            'taskResultJobId' => 42,
        ] as $property => $value) {
            $changed = clone $plain;
            $changed->{$property} = $value;
            self::assertNotSame($plain->cacheKey(), $changed->cacheKey(), $property);
        }

        self::assertSame(
            $this->stateFor(['library_ids' => '7,2'])->cacheKey(),
            $this->stateFor(['library_ids' => '2,7'])->cacheKey(),
        );
    }

    /** @param array<string, mixed> $query */
    private function stateFor(array $query): MediaQueryState
    {
        return MediaQueryState::fromRequest(new Request('GET', '/media', $query));
    }

    // temp_filters transport

    public function testTempFiltersRawIsCapturedVerbatim(): void
    {
        $json = '[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]';

        self::assertSame($json, $this->stateFor(['temp_filters' => $json])->tempFiltersRaw);
    }

    public function testTempFiltersRawIsTrimmed(): void
    {
        self::assertSame('[]', $this->stateFor(['temp_filters' => "  []  "])->tempFiltersRaw);
    }

    public function testTempFiltersDefaultsToEmptyWhenAbsent(): void
    {
        self::assertSame('', $this->stateFor([])->tempFiltersRaw);
    }

    public function testMalformedTempFiltersIsCarriedNotParsedByTheState(): void
    {
        // The state is a plain data holder: decoding (and rejecting) is the parser's job,
        // so even garbage round-trips here untouched.
        $garbage = '[{"source":';

        self::assertSame($garbage, $this->stateFor(['temp_filters' => $garbage])->tempFiltersRaw);
    }

    // Folder-count cache fingerprint

    // cacheKey() feeds FolderGroupCountCacheRepository. It hashes $filterRules. The list a
    // temporary filter is merged INTO. So a temp-filtered view must never collide with the
    // unfiltered one and serve its cached group counts.

    public function testCacheKeyChangesWhenMergedFilterRulesDiffer(): void
    {
        $unfiltered = $this->stateFor([]);

        $tempFiltered = $this->stateFor([]);
        $tempFiltered->filterRules = [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1'], 'connector' => 'and'],
        ];

        self::assertNotSame($unfiltered->cacheKey(), $tempFiltered->cacheKey());
    }

    /** A work folder scope and the hidden work folders each decide which rows are counted. */
    public function testCacheKeyChangesWithTheWorkFolderScopeAndTheHiddenWorkFolders(): void
    {
        $plain = $this->stateFor([]);
        $hidden = $this->stateFor([]);
        $hidden->hiddenLibraryIds = [7];
        $scoped = $this->stateFor([]);
        $scoped->workFolderId = 7;

        self::assertCount(3, array_unique([$plain->cacheKey(), $hidden->cacheKey(), $scoped->cacheKey()]));
        self::assertSame([7], $scoped->scopeLibraryIds());
        self::assertSame([], $hidden->scopeLibraryIds());
    }

    /**
     * A count or a set kept for a filter whose date names a time by how far it is from now, such as
     * `90 minutes ago` or `today`, is kept under the time that date names, so a count read before
     * that time moved past some files is not shown after it. A date that names the same time
     * whatever now is, and a value that is no date, leave the key as cacheKey() has it.
     */
    public function testTheKeptKeyFollowsTheTimeARelativeDateNames(): void
    {
        // 2027-01-15 08:00 UTC, the middle of a day in every zone a test runs in.
        $now = 1_800_000_000;
        $relative = $this->stateFor([]);
        $relative->filterRules = [['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['90 minutes ago'], 'connector' => 'and']];
        self::assertNotSame($relative->keptKey($now), $relative->keptKey($now + 1), 'A time some minutes ago moves with every second.');
        self::assertSame($relative->keptKey($now), $relative->keptKey($now), 'The same moment gives the same key.');

        $today = $this->stateFor([]);
        $today->filterRules = [['source' => 'file', 'field' => 'created_at', 'operator' => 'eq', 'values' => ['today'], 'connector' => 'and']];
        self::assertSame($today->keptKey($now), $today->keptKey($now + 60), 'Today is the same day a minute later.');
        self::assertNotSame($today->keptKey($now), $today->keptKey($now + 86_400), 'Today is another day tomorrow.');

        foreach (['2025-01-01', '2025', '2025-03 UTC', 'x', '1080p', 'English', '42'] as $value) {
            $fixed = $this->stateFor([]);
            $fixed->filterRules = [['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => [$value], 'connector' => 'and']];
            self::assertSame($fixed->cacheKey(), $fixed->keptKey($now), $value . ' names no time from now.');
            self::assertSame($fixed->keptKey($now), $fixed->keptKey($now + 400 * 86_400), $value . ' names no time from now.');
        }
        $plain = $this->stateFor([]);
        self::assertSame($plain->cacheKey(), $plain->keptKey($now));

        $results = $this->stateFor([]);
        $results->membershipMatchState = $relative;
        self::assertNotSame($results->keptKey($now), $results->keptKey($now + 1), 'The match of a results view follows its own dates.');
    }

    public function testCacheKeyIsStableForIdenticalFilterRules(): void
    {
        $rules = [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1'], 'connector' => 'and'],
        ];

        $a = $this->stateFor([]);
        $a->filterRules = $rules;
        $b = $this->stateFor([]);
        $b->filterRules = $rules;

        self::assertSame($a->cacheKey(), $b->cacheKey());
    }

    public function testCacheKeyDistinguishesDifferentTempFilterValues(): void
    {
        $av1 = $this->stateFor([]);
        $av1->filterRules = [['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1'], 'connector' => 'and']];

        $hevc = $this->stateFor([]);
        $hevc->filterRules = [['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['HEVC'], 'connector' => 'and']];

        self::assertNotSame($av1->cacheKey(), $hevc->cacheKey());
    }

    public function testCacheFingerprintKeepsInvalidUtf8PathsDistinct(): void
    {
        $first = $this->stateFor([]);
        $first->path = "/media/bad\xFF.mkv";
        $second = clone $first;
        $second->path = "/media/bad\xFE.mkv";
        self::assertNotSame($first->cacheKey(), $second->cacheKey());
        self::assertSame($first->cacheKey(), (clone $first)->cacheKey());
    }

    // Additional files

    /** @return iterable<string, array{string, AdditionalFiles}> */
    public static function additionalFilesValues(): iterable
    {
        yield 'absent' => ['', AdditionalFiles::MatchingFiles];
        yield 'folder' => ['folder', AdditionalFiles::WholeFolder];
        yield 'title in capitals with spaces' => [' TITLE ', AdditionalFiles::WholeTitle];
        yield 'unknown' => ['album', AdditionalFiles::MatchingFiles];
    }

    #[DataProvider('additionalFilesValues')]
    public function testTheContextParameterNamesTheMode(string $raw, AdditionalFiles $expected): void
    {
        self::assertSame($expected, $this->stateFor(['additional_files' => $raw])->additionalFiles);
    }

    public function testAdditionalFilesAppliesOnlyWhileAFilterTheSearchOrTaskResultsNarrowTheTable(): void
    {
        $state = $this->stateFor(['additional_files' => 'title']);
        self::assertFalse($state->additionalFilesApplies());

        $state->q = 'needle';
        self::assertTrue($state->additionalFilesApplies());

        $state->q = '';
        $state->filterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['x']]];
        self::assertTrue($state->additionalFilesApplies());
        self::assertFalse($this->stateFor([])->additionalFilesApplies(), 'Matching files never applies.');

        $results = $this->stateFor(['additional_files' => 'folder', 'task_result_job_id' => '42']);
        self::assertTrue($results->filterNarrows(), "A run's results are the match on a results view.");
        self::assertTrue($results->additionalFilesApplies());
    }

    /** The table copy shows files outside the run, and the match state and the caller keep the job. */
    public function testTheMembershipCopyOfAResultsViewDropsTheJobAndTheMatchKeepsIt(): void
    {
        $state = $this->stateFor(['additional_files' => 'title', 'task_result_job_id' => '42']);
        $match = $state->filterMatchState();

        $table = $state->withFilterMembership(new FilterMembership(AdditionalFiles::WholeTitle), $match);

        self::assertNull($table->taskResultJobId);
        self::assertSame(42, $match->taskResultJobId);
        self::assertSame(42, $state->taskResultJobId);
        self::assertFalse($table->isPersistable());
    }

    public function testTheMembershipCopyDropsTheFilterAndKeepsTheScopes(): void
    {
        $state = $this->stateFor(['additional_files' => 'folder', 'q' => 'needle', 'path' => '/media/tv', 'library_ids' => '3']);
        $state->filterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['x']]];
        $state->materializedFilterSets = ['fingerprint' => 'tbr_filter_set_id_0'];
        $match = $state->filterMatchState();

        $table = $state->withFilterMembership(new FilterMembership(AdditionalFiles::WholeFolder), $match);

        self::assertSame([[], '', []], [$table->filterRules, $table->q, $table->materializedFilterSets]);
        self::assertSame(['/media/tv', [3]], [$table->path, $table->activeLibraryIds]);
        self::assertSame($match, $table->membershipMatchState);
        self::assertSame('needle', $match->q);
        self::assertFalse($table->additionalFilesApplies(), 'A membership copy never widens again.');
        self::assertNotSame($state->cacheKey(), $table->cacheKey());
    }

    public function testATreeExpansionInWholeTitleMatchesAcrossTheTitlesUnderItsFolder(): void
    {
        $state = $this->stateFor(['additional_files' => 'title', 'path' => '/media/tv/Show/Season 01/']);
        $state->directChildrenOnly = true;

        self::assertSame(['/media/tv/Show/Season 01/', null], [$state->filterMatchState()->path, $state->filterMatchState()->titleExtentPath]);

        $state->pathIsTreeExpansion = true;
        $match = $state->filterMatchState();
        self::assertSame(['', false, '/media/tv/Show/Season 01'], [$match->path, $match->directChildrenOnly, $match->titleExtentPath]);

        $state->additionalFiles = AdditionalFiles::WholeFolder;
        self::assertSame('/media/tv/Show/Season 01/', $state->filterMatchState()->path, 'Whole folder keeps the folder.');
    }

    public function testTheCacheKeyTellsTheContextModesAndTheirFiltersApart(): void
    {
        $rules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['x']]];
        $keys = [];
        foreach ([AdditionalFiles::WholeFolder, AdditionalFiles::WholeTitle] as $mode) {
            foreach (['x', 'y'] as $value) {
                $state = $this->stateFor([]);
                $state->additionalFiles = $mode;
                $state->filterRules = [['values' => [$value]] + $rules[0]];
                $keys[] = $state->withFilterMembership(new FilterMembership($mode), $state->filterMatchState())->cacheKey();
            }
        }

        self::assertCount(4, array_unique($keys));
    }
}
