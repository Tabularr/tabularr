<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandDeadline;
use App\Core\Process\CommandLine;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords;
use App\MediaProcessing\Pipeline\Services\MovCopyFinisher;
use App\MediaProcessing\Pipeline\Services\MovIndexFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MovBytes;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What FFmpeg leaves out of a MOV is put into the copy it wrote, and a copy that cannot be given it
 * stays as FFmpeg made it, with the file's row told.
 */
final class MovCopyFinisherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** What FFprobe reads of {@see MovBytes::RECORD}. */
    private const array READ = [
        'side_data_type' => 'DOVI configuration record', 'dv_version_major' => 1, 'dv_version_minor' => 0, 'dv_profile' => 8, 'dv_level' => 3,
        'rpu_present_flag' => 1, 'el_present_flag' => 0, 'bl_present_flag' => 1, 'dv_bl_signal_compatibility_id' => 4, 'dv_md_compression' => 'none',
    ];

    private string $dir;

    private LostDolbyVisionRecords $lost;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('mov-copy');
        $this->lost = new LostDolbyVisionRecords();
    }

    /**
     * @param ?array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function video(int $index = 0, string $tag = 'hvc1', ?array $record = self::READ): array
    {
        return ['index' => $index, 'codec_type' => 'video', 'codec_name' => 'hevc', 'codec_tag_string' => $tag, 'side_data_list' => $record === null ? [] : [$record]];
    }

    /** @return array<string, mixed> */
    private static function sound(int $index): array
    {
        return ['index' => $index, 'codec_type' => 'audio', 'codec_name' => 'pcm_s24le', 'codec_tag_string' => 'in24'];
    }

    /**
     * Finishes a copy of `source.mov` as `copy.mov`. FFprobe reads of the source what a test says, and of
     * the copy the streams given for it, with the record wherever the copy's own bytes hold one.
     *
     * @param list<array<string, mixed>> $source
     * @param list<array<string, mixed>> $copy
     * @param list<string> $arguments
     * @param array<string, string> $tags
     * @param bool $reads whether FFprobe reads the record the copy was given
     * @param array<int, array<array-key, mixed>> $records
     * @return Result<null>
     */
    private function finish(array $source, array $copy, array $arguments = ['-map', '0'], array $tags = [], bool $reads = true, array $records = []): Result
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('container')->willReturnCallback(function (string $path) use ($source, $copy, $tags, $reads): Result {
            if (str_ends_with($path, 'source.mov')) {
                return Result::successWithArray(['streams' => $source, 'title' => '', 'tags' => $tags]);
            }
            $held = str_contains((string) file_get_contents($path), 'dvvC') && $reads;

            return Result::successWithArray(['streams' => array_map(static fn(array $stream): array => $stream['codec_type'] === 'video' && $held ? ['side_data_list' => [self::READ]] + $stream : $stream, $copy), 'title' => '', 'tags' => []]);
        });
        $finisher = new MovCopyFinisher($probe, new MovIndexFile(self::createStub(CommandDeadline::class)), $this->lost, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class));

        return $finisher->finish(CommandLine::create('ffmpeg')->with('-i', $this->dir . '/source.mov')->withAll($arguments)->with($this->dir . '/copy.mov'), $this->dir . '/source.mov', $this->dir . '/copy.mov', 'mov', $records);
    }

    private function write(string $name, string $bytes): void
    {
        file_put_contents($this->dir . '/' . $name . '.mov', $bytes);
    }

    private function copied(): string
    {
        return (string) file_get_contents($this->dir . '/copy.mov');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function tags(): iterable
    {
        yield 'profile 8, the index at the end' => ['hvc1', 'hvc1', false];
        yield 'profile 8, the index at the start' => ['hvc1', 'hvc1', true];
        // FFmpeg's MOV writer refuses the tag a profile 5 video needs, so the copy comes tagged hvc1.
        yield 'profile 5' => ['dvh1', 'dvh1', true];
    }

    #[DataProvider('tags')]
    public function testTheRecordAndTheTagOfTheSourceArePutIntoTheCopy(string $tag, string $expected, bool $start): void
    {
        $sound = MovBytes::track('sound', 'soun', MovBytes::box('in24', str_repeat("\x00", 28)));
        $this->write('source', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video($tag, MovBytes::RECORD)), $sound], $start));
        $this->write('copy', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video()), $sound], $start));
        $this->lost->note($this->dir . '/source.mov');

        self::assertTrue($this->finish([self::video(tag: $tag), self::sound(1)], [self::video(record: null), self::sound(1)])->isSuccess());

        self::assertSame(1, substr_count($this->copied(), MovBytes::RECORD));
        self::assertStringContainsString($expected . str_repeat("\x00", 78), $this->copied());
        self::assertSame([1 => ['video-0', 'video-1', 'video-2'], 2 => ['sound-0', 'sound-1', 'sound-2']], MovBytes::samples($this->copied()));
        self::assertFalse($this->lost->take($this->dir . '/source.mov'));
    }

    /**
     * FFmpeg numbers a track by its output stream and leaves out one that got no sample, such as a
     * subtitle with no line in a part, so the second video is track 3 of a copy with two tracks.
     */
    public function testATrackThatGotNoSampleDoesNotMoveTheRecordToAnother(): void
    {
        $this->write('source', MovBytes::file([
            MovBytes::track('plain', 'vide', MovBytes::video()),
            MovBytes::track('lines', 'text', MovBytes::box('tx3g', '')),
            MovBytes::track('dolby', 'vide', MovBytes::video(after: MovBytes::RECORD)),
        ]));
        $this->write('copy', MovBytes::file([
            MovBytes::track('plain', 'vide', MovBytes::video()),
            MovBytes::track('dolby', 'vide', MovBytes::video(), number: 3),
        ]));
        $this->lost->note($this->dir . '/source.mov');
        $lines = ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'codec_tag_string' => 'tx3g'];

        self::assertTrue($this->finish([self::video(record: null), $lines, self::video(2)], [self::video(record: null), self::video(1, record: null)])->isSuccess());

        $entries = MovBytes::found($this->copied(), 'stsd');
        self::assertStringNotContainsString('dvvC', $entries[0]);
        self::assertStringContainsString(MovBytes::RECORD, $entries[1]);
    }

    public function testACopyWhoseRecordDoesNotReadBackIsAgainWhatFfmpegWroteAndItsRowIsTold(): void
    {
        $this->write('source', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video(after: MovBytes::RECORD))]));
        $this->write('copy', $written = MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], start: true));
        $this->lost->note($this->dir . '/source.mov');

        self::assertTrue($this->finish([self::video()], [self::video(record: null)], reads: false)->isSuccess());

        self::assertSame($written, $this->copied());
        self::assertTrue($this->lost->take($this->dir . '/source.mov'));
    }

    /** A copy whose index cannot be written, such as one in fragments, stays, and its row is told. */
    public function testACopyWhoseIndexCannotBeWrittenIsUsedAsItIs(): void
    {
        $this->write('source', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video(after: MovBytes::RECORD))]));
        $this->write('copy', $written = MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())]) . MovBytes::box('moof', ''));
        $this->lost->note($this->dir . '/source.mov');

        self::assertTrue($this->finish([self::video()], [self::video(record: null)])->isSuccess());

        self::assertSame($written, $this->copied());
        self::assertTrue($this->lost->take($this->dir . '/source.mov'));
    }

    /** The conversion to profile 8.1 takes its video from an MKV, whose record FFprobe alone reads. */
    public function testARecordThatStandsInNoBoxIsMadeFromWhatFfprobeReads(): void
    {
        $this->write('source', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video('dvh1', MovBytes::RECORD))]));
        $this->write('copy', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())]));

        self::assertTrue($this->finish([self::video(tag: 'dvh1')], [self::video(record: null)], ['-map', '1:v:0'], records: [self::READ])->isSuccess());

        self::assertStringContainsString(MovBytes::RECORD, $this->copied());
        self::assertStringNotContainsString('dvh1', $this->copied(), 'The converted video keeps the tag it was given.');
    }

    /**
     * FFmpeg copies the samples of a phone's sensors and writes no description of them, so nothing could
     * read the track. The track it says it belongs to has another number in the copy.
     */
    public function testATrackFfmpegKnowsNoCodecForKeepsItsDescription(): void
    {
        $entry = MovBytes::box('mebx', str_repeat("\x00", 8) . MovBytes::box('keys', 'what the samples mean'));
        $media = MovBytes::box('gmhd', 'its kind');
        $this->write('source', MovBytes::file([
            MovBytes::track('sound', 'soun', MovBytes::box('in24', '')),
            MovBytes::track('video', 'vide', MovBytes::video()),
            MovBytes::track('sense', 'meta', $entry, $media, references: ['cdsc' => [2], 'gone' => [1]]),
        ]));
        $this->write('copy', MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video()), MovBytes::track('sense', 'url ', '')], start: true));
        $sensors = ['index' => 2, 'codec_type' => 'data', 'codec_tag_string' => 'mebx'];

        self::assertTrue($this->finish([self::sound(0), self::video(1, record: null), $sensors], [self::video(record: null), ['index' => 1] + $sensors], ['-map', '0:1', '-map', '0:2'])->isSuccess());

        self::assertStringContainsString($media . MovBytes::box('hdlr', "\x00\x00\x00\x00dhlrurl " . str_repeat("\x00", 12)), $this->copied());
        self::assertSame(pack('NN', 0, 1) . $entry, MovBytes::found($this->copied(), 'stsd')[1]);
        self::assertStringContainsString("mhlrmeta", $this->copied());
        self::assertSame([pack('N', 1)], MovBytes::found($this->copied(), 'cdsc'));
        self::assertSame([], MovBytes::found($this->copied(), 'gone'));
        self::assertSame(['sense-0', 'sense-1', 'sense-2'], MovBytes::samples($this->copied())[2]);
    }

    /**
     * FFmpeg copies the number a timecode track starts at and not the flag that says numbers are left out, so 01:09:40;10
     * read as 01:09:36:04 in the copy. The description of the track is the file's own, the name of the reel in it too.
     */
    public function testATimecodeTrackCountsAsItDid(): void
    {
        $timecode = static fn(int $flags, string $reel = ''): string => MovBytes::box('tmcd', "\0\0\0\0\0\0\0\1\0\0\0\0" . pack('NNN', $flags, 30000, 1001) . "\x1E\0" . $reel);
        $reel = MovBytes::box('name', "\0\x04\0\0A001");
        $tracks = static fn(string $entry): array => [MovBytes::track('video', 'vide', MovBytes::video()), MovBytes::track('number', 'tmcd', $entry, MovBytes::box('gmhd', 'its kind'))];
        $streams = [self::video(record: null), ['index' => 1, 'codec_type' => 'data', 'codec_tag_string' => 'tmcd']];

        foreach (['the track was copied' => ['-map', '0'], 'the MP4 writer made it' => ['-map', '0', '-map', '-0:1']] as $how => $arguments) {
            $this->write('source', MovBytes::file($tracks($timecode(1, $reel))));
            $this->write('copy', MovBytes::file($tracks($timecode(0)), start: true));

            self::assertTrue($this->finish($streams, $streams, $arguments)->isSuccess());

            self::assertSame([pack('NN', 0, 1) . $timecode(1, $reel)], array_slice(MovBytes::found($this->copied(), 'stsd'), 1), $how);
            self::assertSame([MovBytes::box('gmhd', 'its kind')], array_map(static fn(string $kind): string => MovBytes::box('gmhd', $kind), MovBytes::found($this->copied(), 'gmhd')));
            self::assertSame(['number-0', 'number-1', 'number-2'], MovBytes::samples($this->copied())[2]);
        }
        // One that counts every number is copied as it is, so nothing is written.
        $this->write('source', $same = MovBytes::file($tracks($timecode(0))));
        $this->write('copy', $same);
        self::assertTrue($this->finish($streams, $streams)->isSuccess());
        self::assertSame($same, $this->copied());
    }

    /**
     * With a camera's tags FFmpeg writes the title as a tag of its own, where MediaInfo does not look, so
     * the copy gets the text boxes the MOV writer writes without them, with what the command sets.
     */
    public function testTheTextsOfAMovieWithACamerasTagsAreWrittenAsQuickTimeReadsThem(): void
    {
        $track = MovBytes::track('video', 'vide', MovBytes::video());
        $this->write('source', MovBytes::file([$track]));
        $this->write('copy', MovBytes::file([$track], start: true, udta: MovBytes::box('meta', 'the camera') . "\x00\x00\x00\x00"));
        $tags = ['com.apple.quicktime.make' => 'Apple', 'title' => 'Old', 'comment' => 'Größe', 'artist' => 'Someone'];

        self::assertTrue($this->finish([self::video(record: null)], [self::video(record: null)], ['-map', '0', '-metadata', 'title=New = better', '-metadata', 'artist='], $tags)->isSuccess());

        $copied = $this->copied();
        self::assertSame([pack('nn', 12, 0x55C4) . 'New = better'], MovBytes::found($copied, "\xA9nam"));
        self::assertSame([pack('nn', 7, 0x55C4) . 'Größe'], MovBytes::found($copied, "\xA9cmt"));
        self::assertSame([], MovBytes::found($copied, "\xA9ART"));
        // MediaInfo reads the camera's date before the texts', and QuickTime can end the list with four zero bytes.
        self::assertSame(0, strpos(MovBytes::found($copied, 'udta')[0], MovBytes::box('meta', 'the camera')));
        self::assertStringEndsWith("\x00\x00\x00\x00", MovBytes::found($copied, 'udta')[0]);
        self::assertSame([1 => ['video-0', 'video-1', 'video-2']], MovBytes::samples($copied));

        $this->write('copy', $plain = MovBytes::file([$track]));
        self::assertTrue($this->finish([self::video(record: null)], [self::video(record: null)], tags: ['title' => 'Film'])->isSuccess());
        self::assertSame($plain, $this->copied(), 'Without a camera\'s tags the MOV writer writes the title itself.');
    }

    /** One part of a split that lost its record is said on the row, whatever the parts after it kept. */
    public function testARecordOnePartLostStaysLost(): void
    {
        foreach ([['settle'], ['lose', 'settle'], ['settle', 'lose'], []] as $case => $states) {
            $this->lost->note('/media/a.mov');
            foreach ($states as $state) {
                $this->lost->{$state}('/media/a.mov');
            }
            self::assertSame($case !== 0, $this->lost->take('/media/a.mov'), 'case ' . $case);
            self::assertFalse($this->lost->take('/media/a.mov'));
        }
    }
}
