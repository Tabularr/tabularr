<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Core\Models\Result;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Facts\MediaInfoConditions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** MediaInfoConditions answers the evaluator's verdict and printed values as one Result. */
final class MediaInfoConditionsTest extends TestCase
{
    public function testAMatchCarriesThePrintedValues(): void
    {
        $evaluator = self::createStub(FilterEvaluator::class);
        $evaluator->method('evaluate')->willReturn(Result::successWithBool(true));
        $evaluator->method('getPrintedValues')->willReturn(['Video.Width' => '1920', 'Audio.Title' => null]);

        $result = (new MediaInfoConditions($evaluator))->evaluate(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame(['matched' => true, 'printed' => ['Video.Width' => '1920', 'Audio.Title' => null]], $result->getValue());
    }

    public function testAMissPrintsNothing(): void
    {
        $evaluator = $this->createMock(FilterEvaluator::class);
        $evaluator->method('evaluate')->willReturn(Result::successWithBool(false));
        $evaluator->expects(self::never())->method('getPrintedValues');

        $result = (new MediaInfoConditions($evaluator))->evaluate(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame(['matched' => false, 'printed' => []], $result->getValue());
    }

    public function testAnEvaluatorErrorIsARuntimeFailureWithItsMessage(): void
    {
        $evaluator = self::createStub(FilterEvaluator::class);
        $evaluator->method('evaluate')->willThrowException(new RuntimeException('bad filter'));

        $result = (new MediaInfoConditions($evaluator))->evaluate(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isRuntimeFailure());
        self::assertStringContainsString('bad filter', $result->getMessage());
    }

    public function testAFileWhoseMediaInformationCannotBeReadIsAFailureNotAMiss(): void
    {
        $evaluator = self::createStub(FilterEvaluator::class);
        $evaluator->method('evaluate')->willReturn(Result::invalidMetadataFailure('Could not read the media information'));

        $result = (new MediaInfoConditions($evaluator))->evaluate(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertSame('Could not read the media information', $result->getMessage());
    }
}
