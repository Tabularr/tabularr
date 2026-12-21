<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Staging\StagedDecisionReport;
use PHPUnit\Framework\TestCase;

final class StagedDecisionReportTest extends TestCase
{
    private function staged(): FileReport
    {
        return FileReport::summary('Converted 1 ASS subtitle to SRT')
            ->withDetail(FileReportDetail::tags('Converted', [['text' => 'Track 3 · eng · ASS']], FileReportTagTone::Changed));
    }

    /** An accepted row keeps what the task did and adds the decision. */
    public function testAcceptKeepsTheTasksReport(): void
    {
        $report = StagedDecisionReport::accepted($this->staged());

        self::assertSame('Converted 1 ASS subtitle to SRT', $report->summary);
        self::assertSame('Converted 1 ASS subtitle to SRT (Track 3 · eng · ASS; Accepted in Staged Files)', $report->toLogLine());
        self::assertSame('Accepted in Staged Files', StagedDecisionReport::accepted(null)->summary);
    }

    /**
     * A rejected row leads with the decision and names the change only as text. Whether the task
     * skips the file is not written, because Allow Again or Return to Staged Files can lift the
     * skip later, so the monitor reads it from the skip itself.
     */
    public function testRejectLeadsWithTheDecision(): void
    {
        $report = StagedDecisionReport::rejected($this->staged());

        self::assertSame('Rejected in Staged Files', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::TEXT, $report->details[0]->kind);
        self::assertSame('Staged change: Converted 1 ASS subtitle to SRT', $report->details[0]->text);
        self::assertSame('Rejected in Staged Files', StagedDecisionReport::rejected(null)->toLogLine());
    }

    /** The monitor says the task skips the file on later runs only while the skip stands. */
    public function testARejectedRowSaysTheFileIsSkippedOnlyWhileTheSkipStands(): void
    {
        $rejected = StagedDecisionReport::rejected($this->staged());

        self::assertSame(NameMark::fromStars('Rejected in *Staged Files*, and skipped on later runs'), StagedDecisionReport::shown($rejected, 'rejected', true)->summary);
        self::assertEquals($rejected, StagedDecisionReport::shown($rejected, 'rejected', false));
        self::assertSame('Staged change: Converted 1 ASS subtitle to SRT', StagedDecisionReport::shown($rejected, 'rejected', true)->details[0]->text);
        $replaced = StagedDecisionReport::rejected($this->staged(), replaced: true);
        self::assertEquals($replaced, StagedDecisionReport::shown($replaced, 'rejected', true), 'No person rejected a replaced output.');
        $staged = $this->staged();
        self::assertSame($staged, StagedDecisionReport::shown($staged, 'staged', true));
    }

    /**
     * A split's or a join's report says its output waits in Staged Files while it waits, and a
     * decision on it leaves that out, because the output no longer waits.
     */
    public function testADecisionLeavesOutThatTheOutputWaits(): void
    {
        $split = FileReport::summary('Split into 2 parts' . StagedDecisionReport::WAITING)
            ->withDetail(FileReportDetail::text('Check the cut.'));

        self::assertSame(NameMark::fromStars('Split into 2 parts, waiting in *Staged Files*'), $split->summary);
        self::assertSame('Staged change: Split into 2 parts', StagedDecisionReport::rejected($split)->details[0]->text ?? null);
        self::assertSame('Split into 2 parts (Check the cut.; Accepted in Staged Files)', StagedDecisionReport::accepted($split)->toLogLine());
        self::assertSame('Installed the staged output (Split into 2 parts; Check the cut.)', StagedDecisionReport::installed($split)->toLogLine());
    }

    /**
     * A version before this one stored whether the task skips the file, and kept that the output
     * waits in a decided row, so the monitor shows such a row as it stands now.
     */
    public function testARowAnEarlierVersionWroteIsShownAsItStandsNow(): void
    {
        $rejected = FileReport::summary(StagedDecisionReport::REJECTED_AND_SKIPPED)
            ->withDetail(FileReportDetail::text('Staged change: Split into 2 parts' . StagedDecisionReport::WAITING));
        $accepted = FileReport::summary('Split into 2 parts' . StagedDecisionReport::WAITING)
            ->withDetail(FileReportDetail::text(StagedDecisionReport::ACCEPTED));

        self::assertSame('Rejected in Staged Files (Staged change: Split into 2 parts)', StagedDecisionReport::shown($rejected, 'rejected', false)->toLogLine());
        self::assertSame(StagedDecisionReport::REJECTED_AND_SKIPPED, StagedDecisionReport::shown($rejected, 'rejected', true)->summary);
        self::assertSame('Split into 2 parts (Accepted in Staged Files)', StagedDecisionReport::shown($accepted, 'changed', false)->toLogLine());
        $waiting = FileReport::summary('Split into 2 parts' . StagedDecisionReport::WAITING);
        self::assertSame($waiting, StagedDecisionReport::shown($waiting, 'staged', false), 'An output that still waits says so.');
    }

    /** A row a later run replaced says so, because no person rejected it. */
    public function testAReplacedRowSaysALaterRunReplacedIt(): void
    {
        $report = StagedDecisionReport::rejected($this->staged(), replaced: true);

        self::assertSame('Replaced by the output of a later run', $report->summary);
        self::assertSame('Staged change: Converted 1 ASS subtitle to SRT', $report->details[0]->text ?? null);
    }

    /** The Accept Staged Output run's own row says what it installed. */
    public function testTheInstallNamesWhatTheTaskStaged(): void
    {
        $report = StagedDecisionReport::installed($this->staged());

        self::assertSame('Installed the staged output', $report->summary);
        self::assertSame('Installed the staged output (Converted 1 ASS subtitle to SRT; Converted: Track 3 · eng · ASS)', $report->toLogLine());
    }
}
