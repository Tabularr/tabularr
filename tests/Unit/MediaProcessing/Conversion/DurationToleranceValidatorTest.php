<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Conversion;

use App\MediaProcessing\Conversion\DurationToleranceValidator;
use PHPUnit\Framework\TestCase;

final class DurationToleranceValidatorTest extends TestCase
{
    private DurationToleranceValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new DurationToleranceValidator();
    }

    // Within tolerance

    public function testValidateReturnsSuccessForExactMatch(): void
    {
        $result = $this->validator->validate(100.0, 100.0);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidateReturnsSuccessForSmallDifferenceWithinRatio(): void
    {
        // 100s * 0.01 = 1s allowed. 0.5s difference is within.
        $result = $this->validator->validate(100.0, 100.5);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidateReturnsSuccessForSmallDifferenceWithinMinSeconds(): void
    {
        // 10s * 0.01 = 0.1s allowed, but minSeconds=1.0 (default) applies.
        $result = $this->validator->validate(10.0, 10.9);
        $this->assertTrue($result->isSuccess());
    }

    // Exceeds tolerance

    public function testValidateReturnsFailureWhenDifferenceExceedsRatio(): void
    {
        // 100s * 0.01 = 1s allowed. 2s difference exceeds.
        $result = $this->validator->validate(100.0, 102.0);
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isUnexpectedValueFailure());
    }

    public function testValidateReturnsFailureWhenDifferenceExceedsMinSeconds(): void
    {
        // 10s * 0.01 = 0.1s, minSeconds=1.0. 1.5s difference exceeds.
        $result = $this->validator->validate(10.0, 11.5);
        $this->assertTrue($result->isFailure());
    }

    // Custom ratio

    public function testValidateWithCustomRatio(): void
    {
        // 5% ratio: 100s * 0.05 = 5s. 4s difference is within.
        $result = $this->validator->validate(100.0, 104.0, 0.05);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidateWithCustomRatioExceeds(): void
    {
        // 5% ratio: 100s * 0.05 = 5s. 6s difference exceeds.
        $result = $this->validator->validate(100.0, 106.0, 0.05);
        $this->assertTrue($result->isFailure());
    }

    // Custom minSeconds

    public function testValidateWithCustomMinSeconds(): void
    {
        // 2.0 minSeconds > 100s * 0.01 = 1.0. 1.5s difference within 2.0.
        $result = $this->validator->validate(100.0, 101.5, 0.01, 2.0);
        $this->assertTrue($result->isSuccess());
    }

    // Boundaries

    public function testValidateAtExactRatioBoundary(): void
    {
        // 100s * 0.01 = 1.0. Exactly 1.0 difference.
        $result = $this->validator->validate(100.0, 101.0);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidateAtExactMinSecondsBoundary(): void
    {
        // 10s * 0.01 = 0.1. minSeconds=1.0. Exactly 1.0 difference.
        $result = $this->validator->validate(10.0, 11.0);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidateJustBeyondBoundary(): void
    {
        // 100s * 0.01 = 1.0. 1.001 difference exceeds boundary.
        $result = $this->validator->validate(100.0, 101.001);
        $this->assertTrue($result->isFailure());
    }

    public function testToleranceIsSymmetricSoAShorterOutputAlsoFails(): void
    {
        // The guard takes abs(). An output that came back SHORT is just as wrong
        // as one that came back long, and only the long direction was ever tested.
        $result = $this->validator->validate(100.0, 98.0);
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isUnexpectedValueFailure());
    }

    public function testFailureMessageReportsTheMeasurementsThatDecidedIt(): void
    {
        $result = $this->validator->validate(1000.0, 1020.5);

        $this->assertTrue($result->isFailure());
        // The message is the operator's only record of why a remux was rejected:
        // it must carry all four numbers, not just a verdict.
        $this->assertStringContainsString('Duration mismatch after remux', $result->getMessage());
        $this->assertStringContainsString('Original=1000.000 s', $result->getMessage());
        $this->assertStringContainsString('Output=1020.500 s', $result->getMessage());
        $this->assertStringContainsString('Diff=20.500 s', $result->getMessage());
        $this->assertStringContainsString('Allowed=10.000 s', $result->getMessage());
    }
}
