<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Conversion;

use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The frames are those of a film of 100 seconds whose subtitles end early. mkvmerge 92 wrote 2,349 of
 * its 2,400 frames, ended with 0, and said nothing.
 */
final class Mp4VideoEndTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $source;
    private string $output;
    private string $second;

    /** @var list<list<string>> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $folder = $this->createTemporaryDirectory('video-end');
        [$this->source, $this->output, $this->second] = [$folder . '/film.mp4', $folder . '/first.mkv', $folder . '/second.mkv'];
        file_put_contents($this->output, 'first');
        file_put_contents($this->source, Mp4Fixture::videos([['frames' => 2400]]));
    }

    public function testAnMkvWithEveryFrameIsKeptAndNoToolRuns(): void
    {
        $kept = $this->end([$this->output => Mp4VideoEndFactory::mkv([[2400, 0]])])->kept($this->source, $this->output);

        self::assertTrue($kept->isSuccess());
        self::assertSame($this->output, $kept->getValue());
        self::assertSame([], $this->commands);
    }

    /** The first MKV gives every other track, and the time, title, language, and flags of its video. */
    public function testAVideoThatLacksItsEndIsReadAgainByItself(): void
    {
        $first = Mp4VideoEndFactory::mkv([[2349, 1_021_000_000]], [
            'track_name' => 'The Film', 'language' => 'ger', 'language_ietf' => 'de-CH', 'default_track' => true, 'forced_track' => false, 'enabled_track' => true, 'flag_original' => true,
        ]);
        $kept = $this->end([
            $this->output => $first,
            $this->source => self::mp4(['audio', 'video', 'subtitles']),
            $this->second => Mp4VideoEndFactory::mkv([[2400, 1_021_000_000]]),
        ])->kept($this->source, $this->output);

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame($this->second, $kept->getValue());
        self::assertFileDoesNotExist($this->output);
        self::assertSame([[
            'mkvmerge', '-o', $this->second, '--video-tracks', '!0', $this->output,
            '--video-tracks', '1', '--no-audio', '--no-subtitles', '--no-buttons', '--no-attachments', '--no-chapters', '--no-global-tags',
            '--sync', '1:1021', '--track-name', '1:The Film', '--language', '1:de-CH',
            '--default-track-flag', '1:1', '--forced-display-flag', '1:0', '--track-enabled-flag', '1:1', '--original-flag', '1:1',
            $this->source, '--track-order', '1:1,0:1,0:2',
        ]], $this->commands);
    }

    /** The order the run gave the tracks decides which video of the source each one is. */
    public function testEachVideoIsReadFromItsOwnTrack(): void
    {
        file_put_contents($this->source, Mp4Fixture::videos([['frames' => 500], ['frames' => 2400]]));
        $kept = $this->end([
            $this->output => Mp4VideoEndFactory::mkv([[2349, 0], [500, 0]]),
            $this->source => self::mp4(['video', 'audio', 'video']),
            $this->second => Mp4VideoEndFactory::mkv([[2400, 0], [500, 0]]),
        ])->kept($this->source, $this->output, ['0:2', '0:0', '0:1']);

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame($this->second, $kept->getValue());
        self::assertSame('!0', $this->commands[0][4]);
        self::assertSame(['--video-tracks', '2'], array_slice($this->commands[0], 6, 2));
        self::assertSame('1:2,0:1,0:2,0:3', $this->commands[0][array_key_last($this->commands[0])]);
    }

    /** @param array<string, mixed>|null $second what the second MKV holds, or null for a tool that failed */
    #[DataProvider('secondFilesThatAreNotKept')]
    public function testAVideoThatCannotBePutBackIsAFailureThatSaysHowManyFramesAreMissing(?array $second): void
    {
        $kept = $this->end([
            $this->output => Mp4VideoEndFactory::mkv([[2349, 21_000_000]]),
            $this->source => self::mp4(['video', 'audio', 'subtitles']),
            ...$second === null ? [] : [$this->second => $second],
        ], $second === null ? Result::commandFailure('disk full') : null)->kept($this->source, $this->output);

        self::assertTrue($kept->isFailure());
        self::assertSame(MkvConversionFailure::FramesMissing, $kept->getFailureReason());
        self::assertSame(
            "The new MKV does not hold the whole video\n51 frames are missing. The original has 2,400 frames, and the new MKV has 2,349. The original stays where it was.",
            $kept->getMessage(),
        );
        self::assertNotNull($kept->getCause());
        self::assertFileExists($this->output);
        self::assertFileDoesNotExist($this->second);
        self::assertFileExists($this->source);
    }

    /**
     * mkvmerge leaves out the 206 frames of an H.265 video before its first keyframe, which no player shows, so
     * the MKV without them is whole. One that lacks frames after the keyframe as well is still refused.
     */
    public function testFramesBeforeTheFirstKeyframeAreNotMissing(): void
    {
        file_put_contents($this->source, Mp4Fixture::videos([['frames' => 2400, 'codec' => 'hvc1', 'sync' => [207, 457]]]));
        $read = [$this->source => self::mp4(['video', 'audio', 'subtitles'])];

        self::assertSame($this->output, $this->end([...$read, $this->output => Mp4VideoEndFactory::mkv([[2194, 0]])])->kept($this->source, $this->output)->getValue());
        self::assertSame([], $this->commands);
        $short = Mp4VideoEndFactory::mkv([[2193, 0]]);
        $kept = $this->end([...$read, $this->output => $short, $this->second => $short])->kept($this->source, $this->output);

        self::assertTrue($kept->isFailure());
        self::assertSame(MkvConversionFailure::FramesMissing, $kept->getFailureReason());
        self::assertStringContainsString('1 frame is missing. The original has 2,194 frames, and the new MKV has 2,193.', $kept->getMessage());
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function secondFilesThatAreNotKept(): iterable
    {
        yield 'mkvmerge failed' => [null];
        yield 'the video lacks its end again' => [Mp4VideoEndFactory::mkv([[2349, 21_000_000]])];
        yield 'the video starts at another time than the sound expects' => [Mp4VideoEndFactory::mkv([[2400, 0]])];
        yield 'a track is gone' => [Mp4VideoEndFactory::mkv([[2400, 21_000_000]], others: ['audio'])];
    }

    /** mkvmerge follows an edit list that plays parts of a video, so fewer frames are right there. */
    public function testAnEditListThatPlaysPartsLeavesFramesOutOnPurpose(): void
    {
        file_put_contents($this->source, Mp4Fixture::videos([['frames' => 1000, 'edits' => [0, 4000]]]));
        $read = [$this->output => Mp4VideoEndFactory::mkv([[746, 0]]), $this->source => self::mp4(['video', 'audio', 'subtitles'])];

        self::assertSame($this->output, $this->end([...$read, $this->second => Mp4VideoEndFactory::mkv([[746, 0]])])->kept($this->source, $this->output)->getValue());
        self::assertSame($this->second, $this->end([...$read, $this->second => Mp4VideoEndFactory::mkv([[800, 0]])])->kept($this->source, $this->output)->getValue());
    }

    /** A source of another kind, tracks that do not line up, and a count mkvmerge does not state leave the lengths to decide. */
    public function testFramesThatCannotBeComparedAreNotCompared(): void
    {
        $uncounted = Mp4VideoEndFactory::mkv([[null, 0]]);
        self::assertSame($this->output, $this->end([$this->output => $uncounted])->kept($this->source, $this->output)->getValue());
        self::assertSame($this->output, $this->end([$this->output => Mp4VideoEndFactory::mkv([])])->kept($this->source, $this->output)->getValue());

        file_put_contents($this->source, 'RIFF of an AVI');
        self::assertSame($this->output, $this->end([])->kept($this->source, $this->output)->getValue());
        self::assertSame([], $this->commands);
    }

    public function testAStopThatEndedTheSecondWriteIsTheFailure(): void
    {
        $kept = $this->end(
            [$this->output => Mp4VideoEndFactory::mkv([[2349, 0]]), $this->source => self::mp4(['video', 'audio'])],
            Result::commandFailure('Stopped')->withFailureReason(RunStop::TimeLimit),
        )->kept($this->source, $this->output);

        self::assertSame(RunStop::TimeLimit, WorkStops::in($kept));
    }

    /** @param list<array{frames: int, edits?: list<int>}|null> $parts the video of each part, or null for an MKV of 1,200 frames */
    #[DataProvider('joins')]
    public function testAJoinedFileHoldsTheFramesOfEveryPart(array $parts, int $frames, ?string $said): void
    {
        $folder = dirname($this->source);
        $paths = [];
        $identified = [];
        foreach ($parts as $index => $video) {
            $paths[] = $folder . '/part' . $index . ($video === null ? '.mkv' : '.mp4');
            file_put_contents($paths[$index], $video === null ? 'mkv' : Mp4Fixture::videos([$video]));
            $identified[] = $video === null ? self::countedMkv(1200) : self::mp4(['video', 'audio']);
        }

        $checked = $this->end([$this->output => Mp4VideoEndFactory::mkv([[$frames, 0]])])->ofParts($paths, $identified, $this->output);

        self::assertSame($said === null, $checked->isSuccess());
        if ($said !== null) {
            self::assertSame(MkvConversionFailure::FramesMissing, $checked->getFailureReason());
            self::assertSame("The new MKV does not hold the whole video\n" . $said, $checked->getMessage());
        }
    }

    /** @return iterable<string, array{list<array{frames: int, edits?: list<int>}|null>, int, ?string}> */
    public static function joins(): iterable
    {
        yield 'every frame is there' => [[['frames' => 2400], ['frames' => 2400]], 4800, null];
        yield 'the end of a part is gone' => [[['frames' => 2400], ['frames' => 2400]], 4749, '51 frames are missing. The parts together have 4,800 frames, and the new MKV has 4,749. The parts stay where they were.'];
        yield 'a part is an MKV mkvmerge counted' => [[['frames' => 2400], null], 3599, '1 frame is missing. The parts together have 3,600 frames, and the new MKV has 3,599. The parts stay where they were.'];
        yield 'a part plays parts of its video' => [[['frames' => 2400], ['frames' => 2400, 'edits' => [0, 9]]], 4000, null];
        yield 'no part is an MP4' => [[null, null], 9, null];
    }

    /**
     * @param array<string, array<array-key, mixed>> $identified
     * @param Result<never>|null $failure what mkvmerge ends with, or null when it writes the second MKV
     */
    private function end(array $identified, ?Result $failure = null): Mp4VideoEnd
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($failure): Result {
            $this->commands[] = $command->argv();
            file_put_contents($this->second, 'second');

            return $failure ?? Result::successWithInt(0);
        });

        return Mp4VideoEndFactory::reading($identified, $runner, new LedgeredOutputTempPaths($this->second));
    }

    /**
     * @param list<string> $types
     * @return array<string, mixed>
     */
    private static function mp4(array $types): array
    {
        return ['container' => ['type' => 'QuickTime/MP4'], 'tracks' => array_map(static fn(string $type, int $id): array => ['id' => $id, 'type' => $type, 'properties' => []], $types, array_keys($types))];
    }

    /** @return array<string, mixed> an MKV whose counts mkvmerge wrote with the file */
    private static function countedMkv(int $frames): array
    {
        $app = 'mkvmerge v92.0';

        return [
            'container' => ['type' => 'Matroska', 'properties' => ['writing_application' => $app, 'date_utc' => '2026-12-23T00:00:00Z']],
            'tracks' => [['id' => 0, 'type' => 'video', 'codec' => 'HEVC', 'properties' => [
                'uid' => '1', 'tag_number_of_frames' => (string) $frames, 'tag__statistics_writing_app' => $app, 'tag__statistics_writing_date_utc' => '2026-12-23 00:00:00',
            ]]],
        ];
    }
}
