<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Direct coverage of the FilterConditionBuilder public entry, now that the
 * filter-condition family is its own class. The exhaustive SQL-shape assertions
 * still live in MediaTableQueryBuilderFilterRulesTest (exercised through
 * buildWhere); these lock the standalone entry point and its value binding.
 */
final class FilterConditionBuilderTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $rules
     * @return list<SqlFragment>
     */
    private function build(array $rules): array
    {
        return (new FilterConditionBuilder())->buildFilterConditions($rules, new SqlPlaceholderAllocator());
    }

    public function testEmptyRulesProduceNoConditions(): void
    {
        self::assertSame([], $this->build([]));
    }

    /**
     * A credit always names a person, so a person field that is not empty reads the credits alone.
     * Reading every person took 10 s a load on a library of 1.2 million credits.
     */
    public function testAPersonFieldThatIsNotEmptyReadsNoPeople(): void
    {
        foreach ([['people', 'person'], ['people', 'actor'], ['title', 'person'], ['title', 'directors']] as [$source, $field]) {
            $sql = $this->build([['source' => $source, 'field' => $field, 'operator' => 'is_not_null', 'values' => []]])[0]->sql;
            self::assertStringContainsString('media_title_people', $sql, "{$source}.{$field}");
            self::assertStringNotContainsString('people _ppl', $sql, "{$source}.{$field}");
        }
    }

    public function testMultiTrackRuleCompilesToBoundExistsSubquery(): void
    {
        $conds = $this->build([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('EXISTS', $conds[0]->sql);
        self::assertStringContainsString('mediainfo_text_tracks', $conds[0]->sql);
        // The filter value is bound, never inlined as a quoted literal.
        self::assertStringNotContainsString("'PGS'", $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('PGS', $boundValues);
    }

    // -------------------------------------------------------------------------
    // Friendly-label expansion on `format` equality (always active. See
    // TrackFilterConditions::buildTrackFormatEqualityCondition)
    // -------------------------------------------------------------------------

    /**
     * @param list<SqlFragment> $conds
     * @return list<mixed>
     */
    private static function boundValues(array $conds): array
    {
        return array_values(array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings));
    }

    public function testFormatEqualityMatchesEveryRawValueShownUnderThatLabel(): void
    {
        $conds = $this->build([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['SRT']],
        ]);

        $bound = self::boundValues($conds);
        // Matroska's SRT ("UTF-8") and an external.srt ("SubRip") both display as SRT.
        self::assertContains('UTF-8', $bound);
        self::assertContains('SubRip', $bound);
        self::assertContains('SRT', $bound);
        self::assertStringNotContainsString("'UTF-8'", $conds[0]->sql);
    }

    /**
     * The MP3 label comes from the layer, so it must compile to a format+profile pair.
     * a bare `format = 'MPEG Audio'` would sweep in every MP2 and MP1 track.
     */
    public function testLayerDerivedLabelMatchesTheProfileNotJustTheFormat(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['MP3']],
        ]);

        self::assertStringContainsString('format_profile', $conds[0]->sql);
        $bound = self::boundValues($conds);
        self::assertContains('MPEG Audio', $bound);
        self::assertContains('Layer 3', $bound);
        self::assertStringNotContainsString("'Layer 3'", $conds[0]->sql);
    }

    /**
     * Negation reaches the builder as its positive form inside NOT EXISTS, so the widened
     * set is negated as a whole: "not SRT" must exclude the UTF-8 rows too.
     */
    public function testNegatedFormatEqualityNegatesTheWholeExpandedSet(): void
    {
        $conds = $this->build([
            ['source' => 'text', 'field' => 'format', 'operator' => 'neq', 'values' => ['SRT']],
        ]);

        self::assertStringContainsString('NOT EXISTS', $conds[0]->sql);
        self::assertContains('UTF-8', self::boundValues($conds));
    }

    /**
     * A filter written against the literal mediainfo value stays exact. Asking for "UTF-8"
     * must not silently widen to every other spelling of SRT.
     */
    public function testRawFormatValueStillCompilesToAnExactMatch(): void
    {
        $conds = $this->build([
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['UTF-8']],
        ]);

        $bound = self::boundValues($conds);
        self::assertSame(['UTF-8'], $bound);
    }

    /**
     * The no-op guarantee: an unmapped format binds exactly one value, exactly as before
     * this expansion existed.
     */
    public function testUnmappedFormatCompilesToASinglePlainBinding(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC']],
        ]);

        self::assertSame(['AAC'], self::boundValues($conds));
        self::assertStringNotContainsString('format_profile', $conds[0]->sql);
    }

    /**
     * A substring reads the stored text and the label the table shows, so `contains "SRT"` finds a
     * stored "UTF-8" as a style on the cell marks it. Each name is bound, and the profile is read
     * only where a label comes of it.
     */
    public function testSubstringOperatorsReadTheStoredValueAndTheLabel(): void
    {
        $conds = $this->build([
            ['source' => 'text', 'field' => 'format', 'operator' => 'contains', 'values' => ['SRT']],
        ]);

        $bound = self::boundValues($conds);
        self::assertSame(['%SRT%'], array_values(array_filter($bound, static fn(mixed $value): bool => $value === '%SRT%')));
        self::assertContains('UTF-8', $bound);
        self::assertContains('SubRip', $bound);
        self::assertNotContains('S_TEXT/WEBVTT', $bound, 'A stored name whose label does not meet the rule was compared.');
        self::assertStringContainsString(' OR ', $conds[0]->sql);
        self::assertStringNotContainsString('format_profile', $conds[0]->sql);
    }

    /**
     * A substring no label holds reads the stored value alone, so `contains "AAC"` costs one LIKE
     * per track rather than a label worked out for every track, which took 377 ms against 205 ms
     * over 712,212 tracks.
     */
    public function testASubstringNoLabelHoldsReadsTheStoredValueAlone(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'format', 'operator' => 'contains', 'values' => ['AAC']],
        ]);

        self::assertSame(['%AAC%'], self::boundValues($conds));
        self::assertStringNotContainsString(' OR ', $conds[0]->sql);
        self::assertStringNotContainsString('CASE', $conds[0]->sql);
    }

    /** A substring of a layer's label reads that layer's pair alone. */
    public function testASubstringOfALayerLabelReadsThatLayerAlone(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'format', 'operator' => 'contains', 'values' => ['P3']],
        ]);

        $bound = self::boundValues($conds);
        self::assertContains('Layer 3', $bound);
        self::assertNotContains('Layer 2', $bound);
        self::assertNotContains('MLP FBA', $bound);
        self::assertStringNotContainsString('CASE', $conds[0]->sql);
    }

    /** A non-format column of the same track source must be untouched by any of this. */
    public function testOtherTrackColumnsAreUnaffected(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'codec_id', 'operator' => 'eq', 'values' => ['A_OPUS']],
        ]);

        self::assertSame(['A_OPUS'], self::boundValues($conds));
    }

    public function testNumericColumnRuleBindsItsValue(): void
    {
        $conds = $this->build([
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['1000']],
        ]);

        self::assertCount(1, $conds);
        self::assertNotSame([], $conds[0]->bindings);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains(1000, $boundValues);
    }

    public function testTitleKindRuleBindsItsValueOnTheTitleTable(): void
    {
        $conds = $this->build([
            ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('_smt."kind"', $conds[0]->sql);
        self::assertStringNotContainsString("'series'", $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('series', $boundValues);
    }

    /**
     * The generic person field matches a credited name in ANY role, so its EXISTS
     * must NOT constrain media_title_people.role_kind. The distinguishing feature
     * from the per-role actors/directors/writers/producers fields.
     */
    public function testPersonAnyRoleCompilesToRoleUnscopedPeopleExists(): void
    {
        $conds = $this->build([
            ['source' => 'title', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Hardy']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('media_title_people', $conds[0]->sql);
        self::assertStringContainsString('_ppl.name', $conds[0]->sql);
        self::assertStringNotContainsString('role_kind', $conds[0]->sql);
        self::assertStringNotContainsString("'Tom Hardy'", $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('Tom Hardy', $boundValues);
    }

    /** Regression: the per-role people fields still scope the EXISTS by role_kind. */
    public function testActorsRuleStillScopesByRoleType(): void
    {
        $conds = $this->build([
            ['source' => 'title', 'field' => 'actors', 'operator' => 'eq', 'values' => ['Tom Hardy']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('media_title_people', $conds[0]->sql);
        self::assertStringContainsString('role_kind', $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('actor', $boundValues);
        self::assertContains('Tom Hardy', $boundValues);
    }

    // Music Tags group (mediainfo_music_tags, grain=file)

    public function testMusicTagRuleBindsValueOnMediaInfoMusicTable(): void
    {
        $conds = $this->build([
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('mm."album"', $conds[0]->sql);
        self::assertStringNotContainsString("'Shades of Purple'", $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('Shades of Purple', $boundValues);
    }

    public function testMusicCoverBooleanRuleCompilesOnMediaInfoMusic(): void
    {
        $conds = $this->build([
            ['source' => 'music', 'field' => 'cover', 'operator' => 'eq', 'values' => ['1']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('mm."cover"', $conds[0]->sql);
    }

    // Unified People group (title + per-track credits)

    /**
     * The generic `people.person` field matches a credited name at either grain, so it
     * must reference BOTH media_title_people and media_entry_people, unioned, and never
     * constrain role_kind.
     */
    public function testPeopleGroupPersonMatchesBothGrainsUnscopedByRole(): void
    {
        $conds = $this->build([
            ['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Marion']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('media_title_people', $conds[0]->sql);
        self::assertStringContainsString('media_entry_people', $conds[0]->sql);
        self::assertStringContainsString(' UNION ', ' ' . preg_replace('/\s+/', ' ', $conds[0]->sql));
        self::assertStringNotContainsString('role_kind', $conds[0]->sql);
        self::assertStringNotContainsString("'Marion'", $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        self::assertContains('Marion', $boundValues);
    }

    // Media-item semi-join (the shape the planner can seek on)

    /**
     * The regression this class exists to pin: a people/title filter must put its term on
     * `mf.media_item_id`, the outer-most table, not on a LEFT-JOINed alias or a correlated
     * EXISTS. media_files reaches the identity chain through two LEFT JOINs, and the right
     * table of a LEFT JOIN can never be hoisted above its left table. So any other shape
     * forces `SCAN media_files` and pays the probe 138K times however narrow the filter is.
     * On the production copy that was about 0.6s per query and four queries per page render.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function seekableRuleProvider(): array
    {
        return [
            'people.person eq'    => [['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
            'people.person like'  => [['source' => 'people', 'field' => 'person', 'operator' => 'contains', 'values' => ['Cruise']]],
            'people.actor eq'     => [['source' => 'people', 'field' => 'actor', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
            'people.composer eq'  => [['source' => 'people', 'field' => 'composer', 'operator' => 'eq', 'values' => ['Björk']]],
            'title.person eq'     => [['source' => 'title', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
            'title.actors eq'     => [['source' => 'title', 'field' => 'actors', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
            'title.title_path eq' => [['source' => 'title', 'field' => 'title_path', 'operator' => 'eq', 'values' => ['/media/Movies/Top Gun (1986)']]],
            'title.artist eq'     => [['source' => 'title', 'field' => 'artist', 'operator' => 'eq', 'values' => ['M2M']]],
            'title.imdb_id eq'    => [['source' => 'title', 'field' => 'imdb_id', 'operator' => 'eq', 'values' => ['tt0092099']]],
        ];
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('seekableRuleProvider')]
    public function testSelectiveIdentityFilterCompilesToMediaItemSemiJoin(array $rule): void
    {
        $conds = $this->build([$rule]);

        self::assertCount(1, $conds);
        self::assertStringStartsWith(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $conds[0]->sql);
    }

    /**
     * A negative people rule probes each file's credits, since most files match it and a page
     * stops early, and offers the items its positive form names as the set a count reads. A
     * whole name is looked up once, so a file probes for a known person.
     */
    public function testANegativePeopleRuleProbesEachFileAndOffersTheItemsItLeavesOut(): void
    {
        foreach (['neq' => '_mtp.person_id IN (SELECT _ppl.id FROM people _ppl', 'not_contains' => 'JOIN people _ppl'] as $operator => $probe) {
            $rules = [['source' => 'people', 'field' => 'person', 'operator' => $operator, 'values' => ['Tom Cruise']]];
            $conds = $this->build($rules);

            self::assertCount(1, $conds, $operator);
            self::assertStringNotContainsString(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $conds[0]->sql, $operator);
            self::assertStringStartsWith('NOT (EXISTS (SELECT 1 FROM media_title_people', $conds[0]->sql, $operator);
            self::assertStringContainsString($probe, $conds[0]->sql, $operator);

            $sources = (new FilterConditionBuilder())->collectFilterSetSources($rules);
            self::assertCount(1, $sources, $operator);
            self::assertTrue($sources[0]->negated, $operator);
            self::assertSame('media_item_id', $sources[0]->keyColumn, $operator);
        }
    }

    /** A match state has no column, so a set of it would fail the whole request's sets. */
    public function testAMatchStateOffersNoKeySet(): void
    {
        foreach (['eq', 'neq'] as $operator) {
            self::assertSame([], (new FilterConditionBuilder())->collectFilterSetSources([
                ['source' => 'themoviedb_title', 'field' => 'match_state', 'operator' => $operator, 'values' => ['matched']],
            ]), $operator);
        }
    }

    /**
     * `is_null` is NOT equivalent under the semi-join rewrite: `mtd.studio IS NULL` matches
     * a file whose LEFT JOIN produced no title row at all, while a media_item id list built
     * from media_titles can only contain files that have one. It must keep the alias form.
     */
    public function testTitleIsNullKeepsTheAliasPredicateBecauseTheRewriteIsNotEquivalent(): void
    {
        $conds = $this->build([
            ['source' => 'title', 'field' => 'studio', 'operator' => 'is_null', 'values' => []],
        ]);

        self::assertCount(1, $conds);
        self::assertSame("(mtd.\"studio\" IS NULL OR mtd.\"studio\" = '')", $conds[0]->sql);
    }

    /**
     * A role-scoped People field (e.g. composer) scopes BOTH the title-level and the
     * per-track EXISTS to that role_kind. So the role value is bound twice.
     */
    public function testPeopleGroupComposerScopesBothGrainsByRole(): void
    {
        $conds = $this->build([
            ['source' => 'people', 'field' => 'composer', 'operator' => 'eq', 'values' => ['Björk']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('media_title_people', $conds[0]->sql);
        self::assertStringContainsString('media_entry_people', $conds[0]->sql);
        self::assertStringContainsString('role_kind', $conds[0]->sql);
        $boundValues = array_map(static fn(array $b): mixed => $b[0], $conds[0]->bindings);
        // Role bound once per grain (title + entry).
        self::assertSame(2, count(array_filter($boundValues, static fn(mixed $v): bool => $v === 'composer')));
        self::assertContains('Björk', $boundValues);
    }

    // Presence pseudo-columns (library-health coverage filters)

    /**
     * The presence filters compile to EXISTS/NOT EXISTS whose SQL mirrors
     * LibraryStatisticsCalculator exactly, so a clicked health row matches the set
     * the tooltip counted. These three assertions pin the SQL shape per source and
     * the linked↔missing polarity; mutating the EXISTS to a column equality or
     * flipping the polarity makes at least one fail.
     */
    public function testMediaInfoPresenceCompilesToExistsOverMediaInfoGeneralCorrelatedOnTheFile(): void
    {
        $linked = $this->build([
            ['source' => 'general', 'field' => 'analyzed', 'operator' => 'eq', 'values' => ['analyzed']],
        ]);
        self::assertCount(1, $linked);
        self::assertSame(
            'EXISTS (SELECT 1 FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id)',
            $linked[0]->sql,
        );

        $missing = $this->build([
            ['source' => 'general', 'field' => 'analyzed', 'operator' => 'eq', 'values' => ['missing']],
        ]);
        self::assertSame(
            'NOT EXISTS (SELECT 1 FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id)',
            $missing[0]->sql,
        );
    }

    public function testServarrPresenceCompilesToExistsOverServarrTitlesCorrelatedOnTheTitle(): void
    {
        $linked = $this->build([
            ['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['linked']],
        ]);
        self::assertCount(1, $linked);
        self::assertSame(
            'EXISTS (SELECT 1 FROM mediamanager_titles st WHERE st.media_title_id = mt.id AND COALESCE(CAST(st.remote_id AS INTEGER), 0) > 0 AND +st.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL))',
            $linked[0]->sql,
        );

        $missing = $this->build([
            ['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'neq', 'values' => ['linked']],
        ]);
        self::assertSame(
            'NOT EXISTS (SELECT 1 FROM mediamanager_titles st WHERE st.media_title_id = mt.id AND COALESCE(CAST(st.remote_id AS INTEGER), 0) > 0 AND +st.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL))',
            $missing[0]->sql,
        );
    }

    /**
     * The presence pseudo-column reads the SHARED mediaserver_titles table, so it must
     * carry the `service = 'plex'` scope. Otherwise a Jellyfin row would answer
     * "is this title linked to Plex?" with yes.
     */
    public function testPlexPresenceCompilesToExistsOverMediaserverTitlesScopedToPlex(): void
    {
        $expected = "EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = mt.id "
            . "AND pt.service = 'plex' AND COALESCE(pt.remote_id, '') NOT IN ('', '0') AND pt.matched_another_work = 0 "
            . "AND +pt.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL))";

        $linked = $this->build([
            ['source' => 'plex_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['linked']],
        ]);
        self::assertCount(1, $linked);
        self::assertSame($expected, $linked[0]->sql);

        $missing = $this->build([
            ['source' => 'plex_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']],
        ]);
        self::assertSame('NOT ' . $expected, $missing[0]->sql);
    }

    // -------------------------------------------------------------------------
    // Raw JSON columns (`extra` / `misc`). Searched as text, see MediaTableMetadata $js
    // -------------------------------------------------------------------------

    /**
     * The motivating case: mediainfo records `"IsTruncated":"Yes"` inside General.extra for
     * a damaged MKV, and nothing in the app could find it. Searching the serialized document
     * as text is deliberate. Measured on the production library, json_extract costs the same
     * (~500ms, the cost is the 222 MB scan) and cannot reach a nested key at all.
     */
    public function testGeneralExtraContainsCompilesToABoundLikeOnTheRawJsonText(): void
    {
        $conds = $this->build([
            ['source' => 'general', 'field' => 'extra', 'operator' => 'contains', 'values' => ['"IsTruncated"']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('LIKE', $conds[0]->sql);
        self::assertStringContainsString('extra', $conds[0]->sql);
        // The needle is bound, never inlined. Quotes in the value would otherwise terminate
        // the SQL string literal.
        self::assertStringNotContainsString('IsTruncated', $conds[0]->sql);
        self::assertContains('%"IsTruncated"%', self::boundValues($conds));
    }

    /** A multi-track grain wraps the same text search in its per-track EXISTS. */
    public function testAudioExtraContainsCompilesInsideTheMultiTrackExists(): void
    {
        $conds = $this->build([
            ['source' => 'audio', 'field' => 'extra', 'operator' => 'contains', 'values' => ['dialnorm']],
        ]);

        self::assertCount(1, $conds);
        self::assertStringContainsString('EXISTS', $conds[0]->sql);
        self::assertStringContainsString('mediainfo_audio_tracks', $conds[0]->sql);
        self::assertStringContainsString('LIKE', $conds[0]->sql);
        self::assertContains('%dialnorm%', self::boundValues($conds));
    }

    /**
     * These columns are never SQL NULL. The parser serializes a track that carried no extra
     * fields as '[]' (an empty PHP array through `RowCast::mapToJson()`; 57,800 of 136,000
     * `mediainfo_general_tracks` rows on the production library). So a plain `IS NULL` would match
     * zero rows on any library, and `IS NOT NULL` every row. Both read as a broken filter
     * rather than an empty result.
     *
     * The set is built from {@see MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS} rather
     * than spelled out here, so the filter cannot drift from the style evaluator and the
     * population hint that read the same list.
     */
    public function testJsonBlobNullOperatorsTreatAnEmptyDocumentAsAbsent(): void
    {
        $expectedSet = "IN ('', " . implode(', ', array_map(
            static fn(string $doc): string => "'{$doc}'",
            MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS,
        )) . ')';

        $empty = $this->build([
            ['source' => 'general', 'field' => 'misc', 'operator' => 'is_null', 'values' => []],
        ]);
        self::assertCount(1, $empty);
        self::assertStringContainsString($expectedSet, $empty[0]->sql);
        self::assertStringContainsString("'[]'", $empty[0]->sql, 'the serialization that actually occurs');
        self::assertStringContainsString('IS NULL', $empty[0]->sql);

        $present = $this->build([
            ['source' => 'general', 'field' => 'misc', 'operator' => 'is_not_null', 'values' => []],
        ]);
        self::assertCount(1, $present);
        self::assertStringStartsWith('NOT (', $present[0]->sql);
        self::assertStringContainsString($expectedSet, $present[0]->sql);
    }

    /**
     * Only contains/not_contains and the null pair are declared for a JSON column. An
     * equality against a whole serialized document is answerable but meaningless, and the
     * catalog is the gate that keeps it from being offered or compiled.
     */
    public function testEqualityIsNotOfferedForARawJsonColumn(): void
    {
        $operators = \App\MediaTable\Fields\MediaTableMetadata::filterFields()['general.extra']['operators'] ?? [];

        self::assertSame(['contains', 'not_contains', 'is_null', 'is_not_null'], $operators);
    }

    // -------------------------------------------------------------------------
    // buildJsonBlobCondition(). The seam the style match-set pass compiles through
    // -------------------------------------------------------------------------

    /**
     * A style on a General JSON column is decided in SQL against the full stored document,
     * because the rendered cell is only a
     * {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP}-char preview.
     * It compiles through THIS seam onto the same private builder the filter uses, so the two
     * cannot drift into answering the same rule differently. That shared compilation is what
     * these assertions lock.
     */
    public function testJsonBlobSeamCompilesTheSameBoundLikeAsTheFilter(): void
    {
        $builder = new FilterConditionBuilder();

        $viaSeam = $builder->buildJsonBlobCondition(
            'general',
            'extra',
            '"extra_json"',
            'contains',
            ['"IsTruncated"'],
            new SqlPlaceholderAllocator(),
        );
        self::assertNotNull($viaSeam);
        self::assertStringContainsString('"extra_json" LIKE', $viaSeam->sql);
        self::assertStringContainsString("ESCAPE '\\'", $viaSeam->sql);
        self::assertStringNotContainsString('IsTruncated', $viaSeam->sql);
        self::assertSame(['%"IsTruncated"%'], array_map(
            static fn(array $b): mixed => $b[0],
            array_values($viaSeam->bindings),
        ));

        // The filter route compiles the identical predicate for the same rule. Same operator,
        // same escaping, same bound needle. Differing only in the column reference it targets.
        $viaFilter = $this->build([
            ['source' => 'general', 'field' => 'extra', 'operator' => 'contains', 'values' => ['"IsTruncated"']],
        ]);
        self::assertCount(1, $viaFilter);
        self::assertSame(
            str_replace('"extra_json"', 'COL', $viaSeam->sql),
            str_replace('mg."extra_json"', 'COL', $viaFilter[0]->sql),
            'the style seam and the filter must compile the same predicate for the same rule',
        );
    }

    /** The null pair keeps its empties-awareness through the seam. */
    public function testJsonBlobSeamCompilesTheEmptyDocumentSetForTheNullPair(): void
    {
        $builder = new FilterConditionBuilder();

        $empty = $builder->buildJsonBlobCondition('general', 'misc', '"misc"', 'is_null', [], new SqlPlaceholderAllocator());
        self::assertNotNull($empty);
        self::assertStringContainsString('"misc" IS NULL', $empty->sql);
        self::assertStringContainsString("'{}'", $empty->sql);

        $present = $builder->buildJsonBlobCondition('general', 'misc', '"misc"', 'is_not_null', [], new SqlPlaceholderAllocator());
        self::assertNotNull($present);
        self::assertStringStartsWith('NOT (', $present->sql);
    }

    /**
     * The seam refuses anything that is not a declared JSON column, or an operator that
     * column does not offer. A rule it cannot compile gets no match set and falls back to
     * ordinary in-memory evaluation rather than compiling into something else.
     */
    public function testJsonBlobSeamRefusesNonJsonFieldsAndUnofferedOperators(): void
    {
        $builder = new FilterConditionBuilder();
        $alloc = new SqlPlaceholderAllocator();

        self::assertNull($builder->buildJsonBlobCondition('general', 'format', '"format"', 'contains', ['x'], $alloc));
        self::assertNull($builder->buildJsonBlobCondition('general', 'extra', '"extra"', 'eq', ['x'], $alloc));
        self::assertNull($builder->buildJsonBlobCondition('general', 'nope', '"nope"', 'contains', ['x'], $alloc));
    }

    /**
     * An entry-grain rule reaches its satellite through `media_entries`, and the
     * `media_volumes` hop between them is joined only when something references it.
     *
     * The correlated EXISTS runs once per candidate file, so a table joined inside it and
     * never read is a B-tree descent per live file for nothing. Every volume-grain rule
     * does reference it, which is the half that has to keep working.
     */
    public function testTheVolumeHopIsJoinedOnlyWhenTheRuleReachesThroughIt(): void
    {
        $entryRule = $this->build([[
            'source' => 'entry', 'field' => 'name', 'operator' => 'is_not_null', 'values' => [],
        ]]);
        self::assertCount(1, $entryRule);
        self::assertStringContainsString('media_entries me_filter', $entryRule[0]->sql);
        self::assertStringNotContainsString('media_volumes mvo_filter', $entryRule[0]->sql);

        $volumeRule = $this->build([[
            'source' => 'volume', 'field' => 'number', 'operator' => 'eq', 'values' => ['2'],
        ]]);
        self::assertCount(1, $volumeRule);
        self::assertStringContainsString('media_volumes mvo_filter', $volumeRule[0]->sql);

        // The packed season/episode ordinal reads mvo_filter.number out of an expression
        // rather than a column reference, which is the case a naive check misses.
        $packedRule = $this->build([[
            'source' => 'entry', 'field' => 'volume_plus_entry', 'operator' => 'eq', 'values' => ['1001'],
        ]]);
        self::assertCount(1, $packedRule);
        self::assertStringContainsString('media_volumes mvo_filter', $packedRule[0]->sql);
    }

    /**
     * A unit named in the materialized-set map compiles to a membership test on
     * `media_files` and nothing else, keyed on the column its table name carries.
     */
    public function testAMaterializedUnitCompilesToAMembershipTest(): void
    {
        $rules = [[
            'source' => 'emby_entry', 'field' => 'has_intro_marker', 'operator' => 'is_not_null', 'values' => [],
        ]];
        $sources = (new FilterConditionBuilder())->collectFilterSetSources($rules);
        self::assertCount(1, $sources);
        self::assertSame('media_item_id', $sources[0]->keyColumn);

        $compiled = (new FilterConditionBuilder())->buildFilterConditions(
            $rules,
            new SqlPlaceholderAllocator(),
            [$sources[0]->fingerprint => 'tbr_filter_set_media_item_id_0'],
        );

        self::assertCount(1, $compiled);
        self::assertSame('mf.media_item_id IN (SELECT id FROM tbr_filter_set_media_item_id_0)', $compiled[0]->sql);
        self::assertSame([], $compiled[0]->bindings);
    }

    /** A broad server-title filter carries title ids rather than one id per matching file. */
    public function testMediaServerTitleFiltersUseOneRankedSetPerTitle(): void
    {
        $rules = [[
            'source' => 'plex_title', 'field' => 'guid', 'operator' => 'is_not_null', 'values' => [],
        ]];
        $builder = new FilterConditionBuilder();
        $sources = $builder->collectFilterSetSources($rules);

        self::assertCount(1, $sources);
        self::assertSame('media_title_id', $sources[0]->keyColumn);
        self::assertStringContainsString('ROW_NUMBER() OVER (PARTITION BY _mst.media_title_id', $sources[0]->keySelectSql);
        self::assertStringContainsString("_mst.service = 'plex'", $sources[0]->keySelectSql);
        self::assertStringNotContainsString('JOIN media_items', $sources[0]->keySelectSql);

        $fallback = $builder->buildFilterConditions($rules, new SqlPlaceholderAllocator());
        self::assertCount(1, $fallback);
        self::assertStringStartsWith('mf.media_item_id IN (SELECT _set_item.id', $fallback[0]->sql);

        $materialized = $builder->buildFilterConditions(
            $rules,
            new SqlPlaceholderAllocator(),
            [$sources[0]->fingerprint => 'tbr_filter_set_media_title_id_0'],
        );
        self::assertSame(
            'mf.media_item_id IN (SELECT _filter_item.id FROM media_items _filter_item'
            . ' JOIN tbr_filter_set_media_title_id_0 _filter_title'
            . ' ON _filter_title.id = _filter_item.media_title_id)',
            $materialized[0]->sql,
        );
    }

    /**
     * The fingerprint is positional, so the map cannot name the wrong unit when a preset
     * holds several rules and one of them merges into a shared multi-track EXISTS.
     */
    public function testEachUnitOfAMixedPresetGetsItsOwnFingerprint(): void
    {
        $sources = (new FilterConditionBuilder())->collectFilterSetSources([
            ['source' => 'video', 'field' => 'compression_mode', 'operator' => 'is_not_null', 'values' => [], 'track' => 'same'],
            ['source' => 'video', 'field' => 'scan_type', 'operator' => 'is_not_null', 'values' => [], 'track' => 'same'],
            ['source' => 'general', 'field' => 'encoded_library_name', 'operator' => 'is_not_null', 'values' => []],
        ]);

        $fingerprints = array_map(static fn($source): string => $source->fingerprint, $sources);
        self::assertSame(['g0:track:video#same', 'g0:rule:0'], $fingerprints, 'the two Same video rules share one set');
    }

    /** A rule on any track is a unit of its own, named by its index in the AND run. */
    public function testEachRuleOnAnyTrackGetsItsOwnFingerprint(): void
    {
        $sources = (new FilterConditionBuilder())->collectFilterSetSources([
            ['source' => 'video', 'field' => 'compression_mode', 'operator' => 'is_not_null', 'values' => []],
            ['source' => 'video', 'field' => 'scan_type', 'operator' => 'is_not_null', 'values' => []],
            ['source' => 'general', 'field' => 'encoded_library_name', 'operator' => 'is_not_null', 'values' => []],
        ]);

        $fingerprints = array_map(static fn($source): string => $source->fingerprint, $sources);
        self::assertSame(['g0:track:video:0', 'g0:track:video:1', 'g0:rule:0'], $fingerprints);
    }

    /**
     * A fractional percentage binds as whole points over its scale, 125 over 1000 for 12.5, so
     * both engines compare integers. It puts the boundary between two sizes.
     */
    public function testAFractionalPercentageComparesAsANumber(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_size INTEGER)');
        $db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, file_size INTEGER)');
        $db->exec('INSERT INTO media_files VALUES (1, 112), (2, 113), (3, 88), (4, 87)');
        $db->exec('INSERT INTO mediainfo_general_tracks VALUES (1, 100), (2, 100), (3, 100), (4, 100)');

        $matches = [];
        foreach (['percent_above_gte', 'percent_below_gte', 'percent_difference_gt'] as $operator) {
            [$condition] = $this->build([[
                'source' => 'file', 'field' => 'file_size', 'operator' => $operator, 'values' => [],
                'compare_to' => ['source' => 'general', 'field' => 'file_size'], 'percent' => '12.5',
            ]]);
            self::assertSame([':v1' => [125, SQLITE3_INTEGER], ':v2' => [1000, SQLITE3_INTEGER]], $condition->bindings);
            $statement = $db->prepare('SELECT mf.id FROM media_files mf'
                . ' LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'
                . ' WHERE ' . $condition->sql . ' ORDER BY mf.id');
            self::assertNotFalse($statement, $db->lastErrorMsg());
            foreach ($condition->bindings as $name => [$value, $type]) {
                $statement->bindValue($name, $value, $type);
            }
            $result = $statement->execute();
            self::assertNotFalse($result, $db->lastErrorMsg());
            $rows = $result->fetchAll(SQLITE3_ASSOC);
            self::assertNotFalse($rows, $db->lastErrorMsg());
            $matches[$operator] = array_column($rows, 'id');
        }
        $db->close();

        self::assertSame(
            ['percent_above_gte' => [2], 'percent_below_gte' => [4], 'percent_difference_gt' => [2, 4]],
            $matches,
        );
    }
}
