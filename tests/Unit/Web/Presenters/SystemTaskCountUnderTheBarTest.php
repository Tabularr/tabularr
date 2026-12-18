<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\TaskResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A system task's count reads under its results bar in a user task's words, and the line under
 * the task's name leaves it out, so the two kinds of task share one layout on the Task Dashboard.
 */
final class SystemTaskCountUnderTheBarTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{SystemTaskCount, list<string>, string}> */
    public static function counts(): iterable
    {
        yield 'a part of the whole names the whole once' => [
            new SystemTaskCount(1, 12, 'title', 'titles', 'changed'),
            ['1 of 12 titles changed'],
            '1 of 12 titles changed.',
        ];
        yield 'a part that is the whole collapses, as a user task does' => [
            SystemTaskCount::all(32, 'poster', 'posters', 'saved'),
            ['32 posters saved'],
            '32 posters saved.',
        ];
        yield 'a run that changed nothing says what it checked and that nothing was needed' => [
            new SystemTaskCount(0, 7, 'connection', 'connections', 'changed'),
            ['7 connections checked', 'No changes needed'],
            '7 connections checked; no changes needed.',
        ];
        yield 'a run with nothing to count shows what a user task shows' => [
            new SystemTaskCount(0, 0, 'title', 'titles', 'changed'),
            ['No changes needed'],
            'No changes needed.',
        ];
        yield 'a failure is a count beside the part' => [
            new SystemTaskCount(3, 12, 'title', 'titles', 'changed', failed: 2),
            ['3 of 12 titles changed', '2 failed'],
            '3 of 12 titles changed; 2 failed.',
        ];
        yield 'a run whose every item failed names what failed' => [
            new SystemTaskCount(0, 2, 'connection', 'connections', 'read', failed: 2),
            ['2 connections failed'],
            '2 connections failed.',
        ];
        // A library scan counts its new files apart from the files it changed in other ways.
        yield 'new files read as added' => [
            new SystemTaskCount(3181, 3181, 'file', 'files', 'changed', added: 3181),
            ['3,181 files added'],
            '3,181 files added.',
        ];
        yield 'a run that adds and changes reads both' => [
            new SystemTaskCount(8, 3181, 'file', 'files', 'changed', added: 3),
            ['3 of 3,181 files added', '5 changed'],
            '3 of 3,181 files added; 5 changed.',
        ];
        yield 'a run that adds nothing reads as one that only changes' => [
            new SystemTaskCount(5, 3181, 'file', 'files', 'changed', added: 0),
            ['5 of 3,181 files changed'],
            '5 of 3,181 files changed.',
        ];
        yield 'one item reads in the singular' => [
            SystemTaskCount::all(1, 'poster', 'posters', 'saved'),
            ['1 poster saved'],
            '1 poster saved.',
        ];
    }

    /** @param list<string> $bar */
    #[DataProvider('counts')]
    public function testTheBarAndTheClosingMessageWordTheCountAsAUserTaskDoes(SystemTaskCount $count, array $bar, string $sentence): void
    {
        $job = $this->finished($count);

        self::assertSame($bar, (new TaskResultPresenter())->summaryPartsForJob($job, TaskResultProfile::System, $count->wording()));
        self::assertSame($sentence, $count->sentence());
    }

    public function testTheLineUnderTheNameLeavesOutTheCountTheBarShows(): void
    {
        $count = new SystemTaskCount(1, 12, 'title', 'titles', 'changed');
        $outcome = new SystemTaskOutcome('Plex did not answer, so the next run asks it again.', count: $count);
        $job = $this->finished($count, $outcome->terminalMessage());

        self::assertSame('Plex did not answer, so the next run asks it again. 1 of 12 titles changed.', $outcome->terminalMessage());
        self::assertSame(
            'Plex did not answer, so the next run asks it again.',
            (new TaskResultPresenter())->lineWithoutCount($job, TaskResultProfile::System, $count->wording(), $outcome->terminalMessage()),
        );
    }

    public function testTheLineLeavesOutACountOfAddedFiles(): void
    {
        $count = new SystemTaskCount(8, 3181, 'file', 'files', 'changed', added: 3);
        $outcome = new SystemTaskOutcome('Plex did not answer.', count: $count);

        self::assertSame('Plex did not answer. 3 of 3,181 files added; 5 changed.', $outcome->terminalMessage());
        self::assertSame('Plex did not answer.', (new TaskResultPresenter())->lineWithoutCount($this->finished($count, $outcome->terminalMessage()), TaskResultProfile::System, $count->wording(), $outcome->terminalMessage()));
    }

    public function testALineThatSaidOnlyTheCountGoesAway(): void
    {
        $count = SystemTaskCount::all(32, 'poster', 'posters', 'saved');
        $outcome = new SystemTaskOutcome('', count: $count);

        self::assertSame('32 posters saved.', $outcome->terminalMessage());
        self::assertSame('', (new TaskResultPresenter())->lineWithoutCount($this->finished($count, $outcome->terminalMessage()), TaskResultProfile::System, $count->wording(), $outcome->terminalMessage()));
    }

    public function testARunningSystemTaskShowsItsProgressAsARunningUserTaskDoes(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'save-posters', 'status' => 'running', 'result_total' => 12, 'result_evaluated' => 3]));

        self::assertSame(['3 of 12 checked'], (new TaskResultPresenter())->summaryPartsForJob($job, TaskResultProfile::System, TaskResultWording::forProfile(TaskResultProfile::System)));
    }

    public function testARunningSystemTaskThatKnowsNoWholeReadsRunning(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'backup', 'status' => 'running']));

        self::assertSame(['Running…'], (new TaskResultPresenter())->summaryPartsForJob($job, TaskResultProfile::System, TaskResultWording::forProfile(TaskResultProfile::System)));
    }

    /**
     * A run that finished before system tasks counted stored the System profile's words, which name
     * no noun, so it reads as it did: Completed under the bar and its whole sentence under its name.
     */
    public function testARunThatFinishedBeforeSystemTasksCountedReadsAsItDid(): void
    {
        $line = 'Completed: 12 checked, 1 changed of 12.';
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'scan-all', 'status' => 'completed', 'result_total' => 12, 'result_evaluated' => 12, 'result_changed' => 1, 'latest_log_line' => $line]));
        $wording = TaskResultWording::forProfile(TaskResultProfile::System);
        $presenter = new TaskResultPresenter();

        self::assertSame(['Completed'], $presenter->summaryPartsForJob($job, TaskResultProfile::System, $wording));
        self::assertSame($line, $presenter->lineWithoutCount($job, TaskResultProfile::System, $wording, $line));
    }

    public function testASystemTaskWithNoCountKeepsItsSentence(): void
    {
        $outcome = new SystemTaskOutcome('Backed up the database to tabularr-2026-12-17.db.');

        self::assertSame('Backed up the database to tabularr-2026-12-17.db.', $outcome->terminalMessage());
    }

    private function finished(SystemTaskCount $count, string $line = ''): TaskJob
    {
        $whole = $count->storedWhole();

        return self::assertSucceeded(TaskJob::fromRow([
            'id'               => 1,
            'task_key'         => 'system',
            'status'           => $count->failed > 0 ? 'completed_with_errors' : 'completed',
            'result_total'     => $whole,
            'result_evaluated' => $whole - $count->failed,
            'result_failed'    => $count->failed,
            'result_changed'   => $count->part,
            'result_matched'   => $count->added,
            'latest_log_line'  => $line,
        ]));
    }
}
