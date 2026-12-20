<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputInstaller;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A join installs through the real FileInstaller: the joined file replaces part 1 under the
 * joined name, and the later parts and every part's subtitles go to the trash.
 */
final class StagedOutputInstallerJoinTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;
    private string $trash;

    /** What happens after the copies to the trash, once the joined file has taken its name. */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('staged-join');
        $this->folder = $root . '/Movie (1999)';
        $this->trash = $root . '/trash';
        mkdir($this->folder . '/.tmp', 0777, true);
        mkdir($this->trash);
        foreach ([
            'Movie (1999) - cd1.avi'    => 'part 1',
            'Movie (1999) - cd2.avi'    => 'part 2',
            'Movie (1999) - cd1.en.srt' => 'subtitle 1',
            'Movie (1999) - cd2.en.srt' => 'subtitle 2',
            'Movie (1999) - cd1.nfo'    => 'nfo 1',
            '.tmp/joined.mkv'           => "\x1A\x45\xDF\xA3joined",
            '.tmp/joined.srt'           => 'joined subtitle',
        ] as $name => $contents) {
            file_put_contents($this->folder . '/' . $name, $contents);
        }
    }

    public function testTheJoinedFileReplacesPartOneUnderTheJoinedName(): void
    {
        $original = new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi');

        $outcome = $this->installed($original);

        self::assertSame(
            ['Movie (1999) [MBv1].en.srt', 'Movie (1999) [MBv1].mkv', 'Movie (1999) [MBv1].nfo'],
            $this->names(),
        );
        self::assertTrue($outcome->writeRunHistory, 'a Restore follows the recorded replacement back to part 1');
        self::assertSame('joined subtitle', file_get_contents($this->folder . '/Movie (1999) [MBv1].en.srt'));
        $replacement = $original->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($this->folder . '/Movie (1999) [MBv1].mkv', $replacement->installedPath);
        self::assertSame(
            [$this->folder . '/Movie (1999) - cd1.nfo'],
            array_map(static fn($move): string => $move->oldPath, $replacement->sidecarMoves),
            'a subtitle the join consumed is not renamed with part 1',
        );
        self::assertSame('part 1', file_get_contents($this->trash . '/Movie (1999) - cd1.avi.trashed'));
        self::assertSame('part 2', file_get_contents($this->trash . '/Movie (1999) - cd2.avi.trashed'));
        self::assertSame('subtitle 1', file_get_contents($this->trash . '/Movie (1999) - cd1.en.srt.trashed'));

        self::assertSame([
            [$this->folder . '/Movie (1999) [MBv1].en.srt', OutputKind::Add, null],
            [$this->folder . '/Movie (1999) - cd2.avi', OutputKind::TrashJoined, $this->trash . '/Movie (1999) - cd2.avi.trashed'],
            [$this->folder . '/Movie (1999) - cd1.en.srt', OutputKind::TrashJoined, $this->trash . '/Movie (1999) - cd1.en.srt.trashed'],
            [$this->folder . '/Movie (1999) - cd2.en.srt', OutputKind::TrashJoined, $this->trash . '/Movie (1999) - cd2.en.srt.trashed'],
        ], array_map(static fn(OutputFile $output): array => [$output->path, $output->kind, $output->trashPath], $outcome->outputs));
    }

    public function testAPartThatChangedSinceTheJoinRefusesAndMovesNothing(): void
    {
        $files = $this->files();
        file_put_contents($this->folder . '/Movie (1999) - cd2.avi', 'another file');
        $before = $this->names();

        $result = $this->installer(FileTransferFactory::sameDevice())->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Movie (1999) - cd2.avi changed after the parts were joined', $result->getMessage());
        self::assertSame($before, $this->names());
    }

    public function testAPartThatIsGoneSinceTheJoinIsNamedAsGone(): void
    {
        $files = $this->files();
        unlink($this->folder . '/Movie (1999) - cd2.avi');

        $result = $this->installer(FileTransferFactory::sameDevice())->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Movie (1999) - cd2.avi is no longer there. Reject the output and run the task again.', $result->getMessage());
    }

    /** The trash folder was chosen when the parts were joined, so it is asked again before anything moves. */
    public function testATrashFolderThatCannotBeMadeMovesNothing(): void
    {
        $files = $this->files();
        rmdir($this->trash);
        file_put_contents($this->trash, 'a file where the folder was');
        $before = $this->names();

        $result = $this->installer(FileTransferFactory::sameDevice())->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The trash cannot take Movie (1999) - cd2.avi.', $result->getMessage());
        self::assertSame($before, $this->names());
    }

    public function testATrashOnAnotherDiskTakesEveryPart(): void
    {
        $outcome = $this->installed(new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'), FileTransferFactory::crossDevice());

        self::assertNull($outcome->report);
        // The factory's every folder is on its own disk, so the `.nfo` cannot be renamed.
        self::assertSame(['Movie (1999) - cd1.nfo', 'Movie (1999) [MBv1].en.srt', 'Movie (1999) [MBv1].mkv'], $this->names());
        foreach (['cd1.avi' => 'part 1', 'cd2.avi' => 'part 2', 'cd1.en.srt' => 'subtitle 1', 'cd2.en.srt' => 'subtitle 2'] as $name => $text) {
            self::assertSame($text, file_get_contents($this->trash . '/Movie (1999) - ' . $name . '.trashed'));
        }
    }

    /** A trash with no room for a later part is found before the joined file is in. */
    public function testATrashOnAnotherDiskThatCannotTakeAPartMovesNothing(): void
    {
        $before = $this->names();

        $result = $this->installer(FileTransferFactory::crossDeviceRefusingCopyFrom([$this->folder . '/Movie (1999) - cd2.en.srt']))
            ->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The trash cannot take Movie (1999) - cd2.en.srt.', $result->getMessage());
        self::assertSame($before, $this->names());
        self::assertFileExists($this->folder . '/.tmp/joined.mkv');
        self::assertFileDoesNotExist($this->trash . '/Movie (1999) - cd2.avi.trashed');
    }

    /**
     * Accept's row says "The Events page says why" when the trash could not take a part or a file
     * could not be moved into place, so the reason the file system gave is logged at a level the
     * Events page shows.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failuresTheEventsPageExplains')]
    public function testTheReasonOfATrashOrMoveFailureReachesTheEventsPage(string $refused, bool $crossDevice, string $reason): void
    {
        $spy = new SpyLogger();
        $transfer = $crossDevice
            ? FileTransferFactory::crossDeviceRefusingCopyFrom([$this->folder . '/' . $refused])
            : FileTransferFactory::refusingToMoveFrom($this->folder . '/' . $refused);

        $result = $this->installer($transfer, $spy)->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        $shown = array_filter(
            $spy->entries,
            static fn(array $entry): bool => in_array($entry['level'], [LogLevel::Warning, LogLevel::Error], true)
                && str_contains(implode(' ', (array) $entry['message']), $reason),
        );
        self::assertNotSame([], $shown, 'a line the Events page shows gives the reason');
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function failuresTheEventsPageExplains(): iterable
    {
        yield 'the trash on another disk refuses a part' => ['Movie (1999) - cd2.en.srt', true, 'failed to copy'];
        yield 'the joined file cannot take its name' => ['.tmp/joined.mkv', false, 'simulated move failure for'];
    }

    /** A run cut off after it copied a part left the copy in the trash, so the next Accept takes it as it is. */
    public function testACopyACutOffRunLeftInTheTrashIsUsed(): void
    {
        $files = $this->files();
        $part = $this->folder . '/Movie (1999) - cd2.avi';
        copy($part, $this->trash . '/Movie (1999) - cd2.avi.trashed');
        touch($this->trash . '/Movie (1999) - cd2.avi.trashed', (int) filemtime($part));

        $result = $this->installer(FileTransferFactory::crossDeviceRefusingCopyFrom([$part]))->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue()->report);
        self::assertFileDoesNotExist($part);
        self::assertSame('part 2', file_get_contents($this->trash . '/Movie (1999) - cd2.avi.trashed'));
    }

    /** A part that is gone by then has its one copy in the trash, which stays. */
    public function testAPartThatGoesAwayAfterItsCopyKeepsTheCopy(): void
    {
        $part = $this->folder . '/Movie (1999) - cd2.avi';
        $this->meanwhile = static fn(): bool => !is_file($part) || unlink($part);

        $outcome = $this->installed(new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'), FileTransferFactory::crossDevice());

        self::assertNull($outcome->report);
        self::assertSame('part 2', file_get_contents($this->trash . '/Movie (1999) - cd2.avi.trashed'));
    }

    /** A part edited after its copy is the newer file, so it stays and the old copy goes. */
    public function testAPartThatChangesAfterItsCopyStays(): void
    {
        $part = $this->folder . '/Movie (1999) - cd2.avi';
        $this->meanwhile = static function () use ($part): void {
            file_put_contents($part, 'EDIT 2');
            touch($part, 1_900_000_000);
        };

        $outcome = $this->installed(new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'), FileTransferFactory::crossDevice());

        self::assertSame('Installed (Not moved to the trash: Movie (1999) - cd2.avi)', $outcome->report?->toLogLine());
        self::assertSame('EDIT 2', file_get_contents($part));
        self::assertFileDoesNotExist($this->trash . '/Movie (1999) - cd2.avi.trashed');
    }

    /** Another file that took the trash name since the join is left there, and the part takes another name. */
    public function testATakenTrashNameIsChosenAgain(): void
    {
        $files = $this->files();
        file_put_contents($this->trash . '/Movie (1999) - cd2.avi.trashed', 'another file');

        $result = $this->installer(FileTransferFactory::sameDevice())->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue()->report);
        self::assertFileDoesNotExist($this->folder . '/Movie (1999) - cd2.avi');
        self::assertSame('another file', file_get_contents($this->trash . '/Movie (1999) - cd2.avi.trashed'));
        $second = array_values(array_filter($result->getValue()->outputs, static fn(OutputFile $output): bool => str_ends_with($output->path, 'cd2.avi')))[0] ?? null;
        self::assertSame('part 2', file_get_contents((string) $second?->trashPath));
    }

    /** A copy whose join was not installed is not left in the trash beside the part it copied. */
    public function testAFailedInstallRemovesTheCopiesItMade(): void
    {
        $before = $this->names();

        $result = $this->installer(FileTransferFactory::crossDeviceRefusingCopyFrom([$this->folder . '/Movie (1999) - cd1.avi']))
            ->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame($before, $this->names());
        self::assertSame([], glob($this->trash . '/*.trashed'));
        self::assertFileExists($this->folder . '/.tmp/joined.mkv');
    }

    /** A part that could not leave is still in the library beside the joined file, so the row says so. */
    public function testAPartThatStaysIsInTheReport(): void
    {
        $result = $this->installer(FileTransferFactory::refusingToMoveFrom($this->folder . '/Movie (1999) - cd2.avi'))
            ->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Installed (Not moved to the trash: Movie (1999) - cd2.avi)', $result->getValue()->report?->toLogLine());
        self::assertFileExists($this->folder . '/Movie (1999) - cd2.avi');
    }

    /** The joined subtitle and the joined file go back to their temps, so Accept can install them again. */
    public function testAFailedInstallTakesTheJoinedSubtitleAndTheJoinedFileBack(): void
    {
        $result = $this->installer(FileTransferFactory::refusingToMoveFrom($this->folder . '/Movie (1999) - cd1.avi'))
            ->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('joined subtitle', file_get_contents($this->folder . '/.tmp/joined.srt'));
        self::assertSame("\x1A\x45\xDF\xA3joined", file_get_contents($this->folder . '/.tmp/joined.mkv'));
        self::assertSame([
            'Movie (1999) - cd1.avi', 'Movie (1999) - cd1.en.srt', 'Movie (1999) - cd1.nfo', 'Movie (1999) - cd2.avi', 'Movie (1999) - cd2.en.srt',
        ], $this->names());
    }

    public function testATakenSubtitleNameStopsTheInstall(): void
    {
        file_put_contents($this->folder . '/Movie (1999) [MBv1].en.srt', 'downloaded since');

        $result = $this->installer(FileTransferFactory::sameDevice())->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertFileExists($this->folder . '/Movie (1999) - cd1.avi');
        self::assertSame('downloaded since', file_get_contents($this->folder . '/Movie (1999) [MBv1].en.srt'));
    }

    /** The row survives a round trip through `outputs_json`, and its size is every part's. */
    public function testAStagedJoinCarriesWhatItReplaces(): void
    {
        $json = StagedOutput::filesToJson($this->files());
        self::assertNotNull($json);
        $files = StagedOutput::filesFromJson($json, $problem);
        self::assertNull($problem);
        self::assertEquals($this->files(), $files);

        $row = new StagedOutput(1, 1, '5819ec84', 1, $this->folder . '/Movie (1999) - cd1.avi', 6, 1, $files, 10, '2026-11-23 10:00:00');
        self::assertSame(6 + 6 + 10 + 10, $row->replacedBytes());
        self::assertTrue($row->replaces());
    }

    private function installed(TaskRunFile $original, ?FileTransfer $transfer = null): ProcessOutcome
    {
        $result = $this->installer($transfer ?? FileTransferFactory::sameDevice())->install($this->files(), $original);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<StagedFile> */
    private function files(): array
    {
        $files = [
            new StagedFile($this->folder . '/.tmp/joined.srt', $this->folder . '/Movie (1999) [MBv1].en.srt', StagedFileRole::JoinedSidecar, OutputKind::Add),
            new StagedFile($this->folder . '/.tmp/joined.mkv', $this->folder . '/Movie (1999) [MBv1].mkv', StagedFileRole::Joined, lengthSeconds: 18.0),
        ];
        foreach (['Movie (1999) - cd2.avi', 'Movie (1999) - cd1.en.srt', 'Movie (1999) - cd2.en.srt'] as $name) {
            $path = $this->folder . '/' . $name;
            clearstatcache();
            $files[] = new StagedFile(
                $path,
                $this->trash . '/' . $name . '.trashed',
                StagedFileRole::Archive,
                OutputKind::TrashJoined,
                sourceSize : (int) filesize($path),
                sourceMtime: (int) filemtime($path),
            );
        }
        // The NFO file named after part 1 takes the joined name, as the preparer lists it, and part
        // 1 goes to the trash last.
        $files[] = new StagedFile($this->folder . '/Movie (1999) - cd1.nfo', $this->folder . '/Movie (1999) [MBv1].nfo', StagedFileRole::FollowingSidecar);
        $partOne = $this->folder . '/Movie (1999) - cd1.avi';
        $files[] = new StagedFile($partOne, $this->trash . '/Movie (1999) - cd1.avi.trashed', StagedFileRole::ReplacedPart, sourceSize: (int) filesize($partOne), sourceMtime: (int) filemtime($partOne));

        return $files;
    }

    private function installer(FileTransfer $transfer, ?SpyLogger $spy = null): StagedOutputInstaller
    {
        $logger = $spy ?? FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $policy = FixedLongNameConfig::policy();
        $trashRoot = $this->trash;
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(static fn(string $path): Result => Result::successWithString($trashRoot . '/' . basename($path) . '.trashed'));
        $trash->method('toTrashRelative')->willReturnArgument(0);
        $styles = self::createStub(VersionTagStyleFactory::class);
        $styles->method('fromConfig')->willReturn(new VersionTagStyle(true, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));
        $fileInstaller = new FileInstaller(
            new SidecarFiles($transfer, $resultHandler, $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $trash,
            new VersionTagEditor(),
            $styles,
            self::createStub(RunOptions::class),
            self::createStub(LoggerInterface::class),
            $resultHandler,
            $transfer,
            // The joined file's temp is released once it has taken its name, which is the moment
            // the test changes a part in.
            new class ($this->meanwhile) extends OutputTempPathProvider {
                /** @noinspection PhpMissingParentConstructorInspection */
                public function __construct(private readonly ?\Closure $meanwhile) {}

                #[\Override]
                public function release(string $path): void
                {
                    if ($this->meanwhile !== null) {
                        ($this->meanwhile)();
                    }
                }
            },
            $policy,
            self::createStub(HlsSessionStopper::class),
        );

        return new StagedOutputInstaller($transfer, OutputTempPaths::alwaysReturning('/unused'), $resultHandler, $logger, $fileInstaller, $policy, new JoinedInstallUndo($transfer, $policy, $resultHandler, $logger));
    }

    /** @return list<string> The folder's files, without its `.tmp`. */
    private function names(): array
    {
        return array_values(array_diff(scandir($this->folder) ?: [], ['.', '..', '.tmp']));
    }

    /** Accept installs the file the row names, so a name that is not UTF-8 keeps its bytes. */
    public function testAStagedFileThatIsNotUtf8KeepsItsBytes(): void
    {
        $file = StagedFile::fromArray(['temp_path' => "/m/.tmp/Film \xE9.mkv", 'final_path' => "/m/Film \xE9.mkv", 'role' => 'replacement']);
        self::assertNotNull($file);

        $json = StagedOutput::filesToJson([$file]);

        self::assertNotNull($json);
        self::assertEquals([$file], StagedOutput::filesFromJson($json, $problem));
        self::assertNull($problem);
    }
}
