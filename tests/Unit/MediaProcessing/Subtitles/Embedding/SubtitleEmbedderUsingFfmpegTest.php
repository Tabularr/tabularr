<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingFfmpeg;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class SubtitleEmbedderUsingFfmpegTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitleHelper&Stub */
    private SubtitleHelper $subtitleHelper;

    /** @var OutputTempPathProvider&Stub */
    private OutputTempPathProvider $tempPathProvider;

    /** @var CommandRunner&Stub */
    private CommandRunner $execCommand;

    /** The path the provider hands back, under the system temp dir rather than a made-up one. */
    private string $outputPath = '';

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->subtitleHelper = self::createStub(SubtitleHelper::class);
        $this->outputPath = $this->createTemporaryDirectory('temp') . '/temp_tmp';
        $this->tempPathProvider = self::createStub(OutputTempPathProvider::class);
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $this->execCommand = self::createStub(CommandRunner::class);
    }

    public function testEmbedReturnsFailureForImageCodecInMp4Container(): void
    {
        $embedder = $this->newEmbedder();
        $taskRunFile = $this->taskRunFile('mp4');
        $tracks = new SubtitleTrackCollection([
            $this->buildTrack(1, 'S_HDMV/PGS', 'sup'),
        ]);

        $result = $embedder->embed($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
        $this->assertStringContainsString('Image-based subtitles are not supported', $result->getMessage());
    }

    public function testEmbedReturnsFailureForImageExtensionInMovContainer(): void
    {
        $embedder = $this->newEmbedder();
        $taskRunFile = $this->taskRunFile('mov');
        $tracks = new SubtitleTrackCollection([
            $this->buildTrack(2, '', 'idx'),
        ]);

        $result = $embedder->embed($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
        $this->assertStringContainsString('track ID 2', $result->getMessage());
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function languages(): iterable
    {
        yield 'two letters' => ['mp4', 'en', 'eng'];
        yield 'three letters' => ['mp4', 'fre', 'fre'];
        yield 'a region' => ['mp4', 'pt-BR', 'por'];
        yield 'a script' => ['mp4', 'zh-Hant', 'zho'];
        yield 'a region of three letters' => ['m4v', 'fil-PH', 'fil'];
        yield 'the name of Brazilian Portuguese files' => ['mp4', 'pob', 'por'];
        yield 'no known language' => ['mp4', 'xx', null];
        yield 'no language' => ['mp4', '', null];
        yield 'another container' => ['avi', 'en', 'en'];
    }

    /** FFmpeg writes an MP4 track with any other language as one with none. */
    #[DataProvider('languages')]
    public function testAnMp4TrackGetsTheLanguageTheFileHolds(string $extension, string $language, ?string $written): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $track->setLanguage($language);

        $argv = $this->captureArgv($this->taskRunFile($extension), new SubtitleTrackCollection([$track]), preserveOtherStreams: true);

        self::assertSame(
            $written === null ? [] : ['language=' . $written],
            array_values(array_filter($argv, static fn(string $argument): bool => str_starts_with($argument, 'language='))),
        );
    }

    public function testEmbedReturnsFailureForEmptyTracks(): void
    {
        $result = $this->newEmbedder()->embed($this->taskRunFile('mkv'), new SubtitleTrackCollection([]));

        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testEmbedReturnsFailureWhenASubtitleFileIsMissing(): void
    {
        $track = new SubtitleTrack();
        $track->setId(1);
        $track->setExtension('srt');
        $track->setSubtitleFile(new SubtitleFile('/nonexistent/sub.srt', new SubtitleCleanerFileData()));

        $result = $this->newEmbedder()->embed($this->taskRunFile('mkv'), new SubtitleTrackCollection([$track]));

        $this->assertTrue($result->isFileNotFoundFailure());
    }

    /**
     * The container check lowercases before matching, so an upper-case extension is the
     * same container. `UnwrapStrToLower` on that line escaped: every existing test passed
     * a lower-case extension, which is precisely the answer the mutant also gives.
     */
    public function testImageBasedRejectionAppliesToAnUpperCaseContainerExtension(): void
    {
        $tracks = new SubtitleTrackCollection([$this->buildTrack(1, 'S_HDMV/PGS', 'sup')]);

        $result = $this->newEmbedder()->embed($this->taskRunFile('MP4'), $tracks);

        $this->assertTrue($result->isInvalidArgumentFailure());
        $this->assertStringContainsString('not supported for MP4 embedding', $result->getMessage());
    }

    /**
     * The refusal names the track it is about. All five operands of that message escaped.
     * The codec, the extension, both `?: 'unknown'` fallbacks and the id, because the two
     * tests that reached it asserted a prefix and an id and nothing else.
     */
    public function testImageBasedRefusalNamesCodecAndExtensionAndFallsBackWhenUnknown(): void
    {
        $tracks = new SubtitleTrackCollection([$this->buildTrack(3, 'S_VOBSUB', 'idx')]);

        $named = $this->newEmbedder()->embed($this->taskRunFile('mov'), $tracks);

        $this->assertTrue($named->isInvalidArgumentFailure());
        $this->assertSame(
            'Image-based subtitles are not supported for MOV embedding with FFmpeg '
            . '(track ID 3, codec S_VOBSUB, ext idx).',
            $named->getMessage(),
        );

        // Recognized by extension alone: the codec is empty and falls back.
        $byExtension = new SubtitleTrack();
        $byExtension->setId(0);
        $byExtension->setCodecId('');
        $byExtension->setExtension('sub');
        $byExtension->setSubtitleFile($this->subtitleFileWithExtension('sub'));

        $noCodec = $this->newEmbedder()->embed($this->taskRunFile('mp4'), new SubtitleTrackCollection([$byExtension]));

        $this->assertTrue($noCodec->isInvalidArgumentFailure());
        $this->assertSame(
            'Image-based subtitles are not supported for MP4 embedding with FFmpeg '
            . '(track ID 0, codec unknown, ext sub).',
            $noCodec->getMessage(),
        );

        // Recognized by codec alone: the extension is empty and falls back.
        $byCodec = new SubtitleTrack();
        $byCodec->setId(7);
        $byCodec->setCodecId('S_HDMV/TEXTST');
        $byCodec->setExtension('');
        $byCodec->setSubtitleFile($this->subtitleFileWithExtension('bin'));

        $noExtension = $this->newEmbedder()->embed($this->taskRunFile('m4v'), new SubtitleTrackCollection([$byCodec]));

        $this->assertTrue($noExtension->isInvalidArgumentFailure());
        $this->assertSame(
            'Image-based subtitles are not supported for M4V embedding with FFmpeg '
            . '(track ID 7, codec S_HDMV/TEXTST, ext unknown).',
            $noExtension->getMessage(),
        );
    }

    /**
     * An image-based track is fine in a Matroska container. The refusal is scoped to the
     * three mov_text containers, and `IfNegation` on the codec check would reject here.
     */
    public function testImageBasedTrackIsAcceptedInAMatroskaContainer(): void
    {
        $tracks = new SubtitleTrackCollection([$this->buildTrack(1, 'S_HDMV/PGS', 'sup')]);
        $argv = $this->captureArgv($this->taskRunFile('mkv'), $tracks);

        $this->assertContains('-c:s', $argv);
        $this->assertNotContains('mov_text', $argv);
    }

    // The argv, whole

    /**
     * The whole ffmpeg command line for the ordinary case, as one argv list.
     *
     * Order is the content here: `-map 0:v -map 0:a` must precede the per-subtitle maps,
     * each `-map <n>:0` names the Nth INPUT (the subtitle files, 1-based), and the
     * `-metadata:s:s:<n>` / `-disposition:s:s:<n>` specifiers count subtitle OUTPUT streams
     * from zero. Two different counters on one command, which is why they are pinned
     * together on a two-track file rather than one.
     */
    public function testArgvForAMatroskaEmbedIsTheWholeFfmpegCommand(): void
    {
        $english = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $english->setLanguage('eng');
        $english->setTitle('English');
        $english->setDefault(true);

        $forced = $this->buildTrack(1, 'S_TEXT/ASS', 'ass');
        $forced->setForced(true);

        $argv = $this->captureArgv($this->taskRunFile('mkv'), new SubtitleTrackCollection([$english, $forced]));

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', 'C:/media/input.mkv',
            '-i', $english->getSubtitleFile()->getRealPath(),
            '-i', $forced->getSubtitleFile()->getRealPath(),
            '-map', '0:v', '-map', '0:a',
            '-map', '1:0',
            '-map', '2:0',
            '-c:v', 'copy', '-c:a', 'copy', '-c:s', 'copy',
            '-metadata:s:s:0', 'language=eng',
            '-metadata:s:s:0', 'title=English',
            '-disposition:s:0', 'default',
            '-disposition:s:1', 'forced',
            $this->outputPath,
        ], $argv);
    }

    /**
     * MP4 needs both knobs the sibling containers do not: `mov_text` for the subtitle
     * codec and an explicit `-f`, because the output path carries a `_tmp` suffix ffmpeg
     * cannot guess a muxer from. A track with neither flag emits `0`, never nothing.
     * An absent value would consume the output path as the option's argument.
     */
    public function testArgvForAnMp4EmbedCarriesMovTextAndAnExplicitFormat(): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');

        $argv = $this->captureArgv($this->taskRunFile('mp4'), new SubtitleTrackCollection([$track]));

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', 'C:/media/input.mp4',
            '-i', $track->getSubtitleFile()->getRealPath(),
            '-map', '0:v', '-map', '0:a',
            '-map', '1:0',
            '-c:v', 'copy', '-c:a', 'copy', '-c:s', 'mov_text',
            '-disposition:s:0', '0',
            '-f', 'mp4',
            $this->outputPath,
        ], $argv);
    }

    public function testSidecarEmbeddingKeepsOtherStreamsAndCopiesExistingSubtitles(): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $argv = $this->captureArgv($this->taskRunFile('mp4'), new SubtitleTrackCollection([$track]), true, true);

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', 'C:/media/input.mp4',
            '-i', $track->getSubtitleFile()->getRealPath(),
            '-map', '0', '-map', '-0:s',
            '-map', '1:0', '-map', '0:s?',
            '-c', 'copy', '-c:s:0', 'mov_text', '-time_base:s:0', '1/1000',
            '-disposition:s:0', '0',
            '-f', 'mp4',
            $this->outputPath,
        ], $argv);
    }

    public function testSidecarEmbeddingDropsOldSubtitlesWhenKeepIsOff(): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $argv = $this->captureArgv($this->taskRunFile('mp4'), new SubtitleTrackCollection([$track]), false, true);

        $this->assertNotContains('0:s?', $argv);
        $this->assertContains('-0:s', $argv);
        $this->assertContains('mov_text', $argv);
    }

    /**
     * A track flagged both default and forced sends one `+`-joined disposition, not two
     * options. Ffmpeg reads the last `-disposition` for a stream and would drop the first.
     */
    public function testArgvJoinsBothDispositionFlagsIntoOneValue(): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $track->setDefault(true);
        $track->setForced(true);

        $argv = $this->captureArgv($this->taskRunFile('mkv'), new SubtitleTrackCollection([$track]));

        $this->assertContains('default+forced', $argv);
        $this->assertNotContains('forced+default', $argv);
    }

    /**
     * The container-to-muxer table, per arm. Only `mkv` (and anything unlisted) omits
     * `-f`; every other arm names a muxer, and no two arms share one.
     */
    #[DataProvider('outputFormatProvider')]
    public function testArgvNamesTheMuxerForEachContainer(string $extension, ?string $expected): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $argv = $this->captureArgv($this->taskRunFile($extension), new SubtitleTrackCollection([$track]));

        if ($expected === null) {
            $this->assertNotContains('-f', $argv);
            return;
        }

        $at = array_search('-f', $argv, true);
        $this->assertIsInt($at, '-f missing for .' . $extension);
        $this->assertSame($expected, $argv[$at + 1]);
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function outputFormatProvider(): array
    {
        return [
            'mp4'  => ['mp4', 'mp4'],
            'm4v'  => ['m4v', 'mp4'],
            'mov'  => ['mov', 'mov'],
            'avi'  => ['avi', 'avi'],
            'ts'   => ['ts', 'mpegts'],
            'mts'  => ['mts', 'mpegts'],
            'm2ts' => ['m2ts', 'mpegts'],
            'webm' => ['webm', 'webm'],
            'flv'  => ['flv', 'flv'],
            'mkv'  => ['mkv', null],
        ];
    }

    /**
     * The temp output is registered with the helper before the command runs, so the
     * failure path deletes what this class created and leaves the subtitles it was given.
     */
    public function testTheTempOutputIsRegisteredAndCleanedUpOnFailure(): void
    {
        $track = $this->buildTrack(0, 'S_TEXT/UTF8', 'srt');
        $tracks = new SubtitleTrackCollection([$track]);

        /** @var SubtitleHelper&MockObject $helper */
        $helper = $this->createMock(SubtitleHelper::class);
        $helper->expects($this->once())->method('addTempFile')->with($this->outputPath);
        $helper->expects($this->once())->method('deleteTempFiles')->with($this->anything(), null);

        /** @var CommandRunner&Stub $runner */
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('ffmpeg exit 1'));
        $runner->method('output')->willReturn('ffmpeg said no');

        $embedder = new SubtitleEmbedderUsingFfmpeg(
            $this->logger,
            $this->resultHandler,
            $helper,
            $this->tempPathProvider,
            $runner,
            ToolPaths::offPath(),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
            languages: new \App\Core\Utils\LanguageUtils(),
        );

        $result = $embedder->embed($this->taskRunFile('mkv'), $tracks);

        $this->assertTrue($result->isCommandFailure());
        $this->assertFileExists($track->getSubtitleFile()->getRealPath());
    }

    /**
     * @return list<string>
     */
    private function captureArgv(
        TaskRunFile $taskRunFile,
        SubtitleTrackCollection $tracks,
        bool $keepExistingSubtitles = false,
        bool $preserveOtherStreams = false,
    ): array {
        $argv = [];
        /** @var CommandRunner&MockObject $runner */
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                // The class also requires the output file to exist afterwards.
                file_put_contents($this->outputPath, 'x');
                return Result::success();
            });

        $embedder = new SubtitleEmbedderUsingFfmpeg(
            $this->logger,
            $this->resultHandler,
            $this->subtitleHelper,
            $this->tempPathProvider,
            $runner,
            ToolPaths::offPath(),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
            languages: new \App\Core\Utils\LanguageUtils(),
        );

        $this->assertTrue($embedder->embed($taskRunFile, $tracks, $keepExistingSubtitles, $preserveOtherStreams)->isSuccess());

        return $argv;
    }

    private function newEmbedder(): SubtitleEmbedderUsingFfmpeg
    {
        return new SubtitleEmbedderUsingFfmpeg(
            $this->logger,
            $this->resultHandler,
            $this->subtitleHelper,
            $this->tempPathProvider,
            $this->execCommand,
            ToolPaths::offPath(),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
            languages: new \App\Core\Utils\LanguageUtils(),
        );
    }

    private function taskRunFile(string $extension): TaskRunFile
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getExtension')->willReturn($extension);
        $taskRunFile->method('getRealPath')->willReturn('C:/media/input.' . $extension);

        return $taskRunFile;
    }

    private function buildTrack(int $id, string $codecId, string $extension): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setCodecId($codecId);
        $track->setExtension($extension);
        $track->setSubtitleFile($this->subtitleFileWithExtension($extension));

        return $track;
    }

    private function subtitleFileWithExtension(string $extension): SubtitleFile
    {
        // Written directly under a unique name, never tempnam()+rename(): on Windows a
        // rename of a just-created temp file races the antivirus scan holding it open
        // and loses with "rename(): Access is denied". A PHPUnit warning that came and
        // went with scanner load and made the suite's warning count drift (21↔28).
        $path = $this->createTemporaryDirectory('sub-embed') . '/subtitle.' . $extension;
        if (file_put_contents($path, "1\n00:00:00,000 --> 00:00:01,000\nhello\n") === false) {
            $this->fail('Unable to create temporary subtitle file.');
        }

        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }
}
