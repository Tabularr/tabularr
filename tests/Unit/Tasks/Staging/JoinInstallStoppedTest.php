<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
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
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A join's install stopped at each of its moves, as a kill leaves it, after which Accept puts the
 * rest in place and Reject puts every part back, so the folder is whole either way. The install
 * makes seven moves here: the joined subtitle, the joined file, part 2 and both subtitles to the
 * trash, the NFO file to the joined name, and part 1 to the trash. A stop after the seventh move
 * comes before the record of the joined file as part 1's new version.
 */
final class JoinInstallStoppedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array ORIGINAL = [
        'Movie (1999) - cd1.avi'    => 'part 1',
        'Movie (1999) - cd1.en.srt' => 'subtitle 1',
        'Movie (1999) - cd1.nfo'    => 'nfo 1',
        'Movie (1999) - cd2.avi'    => 'part 2',
        'Movie (1999) - cd2.en.srt' => 'subtitle 2',
    ];

    private const array JOINED = [
        'Movie (1999) [MBv1].en.srt' => 'joined subtitle',
        'Movie (1999) [MBv1].mkv'    => "\x1A\x45\xDF\xA3joined",
        'Movie (1999) [MBv1].nfo'    => 'nfo 1',
    ];

    private string $folder;
    private string $trash;

    /** The times the parts had when they were joined, which Reject gives them back. */
    private const int JOINED_AT = 1_700_000_000;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('join-stopped');
        $this->folder = $root . '/Movie (1999)';
        $this->trash = $root . '/trash';
        mkdir($this->folder . '/.tmp', 0777, true);
        mkdir($this->trash);
        foreach (self::ORIGINAL as $name => $contents) {
            file_put_contents($this->folder . '/' . $name, $contents);
            touch($this->folder . '/' . $name, self::JOINED_AT);
        }
        file_put_contents($this->folder . '/.tmp/joined.mkv', self::JOINED['Movie (1999) [MBv1].mkv']);
        file_put_contents($this->folder . '/.tmp/joined.srt', self::JOINED['Movie (1999) [MBv1].en.srt']);
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function stops(): iterable
    {
        foreach ([true, false] as $sameDevice) {
            foreach (range(0, 7) as $moves) {
                yield sprintf('after %d moves, trash on %s', $moves, $sameDevice ? 'the same disk' : 'another disk') => [$moves, $sameDevice, false];
            }
        }
        foreach (range(1, 7) as $moves) {
            yield sprintf('after %d moves, on a share that shows the former names', $moves) => [$moves, true, true];
        }
    }

    /**
     * The engine of the Accept or the Reject after the stop, on a share that still shows each file the
     * install moved at the name it had, or on a disk that does not.
     *
     * @param list<StagedFile> $files
     */
    private function afterTheStop(array $files, bool $showsFormerNames): FileTransfer
    {
        if (!$showsFormerNames) {
            return FileTransferFactory::sameDevice();
        }
        $transfer = FileTransferFactory::showingFormerNames();
        foreach ($files as $file) {
            if (!is_file($file->tempPath) && is_file($file->finalPath)) {
                $transfer->show($file->tempPath, $file->finalPath);
            }
        }

        return $transfer;
    }

    #[DataProvider('stops')]
    public function testAcceptFinishesAJoinStoppedAtAnyMove(int $moves, bool $sameDevice, bool $showsFormerNames): void
    {
        $files = $this->files();
        $this->stop($files, $moves, $sameDevice);

        $original = new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi');
        $result = $this->installer($this->afterTheStop($files, $showsFormerNames))->install($files, $original);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::JOINED, $this->folderContents());
        self::assertSame(['joined.mkv' => false, 'joined.srt' => false], $this->temps());
        foreach (['cd1.avi' => 'part 1', 'cd2.avi' => 'part 2', 'cd1.en.srt' => 'subtitle 1', 'cd2.en.srt' => 'subtitle 2'] as $name => $text) {
            self::assertSame($text, file_get_contents($this->trash . '/Movie (1999) - ' . $name . '.trashed'), $name . ' is in the trash');
        }
        $replacement = $original->getReplacement();
        self::assertNotNull($replacement, 'the joined file is recorded as part 1\'s new version');
        self::assertSame($this->folder . '/Movie (1999) [MBv1].mkv', $replacement->installedPath);
        self::assertSame([$this->folder . '/Movie (1999) - cd1.nfo'], array_map(static fn($move): string => $move->oldPath, $replacement->sidecarMoves));
    }

    #[DataProvider('stops')]
    public function testRejectPutsBackEveryPartOfAJoinStoppedAtAnyMove(int $moves, bool $sameDevice, bool $showsFormerNames): void
    {
        $files = $this->files();
        $this->stop($files, $moves, $sameDevice);

        $left = $this->undo($this->afterTheStop($files, $showsFormerNames))->undo($files);

        self::assertSame([], $left);
        self::assertSame(self::ORIGINAL, $this->folderContents());
        foreach (array_keys(self::ORIGINAL) as $name) {
            clearstatcache();
            self::assertSame(self::JOINED_AT, filemtime($this->folder . '/' . $name), $name . ' keeps the time its row records');
        }
        self::assertSame(['joined.mkv' => true, 'joined.srt' => true], $this->temps());
        self::assertSame([], glob($this->trash . '/*.trashed'), 'no part is left in the trash');
    }

    /** A failure at part 1's move puts every earlier move back, so the original stays as it was. */
    public function testAnInstallThatCannotMovePartOnePutsEverythingBack(): void
    {
        $result = $this->installer(FileTransferFactory::refusingToMoveFrom($this->folder . '/Movie (1999) - cd1.avi'))
            ->install($this->files(), new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The output was not installed, and the original stays where it is.', $result->getMessage());
        self::assertSame(self::ORIGINAL, $this->folderContents());
        self::assertSame(['joined.mkv' => true, 'joined.srt' => true], $this->temps());
    }

    /**
     * Runs the install with a transfer that stops after `$moves` moves, as a kill leaves the disk.
     *
     * @param list<StagedFile> $files
     */
    private function stop(array $files, int $moves, bool $sameDevice): void
    {
        $stopsBeforeTheRecord = $moves === 7;
        $stopped = null;
        try {
            $result = $this->installer(FileTransferFactory::stoppingAfterMoves($moves, $sameDevice), $stopsBeforeTheRecord)
                ->install($files, new TaskRunFile($this->folder . '/Movie (1999) - cd1.avi'));
            self::fail('The install was to stop, and it ended: ' . ($result->isSuccess() ? 'installed' : $result->getMessage()));
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            $stopped = $stop->getMessage();
        }
        self::assertStringStartsWith('The run stopped', (string) $stopped);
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
            $files[] = new StagedFile($path, $this->trash . '/' . $name . '.trashed', StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: (int) filesize($path), sourceMtime: self::JOINED_AT);
        }
        $files[] = new StagedFile($this->folder . '/Movie (1999) - cd1.nfo', $this->folder . '/Movie (1999) [MBv1].nfo', StagedFileRole::FollowingSidecar);
        $partOne = $this->folder . '/Movie (1999) - cd1.avi';
        $files[] = new StagedFile($partOne, $this->trash . '/Movie (1999) - cd1.avi.trashed', StagedFileRole::ReplacedPart, sourceSize: (int) filesize($partOne), sourceMtime: self::JOINED_AT);

        return $files;
    }

    /** @param bool $stopAtTheRecord Whether the run stops once part 1 is in the trash, before the record. */
    private function installer(FileTransfer $transfer, bool $stopAtTheRecord = false): StagedOutputInstaller
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $policy = FixedLongNameConfig::policy();
        $trashRoot = $this->trash;
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(static fn(string $path): Result => Result::successWithString($trashRoot . '/' . basename($path) . '.trashed'));
        $trash->method('toTrashRelative')->willReturnCallback(static function (string $path) use ($stopAtTheRecord): string {
            if ($stopAtTheRecord) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                throw new \RuntimeException('The run stopped before it recorded ' . basename($path) . '.');
            }

            return $path;
        });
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
            new LedgeredOutputTempPaths('unused'),
            $policy,
        );

        return new StagedOutputInstaller($transfer, OutputTempPaths::alwaysReturning('/unused'), $resultHandler, $logger, $fileInstaller, $policy, $this->undo($transfer));
    }

    private function undo(FileTransfer $transfer): JoinedInstallUndo
    {
        $logger = FileTransferFactory::silentLogger();

        return new JoinedInstallUndo($transfer, FixedLongNameConfig::policy(), new ResultHandler($logger), $logger);
    }

    /** @return array<string, string> The folder's files and what each holds, without its `.tmp`. */
    private function folderContents(): array
    {
        $contents = [];
        foreach (array_diff(scandir($this->folder) ?: [], ['.', '..', '.tmp']) as $name) {
            $contents[$name] = (string) file_get_contents($this->folder . '/' . $name);
        }

        return $contents;
    }

    /** @return array{'joined.mkv': bool, 'joined.srt': bool} Whether each output waits in `.tmp`. */
    private function temps(): array
    {
        return ['joined.mkv' => is_file($this->folder . '/.tmp/joined.mkv'), 'joined.srt' => is_file($this->folder . '/.tmp/joined.srt')];
    }
}
