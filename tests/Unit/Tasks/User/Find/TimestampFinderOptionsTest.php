<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindAudioStartOffsets;
use App\Tasks\User\Find\FindVideoStartOffsets;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * Both timestamp finders compare mkvmerge's `minimum_timestamp`, which is in
 * nanoseconds, against a millisecond option. The conversion happens in one named
 * place. A bare literal `100000000` says nothing about its own unit.
 *
 * The video default (100ms) and the audio default (0 = any non-zero start) differ, so
 * each gets its own boundary coverage rather than a shared assumption.
 */
final class TimestampFinderOptionsTest extends TestCase
{
    /** @param list<array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}}> $tracks */
    private function mkvMergeReturning(array $tracks): MkvMergeProvider
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => $tracks]));
        return $provider;
    }

    /** @param array<string, mixed> $options */
    private function runOptions(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function video(array $options, int $timestampNs): Result
    {
        $task = new FindVideoStartOffsets(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mkvMergeReturning([
                ['type' => 'video', 'id' => 0, 'codec' => 'HEVC', 'properties' => ['minimum_timestamp' => $timestampNs]],
            ]),
            $this->runOptions($options),
            LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/library/Movie.mkv'));
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function audio(array $options, int $timestampNs): Result
    {
        $task = new FindAudioStartOffsets(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mkvMergeReturning([
                ['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => $timestampNs]],
            ]),
            $this->runOptions($options),
            LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/library/Movie.mkv'));
    }

    /** @param Result<mixed> $result */
    private function assertMatched(Result $result, string $message): void
    {
        self::assertTrue($result->isSuccess(), $message);
        self::assertTrue($this->isMatch($result));
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue(), $message);
    }

    public function testVideoDefaultThresholdIsStillOneHundredMilliseconds(): void
    {
        $this->assertMatched($this->video([], 100_000_000), 'exactly 100ms is at the threshold');
        self::assertTrue($this->isMiss($this->video([], 99_000_000)), '99ms is below the 100ms default');
    }

    public function testVideoThresholdOptionIsReadInMilliseconds(): void
    {
        // 50ms is ignored by the default and caught once the threshold drops to it, which only
        // works if the option is milliseconds and not raw nanoseconds.
        self::assertTrue($this->isMiss($this->video([], 50_000_000)), 'below the default');
        $this->assertMatched($this->video(['min_timestamp_ms' => 50], 50_000_000), '50ms option must catch a 50ms track');
        self::assertTrue(
            $this->isMiss($this->video(['min_timestamp_ms' => 500], 100_000_000)),
            'raising the threshold to 500ms must ignore the 100ms track the default flags',
        );
    }

    /** A zero start is never interesting, whatever the threshold. */
    public function testAZeroTimestampIsNeverFlagged(): void
    {
        self::assertTrue($this->isMiss($this->video(['min_timestamp_ms' => 0], 0)));
        self::assertTrue($this->isMiss($this->audio([], 0)));
    }

    public function testAudioDefaultFlagsAnyNonZeroStart(): void
    {
        $this->assertMatched($this->audio([], 1), 'the audio default has always been "any non-zero"');
        $this->assertMatched($this->audio([], 5_000_000), '5ms too');
    }

    public function testAudioThresholdOptionCanNarrowToLargerOffsetsOnly(): void
    {
        self::assertTrue(
            $this->isMiss($this->audio(['min_timestamp_ms' => 100], 5_000_000)),
            'a 100ms threshold must ignore the 5ms start the default flags',
        );
        $this->assertMatched($this->audio(['min_timestamp_ms' => 100], 100_000_000), 'and still catch 100ms');
    }

    /** The other stream kind is not this task's business. */
    public function testEachTaskIgnoresTheOtherTrackType(): void
    {
        $videoTask = new FindVideoStartOffsets(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mkvMergeReturning([
                ['type' => 'audio', 'id' => 1, 'codec' => 'AC-3', 'properties' => ['minimum_timestamp' => 900_000_000]],
            ]),
            $this->runOptions([]),
            LiveFileQueryFactory::create(),
        );

        self::assertTrue($this->isMiss($videoTask->processItem(new TaskRunFile('/library/Movie.mkv'))));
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
