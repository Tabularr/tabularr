<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\StatisticsWriterReader;
use App\MediaInfo\Services\StatisticsWriterRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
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
    use CreatesTemporaryDirectories;

    private const string PE_OF_FF = '{"programs":[],"stream_groups":[],"streams":[{"index":0,"codec_type":"video","tags":{"ENCODER":"Lavc60.31.102 libx264","BPS":"1985571","_STATISTICS_WRITING_APP":"mkvpropedit v82.0 (\'I\'m The President\') 64-bit","_STATISTICS_TAGS":"BPS DURATION NUMBER_OF_FRAMES NUMBER_OF_BYTES"}},{"index":1,"codec_type":"audio","tags":{"language":"eng","_STATISTICS_WRITING_APP":"mkvpropedit v82.0 (\'I\'m The President\') 64-bit"}}]}';

    /**
     * The ffprobe stand-in of the tests of many files. A file under `/ok/` answers a writer once
     * three of them have begun, however long a busy computer takes to start them, and logs when it
     * ran, `/fail/` fails as ffprobe does on a file it cannot open, and `/hang/` says that it runs
     * and never answers. One that is read alone, with too few beside it, answers after 20 seconds.
     */
    private const string STAND_IN = <<<'PHP'
        <?php
        $path = $argv[count($argv) - 1];
        $name = pathinfo($path, PATHINFO_FILENAME);
        if (str_contains($path, '/fail/')) {
            echo "{\n\n}\n";
            exit(1);
        }
        if (str_contains($path, '/hang/')) {
            file_put_contents('__RECORDS__/hung.log', $name . "\n", FILE_APPEND | LOCK_EX);
            sleep(30);
            exit(0);
        }
        $began = microtime(true);
        touch('__RECORDS__/began-' . $name);
        while (str_contains($path, '/ok/') && count(glob('__RECORDS__/began-*')) < 3 && microtime(true) - $began < 20) {
            usleep(10000);
        }
        file_put_contents('__RECORDS__/runs.log', sprintf("%.6f %.6f\n", $began, microtime(true)), FILE_APPEND | LOCK_EX);
        echo json_encode(['streams' => [['index' => 0, 'codec_type' => 'video', 'tags' => ['_STATISTICS_WRITING_APP' => 'mkvpropedit v92.0 for ' . $name]]]]), "\n";
        PHP;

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
        self::assertSame('', StatisticsWriterReader::writerIn('{"streams":[]}'));
        self::assertNull(StatisticsWriterReader::writerIn('not json'));
        self::assertNull(StatisticsWriterReader::writerIn('{}'));
    }

    /**
     * Only a read ffprobe finished with a list of streams is an answer. A file on a share
     * that went away or locked for a moment makes ffprobe fail, and storing '' then would take the
     * file as read with no writer named until its MediaInfo is read again.
     */
    public function testOnlyAReadThatEndsWithAListOfStreamsIsAnAnswer(): void
    {
        self::assertSame('', $this->reader('{"streams":[{"index":0,"codec_type":"video","tags":{}}]}')->read('/media/plain.mkv')->getValue());
        self::assertTrue($this->reader("{\n\n}\n", exitCode: 1)->read('/media/gone.mkv')->isFailure(), 'ffprobe failed');
        self::assertTrue($this->reader('')->read('/media/empty.mkv')->isFailure(), 'ffprobe wrote nothing');
        self::assertTrue($this->reader('{}')->read('/media/nothing.mkv')->isFailure(), 'ffprobe listed no streams');
        self::assertTrue($this->reader(self::PE_OF_FF, crashed: true)->read('/media/crashed.mkv')->isFailure(), 'ffprobe crashed');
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

    /**
     * The writers of many files are read by as many ffprobe
     * processes at once as the caller allows, each answer by its file's key, and a read that fails
     * is no answer while the others still are. The limit is far past what any read here takes, because
     * one of 3 seconds ended reads that a busy computer had only begun.
     */
    public function testManyFilesAreReadAsManyAtOnceAsAllowedEachByItsKey(): void
    {
        [$reader, $records] = $this->overAStandIn(self::createStub(LoggerInterface::class));
        $paths = [];
        foreach ([11, 12, 13, 14, 15, 16] as $id) {
            $paths[$id] = '/ok/' . $id . '.mkv';
        }
        $paths[20] = '/fail/20.mkv';

        $answers = $reader->readMany($paths, 3, 300);

        self::assertSame(array_keys($paths), array_keys($answers));
        foreach ([11, 12, 13, 14, 15, 16] as $id) {
            self::assertTrue($answers[$id]->isSuccess(), (string) $id);
            self::assertSame('mkvpropedit v92.0 for ' . $id, $answers[$id]->getValue());
        }
        self::assertTrue($answers[20]->isFailure(), 'a read that failed is no answer');
        self::assertSame(3, self::mostAtOnce($records), 'as many reads at once as allowed, and no more');
    }

    /**
     * A read that passes its time is no answer, and the file after it is still read where the caller
     * names no run. The reader's clock stands still until the stand-in says that it hangs, and is then
     * past the limit, so only the read that hangs meets it.
     */
    public function testAReadThatPassesItsTimeIsNoAnswerAndTheNextFileIsStillRead(): void
    {
        $clock = new class implements MonotonicClock {
            public string $hung = '';

            #[\Override]
            public function now(): float
            {
                clearstatcache();

                return is_file($this->hung) ? 1000.0 : 0.0;
            }
        };
        [$reader, $records] = $this->overAStandIn(self::createStub(LoggerInterface::class), $clock);
        $clock->hung = $records . '/hung.log';
        // The two other reads the file after it waits for.
        touch($records . '/began-a');
        touch($records . '/began-b');

        $answers = $reader->readMany([21 => '/hang/21.mkv', 11 => '/ok/11.mkv'], 1, 300);

        self::assertTrue($answers[21]->isFailure(), 'a read that passed its time is no answer');
        self::assertTrue($answers[11]->isSuccess(), $answers[11]->getMessage());
        self::assertSame('mkvpropedit v92.0 for 11', $answers[11]->getValue());
    }

    /**
     * An ffprobe that hangs holds a run once: the first read that passes its limit ends the reads of the run,
     * those still running included, and the run's later calls read nothing. The run says so in one line.
     */
    public function testAHangingReadEndsTheReadsOfItsRun(): void
    {
        $logger = new SpyLogger();
        [$reader, $records] = $this->overAStandIn($logger);
        $paths = [];
        foreach (range(1, 6) as $id) {
            $paths[$id] = '/hang/' . $id . '.mkv';
        }
        $run = new StatisticsWriterRun();

        $answers = $reader->readMany($paths, 2, 2, $run);

        self::assertSame(array_keys($paths), array_keys($answers));
        foreach ($answers as $answer) {
            self::assertTrue($answer->isFailure(), 'a file that got no answer stays owed');
        }
        self::assertTrue($run->isOver());
        self::assertTrue($reader->readMany([7 => '/hang/7.mkv'], 2, 30, $run)[7]->isFailure(), 'a later call of the run starts no read');
        self::assertLessThanOrEqual(2, count(@file($records . '/hung.log') ?: []), 'the two reads at once are the only ones that started');
        self::assertCount(1, $logger->messagesAt(LogLevel::Info));
        self::assertStringContainsString('ffprobe did not finish within 2 seconds', $logger->messagesAt(LogLevel::Info)[0]);
    }

    /** A scan with one worker reads the writers one after another, and leaves the rest the same way. */
    public function testAHangingReadOfOneFileEndsTheRunToo(): void
    {
        $run = new StatisticsWriterRun();
        $reader = $this->reader('', timedOut: true);

        self::assertEquals(self::record('HandBrake 1.9.2'), $reader->complete(self::record('HandBrake 1.9.2'), '/a.mkv', $run));
        self::assertCount(1, $this->runs);
        self::assertTrue($run->isOver());
        $reader->complete(self::record('HandBrake 1.9.2'), '/b.mkv', $run);
        self::assertCount(1, $this->runs);
        $reader->complete(self::record('HandBrake 1.9.2'), '/c.mkv', new StatisticsWriterRun());
        self::assertCount(2, $this->runs, 'the next run asks again');
    }

    /** @return array{StatisticsWriterReader, string} A reader whose ffprobe is the stand-in, and the folder it logs its runs in. */
    private function overAStandIn(LoggerInterface $logger, MonotonicClock $clock = new SystemMonotonicClock()): array
    {
        $directory = $this->createTemporaryDirectory('statistics-writer-reads');
        $records = $directory . '/records';
        mkdir($records);
        $script = $directory . '/stand-in-ffprobe.php';
        file_put_contents($script, str_replace('__RECORDS__', addslashes($records), self::STAND_IN));
        $tempPaths = self::createStub(TempPathProvider::class);
        $tempPaths->method('getProcessTempDir')->willReturn($directory);

        return [new StatisticsWriterReader(
            $logger,
            self::createStub(CommandRunner::class),
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(['ffprobe' => __DIR__ . '/no-such-directory/ffprobe']),
            $clock,
            $tempPaths,
            CommandLine::create(PHP_BINARY)->with($script),
        ), $records];
    }

    /** The most stand-in runs whose times overlap, from the start and end each one logged. */
    private static function mostAtOnce(string $records): int
    {
        $events = [];
        foreach (file($records . '/runs.log', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$began, $ended] = array_map('floatval', explode(' ', $line));
            $events[] = [$began, 1];
            $events[] = [$ended, -1];
        }
        usort($events, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $now = 0;
        $most = 0;
        foreach ($events as [, $step]) {
            $now += $step;
            $most = max($most, $now);
        }

        return $most;
    }

    private static function record(string $muxer): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, format: 'Matroska', overallBitRate: 2_117_488, encodedApplication: $muxer),
            videoTracks: [new MediaInfoVideo(mediaFileId: 1, bitRate: 1_985_571, width: 1920, height: 1080, streamSize: 14_906_431)],
        );
    }

    private function reader(string $stdout, int $exitCode = 0, bool $timedOut = false, bool $programRan = true, string $ffprobe = PHP_BINARY, bool $crashed = false): StatisticsWriterReader
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(function (CommandLine $command) use ($exitCode): Result {
            $this->runs[] = $command;

            return $exitCode === 0 ? Result::success() : Result::commandFailure('exit ' . $exitCode);
        });
        $runner->method('timedOut')->willReturn($timedOut);
        $runner->method('programRan')->willReturn($programRan);
        $runner->method('crashed')->willReturn($crashed);
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('stdout')->willReturn($stdout);

        // PHP's own binary stands in for a present ffprobe, and the stubbed runner never runs it.
        return new StatisticsWriterReader(
            self::createStub(LoggerInterface::class),
            $runner,
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(['ffprobe' => $ffprobe]),
            new SystemMonotonicClock(),
            self::createStub(TempPathProvider::class),
        );
    }
}
