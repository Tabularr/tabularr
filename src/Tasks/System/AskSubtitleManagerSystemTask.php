<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRunner;
use App\Tasks\Contracts\ReadsConnections;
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
 * Ask the Subtitle Manager: sends the requests the New Subtitles page made of a subtitle manager
 * such as Bazarr, Delete and Blacklist and Ask Bazarr to Sync, from the worker, because Bazarr 1.5
 * searches for the next subtitle inside a blacklist request and a sync takes about a minute.
 *
 * The requests arrive as their ids in the `requests` option, which the page fills, so the task
 * never shows in Run Task. {@see SubtitleManagerRequestRunner} sends them one after another and
 * records how each ended, and every open page hears of each as it ends. A cancel stops the wait
 * for a sync, and the requests not yet sent end as failed, so no row waits for an answer that
 * never comes.
 *
 * A request the subtitle manager declined with its own reason, such as a subtitle its history no
 * longer lists, makes the run complete with a warning, because the row on the New Subtitles page
 * already says why, so the Health page does not say that a task failed. The run fails when no
 * request ended as asked and one failed for another reason, such as a subtitle manager that did
 * not answer.
 *
 * A subtitle manager that did not answer or refused the API key is named once at the start of the
 * message with why, and the requests after it are not sent to it. One the connection monitor holds
 * unavailable is not asked, and the message says since when.
 */
#[ReadsConnections(through: [\App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRunner::class])]
final readonly class AskSubtitleManagerSystemTask implements ExecutableTask
{
    /** The ids of the requests to send, separated by commas. */
    public const string OPTION_REQUESTS = 'requests';

    /** What the run did about one subtitle manager it could not reach, after "so". */
    public const string NOT_READ_ONE = 'the requests to it were not sent';

    /** What the run did about several subtitle managers it could not reach, after "so". */
    public const string NOT_READ_MANY = 'the requests to them were not sent';

    public function __construct(
        private SubtitleManagerRequestRunner $runner,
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
        if ($this->requestIds() === []) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Ask the Subtitle Manager* runs from *Delete and Blacklist* or *Ask Bazarr to Sync* on the *New Subtitles* page, which name the subtitles.'), LogLevel::Warning)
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
            return Result::dryRunNoOp(NameMark::fromStars('*Ask the Subtitle Manager* sends nothing during a dry run.'));
        }
        $ids = $this->requestIds();
        $reporter->emit('running', 1, 'Sending ' . CountFormatter::withNoun(count($ids), 'request', 'requests') . ' to the subtitle manager');
        $ran = $this->runner->run($ids, function (int $seconds) use ($reporter): bool {
            for ($i = 0; $i < $seconds; $i++) {
                if ($reporter->isCancelRequested() || $this->deadline->runLimitReached()) {
                    return false;
                }
                sleep(1);
            }

            return !$reporter->isCancelRequested() && !$this->deadline->runLimitReached();
        })->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return $ran;
        }
        ['done' => $done, 'failed' => $failed, 'declined' => $declined, 'stopped' => $stopped, 'notRead' => $notRead, 'onlyUnavailable' => $onlyUnavailable] = $ran->getValue();
        $message = trim($notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY) . ' ' . self::outcomeSentence($done, $failed, $declined));
        if ($stopped) {
            $limit = $this->deadline->runLimitFailure();
            if ($limit !== null) {
                return $limit;
            }

            return Result::noOp($message . ' The run was canceled.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        if ($done === 0 && $failed > 0) {
            return self::failedRun($message, $onlyUnavailable);
        }

        // A run whose every request was declined counts nothing, and its line says so whole.
        $outcome = $done + $failed === 0
            ? new SystemTaskOutcome($message)
            : new SystemTaskOutcome(trim($notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY) . ' ' . self::lineSentence($failed, $declined)), count: new SystemTaskCount($done, $done + $failed, 'request', 'requests', 'done', $failed));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $declined > 0 ? LogLevel::Warning : LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure of a run with no request done, which says when a connection the monitor holds
     * unavailable is the only reason, so Settings → Status does not count the run beside it.
     *
     * @return Result<never>
     */
    private static function failedRun(string $message, bool $onlyUnavailable): Result
    {
        return $onlyUnavailable
            ? Result::dependencyFailure($message, LogLevel::Warning)->withFailureReason(FailureCause::UnavailableConnection)->withCategory(LogCategory::forClass(self::class))
            : Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The line under the task's name of a run that finished, which leaves the requests done and
     * failed to the results bar: how many the subtitle manager declined, which counts another
     * thing, and where a person reads why.
     */
    public static function lineSentence(int $failed, int $declined): string
    {
        $sentences = [];
        if ($declined > 0) {
            $sentences[] = 'The subtitle manager declined ' . ($declined === 1 ? 'one of them.' : CountFormatter::format($declined) . ' of them.');
        }
        if ($failed + $declined > 0) {
            $sentences[] = NameMark::fromStars('The *New Subtitles* page says why on ') . ($failed + $declined === 1 ? 'its row.' : 'each row.');
        }

        return implode(' ', $sentences);
    }

    /**
     * The whole closing sentence of a run that stopped or failed, which no results bar shows, such as
     * "1 request to the subtitle manager ended as asked, and 1 did not.",
     * then how many the subtitle manager declined, and where a person reads why a request did not
     * end as asked.
     */
    public static function outcomeSentence(int $done, int $failed, int $declined): string
    {
        $sentences = [];
        if ($done > 0 || $failed > 0 || $declined === 0) {
            $sentences[] = match (true) {
                $failed === 0 => CountFormatter::withNoun($done, 'request', 'requests') . ' to the subtitle manager ended as asked.',
                $done === 0 => CountFormatter::withNoun($failed, 'request', 'requests') . ' to the subtitle manager did not end as asked.',
                default => CountFormatter::withNoun($done, 'request', 'requests') . ' to the subtitle manager ended as asked, and ' . CountFormatter::format($failed) . ' did not.',
            };
        }
        if ($declined > 0) {
            $sentences[] = 'The subtitle manager declined ' . CountFormatter::withNoun($declined, 'request', 'requests') . '.';
        }
        if ($failed + $declined > 0) {
            $sentences[] = NameMark::fromStars('The *New Subtitles* page says why on ') . ($failed + $declined === 1 ? 'its row.' : 'each row.');
        }

        return implode(' ', $sentences);
    }

    /**
     * The option's value for these request ids.
     *
     * @param list<int> $ids
     */
    public static function optionOf(array $ids): string
    {
        return implode(',', array_map(static fn(int $id): string => (string) $id, $ids));
    }

    /** @return list<int> */
    private function requestIds(): array
    {
        $text = Cast::toString($this->taskRunOptions->get(self::OPTION_REQUESTS, SettingsRegistry::SYSTEM_ASK_SUBTITLE_MANAGER_REQUESTS));

        return array_values(array_filter(array_map(static fn(string $id): int => (int) trim($id), explode(',', $text)), static fn(int $id): bool => $id > 0));
    }
}
