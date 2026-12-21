<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleStatus;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Mark New Subtitles as Checked: Mark as Checked of the New Subtitles page for a selection too
 * large to mark inside the request, which the page starts above
 * {@see \App\Config\SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE} subtitles.
 *
 * The selection arrives as the page's filters in the `filter` option, as a query string, and it
 * takes every subtitle that waits and matches them when the run begins, as Select All Shown
 * promises. The rows are marked a thousand at a time, each thousand in its own transaction, so
 * the run holds one chunk in memory, and a stop or a cancel keeps every chunk already marked.
 * The page and the top bar are told once, when the run ends.
 */
final readonly class MarkNewSubtitlesCheckedSystemTask implements ExecutableTask
{
    /** The page's filters as a query string, such as `status=waiting&languages[]=en`. */
    public const string OPTION_FILTER = 'filter';

    public function __construct(
        private SubtitleChecks $checks,
        private NewSubtitlesNotifier $notifier,
        private ResultHandler $resultHandler,
        private TaskDeadline $deadline,
        private TaskRunOptions $taskRunOptions,
        private TaskOptionApplier $optionApplier,
        private RunOptions $runOptions,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        if ($this->filterText() === '') {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Mark New Subtitles as Checked* runs from *Mark as Checked* on the *New Subtitles* page, which names the subtitles to mark.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp(NameMark::fromStars('*Mark New Subtitles as Checked* marks nothing during a dry run.'));
        }
        $selection = self::selection($this->filterText());

        $reporter->emit('running', 1, 'Reading the subtitles to mark');
        $stoppedBy = '';
        $marked = $this->checks->markSelectionChecked($selection, SubtitleCheckKind::Marked, function (int $reached, int $total) use ($reporter, &$stoppedBy): bool {
            if ($reporter->isCancelRequested()) {
                $stoppedBy = 'canceled';

                return false;
            }
            if ($this->deadline->runLimitReached()) {
                $stoppedBy = 'limit';

                return false;
            }
            $reporter->systemCount($reached, $total);
            // The New Subtitles page shows this line above its list while the run goes, so it keeps
            // its count there, where no results bar stands beside it.
            $reporter->emit('running', min(99, max(1, intdiv($reached * 100, max(1, $total)))), 'Marked ' . CountFormatter::format($reached) . ' of ' . CountFormatter::withNoun($total, 'subtitle', 'subtitles') . ' as checked');

            return true;
        })->log($this->resultHandler, __METHOD__);
        if ($marked->isFailure()) {
            $this->notifier->changed();

            return $marked;
        }
        $this->notifier->changed();
        $count = $marked->getValue();
        if ($stoppedBy === 'canceled') {
            return Result::noOp(self::outcomeSentence($count) . ' The run was canceled, and the other subtitles still wait.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        if ($stoppedBy === 'limit') {
            $stopped = $this->deadline->runLimitStop('Mark New Subtitles as Checked', $count > 0 ? 'it marked ' . CountFormatter::withNoun($count, 'subtitle', 'subtitles') . ' as checked' : '');
            if ($stopped !== null) {
                return $stopped;
            }
        }
        // The subtitles marked are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome('', count: SystemTaskCount::all($count, 'subtitle', 'subtitles', 'marked'));

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /** The closing line, in the words the page's own Mark as Checked line uses. */
    public static function outcomeSentence(int $marked): string
    {
        return CountFormatter::withNoun($marked, 'subtitle is', 'subtitles are') . NameMark::fromStars(' marked as checked, and *New Subtitles* lists ') . ($marked === 1 ? 'it' : 'them') . NameMark::fromStars(' on *Checked*.');
    }

    /**
     * The selection the page's filters name: every subtitle that waits and matches them, because
     * Select All Shown takes only the subtitles that wait, on every status.
     */
    public static function selection(string $filter): NewSubtitleSelection
    {
        parse_str($filter, $input);

        return NewSubtitleSelection::matching(NewSubtitleFilter::fromInput($input)->withStatus(NewSubtitleStatus::Waiting));
    }

    /** The query string the page's filters are sent as, which {@see selection()} reads back. */
    public static function filterOf(NewSubtitleFilter $filter): string
    {
        return http_build_query(['status' => 'waiting', ...$filter->toQuery()], '', '&', PHP_QUERY_RFC3986);
    }

    private function filterText(): string
    {
        return trim(Cast::toString($this->taskRunOptions->get(self::OPTION_FILTER, SettingsRegistry::SYSTEM_MARK_NEW_SUBTITLES_CHECKED_FILTER)));
    }
}
