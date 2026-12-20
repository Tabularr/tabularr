<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEventSentence;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class TaskEventSentenceTest extends TestCase
{
    public function testANotableOutcomeNamesTheActionAndItsDeclaredResult(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 2);

        self::assertSame(
            "'Add Release Group Tags' finished: 2 of 3 files tagged.",
            TaskEventSentence::forSummary($summary, $this->definition()),
        );
    }

    public function testAUserStartedNoOpStillExplainsTheOutcome(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 0);

        self::assertSame(
            "'Add Release Group Tags' finished: 3 files were checked; no changes were needed.",
            TaskEventSentence::forSummary($summary, $this->definition()),
        );
    }

    public function testItemFailuresNameTheTaskWithoutGenericSuccessLanguage(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 1);

        self::assertSame(
            "'Add Release Group Tags' finished with 1 file failed; 1 of 3 files tagged.",
            TaskEventSentence::forSummary($summary, $this->definition()),
        );
    }

    /**
     * A blocked file is never told as a clean result: a run whose every file was blocked says that
     * nothing was checked, and a run that checked some files and blocked others names both, beside
     * the changes, the failures, or a dry run's count.
     */
    public function testBlockedFilesAreNamedAndNeverCountedAsChecked(): void
    {
        $definition = $this->definition();
        $cases = [
            "'Add Release Group Tags' finished: nothing was checked, and 3 files were blocked." => new TaskRunSummary(total: 3, evaluated: 0, failed: 0, skipped: 3, changed: 0, blockedSkipped: 3),
            "'Add Release Group Tags' finished: 1 file was checked, and 2 files were blocked; no changes were needed." => new TaskRunSummary(total: 3, evaluated: 2, failed: 0, skipped: 1, changed: 0, blockedSkipped: 1, blockedChecked: 1),
            "'Add Release Group Tags' finished: 1 of 2 files tagged. 1 file was blocked." => new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 1, blockedChecked: 1),
            "'Add Release Group Tags' finished with 1 file failed; 1 of 2 files tagged. 2 files were blocked." => new TaskRunSummary(total: 4, evaluated: 1, failed: 1, skipped: 2, changed: 1, blockedSkipped: 2),
            "Dry run of 'Add Release Group Tags' finished: 2 files would be tagged. 1 file was blocked." => new TaskRunSummary(total: 3, evaluated: 2, failed: 0, skipped: 1, changed: 0, wouldChange: 2, blockedSkipped: 1),
        ];

        foreach ($cases as $sentence => $summary) {
            self::assertSame($sentence, TaskEventSentence::forSummary($summary, $definition));
        }
    }

    /**
     * The skipped files are named as the run's own line names them, beside the blocked files, the
     * changes, the failures, a dry run's count, or a finder's matches, and a run that skipped every
     * file says that nothing was checked. A run that skipped nothing reads as it did before.
     */
    public function testSkippedFilesAreNamedAsTheRunLineNamesThem(): void
    {
        $definition = $this->definition();
        $cases = [
            "'Add Release Group Tags' finished: 1 file was checked, and 1 file was skipped; no changes were needed." => new TaskRunSummary(total: 2, evaluated: 1, failed: 0, skipped: 1, changed: 0),
            "'Add Release Group Tags' finished: nothing was checked, and 2 files were skipped." => new TaskRunSummary(total: 2, evaluated: 0, failed: 0, skipped: 2, changed: 0),
            "'Add Release Group Tags' finished: 1 file was checked, 1 file was skipped, and 2 files were blocked; no changes were needed." => new TaskRunSummary(total: 4, evaluated: 2, failed: 0, skipped: 2, changed: 0, blockedSkipped: 1, blockedChecked: 1),
            "'Add Release Group Tags' finished: nothing was checked, 1 file was skipped, and 2 files were blocked." => new TaskRunSummary(total: 3, evaluated: 0, failed: 0, skipped: 3, changed: 0, blockedSkipped: 2),
            "'Add Release Group Tags' finished: 1 of 2 files tagged. 1 file was skipped." => new TaskRunSummary(total: 3, evaluated: 2, failed: 0, skipped: 1, changed: 1),
            "'Add Release Group Tags' finished with 1 file failed; 1 of 2 files tagged. 1 file was skipped, and 2 files were blocked." => new TaskRunSummary(total: 5, evaluated: 1, failed: 1, skipped: 3, changed: 1, blockedSkipped: 2),
            "Dry run of 'Add Release Group Tags' finished: 2 files would be tagged. 3 files were skipped." => new TaskRunSummary(total: 5, evaluated: 2, failed: 0, skipped: 3, changed: 0, wouldChange: 2),
            "'Add Release Group Tags' finished: 2 files were checked; no changes were needed." => new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 0),
        ];

        foreach ($cases as $sentence => $summary) {
            self::assertSame($sentence, TaskEventSentence::forSummary($summary, $definition));
        }
    }

    /**
     * An Events row of a run that processed nothing says why, as the run's own line does,
     * rather than "0 files were checked; nothing was changed.", which reads as a filter that
     * matched nothing.
     */
    public function testARunThatProcessedNothingSaysWhyInItsEventsRow(): void
    {
        $reason = 'Tabularr cannot write to /srv/lib/Anime: Permission denied. Fix the ownership and permissions, or mark this library read only in Settings → Libraries.';
        self::assertSame(
            "'Add Release Group Tags' finished: nothing was processed, because Tabularr may not write to 1 file. " . $reason,
            TaskEventSentence::forSummary(new TaskRunSummary(1, 0, 0, 1, 0, readOnly: 1, readOnlyReasons: [$reason => 1]), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: nothing was processed: 2 files are outside every library, so they were skipped. Add the folder as a library to process it.",
            TaskEventSentence::forSummary(new TaskRunSummary(2, 0, 0, 2, 0, outsideLibrary: 2), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: nothing was processed: 1 file is protected by the safety policy \"Keep Originals\", so it was skipped.",
            TaskEventSentence::forSummary(new TaskRunSummary(1, 0, 0, 1, 0, protectedBy: ['Keep Originals' => 1]), $this->definition()),
        );
    }

    public function testRunLimitKeepsTheStopSentenceInTheEvent(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 1, failed: 1, skipped: 1, changed: 0, runTimeLimitReachedSeconds: 5, notReached: 1);
        self::assertSame($summary->terminalMessage(), TaskEventSentence::forSummary($summary, $this->definition()));
    }

    public function testCompleteChangesAndMultipleFailuresHaveReadableCounts(): void
    {
        self::assertSame(
            "'Add Release Group Tags' finished: 2 files tagged.",
            TaskEventSentence::forSummary(new TaskRunSummary(2, 2, 0, 0, 2), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished with 2 files failed.",
            TaskEventSentence::forSummary(new TaskRunSummary(2, 0, 2, 0, 0), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: 1 file was checked; no changes were needed.",
            TaskEventSentence::forSummary(new TaskRunSummary(1, 1, 0, 0, 0), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: 0 files were checked; no changes were needed.",
            TaskEventSentence::forSummary(new TaskRunSummary(0, 0, 0, 0, 0), $this->definition()),
        );
    }

    public function testBlankAndTrimmedClosingSentences(): void
    {
        self::assertSame(
            "'Add Release Group Tags' finished: 0 files were checked; no changes were needed.",
            TaskEventSentence::forSummary(new TaskRunSummary(0, 0, 0, 0, 0, closingSentence: '  '), $this->definition()),
        );
        self::assertSame(
            'Scope is incomplete.',
            TaskEventSentence::forSummary(new TaskRunSummary(0, 0, 0, 0, 0, closingSentence: '  Scope is incomplete.  '), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: nothing was processed: 1 file was deferred because another program was using it. Retry it from the task list once it is free.",
            TaskEventSentence::forSummary(new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1), $this->definition()),
        );
        self::assertSame(
            "'Add Release Group Tags' finished: completed: 1 checked of 1.",
            TaskEventSentence::forSummary(new TaskRunSummary(1, 1, 0, 0, 0, scopeIncomplete: true), $this->definition()),
        );
    }

    public function testAFinderCountsItsMatchesInItsOwnWords(): void
    {
        $finder = new TaskDefinition(
            key: 'abcd0001',
            className: 'Tests\\Fixture\\FindUntracked',
            label: 'Find Untracked Episode Files',
            description: 'Find files.',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Finder,
            resultWords: ['match' => 'Untracked'],
        );

        self::assertSame(
            "'Find Untracked Episode Files' finished: 12 untracked of 3,600 checked.",
            TaskEventSentence::forSummary(new TaskRunSummary(3600, 3600, 0, 0, 0, matched: 12), $finder),
        );
    }

    /**
     * A task that names its rows, or what happened to the rows it left alone, says so on the Events
     * page as its own run line does, rather than "0 files were checked; no changes were needed" for
     * a run that left 961 series and movies as they were.
     */
    public function testATaskThatCountsInItsOwnWordsKeepsThemInTheEvent(): void
    {
        $lock = $this->worded('Lock Titles and Summaries in Media Servers', ['noun' => 'series or movie', 'nouns' => 'series and movies', 'blocked' => 'not locked']);
        $titles = static fn(int $failed, int $blocked): OutcomeTally => (new OutcomeTally())->plus(TaskMonitorTab::Failed, $failed)->plus(TaskMonitorTab::Blocked, $blocked);
        self::assertSame(
            "'Lock Titles and Summaries in Media Servers' finished: 961 series and movies not locked.",
            TaskEventSentence::forSummary(new TaskRunSummary(total: 8000, evaluated: 0, failed: 0, skipped: 8000, changed: 0, blockedSkipped: 8000, units: $titles(0, 961), reportUnit: ReportUnit::Title), $lock),
        );
        self::assertSame(
            "'Lock Titles and Summaries in Media Servers' finished: 1 of 961 series and movies failed and 960 were not locked.",
            TaskEventSentence::forSummary(new TaskRunSummary(total: 8000, evaluated: 0, failed: 9, skipped: 7991, changed: 0, blockedSkipped: 7991, units: $titles(1, 960), reportUnit: ReportUnit::Title), $lock),
        );

        $rescan = $this->worded('Ask Connections to Rescan', ['blocked' => 'not rescanned']);
        self::assertSame(
            "'Ask Connections to Rescan' finished: 14 files checked, 4 not rescanned.",
            TaskEventSentence::forSummary(new TaskRunSummary(total: 18, evaluated: 14, failed: 0, skipped: 4, changed: 0, blockedSkipped: 4), $rescan),
        );
        self::assertSame(
            "'Ask Connections to Rescan' finished: 18 files not rescanned.",
            TaskEventSentence::forSummary(new TaskRunSummary(total: 18, evaluated: 0, failed: 0, skipped: 18, changed: 0, blockedSkipped: 18), $rescan),
        );
    }

    /** @param array<string, string> $words */
    private function worded(string $label, array $words): TaskDefinition
    {
        return new TaskDefinition(
            key: 'abcd0002',
            className: 'Tests\\Fixture\\Worded',
            label: $label,
            description: 'Ask connections.',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Metadata,
            resultWords: $words,
        );
    }

    private function definition(): TaskDefinition
    {
        return new TaskDefinition(
            key: TaskKeys::of(AddReleaseGroupTags::class),
            className: 'Tests\\Fixture\\AddReleaseGroupTags',
            label: 'Add Release Group Tags',
            description: 'Tag files.',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Metadata,
            changeVerb: 'tagged',
        );
    }
}
