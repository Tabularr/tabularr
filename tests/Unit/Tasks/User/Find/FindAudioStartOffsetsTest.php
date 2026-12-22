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
use App\Tasks\User\Find\FindAudioStartOffsets;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * Direct coverage of the per-file decision in FindAudioStartOffsets::processItem
 * (and its private checkAudioTracks gate). The task flags a file when an AUDIO track
 * reports a non-zero mkvmerge `minimum_timestamp` (nanoseconds) at or above the
 * configured threshold (milliseconds). A false negative here silently hides files whose
 * audio starts late, so both the flag-it and leave-it paths are asserted.
 *
 * The `> 0 && >= threshold` gate is required. The default 0ms threshold must mean
 * "any non-zero start", never "every track including the zero-start ones".
 */
final class FindAudioStartOffsetsTest extends TestCase
{
    /** @param list<array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}}> $tracks */
    private function taskWithTracks(array $tracks, TaskRunOptions $options): FindAudioStartOffsets
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => $tracks]));

        return new FindAudioStartOffsets(
            $this->configWithDryRun(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $provider,
            $options,
            LiveFileQueryFactory::create(),
        );
    }

    /** @param array<string, mixed> $options */
    private function options(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    /**
 * @param list<array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}}> $tracks
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function evaluate(array $tracks, array $options = []): Result
    {
        return $this->taskWithTracks($tracks, $this->options($options))
            ->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    /** @param Result<mixed> $result */
    private function assertFlagged(Result $result, string $message): void
    {
        self::assertTrue($result->isSuccess(), $message);
        self::assertTrue($this->isMatch($result));
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome, $message);
        self::assertTrue($outcome->matched, $message . ' (must be a match outcome)');
    }

    /** The query keeps the audio delays from *Minimum Start Offset* less the half-millisecond margin. */
    public function testTheTaskFindsItsFilesWithAQueryFromMinimumTimestamp(): void
    {
        $task = $this->taskWithTracks([], $this->options(['min_timestamp_ms' => 250]));
        $query = $task->getSearchQuery();

        self::assertSame(SearchMode::QUERY, $task->getDefaultSearchMode());
        self::assertNotNull($query);
        self::assertStringContainsString('FROM mediainfo_audio_tracks', $query->sql);
        self::assertEqualsWithDelta(0.2495, array_values($query->bindings)[0][0], 1e-9);
    }

    public function testAnAudioTrackWithANonZeroStartIsFlaggedByDefault(): void
    {
        $this->assertFlagged(
            $this->evaluate([['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 1]]]),
            'the default 0ms threshold flags any non-zero audio start',
        );
    }

    public function testAZeroStartIsNeverFlaggedEvenAtTheZeroDefault(): void
    {
        self::assertTrue(
            $this->isMiss($this->evaluate([['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 0]]])),
            'a zero minimum_timestamp is never interesting',
        );
    }

    public function testAMissingTimestampPropertyIsTreatedAsZero(): void
    {
        self::assertTrue(
            $this->isMiss($this->evaluate([['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => []]])),
            'absent minimum_timestamp defaults to 0 and is not flagged',
        );
    }

    public function testAVideoTrackWithANonZeroStartIsIgnored(): void
    {
        self::assertTrue(
            $this->isMiss($this->evaluate([['type' => 'video', 'id' => 0, 'codec' => 'HEVC', 'properties' => ['minimum_timestamp' => 900_000_000]]])),
            'this task only looks at audio tracks',
        );
    }

    public function testAnEmptyTrackListIsANoOp(): void
    {
        self::assertTrue($this->isMiss($this->evaluate([])), 'no tracks means nothing to flag');
    }

    public function testTheThresholdIsReadInMillisecondsNotNanoseconds(): void
    {
        // 50ms == 50_000_000ns. A 50ms-start track sits exactly on a 50ms threshold and
        // must be flagged; that only holds if the option is interpreted as milliseconds.
        $tracks = [['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 50_000_000]]];

        $this->assertFlagged($this->evaluate($tracks, ['min_timestamp_ms' => 50]), '50ms option catches a 50ms start');
        self::assertTrue(
            $this->isMiss($this->evaluate($tracks, ['min_timestamp_ms' => 51])),
            'a 51ms threshold must ignore a 50ms start (below threshold)',
        );
    }

    public function testOneLateAudioTrackAmongEarlyOnesIsEnoughToFlag(): void
    {
        $this->assertFlagged(
            $this->evaluate([
                ['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 0]],
                ['type' => 'audio', 'id' => 2, 'codec' => 'AAC', 'properties' => ['minimum_timestamp' => 7_000_000]],
            ]),
            'any single non-zero audio track flags the file',
        );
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
        yield 'match' => ['measured', 120_000_000, 100, 'Track 2 starts at 120 ms, at or over the minimum of 100 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 120 ms']]]];
        yield 'multiple matches' => ['multiple', 120_000_000, 100, 'Track 2 starts at 120 ms, at or over the minimum of 100 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 120 ms', 'Track 5 at 150 ms']]]];
        yield 'boundary' => ['measured', 50_000_000, 50, 'Track 2 starts at 50 ms, at or over the minimum of 50 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 50 ms']]]];
        yield 'miss' => ['measured', 49_500_000, 50, 'Track 2 starts at 49.5 ms, under the minimum of 50 ms', false, []];
        yield 'zero' => ['measured', 0, 0, 'Every audio track starts at 0 ms', false, []];
        yield 'nanosecond' => ['measured', 1, 0, 'Track 2 starts at 0.000001 ms instead of 0 ms', true, [['Start offsets', FileReportTagTone::Found, ['Track 2 at 0.000001 ms']]]];
        yield 'no track' => ['empty', 0, 100, 'No track', false, []];
        yield 'other kind' => ['other', 200_000_000, 100, 'No audio track', false, []];
        yield 'failure' => ['failure', 0, 100, 'Could not read the track timestamps', false, []];
    }

    /** @param list<array{string, FileReportTagTone, list<string>}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testAMatchAndAMissNameTheMeasuredValue(string $path, int $timestamp, int $threshold, string $summary, bool $matched, array $tags): void
    {
        foreach ([false, true] as $dryRun) {
            $this->reportDryRun = $dryRun;
            $tracks = $path === 'empty' ? [] : [['type' => $path === 'other' ? 'video' : 'audio', 'id' => 2, 'codec' => 'codec', 'properties' => ['minimum_timestamp' => $timestamp]]];
            if ($path === 'multiple') {
                $tracks[] = ['type' => 'audio', 'id' => 5, 'codec' => 'codec', 'properties' => ['minimum_timestamp' => 150_000_000]];
            }
            $provider = self::createStub(MkvMergeProvider::class);
            $provider->method('getMetadataResult')->willReturn($path === 'failure' ? Result::commandFailure('tool detail /library/Movie.mkv') : Result::successWithArray(['tracks' => $tracks]));
            $options = new TaskRunOptions();
            $options->initialize(['min_timestamp_ms' => $threshold]);
            $task = new FindAudioStartOffsets($this->configWithDryRun(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $provider, $options, LiveFileQueryFactory::create());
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
