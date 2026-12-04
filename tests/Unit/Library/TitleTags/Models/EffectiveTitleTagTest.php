<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\Models\TitleTagUsage;
use PHPUnit\Framework\TestCase;

/**
 * Both models map one aggregate row onto a value object, and both are built from a row
 * that carries `tags.*` AND the aggregate columns at once. The tag is constructed from
 * the very same array, not a nested one.
 *
 * The interesting half is {@see EffectiveTitleTag}'s `sources`, which arrives as
 * `GROUP_CONCAT(source_kind || ':' || source_key, '|')`. That is a string the database
 * built by concatenation, so it degrades in ways a typed column cannot: SQLite yields NULL
 * for the whole expression when `source_key` is NULL and GROUP_CONCAT then skips it, and
 * the separator can legitimately produce empty segments. These are the shapes the parsing
 * has to survive, because `hasManualAssignment`, which decides whether a tag may be
 * removed by hand. Is computed independently of the list and stays true regardless.
 */
final class EffectiveTitleTagTest extends TestCase
{
    public function testItSplitsTheConcatenatedSourceListOnThePipe(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row(['sources' => 'manual:user|rule:7|plex:library-1']));

        self::assertSame(['manual:user', 'rule:7', 'plex:library-1'], $tag->sources);
    }

    /**
     * An absent or empty aggregate means no sources at all. Never a list holding one
     * empty string, which would render as a blank source badge in the tag tooltip.
     */
    public function testAnEmptySourceListIsNoSourcesRatherThanOneBlankOne(): void
    {
        foreach ([null, '', ['sources' => null]] as $variant) {
            $row = is_array($variant) ? $this->row($variant) : $this->row(['sources' => $variant]);

            self::assertSame([], EffectiveTitleTag::fromRow($row)->sources);
        }

        $withoutColumn = $this->row();
        unset($withoutColumn['sources']);
        self::assertSame([], EffectiveTitleTag::fromRow($withoutColumn)->sources);
    }

    /**
     * Empty segments are dropped. GROUP_CONCAT skips a row whose concatenation came out
     * NULL, but a separator can still be left adjacent to another, and an empty entry
     * would be rendered as a badge with no text.
     */
    public function testEmptySegmentsAreDroppedAndTheListStaysAList(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row(['sources' => 'manual:user||rule:7|']));

        self::assertSame(['manual:user', 'rule:7'], $tag->sources);
        self::assertSame([0, 1], array_keys($tag->sources), 'The list must be reindexed, not left with holes.');
    }

    /**
     * The same source can assign a tag more than once. Two rules, or a rule that also
     * matched under a different key, and the badge row must show it once.
     */
    public function testRepeatedSourcesCollapseToOneAndKeepTheirOrder(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row(['sources' => 'rule:7|manual:user|rule:7|rule:9']));

        self::assertSame(['rule:7', 'manual:user', 'rule:9'], $tag->sources);
    }

    /**
     * `has_manual_assignment` comes from `MAX(CASE WHEN … THEN 1 ELSE 0 END)`, so it is a
     * number, and it must be, because RowCast::bool is numeric-only: it answers false for
     * a real PHP `true`. Pinned across the spellings SQLite may hand back so a future
     * rewrite of that column to a boolean expression fails here rather than quietly making
     * every tag look rule-assigned and therefore unremovable by hand.
     */
    public function testTheManualAssignmentFlagIsReadFromTheNumericAggregate(): void
    {
        self::assertTrue(EffectiveTitleTag::fromRow($this->row(['has_manual_assignment' => 1]))->hasManualAssignment);
        self::assertTrue(EffectiveTitleTag::fromRow($this->row(['has_manual_assignment' => '1']))->hasManualAssignment);
        self::assertFalse(EffectiveTitleTag::fromRow($this->row(['has_manual_assignment' => 0]))->hasManualAssignment);
        self::assertFalse(EffectiveTitleTag::fromRow($this->row(['has_manual_assignment' => '0']))->hasManualAssignment);
        self::assertFalse(EffectiveTitleTag::fromRow($this->row(['has_manual_assignment' => null]))->hasManualAssignment);
    }

    /**
     * `source_labels` is the human half. `Manual`, `Rule: Anime titles`,
     * `Sonarr: anime`, and it pairs with `sources` BY POSITION. That is the whole
     * reason both lists are split before either is de-duplicated: shortening one on
     * its own slides every later label onto the wrong owner, and the tooltip then
     * confidently names the wrong rule.
     */
    public function testSourceLabelsPairWithSourcesByPosition(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row([
            'sources' => 'rule:7|manual:user|rule:7|integration:mapping:3',
            'source_labels' => 'Rule: Anime titles|Manual|Rule: Anime titles|Sonarr: anime',
        ]));

        self::assertSame(['rule:7', 'manual:user', 'integration:mapping:3'], $tag->sources);
        self::assertSame(['Rule: Anime titles', 'Manual', 'Sonarr: anime'], $tag->sourceLabels);
    }

    /**
     * A rule or mapping deleted after it assigned the tag resolves to nothing in
     * SQL, and the aggregate falls back to the raw key. If the column is missing
     * entirely, an older query, a partial select, the label is the source itself,
     * never blank: an assignment that plainly has an owner must not read as having
     * none.
     */
    public function testAnUnresolvedLabelFallsBackToTheSourceRatherThanToNothing(): void
    {
        $withoutColumn = $this->row(['sources' => 'rule:4']);
        unset($withoutColumn['source_labels']);

        self::assertSame(['rule:4'], EffectiveTitleTag::fromRow($withoutColumn)->sourceLabels);
        self::assertSame(
            ['rule:4'],
            EffectiveTitleTag::fromRow($this->row([
                'sources' => 'rule:4',
                'source_labels' => 'rule:4',
            ]))->sourceLabels,
        );
    }

    /**
     * `source_origins` is the third list paired by position. A missing origin falls back to
     * the source kind, which is what the query answers for every owner but an integration.
     */
    public function testSourceOriginsPairWithSourcesAndFallBackToTheKind(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row([
            'sources' => 'integration:mapping:3|rule:7|integration:mapping:3|rule:9',
            'source_labels' => 'Plex: Best Action|Rule: Anime|Plex: Best Action|Rule: Kids',
            'source_origins' => 'plex|rule|plex',
        ]));

        self::assertSame(['plex', 'rule', 'rule'], $tag->sourceOrigins);
    }

    /** Only an automatic tag whose owners all share one origin belongs to a fold. */
    public function testTheAutomaticOriginIsTheOneOriginEveryOwnerShares(): void
    {
        $plex = ['sources' => 'integration:mapping:3|integration:mapping:4', 'source_origins' => 'plex|plex'];

        self::assertSame('plex', EffectiveTitleTag::fromRow($this->row($plex + ['has_manual_assignment' => 0]))->automaticOrigin());
        self::assertNull(EffectiveTitleTag::fromRow($this->row($plex + ['has_manual_assignment' => 1]))->automaticOrigin());
        self::assertNull(EffectiveTitleTag::fromRow($this->row([
            'sources' => 'integration:mapping:3|rule:7',
            'source_origins' => 'plex|rule',
            'has_manual_assignment' => 0,
        ]))->automaticOrigin());
        self::assertSame('rule', EffectiveTitleTag::fromRow($this->row([
            'sources' => 'rule:7',
            'has_manual_assignment' => 0,
        ]))->automaticOrigin());
    }

    public function testTheMediaTitleIdIsCastFromWhateverTheDriverReturns(): void
    {
        self::assertSame(42, EffectiveTitleTag::fromRow($this->row(['media_title_id' => 42]))->mediaTitleId);
        self::assertSame(42, EffectiveTitleTag::fromRow($this->row(['media_title_id' => '42']))->mediaTitleId);
        self::assertSame(0, EffectiveTitleTag::fromRow($this->row(['media_title_id' => null]))->mediaTitleId);
    }

    /**
     * The tag is built from the same flat row, so the `tags.*` columns and the aggregate
     * columns share one namespace. Worth pinning: a future aggregate aliased to a name
     * `tags` already uses would overwrite the tag's own field silently.
     */
    public function testTheTagIsBuiltFromTheSameRowAsTheAggregates(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row());

        self::assertSame(9, $tag->tag->id);
        self::assertSame('anime', $tag->tag->tagKey);
        self::assertSame('Anime', $tag->tag->label);
        self::assertSame('style-teal', $tag->tag->color);
    }


    // TitleTagUsage. The catalog counterpart


    /**
     * The four counts drive the catalog's "used by N titles" column and the provenance
     * breakdown. They are COUNT()s, so they arrive as numbers or numeric strings; a
     * missing column must read as 0 rather than throwing, because the catalog query and
     * the per-tag query select different subsets of them.
     */
    public function testUsageCountsAreCastAndDefaultToZero(): void
    {
        $usage = TitleTagUsage::fromRow($this->row([
            'effective_title_count'        => '12',
            'manual_assignment_count'      => 5,
            'rule_assignment_count'        => '7',
            'integration_assignment_count' => null,
        ]));

        self::assertSame(12, $usage->effectiveTitleCount);
        self::assertSame(5, $usage->manualAssignmentCount);
        self::assertSame(7, $usage->ruleAssignmentCount);
        self::assertSame(0, $usage->integrationAssignmentCount, 'A missing count is none, not an error.');
    }

    public function testUsageCarriesTheTagFromTheSameRow(): void
    {
        $usage = TitleTagUsage::fromRow($this->row());

        self::assertSame('anime', $usage->tag->tagKey);
        self::assertSame(9, $usage->tag->id);
    }

    /**
     * A row as the repository hands it over: `tags.*` plus the aggregate columns, flat.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'id'                    => 9,
            'tag_key'               => 'anime',
            'label'                 => 'Anime',
            'label_normalized'      => 'anime',
            'description'           => '',
            'color'                 => 'style-teal',
            'icon'                  => null,
            'is_archived'           => 0,
            'sort_order'            => 3,
            'created_at'            => '2026-01-01 00:00:00',
            'updated_at'            => '2026-01-01 00:00:00',
            'media_title_id'        => 101,
            'sources'               => 'manual:user',
            'source_labels'         => 'Manual',
            'has_manual_assignment' => 1,
        ], $overrides);
    }
}
