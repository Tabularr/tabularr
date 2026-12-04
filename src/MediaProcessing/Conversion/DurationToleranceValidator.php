<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

use App\Core\Models\Result;

class DurationToleranceValidator
{
    /** @return Result<null> */
    public function validate(float $originalDuration, float $outputDuration, float $ratio = 0.01, float $minSeconds = 1.0): Result
    {
        $difference = abs($originalDuration - $outputDuration);
        $allowedDifference = max($minSeconds, $originalDuration * $ratio);

        if ($difference > $allowedDifference) {
            return Result::unexpectedValueFailure(sprintf(
                'Duration mismatch after remux. Original=%.3f s Output=%.3f s Diff=%.3f s Allowed=%.3f s',
                $originalDuration,
                $outputDuration,
                $difference,
                $allowedDifference,
            ));
        }

        return Result::success();
    }
}
