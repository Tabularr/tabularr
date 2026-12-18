<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Processors;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioEmbedderProcessor;
use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/**
 * Covers {@see AudioEmbedderProcessor}, previously untested.
 *
 * The command is assembled as a string and handed to CommandRunner, which calls
 * proc_open() on it. A shell on Linux. Track language and title come from the source
 * file's own metadata, so they are values the app does not control, and the escaping of
 * those two tokens is the security-relevant part of this class. `-A` matters just as
 * much for correctness: it strips the original audio, and without it every embed
 * silently doubles the audio tracks instead of replacing them.
 *
 * The cleanup obligations are asserted too. A failed embed must not leave extracted
 * WAVs behind, because those are large and nothing else collects them.
 */
#[AllowMockObjectsWithoutExpectations]
final class AudioEmbedderProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $sourcePath;
    private string $tempFile;
    private CommandRunner&MockObject $runner;
    private AudioTempFileRegistry&MockObject $registry;
    private AudioEmbedderProcessor $processor;

    /** @var list<string> */
    private array $commands = [];

    /** @var list<list<string>> The same commands as argument vectors. */
    private array $argvs = [];

    /** @var list<list<string>|null> The files each output asked the free space check to size it by. */
    private array $sizedBy = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = $this->createTemporaryDirectory('embed');
        $this->sourcePath = $this->tempDir . '/Film.mkv';
        $this->tempFile = $this->tempDir . '/Film.tmp.mkv';
        file_put_contents($this->sourcePath, 'SOURCE');

        $logger = new SpyLogger();
        $this->runner = $this->createMock(CommandRunner::class);
        $this->registry = $this->createMock(AudioTempFileRegistry::class);

        $tempPathProvider = self::createStub(OutputTempPathProvider::class);
        $tempPathProvider->method('forSource')->willReturnCallback(function (string $source, ?string $extension = null, ?array $sizedBy = null): Result {
            $this->sizedBy[] = $sizedBy === null ? null : array_values(array_map(static fn(mixed $path): string => is_string($path) ? $path : '', $sizedBy));

            return Result::successWithString($this->tempFile);
        });

        $this->processor = new AudioEmbedderProcessor(
            self::createStub(Config::class),
            $logger,
            new ResultHandler($logger),
            $this->registry,
            $tempPathProvider,
            $this->runner,
            ToolPaths::offPath(),
            UnreadSourceFactory::reading(),
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    // Shell safety

    /**
     * The regression this class was carrying, and the reason its successor is argv.
     *
     * A track name is metadata read out of the media file. It was once interpolated
     * into a hand-written `"0:…"` pair of double quotes, and inside double quotes
     * `/bin/sh` still performs command substitution. So a downloaded file whose audio
     * track is named `$(id)` would have run `id` on the server. That was fixed with
     * `escapeshellarg()`, which closed the injection and opened a second hole: on
     * Windows it deletes `%`, `!` and `"` rather than quoting them, so the same title
     * reached mkvmerge with characters missing.
     *
     * As an argv element there is nothing to escape and nothing to delete. The
     * assertion is therefore on the element itself: the value mkvmerge receives is the
     * value that was asked for, byte for byte, whatever it contains.
     */
    public function testATrackTitleWithShellMetacharactersReachesMkvmergeIntact(): void
    {
        $this->runSucceeds();
        $title = 'Commentary $(id) `whoami` "quoted" 100% Airplane!';
        $track = $this->track(title: $title);

        self::assertTrue($this->processor->embed($this->item(), [$track], [0, 1])->isSuccess());

        $argv = $this->argvs[0];
        $at = array_search('--track-name', $argv, true);
        self::assertIsInt($at, '--track-name must be its own argv element.');
        self::assertSame('0:' . $title, $argv[$at + 1], 'The title must arrive unmodified.');
    }

    /** Language is metadata too, and travels on the same footing. */
    public function testATrackLanguageIsAnArgvElementToo(): void
    {
        $this->runSucceeds();
        $track = $this->track(language: 'en; rm -rf /');

        self::assertTrue($this->processor->embed($this->item(), [$track], [0, 1])->isSuccess());

        $argv = $this->argvs[0];
        $at = array_search('--language', $argv, true);
        self::assertIsInt($at);
        self::assertSame('0:en; rm -rf /', $argv[$at + 1]);
    }

    /** An ordinary title needs no quoting at all, and a rendered command says so. */
    public function testAnOrdinaryTitleAndLanguageNeedNoQuoting(): void
    {
        $this->runSucceeds();

        self::assertTrue(
            $this->processor->embed($this->item(), [$this->track(title: 'English', language: 'eng')], [0, 1])->isSuccess(),
        );
        self::assertStringContainsString('--track-name 0:English', $this->commands[0]);
        self::assertStringContainsString('--language 0:eng', $this->commands[0]);
    }

    /** Empty metadata emits no option at all rather than an empty-valued one. */
    public function testEmptyTitleAndLanguageEmitNoOption(): void
    {
        $this->runSucceeds();

        self::assertTrue(
            $this->processor->embed($this->item(), [$this->track(title: '', language: '')], [0, 1])->isSuccess(),
        );
        self::assertStringNotContainsString('--track-name', $this->commands[0]);
        self::assertStringNotContainsString('--language', $this->commands[0]);
    }

    // Command shape

    /**
     * `-A` strips the source's existing audio. Without it mkvmerge keeps the original
     * tracks and appends the new ones, so every processed file quietly ends up with
     * doubled audio. Valid output, wrong content, and no error anywhere.
     */
    public function testTheSourceIsMuxedWithAudioStrippedAndTheOutputComesFirst(): void
    {
        $this->runSucceeds();
        $audioPath = $this->existingAudioFile('track0.wav');

        self::assertTrue($this->processor->embed($this->item(), [$this->track($audioPath)], [0, 1])->isSuccess());
        self::assertSame(
            ['mkvmerge', '-o', $this->tempFile, '-A', $this->sourcePath],
            array_slice($this->argvs[0], 0, 5),
        );
    }

    /** Default and forced flags are always emitted explicitly, in both states. */
    public function testDefaultAndForcedFlagsAreAlwaysStatedExplicitly(): void
    {
        $this->runSucceeds();

        self::assertTrue(
            $this->processor->embed($this->item(), [$this->track(isDefault: true, isForced: false)], [0, 1])->isSuccess(),
        );
        self::assertStringContainsString('--default-track-flag 0:1', $this->commands[0]);
        self::assertStringContainsString('--forced-display-flag 0:0', $this->commands[0]);
    }

    /** Multiple tracks are appended in the order given, each with its own file. */
    /**
     * The output holds the video and every track added to it, so the free space check sizes it by
     * all of them: a short video with a long track added would otherwise ask for its own size only.
     */
    public function testTheOutputIsSizedByTheVideoAndEveryAddedTrack(): void
    {
        $this->runSucceeds();
        $first = $this->existingAudioFile('a.wav');
        $second = $this->existingAudioFile('b.wav');

        self::assertTrue($this->processor->embed($this->item(), [$this->track($first, id: 1), $this->track($second, id: 2)], [0, 1, 2])->isSuccess());

        self::assertSame([[$this->sourcePath, $first, $second]], $this->sizedBy);
    }

    public function testEveryTrackIsAppendedInOrder(): void
    {
        $this->runSucceeds();
        $first = $this->existingAudioFile('a.wav');
        $second = $this->existingAudioFile('b.wav');

        self::assertTrue($this->processor->embed($this->item(), [
            $this->track($first, id: 1),
            $this->track($second, id: 2),
        ], [0, 1, 2])->isSuccess());

        $argv = $this->argvs[0];
        self::assertLessThan(
            array_search($second, $argv, true),
            array_search($first, $argv, true),
            'Track order in the command must follow the order supplied.',
        );
    }

    /**
     * The source goes in with its audio stripped, so without `--track-order` mkvmerge
     * writes its video and subtitles first and the audio after them. Each track keeps
     * its place: video 0, audio 1, subtitle 2, audio 3.
     */
    public function testEveryTrackKeepsItsPlaceInTheSource(): void
    {
        $this->runSucceeds();

        self::assertTrue($this->processor->embed($this->item(), [
            $this->track($this->existingAudioFile('a.wav'), id: 1),
            $this->track($this->existingAudioFile('b.wav'), id: 3),
        ], [0, 1, 2, 3])->isSuccess());

        $argv = $this->argvs[0];
        $at = array_search('--track-order', $argv, true);
        self::assertIsInt($at);
        self::assertSame('0:0,1:0,0:2,2:0', $argv[$at + 1]);
    }

    /** Every role flag is written back in both states, so a commentary stays one. */
    public function testEveryRoleFlagIsWrittenBack(): void
    {
        $this->runSucceeds();
        $track = $this->track();
        $track->setEnabled(true);
        $track->setCommentary(true);
        $track->setHearingImpaired(false);
        $track->setVisualImpaired(true);
        $track->setTextDescriptions(false);
        $track->setOriginal(true);

        self::assertTrue($this->processor->embed($this->item(), [$track], [0, 1])->isSuccess());

        foreach ([
            '--track-enabled-flag 0:1',
            '--commentary-flag 0:1',
            '--hearing-impaired-flag 0:0',
            '--visual-impaired-flag 0:1',
            '--text-descriptions-flag 0:0',
            '--original-flag 0:1',
        ] as $option) {
            self::assertStringContainsString($option, $this->commands[0]);
        }
    }

    /** Matroska reads an original flag of 0 as a dub, so a track without the flag gets none. */
    public function testATrackThatDoesNotSayWhetherItIsOriginalIsNotMadeADub(): void
    {
        $this->runSucceeds();
        $dub = $this->track();
        $dub->setOriginal(false);

        self::assertTrue($this->processor->embed($this->item(), [$this->track()], [0, 1])->isSuccess());
        self::assertTrue($this->processor->embed($this->item(), [$dub], [0, 1])->isSuccess());

        self::assertStringNotContainsString('--original-flag', $this->commands[0]);
        self::assertStringContainsString('--original-flag 0:0', $this->commands[1]);
    }

    /** The extracted file starts at 0, so a delay that is not fixed is given back, and a title may be a zero. */
    public function testATrackKeepsItsSmallDelayAndItsTitle(): void
    {
        $this->runSucceeds();
        $track = $this->track();
        $track->setTitle('0');
        $track->setKeptDelay(0.0604);

        self::assertTrue($this->processor->embed($this->item(), [$track, $this->track()], [0, 1])->isSuccess());

        self::assertStringContainsString('--track-name 0:0 --sync 0:60', $this->commands[0]);
        self::assertSame(1, substr_count($this->commands[0], '--sync'));
    }

    // Guards and cleanup

    /** No tracks is a caller mistake, not something to shell out about. */
    public function testAnEmptyTrackListFailsWithoutRunningAnything(): void
    {
        $this->runner->expects($this->never())->method('run');

        $result = $this->processor->embed($this->item(), [], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Audio tracks not found', $result->getMessage());
    }

    /**
     * A missing extracted audio file aborts before mkvmerge runs, and takes the other
     * temp files with it. Leaving them behind strands multi-gigabyte WAVs that nothing
     * else cleans up.
     */
    public function testAMissingAudioFileAbortsBeforeMuxingAndClearsTheTempFiles(): void
    {
        $this->runner->expects($this->never())->method('run');
        $this->registry->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->embed(
            $this->item(),
            [$this->track($this->tempDir . '/never-extracted.wav')],
            [0, 1],
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Audio file does not exist', $result->getMessage());
    }

    /** A failed mux reports failure and cleans up rather than leaving litter. */
    public function testAFailedMuxCleansUpTheTempFiles(): void
    {
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                $this->argvs[] = $command->argv();

                return Result::commandFailure('mkvmerge exploded');
            },
        );
        $this->runner->method('output')->willReturn('some unrelated error');
        $this->registry->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->embed($this->item(), [$this->track()], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Embedding failed', $result->getMessage());
    }

    /**
     * mkvmerge's out-of-order timestamp message is a warning, which CommandRunner already
     * reports as a success through exit 1. An error exit that also printed it is still an
     * error, because exit 2 means mkvmerge stopped, and the original is trashed next.
     */
    public function testAnErrorExitIsAFailureEvenWhenTheTimestampWarningWasPrinted(): void
    {
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                $this->argvs[] = $command->argv();
                file_put_contents($this->tempFile, 'MUXED');

                return Result::commandFailure('mkvmerge failed with exit code 2: Error: no space left on device.');
            },
        );
        $this->runner->method('output')->willReturn(
            'Warning: The start timestamp is smaller than that of the previous entry. '
            . "All entries from this file will be sorted by their start time.\nError: no space left on device.",
        );
        $this->registry->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->embed($this->item(), [$this->track()], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertSame('Embedding failed: mkvmerge failed with exit code 2: Error: no space left on device.', $result->getMessage());
        self::assertFileDoesNotExist($this->tempFile, 'what it wrote is gone');
    }

    /**
     * mkvmerge exiting 0 without writing the output is the shape a refused mux takes on
     * some builds. Treating that as a success installs a file that is not there, and
     * the original has already been trashed by then.
     */
    public function testAZeroExitThatProducedNoOutputFileIsStillAFailure(): void
    {
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                $this->argvs[] = $command->argv();
                // …and deliberately writes nothing.
                return Result::success('ok');
            },
        );
        $this->runner->method('output')->willReturn('');
        $this->registry->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->embed($this->item(), [$this->track()], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertSame('Embedding failed: mkvmerge wrote no output file.', $result->getMessage());
    }

    public function testTheMissingAudioRefusalNamesTheFileItLookedFor(): void
    {
        $missing = $this->tempDir . '/never-extracted.wav';

        $result = $this->processor->embed($this->item(), [$this->track($missing)], [0, 1]);

        self::assertTrue($result->isFailure());
        // Which extract went missing is the whole diagnosis. The mux itself has no
        // other way to say which of N tracks was not produced.
        self::assertSame('Audio file does not exist: ' . PathNormalizer::forDisplay($missing), $result->getMessage());
    }

    // Helpers

    private function runSucceeds(): void
    {
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                $this->argvs[] = $command->argv();
                file_put_contents($this->tempFile, 'MUXED');

                return Result::success('ok');
            },
        );
        $this->runner->method('output')->willReturn('');
    }

    private function existingAudioFile(string $name): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, 'AUDIO');

        return $path;
    }

    private function track(
        ?string $audioPath = null,
        string $title = 'Stereo',
        string $language = 'eng',
        bool $isDefault = false,
        bool $isForced = false,
        int $id = 1,
    ): AudioTrack {
        $audioFile = self::createStub(AudioFile::class);
        $audioFile->method('getRealPath')->willReturn($audioPath ?? $this->existingAudioFile('default.wav'));
        $audioFile->method('isModified')->willReturn(false);

        $track = new AudioTrack();
        $track->setId($id);
        $track->setTitle($title);
        $track->setLanguage($language);
        $track->setDefault($isDefault);
        $track->setForced($isForced);
        $track->setAudioFile($audioFile);

        return $track;
    }

    private function item(): TaskRunFile
    {
        return new TaskRunFile($this->sourcePath);
    }
}
