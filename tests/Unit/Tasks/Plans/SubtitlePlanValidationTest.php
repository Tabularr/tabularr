<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\SubtitlePlanValidation;
use PHPUnit\Framework\TestCase;

final class SubtitlePlanValidationTest extends TestCase
{
    public function testKnownKeysPassAndAnUnknownKeyIsNamed(): void
    {
        self::assertTrue(SubtitlePlanValidation::requireKnownKeys(['a' => 1, 'b' => 2], ['a', 'b'], 'entry 0')->isSuccess());

        $refused = SubtitlePlanValidation::requireKnownKeys(['a' => 1, 'c' => 2], ['a', 'b'], 'entry 0');
        self::assertTrue($refused->isFailure());
        self::assertSame('Unknown key "c" at entry 0.', $refused->getMessage());
    }

    public function testAFingerprintNeedsASizeAndAModificationTime(): void
    {
        $parsed = SubtitlePlanValidation::fingerprint(['size' => 0, 'mtime' => 1_790_000_000], 'entry 0');
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertSame(0, $parsed->getValue()->size);
        self::assertSame(1_790_000_000, $parsed->getValue()->mtime);

        foreach ([null, 'x', ['size' => -1, 'mtime' => 1], ['size' => 1, 'mtime' => 0], ['size' => 1], ['size' => 1, 'mtime' => 2, 'hash' => 'x']] as $raw) {
            self::assertTrue(SubtitlePlanValidation::fingerprint($raw, 'entry 0')->isFailure(), var_export($raw, true));
        }
    }

    public function testLineOverridesAreKeepOrRemoveKeyedByIdentity(): void
    {
        self::assertSame([], SubtitlePlanValidation::lineOverrides(null, 'entry 0')->getValue());
        self::assertSame([], SubtitlePlanValidation::lineOverrides([], 'entry 0')->getValue());
        self::assertSame(
            ['10000:abc' => 'keep', '30000:def' => 'remove'],
            SubtitlePlanValidation::lineOverrides(['10000:abc' => 'keep', '30000:def' => 'remove'], 'entry 0')->getValue(),
        );

        foreach (['keep', ['keep'], ['10000:abc' => 'drop'], [' ' => 'keep'], ['10000:abc' => true]] as $raw) {
            self::assertTrue(SubtitlePlanValidation::lineOverrides($raw, 'entry 0')->isFailure(), var_export($raw, true));
        }
    }

    public function testCueEditsNeedTextAndChangesLeftOutListTheirCues(): void
    {
        self::assertSame(['1:a' => "Two\nlines"], SubtitlePlanValidation::cueEdits(['1:a' => "Two\r\nlines"], 'entry 0')->getValue());
        self::assertSame([], SubtitlePlanValidation::cueEdits(null, 'entry 0')->getValue());
        self::assertTrue(SubtitlePlanValidation::cueEdits(['1:a' => '  '], 'entry 0')->isFailure());
        self::assertTrue(SubtitlePlanValidation::cueEdits(['Hi'], 'entry 0')->isFailure());
        self::assertTrue(SubtitlePlanValidation::cueEdits(['1:a' => str_repeat('x', SubtitlePlanValidation::CUE_EDIT_MAX_LENGTH + 1)], 'entry 0')->isFailure());
        self::assertSame([['1:a', '2:b']], SubtitlePlanValidation::undoneChanges([['1:a', '2:b']], 'entry 0')->getValue());
        self::assertTrue(SubtitlePlanValidation::undoneChanges([[]], 'entry 0')->isFailure());
        self::assertTrue(SubtitlePlanValidation::undoneChanges(['1:a'], 'entry 0')->isFailure());
        self::assertTrue(SubtitlePlanValidation::undoneChanges(['x' => ['1:a']], 'entry 0')->isFailure());
    }

    /** A plan that names a cue list with no text is refused, so a run never passes the subtitle by without a word. */
    public function testAPlanRefusesACueListWithNoCueThatHasText(): void
    {
        $cue = static fn(string $text): array => ['start' => 0, 'end' => 900, 'text' => $text, 'from' => ''];

        self::assertSame([], SubtitlePlanValidation::editedCues(null, 'entry 0')->getValue());
        self::assertCount(2, SubtitlePlanValidation::editedCues([$cue(''), $cue('Hello.')], 'entry 0')->getValue());
        foreach ([[], [$cue(''), $cue(" \u{a0}\n")]] as $cues) {
            self::assertSame('The cues at entry 0 have no text, and a subtitle needs at least one cue with text.', SubtitlePlanValidation::editedCues($cues, 'entry 0')->getMessage());
            self::assertCount(count($cues), SubtitlePlanValidation::cueList($cues, 'entry 0')->getValue());
        }
    }

    public function testARefusalIsAWarningLevelInvalidArgument(): void
    {
        $refused = SubtitlePlanValidation::refuse('No.');

        self::assertTrue($refused->isFailure());
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('No.', $refused->getMessage());
    }
}
