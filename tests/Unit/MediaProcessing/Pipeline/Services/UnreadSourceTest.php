<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnreadSourceFactory;

/**
 * The frames are those of a file of 2,880 frames on a disk with 8 unreadable sectors. mkvmerge 92
 * wrote 2,853 of them, ended with 0, and said nothing.
 */
final class UnreadSourceTest extends TestCase
{
    private const string SOURCE = '/media/film.mkv';
    private const string OUTPUT = '/media/.tmp/film.1.mkv';

    public function testAToolThatSaysItStoppedIsTheFailure(): void
    {
        $failure = UnreadSourceFactory::reading()->failure('Error during demuxing: Input/output error', [self::SOURCE], self::OUTPUT);

        self::assertSame("The source could not be read to its end\nError during demuxing: Input/output error", $failure?->getMessage());
    }

    public function testFramesThatAreGoneAreAFailure(): void
    {
        $failure = $this->failure(self::file(['1' => 2880, '2' => 3750]), self::file(['1' => 2853, '2' => 3719]));

        self::assertTrue($failure?->isCommandFailure());
        self::assertSame("Part of the source could not be read\nThe output has 2,853 of the 2,880 video frames", $failure->getMessage());
    }

    /** An extraction of audio alone has no video to decide. */
    public function testTheAudioDecidesWhereItIsAlone(): void
    {
        $source = self::file(['1' => 2880, '2' => 3750]);

        self::assertNull($this->failure($source, self::file(['1' => 2880, '2' => 3719])));
        self::assertSame(
            "Part of the source could not be read\nThe output has 3,719 of the 3,750 audio frames",
            $this->failure($source, self::file(['2' => 3719], types: ['audio']))?->getMessage(),
        );
    }

    /** A track that was removed, replaced, or is a subtitle says nothing of the source. */
    public function testTracksThatAreNotTheSourcesOwnAreNotCompared(): void
    {
        $source = self::file(['1' => 2880, '2' => 3750]);

        self::assertNull($this->failure($source, self::file(['1' => 2880])));
        self::assertNull($this->failure($source, self::file(['9' => 100, '2' => 3750])));
        self::assertNull($this->failure($source, self::file(['1' => 2880, '2' => 10], types: ['video', 'subtitles'])));
        self::assertNull($this->failure($source, self::file(['1' => 2880, '2' => 3750])));
    }

    /** @param array{app?: string, statisticsApp?: string, statisticsDate?: string, codec?: string, count?: string|null} $change to the source file or its tracks */
    #[DataProvider('countsThatDoNotCount')]
    public function testACountThatMayBeStaleIsNotCompared(array $change): void
    {
        self::assertNull($this->failure(self::file(['1' => 2880], ...$change), self::file(['1' => 2853])));
    }

    /** @return iterable<string, array{array{app?: string, statisticsApp?: string, statisticsDate?: string, codec?: string, count?: string|null}}> */
    public static function countsThatDoNotCount(): iterable
    {
        yield 'FFmpeg wrote the file and copied the count' => [['app' => 'Lavf61.7.100']];
        yield 'MakeMKV counted' => [['app' => 'MakeMKV v1.17.7', 'statisticsApp' => 'MakeMKV v1.17.7']];
        yield 'another program wrote the count' => [['statisticsApp' => 'mkvpropedit v92.0']];
        yield 'the file is newer than the count' => [['statisticsDate' => '2020-01-01 00:00:00']];
        yield 'a codec mkvmerge cuts into frames again' => [['codec' => 'VC-1']];
        yield 'PCM, which mkvmerge 103 writes in other frames than 92' => [['codec' => 'PCM']];
        yield 'no count' => [['count' => null]];
    }

    /** mkvmerge says so when it reads past damage, and the source has lost it already. */
    public function testDamageThatMkvmergeReadsPastIsNone(): void
    {
        $sources = UnreadSourceFactory::reading([self::SOURCE => self::file(['1' => 2880]), self::OUTPUT => self::file(['1' => 2853])]);

        self::assertNull($sources->failure("Warning: Error in the Matroska file structure at position 12495132. Resyncing to the next level 1 element.\n", [self::SOURCE], self::OUTPUT));
    }

    public function testAFileThatCannotBeIdentifiedOrIsNoMatroskaIsNotCompared(): void
    {
        $file = self::file(['1' => 2880]);

        self::assertNull(UnreadSourceFactory::reading([])->failure('', [self::SOURCE], self::OUTPUT));
        self::assertNull(UnreadSourceFactory::reading([self::SOURCE => $file])->failure('', [self::SOURCE], self::OUTPUT));
        self::assertNull(UnreadSourceFactory::reading([self::SOURCE => $file, '/media/out.mp4' => self::file(['1' => 1])])->failure('', [self::SOURCE], '/media/out.mp4'));
    }

    /** A time limit that ended a read leaves the output unchecked, so it is not installed as one that is whole. */
    public function testATimeLimitThatEndedAReadIsTheFailure(): void
    {
        $stop = Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        $file = self::file(['1' => 2880]);
        $avi = ['container' => ['type' => 'AVI']];
        foreach ([
            'the source' => UnreadSourceFactory::reading([], unread: $stop),
            'the output' => UnreadSourceFactory::reading([self::SOURCE => $file], unread: $stop),
            'the streams of an AVI' => UnreadSourceFactory::reading([self::SOURCE => $avi], $stop),
            'the output of an AVI' => UnreadSourceFactory::reading([self::SOURCE => $avi], Result::successWithArray(['streams' => [], 'title' => '']), $stop),
        ] as $read => $sources) {
            $failure = $sources->failure('', [self::SOURCE], self::OUTPUT);
            self::assertNotNull($failure, $read);
            self::assertSame(RunStop::TimeLimit, WorkStops::in($failure), $read);
        }
    }

    /** The joined file holds the frames of every part under the tracks of the first. */
    #[TestWith([1880, null])]
    #[TestWith([1879, "Part of the source could not be read\nThe output has 1,879 of the 1,880 video frames"])]
    public function testPartsEndToEndAreAddedUp(int $written, ?string $message): void
    {
        $sources = UnreadSourceFactory::reading(['/1.mkv' => self::file(['1' => 1000]), '/2.mkv' => self::file(['7' => 880]), self::OUTPUT => self::file(['1' => $written])]);

        self::assertSame($message, $sources->failure('', ['/1.mkv', '/2.mkv'], self::OUTPUT)?->getMessage());
    }

    public function testPartsWithoutACountAreNotAddedUp(): void
    {
        $sources = UnreadSourceFactory::reading(['/1.mkv' => self::file(['1' => 1000]), '/2.mkv' => self::file(['7' => 880], app: 'Lavf'), self::OUTPUT => self::file(['1' => 10])]);

        self::assertNull($sources->failure('', ['/1.mkv', '/2.mkv'], self::OUTPUT));
    }

    /**
     * An unreadable sector ends the video of an AVI and leaves its audio whole, so the file stays as
     * long as it was. Lengths a container rounds are one.
     */
    #[TestWith([120.0, '00:00:51.833333333', "Part of the source could not be read\nThe output has 0:51 of the 2:00 of video"])]
    #[TestWith([120.0, '00:01:59.000000000', null])]
    #[TestWith([3600.0, '00:59:30.000000000', null])]
    #[TestWith([0.0, '00:00:20.000000000', null])]
    #[TestWith([120.0, '', null])]
    public function testAnAviWhoseVideoStopsIsAFailure(float $stated, string $written, ?string $message): void
    {
        $probed = Result::successWithArray(['streams' => [['codec_type' => 'video', 'duration' => (string) $stated], ['codec_type' => 'audio', 'duration' => (string) $stated]], 'title' => '']);
        $output = ['tracks' => [['type' => 'video', 'properties' => ['tag_duration' => $written]], ['type' => 'audio', 'properties' => ['tag_duration' => '00:02:00.0']]]];
        $sources = UnreadSourceFactory::reading(['/media/film.avi' => ['container' => ['type' => 'AVI']], self::OUTPUT => $output], $probed);

        self::assertSame($message, $sources->failure('', ['/media/film.avi'], self::OUTPUT)?->getMessage());
    }

    /**
     * @param array<array-key, mixed> $source
     * @param array<array-key, mixed> $output
     * @return Result<never>|null
     */
    private function failure(array $source, array $output): ?Result
    {
        return UnreadSourceFactory::reading([self::SOURCE => $source, self::OUTPUT => $output])->failure("Progress: 100%\n", [self::SOURCE], self::OUTPUT);
    }

    /**
     * mkvmerge's identification of a file it wrote.
     *
     * @param array<int|string, int> $frames by track UID, the video first
     * @param list<string> $types
     * @return array<array-key, mixed>
     */
    private static function file(
        array $frames,
        array $types = ['video', 'audio'],
        string $app = "mkvmerge v92.0 ('Everglow') 64-bit",
        ?string $statisticsApp = null,
        string $statisticsDate = '2026-11-25 09:07:33',
        string $codec = 'AVC/H.264/MPEG-4p10',
        ?string $count = '',
    ): array {
        $tracks = [];
        foreach (array_keys($frames) as $index => $uid) {
            $tracks[] = ['type' => $types[$index], 'codec' => $codec, 'properties' => [
                'uid' => $uid,
                'tag_number_of_frames' => $count === null ? null : (string) $frames[$uid],
                'tag__statistics_writing_app' => $statisticsApp ?? "mkvmerge v92.0 ('Everglow') 64-bit",
                'tag__statistics_writing_date_utc' => $statisticsDate,
            ]];
        }

        return ['container' => ['type' => 'Matroska', 'properties' => ['writing_application' => $app, 'date_utc' => '2026-11-25T09:07:33Z']], 'tracks' => $tracks];
    }
}
