<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Whether a file's MediaInfo passes the run's filter conditions, such as
 * `mediainfo:Video.Format=HEVC`, with the values the conditions mark to print.
 */
#[ScriptTaskApi("Whether a file's MediaInfo passes a set of conditions.")]
final readonly class MediaInfoConditions
{
    public function __construct(
        private FilterEvaluator $filterEvaluator,
    ) {}

    /**
     * Evaluates the run's conditions against the file. `printed` maps each condition field
     * marked `:print` to the value it matched, and is empty when the file did not match. A
     * run with no conditions matches every file, and a file whose media information cannot be
     * read is a failure rather than a file that did not match.
     *
     * @return Result<array{matched: bool, printed: array<string, string|null>}>
     */
    public function evaluate(TaskRunFile $file): Result
    {
        try {
            $evaluation = $this->filterEvaluator->evaluate($file);
        } catch (\Exception $e) {
            return Result::runtimeFailure("The MediaInfo conditions could not be evaluated.\n" . $e->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($evaluation->isFailure()) {
            return Result::invalidMetadataFailure($evaluation->getMessage())->withCause($evaluation)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $matched = $evaluation->getValue() === true;

        return Result::successWithArray(
            ['matched' => $matched, 'printed' => $matched ? $this->filterEvaluator->getPrintedValues() : []],
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
