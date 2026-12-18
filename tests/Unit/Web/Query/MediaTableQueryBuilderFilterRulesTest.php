<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\MediaTable\Fields\FilterDate;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TrackFilterConditions;
use App\Web\Query\WaitingMediaInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for filter rule SQL generation in MediaTableQueryBuilder.
 *
 * Key behavior under test: multiple Same rules that share the same multi-track source
 * (video / audio / text) must be combined into a SINGLE EXISTS subquery so that ALL
 * conditions are evaluated against the SAME track row, while rules on any track stay
 * separate.
 *
 * If they were compiled into separate EXISTS clauses a filter like
 * "Text / Format = PGS AND Text / Stream Kind ID = 0" would incorrectly match
 * any file that has *any* PGS track together with *any* track at index 0, instead
 * of requiring the first subtitle track to be PGS.
 *
 * Since the query builder was parameterized, filter *values* no longer appear as
 * quoted literals in the SQL. They are bound. Structure (EXISTS/AND/OR/joins,
 * column names, integer id lists) is asserted on the SQL string; values are
 * asserted against the fragment's bindings.
 */
final class MediaTableQueryBuilderFilterRulesTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Build a minimal MediaQueryState with only filterRules populated.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    private function makeState(array $rules): MediaQueryState
    {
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
        $state->filterRules = $rules;
        return $state;
    }

    /**
     * The COUNT query this rule set compiles to. The public entry point the repository
     * calls, standing in for the private `buildWhere()` these tests used to reflect into.
     *
     * Reading the whole statement rather than the bare fragment is what makes an
     * alias assertion mean something: `mmf.custom_formats` is only a working condition if
     * `mediamanager_files mmf` is joined in the same query, and the fragment could not see the
     * join list at all.
     */
    private function buildWhereFragment(MediaQueryState $state): BuiltQuery
    {
        return (new MediaTableQueryBuilder())->buildCountQuery($state);
    }

    /** Convenience: the generated SQL string. */
    private function buildWhere(MediaQueryState $state): string
    {
        return $this->buildWhereFragment($state)->sql;
    }

    /**
     * The list of bound values (dropping the SQLITE3_* type tag), so tests can
     * assert a filter value made it into the bindings.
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

    /** Count how many times a substring appears in a string. */
    private function countOccurrences(string $haystack, string $needle): int
    {
        return substr_count($haystack, $needle);
    }

    // -------------------------------------------------------------------------
    // Single-rule cases
    // -------------------------------------------------------------------------

    public function testSingleTextRuleGeneratesOneExistsClause(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('EXISTS', $fragment->sql);
        self::assertStringContainsString('mediainfo_text_tracks', $fragment->sql);
        // The value is bound, not quoted into the SQL.
        self::assertContains('PGS', $this->boundValues($fragment));
        // Only one EXISTS block expected
        self::assertSame(1, $this->countOccurrences($fragment->sql, 'EXISTS'));
    }

    public function testPlexTitleLibraryTitleFilterMatchesAnyLibraryOfTheTitle(): void
    {
        // library_title lives on mediaserver_libraries. A Library rule matches a title any of
        // whose libraries satisfies it, so the source ranks no winner and pulls no outer join.
        $state = $this->makeState([
            ['source' => 'plex_title', 'field' => 'library_title', 'operator' => 'eq', 'values' => ['Movies']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('JOIN mediaserver_libraries _mst_lib', $fragment->sql);
        self::assertStringNotContainsString('ROW_NUMBER()', $fragment->sql);
        self::assertStringNotContainsString('LEFT JOIN mediaserver_titles pt ON', $fragment->sql);
        self::assertContains('Movies', $this->boundValues($fragment));
    }

    public function testPlexFileLibraryTitleFilterJoinsMediaserverLibrariesInsideExists(): void
    {
        // plex_file filters compile to a set of mediaserver_files, which a whole-library
        // statement reads once; library_title is resolved by joining mediaserver_libraries inside it.
        $state = $this->makeState([
            ['source' => 'plex_file', 'field' => 'library_title', 'operator' => 'eq', 'values' => ['Movies']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('mf.id IN (SELECT _pf.media_file_id', $fragment->sql);
        self::assertStringContainsString('mediaserver_libraries', $fragment->sql);
        self::assertStringContainsString('_pfs.title', $fragment->sql);
        self::assertStringNotContainsString('_pf.library_title', $fragment->sql);
        self::assertContains('Movies', $this->boundValues($fragment));
    }

    // -------------------------------------------------------------------------
    // Same-source grouping: the core fix
    // -------------------------------------------------------------------------

    /**
     * Two Same rules on the same source must produce ONE EXISTS clause whose
     * inner WHERE contains BOTH conditions.
     *
     * This is the exact scenario from the bug report:
     *   Filter: Text / Format = PGS + Text / Stream Kind ID = 0
     * Expected: "the first subtitle track is PGS"
     * Bug: it was matching any file with a PGS track AND any track at index 0.
     */
    public function testTwoPositiveRulesSameSourceGroupedIntoOneExistsClause(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS'], 'track' => 'same'],
            ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0'], 'track' => 'same'],
        ]);

        $fragment = $this->buildWhereFragment($state);

        // Must be exactly ONE EXISTS (not two)
        self::assertSame(
            1,
            $this->countOccurrences($fragment->sql, 'EXISTS'),
            'Two positive rules for the same source must be collapsed into a single EXISTS subquery.',
        );

        // Both values must be bound and the second column referenced.
        self::assertContains('PGS', $this->boundValues($fragment));
        self::assertStringContainsString('stream_kind_order', $fragment->sql);

        // The combined clause must reference the table once
        self::assertSame(1, $this->countOccurrences($fragment->sql, 'mediainfo_text_tracks'));
    }

    /**
     * Three Same rules on the same source must still collapse into ONE EXISTS.
     */
    public function testThreePositiveRulesSameSourceGroupedIntoOneExistsClause(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS'], 'track' => 'same'],
            ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0'], 'track' => 'same'],
            ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'same'],
        ]);

        $fragment = $this->buildWhereFragment($state);
        // The test that leaves out a file whose language Tabularr works out again reads its general row.
        $tracks = str_replace(WaitingMediaInfo::leaveOutSql('text', 'language_normalized') ?? '', '', $fragment->sql);

        self::assertSame(
            1,
            $this->countOccurrences($tracks, 'EXISTS'),
            'Three positive rules for the same source must collapse into one EXISTS.',
        );
        self::assertContains('PGS', $this->boundValues($fragment));
        self::assertStringContainsString('stream_kind_order', $fragment->sql);
        self::assertStringContainsString('language_normalized', $fragment->sql);
    }

    /** Two rules on any track of one source each check every track, in an EXISTS of their own. */
    public function testTwoRulesOnAnyTrackKeepSeparateExistsClauses(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
            ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0']],
        ]);

        self::assertSame(2, $this->countOccurrences($this->buildWhere($state), 'EXISTS'));
    }

    // -------------------------------------------------------------------------
    // Different-source rules remain separate
    // -------------------------------------------------------------------------

    /**
     * Positive rules on *different* multi-track sources must produce separate EXISTS clauses.
     */
    public function testPositiveRulesDifferentSourcesGenerateSeparateExistsClauses(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AC3']],
        ]);

        $sql = $this->buildWhere($state);

        // Two separate EXISTS – one for text, one for audio
        self::assertSame(
            2,
            $this->countOccurrences($sql, 'EXISTS'),
            'Rules for different sources must stay in separate EXISTS clauses.',
        );
        self::assertStringContainsString('mediainfo_text_tracks', $sql);
        self::assertStringContainsString('mediainfo_audio_tracks', $sql);
    }

    // -------------------------------------------------------------------------
    // Negative operators stay separate
    // -------------------------------------------------------------------------

    /**
     * A negative-operator rule (neq) must NOT be grouped with positive rules; it
     * must remain as its own NOT EXISTS clause.
     */
    public function testNegativeRuleIsKeptSeparateAsNotExists(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'neq', 'values' => ['PGS']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('NOT EXISTS', $fragment->sql);
        self::assertStringContainsString('mediainfo_text_tracks', $fragment->sql);
        self::assertContains('PGS', $this->boundValues($fragment));
    }

    /**
     * When both a positive and a negative rule exist for the same source, the
     * positive rule becomes one EXISTS and the negative rule stays as a separate
     * NOT EXISTS, which holds on a file MediaInfo has read, an EXISTS of its own.
     */
    public function testPositiveAndNegativeRuleSameSourceGenerateSeparateClauses(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
            ['source' => 'text', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1']],
        ]);

        $sql = $this->buildWhere($state);

        // One plain EXISTS (positive), and one NOT EXISTS (negative) beside the EXISTS of a read file
        self::assertStringContainsString('NOT EXISTS', $sql);
        self::assertStringContainsString(TrackFilterConditions::READ_BY_MEDIAINFO, $sql);
        // Total EXISTS occurrences: "EXISTS" appears in both "EXISTS" and "NOT EXISTS"
        self::assertSame(
            3,
            $this->countOccurrences($sql, 'EXISTS'),
            'A positive rule and a negative rule for the same source must produce separate clauses.',
        );
    }

    // -------------------------------------------------------------------------
    // Condition content inside the grouped EXISTS
    // -------------------------------------------------------------------------

    /**
     * The grouped EXISTS inner WHERE must AND the conditions together, not OR them.
     * Verifies the exact SQL structure for the PGS / stream_kind_order=0 scenario.
     */
    public function testGroupedExistsInnerConditionsAreAndedTogether(): void
    {
        $state = $this->makeState([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS'], 'track' => 'same'],
            ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0'], 'track' => 'same'],
        ]);

        $fragment = $this->buildWhereFragment($state);
        $sql = $fragment->sql;

        // Both conditions must appear between the same EXISTS (... ) block.
        // A structural check: _fmt.format = :vN AND _fmt.stream_kind_order = :vM
        // must appear within the same EXISTS clause (i.e., not separated by a top-level AND EXISTS).
        $existsStart = strpos($sql, 'EXISTS (');
        self::assertNotFalse($existsStart, 'EXISTS clause not found.');

        // Walk to the matching closing paren
        $len = strlen($sql);
        $i = $existsStart + strlen('EXISTS (');
        $depth = 1;
        while ($i < $len && $depth > 0) {
            if ($sql[$i] === '(') {
                $depth++;
            } elseif ($sql[$i] === ')') {
                $depth--;
            }
            $i++;
        }
        $existsBlock = substr($sql, $existsStart, $i - $existsStart);

        self::assertStringContainsString(
            '_fmt."format" =',
            $existsBlock,
            'format condition must be inside the EXISTS block.',
        );
        self::assertStringContainsString(
            'stream_kind_order',
            $existsBlock,
            'stream_kind_order condition must be inside the EXISTS block.',
        );
        self::assertStringContainsString(
            ' AND ',
            $existsBlock,
            'Conditions inside the EXISTS block must be joined with AND.',
        );
        // Both values are bound.
        self::assertContains('PGS', $this->boundValues($fragment));
        self::assertContains('0', $this->boundValues($fragment));
    }

    // -------------------------------------------------------------------------
    // OR connector: AND-groups joined by OR
    // -------------------------------------------------------------------------

    /**
     * A preset with no connector keys (every rule implicitly AND-ed) must produce the same
     * top-level AND structure as before. No OR wrapping, each condition independent.
     */
    public function testNoConnectorRulesProduceIndependentAndConditions(): void
    {
        $state = $this->makeState([
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100']],
        ]);

        $sql = $this->buildWhere($state);

        // Both column conditions present, joined by AND, with no OR wrapping introduced.
        self::assertStringContainsString('mf."file_extension"', $sql);
        self::assertStringContainsString('mf."file_size"', $sql);
        self::assertSame(
            0,
            $this->countOccurrences($sql, ' OR '),
            'An all-AND preset must not introduce any OR into the WHERE clause.',
        );
    }

    /**
     * Two AND-groups separated by an "or" connector must compile to a single wrapped
     * ((groupA) OR (groupB)) expression.
     */
    public function testTwoGroupsAreOredTogether(): void
    {
        $state = $this->makeState([
            // Group A: extension = mkv AND size > 100
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'and'],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100'], 'connector' => 'or'],
            // Group B: extension = mp4
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mp4'], 'connector' => 'and'],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString(
            ' OR ',
            $fragment->sql,
            'Two groups joined by an OR connector must produce an OR in the SQL.',
        );
        $bound = $this->boundValues($fragment);
        self::assertContains('mkv', $bound);
        self::assertContains('mp4', $bound);
        // file_size gt 100 binds the numeric value as an integer.
        self::assertContains(100, $bound);
        self::assertStringContainsString('CAST(mf."file_size" AS REAL) >', $fragment->sql);
    }

    /**
     * Same text rules AND-ed in the SAME group collapse into one test of one track, and the same
     * source in another OR-group is an alternative test of any track. Both look the file's text
     * tracks up in one EXISTS, whose track meets the first group's tests together or the second
     * group's, so the second group's rule is never tied to the first group's track.
     * TrackSameFilterExecutionTest runs such mixes against real rows.
     */
    public function testSameSourceAcrossOrGroupsIsOneLookUpWithIndependentAlternatives(): void
    {
        $state = $this->makeState([
            // Group A: two text rules (same track)
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS'], 'connector' => 'and', 'track' => 'same'],
            ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0'], 'connector' => 'or', 'track' => 'same'],
            // Group B: one text rule (independent)
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['SRT'], 'connector' => 'and'],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertSame(1, $this->countOccurrences($fragment->sql, 'EXISTS'), $fragment->sql);
        self::assertMatchesRegularExpression('/AND \(\(.+ AND .+\) OR \(.+\)\)\)/', $fragment->sql, 'The tests of the first group are not together in one alternative.');
        self::assertContains('PGS', $this->boundValues($fragment));
        self::assertContains('SRT', $this->boundValues($fragment));
    }

    /**
     * A group whose rule cannot be read matches nothing, and is no empty branch that matches
     * everything.
     */
    public function testAnUnreadableGroupMatchesNothing(): void
    {
        $state = $this->makeState([
            // Group A: valid
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'or'],
            // Group B: unknown field, which matches nothing
            ['source' => 'file', 'field' => 'not_a_real_field', 'operator' => 'eq', 'values' => ['x'], 'connector' => 'and'],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertContains('mkv', $this->boundValues($fragment));
        self::assertStringContainsString(' OR (1 = 0)', $fragment->sql);
    }

    // -------------------------------------------------------------------------
    // Free-form text-datetime ranges convert the column to a unix epoch.
    // Canonical DbClock columns compare text, with the parsed epoch formatted as UTC.
    // The free-form column stores 'YYYY-MM-DD HH:MM:SS' / ISO-8601 text.
    // -------------------------------------------------------------------------

    public function testCreatedAtRangeFilterComparesCanonicalText(): void
    {
        $state = $this->makeState([
            ['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        // The raw column compares canonical UTC text without per-row conversion.
        self::assertStringNotContainsString("strftime", $fragment->sql);
        self::assertStringContainsString('mf."created_at" >', $fragment->sql);
        // A bare CAST of the text column (the bug) must NOT appear.
        self::assertStringNotContainsString('CAST(mf.created_at AS REAL)', $fragment->sql);
        // The value is bound as canonical UTC text, not quoted into the SQL.
        self::assertContains('2024-01-01 00:00:00', $this->boundValues($fragment));
    }

    public function testCreatedAtEqFilterComparesCanonicalText(): void
    {
        // Equality compares stored canonical text without converting each row.
        // The bound value represents the same instant as canonical UTC text.
        $state = $this->makeState([
            ['source' => 'file', 'field' => 'created_at', 'operator' => 'eq', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringNotContainsString('strftime', $fragment->sql);
        self::assertStringContainsString('mf."created_at" =', $fragment->sql);
        self::assertContains('2024-01-01 00:00:00', $this->boundValues($fragment));
    }

    public function testFileMtimeRangeFilterComparesRawEpochWithoutStrftime(): void
    {
        // file_mtime is a real INTEGER epoch (epoch_stored). It must be compared directly.
        $state = $this->makeState([
            ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringNotContainsString('strftime', $fragment->sql);
        self::assertStringContainsString('CAST(mf."file_mtime" AS REAL) >', $fragment->sql);
        self::assertContains(1704067200, $this->boundValues($fragment));
    }

    public function testEncodedDateRangeFilterStripsUtcSuffixBeforeStrftime(): void
    {
        // mediainfo encoded_date/tagged_date carry a ' UTC' suffix that strftime cannot parse;
        // the REPLACE inside the conversion strips it so the range comparison works.
        $state = $this->makeState([
            ['source' => 'general', 'field' => 'encoded_date', 'operator' => 'lt', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString(FilterDate::instantSql('mg."encoded_date"'), $fragment->sql);
    }

    public function testEntryReleaseDateRangeFilterConvertsColumnInsideExists(): void
    {
        // Linked-entry range filters route through the entries' subquery; the strftime conversion
        // must be applied to the column there too.
        $state = $this->makeState([
            ['source' => 'entry', 'field' => 'release_date', 'operator' => 'gte', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('mf.media_item_id IN (SELECT mei_filter.media_item_id', $fragment->sql);
        self::assertStringContainsString(FilterDate::instantSql('me_filter."release_date"'), $fragment->sql);
    }

    public function testVideoEncodedDateRangeFilterConvertsColumnInsideMultiTrackExists(): void
    {
        // Multi-track range filters route through the mediainfo_video_tracks EXISTS; the conversion
        // (with UTC-strip) must reach the correlated track column.
        $state = $this->makeState([
            ['source' => 'video', 'field' => 'encoded_date', 'operator' => 'gt', 'values' => ['1704067200']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('EXISTS', $fragment->sql);
        self::assertStringContainsString(FilterDate::instantSql('_fmv."encoded_date"'), $fragment->sql);
    }

    // -------------------------------------------------------------------------
    // Type-scoped id-array conditions (mediamanager_tags / custom_formats)

    // These interpolate validated positive integers only (never user strings), so
    // per the parameterization plan they stay inlined and are asserted on the SQL.
    // -------------------------------------------------------------------------

    public function testServarrTagsEqCompilesToMediaItemSemiJoinWithWinnerCheck(): void
    {
        // Positive tag equality is narrow, so it must give the planner a term on the
        // OUTER table (mf.media_item_id) instead of a predicate on the LEFT-JOINed
        // `mmt` alias. And the satellite row it matches must be the title's winning
        // row (lowest connection_id), the same row the join would have picked.
        $state = $this->makeState([
            [
                'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['-rsg'],
                'resolved_lookup' => [
                    'ids_by_type'            => ['sonarr' => [29]],
                    'connection_ids_by_type' => ['sonarr' => [1]],
                    'unresolved'             => [],
                ],
            ],
        ]);

        $sql = $this->buildWhere($state);

        self::assertStringContainsString('mf.media_item_id IN (', $sql);
        self::assertStringContainsString('_sst.connection_id IN (1)', $sql);
        self::assertStringContainsString("LIKE '%,29,%'", $sql);
        self::assertStringContainsString('ORDER BY s.connection_id LIMIT 1', $sql);
        self::assertStringNotContainsString('mmt.connection_id', $sql);
    }

    public function testServarrTagsEqCollisionEmitsPerTypeUnionBranches(): void
    {
        $state = $this->makeState([
            [
                'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['-mark'],
                'resolved_lookup' => [
                    'ids_by_type'            => ['radarr' => [5], 'sonarr' => [5]],
                    'connection_ids_by_type' => ['radarr' => [2], 'sonarr' => [1]],
                    'unresolved'             => [],
                ],
            ],
        ]);

        $sql = $this->buildWhere($state);

        // One semi-join branch per instance type, UNION-ed inside a single IN (…).
        self::assertStringContainsString('mf.media_item_id IN (', $sql);
        self::assertStringContainsString('_sst.connection_id IN (2)', $sql);
        self::assertStringContainsString('_sst.connection_id IN (1)', $sql);
        self::assertStringContainsString('UNION', $sql);
    }

    public function testServarrTagsNeqKeepsJoinedAliasPredicate(): void
    {
        // neq inverts the selectivity (almost every title lacks a given tag), so the
        // semi-join rewrite must NOT apply. The broad form stays on the joined alias,
        // which also keeps files without any satellite row matching (NULL-safe NOT).
        $state = $this->makeState([
            [
                'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'neq', 'values' => ['-rsg'],
                'resolved_lookup' => [
                    'ids_by_type'            => ['sonarr' => [29]],
                    'connection_ids_by_type' => ['sonarr' => [1]],
                    'unresolved'             => [],
                ],
            ],
        ]);

        $sql = $this->buildWhere($state);

        self::assertStringContainsString('NOT (', $sql);
        self::assertStringContainsString('COALESCE(mmt.connection_id IN (1), 0)', $sql);
        self::assertStringNotContainsString('mf.media_item_id IN (', $sql);
    }

    public function testUnresolvableTagEqCompilesToMatchNothing(): void
    {
        $state = $this->makeState([
            [
                'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['nope'],
                'resolved_lookup' => ['ids_by_type' => [], 'connection_ids_by_type' => [], 'unresolved' => ['nope']],
            ],
        ]);

        $sql = $this->buildWhere($state);

        self::assertStringContainsString('1 = 0', $sql);
    }

    public function testUnresolvableTagNeqMatchesEverything(): void
    {
        $state = $this->makeState([
            [
                'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'neq', 'values' => ['nope'],
                'resolved_lookup' => ['ids_by_type' => [], 'connection_ids_by_type' => [], 'unresolved' => ['nope']],
            ],
        ]);

        $sql = $this->buildWhere($state);

        self::assertStringContainsString('1 = 1', $sql);
    }

    public function testCustomFormatsNeqIsANotExistsOverTheFilesFormats(): void
    {
        $state = $this->makeState([
            ['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'neq', 'values' => ['x265']],
        ]);

        $sql = $this->buildWhere($state);

        // A negation over the rows keeps a file with no formats at all.
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM mediamanager_files _cf_file', $sql);
        self::assertStringContainsString('_cf.name COLLATE NOCASE IN (:v1)', $sql);
    }

    public function testCustomFormatsIsNullAsksForAnyFormatRow(): void
    {
        $state = $this->makeState([
            ['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'is_null', 'values' => []],
        ]);

        $sql = $this->buildWhere($state);

        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM mediamanager_files _cf_file JOIN mediamanager_file_custom_formats _cf_link', $sql);
        self::assertStringNotContainsString('mediamanager_custom_formats', $sql);
    }

    public function testCustomFormatsEqReadsTheJoinTableWithoutASatelliteJoin(): void
    {
        $state = $this->makeState([
            ['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'eq', 'values' => ['x265']],
        ]);

        // The count query derives joins from filter rules only. A custom format rule reads
        // its rows inside its own EXISTS, so it joins no satellite.
        $countSql = (new MediaTableQueryBuilder())->buildCountQuery($state)->sql;

        self::assertStringContainsString('EXISTS (SELECT 1 FROM mediamanager_files _cf_file', $countSql);
        self::assertStringNotContainsString('mediamanager_files mmf', $countSql);
        self::assertStringNotContainsString('mediamanager_titles mmt', $countSql);
    }

    // -------------------------------------------------------------------------
    // JSON text-array conditions (genres / languages)
    // -------------------------------------------------------------------------

    public function testGenresEqIsArrayContains(): void
    {
        $state = $this->makeState([
            ['source' => 'title', 'field' => 'genres', 'operator' => 'eq', 'values' => ['Drama']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        // Array-contains LIKE, with the `%"Drama"%` pattern bound rather than quoted.
        self::assertStringContainsString('mtd."genres_json" LIKE :', $fragment->sql);
        self::assertContains('%"Drama"%', $this->boundValues($fragment));
    }

    public function testServarrLanguagesEqRoutesToJsonTextArray(): void
    {
        $state = $this->makeState([
            ['source' => 'mediamanager_file', 'field' => 'languages', 'operator' => 'eq', 'values' => ['English']],
        ]);

        $fragment = $this->buildWhereFragment($state);

        // Routed through the JSON text-array builder (array-contains), NOT a bare equality.
        self::assertStringContainsString('mmf."languages_json" LIKE :', $fragment->sql);
        self::assertContains('%"English"%', $this->boundValues($fragment));
        self::assertStringNotContainsString('mmf."languages_json" = ', $fragment->sql);
    }

    // -------------------------------------------------------------------------
    // Statement self-consistency
    // -------------------------------------------------------------------------

    /**
     * Every satellite alias a filter's WHERE names must be joined by the same statement.
     *
     * This is the assertion the old fragment-level tests could not make. `buildWhere()`
     * returns a condition string and nothing else, so a rule compiling to `mmf.languages`
     * looked perfect in isolation while the query that ran it never joined
     * `mediamanager_files mmf`. SQLite answers that with "no such column" at prepare() time,
     * i.e. a `databaseFailure` on a page that was green in the unit suite. The two halves
     * are decided by different code (the condition builder and `resolveDependencies()`),
     * which is exactly why they can drift apart.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    #[DataProvider('satelliteFilterRuleProvider')]
    public function testAFilteredAliasIsAlwaysJoinedByTheSameStatement(array $rules, string $alias, string $join): void
    {
        $sql = $this->buildWhereFragment($this->makeState($rules))->sql;

        $whereSql = substr($sql, (int) strpos($sql, ' WHERE '));
        self::assertStringContainsString($alias . '.', $whereSql, 'Precondition: the rule must reference the alias.');
        self::assertStringContainsString(
            $join,
            $sql,
            sprintf('The WHERE reads %s.* but the statement never joins it — prepare() would fail.', $alias),
        );
    }

    /** @return array<string, array{0: array<int, array<string, mixed>>, 1: string, 2: string}> */
    public static function satelliteFilterRuleProvider(): array
    {
        return [
            'mediamanager_file languages' => [
                [['source' => 'mediamanager_file', 'field' => 'languages', 'operator' => 'eq', 'values' => ['English']]],
                'mmf',
                'LEFT JOIN mediamanager_files mmf',
            ],
            'mediamanager_file quality_name' => [
                [['source' => 'mediamanager_file', 'field' => 'quality_name', 'operator' => 'eq', 'values' => ['WEBDL-1080p']]],
                'mmf',
                'LEFT JOIN mediamanager_files mmf',
            ],
            'title genres' => [
                [['source' => 'title', 'field' => 'genres', 'operator' => 'eq', 'values' => ['Drama']]],
                'mtd',
                'LEFT JOIN media_title_details mtd',
            ],
        ];
    }
}
