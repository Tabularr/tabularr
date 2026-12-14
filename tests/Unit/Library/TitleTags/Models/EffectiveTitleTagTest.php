<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\Models\TitleTagUsage;
use App\Library\TitleTags\State\TitleTagSourceKind;
use PHPUnit\Framework\TestCase;

/**
 * Both models map one row onto a value object, and both are built from a row that carries
 * `tags.*` and the state's or the counts' columns at once, so the tag is constructed from the
 * very same array, not a nested one.
 *
 * {@see EffectiveTitleTag} carries the tag's last change: who made it, the name of the rule or
 * the connection that made it, the connection a person made it in, and when.
 */
final class EffectiveTitleTagTest extends TestCase
{
    public function testTheLastChangeIsReadFromTheRow(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row([
            'source_kind' => 'connection',
            'source_key' => '4',
            'source_name' => 'Plex',
            'source_type' => 'plex',
            'changed_at' => '2026-12-14 08:00:00',
        ]));

        self::assertSame(TitleTagSourceKind::Connection, $tag->sourceKind);
        self::assertSame('4', $tag->sourceKey);
        self::assertSame('Plex', $tag->sourceName);
        self::assertSame('plex', $tag->sourceType);
        self::assertSame('2026-12-14 08:00:00', $tag->changedAt);
    }

    /** A person's change made in a connection's own editor names that connection as the place. */
    public function testAPersonsChangeNamesTheConnectionItWasMadeIn(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row([
            'source_kind' => 'person',
            'via_name' => 'Sonarr',
            'via_type' => 'sonarr',
        ]));

        self::assertTrue($tag->givenByAPerson());
        self::assertSame('Sonarr', $tag->viaName);
        self::assertSame('sonarr', $tag->viaType);
        self::assertNull($tag->automaticOrigin(), 'A person\'s tag keeps a chip of its own.');
    }

    /** An unknown kind reads as Tabularr's own change, which no person, rule, or connection made. */
    public function testAnUnknownKindIsTabularrsOwnChange(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row(['source_kind' => 'manual']));

        self::assertSame(TitleTagSourceKind::Tabularr, $tag->sourceKind);
        self::assertFalse($tag->givenByAPerson());
        self::assertNull($tag->automaticOrigin());
    }

    public function testTheAutomaticOriginIsTheConnectionTypeOrTheRule(): void
    {
        self::assertSame('plex', EffectiveTitleTag::fromRow($this->row(['source_kind' => 'connection', 'source_type' => 'plex']))->automaticOrigin());
        self::assertNull(EffectiveTitleTag::fromRow($this->row(['source_kind' => 'connection', 'source_type' => '']))->automaticOrigin(), 'A connection deleted since keeps a chip of its own.');
        self::assertSame('rule', EffectiveTitleTag::fromRow($this->row(['source_kind' => 'rule', 'source_key' => '7']))->automaticOrigin());
        self::assertNull(EffectiveTitleTag::fromRow($this->row(['source_kind' => 'tabularr']))->automaticOrigin());
    }

    public function testTheMediaTitleIdIsCastFromWhateverTheDriverReturns(): void
    {
        self::assertSame(42, EffectiveTitleTag::fromRow($this->row(['media_title_id' => 42]))->mediaTitleId);
        self::assertSame(42, EffectiveTitleTag::fromRow($this->row(['media_title_id' => '42']))->mediaTitleId);
        self::assertSame(0, EffectiveTitleTag::fromRow($this->row(['media_title_id' => null]))->mediaTitleId);
    }

    /**
     * The tag is built from the same flat row, so the `tags.*` columns and the state's columns
     * share one namespace. A column aliased to a name `tags` already uses would overwrite the
     * tag's own field silently.
     */
    public function testTheTagIsBuiltFromTheSameRowAsTheState(): void
    {
        $tag = EffectiveTitleTag::fromRow($this->row());

        self::assertSame(9, $tag->tag->id);
        self::assertSame('anime', $tag->tag->tagKey);
        self::assertSame('Anime', $tag->tag->label);
        self::assertSame('style-teal', $tag->tag->color);
    }

    /**
     * The counts drive the catalog's "used by N titles" column and its breakdown by the last
     * change. They are COUNT()s, so they arrive as numbers or numeric strings, and a missing
     * column reads as 0 rather than throwing.
     */
    public function testUsageCountsAreCastAndDefaultToZero(): void
    {
        $usage = TitleTagUsage::fromRow($this->row([
            'effective_title_count' => '12',
            'person_title_count' => 5,
            'rule_title_count' => '7',
            'connection_title_count' => null,
        ]));

        self::assertSame(12, $usage->effectiveTitleCount);
        self::assertSame(5, $usage->personTitleCount);
        self::assertSame(7, $usage->ruleTitleCount);
        self::assertSame(0, $usage->connectionTitleCount, 'A missing count is none, not an error.');
    }

    public function testUsageCarriesTheTagFromTheSameRow(): void
    {
        $usage = TitleTagUsage::fromRow($this->row());

        self::assertSame('anime', $usage->tag->tagKey);
        self::assertSame(9, $usage->tag->id);
    }

    /**
     * A row as the repository hands it over: `tags.*` plus the state's columns, flat.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'id' => 9,
            'tag_key' => 'anime',
            'label' => 'Anime',
            'label_normalized' => 'anime',
            'description' => '',
            'color' => 'style-teal',
            'icon' => null,
            'is_archived' => 0,
            'sort_order' => 3,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
            'media_title_id' => 101,
            'source_kind' => 'person',
            'source_key' => '',
            'source_name' => '',
            'source_type' => '',
            'via_name' => '',
            'via_type' => '',
            'changed_at' => '2026-01-01 00:00:00',
        ], $overrides);
    }
}
