<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ShortenedNameReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShortenedNameReport::class)]
final class ShortenedNameReportTest extends TestCase
{
    private const string LINE = 'Name shortened to fit ' . LongNamePolicy::SETTINGS_REFERENCE . ': Long Title [MBv1].mkv became Long... [MBv1].mkv';

    public function testAShortenedInstallAddsBothNamesToTheReport(): void
    {
        $outcome = ProcessOutcome::changed()->withReport(FileReport::summary('Subtitles fixed'));

        $annotated = ShortenedNameReport::annotate($outcome, $this->shortened());

        self::assertSame('Subtitles fixed', $annotated->report?->summary);
        self::assertEquals([FileReportDetail::text(self::LINE)], $annotated->report->details);
    }

    public function testAnOutcomeWithNoReportGetsOneSayingTheNameWasShortened(): void
    {
        $annotated = ShortenedNameReport::annotate(ProcessOutcome::changed(), $this->shortened());

        self::assertSame(ShortenedNameReport::SUMMARY, $annotated->report?->summary);
        self::assertEquals([FileReportDetail::text(self::LINE)], $annotated->report->details);
    }

    public function testAnInstallUnderTheRequestedNameLeavesTheOutcomeAlone(): void
    {
        $outcome = ProcessOutcome::changed();
        $replacement = FileReplacement::make('/tv/Show.mkv', '/tv/Show [MBv1].mkv', null, [], '/tv/Show [MBv1].mkv');

        self::assertNull($replacement->requestedPath);
        self::assertSame($outcome, ShortenedNameReport::annotate($outcome, $replacement));
        self::assertSame($outcome, ShortenedNameReport::annotate($outcome, null));
    }

    public function testAChainedReplacementKeepsTheNameAPassShortened(): void
    {
        $first = $this->shortened();
        $second = FileReplacement::make('/tv/Long... [MBv1].mkv', '/tv/Long... [MBv2].mkv', null);

        $chained = $first->chainedWith($second);

        self::assertSame('/tv/Long Title [MBv1].mkv', $chained->requestedPath);
        self::assertSame('/tv/Long... [MBv2].mkv', $chained->installedPath);
    }

    public function testARenameNamesTheSourceOfItsMode(): void
    {
        $report = FileReport::summary('Renamed by rename rules');

        $bySetting = ShortenedNameReport::withShortened($report, 'Long Title.mkv', 'Long....mkv');
        $byOption = ShortenedNameReport::withShortened($report, 'Long Title.mkv', 'Long....mkv', LongNameMode::FitFileNames);

        self::assertEquals([FileReportDetail::text('Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then(NameMark::fromStars('*Long Name Handling*'))) . ': Long Title.mkv became Long....mkv')], $bySetting->details);
        self::assertEquals([FileReportDetail::text('Name shortened to fit the Long Name Handling option of this task: Long Title.mkv became Long....mkv')], $byOption->details);
    }

    public function testARenameUnderTheRequestedNameLeavesTheReportAlone(): void
    {
        $report = FileReport::summary('Renamed by rename rules');

        self::assertSame($report, ShortenedNameReport::withShortened($report, 'Short.mkv', 'Short.mkv', LongNameMode::Refuse));
    }

    private function shortened(): FileReplacement
    {
        return FileReplacement::make('/tv/Long Title.mkv', '/tv/Long... [MBv1].mkv', '/trash/Long Title.mkv', [], '/tv/Long Title [MBv1].mkv');
    }
}
