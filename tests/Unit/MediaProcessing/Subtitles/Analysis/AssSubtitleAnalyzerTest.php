<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class AssSubtitleAnalyzerTest extends TestCase
{
    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;
    private AssSubtitleAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        // The real StringUtils, not a double. It is the one subtitle-time parser.
        // A malformed time must read as 0.0 rather than raise. A stub would hide that.
        $this->analyzer = new AssSubtitleAnalyzer($this->logger, new StringUtils($this->logger));
    }

    // canConvertAss

    public function testCanConvertAssReturnsTrueForSimpleAss(): void
    {
        $ass = $this->buildMinimalAss(['Hello world']);

        /** @phpstan-ignore argument.type */
        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testCanConvertAssReturnsFalseForEmptyArray(): void
    {
        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss([]);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testCanConvertAssReturnsFalseForMissingEvents(): void
    {
        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss(['Script Info' => []]);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testCanConvertAssReturnsFalseForNonStandardTags(): void
    {
        // {\move(...)} is non-standard
        $ass = $this->buildMinimalAss(['{\\move(0,0,100,100)}Moving text']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testCanConvertAssReturnsFalseForPositioningAndOverlap(): void
    {
        // Both {\an8} + overlapping times. Reject
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => '{\\an8}First', 'Start' => '0:00:01.00', 'End' => '0:00:05.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testCanConvertAssAcceptsPositioningWithoutOverlap(): void
    {
        // {\an8} only, no overlap. Should pass (only checked when both conditions true)
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => '{\\an8}First', 'Start' => '0:00:01.00', 'End' => '0:00:03.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:05.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        // Positioning alone doesn't block. Only POS+overlap blocks.
        // But non-defaults may also apply; standard dialogue shouldn't have non-defaults.
        $this->assertTrue($result->getValue());
    }

    public function testCanConvertAssReturnsFalseForNonDefaultStyle(): void
    {
        $ass = $this->buildMinimalAssWithCustomStyle([
            'Fontname' => 'Times New Roman', // non-default
        ], ['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    // styling

    public function testStylingNamesTheFirstFindingInTheOrderCanConvertAssChecks(): void
    {
        $cases = [
            [AssStyling::Plain, $this->buildMinimalAss(['Hello world'])],
            [AssStyling::NoEvents, ['Script Info' => []]],
            [AssStyling::NoEvents, ['Script Info' => [], 'Events' => []]],
            [AssStyling::NoEvents, ['Script Info' => [], 'Events' => ['Comment' => [['Text' => 'a note']]]]],
            [AssStyling::NonStandardTags, $this->buildMinimalAss(['{\\move(0,0,100,100)}Moving text'])],
            [AssStyling::PositionedOverlap, $this->buildMinimalAssWithLines([
                ['Text' => '{\\an8}First', 'Start' => '0:00:01.00', 'End' => '0:00:05.00'],
                ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
            ])],
            [AssStyling::NonDefaultStyles, $this->buildMinimalAssWithCustomStyle(['Fontname' => 'Times New Roman'], ['Hello'])],
        ];

        foreach ($cases as [$expected, $ass]) {
            /** @phpstan-ignore argument.type */
            $styling = $this->analyzer->styling($ass);
            /** @phpstan-ignore argument.type */
            $convertible = $this->analyzer->canConvertAss($ass);

            self::assertTrue($styling->isSuccess());
            self::assertSame($expected, $styling->getValue());
            self::assertTrue($convertible->isSuccess());
            self::assertSame($expected === AssStyling::Plain, $convertible->getValue(), $expected->value);
        }
    }

    public function testStylingLogsNoWarningWhereCanConvertAssDoes(): void
    {
        $logger = new SpyLogger();
        $analyzer = new AssSubtitleAnalyzer($logger, new StringUtils($logger));
        $ass = $this->buildMinimalAss(['{\\move(0,0,100,100)}Moving text']);

        /** @phpstan-ignore argument.type */
        self::assertSame(AssStyling::NonStandardTags, $analyzer->styling($ass)->getValue());
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));

        /** @phpstan-ignore argument.type */
        self::assertFalse($analyzer->canConvertAss($ass)->getValue());
        self::assertSame(['Skipping. Subtitle has non-standard ASS tags.'], $logger->messagesAt(LogLevel::Warning));
    }

    // hasNonDefaults

    public function testHasNonDefaultsReturnsFalseForDefaultAss(): void
    {
        $ass = $this->buildMinimalAss(['Hello world']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasNonDefaultsReturnsFailureForEmptyArray(): void
    {
        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults([]);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testHasNonDefaultsDetectsNonDefaultHeader(): void
    {
        $ass = $this->buildMinimalAss(['Hello']);
        $ass['Extra Section'] = [];

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasNonDefaultsDetectsNonDefaultFontName(): void
    {
        $ass = $this->buildMinimalAssWithCustomStyle([
            'Fontname' => 'Courier New',
        ], ['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasNonDefaultsDetectsNonDefaultBold(): void
    {
        $ass = $this->buildMinimalAssWithCustomStyle([
            'Bold' => 1,
        ], ['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasNonDefaultsDetectsLayer(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Hello', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', 'Layer' => '1'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasNonDefaultsDetectsEffect(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Hello', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', 'Effect' => 'karaoke'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasNonDefaultsDetectsNonDefaultStyleName(): void
    {
        $ass = $this->buildMinimalAss(['Hello']);
        // Add a non-default style name
        /** @phpstan-ignore offsetAccess.nonOffsetAccessible, offsetAccess.nonOffsetAccessible */
        $ass['V4+ Styles']['CustomStyle'] = $ass['V4+ Styles']['Default'];

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    // hasOverlappingTimes

    public function testHasOverlappingTimesReturnsFalseForSingleLine(): void
    {
        $ass = $this->buildMinimalAss(['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasOverlappingTimesReturnsFalseForNonOverlapping(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:03.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.50', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasOverlappingTimesReturnsFalseForAdjacent(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:03.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasOverlappingTimesReturnsTrueForOverlap(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:05.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testHasOverlappingTimesSortsBeforeChecking(): void
    {
        // Delivered out of order; should be sorted before overlap check
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:04.00'],
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:05.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    // hasAssPositioningTags

    public function testHasAssPositioningTagsReturnsFalseWhenAbsent(): void
    {
        $ass = $this->buildMinimalAss(['Hello world']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasAssPositioningTags($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasAssPositioningTagsReturnsTrueWhenPresent(): void
    {
        $ass = $this->buildMinimalAss(['{\\an8}Top text']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasAssPositioningTags($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    // hasNonStandardAssTags

    public function testHasNonStandardAssTagsReturnsFalseForStandardTags(): void
    {
        // {\an8}, {\i1}, {\b1} are all standard
        $ass = $this->buildMinimalAss(['{\\an8}{\\i1}{\\b1}Standard tags']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonStandardAssTags($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testHasNonStandardAssTagsReturnsTrueForNonStandardTags(): void
    {
        // {\move(...)} is non-standard
        $ass = $this->buildMinimalAss(['{\\move(0,0,100,100)}Moving']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonStandardAssTags($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    // Helpers

    /**
     * Build a minimal valid ASS array with default style and dialogue.
     *
     * @param string[] $texts
     * @return array<string, mixed>
     */
    private function buildMinimalAss(array $texts): array
    {
        $lines = [];
        foreach ($texts as $i => $text) {
            $startSec = $i * 5 + 1;
            $endSec = $startSec + 3;
            $lines[] = [
                'Text'  => $text,
                'Start' => sprintf('0:00:%02d.00', $startSec),
                'End'   => sprintf('0:00:%02d.00', $endSec),
            ];
        }
        return $this->buildMinimalAssWithLines($lines);
    }

    /**
     * Build ASS array with full control over dialogue lines.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function buildMinimalAssWithLines(array $lines): array
    {
        return [
            'Script Info' => [],
            'V4+ Styles'  => [
                'Default' => [
                    'Fontname'        => 'Arial',
                    'PrimaryColour'   => '&H00FFFFFF',
                    'SecondaryColour' => '&H00FFFFFF',
                    'OutlineColour'   => '&H000F0F0F',
                    'BackColour'      => '&H000F0F0F',
                    'Bold'            => 0,
                    'Italic'          => 0,
                    'Underline'       => 0,
                    'StrikeOut'       => 0,
                    'BorderStyle'     => 1,
                ],
            ],
            'Events'      => [
                'Dialogue' => $lines,
            ],
        ];
    }

    /**
     * Build ASS array with custom Default style overrides.
     *
     * @param array<string, mixed> $styleOverrides
     * @param string[] $texts
     * @return array<string, mixed>
     */
    private function buildMinimalAssWithCustomStyle(array $styleOverrides, array $texts): array
    {
        $ass = $this->buildMinimalAss($texts);
        foreach ($styleOverrides as $key => $value) {
            /** @phpstan-ignore offsetAccess.nonOffsetAccessible, offsetAccess.nonOffsetAccessible */
            $ass['V4+ Styles']['Default'][$key] = $value;
        }
        return $ass;
    }

    // hasOverlappingTimes: the units, the sort, and the malformed time

    /**
     * The hour is an hour. Every fixture above lives inside one minute, so the whole
     * `HH:MM:SS.cc` conversion was pinned by nothing: the hand-rolled parser this class
     * used to carry could divide by its hour weight instead of multiplying and still
     * answer every one of them correctly.
     *
     * Here the second cue sits an hour later and the two do not overlap, but they DO
     * overlap if the hour is dropped or scaled down, which is what makes the assertion
     * about the unit rather than about the comparison.
     */
    public function testAnHourApartIsNotAnOverlap(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Later', 'Start' => '1:00:10.00', 'End' => '1:00:20.00'],
            ['Text' => 'Earlier', 'Start' => '0:00:15.00', 'End' => '0:00:25.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /** The same claim one unit down: minutes are minutes, not seconds. */
    public function testAMinuteApartIsNotAnOverlap(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Later', 'Start' => '0:02:10.00', 'End' => '0:02:20.00'],
            ['Text' => 'Earlier', 'Start' => '0:00:15.00', 'End' => '0:00:25.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * The fractional part counts. These two are a hundredth of a second apart the wrong
     * way, which is an overlap and is invisible to anything that reads whole seconds only.
     */
    public function testAHundredthOfASecondOfOverlapIsAnOverlap(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:03.01'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    /**
     * The sort has to change the ANSWER, not merely the order.
     *
     * `testHasOverlappingTimesSortsBeforeChecking` above delivers two cues that overlap
     * either way round, so removing the `usort()` call entirely leaves it green. The
     * mutant escaped. These two overlap only when read in delivery order.
     */
    public function testOutOfOrderCuesThatDoNotOverlapOnceSorted(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Later', 'Start' => '0:00:03.00', 'End' => '0:00:04.00'],
            ['Text' => 'Earlier', 'Start' => '0:00:01.00', 'End' => '0:00:02.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * A malformed time is not a time.
     *
     * `canConvertAss()` runs over an array the app parsed out of a file it did not write,
     * and an ASS event whose `Start` is empty or carries no fractional part is what a
     * mangled `Format:` line produces. The parser this class used to hold destructured
     * `explode()` blind and raised "Undefined array key" on both; `StringUtils`, the one
     * subtitle-time parser, reads them as zero and the analysis completes.
     */
    public function testMalformedTimesAreReadAsZeroRatherThanRaising(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Blank times', 'Start' => '', 'End' => ''],
            ['Text' => 'No fraction', 'Start' => '0:00:01', 'End' => '0:00:02'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasOverlappingTimes($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * An `Events` section with no `Dialogue` at all is "no overlap", and it returns there.
     * Reading `['Events']['Dialogue']` past that guard is an undefined key.
     */
    public function testEventsWithoutDialogueIsNotAnOverlap(): void
    {
        $result = $this->analyzer->hasOverlappingTimes(['Events' => ['Comment' => []]]);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    // hasNonDefaults: the per-line flags

    /**
     * Margins are the one flag of the four with no test, and the only one that can be
     * observed alone: an Actor line always carries an Effect, so `$hasActors` can never
     * decide an answer `$hasEffects` has not already decided.
     */
    public function testHasNonDefaultsDetectsEachMarginOnItsOwn(): void
    {
        foreach (['MarginL', 'MarginR', 'MarginV'] as $margin) {
            $ass = $this->buildMinimalAssWithLines([
                ['Text' => 'Shifted', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', $margin => '20'],
            ]);

            /** @phpstan-ignore argument.type */
            $result = $this->analyzer->hasNonDefaults($ass);

            $this->assertTrue($result->isSuccess(), $margin);
            $this->assertTrue($result->getValue(), $margin . ' should be a non-default');
        }
    }

    /**
     * Zero is the default for every numeric per-line field, and it arrives from the parser
     * as the STRING `'0'`. Dropping the `(int)` cast makes `'0' !== 0` true and every
     * ordinary line a non-default; comparing against `-1` does the same.
     */
    public function testZeroValuedLayerAndMarginsAreDefaults(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            [
                'Text'    => 'Ordinary',
                'Start'   => '0:00:01.00',
                'End'     => '0:00:03.00',
                'Layer'   => '0',
                'MarginL' => '0',
                'MarginR' => '0',
                'MarginV' => '0',
                'Effect'  => '',
            ],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * An Actor with an EMPTY Effect is not an actor line. The condition reads
     * `$line['Effect'] !== ''`, and its inverse would make every named-speaker line, which
     * is most of a dialogue-heavy ASS file. Unconvertible.
     */
    public function testAnActorWithNoEffectIsNotANonDefault(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            [
                'Text'   => 'Spoken',
                'Start'  => '0:00:01.00',
                'End'    => '0:00:03.00',
                'Actor'  => 'NARRATOR',
                'Effect' => '',
            ],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * The valid-line-key list, both halves: `Name` is the v4+ spelling and `Marked` the v4
     * one, and dropping either, or the `array_merge()` that adds the second, turns an
     * ordinary line into "Unexpected line key".
     */
    public function testBothStyleVersionsLineKeysAreAccepted(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'v4+', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', 'Name' => 'Sign'],
            ['Text' => 'v4', 'Start' => '0:00:04.00', 'End' => '0:00:06.00', 'Marked' => '0'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /** A key that is on no version's list is refused, and names itself. */
    public function testAnUnknownLineKeyIsRefused(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Odd', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', 'Sparkle' => '1'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isUnexpectedValueFailure());
        $this->assertStringContainsString('Sparkle', $result->getMessage());
    }

    /** A line with no `Text` field at all is refused rather than read as empty dialogue. */
    public function testALineWithoutTextIsRefused(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Start' => '0:00:01.00', 'End' => '0:00:03.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isUnexpectedValueFailure());
    }

    /** Only `Dialogue` events are understood; anything else stops the analysis. */
    public function testANonDialogueEventNameIsRefused(): void
    {
        $ass = $this->buildMinimalAssWithLines([]);
        $ass['Events'] = ['Comment' => [['Text' => 'x', 'Start' => '0:00:01.00', 'End' => '0:00:02.00']]];

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isUnexpectedValueFailure());
        $this->assertStringContainsString('Comment', $result->getMessage());
    }

    // hasNonDefaults: the style table

    /** `sans-serif` is a default font name as much as `Arial` is. */
    public function testSansSerifIsADefaultFontName(): void
    {
        $ass = $this->buildMinimalAssWithCustomStyle(['Fontname' => 'sans-serif'], ['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * The style values arrive from a parsed text file as strings, and the defaults table
     * holds the numeric ones as ints. So the comparison is deliberately loose. Made
     * strict, `'0'` stops matching `0` and every ordinary ASS file reads as non-default.
     */
    public function testNumericStyleValuesMatchTheirDefaultsAsStrings(): void
    {
        $ass = $this->buildMinimalAssWithCustomStyle([
            'Bold'        => '0',
            'Italic'      => '0',
            'Underline'   => '0',
            'StrikeOut'   => '0',
            'BorderStyle' => '1',
        ], ['Hello']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /** A style file with neither `V4 Styles` nor `V4+ Styles` is refused, not assumed. */
    public function testAnUnknownStyleVersionIsRefused(): void
    {
        $ass = $this->buildMinimalAss(['Hello']);
        unset($ass['V4+ Styles']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isUnexpectedValueFailure());
    }

    /** The v4 spelling of the styles section is read too. */
    public function testTheV4StylesSectionIsRead(): void
    {
        $ass = $this->buildMinimalAss(['Hello']);
        $ass['V4 Styles'] = $ass['V4+ Styles'];
        unset($ass['V4+ Styles']);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * A non-empty array with no `Events` key is refused. `empty($a) || !isset($a['Events'])`
     * turned into `&&` still refuses `[]`, which is the only fixture the guard had.
     */
    public function testHasNonDefaultsRefusesANonEmptyArrayWithoutEvents(): void
    {
        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->hasNonDefaults(['Script Info' => []]);

        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    /** The same guard on the tag scan, which is a separate copy of it. */
    public function testTagScansRefuseANonEmptyArrayWithoutEvents(): void
    {
        /** @phpstan-ignore argument.type */
        $positioning = $this->analyzer->hasAssPositioningTags(['Script Info' => []]);
        /** @phpstan-ignore argument.type */
        $nonStandard = $this->analyzer->hasNonStandardAssTags(['Script Info' => []]);

        $this->assertTrue($positioning->isInvalidArgumentFailure());
        $this->assertTrue($nonStandard->isInvalidArgumentFailure());
    }

    // canConvertAss: the gate order

    /**
     * Positioning tags alone do not block conversion, and overlapping times alone do not
     * either. It takes both. `&&` mutated to `||` refuses each on its own.
     */
    public function testOverlapWithoutPositioningIsStillConvertible(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'First', 'Start' => '0:00:01.00', 'End' => '0:00:05.00'],
            ['Text' => 'Second', 'Start' => '0:00:03.00', 'End' => '0:00:06.00'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    /** A failure from one of the three probes is returned, not swallowed into a false. */
    public function testCanConvertAssPropagatesAProbeFailure(): void
    {
        $ass = $this->buildMinimalAssWithLines([
            ['Text' => 'Odd', 'Start' => '0:00:01.00', 'End' => '0:00:03.00', 'Sparkle' => '1'],
        ]);

        /** @phpstan-ignore argument.type */
        $result = $this->analyzer->canConvertAss($ass);

        $this->assertTrue($result->isUnexpectedValueFailure());
    }
}
