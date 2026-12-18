<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\StatisticsWriterReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * Mirrors: src/MediaInfo/Services/StatisticsWriterReader.php
 *
 * 742 1 STATISTICS-WRITER-KEPT: ffprobe names the program that wrote a Matroska file's statistics
 * tags, the reader keeps that of the first video stream, and only a file whose tags another program
 * wrote is read. The JSON is ffprobe 6.1.1's for `pe-of-ff` of 735's item 5 on lab guest 1433.
 */
final class StatisticsWriterReaderTest extends TestCase
{
    private const string PE_OF_FF = '{"programs":[],"stream_groups":[],"streams":[{"index":0,"codec_type":"video","tags":{"ENCODER":"Lavc60.31.102 libx264","BPS":"1985571","_STATISTICS_WRITING_APP":"mkvpropedit v82.0 (\'I\'m The President\') 64-bit","_STATISTICS_TAGS":"BPS DURATION NUMBER_OF_FRAMES NUMBER_OF_BYTES"}},{"index":1,"codec_type":"audio","tags":{"language":"eng","_STATISTICS_WRITING_APP":"mkvpropedit v82.0 (\'I\'m The President\') 64-bit"}}]}';

    /** @var list<CommandLine> */
    private array $runs = [];

    public function testTheWriterOfTheFirstVideoStreamIsRead(): void
    {
        $read = $this->reader(self::PE_OF_FF)->read('/media/pe-of-ff.mkv', 30);

        self::assertTrue($read->isSuccess());
        self::assertSame("mkvpropedit v82.0 ('I'm The President') 64-bit", $read->getValue());
        self::assertSame(['-v', 'quiet', '-print_format', 'json', '-show_entries', 'stream=index,codec_type:stream_tags', '/media/pe-of-ff.mkv'], array_slice($this->runs[0]->argv(), 1));
    }

    public function testAStreamNamesItsWriterUnderAKeyWithItsLanguageAndAVideoStreamComesFirst(): void
    {
        $json = '{"streams":[{"index":0,"codec_type":"audio","tags":{"_STATISTICS_WRITING_APP-eng":"mkvmerge v82.0"}},{"index":1,"codec_type":"video","tags":{"_statistics_writing_app-und":"DVDFab13 13.0.6.2"}}]}';

        self::assertSame('DVDFab13 13.0.6.2', StatisticsWriterReader::writerIn($json));
        self::assertSame('mkvmerge v82.0', StatisticsWriterReader::writerIn('{"streams":[{"codec_type":"video","tags":{}},{"codec_type":"audio","tags":{"_STATISTICS_WRITING_APP":"mkvmerge v82.0"}}]}'));
        self::assertSame('', StatisticsWriterReader::writerIn('{"streams":[{"codec_type":"video","tags":{"DURATION":"00:01:00"}}]}'));
        self::assertSame('', StatisticsWriterReader::writerIn('not json'));
    }

    public function testAFileFfprobeCannotReadIsAnAnswerAndATimeoutIsNot(): void
    {
        self::assertSame('', $this->reader('', exitCode: 1)->read('/media/broken.mkv')->getValue());
        self::assertTrue($this->reader('', timedOut: true)->read('/media/slow.mkv')->isFailure());
        self::assertTrue($this->reader('', programRan: false)->read('/media/killed.mkv')->isFailure());
        $runs = count($this->runs);
        self::assertTrue($this->reader(self::PE_OF_FF, ffprobe: __DIR__ . '/no-such-directory/ffprobe')->read('/media/pe-of-ff.mkv')->isFailure());
        self::assertCount($runs, $this->runs, 'a missing ffprobe is not run');
    }

    public function testOnlyARecordThatNeedsTheWriterIsRead(): void
    {
        $reader = $this->reader(self::PE_OF_FF);
        $mkvmerge = self::record('mkvmerge v82.0 (\'I\'m The President\') 64-bit');

        self::assertSame($mkvmerge, $reader->complete($mkvmerge, '/media/src.mkv'));
        self::assertSame([], $this->runs);

        $completed = $reader->complete(self::record('Lavf60.16.100'), '/media/pe-of-ff.mkv');
        self::assertCount(1, $this->runs);
        self::assertSame("mkvpropedit v82.0 ('I'm The President') 64-bit", $completed->videoTracks[0]->statisticsWriter);

        self::assertSame($completed, $reader->complete($completed, '/media/pe-of-ff.mkv'), 'a writer read once is not read again');
        self::assertCount(1, $this->runs);
    }

    private static function record(string $muxer): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, format: 'Matroska', overallBitRate: 2_117_488, encodedApplication: $muxer),
            videoTracks: [new MediaInfoVideo(mediaFileId: 1, bitRate: 1_985_571, width: 1920, height: 1080, streamSize: 14_906_431)],
        );
    }

    private function reader(string $stdout, int $exitCode = 0, bool $timedOut = false, bool $programRan = true, string $ffprobe = PHP_BINARY): StatisticsWriterReader
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(function (CommandLine $command) use ($exitCode): Result {
            $this->runs[] = $command;

            return $exitCode === 0 ? Result::success() : Result::commandFailure('exit ' . $exitCode);
        });
        $runner->method('timedOut')->willReturn($timedOut);
        $runner->method('programRan')->willReturn($programRan);
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('stdout')->willReturn($stdout);

        // PHP's own binary stands in for a present ffprobe, and the stubbed runner never runs it.
        return new StatisticsWriterReader(self::createStub(LoggerInterface::class), $runner, ToolPaths::offPath(), ToolAvailabilityFactory::configured(['ffprobe' => $ffprobe]));
    }
}
