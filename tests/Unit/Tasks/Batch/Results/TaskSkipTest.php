<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Models\LogLevel;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipNote;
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

    /**
     * Where every note gives the same cause, the cause heads the report and the step to take follows
     * it once, so the highlighted line names what the person needs rather than that nothing was done.
     */
    public function testOneCauseOfEveryNoteHeadsTheReportWithItsStep(): void
    {
        $model = TaskSkip::of("Tesseract's {language} model is not installed", language: 'English');
        $report = TaskSkip::fromNotes('{count} tracks cannot be converted, for {reasons} different reasons', [
            new SkipNote($model, 'Subtitle 1 is in English, whose model is not installed.', 'Press Install beside Tesseract on Settings → Media Tools.'),
            new SkipNote($model, 'Subtitle 2 is in English, whose model is not installed.', 'Press Install beside Tesseract on Settings → Media Tools.'),
        ])->report();

        self::assertSame("Tesseract's English model is not installed", $report->summary);
        self::assertSame(['Press Install beside Tesseract on Settings → Media Tools.'], self::texts($report->details));
    }

    /** A cause keeps the details it carries, each once, ahead of the step. */
    public function testOneCauseKeepsItsOwnDetailsOnce(): void
    {
        $default = TaskSkip::of("A Default track's title names a commentary");
        $report = TaskSkip::fromNotes('{count} tracks were left, for {reasons} different reasons', [
            new SkipNote($default->withDetail(FileReportDetail::text('English AC-3')), 'Left English AC-3, because it is the Default audio track.', 'Edit Tracks marks it.'),
            new SkipNote($default->withDetail(FileReportDetail::text('English SRT')), 'Left English SRT, because it is the Default subtitle track.', 'Edit Tracks marks it.'),
        ])->report();

        self::assertSame("A Default track's title names a commentary", $report->summary);
        self::assertSame(['English AC-3', 'English SRT', 'Edit Tracks marks it.'], self::texts($report->details));
    }

    /**
     * Where the notes give different causes, the declared reason says how many parts were left and
     * for how many causes, each note's line follows, and each step is said once after them.
     */
    public function testDifferentCausesKeepTheGeneralReasonWithACountAndEveryLine(): void
    {
        $report = TaskSkip::fromNotes('{count} picture subtitle tracks cannot be converted, for {reasons} different reasons', [
            new SkipNote(TaskSkip::of("Tesseract's {language} model is not installed", language: 'English'), 'Subtitle 1 is in English, whose model is not installed.', 'Press Install beside Tesseract on Settings → Media Tools.'),
            new SkipNote(TaskSkip::of('A picture subtitle track is tagged undetermined'), 'Subtitle 2 is tagged undetermined.'),
            new SkipNote(TaskSkip::of("Tesseract's {language} model is not installed", language: 'English'), 'Subtitle 3 is in English, whose model is not installed.', 'Press Install beside Tesseract on Settings → Media Tools.'),
        ])->report();

        self::assertSame('3 picture subtitle tracks cannot be converted, for 2 different reasons', $report->summary);
        self::assertSame([
            'Subtitle 1 is in English, whose model is not installed.',
            'Subtitle 2 is tagged undetermined.',
            'Subtitle 3 is in English, whose model is not installed.',
            'Press Install beside Tesseract on Settings → Media Tools.',
        ], self::texts($report->details));
    }

    /** Two causes of one declaration with different values are two causes, such as two models to install. */
    public function testTheSameDeclarationWithDifferentValuesIsTwoCauses(): void
    {
        $report = TaskSkip::fromNotes('{count} tracks cannot be converted, for {reasons} different reasons', [
            new SkipNote(TaskSkip::of("Tesseract's {language} model is not installed", language: 'English'), 'Subtitle 1 is in English.'),
            new SkipNote(TaskSkip::of("Tesseract's {language} model is not installed", language: 'French'), 'Subtitle 2 is in French.'),
        ])->report();

        self::assertSame('2 tracks cannot be converted, for 2 different reasons', $report->summary);
    }

    /**
     * A note may stand for several parts, such as every track left for one cause, and the task then
     * gives the number of parts as `count`, so the general reason counts the parts rather than the notes.
     */
    public function testACountTheTaskGivesCountsThePartsOfNotesThatStandForSeveral(): void
    {
        $report = TaskSkip::fromNotes('{count} subtitles were left as they were, for {reasons} different reasons', [
            new SkipNote(TaskSkip::of('{count} subtitles are empty', count: 2), 'Empty: Track 2, Track 3'),
            new SkipNote(TaskSkip::of('1 subtitle is already clean'), 'Already clean: Track 4'),
        ], count: 3)->report();

        self::assertSame('3 subtitles were left as they were, for 2 different reasons', $report->summary);
        self::assertSame(['Empty: Track 2, Track 3', 'Already clean: Track 4'], self::texts($report->details));
    }

    /**
     * @param list<FileReportDetail> $details
     * @return list<string>
     */
    private static function texts(array $details): array
    {
        return array_map(static fn(FileReportDetail $detail): string => $detail->text, $details);
    }
}
