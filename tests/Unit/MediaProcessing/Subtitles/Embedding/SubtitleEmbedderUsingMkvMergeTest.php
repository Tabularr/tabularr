<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\Config\Cli\RunOptions;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingMkvMerge;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;
use Tests\Support\UnusedTempPath;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleEmbedderUsingMkvMergeTest extends TestCase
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

    /** @var CommandRunner&MockObject */
    private CommandRunner $execCommand;

    /** @var MkvMergeProvider&Stub */
    private MkvMergeProvider $mkvMerge;

    private SubtitleEmbedderUsingMkvMerge $embedder;

    /** The app's scratch space the embedder writes placeholder cues under. */
    private string $scratchRoot = '';

    protected function setUp(): void
    {
        $this->scratchRoot = $this->createTemporaryDirectory('embed-scratch');
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->subtitleHelper = self::createStub(SubtitleHelper::class);
        $this->tempPathProvider = self::createStub(OutputTempPathProvider::class);
        $this->execCommand = $this->createMock(CommandRunner::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->embedder = new SubtitleEmbedderUsingMkvMerge(
            $this->logger,
            $this->resultHandler,
            $this->subtitleHelper,
            $this->tempPathProvider,
            $this->execCommand,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->scratchRoot),
            $this->sourceTracks(),
            new \App\Core\Utils\LanguageUtils(),
            UnreadSourceFactory::reading(),
            $this->mkvMerge,
            Mp4VideoEndFactory::reading(),
        );
    }

    // The tracks each file adds

    /** A VobSub index adds a track for each of its languages, and an empty SRT the one of its placeholder cues. */
    public function testTheAddedTracksAreCountedAsMkvmergeListsThem(): void
    {
        $idx = $this->existingSubtitle('idx');
        $srt = $this->existingSubtitle('srt');
        $empty = $this->existingSubtitle('srt', '');
        $subtitle = ['type' => 'subtitles'];
        $this->mkvMerge->method('readFresh')->willReturnCallback(static fn(string $path): Result => match ($path) {
            $idx => Result::successWithArray(['tracks' => [$subtitle, $subtitle]]),
            $srt => Result::successWithArray(['tracks' => [$subtitle]]),
            default => Result::commandFailure('mkvmerge was asked about ' . $path),
        });

        $count = $this->embedder->addedTrackCount(new SubtitleTrackCollection([
            self::fileTrack($idx, 'idx'), self::fileTrack($srt, 'srt'), self::fileTrack($empty, 'srt'),
        ]));

        self::assertTrue($count->isSuccess(), $count->getMessage());
        self::assertSame(4, $count->getValue());
    }

    /** @param Result<array<array-key, mixed>> $read */
    #[DataProvider('unreadableTrackLists')]
    public function testAFileWhoseTracksCannotBeReadHasNoCount(Result $read): void
    {
        $this->mkvMerge->method('readFresh')->willReturn($read);

        self::assertTrue($this->embedder->addedTrackCount(new SubtitleTrackCollection([self::fileTrack($this->existingSubtitle('idx'), 'idx')]))->isFailure());
    }

    /** @return iterable<string, array{Result<array<array-key, mixed>>}> */
    public static function unreadableTrackLists(): iterable
    {
        yield 'mkvmerge failed' => [Result::commandFailure('exit 2')];
        yield 'a file mkvmerge does not know' => [Result::successWithArray(['container' => ['recognized' => false]])];
        yield 'no subtitle track' => [Result::successWithArray(['container' => ['recognized' => true], 'tracks' => []])];
    }

    private static function fileTrack(string $path, string $extension): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($path, new SubtitleCleanerFileData()));
        $track->setExtension($extension);

        return $track;
    }

    // Empty tracks

    public function testEmbedReturnsFailureForEmptyTracks(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $tracks = new SubtitleTrackCollection([]);

        $result = $this->embedder->embed($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    // File not found

    public function testEmbedReturnsFailureForNonexistentSubtitleFile(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString('/tmp/output.mkv'));

        $subFile = new SubtitleFile('/nonexistent/sub.srt', new SubtitleCleanerFileData());
        $track = new SubtitleTrack();
        $track->setSubtitleFile($subFile);
        $track->setExtension('srt');

        $tracks = new SubtitleTrackCollection([$track]);

        $result = $this->embedder->embed($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileNotFoundFailure());
    }

    // Successful embedding

    public function testEmbedReturnsSuccessOnSuccessfulExec(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $tempOutput = UnusedTempPath::with('test_output_', '.mkv');
        touch($tempOutput); // needs to exist for file_exists check
        $this->tempPathProvider->method('forSource')->willReturnCallback(
            static function (string $sourcePath, ?string $extension) use ($tempOutput): Result {
                self::assertSame('/media/video.mp4', $sourcePath);
                self::assertSame('mkv', $extension);
                return Result::successWithString($tempOutput);
            },
        );

        $subPath = UnusedTempPath::with('test_sub_', '.srt');
        file_put_contents($subPath, "1\n00:00:01,000 --> 00:00:02,000\nTest\n");

        $subFile = new SubtitleFile($subPath, new SubtitleCleanerFileData());
        $track = new SubtitleTrack();
        $track->setSubtitleFile($subFile);
        $track->setExtension('srt');
        $track->setId(1);

        $tracks = new SubtitleTrackCollection([$track]);

        $this->execCommand->expects($this->once())->method('run')
            ->with($this->commandRunning('mkvmerge'))
            ->willReturn(Result::success());

        $result = $this->embedder->embed($taskRunFile, $tracks);

        $this->assertTrue($result->isSuccess());

        @unlink($subPath);
        @unlink($tempOutput);
    }

    // The argv, whole

    /**
     * Every flag mkvmerge is told about a track, asserted as one argv list.
     *
     * The eight `0:1`/`0:0` ternaries are one decision each and all eight escaped: a
     * `program() === 'mkvmerge'` check cannot tell `isDefault() ? '0:1' : '0:0'` from its
     * inverse, and neither can any assertion on a fragment. Both polarities are pinned
     * here, on the same track set, so an inverted ternary fails on one of the two.
     */
    public function testArgvCarriesEveryTrackFlagInTheOnPolarity(): void
    {
        $subPath = $this->existingSubtitle('srt');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($subPath, new SubtitleCleanerFileData()));
        $track->setExtension('srt');
        $track->setDefault(true);
        $track->setEnabled(true);
        $track->setCommentary(true);
        $track->setHearingImpaired(true);
        $track->setOriginal(true);
        $track->setTextDescriptions(true);
        $track->setVisualImpaired(true);
        $track->setForced(true);
        $track->setLanguage('fre');
        $track->setTitle('Forced narrative');

        $argv = $this->captureArgv($taskRunFile, new SubtitleTrackCollection([$track]));

        $this->assertSame([
            'mkvmerge',
            '-o', $tempOutput, '-S', '/media/video.mkv',
            '--default-track-flag', '0:1',
            '--track-enabled-flag', '0:1',
            '--commentary-flag', '0:1',
            '--hearing-impaired-flag', '0:1',
            '--original-flag', '0:1',
            '--text-descriptions-flag', '0:1',
            '--visual-impaired-flag', '0:1',
            '--forced-display-flag', '0:1',
            '--language', '0:fre',
            '--track-name', '0:Forced narrative',
            $subPath,
        ], $argv);
    }

    /**
     * The off polarity, and the two options that are OMITTED rather than emitted empty:
     * an unset language or title must not reach mkvmerge as `0:`. It would clear the
     * value the source file carried.
     */
    public function testArgvCarriesEveryTrackFlagInTheOffPolarityAndOmitsEmptyMetadata(): void
    {
        $subPath = $this->existingSubtitle('ass');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($subPath, new SubtitleCleanerFileData()));
        $track->setExtension('ass');
        $track->setEnabled(false);

        $argv = $this->captureArgv($taskRunFile, new SubtitleTrackCollection([$track]));

        $this->assertSame([
            'mkvmerge',
            '-o', $tempOutput, '-S', '/media/video.mkv',
            '--default-track-flag', '0:0',
            '--track-enabled-flag', '0:0',
            '--commentary-flag', '0:0',
            '--hearing-impaired-flag', '0:0',
            '--text-descriptions-flag', '0:0',
            '--visual-impaired-flag', '0:0',
            '--forced-display-flag', '0:0',
            $subPath,
        ], $argv);
    }

    /**
     * Each track contributes its OWN option block followed by its own path, in order.
     * The shape `array_slice($options, 0, 1)` and a truncated block both break.
     */
    public function testArgvRepeatsTheOptionBlockPerTrack(): void
    {
        $first = $this->existingSubtitle('srt');
        $second = $this->existingSubtitle('srt');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $one = new SubtitleTrack();
        $one->setSubtitleFile(new SubtitleFile($first, new SubtitleCleanerFileData()));
        $one->setExtension('srt');
        $one->setLanguage('eng');

        $two = new SubtitleTrack();
        $two->setSubtitleFile(new SubtitleFile($second, new SubtitleCleanerFileData()));
        $two->setExtension('srt');
        $two->setForced(true);

        $argv = $this->captureArgv($taskRunFile, new SubtitleTrackCollection([$one, $two]));

        $this->assertSame([
            'mkvmerge',
            '-o', $tempOutput, '-S', '/media/video.mkv',
            '--default-track-flag', '0:0',
            '--track-enabled-flag', '0:1',
            '--commentary-flag', '0:0',
            '--hearing-impaired-flag', '0:0',
            '--text-descriptions-flag', '0:0',
            '--visual-impaired-flag', '0:0',
            '--forced-display-flag', '0:0',
            '--language', '0:eng',
            $first,
            '--default-track-flag', '0:0',
            '--track-enabled-flag', '0:1',
            '--commentary-flag', '0:0',
            '--hearing-impaired-flag', '0:0',
            '--text-descriptions-flag', '0:0',
            '--visual-impaired-flag', '0:0',
            '--forced-display-flag', '0:1',
            $second,
        ], $argv);
    }

    /**
     * Keeping the video's own subtitles drops `-S`, so mkvmerge copies them and the new
     * track follows them.
     */
    /**
     * The tracks of one VobSub index are given once, with the options of each under its own ID and
     * only the chosen ones, because mkvmerge marks a track no option names as a default track.
     */
    public function testTheTracksOfOneFileAreGivenOnceWithTheirOwnOptions(): void
    {
        $idx = $this->existingSubtitle('idx');
        $srt = $this->existingSubtitle('srt');
        $tracks = [];
        foreach ([[$idx, 'idx', 0, 'en', 'English'], [$idx, 'idx', 2, 'fr', 'French'], [$srt, 'srt', null, 'fr', 'French']] as [$path, $extension, $id, $language, $title]) {
            $track = self::fileTrack($path, $extension);
            $track->setFileTrackId($id);
            $track->setLanguage($language);
            $track->setTitle($title);
            $tracks[] = $track;
        }
        /** @var TaskRunFile&Stub $video */
        $video = self::createStub(TaskRunFile::class);
        $video->method('getRealPath')->willReturn('/media/video.mkv');
        $video->method('getExtension')->willReturn('mkv');

        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->existingOutput()));

        $argv = $this->captureArgv($video, new SubtitleTrackCollection($tracks), true);

        $given = array_slice($argv, (int) array_search('/media/video.mkv', $argv, true) + 1);
        self::assertSame(1, count(array_keys($given, $idx, true)));
        $ofIdx = array_slice($given, 0, (int) array_search($idx, $given, true));
        self::assertSame(['--subtitle-tracks', '0,2'], array_slice($ofIdx, -2));
        self::assertSame(['0:0', '2:0'], self::valuesOf('--default-track-flag', $ofIdx));
        self::assertSame(['0:en', '2:fr'], self::valuesOf('--language', $ofIdx));
        self::assertSame(['0:English', '2:French'], self::valuesOf('--track-name', $ofIdx));
        $ofSrt = array_slice($given, (int) array_search($idx, $given, true) + 1);
        self::assertSame(['0:fr'], self::valuesOf('--language', $ofSrt));
        self::assertNotContains('--subtitle-tracks', $ofSrt);
    }

    /** A track that names its place counts as one, however many its file holds, and one its file does not list fails. */
    public function testAChosenTrackOfAFileCountsAsOne(): void
    {
        $idx = $this->existingSubtitle('idx');
        $this->mkvMerge->method('readFresh')->willReturn(Result::successWithArray(['tracks' => [
            ['id' => 0, 'type' => 'subtitles', 'properties' => ['language' => 'eng', 'language_ietf' => 'en']],
            ['id' => 1, 'type' => 'subtitles', 'properties' => ['language' => 'und']],
        ]]));
        $chosen = self::fileTrack($idx, 'idx');
        $chosen->setFileTrackId(1);
        $missing = self::fileTrack($idx, 'idx');
        $missing->setFileTrackId(7);

        self::assertSame([['id' => 0, 'language' => 'en'], ['id' => 1, 'language' => '']], $this->embedder->tracksIn($idx)->getValue());
        self::assertSame(1, $this->embedder->addedTrackCount(new SubtitleTrackCollection([$chosen]))->getValue());
        self::assertTrue($this->embedder->addedTrackCount(new SubtitleTrackCollection([$missing]))->isFailure());
    }

    /**
     * @param list<string> $argv
     * @return list<string>
     */
    private static function valuesOf(string $option, array $argv): array
    {
        return array_map(static fn(int $index): string => $argv[$index + 1], array_keys($argv, $option, true));
    }

    public function testKeepingExistingSubtitlesOmitsTheNoSubtitlesFlag(): void
    {
        $subPath = $this->existingSubtitle('srt');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($subPath, new SubtitleCleanerFileData()));
        $track->setExtension('srt');

        $argv = $this->captureArgv($taskRunFile, new SubtitleTrackCollection([$track]), true);

        $this->assertSame(['mkvmerge', '-o', $tempOutput, '/media/video.mkv'], array_slice($argv, 0, 4));
        $this->assertNotContains('-S', $argv);
    }

    /**
     * An empty SRT embeds from placeholder cues in the app's scratch space, and the file
     * itself stays empty. An empty ASS is handed to mkvmerge as it is.
     */
    public function testAnEmptySrtEmbedsFromAPlaceholderTempAndStaysEmpty(): void
    {
        $srt = $this->existingSubtitle('srt', '');
        $ass = $this->existingSubtitle('ass', '');
        $tempOutput = $this->existingOutput();
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        /** @var TaskRunFile&Stub $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $srtTrack = new SubtitleTrack();
        $srtTrack->setSubtitleFile(new SubtitleFile($srt, new SubtitleCleanerFileData()));
        $srtTrack->setExtension('srt');
        $assTrack = new SubtitleTrack();
        $assTrack->setSubtitleFile(new SubtitleFile($ass, new SubtitleCleanerFileData()));
        $assTrack->setExtension('ass');

        $placeholder = '';
        $embedded = '';
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use ($srt, $ass, &$placeholder, &$embedded): Result {
                $placeholders = array_values(array_filter($command->argv(), static fn(string $argument): bool => str_ends_with($argument, 'temp.0.srt')));
                self::assertCount(1, $placeholders);
                $placeholder = $placeholders[0];
                self::assertTrue(str_starts_with($placeholder, $this->scratchRoot), $placeholder);
                self::assertNotContains($srt, $command->argv());
                self::assertContains($ass, $command->argv());
                $embedded = (string) file_get_contents($placeholder);
                return Result::success();
            });

        $this->assertTrue($this->embedderWithItsHelper()->embed($taskRunFile, new SubtitleTrackCollection([$srtTrack, $assTrack]))->isSuccess());

        $this->assertSame(SubtitleHelper::PLACEHOLDER_SRT, $embedded);
        $this->assertSame('', file_get_contents($srt));
        $this->assertSame('', file_get_contents($ass));
        $this->assertFileDoesNotExist($placeholder);
    }

    /** A failed mux removes the output and the placeholder it wrote, and every subtitle it was given stays. */
    public function testAFailedEmbedLeavesTheSubtitlesItWasGiven(): void
    {
        $sidecar = $this->existingSubtitle('srt');
        $empty = $this->existingSubtitle('srt', '');
        $tempOutput = $this->existingOutput();
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        /** @var TaskRunFile&Stub $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $tracks = [];
        foreach ([$sidecar, $empty] as $path) {
            $track = new SubtitleTrack();
            $track->setSubtitleFile(new SubtitleFile($path, new SubtitleCleanerFileData()));
            $track->setExtension('srt');
            $tracks[] = $track;
        }
        $placeholder = '';
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(static function (CommandLine $command) use (&$placeholder): Result {
                $argv = $command->argv();
                $placeholder = (string) end($argv);
                return Result::commandFailure('mkvmerge refused the file');
            });

        $this->assertTrue($this->embedderWithItsHelper()->embed($taskRunFile, new SubtitleTrackCollection($tracks))->isFailure());

        $this->assertFileExists($sidecar);
        $this->assertFileExists($empty);
        $this->assertSame('', file_get_contents($empty));
        $this->assertFileDoesNotExist($tempOutput);
        $this->assertStringEndsWith('temp.0.srt', $placeholder);
        $this->assertFileDoesNotExist($placeholder);
    }

    /**
     * mkvmerge's out-of-order timestamp message is a warning, which CommandRunner already
     * reports as a success through exit 1. An error exit that also printed it is still an
     * error, even though a partial file was left behind.
     */
    public function testAnErrorExitIsAFailureEvenWhenTheTimestampWarningWasPrinted(): void
    {
        $subPath = $this->existingSubtitle('srt');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($subPath, new SubtitleCleanerFileData()));
        $track->setExtension('srt');

        $this->execCommand->method('run')->willReturn(Result::commandFailure('mkvmerge failed with exit code 2: Error: no space left on device.'));
        $this->execCommand->method('output')->willReturn(
            'Warning: The start timestamp is smaller than that of the previous entry. '
            . "All entries from this file will be sorted by their start time.\nError: no space left on device.",
        );

        $result = $this->embedder->embed($taskRunFile, new SubtitleTrackCollection([$track]));

        $this->assertTrue($result->isFailure());
        $this->assertSame('Embedding failed: mkvmerge failed with exit code 2: Error: no space left on device.', $result->getMessage());
    }

    public function testUnlistedMkvMergeErrorIsAFailure(): void
    {
        $subPath = $this->existingSubtitle('srt');
        $tempOutput = $this->existingOutput();

        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        /** @var SubtitleHelper&MockObject $helper */
        $helper = $this->createMock(SubtitleHelper::class);
        $helper->expects($this->once())->method('deleteTempFiles');

        /** @var OutputTempPathProvider&Stub $temps */
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('forSource')->willReturn(Result::successWithString($tempOutput));

        $embedder = new SubtitleEmbedderUsingMkvMerge(
            $this->logger,
            $this->resultHandler,
            $helper,
            $temps,
            $this->execCommand,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->scratchRoot),
            $this->sourceTracks(),
            new \App\Core\Utils\LanguageUtils(),
            UnreadSourceFactory::reading(),
            $this->mkvMerge,
            Mp4VideoEndFactory::reading(),
        );

        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($subPath, new SubtitleCleanerFileData()));
        $track->setExtension('srt');

        $this->execCommand->method('run')->willReturn(Result::commandFailure('mkvmerge exit 2'));
        $this->execCommand->method('output')->willReturn('Error: something else entirely');

        $result = $embedder->embed($taskRunFile, new SubtitleTrackCollection([$track]));

        $this->assertTrue($result->isCommandFailure());
    }

    /** The embedded file is the second MKV, which holds every frame, and a video that cannot be put back embeds nothing. */
    #[TestWith([2400, true])]
    #[TestWith([2349, false])]
    public function testAnMp4WhoseVideoLostItsEndIsWrittenAgain(int $again, bool $embeds): void
    {
        $folder = $this->createTemporaryDirectory('embed-end');
        [$video, $first, $second] = [$folder . '/film.mp4', $folder . '/first.mkv', $folder . '/second.mkv'];
        file_put_contents($video, Mp4Fixture::videos([['frames' => 2400]]));
        $this->execCommand->method('run')->willReturnCallback(static function (CommandLine $command): Result {
            file_put_contents($command->argv()[2], 'MKV');

            return Result::successWithInt(0);
        });
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($first));
        $end = Mp4VideoEndFactory::reading([
            $video => ['tracks' => [['id' => 0, 'type' => 'video', 'properties' => []]]],
            $first => Mp4VideoEndFactory::mkv([[2349, 0]]),
            $second => Mp4VideoEndFactory::mkv([[$again, 0]]),
        ], $this->execCommand, new LedgeredOutputTempPaths($second));
        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($this->existingSubtitle('srt'), new SubtitleCleanerFileData()));
        $track->setExtension('srt');

        $result = $this->embedderWithItsHelper($end)->embed(new TaskRunFile($video), new SubtitleTrackCollection([$track]), true);

        self::assertSame($embeds, $result->isSuccess());
        self::assertSame($embeds ? $second : MkvConversionFailure::FramesMissing, $embeds ? $result->getValue() : $result->getFailureReason());
        self::assertFileDoesNotExist($first);
    }

    /** An MP4 that becomes an MKV on the way keeps its own titles and flags. */
    public function testTheOptionsOfTheVideosOwnTracksStandBeforeIt(): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');
        $taskRunFile->method('getExtension')->willReturn('mp4');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->existingOutput()));
        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($this->existingSubtitle('srt'), new SubtitleCleanerFileData()));

        $argv = $this->captureArgv($taskRunFile, new SubtitleTrackCollection([$track]), true);

        self::assertSame(['--track-name', '1:English', '/media/video.mp4'], array_slice($argv, 3, 3));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedLanguages(): iterable
    {
        yield 'no language' => ['xx', ['xx', 'und']];
        yield 'a word that is no region' => ['en-full', ['en-full', 'en']];
        yield 'a region on no language' => ['zz-ZZ', ['zz-ZZ', 'zz', 'und']];
        yield 'the name of Brazilian Portuguese files' => ['pob', ['pob', 'pt']];
    }

    /**
     * mkvmerge refuses a tag it does not know before it writes anything, and the file's other
     * subtitles must not be lost with it.
     *
     * @param list<string> $asked the language of each attempt
     */
    #[DataProvider('refusedLanguages')]
    public function testARefusedLanguageIsReplacedByWhatIsKnownOfIt(string $language, array $asked): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $taskRunFile->method('getExtension')->willReturn('mkv');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->existingOutput()));
        $seen = [];
        $output = '';
        $this->execCommand->method('run')->willReturnCallback(static function (CommandLine $command) use (&$seen, &$output, $asked): Result {
            $argv = $command->argv();
            $tag = substr($argv[(int) array_search('--language', $argv, true) + 1], 2);
            $seen[] = $tag;
            if ($tag === end($asked)) {
                return Result::success();
            }
            $output = "Error: '$tag' is not a valid IETF BCP 47/RFC 5646 language tag in '--language 0:$tag'. Additional information from the parser.";

            return Result::commandFailure('mkvmerge exit 2');
        });
        $this->execCommand->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $track = new SubtitleTrack();
        $track->setSubtitleFile(new SubtitleFile($this->existingSubtitle('srt'), new SubtitleCleanerFileData()));
        $track->setLanguage($language);

        $result = $this->embedder->embed($taskRunFile, new SubtitleTrackCollection([$track]), true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($asked, $seen);
    }

    private function sourceTracks(): \App\MediaProcessing\Pipeline\Services\MkvSourceTracks
    {
        $tracks = self::createStub(\App\MediaProcessing\Pipeline\Services\MkvSourceTracks::class);
        $tracks->method('options')->willReturnCallback(static fn(string $path): Result => Result::successWithArray(str_ends_with($path, '.mp4') ? ['--track-name', '1:English'] : []));

        return $tracks;
    }

    /**
     * @return list<string>
     */
    private function captureArgv(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, bool $keepExisting = false): array
    {
        $argv = [];
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->embedder->embed($taskRunFile, $tracks, $keepExisting)->isSuccess());

        return $argv;
    }

    /** An embedder whose helper writes and deletes for real, with cleanup on as a run has it by default. */
    private function embedderWithItsHelper(?Mp4VideoEnd $end = null): SubtitleEmbedderUsingMkvMerge
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isRemoveTempTracks')->willReturn(true);

        return new SubtitleEmbedderUsingMkvMerge(
            $this->logger,
            $this->resultHandler,
            new SubtitleHelper($runOptions, $this->logger, new StringUtils($this->logger)),
            $this->tempPathProvider,
            $this->execCommand,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->scratchRoot),
            $this->sourceTracks(),
            new \App\Core\Utils\LanguageUtils(),
            UnreadSourceFactory::reading(),
            $this->mkvMerge,
            $end ?? Mp4VideoEndFactory::reading(),
        );
    }

    private function existingSubtitle(string $extension, string $contents = "1\n00:00:00,000 --> 00:00:01,000\nhello\n"): string
    {
        // Written directly under a unique name, never tempnam()+rename(). See the note
        // in SubtitleEmbedderUsingFfmpegTest::subtitleFileWithExtension().
        $path = $this->createTemporaryDirectory('sub-mkv') . '/subtitle.' . $extension;
        if (file_put_contents($path, $contents) === false) {
            $this->fail('Unable to create temporary subtitle file.');
        }

        return $path;
    }

    private function existingOutput(): string
    {
        $path = $this->createTemporaryDirectory('temp') . '/temp.mkv';
        if (file_put_contents($path, 'x') === false) {
            $this->fail('Unable to create temporary output file.');
        }

        return $path;
    }

    /**
     * Matches a {@see CommandLine} whose program is $tool.
     *
     * Replaces `stringContains('mkvextract')` on the command string, which could no
     * longer apply (the argument is a CommandLine) and was also the weaker claim: it
     * matched the name appearing anywhere at all, including inside a file path.
     *
     * @return Callback<CommandLine>
     */
    private function commandRunning(string $tool): Callback
    {
        return self::callback(
            static fn(CommandLine $command): bool => $command->program() === $tool,
        );
    }

}
