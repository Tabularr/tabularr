<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MarkNewSubtitlesCheckedSystemTask;
use App\Web\Presenters\NewSubtitlesQuery;

/**
 * Starts Mark New Subtitles as Checked for the filters of a Select All Shown, which the New
 * Subtitles page does when Mark as Checked takes more subtitles than it marks inside the request.
 *
 * The launch goes through {@see TaskHandler::launch()}, which releases the session lock first, so
 * the request answers at once and the Task Monitor shows the run.
 */
readonly class NewSubtitlesMarkTask
{
    public function __construct(
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /** @return Result<int> The id of the run, which the page follows to its end. */
    public function launch(NewSubtitlesQuery $matching): Result
    {
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(MarkNewSubtitlesCheckedSystemTask::class),
            'options'        => [
                MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER => MarkNewSubtitlesCheckedSystemTask::filterOf(NewSubtitleFilter::fromInput($matching->fields())),
            ],
            'target_paths'   => [],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return $launched;
        }
        $jobId = Cast::toInt(Cast::toStringKeyedArray($launched->getValue())['job_id'] ?? 0);
        if ($jobId < 1) {
            return Result::runtimeFailure(NameMark::fromStars('*Mark New Subtitles as Checked* could not be started.'))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($jobId);
    }
}
