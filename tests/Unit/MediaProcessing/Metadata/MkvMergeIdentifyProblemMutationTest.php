<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use PHPUnit\Framework\TestCase;

/** Holds usable identify errors and absent container recognition fields. */
final class MkvMergeIdentifyProblemMutationTest extends TestCase
{
    public function testErrorsSkipBlankAndNonStringValuesAndPreserveTheirOrder(): void
    {
        self::assertSame('first second', MkvMergeIdentifyProblem::of(['errors' => [" \t", null, 23, [], ' first ', "second\n"]]));
        self::assertNull(MkvMergeIdentifyProblem::of(['errors' => [" \t", null, 23, []]]));
    }

    public function testMissingRecognitionDoesNotInventAContainerFailure(): void
    {
        self::assertNull(MkvMergeIdentifyProblem::of([]));
        self::assertNull(MkvMergeIdentifyProblem::of(['container' => []]));
        self::assertNull(MkvMergeIdentifyProblem::of(['container' => 'unknown', 'errors' => 'not a list']));
    }
}
