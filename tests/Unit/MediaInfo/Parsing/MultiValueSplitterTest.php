<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Parsing\MultiValueSplitter;
use PHPUnit\Framework\TestCase;

/**
 * Locks the tag join conventions (docs/METADATA_SOURCES.md "Music tags"): split on `;`, `NUL`,
 * `\\`, and on ` / `, `//`, ` \ `, ` | `, but never on a BARE `/`, `|` or `\`, and never on a
 * comma. The negative cases below are real library values (`AC/DC`, `M|A|R|R|S`,
 * `Qverktett:||`, `Surname, Forename`) that a laxer rule would shred.
 */
final class MultiValueSplitterTest extends TestCase
{
    /** A literal backslash, spelled once so the escaping in each case stays readable. */
    private const string BS = '\\';

    public function testSplitsSemicolonSeparatedPeople(): void
    {
        $value = 'John Bertsche (electric guitar);Marc Shulman (electric guitar);Jimmy Bralower (membranophone);Marion Raven (percussion);Peter Zizzo (keyboard)';
        self::assertCount(5, MultiValueSplitter::split($value));
    }

    public function testSplitsSpacedSlashSeparatedPeople(): void
    {
        self::assertSame(
            ['Jimmy Bralower', 'Marit Larsen', 'Marion Raven', 'Peter Zizzo', 'M2M'],
            MultiValueSplitter::split('Jimmy Bralower / Marit Larsen / Marion Raven / Peter Zizzo / M2M'),
        );
    }

    public function testSplitsSpacedSlashSeparatedIsrcs(): void
    {
        self::assertSame(
            ['USAT29901534', 'USAT29901663'],
            MultiValueSplitter::split('USAT29901534 / USAT29901663'),
        );
    }

    public function testBareSlashIsNeverSplit(): void
    {
        self::assertSame(['AC/DC'], MultiValueSplitter::split('AC/DC'));
    }

    public function testSortNamesWithCommasSurviveSpacedSlash(): void
    {
        self::assertSame(
            ['Bralower, Jimmy', 'Larsen, Marit'],
            MultiValueSplitter::split('Bralower, Jimmy / Larsen, Marit'),
        );
    }

    public function testSplitsDoubleSlash(): void
    {
        self::assertSame(['A', 'B', 'C'], MultiValueSplitter::split('A//B // C'));
    }

    public function testSplitsSpacedPipeSeparatedPeople(): void
    {
        self::assertSame(
            ['John Zorn', 'Bill Laswell'],
            MultiValueSplitter::split('John Zorn | Bill Laswell'),
        );
    }

    public function testSplitsSpacedPipeSeparatedGenres(): void
    {
        self::assertSame(
            ['Gothic', 'Doom', 'Folk Metal'],
            MultiValueSplitter::split('Gothic | Doom | Folk Metal'),
        );
    }

    /**
     * `M|A|R|R|S` is an artist, not a five-value list. The pipe's `AC/DC` case. Only a pipe
     * with whitespace on BOTH sides separates, which is how 537 of the 540 piped rows in the
     * reference library spell it.
     */
    public function testBarePipeIsNeverSplit(): void
    {
        self::assertSame(['M|A|R|R|S'], MultiValueSplitter::split('M|A|R|R|S'));
        self::assertSame(['Qverktett:||'], MultiValueSplitter::split('Qverktett:||'));
    }

    public function testSplitsSpacedBackslash(): void
    {
        self::assertSame(
            ['Joe Hisaishi', 'Arr. Toshio Mashima'],
            MultiValueSplitter::split('Joe Hisaishi ' . self::BS . ' Arr. Toshio Mashima'),
        );
    }

    /** Mp3tag's multi-value separator, which it writes with no surrounding spaces. */
    public function testSplitsMp3tagDoubleBackslash(): void
    {
        self::assertSame(
            ['Artist One', 'Artist Two'],
            MultiValueSplitter::split('Artist One' . self::BS . self::BS . 'Artist Two'),
        );
        self::assertSame(
            ['Artist One', 'Artist Two'],
            MultiValueSplitter::split('Artist One ' . self::BS . self::BS . ' Artist Two'),
        );
    }

    /**
     * A bare backslash is how a corrupted ISRC and any Windows path fragment spell themselves,
     * so it must not separate. The backslash's `AC/DC` case.
     */
    public function testBareBackslashIsNeverSplit(): void
    {
        self::assertSame(['AC' . self::BS . 'DC'], MultiValueSplitter::split('AC' . self::BS . 'DC'));
        self::assertSame(
            ['<c' . self::BS . '`40400026'],
            MultiValueSplitter::split('<c' . self::BS . '`40400026'),
        );
    }

    /**
     * ID3v2.4, APEv2 and WMA separate multiple values with a NUL. mediainfo normally re-joins
     * them with ` / `, but a NUL that survives is unambiguous. No text tag contains one.
     */
    public function testSplitsNulSeparatedValues(): void
    {
        self::assertSame(
            ['Artist One', 'Artist Two'],
            MultiValueSplitter::split("Artist One\x00Artist Two"),
        );
    }

    /**
     * A comma is NOT a separator: 148,000 `performer_sort` rows in the reference library are
     * `Surname, Forename`, which splitting on `,` would shred into twice as many people.
     */
    public function testCommaIsNeverSplit(): void
    {
        self::assertSame(['Bralower, Jimmy'], MultiValueSplitter::split('Bralower, Jimmy'));
        self::assertSame(['Rock, Pop, Jazz'], MultiValueSplitter::split('Rock, Pop, Jazz'));
    }

    public function testMixedSeparatorsInOneValue(): void
    {
        self::assertSame(
            ['Autechre', 'Booth', 'Brown'],
            MultiValueSplitter::split('Autechre; Booth | Brown'),
        );
    }

    public function testSplitWithCreditsPeelsAnnotationsAcrossPipes(): void
    {
        self::assertSame([
            ['name' => 'John Bertsche', 'credit_detail' => 'electric guitar'],
            ['name' => 'Marion Raven', 'credit_detail' => 'percussion'],
        ], MultiValueSplitter::splitWithCredits('John Bertsche (electric guitar) | Marion Raven (percussion)'));
    }

    public function testEmptyAndWhitespaceYieldNoParts(): void
    {
        self::assertSame([], MultiValueSplitter::split(''));
        self::assertSame([], MultiValueSplitter::split('   '));
    }

    public function testSplitWithCreditsPeelsAnnotations(): void
    {
        $credits = MultiValueSplitter::splitWithCredits(
            'John Bertsche (electric guitar);Marion Raven (percussion);Peter Zizzo',
        );

        self::assertSame([
            ['name' => 'John Bertsche', 'credit_detail' => 'electric guitar'],
            ['name' => 'Marion Raven', 'credit_detail' => 'percussion'],
            ['name' => 'Peter Zizzo', 'credit_detail' => null],
        ], $credits);
    }

    public function testSplitWithCreditsKeepsBareSlashName(): void
    {
        self::assertSame(
            [['name' => 'AC/DC', 'credit_detail' => null]],
            MultiValueSplitter::splitWithCredits('AC/DC'),
        );
    }
}
