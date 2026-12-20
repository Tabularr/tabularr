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

    /** A rejected row leads with the decision and names the change only as text. */
    public function testRejectLeadsWithTheDecision(): void
    {
        $report = StagedDecisionReport::rejected($this->staged(), skipOnLaterRuns: true);

        self::assertSame(NameMark::fromStars('Rejected in *Staged Files*, and skipped on later runs'), $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::TEXT, $report->details[0]->kind);
        self::assertSame('Staged change: Converted 1 ASS subtitle to SRT', $report->details[0]->text);
        self::assertSame('Rejected in Staged Files', StagedDecisionReport::rejected(null, false)->toLogLine());
    }

    /** A row a later run replaced says so, because no person rejected it. */
    public function testAReplacedRowSaysALaterRunReplacedIt(): void
    {
        $report = StagedDecisionReport::rejected($this->staged(), skipOnLaterRuns: false, replaced: true);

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
