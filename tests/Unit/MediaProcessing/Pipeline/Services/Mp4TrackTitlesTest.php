<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** A copy of an MP4 sets every track title MediaInfo reads, because FFmpeg reads none. */
final class Mp4TrackTitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array STREAMS = [
        ['index' => 0, 'codec_type' => 'video'],
        ['index' => 1, 'codec_type' => 'audio'],
        ['index' => 2, 'codec_type' => 'audio'],
        ['index' => 3, 'codec_type' => 'subtitle'],
    ];

    /** @param list<array<string, string>> $tracks */
    private function titles(array $tracks, ?FfprobeClient $probe = null): Mp4TrackTitles
    {
        return $this->reading((string) json_encode(['media' => ['track' => $tracks]]), $probe);
    }

    private function reading(string $output, ?FfprobeClient $probe = null): Mp4TrackTitles
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('stdout')->willReturn($output);
        if ($probe === null) {
            $probe = self::createStub(FfprobeClient::class);
            $probe->method('streamData')->willReturn(Result::successWithArray(self::STREAMS));
        }

        return new Mp4TrackTitles($runner, ToolPaths::offPath(), $probe, new ResultHandler(new SpyLogger()));
    }

    /** @return list<array<string, string>> */
    private function tracks(): array
    {
        return [
            ['@type' => 'General', 'Title' => 'A Film'],
            ['@type' => 'Video', 'StreamOrder' => '0', 'Title' => 'Picture'],
            ['@type' => 'Audio', 'StreamOrder' => '1', 'Title' => 'English'],
            ['@type' => 'Audio', 'StreamOrder' => '2'],
            ['@type' => 'Text', 'StreamOrder' => '3', 'Title' => 'Signs'],
        ];
    }

    private function command(string ...$maps): CommandLine
    {
        $command = CommandLine::create('ffmpeg')->with('-y', '-i', '/media/a.mp4');
        foreach ($maps as $map) {
            $command = $command->with('-map', $map);
        }

        return $command->with('-c', 'copy', '/tmp/out.mp4');
    }

    public function testAFileThatNamesOthersIsNotGivenToMediaInfoOnWindows(): void
    {
        $path = $this->createTemporaryDirectory('mp4-track-titles') . '/a.mp4';
        file_put_contents($path, "#EXTM3U\nsegment.ts\n");
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $titles = new Mp4TrackTitles($runner, ToolPaths::offPath(), self::createStub(FfprobeClient::class), new ResultHandler(new SpyLogger()), HostPlatform::Windows);

        $read = $titles->read($path);

        self::assertTrue($read->isFailure());
        self::assertStringContainsString('It is a playlist, which names other files.', $read->getMessage());
    }

    public function testEachTitleIsReadByStreamOrder(): void
    {
        $read = $this->titles($this->tracks())->read('/media/a.mp4');

        self::assertTrue($read->isSuccess());
        self::assertSame([0 => 'Picture', 1 => 'English', 3 => 'Signs'], $read->getValue());
    }

    /** MediaInfo joins the role and the sample flags of a forced text track with a slash. */
    public function testAForcedTextTrackIsToldFromTheOthers(): void
    {
        $described = $this->titles([
            ['@type' => 'Audio', 'StreamOrder' => '1', 'Title' => 'English', 'Forced' => 'No'],
            ['@type' => 'Text', 'StreamOrder' => '2', 'Forced' => 'Yes / No'],
            ['@type' => 'Text', 'StreamOrder' => '3', 'Forced' => 'Yes'],
            ['@type' => 'Text', 'StreamOrder' => '4'],
            ['@type' => 'Menu', 'StreamOrder' => '5'],
        ])->describe('/media/a.mp4');

        self::assertTrue($described->isSuccess());
        self::assertSame([
            1 => ['title' => 'English', 'forced' => false],
            2 => ['title' => '', 'forced' => true],
            3 => ['title' => '', 'forced' => true],
            4 => ['title' => '', 'forced' => false],
        ], $described->getValue());
    }

    public function testAKeptTrackKeepsItsTitleAndLosesItsHandlerName(): void
    {
        $prepared = $this->titles($this->tracks())->prepare($this->command('0', '-0:1'), '/media/a.mp4', 'mp4');

        self::assertTrue($prepared->isSuccess());
        self::assertSame([
            'ffmpeg', '-y', '-i', '/media/a.mp4',
            '-metadata:s:0', 'title=Picture', '-metadata:s:0', 'handler_name=',
            '-metadata:s:2', 'title=Signs', '-metadata:s:2', 'handler_name=',
            '-map', '0', '-map', '-0:1', '-c', 'copy', '/tmp/out.mp4',
        ], $prepared->getValue()->argv());
    }

    /** FFmpeg lists a cover that is stored before the tracks first, and MediaInfo lists none. */
    public function testACoverBeforeTheTracksMovesNoTitle(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray([
            ['index' => 0, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1]],
            ...array_map(static fn(array $stream): array => ['index' => $stream['index'] + 1] + $stream, self::STREAMS),
        ]));
        $titles = $this->titles($this->tracks(), $probe);

        $whole = $titles->prepare($this->command('0'), '/media/a.mp4', 'mp4', [2 => 'Commentary']);
        self::assertSame([
            '-metadata:s:1', 'title=Picture', '-metadata:s:1', 'handler_name=',
            '-metadata:s:2', 'title=English', '-metadata:s:2', 'handler_name=',
            '-metadata:s:3', 'title=Commentary', '-metadata:s:3', 'handler_name=',
            '-metadata:s:4', 'title=Signs', '-metadata:s:4', 'handler_name=',
        ], array_slice($whole->getValue()->argv(), 4, 16));

        $edited = $titles->prepare($this->command('0:1', '0:4', '0:0'), '/media/a.mp4', 'mp4');
        self::assertSame([
            '-metadata:s:0', 'title=Picture', '-metadata:s:0', 'handler_name=',
            '-metadata:s:1', 'title=Signs', '-metadata:s:1', 'handler_name=', '-map',
        ], array_slice($edited->getValue()->argv(), 4, 9));
    }

    public function testANewTitleReplacesTheFilesOwn(): void
    {
        $prepared = $this->titles($this->tracks())->prepare($this->command('0:1', '0:3'), '/media/a.mp4', 'mp4', [1 => '', 3 => 'Songs']);

        self::assertTrue($prepared->isSuccess());
        self::assertSame(
            ['-metadata:s:0', 'title=', '-metadata:s:0', 'handler_name=', '-metadata:s:1', 'title=Songs', '-metadata:s:1', 'handler_name='],
            array_slice($prepared->getValue()->argv(), 4, 8),
        );
    }

    /** FFmpeg's muxer for the name writes no title. */
    public function testAnM4vIsWrittenByTheMp4Muxer(): void
    {
        $titles = $this->titles($this->tracks());
        $named = $this->command('0')->with('-f', 'mp4');
        $split = CommandLine::create('ffmpeg')->with('-i', '/media/a.m4v', '-map', '0', '-f', 'segment', 'part_%03d.m4v');

        self::assertContains('-f', $titles->prepare($this->command('0'), '/media/a.m4v', 'm4v')->getValue()->argv());
        self::assertCount(1, array_keys($titles->prepare($named, '/media/a.m4v', 'm4v')->getValue()->argv(), '-f', true));
        self::assertContains('-segment_format', $titles->prepare($split, '/media/a.m4v', 'm4v')->getValue()->argv());
        self::assertNotContains('-f', $titles->prepare($this->command('0'), '/media/a.m4v', 'mp4')->getValue()->argv());
    }

    public function testAnotherContainerRunsNothing(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $titles = new Mp4TrackTitles($runner, ToolPaths::offPath(), self::createStub(FfprobeClient::class), new ResultHandler(new SpyLogger()));
        $command = $this->command('0');

        self::assertSame($command, $titles->prepare($command, '/media/a.mkv', 'mkv')->getValue());
    }

    public function testAFileWithNoTitlesLeavesTheCommand(): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects(self::never())->method('streamData');
        $command = $this->command('0');

        self::assertSame($command, $this->titles([['@type' => 'Audio', 'StreamOrder' => '0']], $probe)->prepare($command, '/media/A.M4V', 'M4V')->getValue());
    }

    /** A copy that cannot tell the titles would clear them. */
    public function testATitleReadThatFailsStopsTheCopy(): void
    {
        self::assertTrue($this->reading('not JSON')->prepare($this->command('0'), '/media/a.mov', 'mov')->isFailure());
    }

    public function testAProbeThatFailsStopsTheCopy(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::commandFailure('Probe failed'));

        self::assertTrue($this->titles($this->tracks(), $probe)->prepare($this->command('0'), '/media/a.mp4', 'mp4')->isFailure());
    }
}
