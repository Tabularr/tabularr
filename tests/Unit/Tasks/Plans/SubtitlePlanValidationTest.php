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

    public function testARefusalIsAWarningLevelInvalidArgument(): void
    {
        $refused = SubtitlePlanValidation::refuse('No.');

        self::assertTrue($refused->isFailure());
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('No.', $refused->getMessage());
    }
}
