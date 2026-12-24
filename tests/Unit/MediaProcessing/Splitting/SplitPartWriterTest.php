<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\SplitPartWriter;
use App\MediaProcessing\Splitting\SplitSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Mp4StreamCopyFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/** Every part gets the cover, the chapters, and the flags of the file it is cut from. */
final class SplitPartWriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var list<string> the chapter list of each command that read one */
    private array $chapterLists = [];

    private string $failOn = '';

    private bool $hidesFirstFrames = false;

    /** Where the video and the whole file start, in the file's own timestamps. */
    private float $videoStart = 0.0;
    private float $fileStart = 0.0;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('split-parts');
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @param list<array{start: float, title: string}> $chapters
     */
    private function writer(array $streams, array $chapters = []): SplitPartWriter
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray($streams));
        $probe->method('hidesFirstFrames')->willReturnCallback(fn(): Result => Result::successWithBool($this->hidesFirstFrames));
        $probe->method('videoTiming')->willReturn(Result::successWithArray(['start' => $this->videoStart, 'fileStart' => $this->fileStart, 'frame' => 0.04]));
        $probe->method('chapters')->willReturn(Result::successWithArray($chapters));
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $argv = $command->argv();
            $this->commands[] = $argv;
            $list = array_search('ffmetadata', $argv, true);
            if ($list !== false) {
                $this->chapterLists[] = (string) file_get_contents($argv[$list + 2]);
            }
            if ($this->failOn !== '' && in_array($this->failOn, $argv, true)) {
                return Result::commandFailure('ffmpeg exit 1');
            }
            file_put_contents((string) end($argv), 'written');

            return Result::successWithInt(0);
        });

        return new SplitPartWriter(
            $probe,
            $runner,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->dir . '/scratch'),
            Mp4StreamCopyFactory::unchanged(),
            new ResultHandler(new SpyLogger()),
            new SpyLogger(),
        );
    }

    /**
     * @param array<string, string> $tags
     * @param list<string> $flags
     * @return array<string, mixed>
     */
    private static function stream(int $index, string $type, string $codec = 'h264', array $tags = [], array $flags = []): array
    {
        return ['index' => $index, 'codec_type' => $type, 'codec_name' => $codec, 'tags' => $tags, 'disposition' => array_fill_keys($flags, 1)];
    }

    private function read(SplitPartWriter $writer, string $path): SplitSource
    {
        $read = $writer->read($path, 100.0);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /** @return list<string> */
    private function cut(SplitPartWriter $writer, SplitSource $source): array
    {
        $prepared = $writer->prepareCut(CommandLine::create('ffmpeg')->with('-i', $source->path, '-map', '0', '-f', 'segment', '-c', 'copy', 'part_%03d'), $source);
        self::assertTrue($prepared->isSuccess(), $prepared->getMessage());

        return array_slice($prepared->getValue()->argv(), 9);
    }

    /**
     * The command an exact cut writes one part with is not the segment muxer's, so an `.m4v` part
     * names its muxer with `-f`, while the segment muxer names it with `-segment_format`.
     */
    public function testAnM4vPartNamesItsMuxerAsItsCommandTakesIt(): void
    {
        $writer = $this->writer([self::stream(0, 'video'), self::stream(1, 'audio', 'aac')]);
        $source = $this->read($writer, '/media/a.m4v');

        $segments = $writer->prepareCut(CommandLine::create('ffmpeg')->with('-i', $source->path, '-map', '0', '-f', 'segment', 'part_%03d.m4v'), $source);
        $part = $writer->prepareCut(CommandLine::create('ffmpeg')->with('-i', $source->path, '-map', '0:0', 'part.m4v'), $source, segments: false);

        self::assertSame(['-segment_format', 'mp4'], array_slice($segments->getValue()->argv(), -3, 2));
        self::assertSame(['-f', 'mp4'], array_slice($part->getValue()->argv(), -3, 2));
        self::assertNotContains('-segment_format', $part->getValue()->argv());
    }

    /** A part of an exact cut is always copied again, which attaches the covers, so its first copy attaches none. */
    public function testAnExactCutsFirstCopyAttachesNoCover(): void
    {
        $writer = $this->writer([self::stream(0, 'video'), self::stream(1, 'audio', 'aac'), self::stream(2, 'video', 'mjpeg', ['filename' => 'cover.jpg'], ['attached_pic'])]);
        $source = $this->read($writer, '/media/a.mkv');

        self::assertContains('-attach', $this->cut($writer, $source));
        $part = $writer->prepareCut(CommandLine::create('ffmpeg')->with('-i', $source->path, '-map', '0:0', 'part.mkv'), $source, segments: false);
        self::assertNotContains('-attach', $part->getValue()->argv());
    }

    /** An exact cut maps the file's streams one by one, covers included, as ffprobe lists them. */
    public function testTheStreamsOfAFileAreReadWithItsCovers(): void
    {
        $streams = [self::stream(0, 'video'), self::stream(1, 'video', 'mjpeg', flags: ['attached_pic'])];

        self::assertSame($streams, $this->writer($streams)->streams('/media/a.mkv')->getValue());
    }

    public function testAMatroskaCoverIsAttachedToEachPartAsItIsCut(): void
    {
        $writer = $this->writer([
            self::stream(0, 'video', flags: ['default']),
            self::stream(1, 'audio', 'aac'),
            self::stream(2, 'attachment', 'ttf', ['filename' => 'font.ttf']),
            self::stream(3, 'video', 'mjpeg', ['filename' => 'cover.jpg', 'mimetype' => 'image/jpeg', 'title' => 'Front'], ['attached_pic']),
            self::stream(4, 'video', 'png', [], ['attached_pic']),
        ]);

        $source = $this->read($writer, '/media/a.mkv');
        $files = array_map(static fn(array $cover): string => (string) $cover['file'], $source->covers);
        self::assertSame(['0:3', '0:4'], array_map(static fn(array $argv): string => $argv[5], $this->commands));
        self::assertFileExists($files[0]);
        self::assertStringEndsWith('.png', $files[1]);

        self::assertSame([
            '-map', '-0:3', '-map', '-0:4', '-disposition:0', 'default',
            '-attach', $files[0], '-metadata:s:t:1', 'filename=cover.jpg', '-metadata:s:t:1', 'mimetype=image/jpeg', '-metadata:s:t:1', 'title=Front',
            '-attach', $files[1], '-metadata:s:t:2', 'filename=cover2.png', '-metadata:s:t:2', 'mimetype=image/png',
            'part_%03d',
        ], $this->cut($writer, $source));
        $writer->discard($source);
        self::assertFileDoesNotExist($files[0]);
        self::assertFileDoesNotExist($files[1]);
    }

    /** The part is read back with its covers as pictures, so a file with chapters has them attached in the second pass alone. */
    public function testAMatroskaFileWithChaptersIsAttachedInTheSecondPass(): void
    {
        $writer = $this->writer([
            self::stream(0, 'video'),
            self::stream(1, 'video', 'mjpeg', ['filename' => 'cover.jpg', 'mimetype' => 'image/jpeg'], ['attached_pic']),
        ], [['start' => 0.0, 'title' => 'One'], ['start' => 40.0, 'title' => "A=B; #2\nthree\rfour"], ['start' => 60.0, 'title' => '']]);
        $source = $this->read($writer, '/media/a.mkv');
        $cover = (string) $source->covers[0]['file'];

        self::assertSame(['-map', '-0:1', '-disposition:0', '0', 'part_%03d'], $this->cut($writer, $source));

        $part = $this->dir . '/part.mkv';
        $written = $writer->writePart($source, $part, $this->dir . '/out.mkv', 30.0, 100.0);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        $argv = $this->commands[1];
        self::assertSame(['ffmpeg', '-y', '-i', $part, '-f', 'ffmetadata', '-i'], array_slice($argv, 0, 7));
        self::assertSame([
            '-map', '0', '-map_metadata', '0', '-map_chapters', '1', '-c', 'copy', '-disposition:0', '0',
            '-attach', $cover, '-metadata:s:t:0', 'filename=cover.jpg', '-metadata:s:t:0', 'mimetype=image/jpeg', $this->dir . '/out.mkv',
        ], array_slice($argv, 8));
        self::assertSame(
            ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=10000\ntitle=One\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=10000\nEND=30000\ntitle=A\\=B\\; \\#2\\\nthree\\\rfour\n"
            . "[CHAPTER]\nTIMEBASE=1/1000\nSTART=30000\nEND=70000\n",
            $this->chapterLists[0],
        );
        self::assertFileDoesNotExist($argv[7]);
    }

    /** The timecode track of a MOV has one number, at its start, so a later part gets a timecode of its own in its second copy, and part 1 keeps the file's. */
    public function testALaterPartOfAMovWithATimecodeGetsItsOwn(): void
    {
        $video = [...self::stream(0, 'video', flags: ['default']), 'avg_frame_rate' => '24/1', 'start_time' => '0.000000'];
        $track = [...self::stream(1, 'data', '', ['timecode' => '01:00:00:00']), 'codec_tag_string' => 'tmcd', 'avg_frame_rate' => '12288/512', 'start_time' => '0.000000'];
        $writer = $this->writer([$video, $track]);
        $source = $this->read($writer, '/media/a.mov');

        self::assertTrue($writer->writePart($source, '/tmp/part.mov', $this->dir . '/one.mov', 0.0, 50.0)->isSuccess());
        self::assertTrue($writer->writePart($source, '/tmp/part.mov', $this->dir . '/two.mov', 50.059, 100.0, pictureAt: 50.0)->isSuccess());

        self::assertNotContains('-metadata:s:v:0', $this->commands[0]);
        self::assertSame(['-metadata:s:v:0', 'timecode=01:00:50:00', '-r:v:0', '12288/512', $this->dir . '/two.mov'], array_slice($this->commands[1], -5));
        self::assertTrue($source->keepsItsTimecodeInTheFirstPart());
        self::assertNull($this->read($this->writer([$video, $track]), '/media/a.mkv')->timecode);
        self::assertNull($this->read($this->writer([$video]), '/media/a.mov')->timecode);
    }

    /**
     * FFmpeg copies no timecode track into an MP4, so each part of one gets its own in its second copy, the first too.
     */
    public function testEachPartOfAnMp4WithATimecodeGetsItsOwn(): void
    {
        foreach (['mp4', 'm4v'] as $extension) {
            $before = count($this->commands);
            $writer = $this->writer([
                [...self::stream(0, 'video', 'h264', ['timecode' => '01:00:00:00'], ['default']), 'avg_frame_rate' => '24/1', 'start_time' => '0.000000'],
                [...self::stream(1, 'data', '', ['timecode' => '01:00:00:00']), 'codec_tag_string' => 'tmcd', 'avg_frame_rate' => '24/1', 'start_time' => '0.000000'],
            ]);
            $source = $this->read($writer, '/media/a.' . $extension);

            self::assertFalse($source->keepsItsTimecodeInTheFirstPart());
            self::assertTrue($writer->writePart($source, '/tmp/part.' . $extension, $this->dir . '/one.' . $extension, 0.0, 50.0, pictureAt: 0.0)->isSuccess());
            self::assertContains('timecode=01:00:00:00', $this->commands[$before] ?? []);
        }
    }

    /** An exact part of an MP4 is written with a tag that keeps the settings of its two pieces, and its second copy gives it the tag of the file, or the one Apple asks for. */
    public function testAnExactPartOfAnMp4GetsTheTagOfItsFileBack(): void
    {
        foreach (['hvc1' => 'hvc1', 'hev1' => 'hev1', 'dvh1' => 'hvc1'] as $tag => $expected) {
            $before = count($this->commands);
            $writer = $this->writer([[...self::stream(0, 'video', 'hevc'), 'codec_tag_string' => $tag]]);
            $source = $this->read($writer, '/media/a.mp4');
            self::assertTrue($writer->writePart($source, '/tmp/part.mp4', $this->dir . '/one.mp4', 0.0, 50.0, exactly: true)->isSuccess());
            self::assertTrue($writer->writePart($source, '/tmp/part.mp4', $this->dir . '/two.mp4', 0.0, 50.0)->isSuccess());

            [$exact, $plain] = [$this->commands[$before] ?? [], $this->commands[$before + 1] ?? []];
            self::assertSame($expected, $exact[(int) array_search('-tag:v:0', $exact, true) + 1] ?? null);
            self::assertNotContains('-tag:v:0', $plain);
        }
        self::assertNull($this->read($this->writer([self::stream(0, 'video', 'h264')]), '/media/a.mp4')->exactTag);
        self::assertNull($this->read($this->writer([self::stream(0, 'video', 'hevc')]), '/media/a.mkv')->exactTag);
    }

    /** FFmpeg keeps an MP4's cover with the first packets of the file, so each part takes it from the file. */
    public function testEachMp4PartTakesTheCoverFromTheFile(): void
    {
        $writer = $this->writer([
            self::stream(0, 'video', flags: ['default']),
            self::stream(1, 'audio', 'aac', flags: ['default']),
            self::stream(2, 'video', 'mjpeg', [], ['attached_pic']),
        ]);
        $source = $this->read($writer, '/media/a.m4v');

        self::assertSame(['-map', '-0:2', '-disposition:0', 'default', '-segment_format', 'mp4', 'part_%03d'], $this->cut($writer, $source));
        self::assertTrue($writer->writePart($source, '/tmp/part.m4v', $this->dir . '/out.m4v', 0.0, 50.0)->isSuccess());
        self::assertSame(
            ['-i', '/media/a.m4v', '-map', '0', '-map', '2:2', '-map_metadata', '0', '-map_chapters', '1', '-c', 'copy', '-disposition:0', 'default', '-f', 'mp4', $this->dir . '/out.m4v'],
            array_slice($this->commands[0], 8),
        );
        self::assertCount(1, $this->commands, 'no cover is copied out of an MP4');
    }

    /** What mkvmerge measured over the whole file is not true of a part. */
    public function testTheMeasurementsOfTheWholeFileAreClearedOnEachTrack(): void
    {
        $writer = $this->writer([
            self::stream(0, 'video', 'mjpeg', ['filename' => 'cover.jpg'], ['attached_pic']),
            self::stream(1, 'video', 'h264', ['BPS' => '1', 'title' => 'Picture', '_STATISTICS_TAGS' => 'BPS', 'DURATION' => '1']),
            self::stream(2, 'audio', 'aac', ['NUMBER_OF_BYTES-eng' => '1', 'language' => 'eng', 'DURATION-eng' => '1']),
        ]);

        self::assertSame([
            '-map', '-0:0', '-disposition:0', '0',
            '-metadata:s:0', 'BPS=', '-metadata:s:0', '_STATISTICS_TAGS=',
            '-metadata:s:1', 'NUMBER_OF_BYTES-eng=', '-metadata:s:1', 'DURATION-eng=',
        ], array_slice($this->cut($writer, $this->read($writer, '/media/a.mkv')), 0, 12));
    }

    /** FFmpeg marks the first of several tracks as default where none is, unless a flag is set by hand. */
    public function testAFileWithNothingElseStillKeepsItsFlags(): void
    {
        $writer = $this->writer([self::stream(0, 'video', flags: ['default', 'original']), self::stream(1, 'audio', 'aac'), self::stream(2, 'audio', 'aac')]);

        self::assertSame(['-disposition:0', 'default+original', 'part_%03d'], $this->cut($writer, $this->read($writer, '/media/a.ts')));
    }

    public function testACoverThatCannotBeCopiedSplitsNothing(): void
    {
        $this->failOn = '0:2';
        $writer = $this->writer([
            self::stream(0, 'video'),
            self::stream(1, 'video', 'mjpeg', [], ['attached_pic']),
            self::stream(2, 'video', 'mjpeg', [], ['attached_pic']),
        ]);

        self::assertTrue($writer->read('/media/a.mkv', 100.0)->isFailure());
        self::assertFileDoesNotExist((string) end($this->commands[0]));
    }

    public function testAPartThatCannotBeWrittenAgainFails(): void
    {
        $this->failOn = 'ffmetadata';
        $writer = $this->writer([self::stream(0, 'video')], [['start' => 0.0, 'title' => 'One']]);
        $source = $this->read($writer, '/media/a.mkv');

        self::assertTrue($writer->writePart($source, '/tmp/part.mkv', $this->dir . '/out.mkv', 0.0, 50.0)->isFailure());
        self::assertFileDoesNotExist($this->commands[0][7]);
    }

    public function testAFileWhoseTracksCannotBeReadIsNotCut(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::commandFailure('No tracks'));
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $writer = new SplitPartWriter($probe, $runner, ToolPaths::offPath(), TempPathProviderFactory::under($this->dir), Mp4StreamCopyFactory::unchanged(), new ResultHandler(new SpyLogger()), new SpyLogger());

        self::assertTrue($writer->read('/media/a.mkv', 100.0)->isFailure());
    }

    /** The edit list of an MP4 is read for whether it hides the first frames, and no other container is asked. */
    public function testWhetherAnMp4HidesItsFirstFramesIsRead(): void
    {
        $streams = [self::stream(0, 'video')];
        self::assertFalse($this->read($this->writer($streams), '/media/a.mp4')->hidesFirstFrames);

        $this->hidesFirstFrames = true;
        self::assertTrue($this->read($this->writer($streams), '/media/a.mp4')->hidesFirstFrames);
        self::assertFalse($this->read($this->writer($streams), '/media/a.mkv')->hidesFirstFrames);
    }

    /**
     * An exact H.265 part of a transport stream is copied out of a Matroska file that names no parameter
     * sets, where FFmpeg gives the first frame a decoding time too late for the frames after it, so the
     * copy gives as many frames as are shown out of order their decoding times, one frame apart.
     */
    public function testAnExactH265PartOfATransportStreamGetsItsFirstDecodingTimes(): void
    {
        $video = ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'has_b_frames' => 2, 'r_frame_rate' => '25/1'];
        $said = function (array $stream, string $extension, bool $exactly): ?string {
            $this->commands = [];
            $stream = \App\Core\Utils\Cast::toStringKeyedArray($stream);
            $source = $this->read($this->writer([['index' => 1, 'codec_type' => 'audio'], $stream]), $this->dir . '/a.' . $extension);
            self::assertTrue($this->writer([['index' => 1, 'codec_type' => 'audio'], $stream])->writePart($source, $this->dir . '/part', $this->dir . '/out.' . $extension, 0.0, 60.0, $exactly)->isSuccess());
            $argv = array_last($this->commands) ?? [];
            $at = array_search('-bsf:v:0', $argv, true);

            return $at === false ? null : $argv[$at + 1];
        };

        self::assertSame("setts=pts=PTS:dts='if(lte(N\\,2)\\,STARTPTS-(2-N)*0.040000/TB\\,DTS)'", $said($video, 'ts', true));
        self::assertNotNull($said($video, 'm2ts', true));
        self::assertNull($said($video, 'ts', false), 'a segment of the muxer has its own times');
        self::assertNull($said($video, 'mkv', true));
        self::assertNull($said(['codec_name' => 'h264'] + $video, 'ts', true));
        self::assertNull($said(['has_b_frames' => 0] + $video, 'ts', true), 'no frame is shown out of order');
    }

    /** A chapter is read in the file's own timestamps and kept from the start of the file, as a part's start is, and a cut counts from the video's start. */
    public function testChaptersCountFromTheStartOfTheFile(): void
    {
        $this->videoStart = 10800.921;
        $this->fileStart = 10800.4;
        $read = $this->writer([['index' => 0, 'codec_type' => 'video']], [['start' => 10800.4, 'title' => 'One'], ['start' => 10864.921, 'title' => 'Two']])->read($this->dir . '/Show.mkv', 130.0);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([['start' => 0.0, 'title' => 'One'], ['start' => 64.521, 'title' => 'Two']], $read->getValue()->chapters);
        self::assertSame(0.521, $read->getValue()->videoStart);
    }

    /**
     * A part with a line across one of its cuts takes its subtitle tracks from their own files, each where its own
     * stood and with its own tags and flags, and its picture and its sound from the part alone. The times are kept
     * and moved by hand, because FFmpeg would move the first line of such a file to the start.
     */
    public function testAPartTakesTheTracksOfItsLinesFromTheirOwnFiles(): void
    {
        $streams = [
            self::stream(0, 'video', flags: ['default']),
            self::stream(1, 'subtitle', 'subrip', ['language' => 'eng', 'title' => 'Signs'], ['default', 'forced']),
            self::stream(2, 'audio', 'aac'),
            self::stream(3, 'subtitle', 'arib_caption'),
            self::stream(4, 'subtitle', 'dvb_subtitle', ['language' => 'spa']),
        ];
        $writer = $this->writer($streams, [['start' => 0.0, 'title' => 'One']]);
        $source = $this->read($writer, '/media/a.ts');
        $lines = new \App\MediaProcessing\Splitting\SplitPartLines([1 => ['path' => '/tmp/lines.mkv', 'stream' => 0], 4 => ['path' => '/tmp/lines.mkv', 'stream' => 1]], 1.4, 0.08, $streams);

        self::assertTrue($writer->writePart($source, '/tmp/part.ts', $this->dir . '/out.ts', 26.0, 40.0, lines: $lines)->isSuccess());

        $argv = array_last($this->commands) ?? [];
        self::assertSame(['-y', '-copyts', '-itsoffset', '-1.400000', '-i', '/tmp/part.ts', '-f', 'ffmetadata', '-i'], array_slice($argv, 1, 9));
        self::assertSame(['-itsoffset', '0.080000', '-i', '/tmp/lines.mkv'], array_slice($argv, 11, 4));
        self::assertSame(['0:0', '2:0', '0:2', '0:3', '2:1'], array_values(array_map(static fn(int $at): string => $argv[$at + 1], array_keys($argv, '-map', true))));
        $options = implode(' ', $argv);
        self::assertStringContainsString('-metadata:s:1 language=eng -metadata:s:1 title=Signs -disposition:1 default+forced -metadata:s:4 language=spa -disposition:4 0', $options);
        self::assertStringEndsWith('-map_metadata 0 -map_chapters 1 -c copy -disposition:0 default ' . $this->dir . '/out.ts', $options);
    }

    /** A Matroska part FFmpeg attached the cover to already shows it as a picture, which is attached again and no track. */
    public function testACoverOfAPartWithLinesIsAttachedAgainAndNoTrack(): void
    {
        $streams = [self::stream(0, 'video'), self::stream(1, 'subtitle', 'subrip'), self::stream(2, 'video', 'mjpeg', ['filename' => 'cover.jpg', 'mimetype' => 'image/jpeg'], ['attached_pic'])];
        $writer = $this->writer($streams);
        $source = $this->read($writer, '/media/a.mkv');
        $lines = new \App\MediaProcessing\Splitting\SplitPartLines([1 => ['path' => '/tmp/lines.mkv', 'stream' => 0]], 0.0, 0.0, $streams, [['path' => '/tmp/lines.mkv', 'stream' => 1, 'source' => []]]);

        self::assertTrue($writer->writePart($source, '/tmp/part.mkv', $this->dir . '/out.mkv', 26.0, 40.0, lines: $lines)->isSuccess());

        $argv = array_last($this->commands) ?? [];
        self::assertSame(['0:0', '2:0', '2:1'], array_values(array_map(static fn(int $at): string => $argv[$at + 1], array_keys($argv, '-map', true))));
        self::assertContains('-disposition:2', $argv, 'the added track is the third');
        self::assertContains($source->covers[0]['file'], $argv);
    }

    /** An MP4 takes its cover from the source as well, so the files of the lines come after that. */
    public function testAnMp4PartWithACoverTakesItsLinesFromTheInputAfterTheSource(): void
    {
        $streams = [self::stream(0, 'video'), self::stream(1, 'subtitle', 'mov_text', ['language' => 'eng'])];
        $writer = $this->writer([...$streams, self::stream(2, 'video', 'mjpeg', [], ['attached_pic'])]);
        $source = $this->read($writer, '/media/a.mp4');
        $lines = new \App\MediaProcessing\Splitting\SplitPartLines([1 => ['path' => '/tmp/text.mp4', 'stream' => 0]], 0.0, 0.0, $streams, [
            ['path' => '/tmp/lines.mkv', 'stream' => 0, 'source' => self::stream(7, 'subtitle', 'dvd_subtitle', ['language' => 'spa'], ['forced'])],
        ]);

        self::assertTrue($writer->writePart($source, '/tmp/part.mp4', $this->dir . '/out.mp4', 26.0, 40.0, lines: $lines)->isSuccess());

        $argv = array_last($this->commands) ?? [];
        self::assertSame(['0:0', '3:0', '2:2', '4:0'], array_values(array_map(static fn(int $at): string => $argv[$at + 1], array_keys($argv, '-map', true))));
        self::assertStringEndsWith('-map 4:0 -metadata:s:3 language=spa -disposition:3 forced ' . $this->dir . '/out.mp4', implode(' ', $argv), 'a track the part lacks comes last');
        self::assertSame(['/tmp/part.mp4', '/media/a.mp4', '/tmp/text.mp4', '/tmp/lines.mkv'], array_values(array_filter(array_map(static fn(int $at): string => $argv[$at + 1], array_keys($argv, '-i', true)), static fn(string $input): bool => !str_ends_with($input, '.txt'))));
    }
}
