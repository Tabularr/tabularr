<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The clamps and the derived warn band, asserted on the value object itself.
 *
 * `SubtitleAdDetectorTest` exercises these through the detector, which is the right place
 * to check what they DO, but it cannot see the clamp's floor or the warn band's offset
 * except at the values it happens to drive, and both are one arithmetic step wide.
 */
final class SubtitleCleaningOptionsTest extends TestCase
{
    public function testTheDefaultsAreTheDeclaredConstants(): void
    {
        $options = new SubtitleCleaningOptions();

        self::assertSame(SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD, $options->purgeThreshold);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_AD_BLOCK_GAP_SECONDS, $options->adBlockGapSeconds);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_OPENING_GRACE_SECONDS, $options->openingGraceSeconds);
    }

    /**
     * The purge floor is 1, and it is a floor rather than a minimum-of-2: a threshold of 1
     * is legitimate (delete on any single warning hit) and must survive the clamp, while 0
     * and below become 1. At 0 every line scores high enough to delete, which is the whole
     * reason the clamp is there.
     */
    #[DataProvider('purgeThresholdProvider')]
    public function testThePurgeThresholdIsClampedAtOne(int $given, int $expected): void
    {
        self::assertSame($expected, (new SubtitleCleaningOptions(purgeThreshold: $given))->purgeThreshold);
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function purgeThresholdProvider(): array
    {
        return [
            'a large negative' => [-10, 1],
            'minus one'        => [-1, 1],
            'zero clamps up'   => [0, 1],
            'one survives'     => [1, 1],
            'two survives'     => [2, 2],
            'three survives'   => [3, 3],
            'ten survives'     => [10, 10],
        ];
    }

    /** Both second counts floor at zero, and zero itself is a legitimate setting. */
    #[DataProvider('secondsProvider')]
    public function testTheSecondCountsAreClampedAtZero(float $given, float $expected): void
    {
        $options = new SubtitleCleaningOptions(adBlockGapSeconds: $given, openingGraceSeconds: $given);

        self::assertSame($expected, $options->adBlockGapSeconds);
        self::assertSame($expected, $options->openingGraceSeconds);
    }

    /** @return array<string, array{0: float, 1: float}> */
    public static function secondsProvider(): array
    {
        return [
            'negative clamps up' => [-5.0, 0.0],
            'zero survives'      => [0.0, 0.0],
            'a fraction'         => [0.25, 0.25],
            'the default'        => [1.0, 1.0],
        ];
    }

    /**
     * The warn band is "one point short of deletion". Derived, so it moves with the
     * threshold instead of drifting from the literal `2` it replaced.
     */
    #[DataProvider('warnThresholdProvider')]
    public function testTheWarnBandIsOneShortOfThePurgeThreshold(int $purgeThreshold, int $expected): void
    {
        self::assertSame($expected, (new SubtitleCleaningOptions(purgeThreshold: $purgeThreshold))->warnThreshold());
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function warnThresholdProvider(): array
    {
        return [
            'clamped to one' => [0, 0],
            'one'            => [1, 0],
            'two'            => [2, 1],
            'the default'    => [3, 2],
            'five'           => [5, 4],
        ];
    }

    /**
     * The language gate defaults on, because the regex profile is English and
     * `SubtitleCleanerLanguageCorpusTest` measures what it does to ordinary dialogue in
     * other languages. It is an option so a user who curates the profile for their own
     * library can turn it off.
     */
    public function testTheLanguageGateDefaultsOnAndCanBeTurnedOff(): void
    {
        self::assertSame(['en', 'enm', 'und'], (new SubtitleCleaningOptions())->languages);
        self::assertSame([], (new SubtitleCleaningOptions(languages: []))->languages);
    }

    /** Run values arrive as a form or a preset sends them, so strings are read as numbers. */
    public function testFromValuesReadsEachKeyAndClampsIt(): void
    {
        $options = SubtitleCleaningOptions::fromValues([
            'purge_threshold' => '2',
            'ad_block_gap_seconds' => 0.5,
            'opening_grace_seconds' => '-4',
            'cleaning_languages' => '',
        ]);

        self::assertSame(2, $options->purgeThreshold);
        self::assertSame(0.5, $options->adBlockGapSeconds);
        self::assertSame(0.0, $options->openingGraceSeconds);
        self::assertSame([], $options->languages);
    }

    public function testFromValuesKeepsTheDefaultsForMissingKeys(): void
    {
        self::assertEquals(new SubtitleCleaningOptions(), SubtitleCleaningOptions::fromValues([]));
    }

    /** Clean Embedded Subtitles declares no threshold, gap or grace, so they stay at their defaults. */
    public function testFromValuesWithoutThresholdsReadsTheGateAndTheCorrections(): void
    {
        $options = SubtitleCleaningOptions::fromValues(
            ['purge_threshold' => 1, 'ad_block_gap_seconds' => 5, 'cleaning_languages' => [], 'remove_escape_codes' => false],
            false,
        );

        self::assertEquals(new SubtitleCleaningOptions(languages: [], corrections: [
            CueTextCorrection::MusicNotes,
            CueTextCorrection::BrokenCharacters,
            CueTextCorrection::StrayCueNumbers,
            CueTextCorrection::MalformedTimingLines,
        ]), $options);
    }

    public function testEveryCorrectionRunsByDefault(): void
    {
        self::assertSame(CueTextCorrection::cases(), (new SubtitleCleaningOptions())->corrections);
        self::assertSame(CueTextCorrection::cases(), SubtitleCleaningOptions::fromValues([])->corrections);
        self::assertSame(
            array_fill_keys(array_map(static fn(CueTextCorrection $case): string => $case->value, CueTextCorrection::cases()), true),
            SubtitleCleaningOptions::CORRECTION_DEFAULTS,
        );
    }

    /** Each correction is its own option, read from the value a checkbox posts. */
    public function testFromValuesReadsEachCorrection(): void
    {
        foreach (CueTextCorrection::cases() as $off) {
            $options = SubtitleCleaningOptions::fromValues([$off->value => '0']);

            self::assertNotContains($off, $options->corrections, $off->value);
            self::assertCount(count(CueTextCorrection::cases()) - 1, $options->corrections, $off->value);
        }
    }

    /** The corrections keep the enum's order whatever order they are given in. */
    public function testTheCorrectionsKeepTheirOrder(): void
    {
        $options = new SubtitleCleaningOptions(corrections: [CueTextCorrection::StrayCueNumbers, CueTextCorrection::MusicNotes]);

        self::assertSame([CueTextCorrection::MusicNotes, CueTextCorrection::StrayCueNumbers], $options->corrections);
    }

    public function testDroppingTheLanguageGateKeepsEverythingElse(): void
    {
        $options = new SubtitleCleaningOptions(2, 0.5, 1.5, ['fr'], [CueTextCorrection::EscapeCodes], [], false, ['Keep me'], ['Drop me']);

        self::assertEquals(
            new SubtitleCleaningOptions(2, 0.5, 1.5, [], [CueTextCorrection::EscapeCodes], [], false, ['Keep me'], ['Drop me']),
            $options->withoutLanguageGate(),
        );
    }

    public function testAdvertisementsAreOnByDefaultAndReadFromTheirKey(): void
    {
        self::assertTrue((new SubtitleCleaningOptions())->removeAdvertisements);
        self::assertTrue(SubtitleCleaningOptions::fromValues([])->removeAdvertisements);
        self::assertFalse(SubtitleCleaningOptions::fromValues([SubtitleCleaningOptions::ADVERTISEMENTS => false])->removeAdvertisements);
        self::assertFalse(SubtitleCleaningOptions::fromValues([SubtitleCleaningOptions::ADVERTISEMENTS => '0'])->removeAdvertisements);
    }

    /**
     * Each string is one whole value, so a comma stays inside it. A blank string and a repeat
     * that differs only in case are dropped, and one text is read as one string.
     */
    public function testTheStringsAreReadAsWholeValues(): void
    {
        $options = SubtitleCleaningOptions::fromValues([
            SubtitleCleaningOptions::STRINGS_TO_KEEP => [' Synced, corrected by Ann ', '', 'synced, CORRECTED by ann', 7],
            SubtitleCleaningOptions::STRINGS_TO_REMOVE => 'Thanks for watching, friends',
        ]);

        self::assertSame(['Synced, corrected by Ann'], $options->stringsToKeep);
        self::assertSame(['Thanks for watching, friends'], $options->stringsToRemove);
        self::assertSame([], SubtitleCleaningOptions::fromValues([])->stringsToKeep);
    }

    /** A string is found anywhere in a cue, in any case, and a string to keep wins over one to remove. */
    public function testAStringMatchesPartOfACueInAnyCase(): void
    {
        $options = new SubtitleCleaningOptions(stringsToKeep: ['corrected by ann'], stringsToRemove: ['synced']);

        self::assertTrue($options->keeps('Synced and CORRECTED BY ANN at home'));
        self::assertTrue($options->removes('Resynced by Bob'));
        self::assertFalse($options->removes('A normal line.'));
        self::assertFalse($options->keeps('A normal line.'));
    }

    /** The text a string is matched against reads the cue as a viewer does. */
    public function testTheTextForStringsReadsTheCueAsAViewerDoes(): void
    {
        self::assertSame('Thanks for watching, friends', SubtitleCleaningOptions::textForStrings("Thanks for \r\n  watching, friends\n", 'srt'));
        self::assertSame('Thanks for watching, friends', SubtitleCleaningOptions::textForStrings('{\\i1}Thanks for{\\i0}\\Nwatching,\\hfriends', 'ass'));
        self::assertSame('{note} kept', SubtitleCleaningOptions::textForStrings('{note} kept', 'srt'), 'Braces are text in an SRT cue.');
    }

    /** @param list<string> $expected */
    #[DataProvider('languageValues')]
    public function testLanguageValuesAreNormalizedWithoutReplacingAnExplicitBlank(mixed $value, array $expected): void
    {
        self::assertSame($expected, SubtitleCleaningOptions::fromValues(['cleaning_languages' => $value])->languages);
    }

    /** @return iterable<string, array{mixed, list<string>}> */
    public static function languageValues(): iterable
    {
        yield 'blank text' => ['', []];
        yield 'whitespace' => ['  , , ', []];
        yield 'empty list' => [[], []];
        yield 'csv' => [' ES, spa, UND, es ', ['es', 'spa', 'und']];
        yield 'list' => [[' FR ', 'fra', 'FR'], ['fr', 'fra']];
        yield 'invalid scalar keeps defaults' => [false, ['en', 'enm', 'und']];
    }
}
