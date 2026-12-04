<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Models\LogLevel;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TaskSkip;
use PHPUnit\Framework\TestCase;

final class TaskSkipTest extends TestCase
{
    /** Each named value fills its placeholder, and a count prints with its separators. */
    public function testNamedValuesFillThePlaceholders(): void
    {
        self::assertSame('Track 3 is French', TaskSkip::of('Track {track} is {language}', track: 3, language: 'French')->reason);
        self::assertSame('The file holds 1,204 cues', TaskSkip::of('The file holds {cues} cues', cues: 1204)->reason);
    }

    /** A placeholder with no value stays as written, so the gap shows rather than vanishing. */
    public function testAPlaceholderWithNoValueStaysAsWritten(): void
    {
        self::assertSame('Track {track} is French', TaskSkip::of('Track {track} is {language}', language: 'French')->reason);
    }

    public function testPlaceholdersListsEachNameOnceInOrder(): void
    {
        self::assertSame(['track', 'language'], TaskSkip::placeholders('Track {track} is {language}, and {track} stays'));
        self::assertSame([], TaskSkip::placeholders('The episodes belong to no season'));
    }

    /** The reason is the report's summary, and the details follow it in order. */
    public function testTheReportCarriesTheReasonAndItsDetails(): void
    {
        $report = TaskSkip::of('Track {track} is {language}', track: 2, language: 'German')
            ->withDetail(FileReportDetail::text('First'))
            ->withDetail(FileReportDetail::text('Second'))
            ->report();

        self::assertSame('Track 2 is German', $report->summary);
        self::assertSame(['First', 'Second'], array_map(static fn(FileReportDetail $detail): string => $detail->text, $report->details));
    }

    public function testTheCodeOfAnActionStaysThroughItsDetails(): void
    {
        $skip = TaskSkip::of('The file is kept')->withCode('compare')->withDetail(FileReportDetail::text('Why'));

        self::assertSame(['compare', 'The file is kept', 1], [$skip->report()->code, $skip->report()->summary, count($skip->report()->details)]);
        self::assertSame('', TaskSkip::of('The file is kept')->report()->code);
    }

    /** Every call that takes a reason takes a declared one and shows its text. */
    public function testEveryReasonCallTakesIt(): void
    {
        $skip = TaskSkip::of('The file holds {episodes}', episodes: '1 episode');

        $unchangedResult = ItemResult::unchanged($skip);
        self::assertTrue($unchangedResult->isSuccess());
        $unchanged = $unchangedResult->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $unchanged);
        self::assertTrue($unchanged->isEvaluated());
        self::assertSame('The file holds 1 episode', $unchanged->report?->summary);

        $skipped = ItemResult::skipped($skip);
        self::assertTrue($skipped->isSuccess());
        self::assertSame('Skipped: The file holds 1 episode.', $skipped->getMessage());
        self::assertSame(LogLevel::Info, $skipped->getLogLevel());
        self::assertSame('The file holds 1 episode', $skipped->getValue()?->report?->summary);

        self::assertSame('Skipped: The file holds 1 episode.', ItemResult::skippedReason($skip)->getMessage());
        self::assertSame('Skipped ep1.mkv: The file holds 1 episode.', ItemResult::skippedFile($skip, '/tv/Show/ep1.mkv')->getMessage());
        self::assertSame('The file holds 1 episode', ProcessOutcome::unchanged($skip)->report?->summary);
        self::assertSame('The file holds 1 episode', ProcessOutcome::skipped()->withReport($skip)->report?->summary);
    }
}
