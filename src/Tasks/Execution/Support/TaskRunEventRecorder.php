<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEventSentence;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskLifecycleService;

/**
 * The one place a task run turns into an event. The transcript stays in the task log, and
 * this is the two-line version: what started, and how it ended.
 *
 * The worker and the CLI both record through it, so a run reads the same on the Events page
 * whichever process ran it.
 */
class TaskRunEventRecorder
{
    /**
     * The `jobs.origin` values that mean a person pressed something. A run they
     * started always records both ends, because they are waiting to hear what it did, while
     * a background run earns its row through {@see TaskOutcome::notable()}. `scan-all` is the
     * Scan Libraries button.
     *
     * @var list<string>
     */
    private const array USER_TRIGGERS = ['manual', 'cli', 'search-bar', 'schedule-manual', 'scan-all', TaskLifecycleService::READ_DETAILED_AND_RETRY];

    /**
     * Who set a background run going, by its origin, as the sentence that follows its closing
     * sentence. A media manager's or a subtitle manager's sentence comes from its descriptor instead. Any other origin
     * with no sentence here contributes nothing rather than a guess.
     *
     * @var array<string, string>
     */
    private const array TRIGGER_SENTENCES = [
        'watch'            => 'The file watcher started this run after files changed.',
        'recent-changes'   => NameMark::OPEN . 'Get Recent Changes from Managers and Servers' . NameMark::CLOSE . ' started this run after a connection reported a change.',
        'schedule'         => 'A schedule started this run.',
        'schedule-catchup' => 'A schedule started this run to catch up a missed time.',
        'auto'             => 'Tabularr started this run on its own.',
        'auto-missing'     => 'Tabularr started this run to fill in missing details.',
        'external'         => 'An API call started this run.',
        'script'           => 'A script trigger started this run.',
    ];

    /** The words for each kind of target a run starts on, in the order a sentence names them. */
    private const array TARGET_NOUNS = [
        'library'      => ['library', 'libraries'],
        'title_folder' => ['title folder', 'title folders'],
        'folder'       => ['folder', 'folders'],
        'file'         => ['file', 'files'],
    ];

    public function __construct(
        private readonly EventRecorder $eventRecorder,
        private readonly TaskEndNotifier $taskEnds,
        private readonly TitlePathResolver $titlePaths,
    ) {}

    /** Whether a person started a run from this origin, which a notification's Started By reads. */
    public static function isStartedByPerson(string $origin): bool
    {
        return in_array($origin, self::USER_TRIGGERS, true);
    }

    /**
     * Record the start of a run the user asked for, as in "Started 'Convert VTT subtitles' on 3
     * files." or "Started 'Find Low Bitrate for Resolution' on 1 library."
     *
     * Each target is named as it is: a library's own folder, a title folder, another folder, or a
     * file, with a count of each, in that order. A target that is no longer on disk keeps the word
     * the task's kind gives it, a folder for a system task, such as the library folders a scan
     * walks, and a file for a user task. A background run gets no start event, because it is worth
     * a line only once it has done something.
     *
     * @param list<string> $targetPaths
     */
    public function started(int $jobId, string $origin, TaskDefinition $definition, array $targetPaths): void
    {
        if (!in_array($origin, self::USER_TRIGGERS, true)) {
            return;
        }

        $this->eventRecorder->record(
            EventType::TaskStarted,
            $targetPaths === []
                ? sprintf("Started '%s'.", $definition->getLabel())
                : sprintf("Started '%s' on %s.", $definition->getLabel(), $this->targetWords($targetPaths, $definition->isSystemTask())),
            $jobId,
        );
    }

    /**
     * The targets as a count of each kind, as "1 library and 2 files".
     *
     * @param list<string> $targetPaths
     */
    private function targetWords(array $targetPaths, bool $systemTask): string
    {
        $counts = array_fill_keys(array_keys(self::TARGET_NOUNS), 0);
        foreach ($targetPaths as $path) {
            $counts[$this->targetKind($path, $systemTask)]++;
        }
        $words = [];
        foreach (self::TARGET_NOUNS as $kind => [$one, $many]) {
            if ($counts[$kind] > 0) {
                $words[] = CountFormatter::withNoun($counts[$kind], $one, $many);
            }
        }

        return ListWords::joined($words);
    }

    /** What the target is, one of the keys of {@see TARGET_NOUNS}. */
    private function targetKind(string $path, bool $systemTask): string
    {
        return match (true) {
            is_file($path)                        => 'file',
            !is_dir($path)                        => $systemTask ? 'folder' : 'file',
            $this->titlePaths->isLibraryRoot($path) => 'library',
            $this->titlePaths->isTitlePath($path)   => 'title_folder',
            default                               => 'folder',
        };
    }

    /**
     * Record how a run ended.
     *
     * What is recorded, by terminal status:
     *  - failed and completed_with_errors, always, because something going wrong is an event
     *    whoever caused it, and a run that completed with errors says that it finished with
     *    errors rather than that it failed;
     *  - canceled, only for a run the user started, because they are the one who canceled it;
     *  - completed, for a user-initiated run, or a background run whose outcome says it did
     *    something. A watch-triggered scan that found nothing records nothing.
     *
     * The run's notifications take the same sentence whether or not the Events page records it.
     */
    public function finished(
        int $jobId,
        string $origin,
        TaskDefinition $definition,
        string $terminalStatus,
        string $message,
        ?TaskOutcome $outcome,
        LogLevel $failureLogLevel = LogLevel::Error,
    ): void {
        $taskLabel = $definition->getLabel();
        $userInitiated = in_array($origin, self::USER_TRIGGERS, true);

        $type = match ($terminalStatus) {
            JobLifecycle::Failed->value, JobLifecycle::CompletedWithErrors->value => EventType::TaskFailed,
            JobLifecycle::Canceled->value => EventType::TaskCanceled,
            // Install Update ends once Setup runs, and what it started goes on without it.
            default => $outcome instanceof SystemTaskOutcome && $outcome->goesOnAs !== '' ? EventType::TaskStarted : EventType::TaskFinished,
        };

        $sentence = match (true) {
            $outcome instanceof TaskRunSummary => TaskEventSentence::forSummary($outcome, $definition),
            // A system run whose line is empty would read as its count alone, as "7 data folders
            // measured.", so it names the task first, as a library scan's run does.
            $outcome instanceof SystemTaskOutcome && $outcome->count !== null && trim($outcome->message) === ''
                => sprintf("'%s' finished: %s", $taskLabel, lcfirst($outcome->count->sentence())),
            trim($message) === '' => sprintf("'%s' finished.", $taskLabel),
            default => trim($message),
        };
        if ($terminalStatus === JobLifecycle::CompletedWithErrors->value && !$outcome instanceof TaskRunSummary) {
            // The run finished, so the row says so rather than that it failed. A task's own
            // closing sentence is written for a person and follows, while a bare message is the
            // technical one the log and the Health conditions already hold.
            $closing = $outcome !== null ? trim($message) : '';
            $sentence = sprintf("'%s' finished with errors.", $taskLabel) . ($closing === '' ? '' : ' ' . $closing);
        } elseif ($type === EventType::TaskFailed && !$outcome instanceof TaskRunSummary
            && in_array($failureLogLevel, [LogLevel::Warning, LogLevel::Error], true)) {
            // The warning or error Result was already captured as the technical Health
            // condition. This curated row stays distinct, because it names the user action.
            $sentence = sprintf("'%s' failed.", $taskLabel);
        }
        // Only on the finished line, because a failure message is about what went wrong.
        if ($type === EventType::TaskFinished && !$userInitiated) {
            $sentence = $this->withTriggerSentence($sentence, $origin);
        }
        $this->taskEnds->describe($jobId, $sentence, $definition->isSystemTask() && $outcome !== null ? $outcome->notable() : null);

        if ($type === EventType::TaskCanceled && !$userInitiated) {
            return;
        }
        if ($type === EventType::TaskFinished && !$userInitiated && $outcome?->notable() !== true) {
            return;
        }

        $this->eventRecorder->record($type, $sentence, $jobId);
    }

    /**
     * Turns "Converted 3 subtitles." under `watch` into "Converted 3 subtitles. The file
     * watcher started this run after files changed." The closing text keeps its own ending.
     */
    private function withTriggerSentence(string $sentence, string $origin): string
    {
        $who = self::TRIGGER_SENTENCES[$origin] ?? '';
        $descriptor = ConnectionTypes::find($origin);
        if ($descriptor?->role === ConnectionRole::MediaManager) {
            $imported = $descriptor->libraryKind === MediaKind::Music ? 'new music' : 'new files';
            $who = sprintf('%s started this run after importing %s.', $descriptor->label, $imported);
        } elseif ($descriptor?->role === ConnectionRole::SubtitleManager) {
            $who = sprintf('%s started this run after downloading subtitles.', $descriptor->label);
        }
        if ($who === '') {
            return $sentence;
        }
        if (preg_match('/[.!?]$/', $sentence) !== 1) {
            $sentence .= '.';
        }

        return $sentence . ' ' . $who;
    }
}
