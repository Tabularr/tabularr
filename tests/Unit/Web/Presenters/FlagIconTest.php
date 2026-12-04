<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FlagIcon;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see FlagIcon}. The single source of truth that turns a `utf:` icon spec into a
 * Twemoji flag <img>, or declines (null) when the glyph is not a country flag.
 *
 * The behaviors pinned: the `utf:` prefix gate, the Regional Indicator Symbol range that
 * decides "is this a flag" (both boundaries), the codepoint→hex→`-`-joined src, the optional
 * title attribute (present-and-non-empty only), and HTML escaping of the title.
 */
final class FlagIconTest extends TestCase
{
    public function testANonUtfSpecIsNotAFlag(): void
    {
        // The gate is str_starts_with($spec, 'utf:'); anything else is declined.
        self::assertNull(FlagIcon::renderFlagImg('emoji:🇺🇸'));
        self::assertNull(FlagIcon::renderFlagImg('🇺🇸'));
    }

    public function testAUtfSpecThatIsNotAFlagGlyphIsDeclined(): void
    {
        // A well-formed utf: spec whose glyph has no Regional Indicator Symbols → null,
        // so the caller can fall back to a plain <span>.
        self::assertNull(FlagIcon::renderFlagImg('utf:★'));
        self::assertNull(FlagIcon::renderFlagImg('utf:'));
    }

    public function testOnlyOneUnmixedRegionalIndicatorPairIsAFlag(): void
    {
        foreach (['🇦', '🇺🇸🇦', '🇺🇸🇬🇧', 'x🇺🇸', '🇺x🇸', '🇺🇸★'] as $glyph) {
            self::assertNull(FlagIcon::renderFlagImg('utf:' . $glyph), $glyph);
            self::assertSame([], FlagIcon::glyphToCodepoints($glyph), $glyph);
        }
    }

    public function testRendersATwemojiImgForACountryFlag(): void
    {
        // 🇺🇸 = RIS U+1F1FA U+1F1F8 → twemoji src "1f1fa-1f1f8.svg".
        $html = FlagIcon::renderFlagImg('utf:🇺🇸');

        self::assertNotNull($html);
        self::assertStringContainsString(
            'src="/assets/flags/1f1fa-1f1f8.svg"',
            $html,
        );
        self::assertStringContainsString('class="utf-flag-img"', $html);
        // The flags are local files, so a flag loads with its row rather than as it scrolls in.
        self::assertStringNotContainsString('loading=', $html);
        // No title given → no title attribute at all.
        self::assertStringNotContainsString('title=', $html);
    }

    public function testTheTwoCodepointsAreHyphenJoinedInOrder(): void
    {
        // 🇬🇧 = U+1F1EC U+1F1E7; order matters and the join is '-'.
        $html = FlagIcon::renderFlagImg('utf:🇬🇧');

        self::assertNotNull($html);
        self::assertStringContainsString('/1f1ec-1f1e7.svg', $html);
    }

    public function testANonEmptyTitleIsRenderedAndEscaped(): void
    {
        $html = FlagIcon::renderFlagImg('utf:🇺🇸', 'Ben & "Jerry"');

        self::assertNotNull($html);
        self::assertStringContainsString('data-tooltip="Ben &amp; &quot;Jerry&quot;"', $html);
    }

    public function testAnEmptyTitleAddsNoTitleAttribute(): void
    {
        // The guard is $title !== null && $title !== ''. An empty string must not emit
        // a bare title="".
        $html = FlagIcon::renderFlagImg('utf:🇺🇸', '');

        self::assertNotNull($html);
        self::assertStringNotContainsString('title=', $html);
    }

    public function testGlyphToCodepointsLowercaseHexOfTheRisPair(): void
    {
        self::assertSame(['1f1fa', '1f1f8'], FlagIcon::glyphToCodepoints('🇺🇸'));
    }

    public function testGlyphToCodepointsIgnoresNonRisCharacters(): void
    {
        // Below U+1F1E6 and above U+1F1FF are excluded; only the RIS survive.
        self::assertSame([], FlagIcon::glyphToCodepoints('AZ★'));
        self::assertSame([], FlagIcon::glyphToCodepoints(''));
    }

    public function testGlyphToCodepointsHonorsBothRangeBoundaries(): void
    {
        // U+1F1E6 (lower bound, 'A') and U+1F1FF (upper bound, 'Z') are both inside.
        $lower = mb_chr(0x1F1E6, 'UTF-8');
        $upper = mb_chr(0x1F1FF, 'UTF-8');

        self::assertSame(['1f1e6', '1f1ff'], FlagIcon::glyphToCodepoints($lower . $upper));

        // One step outside each boundary is excluded.
        $belowLower = mb_chr(0x1F1E5, 'UTF-8');
        $aboveUpper = mb_chr(0x1F200, 'UTF-8');

        self::assertSame([], FlagIcon::glyphToCodepoints($belowLower . $aboveUpper));
    }

    /**
     * A flag drawn beside the language it stands for is read once, from the written words, so
     * the image itself has an empty text and no title.
     */
    public function testAFlagBesideItsWrittenLanguageHasAnEmptyTextAndNoTitle(): void
    {
        self::assertSame(
            '<img src="/assets/flags/1f1fa-1f1f8.svg" alt="" class="utf-flag-img">',
            FlagIcon::renderFlagImg('utf:🇺🇸', 'English', nameBeside: true),
        );
    }

    /** A flag drawn alone keeps its emoji as its text, which a copy of a Media Table row carries, and names the language in its title. */
    public function testAFlagDrawnAloneKeepsItsEmojiAndNamesTheLanguageInItsTitle(): void
    {
        self::assertSame(
            '<img src="/assets/flags/1f1fa-1f1f8.svg" alt="🇺🇸" class="utf-flag-img" data-tooltip="English">',
            FlagIcon::renderFlagImg('utf:🇺🇸', 'English'),
        );
    }

    /**
     * The whole tag, including the alt text, which is the glyph and not the `utf:` spec
     * it arrived in. Asserted only by substrings, the `utf:` prefix could survive into the
     * alt attribute of every flag on the page, where a screen reader would read it out.
     */
    public function testTheRenderedTagCarriesTheGlyphAloneAsItsAltText(): void
    {
        self::assertSame(
            '<img src="/assets/flags/1f1fa-1f1f8.svg"'
            . ' alt="🇺🇸" class="utf-flag-img">',
            FlagIcon::renderFlagImg('utf:🇺🇸'),
        );
    }
}
