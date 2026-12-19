<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Batch\Processors\ReportUnitTracker;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Execution\History\JobReportUnitRepository;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskMonitorTab;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A title whose files a run deferred says on its row what holds it, which the report of its first
 * deferred file tells, unless the task gave the title a report of its own.
 */
#[CoversClass(ReportUnitTracker::class)]
final class ReportUnitTrackerTest extends TestCase
{
    private const string VIDEO = '/media/Movies/Castle in the Sky (1986)/Castle in the Sky (1986).mkv';
    private const string SUBTITLE = '/media/Movies/Castle in the Sky (1986)/Castle in the Sky (1986).en.srt';

    /** @var list<array{state: ReportUnitState, report: ?string}> */
    private array $written = [];

    public function testATitleDeferredByACheckNamesTheFileAndWhatTheCheckFound(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: modified 599 seconds ahead of this server\'s clock, so it is taken as still being written (mtime)')
            ->withCode(FileUseCheckReport::code(FileUseCause::RecentModification)));
        $tracker->settle(self::VIDEO, TaskMonitorTab::Skipped);

        $report = $this->lastReport();
        self::assertSame(ReportUnitState::Deferred, $this->last()['state']);
        self::assertSame('Deferred: Castle in the Sky (1986).en.srt is in use, because it was modified 599 seconds ahead of this server\'s clock, so it is taken as still being written.', $report?->summary);
        self::assertStringStartsWith('Check Modification Time found the file in use.', FileUseCheckReport::tooltip($report));
    }

    /** A check whose reason is a whole clause, such as a media server that plays the file, joins the file with "because" too. */
    public function testATitleDeferredByAPlayingServerJoinsTheFileAndTheReasonInOneSentence(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: Plex is playing it')
            ->withCode(FileUseCheckReport::code(FileUseCause::Playback)));
        $tracker->settle(self::VIDEO, TaskMonitorTab::Skipped);

        self::assertSame('Deferred: Castle in the Sky (1986).en.srt is in use, because Plex is playing it.', $this->lastReport()?->summary);
    }

    public function testATitleDeferredForAnotherReasonKeepsTheFilesOwnSentence(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::VIDEO, TaskMonitorTab::Deferred, FileReport::summary('Deferred: another task is moving the title folder'));
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: another task is moving the title folder'));

        self::assertSame('Deferred: another task is moving the title folder', $this->lastReport()?->summary);
    }

    public function testTheTasksOwnReportForTheTitleStands(): void
    {
        $tracker = $this->tracker();
        $tracker->report(self::VIDEO, FileReport::summary('Deferred: the title folder waits for Castle in the Sky (1986).en.srt'));
        $tracker->settle(self::VIDEO, TaskMonitorTab::Deferred, FileReport::summary('Deferred: recently modified')->withCode(FileUseCheckReport::code(FileUseCause::RecentModification)));
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred);

        self::assertSame('Deferred: the title folder waits for Castle in the Sky (1986).en.srt', $this->lastReport()?->summary);
    }

    public function testATitleThatEndsOtherwiseTakesNoDeferralAsItsReport(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: recently modified')->withCode(FileUseCheckReport::code(FileUseCause::RecentModification)));
        $tracker->settle(self::VIDEO, TaskMonitorTab::Failed);

        self::assertSame(ReportUnitState::Failed, $this->last()['state']);
        self::assertNull($this->lastReport());
    }

    /** A title that changed one file and deferred another ends deferred, and still counts as a title that changed. */
    public function testATitleThatChangedAFileCountsAsChangedWhateverTabItEndsIn(): void
    {
        $tracker = $this->tracker();
        self::assertSame(0, $tracker->tally()->alsoChanged);
        $tracker->settle(self::VIDEO, TaskMonitorTab::Changed);
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: recently modified'));

        self::assertSame(ReportUnitState::Deferred, $this->last()['state']);
        self::assertSame(1, $tracker->tally()->of(TaskMonitorTab::Deferred));
        self::assertSame(1, $tracker->tally()->alsoChanged);
        self::assertSame(1, $tracker->tally()->changedUnits());
    }

    public function testATitleThatChangedNothingIsNotCounted(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::VIDEO, TaskMonitorTab::Unchanged);
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Deferred, FileReport::summary('Deferred: recently modified'));

        self::assertSame(0, $tracker->tally()->alsoChanged);
    }

    public function testATitleThatChangedEveryFileCountsOnceInTheChangedTab(): void
    {
        $tracker = $this->tracker();
        $tracker->settle(self::VIDEO, TaskMonitorTab::Changed);
        $tracker->settle(self::SUBTITLE, TaskMonitorTab::Changed);

        self::assertSame(1, $tracker->tally()->of(TaskMonitorTab::Changed));
        self::assertSame(0, $tracker->tally()->alsoChanged);
        self::assertSame(1, $tracker->tally()->changedUnits());
    }

    private function tracker(): ReportUnitTracker
    {
        $repository = $this->createStub(JobReportUnitRepository::class);
        $repository->method('writeUnit')->willReturnCallback(function (int $jobId, int $unitId, ReportUnitState $state, OutcomeTally $files, ?string $reportJson = null): Result {
            $this->written[] = ['state' => $state, 'report' => $reportJson];

            return Result::success('Unit written.');
        });
        $repository->method('refreshJobCounts')->willReturn(Result::success('Counted.'));

        return new ReportUnitTracker([self::VIDEO => 7, self::SUBTITLE => 7], [7 => '/media/Movies/Castle in the Sky (1986)'], 3, $repository, null, $this->createStub(ResultHandler::class));
    }

    /** @return array{state: ReportUnitState, report: ?string} */
    private function last(): array
    {
        $last = end($this->written);
        self::assertIsArray($last, 'The tracker wrote no unit.');

        return $last;
    }

    private function lastReport(): ?FileReport
    {
        $json = $this->last()['report'];

        return $json === null ? null : FileReport::fromJson($json, $problem);
    }
}
