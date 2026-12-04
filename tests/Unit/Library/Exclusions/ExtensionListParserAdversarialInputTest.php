<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\ExtensionListParser;
use App\Library\Exclusions\ScanExclusionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the exclusion fields do with what a user actually types into them.
 *
 * These two methods read a free-text settings field, and their result is consumed
 * *typed*: {@see ScanExclusionPolicy::toSet()} calls `trim()` on every extension under
 * `strict_types`, and {@see \App\Library\Exclusions\GlobPattern::compile()} declares
 * a `string` parameter. The class documents that nothing here throws, "a scan must never
 * die on a settings value". So the tests that matter are the ones that push a value
 * through the parser and into the policy, not the ones that stop at the returned array.
 *
 * The trap this file exists for: both methods de-duplicate through an array key, and
 * PHP turns an all-digit key into an `int`. `123` typed into either field came back as
 * `int(123)` inside a declared `list<string>` and the policy build then died with an
 * uncaught `TypeError`, from a settings value, which is the one thing the class promises
 * cannot happen. Neither `.123` (a split-archive part) nor a bare `123` glob is exotic.
 */
final class ExtensionListParserAdversarialInputTest extends TestCase
{
    /** @param list<string> $values */
    private static function assertAllStrings(array $values): void
    {
        foreach ($values as $value) {
            self::assertIsString($value);
        }
    }

    // The numeric-key trap

    /** @return iterable<string, array{string, list<string>}> */
    public static function numericExtensionFields(): iterable
    {
        yield 'bare digits' => ['123', ['123']];
        yield 'dotted digits' => ['.123', ['123']];
        yield 'digits among words' => ['mkv, 123, mp4', ['mkv', '123', 'mp4']];
        yield 'zero' => ['0', ['0']];
        // A leading zero is not a canonical integer key, so this one never broke. It is
        // here so a future rewrite cannot "fix" the canonical case and lose this one.
        yield 'leading zero' => ['001', ['001']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('numericExtensionFields')]
    public function testANumericExtensionComesBackAsAString(string $raw, array $expected): void
    {
        $parsed = ExtensionListParser::parse($raw, []);

        self::assertSame($expected, $parsed);
        self::assertAllStrings($parsed);
    }

    public function testANumericExtensionFromAGroupComesBackAsAString(): void
    {
        $parsed = ExtensionListParser::parse('@archives', ['archives' => ['.123', 'ZIP']]);

        self::assertSame(['123', 'zip'], $parsed);
        self::assertAllStrings($parsed);
    }

    public function testANumericExtensionReachesThePolicyAndActuallyExcludes(): void
    {
        // The end-to-end shape: this used to be an uncaught TypeError out of trim().
        $policy = ScanExclusionPolicy::fromLists(
            ExtensionListParser::parse('123', []),
            [],
            [],
            [],
        );

        self::assertTrue($policy->isIgnored('/media/Movies/split.123'));
        self::assertFalse($policy->isIgnored('/media/Movies/movie.mkv'));
    }

    public function testANumericPatternComesBackAsAStringAndCompiles(): void
    {
        $patterns = ExtensionListParser::parsePatterns("123\n*.mkv");

        self::assertSame(['123', '*.mkv'], $patterns);
        self::assertAllStrings($patterns);

        // GlobPattern::compile() declares `string`; an int argument was a TypeError before
        // the policy could be built at all. A glob is anchored to the whole path, so the
        // digits-only pattern matches a path that is exactly those digits.
        $policy = ScanExclusionPolicy::fromLists([], $patterns, [], []);
        self::assertTrue($policy->isIgnored('123'));
        self::assertTrue($policy->isIgnored('/media/Movies/movie.mkv'));
    }

    public function testANumericNoEnrichExtensionSurvivesTheRoundTripToSql(): void
    {
        // noEnrichExtensions() re-casts on the way out, precisely because a numeric key
        // bound as an integer never equals the TEXT column. Both halves must agree.
        $policy = ScanExclusionPolicy::fromLists(
            [],
            [],
            ExtensionListParser::parse('123', []),
            [],
        );

        self::assertSame(['123'], $policy->noEnrichExtensions());
        self::assertTrue($policy->suppressesEnrichment('/media/Movies/split.123'));
    }

    // Empty and degenerate input

    /** @return iterable<string, array{string}> */
    public static function emptyish(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ["  \n\t "];
        yield 'separators only' => [',,;; ,'];
        yield 'dots only' => ['...'];
        yield 'a bare at sign' => ['@'];
        yield 'dotted at sign' => ['.@'];
    }

    #[DataProvider('emptyish')]
    public function testDegenerateInputYieldsAnEmptyListRatherThanAnEmptyExtension(string $raw): void
    {
        // An empty-string extension in the set would match every dot-file and every
        // extensionless name. The opposite of "the field is blank".
        $unknown = [];

        self::assertSame([], ExtensionListParser::parse($raw, [], $unknown));
    }

    public function testABareAtSignResolvesToNothingAndIsReportedRatherThanSwallowed(): void
    {
        // `@` names no group, so it excludes nothing, and it is reported as an unknown
        // group (with an empty name) rather than passing silently, which is what makes the
        // settings page refuse the save instead of storing a field that does nothing.
        $unknown = [];

        self::assertSame([], ExtensionListParser::parse('@', [], $unknown));
        self::assertSame([''], $unknown);
    }

    public function testAnUnknownGroupIsReportedRatherThanSilentlyExcludingNothing(): void
    {
        $unknown = [];

        $parsed = ExtensionListParser::parse('@nosuchgroup, mkv', ['image' => ['jpg']], $unknown);

        self::assertSame(['mkv'], $parsed);
        self::assertSame(['nosuchgroup'], $unknown);
    }

    public function testTheUnknownGroupsOutParameterIsResetPerCall(): void
    {
        $unknown = ['stale'];

        ExtensionListParser::parse('mkv', [], $unknown);

        self::assertSame([], $unknown);
    }

    // Wrong-typed group contents

    public function testAGroupWhoseEntriesAreBlankContributesNothing(): void
    {
        $parsed = ExtensionListParser::parse('@blanks', ['blanks' => ['', '   ', '.', 'mkv']]);

        self::assertSame(['mkv'], $parsed);
    }

    // Absurd sizes

    public function testFiftyThousandTokensDeduplicateToTheirDistinctExtensions(): void
    {
        $raw = str_repeat('mkv, mp4, 123, ', 50_000);

        $parsed = ExtensionListParser::parse($raw, []);

        self::assertSame(['mkv', 'mp4', '123'], $parsed);
        self::assertAllStrings($parsed);
    }

    public function testAHundredThousandCharacterSingleExtensionIsNotTruncated(): void
    {
        $extension = str_repeat('a', 100_000);

        self::assertSame([$extension], ExtensionListParser::parse($extension, []));
    }

    public function testTenThousandPatternLinesAllSurvive(): void
    {
        $lines = [];
        for ($i = 0; $i < 10_000; $i++) {
            $lines[] = '*/Extras' . $i . '/*';
        }

        $patterns = ExtensionListParser::parsePatterns(implode("\n", $lines));

        self::assertCount(10_000, $patterns);
        self::assertAllStrings($patterns);
    }

    // Invalid UTF-8 and hostile content

    public function testInvalidUtf8InTheFieldIsSplitBytewiseAndNeverThrows(): void
    {
        // strtolower() and the split are byte operations by design: an extension is
        // compared against a byte-for-byte column, not against a normalized string.
        $parsed = ExtensionListParser::parse("mk\xE9v, \xFF\xFE", []);

        self::assertSame(["mk\xE9v", "\xFF\xFE"], $parsed);
        self::assertAllStrings($parsed);
    }

    public function testHostileCharactersInThePatternFieldArriveInertAndAreDroppedIfUnusable(): void
    {
        // A pattern the compiler cannot use is DROPPED, not executed and not thrown on:
        // ScanExclusionPolicy::fromLists() documents that a scan must never die on one.
        $patterns = ExtensionListParser::parsePatterns(
            "*/Extras/*\n\$(id)\n`id`\n'); DROP TABLE media_files; --\n*.mkv",
        );

        self::assertContains('$(id)', $patterns);
        self::assertContains("'); DROP TABLE media_files; --", $patterns);
        self::assertAllStrings($patterns);

        $policy = ScanExclusionPolicy::fromLists([], $patterns, [], []);
        self::assertTrue($policy->isIgnored('/media/Movies/Extras/clip.mkv'));
        self::assertFalse($policy->isIgnored('/media/Movies/movie.mp4'));
    }

    public function testAPatternFieldKeepsCommasBecauseAPathMayContainOne(): void
    {
        // The deliberate asymmetry with the extension field: newlines only.
        $patterns = ExtensionListParser::parsePatterns('*/Crosby, Stills & Nash/*');

        self::assertSame(['*/Crosby, Stills & Nash/*'], $patterns);
    }
}
