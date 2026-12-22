<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindVideoStartOffsets;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * FindVideoStartOffsets flags a file whose *video* track starts at or
 * after a minimum offset. Default 100ms. mkvmerge reports `minimum_timestamp`
 * in nanoseconds; the option is milliseconds. The decision is `> 0 && >= threshold`:
 * a zero start is never interesting (whatever the threshold), the boundary is
 * inclusive (`>=`), and audio tracks are ignored.
 */
final class FindVideoStartOffsetsTest extends TestCase
{
    /** @param list<array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}}> $tracks */
    private function mkvMergeReturning(array $tracks): MkvMergeProvider
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => $tracks]));
        return $provider;
    }

    /** @param array<string, mixed> $metadata */
    private function mkvMergeReturningRaw(array $metadata): MkvMergeProvider
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('getMetadataResult')->willReturn(Result::successWithArray($metadata));
        return $provider;
    }

    /** @param array<string, mixed> $options */
    private function runOptions(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    private function taskFor(MkvMergeProvider $provider, TaskRunOptions $options): FindVideoStartOffsets
    {
        return new FindVideoStartOffsets(
            $this->configWithDryRun(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $provider,
            $options,
            LiveFileQueryFactory::create(),
        );
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function decideVideo(int $timestampNs, array $options = []): Result
    {
        return $this->taskFor(
            $this->mkvMergeReturning([
                ['type' => 'video', 'id' => 0, 'codec' => 'HEVC', 'properties' => ['minimum_timestamp' => $timestampNs]],
            ]),
            $this->runOptions($options),
        )->processItem(new TaskRunFile('/library/Movie.mkv'));
    }

    /** The query keeps the video delays from *Minimum Start Offset* less the half-millisecond margin. */
    public function testTheTaskFindsItsFilesWithAQueryFromMinimumTimestamp(): void
    {
        $task = $this->taskFor($this->mkvMergeReturning([]), $this->runOptions([]));
        $query = $task->getSearchQuery();

        self::assertSame(SearchMode::QUERY, $task->getDefaultSearchMode());
        self::assertNotNull($query);
        self::assertStringContainsString('FROM mediainfo_video_tracks', $query->sql);
        self::assertEqualsWithDelta(0.0995, array_values($query->bindings)[0][0], 1e-9);
    }

    public function testFlagsExactlyAtTheDefaultThreshold(): void
    {
        // The boundary is inclusive (`>=`), so exactly 100ms must match; a `>=`->`>`
        // mutation of the decision would wrongly leave this file alone.
        $result = $this->decideVideo(100_000_000);
        self::assertTrue($result->isSuccess(), 'exactly 100ms is at the inclusive threshold');
        self::assertTrue($this->isMatch($result));
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->matched);
    }

    public function testJustBelowTheDefaultThresholdIsNotFlagged(): void
    {
        self::assertTrue($this->isMiss($this->decideVideo(99_000_000)), '99ms is below the 100ms default');
    }

    public function testAZeroStartIsNeverFlagged(): void
    {
        // The `> 0` gate keeps a 0ms threshold meaning "any non-zero start", not
        // "every video track".
        self::assertTrue($this->isMiss($this->decideVideo(0, ['min_timestamp_ms' => 0])));
    }

    public function testThresholdOptionIsReadInMilliseconds(): void
    {
        // 50ms is ignored by the default and caught once the threshold drops to it, which is
        // only correct if the option is milliseconds rather than raw nanoseconds.
        self::assertTrue($this->isMiss($this->decideVideo(50_000_000)), 'below the default');
        self::assertTrue($this->isMatch($this->decideVideo(50_000_000, ['min_timestamp_ms' => 50])));
        self::assertTrue(
            $this->isMiss($this->decideVideo(100_000_000, ['min_timestamp_ms' => 500])),
            'raising to 500ms must ignore the 100ms start the default flags',
        );
    }

    public function testAudioTracksAreIgnored(): void
    {
        // A late-starting audio track is not this task's business.
        $result = $this->taskFor(
            $this->mkvMergeReturning([
                ['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 900_000_000]],
            ]),
            $this->runOptions([]),
        )->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($this->isMiss($result), 'an audio start offset must not flag the file');
    }

    public function testTheVideoTrackDecidesAmongMixedTracks(): void
    {
        $result = $this->taskFor(
            $this->mkvMergeReturning([
                ['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 0]],
                ['type' => 'video', 'id' => 0, 'codec' => 'HEVC', 'properties' => ['minimum_timestamp' => 200_000_000]],
            ]),
            $this->runOptions([]),
        )->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess(), 'the late-starting video track must be found');
        self::assertTrue($this->isMatch($result));
        self::assertTrue($result->getValue()->matched);
    }

    public function testNoTracksIsANoOp(): void
    {
        $result = $this->taskFor($this->mkvMergeReturning([]), $this->runOptions([]))
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($this->isMiss($result), 'a file with no tracks yields nothing to flag');
    }

    public function testAbsentTracksKeyIsANoOp(): void
    {
        $result = $this->taskFor($this->mkvMergeReturningRaw([]), $this->runOptions([]))
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($this->isMiss($result), 'metadata with no tracks key yields nothing to flag');
    }

    public function testMissingTimestampPropertyIsTreatedAsZero(): void
    {
        $result = $this->taskFor(
            $this->mkvMergeReturning([
                ['type' => 'video', 'id' => 0, 'codec' => 'HEVC', 'properties' => []],
            ]),
            $this->runOptions([]),
        )->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($this->isMiss($result), 'an absent minimum_timestamp defaults to 0 => no-op');
    }

    public function testAbsentTimestampIsNotAnOffsetAtAZeroThreshold(): void
    {
        self::assertTrue($this->isMiss($this->taskFor($this->mkvMergeReturning([
            ['type' => 'video', 'id' => 1, 'codec' => 'HEVC', 'properties' => []],
        ]), $this->runOptions(['min_timestamp_ms' => 0]))->processItem(new TaskRunFile('/library/Movie.mkv'))));
    }


    /** @param Result<mixed> $result */
    private function isMiss(Result $result): bool
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([false, false, false], [$outcome->matched, $outcome->changed, $outcome->wouldChange]);
        self::assertNotNull($outcome->report);
        return true;
    }

    /** @param Result<mixed> $result
     * @param list<array{string, FileReportTagTone, list<string>}> $tags
     */
    private function assertReport(Result $result, string $summary, bool $matched, array $tags): ?FileReport
    {
        self::assertSame(in_array($summary, ['Could not evaluate the filter', 'Could not read the MediaInfo', 'Could not read the track timestamps', 'The file has no video format', 'The file has no bitrate', 'The file has no frame rate', 'Could not read the file size'], true), $result->isFailure());
        if ($result->isFailure()) {
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/library/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            if (str_starts_with($summary, 'Could not') && $summary !== 'Could not read the file size') {
                self::assertStringContainsString('tool detail /library/Movie.mkv', implode(' ', array_column($report->details, 'text')));
            }
            return null;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([$matched, false, false], [$outcome->matched, $outcome->changed, $outcome->wouldChange]);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        self::assertSame([], array_values(array_filter(array_column($outcome->report->details, 'text'), static fn(mixed $text): bool => str_starts_with((string) $text, 'Minimum start offset'))), 'The summary says the minimum.');
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $actual[] = [$detail->label, $detail->tone, array_column($detail->items, 'text')];
            }
        }
        self::assertSame($tags, $actual);
        return $outcome->report;
    }


    /** @return iterable<string, array{string, int, int, string, bool, list<array{string, FileReportTagTone, list<string>}>}> */
    public static function reportPaths(): iterable
    {
        yield 'match' => ['measured', 120_000_000, 100, 'The video starts at 120 ms, at or over the minimum of 100 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 120 ms']]]];
        yield 'multiple matches' => ['multiple', 120_000_000, 100, 'The video starts at 120 ms, at or over the minimum of 100 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 120 ms', 'Track 5 at 150 ms']]]];
        yield 'boundary' => ['measured', 50_000_000, 50, 'The video starts at 50 ms, at or over the minimum of 50 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 50 ms']]]];
        yield 'miss' => ['measured', 49_500_000, 50, 'The video starts at 49.5 ms, under the minimum of 50 ms', false, []];
        yield 'zero' => ['measured', 0, 0, 'The video starts at 0 ms', false, []];
        yield 'nanosecond' => ['measured', 1, 0, 'The video starts at 0.000001 ms instead of 0 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 0.000001 ms']]]];
        yield 'no track' => ['empty', 0, 100, 'No track', false, []];
        yield 'other kind' => ['other', 200_000_000, 100, 'No video track', false, []];
        yield 'failure' => ['failure', 0, 100, 'Could not read the track timestamps', false, []];
    }

    /** @param list<array{string, FileReportTagTone, list<string>}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testAMatchAndAMissNameTheMeasuredValue(string $path, int $timestamp, int $threshold, string $summary, bool $matched, array $tags): void
    {
        foreach ([false, true] as $dryRun) {
            $this->reportDryRun = $dryRun;
            $tracks = $path === 'empty' ? [] : [['type' => $path === 'other' ? 'audio' : 'video', 'id' => 2, 'codec' => 'codec', 'properties' => ['minimum_timestamp' => $timestamp]]];
            if ($path === 'multiple') {
                $tracks[] = ['type' => 'video', 'id' => 5, 'codec' => 'codec', 'properties' => ['minimum_timestamp' => 150_000_000]];
            }
            $provider = self::createStub(MkvMergeProvider::class);
            $provider->method('getMetadataResult')->willReturn($path === 'failure' ? Result::commandFailure('tool detail /library/Movie.mkv') : Result::successWithArray(['tracks' => $tracks]));
            $options = new TaskRunOptions();
            $options->initialize(['min_timestamp_ms' => $threshold]);
            $task = new FindVideoStartOffsets($this->configWithDryRun(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $provider, $options, LiveFileQueryFactory::create());
            $this->assertReport($task->processItem(new TaskRunFile('/library/Movie.mkv')), $summary, $matched, $tags);
        }
    }


    private bool $reportDryRun = false;

    /** @return Config&\PHPUnit\Framework\MockObject\Stub */
    private function configWithDryRun(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['dry_run' => $this->reportDryRun]));
        return $config;
    }


    /** @param Result<mixed> $result */
    private function isMatch(Result $result): bool
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([true, false, false], [$outcome->matched, $outcome->changed, $outcome->wouldChange]);
        self::assertNotNull($outcome->report);
        return true;
    }

}
