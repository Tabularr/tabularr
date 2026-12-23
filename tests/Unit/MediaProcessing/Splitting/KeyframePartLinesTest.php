<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\ExactCutFiles;
use App\MediaProcessing\Splitting\KeyframePartLines;
use App\MediaProcessing\Splitting\MatroskaVideoMerge;
use App\MediaProcessing\Splitting\SplitPartLines;
use App\MediaProcessing\Splitting\SubtitleLinesAtCuts;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * The subtitle tracks a part of a split on keyframes takes from files of their own, because a line runs
 * across one of its cuts. FFmpeg's segment muxer left such a line whole in the part before the cut and out
 * of the part after it.
 */
final class KeyframePartLinesTest extends TestCase
{
    private const array STREAMS = [
        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'], ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac'],
        ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip'], ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'arib_caption'],
        ['index' => 4, 'codec_type' => 'subtitle', 'codec_name' => 'dvb_subtitle'],
    ];

    /** @var array<string, array{start: float, fileStart: float, packets: list<array{float, bool}>, places: list<array{int, int}|null>}> What FFprobe reads of each file, by its name. */
    private array $files = [];

    private bool $isCrossed = true;

    /** @var list<array{list<array{number: int, codec: string, from: float|null}>, float, float|null}> */
    private array $read = [];

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var list<string> */
    private array $recorded = [];

    private string $packets = '';

    protected function setUp(): void
    {
        // A file whose sound starts 0.021 seconds before its video, and the second part FFmpeg cut from it.
        $this->files['Show.mkv'] = ['start' => 0.0, 'fileStart' => -0.021, 'packets' => [[0.0, true], [24.0, true], [24.04, false], [26.0, true], [26.04, false], [26.08, true], [28.0, true]], 'places' => [null, [100, 700], [800, 50], [9000, 900], null, [9900, 333], null]];
        $this->files['Show_001.mkv'] = ['start' => 0.08, 'fileStart' => 0.0, 'packets' => [[0.0, true], [0.04, false]], 'places' => [[50, 900], [950, 20]]];
        $this->files['Show_000.mkv'] = ['start' => 0.021, 'fileStart' => 0.0, 'packets' => [[0.0, true]], 'places' => [[50, 100]]];
    }

    /** Every kind of subtitle Matroska takes is written beside the parts, but for an ARIB caption, and of an MP4 its VobSub tracks alone. */
    public function testTheCommandThatCutsWritesTheSubtitlesTooWhereMatroskaTakesThem(): void
    {
        $options = KeyframePartLines::options(self::STREAMS, '/media/Show.mkv', '/tmp/lines.mkv');

        self::assertSame(['-map', '0:2', '-map', '0:4', '-c', 'copy'], array_slice($options, 0, 6));
        self::assertSame('/tmp/lines.mkv', array_last($options));
        self::assertStringNotContainsString('noise', implode(' ', $options), 'whole, because where the parts start is not known yet');
        self::assertSame([], KeyframePartLines::options(self::STREAMS, '/media/Show.mp4', '/tmp/lines.mkv'));
        self::assertSame(['-map', '0:1'], array_slice(KeyframePartLines::options([['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle']], '/media/Show.MP4', '/tmp/lines.mkv'), 0, 2));
    }

    /**
     * FFmpeg's list says a part starts 0.059 seconds after its keyframe in a file of H.264 with sound, so the
     * keyframe is looked for in the source: that of as many bytes as the part's first picture, though another
     * stands nearer, or the last one before the time listed where the bytes do not tell.
     */
    public function testAPartStartsOnTheKeyframeItsFirstPictureIs(): void
    {
        $parts = ['/tmp/Show_000.mkv', '/tmp/Show_001.mkv', '/tmp/Show_001.mkv'];
        $starts = $this->lines()->starts('/media/Show.mkv', [0.0, 26.101, null], $parts);
        self::assertTrue($starts->isSuccess(), $starts->getMessage());
        self::assertSame([null, 26.021, null], array_map(static fn(?float $start): ?float => $start === null ? null : round($start, 3), $starts->getValue()));

        $this->files['Show_001.mkv']['places'] = [];
        self::assertEqualsWithDelta(26.101, $this->lines()->starts('/media/Show.mkv', [0.0, 26.101], $parts)->getValue()[1], 0.0001);
        self::assertTrue($this->lines()->starts('/media/Show.mkv', [0.0, 60.0], $parts)->isFailure(), 'no keyframe stands near');
    }

    /** The lines are counted from the first picture of the part, which FFmpeg shows 0.08 seconds into it, and an ARIB track stays the part's own. */
    public function testAPartWithALineAcrossItsCutTakesItsTracksFromAFileOfTheirOwn(): void
    {
        $lines = $this->ofPart('/tmp/Show_001.mkv', 26.021, 40.0);

        self::assertInstanceOf(SplitPartLines::class, $lines);
        self::assertSame([2 => ['path' => '/tmp/Show_001.mkv-lines.mkv.tabularr-part', 'stream' => 0], 4 => ['path' => '/tmp/Show_001.mkv-lines.mkv.tabularr-part', 'stream' => 1]], $lines->tracks);
        self::assertSame([0.0, 0.08], [$lines->partStart, $lines->pictureAt]);
        self::assertSame([[[['number' => 1, 'codec' => 'subrip', 'from' => 26.021], ['number' => 2, 'codec' => 'dvb_subtitle', 'from' => 26.021]], 26.021, 40.0]], $this->read);
        self::assertSame(['/tmp/Show_001.mkv-lines.mkv.tabularr-part'], $this->recorded, 'a stopped run cleans it up');
    }

    /** The first part holds no line from before it, and its picture stands 0.021 seconds after the start of the source. */
    public function testTheFirstPartIsReadFromItsFirstPicture(): void
    {
        self::assertSame(0.021, $this->ofPart('/tmp/Show_000.mkv', null, 26.021)?->pictureAt);
        self::assertSame([[[['number' => 1, 'codec' => 'subrip', 'from' => null], ['number' => 2, 'codec' => 'dvb_subtitle', 'from' => null]], 0.021, 26.021]], $this->read);
    }

    /** The lead-in of the sound gives a part a start below zero, which it keeps, and a part of a transport stream starts later and is moved to zero. */
    public function testAPartIsMovedOnlyWhereItStartsLaterThanAtZero(): void
    {
        foreach ([[-0.021, 0.059, 0.0, 0.059], [1.4, 1.48, 1.4, 0.08]] as [$fileStart, $start, $moved, $pictureAt]) {
            $this->files['Show_001.mkv'] = ['start' => $start, 'fileStart' => $fileStart] + $this->files['Show_001.mkv'];
            $lines = $this->ofPart('/tmp/Show_001.mkv', 26.021, 40.0);
            self::assertEqualsWithDelta([$moved, $pictureAt], [$lines?->partStart, $lines?->pictureAt], 0.000001);
        }
    }

    /** FFmpeg writes no VobSub track into an MP4 or a VOB in which none of its lines starts, so the part gets the track with the line that runs into it. */
    public function testATrackThePartLacksIsAddedToIt(): void
    {
        $streams = [...self::STREAMS, ['index' => 5, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle', 'tags' => ['language' => 'eng']], ['index' => 6, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle', 'tags' => ['language' => 'spa']]];
        $inPart = [...self::STREAMS, ['index' => 5, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle', 'tags' => ['language' => 'spa']]];

        $lines = $this->lines($inPart)->ofPart('/media/Show.mkv', $streams, '/tmp/lines.mkv', [], '/tmp/Show_001.mkv', 26.021, null, new ExactCutFiles(static function (): void {}, static function (): void {}));

        self::assertTrue($lines->isSuccess(), $lines->getMessage());
        self::assertSame([2 => 0, 4 => 1, 5 => 3], array_map(static fn(array $track): int => $track['stream'], $lines->getValue()->tracks ?? []));
        self::assertSame([['path' => '/tmp/Show_001.mkv-lines.mkv.tabularr-part', 'stream' => 2, 'source' => $streams[5]]], $lines->getValue()?->added);
    }

    /** A part no line crosses is not copied again. */
    public function testAPartWithoutALineAcrossItsCutsKeepsItsOwnTracks(): void
    {
        $this->isCrossed = false;

        self::assertNull($this->ofPart('/tmp/Show_001.mkv', 26.021, 40.0));
        self::assertSame([], $this->recorded);
    }

    /** The text of an MP4, which Matroska does not hold, is copied from the source from the first picture of the part on, once a line crosses a cut. */
    public function testTheTextOfAnMp4IsCopiedFromTheSourceForThePart(): void
    {
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text']];
        $this->files['Show.mp4'] = $this->files['Show.mkv'];
        $this->files['Show_001.mp4'] = $this->files['Show_001.mkv'];
        $this->packets = '{"packets":[{"stream_index":1,"pts_time":"20.0","duration_time":"4.0","size":"2"},{"stream_index":1,"pts_time":"24.0","duration_time":"3.5","size":"9"},{"stream_index":2,"pts_time":"1.0","duration_time":"99.0","size":"9"}]}';
        $text = $this->lines()->mp4Text($streams, '/media/Show.mp4');
        self::assertTrue($text->isSuccess(), $text->getMessage());
        self::assertEqualsWithDelta([1 => [[24.021, 27.521]]], $text->getValue(), 0.0001, 'an empty sample between two lines is none, and the times count from the start of the file');

        $lines = $this->ofPart('/tmp/Show_001.mp4', 26.021, 40.0, $streams, $text->getValue(), '/media/Show.mp4', null);

        self::assertSame([1 => ['path' => '/tmp/Show_001.mp4-text.mp4.tabularr-part', 'stream' => 0]], $lines?->tracks);
        $copy = array_last($this->commands) ?? [];
        self::assertSame(['-y', '-copyts', '-seek_timestamp', '1', '-ss', '26.000000', '-itsoffset', '-26.000000', '-i', '/media/Show.mp4', '-map', '0:1'], array_slice($copy, 1, 12));
        self::assertSame(['-t', '13.979000'], array_slice($copy, (int) array_search('-t', $copy, true), 2));
        self::assertNull($this->ofPart('/tmp/Show_001.mp4', 28.0, 40.0, $streams, $text->getValue(), '/media/Show.mp4', null), 'the line is over by then');
        self::assertSame([], $this->lines()->mp4Text(self::STREAMS, '/media/Show.mkv')->getValue());
    }

    /** A part with a track the file has not, and a file of the lines that cannot be read, are failures, which leave the part as FFmpeg cut it. */
    public function testWhatCannotBeReadFails(): void
    {
        $files = new ExactCutFiles(static function (): void {}, static function (): void {});
        $this->files['Show_001.mkv']['packets'] = [[0.04, false]];
        self::assertTrue($this->lines()->ofPart('/media/Show.mkv', self::STREAMS, '/tmp/lines.mkv', [], '/tmp/Show_001.mkv', 26.021, null, $files)->isFailure(), 'no keyframe at its start');
        $fewer = $this->lines([...self::STREAMS, ['index' => 5, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']])->ofPart('/media/Show.mkv', self::STREAMS, '/tmp/lines.mkv', [], '/tmp/Show_000.mkv', 26.021, null, $files);
        self::assertTrue($fewer->isFailure());
        self::assertSame('A part does not hold the subtitle tracks of the file', $fewer->getMessage());
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @param array<int, list<array{float, float}>> $text
     */
    private function ofPart(string $part, ?float $from, ?float $to, array $streams = self::STREAMS, array $text = [], string $source = '/media/Show.mkv', ?string $lines = '/tmp/lines.mkv'): ?SplitPartLines
    {
        $result = $this->lines($streams)->ofPart($source, $streams, $lines, $text, $part, $from, $to, new ExactCutFiles(function (string $path): void {
            $this->recorded[] = $path;
        }, static function (): void {}));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param list<array<string, mixed>> $streams The streams FFprobe reads of a part. */
    private function lines(array $streams = self::STREAMS): KeyframePartLines
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoTiming')->willReturnCallback(fn(string $path): Result => Result::successWithArray(['frame' => 0.04] + $this->files[basename($path)]));
        $ffprobe->method('videoPackets')->willReturnCallback(fn(string $path): Result => Result::successWithArray($this->files[basename($path)]));
        $ffprobe->method('streamData')->willReturn(Result::successWithArray($streams));
        $atCuts = self::createStub(SubtitleLinesAtCuts::class);
        $atCuts->method('isCrossed')->willReturnCallback(function (string $path, array $tracks, float $start, ?float $end): Result {
            /** @var list<array{number: int, codec: string, from: float|null}> $tracks */
            $this->read[] = [$tracks, $start, $end];

            return Result::successWithBool($this->isCrossed);
        });
        $atCuts->method('eachCluster')->willReturn(Result::success());
        $matroska = self::createStub(MatroskaVideoMerge::class);
        $matroska->method('withClusters')->willReturnCallback(static function (string $path, string $output, \Closure $fill): Result {
            $fill(static function (): void {});

            return Result::success();
        });
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->commands[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(fn(): string => $this->packets);

        return new KeyframePartLines($atCuts, $matroska, $ffprobe, $runner, ToolPaths::offPath(), self::createStub(ResultHandler::class));
    }
}
