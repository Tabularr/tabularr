<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupDefaults;
use PHPUnit\Framework\TestCase;

final class ExtensionListParserTest extends TestCase
{
    /** @var array<string, list<string>> */
    private array $groups = [
        'image' => ['jpg', 'png'],
        'text'  => ['nfo', 'txt'],
    ];

    public function testAcceptsCommasNewlinesAndSpacesAsSeparators(): void
    {
        $parsed = ExtensionListParser::parse("mkv, avi\nmp4 wmv", $this->groups);

        self::assertSame(['mkv', 'avi', 'mp4', 'wmv'], $parsed);
    }

    public function testALeadingDotIsOptional(): void
    {
        self::assertSame(['nfo'], ExtensionListParser::parse('.nfo', $this->groups));
        self::assertSame(['nfo'], ExtensionListParser::parse('nfo', $this->groups));
    }

    public function testCaseIsFoldedAndDuplicatesCollapse(): void
    {
        self::assertSame(['mkv'], ExtensionListParser::parse('MKV, mkv, .Mkv', $this->groups));
    }

    public function testAGroupReferenceExpandsToItsExtensions(): void
    {
        // This is the whole reason extension groups now have a consumer.
        $parsed = ExtensionListParser::parse('@image, nfo', $this->groups);

        self::assertSame(['jpg', 'png', 'nfo'], $parsed);
    }

    public function testGroupsAndLiteralsDeduplicateAgainstEachOther(): void
    {
        $parsed = ExtensionListParser::parse('jpg, @image', $this->groups);

        self::assertSame(['jpg', 'png'], $parsed);
    }

    public function testAnUnknownGroupIsReportedRatherThanSilentlyMatchingNothing(): void
    {
        // Silently resolving to nothing is the bad outcome: the user believes a whole
        // category is excluded and the scan quietly disagrees.
        $unknown = [];
        $parsed = ExtensionListParser::parse('@vidoe, mkv', $this->groups, $unknown);

        self::assertSame(['mkv'], $parsed);
        self::assertSame(['vidoe'], $unknown);
    }

    public function testTheOutParameterIsResetPerCall(): void
    {
        $unknown = ['stale'];
        ExtensionListParser::parse('mkv', $this->groups, $unknown);

        self::assertSame([], $unknown);
    }

    public function testEmptyInputIsEmptyOutput(): void
    {
        self::assertSame([], ExtensionListParser::parse('', $this->groups));
        self::assertSame([], ExtensionListParser::parse("  \n , ", $this->groups));
    }

    public function testTheBuiltInGroupNamesActuallyResolve(): void
    {
        // Guards the pairing rather than the parser: the placeholder text on Settings  to
        // Libraries offers `@text` and `@image` by name, so a rename in the defaults must
        // fail here rather than turn the documented example into an unknown group.
        $merged = ExtensionGroupDefaults::merge([]);
        $unknown = [];

        $parsed = ExtensionListParser::parse('@text, @image, @video, @audio, @subtitle', $merged, $unknown);

        self::assertSame([], $unknown);
        self::assertContains('nfo', $parsed);
        self::assertContains('jpg', $parsed);
        self::assertContains('mkv', $parsed);
    }

    // Patterns

    public function testPatternsSplitOnNewlinesOnly(): void
    {
        // Not on commas: a comma is legal in a filename, and a path rule is far more
        // likely to contain one than to want it as a separator.
        $parsed = ExtensionListParser::parsePatterns("*/Extras/*\n*/Movies, The/*\n");

        self::assertSame(['*/Extras/*', '*/Movies, The/*'], $parsed);
    }

    public function testBlankLinesAndSurroundingWhitespaceAreDropped(): void
    {
        $parsed = ExtensionListParser::parsePatterns("\n  */Extras/*  \n\n\n*/Featurettes/*\n");

        self::assertSame(['*/Extras/*', '*/Featurettes/*'], $parsed);
    }

    public function testDuplicatePatternsCollapse(): void
    {
        self::assertSame(['*/Extras/*'], ExtensionListParser::parsePatterns("*/Extras/*\n*/Extras/*"));
    }

    public function testAnEmptyFieldYieldsNoPatterns(): void
    {
        self::assertSame([], ExtensionListParser::parsePatterns(''));
        self::assertSame([], ExtensionListParser::parsePatterns("\n\n  \n"));
    }

    public function testCarriageReturnsFromAWindowsBrowserDoNotSurviveIntoAPattern(): void
    {
        // A textarea posted from Windows sends CRLF; a trailing \r inside a glob would
        // make it match nothing at all, with no error anywhere.
        $parsed = ExtensionListParser::parsePatterns("*/Extras/*\r\n*/Featurettes/*\r\n");

        self::assertSame(['*/Extras/*', '*/Featurettes/*'], $parsed);
    }
}
