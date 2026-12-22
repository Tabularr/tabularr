<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use App\Core\Files\PageReadEnd;
use App\Core\Files\PageReads;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractor;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageReadsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Covers {@see EmbeddedTextExtractor} with the tools replaced by a runner that records each
 * command line and writes the files that tool would have written.
 */
#[AllowMockObjectsWithoutExpectations]
final class EmbeddedTextExtractorTest extends TestCase
{
    use \Tests\Support\Streaming\AnswersSourceProbes;
    use CreatesTemporaryDirectories;

    /** A PGS stream with one image from 1 s to 2 s. */
    private const string PGS_STREAM = "PG\x00\x01\x5F\x90\x00\x00\x00\x00\x16\x00\x13\x07\x80\x04\x38\x10\x00\x01\x80\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00"
        . "PG\x00\x02\xBF\x20\x00\x00\x00\x00\x16\x00\x0B\x07\x80\x04\x38\x10\x00\x02\x00\x00\x00\x00";

    private string $output;

    /** @var list<list<string>> every command line the runner was handed */
    private array $commands = [];

    /** @var list<bool> */
    private array $runDebugFlags = [];

    /** @var array<string, string> file name suffix => contents the tool writes */
    private array $contents = [];

    private string $mkvmergeJson = '';
    private int $toolExitCode = 0;
    private bool $skipWrites = false;

    /** The reads a move asks to end, or null for a test in which nothing moves. */
    private ?PageReads $pageReads = null;

    /** The tool that is not installed, or null when every tool is. */
    private ?ExternalTool $missing = null;

    /** @var list<array<string, mixed>> */
    private array $ffprobeStreams = [];

    protected function setUp(): void
    {
        $this->output = $this->createTemporaryDirectory('etextract');
        $this->contents = ['.srt' => "1\n00:00:01,000 --> 00:00:02,000\nHi\n", '.ass' => "[Events]\n", '.vtt' => "WEBVTT\n", '.sup' => self::PGS_STREAM];
    }

    public function testAMatroskaVideoIsReadInOneMkvextractPassWithFfmpegForTheWebVttCodec(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([
            ['id' => 0, 'type' => 'video', 'codec_id' => 'V_MPEG4/ISO/AVC', 'uid' => '1'],
            ['id' => 1, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '17362043294275834054'],
            ['id' => 2, 'type' => 'audio', 'codec_id' => 'A_AAC', 'uid' => '3'],
            ['id' => 3, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/ASS', 'uid' => '4'],
            ['id' => 4, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '5'],
            ['id' => 5, 'type' => 'subtitles', 'codec_id' => 'S_VOBSUB', 'uid' => '6'],
            ['id' => 6, 'type' => 'subtitles', 'codec_id' => 'D_WEBVTT/SUBTITLES', 'uid' => '7'],
        ]);

        $result = $this->extractor()->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([false], $this->runDebugFlags);
        $out = $this->output . DIRECTORY_SEPARATOR;
        self::assertSame([
            ['mkvmerge', '-J', '/lib/Movie.mkv'],
            ['mkvextract', 'tracks', '/lib/Movie.mkv', '1:' . $out . 't1.srt', '3:' . $out . 't3.ass', '4:' . $out . 't4.sup'],
            ['ffmpeg', '-nostdin', '-v', 'error', '-y', '-copyts', '-i', '/lib/Movie.mkv', '-map', '0:6', '-c:s', 'copy', $out . 't6.vtt'],
        ], $this->commands);

        self::assertEquals([
            new EmbeddedTextTrack(1, '17362043294275834054', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't1.srt', 'srt'),
            new EmbeddedTextTrack(3, '4', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't3.ass', 'ass'),
            new EmbeddedTextTrack(4, '5', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup', 't4.sup'),
            new EmbeddedTextTrack(5, '6', 'S_VOBSUB', EmbeddedTextTrackKind::Unsupported),
            new EmbeddedTextTrack(6, '7', 'D_WEBVTT/SUBTITLES', EmbeddedTextTrackKind::Text, 't6.vtt', 'vtt'),
        ], $result->getValue());
        self::assertSame('[[1000,2000]]', file_get_contents($out . 't4.timing.json'));
        self::assertSame(self::PGS_STREAM, file_get_contents($out . 't4.sup'));
    }

    /**
     * An MKV's PGS track is read through the reader, which takes it by the index of the lab guest's
     * fixture, so mkvextract never runs and the stream is what mkvextract wrote of it.
     */
    public function testAMatroskaPgsTrackIsReadThroughTheReaderByItsIndex(): void
    {
        $video = __DIR__ . '/../../../../../Fixtures/EmbeddedSubtitles/fixture.mkv';
        $this->mkvmergeJson = $this->mkvmergeTracks([
            ['id' => 0, 'type' => 'video', 'codec_id' => 'V_MPEG4/ISO/AVC', 'uid' => '1'],
            ['id' => 1, 'type' => 'audio', 'codec_id' => 'A_AAC', 'uid' => '2'],
            ['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '3'],
        ]);

        $result = $this->extractor(maxImageBytes: 1 << 24)->extract($video, $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['mkvmerge', '-J', $video]], $this->commands);
        self::assertSame(file_get_contents(dirname($video) . '/t2.sup'), file_get_contents($this->output . DIRECTORY_SEPARATOR . 't2.sup'));
    }

    /**
     * mkvextract writes the times an MKV holds, and the player counts from the first of them, so for
     * an MKV whose clock starts far from 0, as one cut at ten minutes out of a longer recording
     * does, that start is taken off every time of its text, the times inside a WebVTT cue among
     * them. ffmpeg takes it off a picture track.
     */
    public function testTheTracksOfAMatroskaVideoWhoseClockStartsFarFromZeroAreOnThePlayersClock(): void
    {
        $this->contents['.vtt'] = "WEBVTT\n\nNOTE kept\n\n00:10:01.000 --> 00:10:03.000 line:85%\nOne <00:10:02.000>two\n";
        $this->contents['.srt'] = "1\n00:10:01,000 --> 00:10:02,000\nHi\n";
        $this->mkvmergeJson = $this->mkvmergeTracks([
            ['id' => 0, 'type' => 'video', 'codec_id' => 'V_MPEG4/ISO/AVC', 'uid' => '1'],
            ['id' => 1, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '2'],
            ['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/WEBVTT', 'uid' => '3'],
            ['id' => 3, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '4'],
        ]);

        $result = $this->extractor(start: '599.979000')->extract('/lib/Cut.mkv', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $out = $this->output . DIRECTORY_SEPARATOR;
        self::assertSame([
            ['mkvmerge', '-J', '/lib/Cut.mkv'],
            ['mkvextract', 'tracks', '/lib/Cut.mkv', '1:' . $out . 't1.srt', '2:' . $out . 't2.vtt'],
            ['ffmpeg', '-nostdin', '-v', 'error', '-y', '-copyts', '-start_at_zero', '-i', '/lib/Cut.mkv', '-map', '0:3', '-c:s', 'copy', $out . 't3.sup'],
        ], $this->commands);
        self::assertSame("1\n00:00:01,021 --> 00:00:02,021\nHi\n", file_get_contents($out . 't1.srt'));
        self::assertSame("WEBVTT\n\nNOTE kept\n\n00:00:01.021 --> 00:00:03.021 line:85%\nOne <00:00:02.021>two\n", file_get_contents($out . 't2.vtt'));
    }

    public function testAMatroskaCopyInTheTrashKeepsTheIdsOfItsTracks(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 1, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '17362043294275834054']]);

        $result = $this->extractor()->extract('/lib/.trash/Movie.mkv.trashed', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['mkvmerge', '-J', '/lib/.trash/Movie.mkv.trashed'], $this->commands[0]);
        self::assertEquals([new EmbeddedTextTrack(1, '17362043294275834054', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't1.srt', 'srt')], $result->getValue());
    }

    public function testAPgsStreamOverTheSizeLimitKeepsItsTimingAlone(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '9']]);

        $result = $this->extractor(strlen(self::PGS_STREAM) - 1)->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertEquals([new EmbeddedTextTrack(2, '9', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't2.timing.json', 'sup')], $result->getValue());
        self::assertFileDoesNotExist($this->output . DIRECTORY_SEPARATOR . 't2.sup');
    }

    public function testAPgsStreamAtTheSizeLimitIsKept(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '9']]);

        $result = $this->extractor(strlen(self::PGS_STREAM))->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->output . DIRECTORY_SEPARATOR . 't2.sup');
    }

    public function testAMatroskaUidAboveTheIntegerRangeKeepsEveryDigit(): void
    {
        $this->mkvmergeJson = '{"tracks":[{"id":2,"type":"subtitles","properties":{"codec_id":"S_TEXT/UTF8","uid":17362043294275834054}}]}';

        $result = $this->extractor()->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var list<EmbeddedTextTrack> $tracks */
        $tracks = $result->getValue();
        self::assertSame('17362043294275834054', $tracks[0]->uniqueId);
    }

    public function testMkvextractWarningsStillCountAsASuccess(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '9']]);
        $this->toolExitCode = 1;

        self::assertTrue($this->extractor()->extract('/lib/Movie.mkv', $this->output)->isSuccess());
    }

    public function testAnMkvextractErrorFailsTheExtraction(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '9']]);
        $this->toolExitCode = 2;

        self::assertTrue($this->extractor()->extract('/lib/Movie.mkv', $this->output)->isFailure());
    }

    /** A failure names the tool that is not installed, so it is not taken for one of the video. */
    #[DataProvider('toolsNotInstalled')]
    public function testAFailureNamesTheToolThatIsNotInstalled(ExternalTool $tool, string $video): void
    {
        $this->mkvmergeJson = $tool === ExternalTool::MkvMerge ? '' : $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '9']]);
        $this->ffprobeStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        $this->missing = $tool;

        self::assertSame($tool, $this->extractor()->extract($video, $this->output)->getFailureReason());
    }

    /** @return iterable<string, array{ExternalTool, string}> */
    public static function toolsNotInstalled(): iterable
    {
        yield 'mkvmerge' => [ExternalTool::MkvMerge, '/lib/Movie.mkv'];
        yield 'mkvextract' => [ExternalTool::MkvExtract, '/lib/Movie.mkv'];
        yield 'ffprobe' => [ExternalTool::Ffprobe, '/lib/Movie.mp4'];
        yield 'ffmpeg' => [ExternalTool::Ffmpeg, '/lib/Movie.mp4'];
    }

    public function testATextFileTheToolDidNotWriteFailsTheExtraction(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_TEXT/UTF8', 'uid' => '9']]);
        $this->skipWrites = true;

        $result = $this->extractor()->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('track 2', $result->getMessage());
    }

    public function testAPgsStreamThatCannotBeTimedIsListedAsUnsupported(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_HDMV/PGS', 'uid' => '9']]);
        $this->contents['.sup'] = 'not a pgs stream';

        $result = $this->extractor()->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess());
        self::assertEquals([new EmbeddedTextTrack(2, '9', 'S_HDMV/PGS', EmbeddedTextTrackKind::Unsupported)], $result->getValue());
        self::assertFileDoesNotExist($this->output . DIRECTORY_SEPARATOR . 't2.sup');
    }

    public function testAVideoWithOnlyUnreadableTracksRunsNoExtraction(): void
    {
        $this->mkvmergeJson = $this->mkvmergeTracks([['id' => 2, 'type' => 'subtitles', 'codec_id' => 'S_VOBSUB', 'uid' => '9']]);

        $result = $this->extractor()->extract('/lib/Movie.mkv', $this->output);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $this->commands, 'Only mkvmerge -J runs.');
    }

    public function testMkvmergeOutputThatIsNotJsonFails(): void
    {
        $this->mkvmergeJson = 'Error: the file could not be opened';

        self::assertTrue($this->extractor()->extract('/lib/Movie.mkv', $this->output)->isFailure());
    }

    public function testAnotherContainerIsReadWithFfmpegInOnePass(): void
    {
        $this->ffprobeStreams = [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
            ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text'],
            ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle'],
            ['index' => 4, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle'],
            ['index' => 5, 'codec_type' => 'subtitle', 'codec_name' => 'ass'],
        ];

        $result = $this->extractor()->extract('/lib/Movie.mp4', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $out = $this->output . DIRECTORY_SEPARATOR;
        self::assertSame([[
            'ffmpeg', '-nostdin', '-v', 'error', '-y', '-i', '/lib/Movie.mp4',
            '-map', '0:2', '-c:s', 'srt', $out . 't2.srt',
            '-map', '0:3', '-c:s', 'copy', $out . 't3.sup',
            '-map', '0:5', '-c:s', 'copy', $out . 't5.ass',
        ]], $this->commands);
        self::assertEquals([
            new EmbeddedTextTrack(2, null, 'mov_text', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
            new EmbeddedTextTrack(3, null, 'hdmv_pgs_subtitle', EmbeddedTextTrackKind::Timing, 't3.timing.json', 'sup', 't3.sup'),
            new EmbeddedTextTrack(4, null, 'dvd_subtitle', EmbeddedTextTrackKind::Unsupported),
            new EmbeddedTextTrack(5, null, 'ass', EmbeddedTextTrackKind::Text, 't5.ass', 'ass'),
        ], $result->getValue());
    }

    /** FFmpeg lists a cover that is stored before the tracks first, and MediaInfo lists none. */
    public function testACoverBeforeTheTracksMovesNoSubtitle(): void
    {
        $this->ffprobeStreams = [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'mjpeg', 'disposition' => ['attached_pic' => 1]],
            ['index' => 1, 'codec_type' => 'video', 'codec_name' => 'h264'],
            ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text'],
        ];

        $result = $this->extractor()->extract('/lib/Movie.mp4', $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['-map', '0:2', '-c:s', 'srt', $this->output . DIRECTORY_SEPARATOR . 't1.srt'], array_slice($this->commands[0], 7));
        self::assertEquals([new EmbeddedTextTrack(1, null, 'mov_text', EmbeddedTextTrackKind::Text, 't1.srt', 'srt')], $result->getValue());
    }

    public function testAnFfmpegErrorFailsTheExtraction(): void
    {
        $this->ffprobeStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        $this->toolExitCode = 1;

        self::assertTrue($this->extractor()->extract('/lib/Movie.mp4', $this->output)->isFailure());
    }

    public function testAnExtractionThatWritesMoreThanItMayIsStopped(): void
    {
        $this->ffprobeStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        file_put_contents($this->output . '/earlier', str_repeat('x', 2000));

        $result = $this->extractor(maxBytes: 1000)->extract('/lib/Movie.mp4', $this->output);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('it wrote more than', $result->getMessage());
    }

    /**
     * Windows refuses to move a video while a program reads its subtitles, so a move ends the read,
     * and the failure says so rather than that the video could not be read.
     */
    public function testAMoveOfTheVideoEndsTheReadAndSaysSo(): void
    {
        $this->ffprobeStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        $this->pageReads = self::createStub(PageReads::class);
        $this->pageReads->method('during')->willReturnCallback(static fn(string $path, \Closure $read): mixed => $read(static fn(): bool => $path === '/lib/Movie.mp4'));

        $result = $this->extractor()->extract('/lib/Movie.mp4', $this->output);

        self::assertTrue($result->isFailure());
        self::assertSame(PageReadEnd::FileMoves, $result->getFailureReason());
    }

    private function extractor(int $maxImageBytes = 1 << 20, int $maxBytes = 1 << 30, string $start = '0.000000'): EmbeddedTextExtractor
    {
        $logger = self::createStub(LoggerInterface::class);
        $runner = $this->runner();

        return new EmbeddedTextExtractor(
            $runner,
            $this->ffprobe(),
            new PgsTimingReader(),
            ToolPaths::offPath(),
            new ResultHandler($logger),
            $logger,
            self::sourceProbe('{"format":{"start_time":"' . $start . '"},"streams":[{"codec_type":"video","codec_name":"h264"}]}'),
            new SubtitleRetimer(),
            $this->pageReads ?? PageReadsFactory::none(),
            EmbeddedSubtitleReaderFactory::with($runner, $logger),
            $maxImageBytes,
            $maxBytes,
        );
    }

    /** @return Result<null>|null what the runner answers for the tool that is not installed */
    private function refusal(CommandLine $command): ?Result
    {
        return $this->missing !== null && ExternalTool::fromProgram($command->program()) === $this->missing
            ? Result::commandFailure($this->missing->value . ' is not installed')->withFailureReason($this->missing)
            : null;
    }

    private function runner(): CommandRunner&Stub
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command, ?array $environment = null, bool $logDebug = true): Result {
            $this->commands[] = $this->argv($command);
            $this->runDebugFlags[] = $logDebug;

            return $this->refusal($command) ?? Result::success();
        });
        $runner->method('runWatched')->willReturnCallback(function (CommandLine $command, ?int $seconds, \Closure $onOutput, \Closure $shouldStop): Result {
            $argv = $this->argv($command);
            $this->commands[] = $argv;
            if (($refusal = $this->refusal($command)) !== null) {
                return $refusal;
            }
            if ($shouldStop()) {
                return Result::noOp('The command was stopped by its caller.');
            }
            if (!$this->skipWrites) {
                $this->writeOutputs($argv);
            }

            // CommandRunner's contract: MKVToolNix's warning exit 1 is a success.
            $warning = $this->toolExitCode === 1 && ExternalTool::fromProgram($command->program())?->isMkvToolNix() === true;

            return $this->toolExitCode === 0 || $warning
                ? Result::success()
                : Result::commandFailure('Command failed with exit code ' . $this->toolExitCode . '.');
        });
        $runner->method('output')->willReturnCallback(fn(): string => $this->mkvmergeJson);
        $runner->method('returnCode')->willReturnCallback(fn(): int => $this->toolExitCode);
        $runner->method('timedOut')->willReturn(false);

        return $runner;
    }

    private function ffprobe(): FfprobeClient&Stub
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('streamData')->willReturnCallback(fn(): Result => $this->missing === ExternalTool::Ffprobe
            ? Result::commandFailure('ffprobe produced no stream data')->withCause(Result::commandFailure('ffprobe is not installed')->withFailureReason(ExternalTool::Ffprobe))
            : Result::successWithArray($this->ffprobeStreams));

        return $ffprobe;
    }

    /**
     * The program's base name, then its arguments.
     *
     * @return list<string>
     */
    private function argv(CommandLine $command): array
    {
        $argv = $command->argv();
        $argv[0] = pathinfo($argv[0], PATHINFO_FILENAME);

        return array_values($argv);
    }

    /**
     * Writes each output file named in an mkvextract `id:path` argument or as an ffmpeg output.
     *
     * @param list<string> $argv
     */
    private function writeOutputs(array $argv): void
    {
        foreach ($argv as $argument) {
            $path = preg_replace('/^\d+:/', '', $argument) ?? $argument;
            if (!str_starts_with($path, $this->output)) {
                continue;
            }
            file_put_contents($path, $this->contents['.' . pathinfo($path, PATHINFO_EXTENSION)] ?? '');
        }
    }

    /**
     * @param list<array{id: int, type: string, codec_id: string, uid: string}> $tracks
     */
    private function mkvmergeTracks(array $tracks): string
    {
        $rows = array_map(static fn(array $track): array => [
            'id'         => $track['id'],
            'type'       => $track['type'],
            'properties' => ['codec_id' => $track['codec_id'], 'uid' => $track['uid']],
        ], $tracks);

        return (string) json_encode(['tracks' => $rows]);
    }

    public function testMalformedIdentifyOutputFailsBeforeExtraction(): void
    {
        $this->mkvmergeJson = '{broken';
        $result = $this->extractor()->extract('/media/video.mkv', $this->output);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvmerge could not identify', $result->getMessage());
        self::assertCount(1, $this->commands);
    }

}
