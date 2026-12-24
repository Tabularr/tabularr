<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Connections\Registry\OnlyConnectionOutages;
use App\Connections\Registry\UnreadConnection;
use App\Core\Models\FailureCause;
use App\Core\Utils\NameMark;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskRunSummaryTest extends TestCase
{
    /**
     * A run that staged outputs for a person to accept counts them as the task monitor's Staged tab
     * does, so the sentence of a run that changed one file and staged three accounts for all four.
     */
    public function testAStagedOutputIsCountedInTheSentence(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(4);
        for ($i = 0; $i < 4; $i++) {
            $state->incrementTotalEvaluated();
        }
        $state->incrementTotalChanged();
        for ($i = 0; $i < 3; $i++) {
            $state->incrementTotalStaged();
        }

        self::assertSame('Completed: 4 checked, 1 changed, 3 staged of 4.', TaskRunSummary::fromProcessState($state)->terminalMessage());
        self::assertSame(
            '1 of 5 files failed, 4 were checked, 1 changed, and 3 staged.',
            (new TaskRunSummary(5, 4, 1, 0, 1, staged: 3))->terminalMessage(),
        );
    }

    /** A finder that found one file says "1 match", as Check Files Against Checksums does for one damaged file. */
    public function testOneMatchIsCountedInTheSingular(): void
    {
        self::assertSame('Completed: 21 checked, 1 match of 21.', (new TaskRunSummary(21, 21, 0, 0, 0, matched: 1))->terminalMessage());
        self::assertSame('Completed: 21 checked, 2 matches of 21.', (new TaskRunSummary(21, 21, 0, 0, 0, matched: 2))->terminalMessage());
    }

    public function testFromProcessStateCopiesCanonicalCounts(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(10);
        $state->setScopeFileCount(12);
        for ($i = 0; $i < 7; $i++) {
            $state->incrementTotalEvaluated();
        }
        $state->incrementTotalFailed();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkipped();
        $state->incrementTotalChanged();
        $state->incrementTotalMatched();
        $state->incrementTotalWouldChange();

        $summary = TaskRunSummary::fromProcessState($state);

        $this->assertSame(10, $summary->total);
        $this->assertSame(7, $summary->evaluated);
        $this->assertSame(1, $summary->failed);
        $this->assertSame(2, $summary->skipped);
        $this->assertSame(1, $summary->changed);
        $this->assertSame(1, $summary->matched);
        $this->assertSame(1, $summary->wouldChange);
        $this->assertSame(12, $summary->scopeFileCount);
    }

    /**
     * A run that could not read a connection it tells about its changes leads its line with the
     * sentence that names the connection, as a task that is no batch does, and ends Completed with
     * errors, though every file was done. The event sentence leads with it too, once.
     */
    public function testTheConnectionsTheRunCouldNotReadLeadAndTheRunCompletesWithErrors(): void
    {
        $lead = 'Lab Sonarr did not answer, so it was not asked to rescan the files. Nothing is accepting connections at 192.168.1.200:8989.';
        $state = new ProcessState();
        $state->setClosingLead($lead);
        self::assertSame($lead, TaskRunSummary::fromProcessState($state)->closingLead);
        $summary = new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 2, closingLead: $lead);

        self::assertSame(JobLifecycle::CompletedWithErrors, $summary->terminalLifecycle());
        self::assertTrue($summary->notable());
        self::assertStringStartsWith('Lab Sonarr did not answer, so it was not asked to rescan the files. Nothing is accepting connections at 192.168.1.200:8989. Completed: ', $summary->terminalMessage());
        self::assertSame(1, substr_count($summary->withClosingSentence('Renamed 2 files.')->terminalMessage(), 'Lab Sonarr'));
    }

    public function testTerminalLifecycleCompletedWhenNoFailures(): void
    {
        $summary = new TaskRunSummary(total: 5, evaluated: 5, failed: 0, skipped: 0, changed: 2);

        $this->assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
        $this->assertSame('completed', $summary->terminalStatus());
    }

    public function testTerminalLifecycleCompletedWithErrorsWhenItemsFailed(): void
    {
        $summary = new TaskRunSummary(total: 5, evaluated: 3, failed: 2, skipped: 0, changed: 1);

        $this->assertSame(JobLifecycle::CompletedWithErrors, $summary->terminalLifecycle());
        $this->assertSame('completed_with_errors', $summary->terminalStatus());
    }

    public function testTerminalMessageCountsTheFailedFiles(): void
    {
        $one = new TaskRunSummary(total: 1, evaluated: 0, failed: 1, skipped: 0, changed: 0);
        $many = new TaskRunSummary(total: 1_200, evaluated: 1_188, failed: 12, skipped: 0, changed: 3);

        $this->assertSame('1 of 1 file failed.', $one->terminalMessage());
        $this->assertSame('12 of 1,200 files failed, 1,188 were checked, and 3 changed.', $many->terminalMessage());
    }

    /**
     * The failure sentence counts as the progress column beside it does, with thousands
     * separators and the same total, as in "3,346 failed" beside "3,171 of 65,642 files would be
     * modified", and reads as a sentence.
     */
    public function testTheFailureSentenceAgreesWithTheProgressColumn(): void
    {
        $dryRun = new TaskRunSummary(total: 65_642, evaluated: 62_296, failed: 3_346, skipped: 0, changed: 0, wouldChange: 3_171);
        $skipped = new TaskRunSummary(total: 7, evaluated: 4, failed: 1, skipped: 2, changed: 3, matched: 1);

        $this->assertSame('3,346 of 65,642 files failed, 62,296 were checked, and 3,171 would change.', $dryRun->terminalMessage());
        $this->assertSame('1 of 7 files failed, 4 were checked, 3 changed, 1 matched, and 2 were skipped.', $skipped->terminalMessage());
        $this->assertTrue($dryRun->messageIsFailureCount());
    }

    /** A named file the run could not see counts as failed and is named, beside what the rest of the run did. */
    public function testANamedFileNotSeenCountsAsFailedAndIsNamed(): void
    {
        $alone = (new TaskRunSummary(total: 0, evaluated: 0, failed: 0, skipped: 0, changed: 0, unseenFiles: ['/media/gone.srt']))->failingUnseenFiles();
        $beside = (new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 1, unseenFiles: ['/media/a.srt', '/media/b.srt']))->failingUnseenFiles();
        $none = new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 1);

        $this->assertSame([1, 1, 'completed_with_errors'], [$alone->total, $alone->failed, $alone->terminalStatus()]);
        $this->assertSame('Named file not found: /media/gone.srt. It is missing or not a file, or a folder above it is closed to this account.', $alone->terminalMessage());
        $this->assertSame([4, 2, 'completed_with_errors'], [$beside->total, $beside->failed, $beside->terminalStatus()]);
        $this->assertSame(
            'Named files not found: /media/a.srt, /media/b.srt. They are missing or not files, or a folder above them is closed to this account. Completed: 2 checked, 1 changed of 2.',
            $beside->terminalMessage(),
        );
        $this->assertSame($none, $none->failingUnseenFiles());
    }

    /**
     * A run's message is the failure count sentence when files failed and nothing leads or closes
     * the sentence, because the Task Dashboard shows the run's leading failure reason in place of a
     * message that only repeats its counts, and a lead or a note says more than the counts.
     */
    public function testTheMessageIsTheFailureCountSentenceOnlyWhenNothingElseIsSaid(): void
    {
        $failing = new TaskRunSummary(total: 3, evaluated: 1, failed: 2, skipped: 0, changed: 1);
        $words = new \App\Tasks\Execution\Models\TaskResultWording(noun: 'title folder', nouns: 'title folders');

        $this->assertTrue($failing->messageIsFailureCount());
        $this->assertTrue((new TaskRunSummary(total: 3, evaluated: 1, failed: 1, skipped: 1, changed: 1, protectedBy: ['Dr. Who' => 1]))->messageIsFailureCount());
        $this->assertTrue($failing->inWords($words)->messageIsFailureCount());
        $this->assertFalse(new TaskRunSummary(total: 3, evaluated: 1, failed: 2, skipped: 0, changed: 1, closingNote: 'Shorten the name of the folder "Show" by at least 5 characters.')->messageIsFailureCount());
        $this->assertFalse($failing->withClosingLead('Plex could not be read.')->messageIsFailureCount());
        $this->assertFalse($failing->withClosingSentence('2 of 3 files failed.')->messageIsFailureCount());
        $this->assertFalse((new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 1, unseenFiles: ['/media/a.srt']))->failingUnseenFiles()->messageIsFailureCount());
        $this->assertFalse((new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 1))->messageIsFailureCount());
        $this->assertFalse((new TaskRunSummary(total: 3, evaluated: 1, failed: 1, skipped: 0, changed: 0, runTimeLimitReachedSeconds: 60))->messageIsFailureCount());
    }

    public function testTerminalMessageZeroCandidates(): void
    {
        $summary = new TaskRunSummary(total: 0, evaluated: 0, failed: 0, skipped: 0, changed: 0);

        $this->assertStringContainsString('no files were found', $summary->terminalMessage());
    }

    public function testTerminalMessageExplainsWhenInputRulesRejectEveryFile(): void
    {
        $summary = new TaskRunSummary(
            total: 0,
            evaluated: 0,
            failed: 0,
            skipped: 0,
            changed: 0,
            scopeFileCount: 12,
        );

        $this->assertStringContainsString('12 files were found', $summary->terminalMessage());
        $this->assertStringContainsString('none matched', $summary->terminalMessage());
    }

    public function testTerminalMessageDescribesBreakdown(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 3);

        $message = $summary->terminalMessage();
        $this->assertStringContainsString('3 checked', $message);
        $this->assertStringContainsString('3 changed', $message);
    }


    // Deferrals. Work the run was DENIED, not work it declined


    public function testFromProcessStateCarriesTheDeferralSubset(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(3);
        $state->incrementTotalEvaluated();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue, connectionType: 'tdarr');

        $summary = TaskRunSummary::fromProcessState($state);

        self::assertSame(2, $summary->skipped);
        self::assertSame(1, $summary->deferred, 'a deferral is a SUBSET of the skips, not a fourth bucket');
        self::assertSame(['tdarr' => 1], $summary->deferredCauses);
    }

    /**
 * The production defect this exists for: a Sonarr import webhook launches a
 * run against the file it just imported, that file reads as still-being-
 * written, and the only candidate is set aside. The counts (`0 checked,
 * 1 skipped of 1`) are identical to a filter that matched nothing, and the
 * sentence opened with the word "Completed".
 */
    public function testARunThatGotAtNothingBecauseFilesWereBusyDoesNotSaySuccess(): void
    {
        $summary = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, deferred: 1);

        self::assertTrue($summary->accomplishedNothingBecauseFilesWereBusy());

        $message = $summary->terminalMessage();
        self::assertStringNotContainsString('Completed', $message);
        self::assertStringContainsString('Nothing was processed', $message);
        self::assertStringContainsString('Retry it from the task list once it is free.', $message);
        self::assertStringNotContainsString('still being written by something else', $message);
    }

    /**
 * The counterweight that keeps the signal worth reading: an all-skipped run
 * with NO deferrals is a task working correctly. Every file was already
 * processed, or the filter rejected them all. It must stay quiet.
 */
    public function testAnAllSkippedRunWithNoDeferralsIsStillAnOrdinaryCompletion(): void
    {
        $summary = new TaskRunSummary(total: 500, evaluated: 0, failed: 0, skipped: 500, changed: 0);

        self::assertFalse($summary->accomplishedNothingBecauseFilesWereBusy());
        self::assertStringContainsString('Completed', $summary->terminalMessage());
        self::assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
    }

    /**
 * And a run that did its job is not colored by a few deferrals. They are
 * reported as a count inside the skip total they are a subset of.
 */
    public function testARunThatCheckedFilesReportsDeferralsWithoutClaimingItFailed(): void
    {
        $summary = new TaskRunSummary(total: 400, evaluated: 397, failed: 0, skipped: 3, changed: 12, deferred: 3);

        self::assertFalse($summary->accomplishedNothingBecauseFilesWereBusy());

        $message = $summary->terminalMessage();
        self::assertStringContainsString('Completed', $message);
        self::assertStringContainsString('3 skipped (3 deferred)', $message);
    }

    /**
     * The read-only twin of the busy-files case, and the reason it needs its own sentence:
     * a run that was allowed to write none of its files also reports `0 checked, N skipped
     * of N`, which reads as a filter that matched nothing. Unlike a deferral it will read
     * that way again on every retry, so the user has to be told what to change, which the
     * reason each file reports names.
     */
    public function testARunThatWasNotAllowedToWriteAnythingSaysSo(): void
    {
        $summary = new TaskRunSummary(total: 12, evaluated: 0, failed: 0, skipped: 12, changed: 0, readOnly: 12);

        self::assertTrue($summary->accomplishedNothingBecauseTheLibraryIsReadOnly());

        $message = $summary->terminalMessage();
        self::assertStringNotContainsString('Completed', $message);
        self::assertStringContainsString('Nothing was processed', $message);
        self::assertStringContainsString('Tabularr may not write to 12 files', $message);
    }

    /** A run that did its job is not colored by a few read-only skips. */
    public function testARunThatCheckedFilesReportsReadOnlySkipsInsideTheSkipTotal(): void
    {
        $summary = new TaskRunSummary(total: 400, evaluated: 397, failed: 0, skipped: 3, changed: 12, readOnly: 3);

        self::assertFalse($summary->accomplishedNothingBecauseTheLibraryIsReadOnly());

        $message = $summary->terminalMessage();
        self::assertStringContainsString('Completed', $message);
        self::assertStringContainsString('3 skipped (3 read only)', $message);
    }

    /**
     * Both named subsets at once, which a run over two libraries can produce. Neither may
     * become a fourth number, because the resolution triple has to sum to the total.
     */
    public function testDeferralsAndReadOnlySkipsAreBothNamedInsideTheOneSkipCount(): void
    {
        $summary = new TaskRunSummary(
            total: 400,
            evaluated: 395,
            failed: 0,
            skipped: 5,
            changed: 1,
            deferred: 2,
            readOnly: 3,
        );

        self::assertStringContainsString('5 skipped (2 deferred, 3 read only)', $summary->terminalMessage());
    }

    public function testMixedFileUseChecksAreNamedWithoutGuessingWhichProgramModifiedTheFiles(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(3);
        for ($i = 0; $i < 3; $i++) {
            $state->incrementTotalSkipped();
        }
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue, connectionType: 'tdarr');
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue, connectionType: 'tdarr');
        $state->incrementTotalDeferred(FileUseCause::RecentModification);

        $summary = TaskRunSummary::fromProcessState($state);
        self::assertSame(
            'Nothing was processed: 3 files were deferred because other programs may be using them (2 in progress or queued in Tdarr, 1 recently modified). Retry them from the task list once they are free.',
            $summary->terminalMessage(),
        );

        $state->reset();
        self::assertSame([], $state->getDeferredCauses());
    }

    /** Being refused is not an error. Nothing here was attempted, so nothing failed. */
    public function testAReadOnlySkippedRunIsNotReportedAsAnErrorRun(): void
    {
        $summary = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, readOnly: 1);

        self::assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
    }

    /**
     * A run whose every file is outside every library reads as an empty filter without its
     * own sentence, and it reads that way on every retry, so the sentence names the fix.
     */
    public function testARunWhoseFilesAreAllOutsideEveryLibrarySaysSo(): void
    {
        $summary = new TaskRunSummary(total: 864, evaluated: 0, failed: 0, skipped: 864, changed: 0, outsideLibrary: 864);

        self::assertTrue($summary->accomplishedNothingBecauseFilesAreOutsideEveryLibrary());
        self::assertTrue($summary->notable());
        self::assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
        self::assertSame(
            'Nothing was processed: 864 files are outside every library, so they were skipped. Add the folder as a library to process it.',
            $summary->terminalMessage(),
        );
    }

    public function testOneFileOutsideEveryLibraryIsNamedInTheSingular(): void
    {
        $summary = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, outsideLibrary: 1);

        self::assertStringStartsWith(
            'Nothing was processed: 1 file is outside every library, so it was skipped.',
            $summary->terminalMessage(),
        );
    }

    /** A run that checked its library files names the outside ones inside the skip total. */
    public function testARunThatCheckedFilesReportsOutsideSkipsInsideTheSkipTotal(): void
    {
        $summary = new TaskRunSummary(total: 10, evaluated: 8, failed: 0, skipped: 2, changed: 0, outsideLibrary: 2);

        self::assertFalse($summary->accomplishedNothingBecauseFilesAreOutsideEveryLibrary());
        self::assertSame('Completed: 8 checked, 2 skipped (2 outside every library) of 10.', $summary->terminalMessage());
    }

    public function testTheOutsideLibraryCounterIsASubsetOfTheSkips(): void
    {
        $state = new ProcessState();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkippedOutsideLibrary();

        $summary = TaskRunSummary::fromProcessState($state);

        self::assertSame(1, $summary->skipped);
        self::assertSame(1, $summary->outsideLibrary);
    }

    /** The counter rides through the state the same way the deferral counter does. */
    public function testTheReadOnlyCounterIsASubsetOfTheSkips(): void
    {
        $state = new ProcessState();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkippedReadOnly();

        $summary = TaskRunSummary::fromProcessState($state);

        self::assertSame(1, $summary->skipped);
        self::assertSame(1, $summary->readOnly, 'a read-only skip is a SUBSET of the skips, not a fourth bucket');
    }

    /**
 * A deferral is not an error. `CompletedWithErrors` is reserved for items
 * that were attempted and failed; nothing here was attempted.
 */
    public function testADeferredOnlyRunIsNotReportedAsAnErrorRun(): void
    {
        $summary = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, deferred: 1);

        self::assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
    }

    // -- a task that worked out its own sentence -------------------------------

    // The library scan is why. Its stats carry things no counter can express. A
    // directory it could not open, a folder that vanished. And the counts wording it
    // counts wording instead was arithmetically correct and exactly wrong: a whole library
    // the app's uid could not enter closed on "no files were found in the selected
    // location".

    public function testAnExplicitClosingSentenceSupersedesTheCountsWording(): void
    {
        $summary = new TaskRunSummary(
            total          : 0,
            evaluated      : 0,
            failed         : 0,
            skipped        : 0,
            changed        : 0,
            closingSentence: 'Completed, but 1 directory could not be read.',
        );

        // INSTEAD of, never after: the two together would tell the user both that their
        // folder is empty and that nobody looked in it.
        self::assertSame('Completed, but 1 directory could not be read.', $summary->terminalMessage());
        self::assertStringNotContainsString('no files were found', $summary->terminalMessage());
    }

    /** An empty or whitespace sentence is no sentence. Fall back to the counts. */
    public function testABlankClosingSentenceLeavesTheCountsWordingAlone(): void
    {
        $summary = new TaskRunSummary(
            total          : 0,
            evaluated      : 0,
            failed         : 0,
            skipped        : 0,
            changed        : 0,
            closingSentence: '   ',
        );

        self::assertStringContainsString('no files were found', $summary->terminalMessage());
    }

    /**
 * Not a failure and not a no-op. The isFailureOrNoOp trap one level up. Every file
 * the run COULD reach was indexed correctly and no item errored, so the terminal
 * lifecycle stays `completed`; what changes is that the worker closes it at warning
 * level with its message kept.
 */
    public function testAnIncompleteScopeIsStillANormalCompletion(): void
    {
        $summary = new TaskRunSummary(
            total          : 40,
            evaluated      : 40,
            failed         : 0,
            skipped        : 0,
            changed        : 0,
            scopeIncomplete: true,
        );

        self::assertSame(JobLifecycle::Completed, $summary->terminalLifecycle());
        self::assertSame('completed', $summary->terminalStatus());
    }

    /**
 * A scheduled scan that changed nothing records no event. That filter is what keeps
 * ~240 background ticks a day out of the history. A scan that could not read part of
 * the library changed nothing either, and is the one thing the user most needs to
 * find there afterwards.
 */
    public function testAnIncompleteScopeMakesAnOtherwiseIdleRunNotable(): void
    {
        $idle = new TaskRunSummary(total: 40, evaluated: 40, failed: 0, skipped: 0, changed: 0);
        self::assertFalse($idle->notable());

        $incomplete = new TaskRunSummary(
            total          : 40,
            evaluated      : 40,
            failed         : 0,
            skipped        : 0,
            changed        : 0,
            scopeIncomplete: true,
        );
        self::assertTrue($incomplete->notable());
    }

    /** Each independent reason retains an otherwise routine run in event history. */
    #[DataProvider('notableSummaries')]
    public function testIndependentNotableReasons(TaskRunSummary $summary, bool $notable, string $status): void
    {
        self::assertSame($notable, $summary->notable());
        self::assertSame($status, $summary->terminalStatus());
    }

    /** @return array<string, array{TaskRunSummary, bool, string}> */
    public static function notableSummaries(): array
    {
        return [
            'empty' => [new TaskRunSummary(0, 0, 0, 0, 0), false, 'completed'],
            'examined' => [new TaskRunSummary(1, 1, 0, 0, 0), false, 'completed'],
            'matched only' => [new TaskRunSummary(1, 1, 0, 0, 0, matched: 1), false, 'completed'],
            'skipped' => [new TaskRunSummary(1, 0, 0, 1, 0), false, 'completed'],
            'changed' => [new TaskRunSummary(1, 1, 0, 0, 1), true, 'completed'],
            'failed' => [new TaskRunSummary(1, 0, 1, 0, 0), true, 'completed_with_errors'],
            'preview' => [new TaskRunSummary(1, 1, 0, 0, 0, wouldChange: 1), true, 'completed'],
            'busy' => [new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1), true, 'completed'],
            'read only' => [new TaskRunSummary(1, 0, 0, 1, 0, readOnly: 1), true, 'completed'],
            'outside' => [new TaskRunSummary(1, 0, 0, 1, 0, outsideLibrary: 1), true, 'completed'],
            'incomplete scope' => [new TaskRunSummary(1, 1, 0, 0, 0, scopeIncomplete: true), true, 'completed'],
            'deadline' => [new TaskRunSummary(1, 0, 0, 1, 0, runTimeLimitReachedSeconds: 1), true, 'failed'],
        ];
    }

    public function testOptionalCountersDefaultToZero(): void
    {
        $summary = new TaskRunSummary(1, 1, 0, 0, 0);

        self::assertSame([0, 0, 0, 0, 0, 0, 0, 0], [
            $summary->matched, $summary->wouldChange, $summary->scopeFileCount, $summary->deferred,
            $summary->readOnly, $summary->outsideLibrary, $summary->runTimeLimitReachedSeconds, $summary->notReached,
        ]);
    }

    /** The run deadline supersedes custom wording and item failures. */
    public function testDeadlineHasAnExplicitTerminalSentence(): void
    {
        $summary = new TaskRunSummary(
            5,
            2,
            1,
            2,
            0,
            closingSentence: 'Custom completion.',
            runTimeLimitReachedSeconds: 1,
            notReached: 2,
        );

        self::assertSame(JobLifecycle::Failed, $summary->terminalLifecycle());
        self::assertSame('Stopped after 1 second, the time limit per run, after going through 3 of 5 files, before any file was modified.', $summary->terminalMessage());
    }

    /**
     * The time limit's line says what the run did in the task's own words, as a canceled run's line
     * does. It counts every file the run went through, the skipped and the failed ones too, and a
     * failed file is neither checked nor changed.
     */
    #[DataProvider('timeLimitLines')]
    public function testTheTimeLimitLineSaysWhatTheRunDid(TaskRunSummary $summary, string $expected): void
    {
        self::assertSame('Stopped after 1 minute, the time limit per run, ' . $expected, $summary->terminalMessage());
    }

    /** @return iterable<string, array{TaskRunSummary, string}> */
    public static function timeLimitLines(): iterable
    {
        $checks = TaskResultWording::forProfile(TaskResultProfile::Inspection, processedVerb: 'checked');
        $series = TaskResultWording::forProfile(TaskResultProfile::Metadata, 'set', resultWords: ['noun' => 'series', 'nouns' => 'series']);
        $folders = TaskResultWording::forProfile(TaskResultProfile::Mutation, 'removed', resultWords: ['row' => 'folder', 'rows' => 'folders']);
        $run = static fn(int $evaluated, int $failed, int $skipped, int $changed, int $wouldChange = 0, bool $dryRun = false): TaskRunSummary
            => new TaskRunSummary(247, $evaluated, $failed, 247 - $evaluated - $failed, $changed, wouldChange: $wouldChange, runTimeLimitReachedSeconds: 60, notReached: 247 - $evaluated - $failed - $skipped, dryRun: $dryRun);

        yield 'some files changed' => [$run(40, 2, 5, 3), 'after going through 47 of 247 files, and 3 files were modified.'];
        yield 'one file changed' => [$run(40, 2, 5, 1), 'after going through 47 of 247 files, and 1 file was modified.'];
        yield 'no file changed' => [$run(40, 2, 5, 0), 'after going through 47 of 247 files, before any file was modified.'];
        yield 'every file changed' => [$run(47, 0, 0, 47), 'after 47 of 247 files were modified.'];
        yield 'one file, changed' => [$run(1, 0, 0, 1), 'after 1 of 247 files was modified.'];
        yield 'nothing reached' => [$run(0, 0, 0, 0), 'before any file was modified.'];
        yield 'only skipped files' => [$run(0, 0, 47, 0), 'after going through 47 of 247 files, before any file was modified.'];
        yield 'files checked, and some failed' => [$run(40, 2, 5, 0)->inWords($checks), 'after going through 47 of 247 files, and 40 files were checked.'];
        yield 'a check that only failed' => [$run(0, 2, 0, 0)->inWords($checks), 'after going through 2 of 247 files, before any file was checked.'];
        yield 'a check that only skipped' => [$run(0, 0, 47, 0)->inWords($checks), 'after going through 47 of 247 files, before any file was checked.'];
        yield 'every file checked' => [$run(47, 0, 0, 0)->inWords($checks), 'after 47 of 247 files were checked.'];
        yield 'a dry run that found files' => [$run(40, 2, 5, 0, 4, true), 'after going through 47 of 247 files, and it found 4 files that would be modified.'];
        yield 'a dry run that found none' => [$run(40, 2, 5, 0, 0, true), 'after going through 47 of 247 files, before it found any file that would be modified.'];
        yield 'a task with its own noun' => [$run(5, 0, 0, 2)->inWords($series), 'after going through 5 of 247 files, and 2 series were set.'];
        yield 'a task with its own noun whose every file changed' => [$run(5, 0, 0, 5)->inWords($series), 'after going through 5 of 247 files, and 5 series were set.'];
        yield 'a task whose rows are folders' => [$run(47, 0, 0, 3)->inWords($folders), 'after going through 47 of 247 folders, and 3 folders were removed.'];
        yield 'a season run' => [
            new TaskRunSummary(247, 47, 0, 200, 24, runTimeLimitReachedSeconds: 60, notReached: 200, units: new OutcomeTally(['changed' => 2, 'skipped' => 9]), reportUnit: ReportUnit::Season),
            'after going through 47 of 247 files, and 2 seasons were modified.',
        ];
    }

    public function testClosingSentenceTrimsWhitespace(): void
    {
        self::assertSame(
            'Completed with a warning.',
            (new TaskRunSummary(1, 1, 0, 0, 0, closingSentence: '  Completed with a warning.  '))->terminalMessage(),
        );
    }

    /** Singular subsets and plain skips remain readable without invented zero counts. */
    public function testSmallRunMessages(): void
    {
        self::assertSame(
            'Nothing was processed: 1 file was deferred because another program was using it. Retry it from the task list once it is free.',
            (new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1))->terminalMessage(),
        );
        self::assertSame(
            'Nothing was processed, because Tabularr may not write to 1 file.',
            (new TaskRunSummary(1, 0, 0, 1, 0, readOnly: 1))->terminalMessage(),
        );
        self::assertSame(
            "Completed: 1 file was found, but none matched this task's input rules.",
            (new TaskRunSummary(0, 0, 0, 0, 0, scopeFileCount: 1))->terminalMessage(),
        );
        self::assertSame('Completed: 1 checked of 1.', (new TaskRunSummary(1, 1, 0, 0, 0))->terminalMessage());
        self::assertSame('Completed: 1 checked, 2 skipped of 3.', (new TaskRunSummary(3, 1, 0, 2, 0))->terminalMessage());
        self::assertSame(
            'Completed: 1 checked, 1 skipped (1 deferred: 1 recently modified) of 2.',
            (new TaskRunSummary(2, 1, 0, 1, 0, deferred: 1, deferredCauses: ['recent_modification' => 1]))->terminalMessage(),
        );
    }

    /**
     * A run whose files Tabularr may not write names the reason each file reports, which is a
     * library folder Tabularr cannot write to as often as the Library Access setting, rather than
     * blaming the setting for a fault the person has to fix.
     */
    public function testARunThatMayNotWriteItsFilesNamesTheReasonTheFilesReport(): void
    {
        $notWritable = 'Tabularr cannot write to /srv/lib/Anime: Permission denied. Fix the ownership and permissions, or mark this library read only in Settings → Libraries.';
        $state = new ProcessState();
        $state->setTotalItems(2);
        foreach ([1, 2] as $ignored) {
            $state->incrementTotalSkipped();
            $state->incrementTotalSkippedReadOnly($notWritable);
        }
        self::assertSame(
            'Nothing was processed, because Tabularr may not write to 2 files. ' . $notWritable,
            TaskRunSummary::fromProcessState($state)->terminalMessage(),
        );

        $global = 'Library Access is read only. Change it in Settings → General to allow file changes.';
        self::assertSame(
            'Nothing was processed, because Tabularr may not write to 1 file. ' . $global,
            (new TaskRunSummary(1, 0, 0, 1, 0, readOnly: 1, readOnlyReasons: [$global => 1]))->terminalMessage(),
        );
        self::assertSame(
            'Nothing was processed, because Tabularr may not write to 3 files. The row of each file in this run says why.',
            (new TaskRunSummary(3, 0, 0, 3, 0, readOnly: 3, readOnlyReasons: [$global => 1, $notWritable => 2]))->terminalMessage(),
        );
        self::assertSame(
            'Nothing was processed, because Tabularr may not write to 1 file. A reason without its period.',
            (new TaskRunSummary(1, 0, 0, 1, 0, readOnly: 1, readOnlyReasons: ['A reason without its period' => 1]))->terminalMessage(),
        );
    }

    public function testDeferredAdviceFollowsWhetherTheRunRepeats(): void
    {
        foreach ([false, true] as $repeats) {
            $summary = new TaskRunSummary(5, 0, 0, 5, 0, deferred: 5, deferredCauses: ['tdarr' => 5], repeatsAutomatically: $repeats);
            self::assertSame(
                'Nothing was processed: 5 files were deferred because they are in progress or queued in Tdarr. '
                . ($repeats ? 'The next scheduled run retries them.' : 'Retry them from the task list once they are free.'),
                $summary->terminalMessage(),
            );
        }
        $summary = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['incomplete_tail' => 1]);
        self::assertSame('Nothing was processed: 1 file was deferred because it has an incomplete media tail. Retry it from the task list once it is free.', $summary->terminalMessage());
        $summary = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['recent_modification' => 1], repeatsAutomatically: true);
        self::assertSame('Nothing was processed: 1 file was deferred because it is recently modified. The next scheduled run retries it.', $summary->terminalMessage());
    }

    /** A task that queued its deferred files again by itself says that Tabularr tries them again, and asks nothing of the person. */
    public function testARunThatQueuedItsDeferredFilesAgainSaysTabularrTriesThemAgain(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(451);
        for ($i = 0; $i < 451; $i++) {
            $state->incrementTotalSkipped();
            $state->incrementTotalDeferred(FileUseCause::ProcessingQueue);
        }
        $state->markDeferredRetried();

        self::assertSame(
            'Nothing was processed: 451 files were deferred because they are reported in use. Tabularr tries them again by itself once they are free.',
            TaskRunSummary::fromProcessState($state)->terminalMessage(),
        );
        self::assertSame(
            'Nothing was processed: 1 file was deferred because it is reported in use. Tabularr tries it again by itself once it is free.',
            (new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['processing_queue' => 1], repeatsAutomatically: true, deferredRetried: true))->terminalMessage(),
        );
    }

    /** The note a task closes with follows the sentence of a run whose every file was busy, as it follows every other. */
    public function testARunWhoseEveryFileWasBusyEndsWithItsClosingNote(): void
    {
        $summary = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['processing_queue' => 1], deferredRetried: true, closingNote: 'The Voice (2011) waits for S26E07, which Tdarr has staged to replace.');

        self::assertSame(
            'Nothing was processed: 1 file was deferred because it is reported in use. Tabularr tries it again by itself once it is free. The Voice (2011) waits for S26E07, which Tdarr has staged to replace.',
            $summary->terminalMessage(),
        );
    }

    /**
     * A run whose search listed no file still ends with the note its task closes with, because a
     * finder whose search cannot see some files says so there, and without it the run reads as if
     * every file was checked.
     */
    public function testARunThatListedNoFileEndsWithItsClosingNote(): void
    {
        $note = '3 HEVC videos were not checked, because MediaInfo does not say whether an HEVC video is interlaced.';

        self::assertSame(
            "Completed: 12 files were found, but none matched this task's input rules. " . $note,
            (new TaskRunSummary(0, 0, 0, 0, 0, scopeFileCount: 12, closingNote: $note))->terminalMessage(),
        );
        self::assertSame(
            'Completed: no files were found in the selected location. ' . $note,
            (new TaskRunSummary(0, 0, 0, 0, 0, closingNote: $note))->terminalMessage(),
        );
        self::assertSame('Completed: no files were found in the selected location.', (new TaskRunSummary(0, 0, 0, 0, 0))->terminalMessage());
    }

    /** A file that waits for its Detailed MediaInfo is free, so the line never says a program uses it. */
    public function testARunWhoseFilesAllWaitForDetailedMediaInfoSaysSo(): void
    {
        $one = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['detailed_mediainfo' => 1]);
        self::assertSame(NameMark::fromStars('Nothing was processed: 1 file waits for its *Detailed MediaInfo*. The row of the file in this run says what to do.'), $one->terminalMessage());
        $many = new TaskRunSummary(1200, 0, 0, 1200, 0, deferred: 1200, deferredCauses: ['detailed_mediainfo' => 1200], repeatsAutomatically: true);
        self::assertSame(NameMark::fromStars('Nothing was processed: 1,200 files wait for their *Detailed MediaInfo*. The row of each file in this run says what to do.'), $many->terminalMessage());
        $mixed = new TaskRunSummary(3, 1, 0, 2, 0, deferred: 2, deferredCauses: ['detailed_mediainfo' => 2]);
        self::assertSame(NameMark::fromStars('Completed: 1 checked, 2 skipped (2 deferred: 2 waiting for *Detailed MediaInfo*) of 3.'), $mixed->terminalMessage());
    }

    /** 762 3: a file whose bitrate waits for the read of the program that wrote its statistics tags is free too. */
    public function testARunWhoseFilesAllWaitForTheWriterOfTheirTagsSaysSo(): void
    {
        $one = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['statistics_writer' => 1]);
        self::assertSame('Nothing was processed: 1 file waits for Tabularr to read which program wrote its statistics tags. The row of the file in this run says what to do.', $one->terminalMessage());
        $many = new TaskRunSummary(50199, 0, 0, 50199, 0, deferred: 50199, deferredCauses: ['statistics_writer' => 50199]);
        self::assertSame('Nothing was processed: 50,199 files wait for Tabularr to read which program wrote their statistics tags. The row of each file in this run says what to do.', $many->terminalMessage());
        $mixed = new TaskRunSummary(3, 1, 0, 2, 0, deferred: 2, deferredCauses: ['statistics_writer' => 2]);
        self::assertSame('Completed: 1 checked, 2 skipped (2 deferred: 2 waiting for Tabularr to read which program wrote their statistics tags) of 3.', $mixed->terminalMessage());
    }

    public function testEveryCauseHasACompleteExplanationIncludingLargeCounts(): void
    {
        foreach ([
            'processing_queue' => 'they are reported in use',
            'encoder_sibling' => 'they are flagged by an encoder temp file',
            'incomplete_tail' => 'they have an incomplete media tail',
            'recent_modification' => 'they are recently modified',
            'other' => 'they are reported in use',
        ] as $cause => $explanation) {
            $summary = new TaskRunSummary(5000, 0, 0, 5000, 0, deferred: 5000, deferredCauses: [$cause => 5000]);
            self::assertSame('Nothing was processed: 5,000 files were deferred because ' . $explanation . '. Retry them from the task list once they are free.', $summary->terminalMessage());
        }
    }

    /** A run that changed nothing because its files are protected names the policies, and is no plain success. */
    public function testARunOfProtectedFilesNamesThePolicies(): void
    {
        $one = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, protectedBy: ['Keep it' => 1]);
        self::assertSame('Nothing was processed: 1 file is protected by the safety policy "Keep it", so it was skipped.', $one->terminalMessage());
        self::assertTrue($one->notable());

        $two = new TaskRunSummary(total: 5, evaluated: 0, failed: 0, skipped: 5, changed: 0, protectedBy: ['Keep it' => 2, 'Archive' => 3]);
        self::assertSame('Nothing was processed: 5 files are protected by the safety policies "Keep it" and "Archive", so they were skipped.', $two->terminalMessage());

        $three = new TaskRunSummary(total: 3, evaluated: 0, failed: 0, skipped: 3, changed: 0, protectedBy: ['A' => 1, 'B' => 1, 'C' => 1]);
        self::assertStringContainsString('the safety policies "A", "B", and "C"', $three->terminalMessage());
    }

    /**
     * The closing sentence counts the blocked files apart from the skipped and the checked ones,
     * as the task monitor's Blocked, Skipped, and Unchanged tabs do, so the sentence above the tabs
     * and the tabs name the same numbers. A read-only refusal is blocked too.
     */
    public function testBlockedFilesAreCountedApartAsTheMonitorsTabsCountThem(): void
    {
        $split = new TaskRunSummary(total: 2, evaluated: 0, failed: 0, skipped: 2, changed: 0, blockedSkipped: 2);
        self::assertSame('Completed: 0 checked, 2 blocked of 2.', $split->terminalMessage());

        $mixed = new TaskRunSummary(total: 10, evaluated: 5, failed: 0, skipped: 5, changed: 2, deferred: 1, readOnly: 1, blockedSkipped: 3, blockedChecked: 1);
        self::assertSame('Completed: 4 checked, 2 changed, 2 skipped (1 deferred), 4 blocked (1 read only) of 10.', $mixed->terminalMessage());

        $outside = new TaskRunSummary(total: 5, evaluated: 3, failed: 0, skipped: 2, changed: 0, outsideLibrary: 2, blockedSkipped: 2);
        self::assertSame('Completed: 3 checked, 2 blocked (2 outside every library) of 5.', $outside->terminalMessage());

        $failing = new TaskRunSummary(total: 4, evaluated: 1, failed: 1, skipped: 2, changed: 1, blockedSkipped: 2);
        self::assertSame('1 of 4 files failed, 1 was checked, 1 changed, and 2 were blocked.', $failing->terminalMessage());
    }

    /**
     * A task that reports by title counts its titles in its own noun, and says what happened to its
     * blocked titles in its own words, so Lock Titles and Summaries in Media Servers reads "4 of 961
     * series and movies failed and 957 were left unchanged." rather than counting their files.
     */
    public function testATaskThatReportsByTitleCountsItsTitlesInItsOwnWords(): void
    {
        $words = new TaskResultWording(noun: 'series or movie', nouns: 'series and movies', blocked: 'left unchanged');
        $titles = static fn(int $failed, int $changed, int $blocked): OutcomeTally => (new OutcomeTally())
            ->plus(TaskMonitorTab::Failed, $failed)->plus(TaskMonitorTab::Changed, $changed)->plus(TaskMonitorTab::Blocked, $blocked);

        $failing = new TaskRunSummary(total: 5000, evaluated: 0, failed: 20, skipped: 4980, changed: 0, blockedSkipped: 4980, units: $titles(4, 0, 957), reportUnit: ReportUnit::Title)->inWords($words);
        self::assertSame('4 of 961 series and movies failed and 957 were left unchanged.', $failing->terminalMessage());
        self::assertTrue($failing->messageIsFailureCount());

        $completed = new TaskRunSummary(total: 30, evaluated: 10, failed: 0, skipped: 20, changed: 10, blockedSkipped: 20, units: $titles(0, 1, 2), reportUnit: ReportUnit::Title)->inWords($words);
        self::assertSame('Completed: 1 series or movie checked, 1 changed, 2 left unchanged.', $completed->terminalMessage());

        // A run that left every title as it was says so alone, with no "0 checked" before it.
        $untouched = new TaskRunSummary(total: 9000, evaluated: 0, failed: 0, skipped: 9000, changed: 0, blockedSkipped: 9000, units: $titles(0, 0, 961), reportUnit: ReportUnit::Title)->inWords($words);
        self::assertSame('Completed: 961 series and movies left unchanged.', $untouched->terminalMessage());

        // A task that names only what happened to its blocked rows still counts files.
        $rescan = new TaskRunSummary(total: 18, evaluated: 14, failed: 0, skipped: 4, changed: 0, blockedSkipped: 4)->inWords(new TaskResultWording(blocked: 'not rescanned'));
        self::assertSame('Completed: 14 files checked, 4 not rescanned.', $rescan->terminalMessage());

        $plain = new TaskRunSummary(total: 4, evaluated: 1, failed: 1, skipped: 2, changed: 1, blockedSkipped: 2);
        self::assertSame('1 of 4 files failed, 1 was checked, 1 changed, and 2 were blocked.', $plain->inWords(new TaskResultWording())->terminalMessage());
    }

    /**
     * A title run of a task with its own noun names it in the first count, so its closing line reads
     * as a sentence: "4 title folders checked, 4 changed." rather than "of 4 title folders, 4 were
     * checked and 4 changed.", and a run that blocked every title says so alone.
     */
    public function testATitleFolderRunReadsAsASentence(): void
    {
        $words = new TaskResultWording(changed: 'renamed', noun: 'title folder', nouns: 'title folders');
        $renamed = new TaskRunSummary(total: 142, evaluated: 142, failed: 0, skipped: 0, changed: 142, units: (new OutcomeTally())->plus(TaskMonitorTab::Changed, 4), reportUnit: ReportUnit::Title)->inWords($words);
        self::assertSame('Completed: 4 title folders checked, 4 changed.', $renamed->terminalMessage());

        $blocked = new TaskRunSummary(total: 30300, evaluated: 0, failed: 0, skipped: 30300, changed: 0, blockedSkipped: 30300, units: (new OutcomeTally())->plus(TaskMonitorTab::Blocked, 1100), reportUnit: ReportUnit::Title)->inWords($words);
        self::assertSame('Completed: 1,100 title folders blocked.', $blocked->terminalMessage());
        self::assertSame('1,100 title folders blocked.', $blocked->countedInWords());
    }

    /** A title run with no title folder noun counts in titles, and its titles never reached count as skipped. */
    public function testATitleRunWithNoNounCountsTitles(): void
    {
        $units = (new OutcomeTally())->plus(TaskMonitorTab::Changed, 2)->plus(null, 1);
        $summary = new TaskRunSummary(total: 40, evaluated: 30, failed: 0, skipped: 10, changed: 30, units: $units, reportUnit: ReportUnit::Title)->inWords(new TaskResultWording());

        self::assertSame('Completed: 2 titles checked, 2 changed, 1 skipped.', $summary->terminalMessage());
        self::assertSame(40, $summary->total, 'The run keeps its file counts.');
    }

    /** The rest of a run goes on, and its counts say how many files each policy kept. */
    public function testProtectedFilesAreCountedInsideTheSkips(): void
    {
        $summary = new TaskRunSummary(total: 10, evaluated: 7, failed: 0, skipped: 3, changed: 2, readOnly: 1, protectedBy: ['Keep it' => 2]);
        self::assertSame('Completed: 7 checked, 2 changed, 3 skipped (1 read only, 2 protected by "Keep it") of 10.', $summary->terminalMessage());
    }

    /** A run that passes over files whose new version waits says so, with the task that made it. */
    public function testFilesWhoseOutputWaitsAreNamedInsideTheSkips(): void
    {
        $summary = new TaskRunSummary(total: 6, evaluated: 2, failed: 0, skipped: 4, changed: 2, waitingInStagedFiles: ['Convert to MKV' => 3, '' => 1]);

        self::assertSame('Completed: 2 checked, 2 changed, 4 skipped (3 with outputs of Convert to MKV waiting in Staged Files, 1 with an output waiting in Staged Files) of 6.', NameMark::plain($summary->terminalMessage()));
    }

    /** A run's progress push carries no counts before the run knows its files, and never a negative one. */
    public function testProgressCountsWaitForTheRunsFiles(): void
    {
        self::assertNull(new TaskRunSummary(total: 0, evaluated: 0, failed: 0, skipped: 0, changed: 0)->progressCounts(), 'no-files-yet');
        self::assertSame(
            ['done' => 0, 'whole' => 5, 'evaluated' => 0, 'failed' => 0, 'skipped' => 0, 'changed' => 0, 'matched' => 0, 'would_change' => 0],
            new TaskRunSummary(total: 5, evaluated: -1, failed: -2, skipped: -3, changed: -4, matched: -5, wouldChange: -6)->progressCounts(),
            'never-negative',
        );
    }

    /**
     * A title run whose title changed one file and deferred another ends that title deferred,
     * because a unit's tab is the worst of its files', so its line counts the titles that changed
     * beside the files deferred rather than say that nothing was processed.
     */
    public function testATitleRunThatChangedATitleAndDeferredAFileCountsBoth(): void
    {
        $one = new TaskRunSummary(2, 1, 0, 1, 1, deferred: 1, deferredCauses: ['recent_modification' => 1], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred)->plusAlsoChanged(), reportUnit: ReportUnit::Title);
        self::assertSame('1 title changed; 1 file deferred because it is recently modified. Retry it from the task list once it is free.', $one->terminalMessage());

        $many = new TaskRunSummary(9, 5, 0, 4, 5, deferred: 4, deferredCauses: ['recent_modification' => 4], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred, 3)->plusAlsoChanged(3), reportUnit: ReportUnit::Title, repeatsAutomatically: true);
        self::assertSame('3 titles changed; 4 files deferred because they are recently modified. The next scheduled run retries them.', $many->terminalMessage());

        $waiting = new TaskRunSummary(2, 1, 0, 1, 1, deferred: 1, deferredCauses: [FileUseCause::DetailedMediaInfo->value => 1], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred)->plusAlsoChanged(), reportUnit: ReportUnit::Season);
        self::assertSame(NameMark::fromStars('1 season changed; 1 file waits for its *Detailed MediaInfo*. The row of the file in this run says what to do.'), $waiting->terminalMessage());
    }

    public function testATitleRunThatChangedNothingStillSaysNothingWasProcessed(): void
    {
        $summary = new TaskRunSummary(1, 0, 0, 1, 0, deferred: 1, deferredCauses: ['recent_modification' => 1], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred), reportUnit: ReportUnit::Title);

        self::assertSame('Nothing was processed: 1 file was deferred because it is recently modified. Retry it from the task list once it is free.', $summary->terminalMessage());
    }

    /**
     * A title or season run in which nothing changed and every title was deferred counts the
     * files deferred, as the line of a run that changed a title does, because Retry Deferred
     * retries files, so two titles that deferred five files read "5 files", never "2 files".
     */
    public function testATitleRunThatChangedNothingCountsTheFilesDeferredNotTheTitles(): void
    {
        $many = new TaskRunSummary(5, 0, 0, 5, 0, deferred: 5, deferredCauses: ['recent_modification' => 5], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred, 2), reportUnit: ReportUnit::Title);
        self::assertSame('Nothing was processed: 5 files were deferred because they are recently modified. Retry them from the task list once they are free.', $many->terminalMessage());

        $oneFileOfTwoSeasons = new TaskRunSummary(3, 0, 0, 3, 0, deferred: 1, deferredCauses: ['recent_modification' => 1], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred)->plus(TaskMonitorTab::Skipped), reportUnit: ReportUnit::Season, repeatsAutomatically: true);
        self::assertSame('Nothing was processed: 1 file was deferred because it is recently modified. The next scheduled run retries it.', $oneFileOfTwoSeasons->terminalMessage());

        $oneTitleOfThreeFiles = new TaskRunSummary(3, 0, 0, 3, 0, deferred: 3, deferredCauses: ['recent_modification' => 3], units: (new OutcomeTally())->plus(TaskMonitorTab::Deferred), reportUnit: ReportUnit::Title);
        self::assertSame('Nothing was processed: 3 files were deferred because they are recently modified. Retry them from the task list once they are free.', $oneTitleOfThreeFiles->terminalMessage());
    }

    public function testTheTitlesThatChangedComeFromTheRunsState(): void
    {
        $state = new ProcessState();
        $state->setUnits(ReportUnit::Title, (new OutcomeTally())->plus(TaskMonitorTab::Deferred, 2)->plusAlsoChanged(2));

        self::assertSame(2, TaskRunSummary::fromProcessState($state)->units?->alsoChanged);
    }

    /**
     * A run whose only problem is a connection the monitor holds unavailable says so, because
     * Settings → Status names that connection in a row of its own. A failed file counts with it only
     * when the connection is why it failed.
     */
    #[DataProvider('problemsOfARun')]
    public function testARunSaysWhenAnUnavailableConnectionIsItsOnlyProblem(TaskRunSummary $summary, ?FailureCause $cause): void
    {
        self::assertSame('completed_with_errors', $summary->terminalStatus());
        self::assertSame($cause, TaskTerminalVerdict::fromOutcome($summary)->cause);
    }

    /** @return iterable<string, array{TaskRunSummary, FailureCause|null}> */
    public static function problemsOfARun(): iterable
    {
        $run = static fn(int $failed, int $for, bool $incomplete = false): TaskRunSummary => new TaskRunSummary(5, 5 - $failed, $failed, 0, 1, scopeIncomplete: $incomplete, failedForConnections: $for);
        $lead = 'Lab Sonarr was left out.';
        $held = new OnlyConnectionOutages();
        yield 'an unavailable connection alone' => [$run(0, 0)->withClosingLead($lead, $held), FailureCause::UnavailableConnection];
        yield 'files that failed because of it' => [$run(2, 2)->withClosingLead($lead, $held), FailureCause::UnavailableConnection];
        yield 'a file that failed for another reason' => [$run(2, 1)->withClosingLead($lead, $held), null];
        yield 'a connection the monitor does not hold' => [$run(0, 0)->withClosingLead($lead), null];
        yield 'a connection the monitor has not found down yet' => [$run(0, 0)->withClosingLead($lead, new OnlyConnectionOutages([new UnreadConnection('sonarr', 'print', '2026-12-10 16:46:39')])), null];
        yield 'one of each' => [$run(0, 0)->withClosingLead($lead)->withClosingLead('Lab Plex was left out.', $held), null];
        yield 'two unavailable connections' => [$run(0, 0)->withClosingLead($lead, $held)->withClosingLead('Lab Plex was left out.', $held), FailureCause::UnavailableConnection];
        yield 'a folder that could not be read' => [$run(0, 0, true)->withClosingLead($lead, $held), null];
        yield 'a failed file and no connection' => [$run(1, 0), null];
    }
}
