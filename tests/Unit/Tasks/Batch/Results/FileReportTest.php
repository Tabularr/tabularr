<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SubtitleOutput;
use PHPUnit\Framework\TestCase;

/**
 * What a run did to one file, in words, as `job_files.report_json` stores it and the task
 * monitor reads it back.
 */
final class FileReportTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    public function testAReportSurvivesTheColumn(): void
    {
        $report = FileReport::summary('Removed 2 subtitle tracks')
            ->withDetail(FileReportDetail::tags('Removed', [
                ['text' => 'Portuguese (Brazil)', 'title' => 'Track 4 · ASS'],
                ['text' => 'Arabic'],
            ], FileReportTagTone::Removed))
            ->withDetail(FileReportDetail::text('The original is in trash.'));

        $read = FileReport::fromJson($report->toJson(), $jsonProblem);

        self::assertNotNull($read);
        self::assertSame('Removed 2 subtitle tracks', $read->summary);
        self::assertCount(2, $read->details);
        self::assertSame(FileReportDetail::TAGS, $read->details[0]->kind);
        self::assertSame('Removed', $read->details[0]->label);
        self::assertSame(
            [['text' => 'Portuguese (Brazil)', 'title' => 'Track 4 · ASS'], ['text' => 'Arabic', 'title' => '']],
            $read->details[0]->items,
        );
        self::assertSame('The original is in trash.', $read->details[1]->text);
        self::assertSame(FileReportTagTone::Removed, $read->details[0]->tone);
    }

    public function testEveryTagToneSurvivesTheColumn(): void
    {
        foreach (FileReportTagTone::cases() as $tone) {
            $report = FileReport::summary('Summary')->withDetail(FileReportDetail::tags('Tracks', [['text' => 'Track 2']], $tone));

            self::assertSame($tone, FileReport::fromJson($report->toJson(), $jsonProblem)?->details[0]->tone, $tone->name);
        }
    }

    public function testAStoredTagRowWithoutAKnownToneReadsAsContext(): void
    {
        self::assertSame(FileReportTagTone::Fact, FileReportDetail::fromArray(['kind' => 'tags', 'label' => 'Tracks', 'items' => [['text' => 'AAC']]])?->tone);
        self::assertSame(FileReportTagTone::Fact, FileReportDetail::fromArray(['kind' => 'tags', 'label' => 'Tracks', 'items' => [['text' => 'AAC']], 'tone' => 'loud'])?->tone);
    }

    /** A code survives the column and a detail added after it, and a plain report has none. */
    public function testACodeSurvivesTheColumn(): void
    {
        $report = FileReport::summary('Rejected on 2026-09-24, so this task skips it')
            ->withCode(FileReport::CODE_REJECTED)
            ->withDetail(FileReportDetail::text('Allow again lifts it.'));

        self::assertSame(FileReport::CODE_REJECTED, FileReport::fromJson($report->toJson(), $jsonProblem)?->code);
        self::assertSame('', FileReport::fromJson(FileReport::summary('Skipped')->toJson(), $jsonProblem)?->code);
        self::assertStringNotContainsString('code', FileReport::summary('Skipped')->toJson());
    }

    /** What a row stands for survives the column and a code and a detail added after it, and a plain report names none. */
    public function testASubjectSurvivesTheColumn(): void
    {
        $report = FileReport::summary('Locked 12 episode titles')
            ->withSubject('Other Show (2019)')
            ->withCode(FileReport::CODE_WHOLE_NAME)
            ->withDetail(FileReportDetail::text('Seasons too.'));

        self::assertSame('Other Show (2019)', FileReport::fromJson($report->toJson(), $jsonProblem)?->subject);
        self::assertSame('', FileReport::fromJson(FileReport::summary('Skipped')->toJson(), $jsonProblem)?->subject);
        self::assertStringNotContainsString('subject', FileReport::summary('Skipped')->toJson());
    }

    /**
     * The time and size a run read from a file it wrote survive the column and a detail added
     * after them, so the Written File dialog of a row that stands for no library file compares
     * with them. A plain report stores none.
     */
    public function testTheTimeAndSizeOfAWrittenFileSurviveTheColumn(): void
    {
        $report = FileReport::summary('Wrote tvshow.nfo')
            ->withWritten(new \App\Library\Files\WrittenStamp(1764500000, 412))
            ->withSubject('A Show (2019)')
            ->withDetail(FileReportDetail::text('Plex reads it.'));

        $stored = FileReport::fromJson($report->toJson(), $jsonProblem);
        self::assertEquals(new \App\Library\Files\WrittenStamp(1764500000, 412), $stored?->written);
        self::assertSame('A Show (2019)', $stored?->subject);
        self::assertNull(FileReport::fromJson(FileReport::summary('Skipped')->toJson(), $jsonProblem)?->written);
        self::assertStringNotContainsString('written', FileReport::summary('Skipped')->toJson());
    }

    /**
     * The subtitle tracks a run wrote survive the column, and a stored entry without a usable
     * track place is dropped, while one whose before is missing reads as having no before.
     */
    public function testSubtitleOutputsSurviveTheColumn(): void
    {
        $report = FileReport::summary('Added 2 SRT tracks')->withSubtitleOutputs([
            new SubtitleOutput(3, 'Subtitle 4, Signs (Converted from ASS)', 2, 'ass'),
            new SubtitleOutput(1, 'Subtitle 2, English (Converted from PGS)'),
        ])->withDetail(FileReportDetail::text('kept'));

        $read = FileReport::fromJson($report->toJson(), $problem);

        self::assertNull($problem);
        self::assertEquals($report->subtitleOutputs, $read?->subtitleOutputs);
        self::assertFalse($read?->subtitleOutputs[1]->hasBefore());
        $stored = FileReport::fromJson('{"v":1,"summary":"s","details":[],"subtitle_outputs":[{"track":-1,"name":"x"},{"track":2,"name":"y","before":"1"}]}', $problem);
        self::assertEquals([new SubtitleOutput(2, 'y')], $stored?->subtitleOutputs);
        self::assertStringNotContainsString('subtitle_outputs', FileReport::summary('Nothing')->toJson());
    }

    /** A failure message of several lines keeps one line as its summary and the rest as output. */
    public function testAMessageOfSeveralLinesKeepsItsFirstAsTheSummary(): void
    {
        $report = FileReport::summary("Remuxing failed with return code: 2\nError: The file could not be opened for writing.");

        self::assertSame('Remuxing failed with return code: 2', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::OUTPUT, $report->details[0]->kind);
        self::assertSame('Error: The file could not be opened for writing.', $report->details[0]->text);
    }

    /** Invalid tool output keeps its summary, readable output and stored JSON. */
    public function testInvalidOutputBytesKeepTheSummaryAndOutput(): void
    {
        $report = FileReport::summary("Tool failed\nInvalid byte: \xFF\nReadable tail");

        self::assertSame('Tool failed', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::OUTPUT, $report->details[0]->kind);
        self::assertStringStartsWith('Invalid byte: ', $report->details[0]->text);
        self::assertStringEndsWith("\nReadable tail", $report->details[0]->text);
        self::assertTrue(mb_check_encoding($report->details[0]->text, 'UTF-8'));
        self::assertStringNotContainsString("\xFF", $report->details[0]->text);
        $read = FileReport::fromJson($report->toJson(), $jsonProblem);
        self::assertNotNull($read);
        self::assertSame($report->summary, $read->summary);
        self::assertSame($report->details[0]->text, $read->details[0]->text);
    }

    /** Invalid summary bytes keep the readable text on each side and the output. */
    public function testInvalidSummaryBytesKeepReadableText(): void
    {
        $report = FileReport::summary("Tool \xFF failed\nReadable output");

        self::assertStringStartsWith('Tool ', $report->summary);
        self::assertStringEndsWith(' failed', $report->summary);
        self::assertTrue(mb_check_encoding($report->summary, 'UTF-8'));
        self::assertStringNotContainsString("\xFF", $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame('Readable output', $report->details[0]->text);
    }

    /** A continuation byte of 0x85 stays inside its character, while Unicode line breaks split. */
    public function testUnicodeCharactersStayWholeAtUnicodeLineBreaks(): void
    {
        $report = FileReport::summary("Tool \u{0145} failed\u{2028}Output \u{0145}\u{0085}More output");

        self::assertSame("Tool \u{0145} failed", $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame("Output \u{0145}\u{0085}More output", $report->details[0]->text);
    }

    public function testOutputKeepsItsTail(): void
    {
        $detail = FileReportDetail::output(str_repeat('a', 5000) . 'THE END');

        self::assertSame(FileReportDetail::OUTPUT_MAX_CHARACTERS + 1, mb_strlen($detail->text));
        self::assertStringEndsWith('THE END', $detail->text);
        self::assertStringStartsWith('…', $detail->text);
    }

    public function testSummaryTrimsEachPartAndKeepsEveryOutputLine(): void
    {
        $report = FileReport::summary("\n  Failed  \r\n  first line\nsecond line  \n");

        self::assertSame('Failed', $report->summary);
        self::assertSame("first line\nsecond line", $report->details[0]->text);
    }

    public function testDetailsTrimLabelsTitlesAndText(): void
    {
        $tags = FileReportDetail::tags('  Removed  ', [['text' => ' French ', 'title' => ' Track 2 ']], FileReportTagTone::Removed);
        self::assertSame('Removed', $tags->label);
        self::assertSame([['text' => 'French', 'title' => 'Track 2']], $tags->items);
        self::assertSame('Done', FileReportDetail::text(" Done \n")->text);
        self::assertSame('output', FileReportDetail::output("output \n")->text);
    }

    public function testOutputLimitsCountUnicodeCharactersAndKeepTheWholeTail(): void
    {
        $limit = FileReportDetail::OUTPUT_MAX_CHARACTERS;
        $exact = str_repeat('界', $limit);
        self::assertSame($exact, FileReportDetail::output($exact)->text);
        $tail = str_repeat('界', $limit - 1) . '終';
        self::assertSame('…' . $tail, FileReportDetail::output('先' . $tail)->text);
    }

    public function testStoredDetailsRejectMalformedTagsAndReadOutput(): void
    {
        $detail = FileReportDetail::fromArray(['kind' => 'tags', 'items' => [7, ['text' => 3], ['text' => 'ok', 'title' => 8]]]);
        self::assertNotNull($detail);
        self::assertSame([['text' => 'ok', 'title' => '']], $detail->items);
        self::assertSame('tool failed', FileReportDetail::fromArray(['kind' => 'output', 'text' => 'tool failed'])?->text);
    }

    public function testJsonPreservesTheStoredShapeAndReplacesInvalidUtf8(): void
    {
        $report = (new FileReport("Failed \xFF"))
            ->withDetail(FileReportDetail::text('界 / output'));

        self::assertSame(
            '{"v":1,"summary":"Failed �","details":[{"kind":"text","text":"界 / output"}]}',
            $report->toJson(),
        );
    }

    public function testBlankTagsAreDropped(): void
    {
        $detail = FileReportDetail::tags('Removed', [['text' => '  '], ['text' => 'German']], FileReportTagTone::Removed);

        self::assertSame([['text' => 'German', 'title' => '']], $detail->items);
    }

    /** @return iterable<string, array{string|null}> */
    public static function unreadableColumns(): iterable
    {
        yield 'null' => [null];
        yield 'blank' => ['  '];
        yield 'not json' => ['{oops'];
        yield 'no summary' => ['{"v":1,"details":[]}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableColumns')]
    public function testAnUnreadableColumnIsNoReport(?string $json): void
    {
        self::assertNull(FileReport::fromJson($json, $jsonProblem));
    }

    /** A detail kind a later version adds is skipped by this one, not an error. */
    public function testAnUnknownDetailKindIsSkipped(): void
    {
        $read = FileReport::fromJson('{"v":2,"summary":"Done","details":[{"kind":"chart"},{"kind":"text","text":"ok"}]}', $jsonProblem);

        self::assertNotNull($read);
        self::assertCount(1, $read->details);
    }

    /** A tag label the summary already starts with is left out of the log line. */
    public function testTheLogLineDropsALabelTheSummaryRepeats(): void
    {
        $report = FileReport::summary('Removed 2 audio tracks')
            ->withDetail(FileReportDetail::tags('Removed', [['text' => 'French'], ['text' => 'German']], FileReportTagTone::Removed));

        self::assertSame('Removed 2 audio tracks (French, German)', $report->toLogLine());
    }

    /** Other labels and text details are kept, and tool output is left to the per-file log. */
    public function testTheLogLineKeepsOtherLabelsAndTextButNotOutput(): void
    {
        $report = FileReport::summary("Renamed to match MediaInfo\nffmpeg said a lot")
            ->withDetail(FileReportDetail::tags('From MediaInfo', [['text' => '1080p'], ['text' => 'x265']], FileReportTagTone::Changed))
            ->withDetail(FileReportDetail::text('Normalized the version tag.'));

        self::assertSame('Renamed to match MediaInfo (From MediaInfo: 1080p, x265; Normalized the version tag.)', $report->toLogLine());
        self::assertSame('Already processed by this task', FileReport::summary(FileReport::REASON_PROCESSED)->toLogLine());
    }

    /**
     * A part that ends a sentence is followed by a space, as sentences are, and a semicolon still
     * joins a part that ends no sentence to the next.
     */
    public function testTheLogLineJoinsWholeSentencesWithASpace(): void
    {
        $report = FileReport::summary('Wrote 12 lines for 24 files')
            ->withDetail(FileReportDetail::text('12 files are right by their names.'))
            ->withDetail(FileReportDetail::text('12 files move to another season or number in Plex.'))
            ->withDetail(FileReportDetail::tags('Languages', [['text' => 'English'], ['text' => 'French']], FileReportTagTone::Changed))
            ->withDetail(FileReportDetail::text('Is that right?'))
            ->withDetail(FileReportDetail::text('Watch history: every mark is as it was.'));

        self::assertSame(
            'Wrote 12 lines for 24 files (12 files are right by their names. 12 files move to another season or number in Plex. Languages: English, French; Is that right? Watch history: every mark is as it was.)',
            $report->toLogLine(),
        );
    }

    /** A report changes no accounting, so it rides on any outcome without moving its effects. */
    public function testAReportLeavesTheOutcomeAsItWas(): void
    {
        $outcome = ProcessOutcome::changed(needsUpdate: true)->withReport(FileReport::summary('Changed'));

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertTrue($outcome->isEvaluated());
        self::assertSame('Changed', $outcome->report?->summary);
    }

    /** A failure's first line is its cause, and the rest of it and its causes are output. */
    public function testAFailureKeepsItsCauseAsTheSummaryAndTheRestAsOutput(): void
    {
        $failure = Result::commandFailure("Could not convert the subtitles\nTrack 3")
            ->withCause(Result::commandFailure('ffmpeg exited with 1'));

        $report = FileReport::failure($failure);

        self::assertSame('Could not convert the subtitles', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::OUTPUT, $report->details[0]->kind);
        self::assertSame("Track 3\nffmpeg exited with 1", $report->details[0]->text);
        self::assertSame([], FileReport::failure(Result::logicFailure('The original changed'))->details);
    }

    /** A cause that repeats the summary is shown once, and the tool output keeps its blank lines. */
    public function testAFailureShowsARepeatedCauseOnce(): void
    {
        $failure = Result::invalidArgumentFailure('The fixed track would have overlapping cues')
            ->withCause(Result::commandFailure("Could not fix the subtitle track\nTrack 2\n\nffmpeg said so")
                ->withCause(Result::invalidArgumentFailure('The fixed track would have overlapping cues')));

        $report = FileReport::failure($failure);

        self::assertSame('The fixed track would have overlapping cues', $report->summary);
        self::assertSame("Could not fix the subtitle track\nTrack 2\n\nffmpeg said so", $report->details[0]->text);
    }

    /** An unchanged outcome is evaluated with no effect, and it carries the reason. */
    public function testAnUnchangedOutcomeCarriesItsReasonAndNoEffect(): void
    {
        $outcome = ProcessOutcome::unchanged(FileReport::summary('No English ASS subtitle'));

        self::assertTrue($outcome->isEvaluated());
        self::assertFalse($outcome->hasEffect());
        self::assertSame('No English ASS subtitle', $outcome->report?->summary);
    }
}
