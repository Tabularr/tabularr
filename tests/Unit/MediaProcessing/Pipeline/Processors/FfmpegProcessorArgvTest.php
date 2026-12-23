<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * The ffmpeg argument vector, asserted as a list of argv elements rather than as a
 * rendered command string.
 *
 * {@see FfmpegProcessorTest} asserts substrings of `CommandLine::render()`, which is the
 * form built for a human reading a log line. What ffmpeg actually receives is
 * `CommandLine::argv()`. One element per argument, handed straight to `proc_open()`,
 * and a substring match cannot tell "the maps are all there, in order" from "one of them
 * is gone". A dropped `-map` or `-c copy` silently re-encodes or loses a stream, so the
 * whole vector is pinned here.
 */
final class FfmpegProcessorArgvTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> */
    private array $argvs = [];

    /** @var SubtitleContainerAnalyzer&Stub */ private SubtitleContainerAnalyzer $analyzer;
    /** @var OutputTempPathProvider&Stub */ private OutputTempPathProvider $tempPaths;

    private FfmpegProcessor $processor;
    private SpyLogger $logger;
    private string $tempFile = '/tmp/proc/movie.mkv';
    private string $mediaInfoJson = '{"media":{"track":[]}}';

    /** @var list<int> */
    private array $pictures = [];

    protected function setUp(): void
    {
        $this->argvs = [];
        $this->logger = new SpyLogger();

        // Answers with the container it was ASKED for. What the provider does with that
        //, a hidden `.tmp` beside the source, a random suffix, the free-space check, is
        // its own test's business; what matters here is which container ffmpeg is pointed
        // at, and this makes that visible in the argv the assertions read.
        $this->tempPaths = self::createStub(OutputTempPathProvider::class);
        $this->tempPaths->method('forSource')->willReturnCallback(
            fn(string $source, ?string $extension = null): Result => Result::successWithString(
                '/tmp/proc/' . pathinfo($source, PATHINFO_FILENAME)
                . '.' . ($extension ?? pathinfo($source, PATHINFO_EXTENSION)),
            ),
        );

        $this->analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $this->analyzer->method('planMp4SubtitleMapping')->willReturn(['includeIndexes' => [], 'skipped' => []]);

        $this->processorWith($this->analyzer, $this->tempPaths);
    }

    /**
     * Rebuild the subject with a different collaborator. `remux()` reports only
     * "Failed to build remux command"; the reason the planning step gave exists solely
     * in the log, so a real ResultHandler over a SpyLogger is wired throughout.
     */
    private function processorWith(SubtitleContainerAnalyzer $analyzer, ?OutputTempPathProvider $tempPaths = null): void
    {
        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->argvs[] = $command->argv();
            return Result::success();
        });
        $exec->method('output')->willReturnCallback(fn(): string => $this->mediaInfoJson);
        $exec->method('returnCode')->willReturn(0);

        $planningInstaller = self::createStub(FileInstaller::class);
        $planningInstaller->method('planNewVersionPath')->willReturn(Result::success());

        $verifier = self::createStub(\App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier::class);
        $verifier->method('attachedPictures')->willReturnCallback(fn(): Result => Result::successWithArray($this->pictures));

        $this->processor = new FfmpegProcessor(
            $this->logger,
            new ResultHandler($this->logger),
            $planningInstaller,
            $tempPaths ?? $this->tempPaths,
            TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')),
            $exec,
            $analyzer,
            ToolPaths::offPath(),
            $verifier,
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
        );
        $this->processor->setFinalize(false);
    }

    /** Every message the ResultHandler logged, joined. The planning failure's only home. */
    private function loggedText(): string
    {
        $out = [];
        foreach ($this->logger->entries as $entry) {
            if (is_string($entry['message'])) {
                $out[] = $entry['message'];
            }
        }
        return implode("\n", $out);
    }

    /** @return TaskRunFile&Stub */
    private function taskRunFile(string $realPath, string $extension): TaskRunFile
    {
        /** @var TaskRunFile&Stub $item */
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        $item->method('getExtension')->willReturn($extension);
        return $item;
    }

    /**
     * The argv of the LAST command run. The post-exec output check fails (no temp file
     * is ever created here), which is fine: the vector is captured before that.
     *
     * @return list<string>
     */
    private function lastArgv(): array
    {
        self::assertNotSame([], $this->argvs, 'no command was run');
        return $this->argvs[count($this->argvs) - 1];
    }

    // remux: the generic stream-copy vector

    public function testAContainerPreservingRemuxIsAnExactStreamCopyVector(): void
    {
        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        // Every element, in order. `-map 0` and `-c copy` are what make this a remux
        // rather than a transcode, and `-map_metadata`/`-map_chapters` are what keep
        // the file's metadata and chapters across it.
        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mkv',
            '-map', '0',
            '-map_metadata', '0',
            '-map_chapters', '0',
            '-c', 'copy',
            $this->tempFile,
        ], $this->lastArgv());
    }

    public function testARemuxThatDoesNotPreserveTheContainerNamesTheMatroskaMuxer(): void
    {
        $this->tempFile = '/tmp/proc/movie.mkv';
        $this->processor->setPreserveContainer(false);

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.avi', 'avi'))->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.avi',
            '-map', '0',
            '-map_metadata', '0',
            '-map_chapters', '0',
            '-c', 'copy',
            // 'mkv' is the container; 'matroska' is what ffmpeg calls the muxer.
            '-f', 'matroska',
            '/tmp/proc/movie.mkv',
        ], $this->lastArgv());
    }

    public function testAPreservedContainerNamesNoMuxerAtAll(): void
    {
        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.avi', 'avi'))->isFailure());

        self::assertNotContains('-f', $this->lastArgv());
    }

    public function testAForcedM4vContainerNamesTheMp4Muxer(): void
    {
        $this->processor->setForcedOutputContainer('m4v');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('mp4', $argv[array_search('-f', $argv, true) + 1]);
        // …and an mp4-family output gets the faststart flag so it streams.
        self::assertContains('-movflags', $argv);
        self::assertContains('+faststart', $argv);
    }

    public function testAForcedAviContainerPassesTheContainerThroughAsTheMuxer(): void
    {
        $this->processor->setForcedOutputContainer('avi');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('avi', $argv[array_search('-f', $argv, true) + 1]);
        self::assertNotContains('-movflags', $argv);
    }

    public function testAMatroskaOutputNeverGetsTheMp4FaststartFlag(): void
    {
        $this->processor->setPreserveContainer(false);

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.avi', 'avi'))->isFailure());

        self::assertNotContains('-movflags', $this->lastArgv());
    }

    public function testAnUppercaseTempExtensionIsStillRecognizedAsMp4Family(): void
    {
        // The output container is read back off the temp file's extension when no
        // container was forced, and filenames are not case-normalized on the way in.
        // Without the two strtolower() calls this .MP4 output loses +faststart.
        $this->tempFile = '/tmp/proc/.movie.MP4';

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mp4', 'mp4'))->isFailure());

        self::assertContains('-movflags', $this->lastArgv());
    }

    /** A MOV has the same one index as an MP4, and Fix IsStreamable remuxes it to have the index at its start. */
    public function testEveryCopyThatWritesAMovPutsItsIndexAtTheStart(): void
    {
        $this->tempFile = '/tmp/proc/movie.mov';
        $file = $this->taskRunFile('/media/movie.mov', 'mov');
        $copies = [
            'remux' => fn(): Result => $this->processor->remux($file),
            'AAC layout' => fn(): Result => $this->processor->fixAac6ChannelLayout($file, []),
            'trim' => fn(): Result => $this->processor->trimToVideoDuration($file, 60.0, null),
        ];
        foreach ($copies as $name => $copy) {
            self::assertTrue($copy()->isFailure());
            $argv = $this->lastArgv();
            self::assertSame('+faststart', $argv[(int) array_search('-movflags', $argv, true) + 1], $name);
        }
    }

    // remux: the MP4 planning path

    public function testAnMp4RemuxMapsEachStreamKindSeparatelyAndCopiesVideoAndAudio(): void
    {
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mkv',
            // Explicit per-kind optional maps: an mp4 cannot take every stream an mkv
            // holds, so `-map 0` is not available here.
            '-map', '0:v?',
            '-map', '0:a?',
            '-map', '0:d?',
            '-map_metadata', '0',
            '-map_chapters', '0',
            '-c:v', 'copy',
            '-c:a', 'copy',
            '-movflags', '+faststart',
            '-max_muxing_queue_size', '9999',
            '-f', 'mp4',
            '/tmp/proc/movie.mp4',
        ], $this->lastArgv());
    }

    public function testAnMp4RemuxMapsThePlannedSubtitleStreamsAndAsksForMovText(): void
    {
        $analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $analyzer->method('planMp4SubtitleMapping')->willReturn(['includeIndexes' => [0, 2], 'skipped' => []]);
        $this->processorWith($analyzer);
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        $argv = $this->lastArgv();
        self::assertContains('0:s:0', $argv);
        self::assertContains('0:s:2', $argv);
        // MP4 subtitle tracks are mov_text; without this they would be copied in a
        // codec the container cannot hold.
        self::assertContains('-c:s', $argv);
        self::assertContains('mov_text', $argv);
    }

    public function testAnMp4RemuxWithNoSubtitlesNeverAsksForMovText(): void
    {
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        self::assertNotContains('-c:s', $this->lastArgv());
    }

    public function testAnMp4RemuxIsAbortedWhenASubtitleStreamCannotTravel(): void
    {
        $analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $analyzer->method('planMp4SubtitleMapping')->willReturn([
            'includeIndexes' => [],
            'skipped' => [0 => 'Skipping subtitle stream 3 for MP4 (Format=PGS CodecID=S_HDMV/PGS)'],
        ]);
        $this->processorWith($analyzer);
        $this->processor->setForcedOutputContainer('mp4');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isFailure());
        // Only the mediainfo probe ran; no remux was attempted.
        self::assertCount(1, $this->argvs);
        self::assertSame('mediainfo', $this->argvs[0][0]);
    }

    public function testAnMp4RemuxFailsWhenMediaInfoCannotBeParsed(): void
    {
        $this->mediaInfoJson = 'not json at all';
        $this->processor->setForcedOutputContainer('mp4');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isFailure());
        self::assertCount(1, $this->argvs);
        // JSON_THROW_ON_ERROR is what turns undecodable output into a named parse
        // error; without it json_decode answers null and this collapses into the
        // vaguer "missing media section" case below. remux() reports only "Failed to
        // build remux command", so the reason exists solely in the log.
        self::assertStringContainsString('Syntax error', $this->loggedText());
    }

    public function testAnMp4RemuxFailsWhenMediaInfoHasNoMediaSection(): void
    {
        $this->mediaInfoJson = '{"something":{}}';
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());
        // The path is the actionable half. Remux() reports only "Failed to build
        // remux command", so this log line is the one place the file is named.
        self::assertStringContainsString(
            'MediaInfo output missing media section for remux planning: /media/movie.mkv',
            $this->loggedText(),
        );
    }

    public function testAnAbortedMp4RemuxNamesEverySubtitleStreamThatCannotTravel(): void
    {
        $analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $analyzer->method('planMp4SubtitleMapping')->willReturn([
            'includeIndexes' => [],
            'skipped' => [
                0 => 'Skipping subtitle stream 3 for MP4 (Format=PGS CodecID=S_HDMV/PGS)',
                1 => 'Skipping subtitle stream 4 for MP4 (Format=VOBSUB CodecID=S_VOBSUB)',
            ],
        ]);
        $this->processorWith($analyzer);
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        // The whole refusal: the instruction to act on, and BOTH offending streams.
        // One stream named out of two is a user who converts one and retries.
        self::assertStringContainsString(
            'MP4 remux aborted: one or more subtitle streams are not MP4-compatible. '
            . 'Convert or remove these subtitle streams first. Details: '
            . 'Skipping subtitle stream 3 for MP4 (Format=PGS CodecID=S_HDMV/PGS); '
            . 'Skipping subtitle stream 4 for MP4 (Format=VOBSUB CodecID=S_VOBSUB)',
            $this->loggedText(),
        );
    }

    // setForcedOutputContainer normalizes what it is given

    public function testAForcedContainerIsTrimmedAndLowerCasedBeforeItNamesAMuxer(): void
    {
        // Settings text arrives with whatever whitespace the operator typed, and an
        // untrimmed ' MP4 ' is a muxer name ffmpeg has never heard of.
        $this->processor->setForcedOutputContainer('  MP4  ');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('mp4', $argv[(int) array_search('-f', $argv, true) + 1]);
    }

    public function testAWhitespaceOnlyForcedContainerClearsItRatherThanNamingIt(): void
    {
        $this->processor->setForcedOutputContainer('mp4');
        $this->processor->setForcedOutputContainer("  \t ");

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());

        // Container preserved again. No muxer named at all.
        self::assertNotContains('-f', $this->lastArgv());
    }

    // the temp file each operation asks for

    public function testATrackEditAlwaysAsksForAContainerPreservingTempFile(): void
    {
        // mp4 in, mp4 out: a track edit is a stream copy inside the same container, so
        // it must never be handed the container-CHANGING temp name. Even when the
        // processor is still carrying `preserveContainer=false` from an earlier job.
        $tempPaths = $this->createMock(OutputTempPathProvider::class);
        $tempPaths->expects($this->once())
            ->method('forSource')->willReturn(Result::successWithString($this->tempFile));
        $this->processorWith($this->analyzer, $tempPaths);
        $this->processor->setPreserveContainer(false);

        self::assertTrue(
            $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:v'])->isFailure(),
        );
    }

    public function testAContainerPreservingRemuxAsksForAContainerPreservingTempFile(): void
    {
        $tempPaths = $this->createMock(OutputTempPathProvider::class);
        $tempPaths->expects($this->once())
            ->method('forSource')->willReturn(Result::successWithString($this->tempFile));
        $this->processorWith($this->analyzer, $tempPaths);

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.avi', 'avi'))->isFailure());
    }

    // the temp file a forced container lands in

    /**
     *  The FORCED container is what the provider is asked for, and the output ffmpeg is
     * pointed at is whatever the provider answered. Never a path this class builds. It
     * used to build one (`<process temp dir>/.<name>.<container>`), which is how the
     * per-process directory ended up hard-coded in a remux planner.
     */
    public function testAForcedContainerIsWhatTheProviderIsAskedFor(): void
    {
        $this->processor->setForcedOutputContainer('mp4');

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/My Movie.mkv', 'mkv'))->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('/tmp/proc/My Movie.mp4', $argv[count($argv) - 1]);
    }

    /**
     * And a container-PRESERVING remux asks for none, so the source's own extension is
     * what comes back, which several commands here depend on, because they carry no `-f`
     * and ffmpeg reads the muxer off the output filename.
     */
    public function testAPreservedContainerAsksForNoneAndKeepsTheSourcesExtension(): void
    {
        $this->processor->setPreserveContainer(true);

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/My Movie.avi', 'avi'))->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('/tmp/proc/My Movie.avi', $argv[count($argv) - 1]);
    }

    // updateTrackTitles: the selector rules

    public function testAGeneralMetadataUpdateNeedsNoStreamIndexAndIsNotRejected(): void
    {
        // `-metadata title=` addresses the container, so the per-stream selector rules
        // must not be applied to it.
        $result = $this->processor->updateTrackTitles(
            $this->taskRunFile('/media/movie.mkv', 'mkv'),
            [['streamType' => 'g', 'newTitle' => 'My Movie']],
        );

        // Fails only on the missing output file. The command was built and run.
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty', $result->getMessage());
        self::assertContains('-metadata', $this->lastArgv());
        self::assertContains('title=My Movie', $this->lastArgv());
    }

    public function testAPerStreamUpdateWithNoStreamIndexIsRejected(): void
    {
        // The default is -1 precisely so a missing index cannot silently become
        // stream 0 and retitle the wrong track.
        $result = $this->processor->updateTrackTitles(
            $this->taskRunFile('/media/movie.mkv', 'mkv'),
            [['streamType' => 'a', 'newTitle' => 'English']],
        );

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertSame([], $this->argvs);
    }

    public function testTheTrackTitleVectorPutsTheStreamSelectorAndTitleInOneElementEach(): void
    {
        self::assertTrue($this->processor->updateTrackTitles(
            $this->taskRunFile('/media/movie.mkv', 'mkv'),
            // The general-metadata entry comes FIRST on purpose: it is the one the loop
            // `continue`s past, and a per-stream entry has to survive after it. With
            // that entry last, `continue` and `break` are indistinguishable.
            [['streamType' => 'g', 'newTitle' => 'Film'], ['streamType' => 's', 'streamIndex' => 3, 'newTitle' => 'Forced']],
        )->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mkv',
            '-c', 'copy',
            '-map', '0',
            '-metadata', 'title=Film',
            '-metadata:s:3', 'title=Forced',
            $this->tempFile,
        ], $this->lastArgv());
    }

    // updateTrackLanguages: one language per stream, every other track copied as it is

    public function testTheTrackLanguageVectorSetsEachLanguageOnItsStream(): void
    {
        self::assertTrue($this->processor->updateTrackLanguages(
            $this->taskRunFile('/media/movie.mp4', 'mp4'),
            [2 => 'eng', 4 => 'spa'],
        )->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mp4',
            '-c', 'copy',
            '-map', '0',
            '-metadata:s:2', 'language=eng',
            '-metadata:s:4', 'language=spa',
            '/tmp/proc/movie.mp4',
        ], $this->lastArgv());
    }

    public function testNoLanguageToWriteRunsNothing(): void
    {
        self::assertTrue($this->processor->updateTrackLanguages($this->taskRunFile('/media/movie.mp4', 'mp4'), [])->isNoOp());
        self::assertSame([], $this->argvs);
    }

    // fixAac6ChannelLayout: which tracks get re-encoded

    /**
     * Each entry differs from the matching one in exactly one field, so a collapsed
     * `&&` in the guard shows up as a re-encode of a track that must be copied.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function tracksThatMustBeCopiedNotReEncoded(): iterable
    {
        yield 'a different codec' => [['format' => 'E-AC-3', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb']];
        yield 'a different channel count' => [['format' => 'AAC', 'channels' => '2', 'channel_layout' => 'L R C Cb Lb Rb']];
        yield 'a different channel layout' => [['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C LFE Ls Rs']];
        yield 'no format reported' => [['channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb']];
        yield 'no channel count reported' => [['format' => 'AAC', 'channel_layout' => 'L R C Cb Lb Rb']];
        yield 'no layout reported' => [['format' => 'AAC', 'channels' => '6']];
    }

    /** @param array<string, string> $track */
    #[DataProvider('tracksThatMustBeCopiedNotReEncoded')]
    public function testATrackThatMissesAnyOneConditionIsCopiedRatherThanReEncoded(array $track): void
    {
        self::assertTrue($this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), [0 => $track])->isFailure());

        $argv = $this->lastArgv();
        self::assertContains('0:a:0', $argv);
        // A re-encode would name an encoder and a bitrate for this track.
        self::assertNotContains('-c:a:0', $argv);
        self::assertNotContains('-b:a:0', $argv);
    }

    public function testAMatchingTrackIsReEncodedWithItsOwnReportedBitrate(): void
    {
        self::assertTrue($this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), [1 => [
            'format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb', 'bitrate' => '640k',
        ]])->isFailure());

        $argv = $this->lastArgv();
        self::assertContains('-c:a:1', $argv);
        self::assertSame('aac', $argv[array_search('-c:a:1', $argv, true) + 1]);
        self::assertSame('640k', $argv[array_search('-b:a:1', $argv, true) + 1]);
        self::assertSame('6', $argv[array_search('-ac:a:1', $argv, true) + 1]);
    }

    public function testTheAacFixKeepsAnMkvWithAllOtherStreamsCarried(): void
    {
        self::assertTrue($this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), [])->isFailure());

        self::assertSame([
            'ffmpeg',
            '-y', '-i', '/media/movie.mkv',
            '-c', 'copy', '-map', '0:v?',
            // Subtitles, data streams and attachments are optional maps: a file
            // without them must not fail the whole re-encode. The attachments carry an
            // MKV's fonts, which its ASS subtitles draw with.
            '-map', '0:s?',
            '-map', '0:d?',
            '-map', '0:t?',
            '-max_muxing_queue_size', '9999',
            $this->tempFile,
        ], $this->lastArgv());
    }

    /**
     * An audio file has no video stream, and a required `0:v` map fails FFmpeg with "Stream
     * map matches no streams". The manual sends a 6-channel `.m4a` to this task.
     */
    public function testTheAacFixMapsTheVideoOnlyWhenTheFileHasOne(): void
    {
        self::assertTrue($this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/album/track.m4a', 'm4a'), [])->isFailure());

        $argv = $this->lastArgv();
        self::assertContains('0:v?', $argv);
        self::assertNotContains('0:v', $argv);
    }

    /**
     * An MP4 is written as an MP4. A hardcoded Matroska muxer here produced Matroska bytes
     * that the container-preserving install then named `.mp4`.
     */
    public function testTheAacFixKeepsAnMp4Container(): void
    {
        self::assertTrue($this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mp4', 'mp4'), [])->isFailure());

        $argv = $this->lastArgv();
        self::assertNotContains('matroska', $argv);
        self::assertNotContains('-f', $argv);
        self::assertSame('+faststart', $argv[array_search('-movflags', $argv, true) + 1]);
        self::assertSame('/tmp/proc/movie.mp4', $argv[count($argv) - 1]);
    }

    // trimToVideoDuration

    public function testTheTrimVectorLimitsByDurationAndKeepsEveryStream(): void
    {
        self::assertTrue($this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 1234.5, '/tmp/proc/.trim.mkv')->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mkv',
            '-c', 'copy', '-map', '0',
            '-t', '1234.5',
            '/tmp/proc/.trim.mkv',
        ], $this->lastArgv());
    }

    /** The muxer follows the temp name, so an MP4 trim stays an MP4. */
    public function testTheTrimKeepsAnMp4Container(): void
    {
        self::assertTrue($this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mp4', 'mp4'), 12.0, '/tmp/proc/.trim.mp4')->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/media/movie.mp4',
            '-c', 'copy', '-map', '0',
            '-t', '12',
            '-movflags', '+faststart',
            '/tmp/proc/.trim.mp4',
        ], $this->lastArgv());
    }

    /** A staged rewrite of the file is read in its place, and the output stays a version of the source. */
    public function testTheTrimReadsAStagedInputInPlaceOfTheSource(): void
    {
        self::assertTrue($this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 60.0, '/tmp/proc/.trim.mkv', '/tmp/proc/subtitles.mkv')->isFailure());

        self::assertSame([
            'ffmpeg',
            '-i', '/tmp/proc/subtitles.mkv',
            '-c', 'copy', '-map', '0',
            '-t', '60',
            '/tmp/proc/.trim.mkv',
        ], $this->lastArgv());
    }

    public function testTheTrimTakesItsOwnTempFileWhenGivenNone(): void
    {
        self::assertTrue($this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 10.0, null)->isFailure());

        $argv = $this->lastArgv();
        self::assertSame('/tmp/proc/movie.mkv', $argv[count($argv) - 1]);
    }

    // applyTrackEdits

    /** MediaInfo lists a phone's sensors and a timecode as no track an edit names, so a MOV's are mapped too. */
    public function testATrackEditOfAMovKeepsTheTracksNoEditNames(): void
    {
        $kept = [['kind' => 'video', 'default' => null]];
        foreach (['mov' => ['0:0', '0:d?'], 'mp4' => ['0:0']] as $extension => $maps) {
            // The stub writes no file, so the edit fails once its command ran.
            self::assertTrue($this->processor->applyTrackEdits($this->taskRunFile('/media/movie.' . $extension, $extension), ['-map', '0:0'], $kept)->isFailure());
            $argv = array_last($this->argvs) ?? [];
            self::assertSame($maps, array_map(static fn(int $at): string => $argv[$at + 1], array_keys($argv, '-map', true)));
        }
    }

    public function testTrackEditArgsAreCarriedThroughVerbatimBetweenInputAndOutput(): void
    {
        self::assertTrue($this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), [
            '-map', '0:v:0', '-disposition:a:0', 'default', '-metadata:s:a:0', "title=Director's Cut",
        ])->isFailure());

        self::assertSame([
            'ffmpeg',
            '-y', '-i', '/media/movie.mp4',
            '-c', 'copy',
            // Raw argv elements: an apostrophe is a character in the value, not syntax.
            '-map', '0:v:0',
            '-disposition:a:0', 'default',
            '-metadata:s:a:0', "title=Director's Cut",
            '-movflags', '+faststart',
            '-max_muxing_queue_size', '9999',
            // .mp4, from the SOURCE: a track edit carries no `-f`, so this extension is
            // the only thing telling ffmpeg which muxer to write.
            '/tmp/proc/movie.mp4',
        ], $this->lastArgv());
    }

    /** A map names MediaInfo's stream order, and a cover FFmpeg lists before a track moves its index. */
    public function testACoverBeforeTheTracksMovesEveryTrackMap(): void
    {
        $this->pictures = [4, 0];
        $file = $this->taskRunFile('/media/movie.mp4', 'mp4');

        self::assertTrue($this->processor->applyTrackEdits($file, ['-map', '0:0', '-map', '0:3', '-map', '0:2', '-metadata:s:0', '0:1'], [['kind' => 'video', 'default' => null]])->isFailure());
        self::assertSame(
            ['-map', '0:1', '-map', '0:5', '-map', '0:3', '-metadata:s:0', '0:1', '-map', '0:4', '-map', '0:0'],
            array_slice($this->lastArgv(), 6, 12),
        );

        self::assertTrue($this->processor->applyTrackEdits($file, ['-map', '0', '-map', '-0:2'])->isFailure());
        self::assertSame(['-map', '0', '-map', '-0:3', '-movflags'], array_slice($this->lastArgv(), 6, 5), 'A removal takes the track it names.');

        self::assertTrue($this->processor->applyTrackEdits($file, ['-map', '0', '-map', '-0:0'], mapsIndexes: true)->isFailure());
        self::assertSame(['-map', '0', '-map', '-0:0', '-movflags'], array_slice($this->lastArgv(), 6, 5), 'Remove Image Tracks names a cover by its index.');
    }

    public function testAnMp4RemuxThatDropsIncompatibleSubtitlesMapsOnlyTheOnesThatTravel(): void
    {
        $analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $analyzer->method('planMp4SubtitleMapping')->willReturn([
            'includeIndexes' => [1],
            'skipped' => [0 => 'Skipping subtitle stream 3 for MP4 (Format=PGS CodecID=S_HDMV/PGS)'],
        ]);
        $this->processorWith($analyzer);
        $this->processor->setForcedOutputContainer('mp4');
        $this->processor->setDropIncompatibleSubtitles(true);

        self::assertFalse($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess(), 'the stubbed remux writes no output file');

        self::assertCount(2, $this->argvs, 'the remux ran after the mediainfo probe');
        $argv = $this->lastArgv();
        self::assertContains('0:s:1', $argv);
        self::assertNotContains('0:s:0', $argv, 'the PGS stream is dropped');
        self::assertStringContainsString('Dropping subtitle streams MP4 cannot hold', $this->loggedText());
    }
}
