<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\SplitInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A split's install stopped after each of its moves, as a kill leaves it, after which Reject puts
 * the folder back as it was before the split: the original, its subtitle, its NFO file, and its
 * `.trickplay` pictures in their places with their times, and no part in the folder. The install
 * makes eight moves here: the two parts and their two subtitles into the folder, then the
 * original, its subtitle, its NFO file, and its one picture to the trash. A stop after the eighth
 * move is the moment between the end of the install and the delete of the row.
 */
final class SplitInstallStoppedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ORIGINAL_NAME = 'Show - S01E01-E02.mkv';

    private const string PICTURE = 'Show - S01E01-E02.trickplay/320 - 10x10/0.jpg';

    /** The folder before the split, by the path inside it. */
    private const array BEFORE = [
        'Show - S01E01-E02.en.srt' => 'subtitle of both',
        'Show - S01E01-E02.mkv'    => 'both episodes',
        'Show - S01E01-E02.nfo'    => 'nfo',
        self::PICTURE               => 'picture',
    ];

    /** The parts in `.tmp/`, by their temp name, with the name each takes in the folder. */
    private const array PARTS = [
        'part1.mkv' => ['Show - S01E01.mkv', 'episode 1'],
        'part2.mkv' => ['Show - S01E02.mkv', 'episode 2!'],
        'part1.srt' => ['Show - S01E01.en.srt', 'subtitle 1'],
        'part2.srt' => ['Show - S01E02.en.srt', 'subtitle 2'],
    ];

    /** The time the original's files had when the file was split, which Reject gives them back. */
    private const int SPLIT_AT = 1_700_000_000;

    private string $folder;
    private string $trash;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('split-stopped');
        $this->folder = $root . '/Show/Season 01';
        $this->trash = $root . '/trash';
        mkdir($this->folder . '/.tmp', 0777, true);
        mkdir($this->folder . '/Show - S01E01-E02.trickplay/320 - 10x10', 0777, true);
        mkdir($this->trash);
        foreach (self::BEFORE as $name => $contents) {
            file_put_contents($this->folder . '/' . $name, $contents);
            touch($this->folder . '/' . $name, self::SPLIT_AT);
        }
        foreach (self::PARTS as $temp => [, $contents]) {
            file_put_contents($this->folder . '/.tmp/' . $temp, $contents);
        }
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function stops(): iterable
    {
        foreach ([true, false] as $sameDevice) {
            foreach (range(1, 8) as $moves) {
                yield sprintf('after %d moves, trash on %s', $moves, $sameDevice ? 'the same disk' : 'another disk') => [$moves, $sameDevice, false];
            }
        }
        foreach (range(1, 8) as $moves) {
            yield sprintf('after %d moves, on a share that shows the former names', $moves) => [$moves, true, true];
        }
    }

    #[DataProvider('stops')]
    public function testRejectPutsTheFolderBackAsItWasBeforeASplitStoppedAtAnyMove(int $moves, bool $sameDevice, bool $showsFormerNames): void
    {
        $files = $this->files();
        $this->stop($files, $moves, $sameDevice);

        $transfer = $sameDevice ? null : FileTransferFactory::crossDevice();
        if ($showsFormerNames) {
            $transfer = FileTransferFactory::showingFormerNames();
            foreach ($files as $file) {
                if (!is_file($file->tempPath) && is_file($file->finalPath) && is_dir(dirname($file->tempPath))) {
                    $transfer->show($file->tempPath, $file->finalPath);
                }
            }
        }

        $result = $this->decisions(self::rowOf($files), transfer: $transfer)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::BEFORE, $this->folderContents());
        // The NFO file and the picture have no record of their time, so they keep it only because
        // the copy in a trash on another disk keeps the time of the file it was made from.
        foreach (array_keys(self::BEFORE) as $name) {
            clearstatcache();
            self::assertSame(self::SPLIT_AT, filemtime($this->folder . '/' . $name), $name . ' keeps the time it had before the split');
        }
        self::assertSame([], $this->trashed(), 'nothing of the original is left in the trash');
        self::assertSame(['episode 1', 'episode 2!', 'subtitle 1', 'subtitle 2'], $this->rejected(), 'every part goes to the trash as a rejected output');
    }

    /**
     * A run killed while it copied a file to a trash on another disk leaves the part-made copy in
     * the `.tmp` folder of the trash, which no later move of that file removes once Reject has put
     * the file back, so Reject removes it.
     */
    public function testRejectRemovesThePartMadeCopyAKilledRunLeftInTheTrash(): void
    {
        $files = $this->files();
        $this->stop($files, 5, sameDevice: false);
        mkdir($this->trash . '/.tmp');
        $partMade = $this->trash . '/.tmp/Show - S01E01-E02.en.srt.1a2b3c4d';
        file_put_contents($partMade, 'the ori');
        $ledger = new \Tests\Support\FakeTempFileRegistry([$partMade => 4194304]);

        $result = $this->decisions(self::rowOf($files), transfer: FileTransferFactory::scriptedSource($ledger))->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::BEFORE, $this->folderContents());
        self::assertFileDoesNotExist($partMade);
        self::assertDirectoryDoesNotExist($this->trash . '/.tmp');
        self::assertContains($partMade, $ledger->forgotten);
    }

    /**
     * A part in the folder that is not the size the split made it is another file under the part's
     * name, such as one a media manager put there, so Reject leaves the row and every file as they
     * are and says which part it is.
     */
    public function testRejectLeavesARowWhosePartInTheFolderChanged(): void
    {
        $files = $this->files();
        $this->stop($files, 2);
        file_put_contents($this->folder . '/Show - S01E02.mkv', 'an upgrade of episode 2');

        $result = $this->decisions(self::rowOf($files), keepsRow: true)->reject([1], false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Show - S01E02.mkv', $result->getMessage());
        self::assertSame('an upgrade of episode 2', file_get_contents($this->folder . '/Show - S01E02.mkv'));
        self::assertSame('episode 1', file_get_contents($this->folder . '/Show - S01E01.mkv'));
    }

    /** @return iterable<string, array{int}> */
    public static function subsStops(): iterable
    {
        foreach ([3, 6, 10] as $moves) {
            yield sprintf('after %d moves', $moves) => [$moves];
        }
    }

    /**
     * A part's subtitle in a Subs folder goes into the part's own folder there, which the install
     * makes, so Reject removes each such folder it empties when it takes the subtitle back, and
     * puts the original's own folder there back with its subtitle, as it was before the split.
     */
    #[DataProvider('subsStops')]
    public function testRejectRemovesThePartFoldersOfTheSubsFolderItEmptied(int $moves): void
    {
        $own = $this->folder . '/Subs/Show - S01E01-E02/2_English.srt';
        mkdir(dirname($own), 0777, true);
        file_put_contents($own, 'Subs subtitle of both');
        touch($own, self::SPLIT_AT);
        file_put_contents($this->folder . '/.tmp/part1.subs.srt', 'Subs 1');
        file_put_contents($this->folder . '/.tmp/part2.subs.srt', 'Subs 2');
        $files = [
            new StagedFile($this->folder . '/.tmp/part1.subs.srt', $this->folder . '/Subs/Show - S01E01/2_English.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
            // The trash of this test drops the folders the real trash keeps, so the two subtitles
            // differ in name here to stay apart in it when Reject sends them there.
            new StagedFile($this->folder . '/.tmp/part2.subs.srt', $this->folder . '/Subs/Show - S01E02/3_English.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent),
            ...$this->files(),
            new StagedFile($own, $this->trash . '/2_English.srt', StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: (int) filesize($own), sourceMtime: self::SPLIT_AT),
        ];
        if ($moves === 10) {
            $installed = $this->installer(FileTransferFactory::sameDevice())->install($files, new TaskRunFile($this->folder . '/' . self::ORIGINAL_NAME));
            self::assertTrue($installed->isSuccess(), $installed->getMessage());
            self::assertDirectoryExists($this->folder . '/Subs/Show - S01E01');
            self::assertDirectoryDoesNotExist(dirname($own), 'The install removes the folder of the original that it emptied.');
        } else {
            $this->stop($files, $moves);
        }
        $row = self::rowOf($files);
        $row = new StagedOutput(1, 12, $row->taskKey, 40, $row->sourcePath, $row->sourceSize, $row->sourceMtime, $files, $row->bytes + strlen('Subs 1Subs 2'), $row->stagedAt, reviewReason: StagedOutputRepository::INSTALL_UNFINISHED);

        $result = $this->decisions($row)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([...self::BEFORE, 'Subs/Show - S01E01-E02/2_English.srt' => 'Subs subtitle of both'], $this->folderContents());
        self::assertDirectoryDoesNotExist($this->folder . '/Subs/Show - S01E01');
        self::assertDirectoryDoesNotExist($this->folder . '/Subs/Show - S01E02');
    }

    /**
     * Runs the install with a transfer that stops after `$moves` moves, as a kill leaves the disk.
     * Eight moves finish the install, which a run stopped before it deleted the row leaves as it is.
     *
     * @param list<StagedFile> $files
     */
    private function stop(array $files, int $moves, bool $sameDevice = true): void
    {
        $original = new TaskRunFile($this->folder . '/' . self::ORIGINAL_NAME);
        if ($moves === 8) {
            $installed = $this->installer($sameDevice ? FileTransferFactory::sameDevice() : FileTransferFactory::crossDevice())->install($files, $original);
            self::assertTrue($installed->isSuccess(), $installed->getMessage());

            return;
        }
        $stopped = null;
        try {
            $result = $this->installer(FileTransferFactory::stoppingAfterMoves($moves, $sameDevice))->install($files, $original);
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
        $files = [];
        foreach (self::PARTS as $temp => [$name]) {
            $role = str_ends_with($temp, '.srt') ? StagedFileRole::PartSidecar : StagedFileRole::Part;
            $files[] = new StagedFile($this->folder . '/.tmp/' . $temp, $this->folder . '/' . $name, $role, OutputKind::AddIndependent);
        }
        $original = $this->folder . '/' . self::ORIGINAL_NAME;
        // The split records the original's size and time on the row, not on its archive entry.
        $files[] = new StagedFile($original, $this->trash . '/' . self::ORIGINAL_NAME, StagedFileRole::Archive, OutputKind::Trash);
        $subtitle = $this->folder . '/Show - S01E01-E02.en.srt';
        $files[] = new StagedFile($subtitle, $this->trash . '/' . basename($subtitle), StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: (int) filesize($subtitle), sourceMtime: self::SPLIT_AT);
        $files[] = new StagedFile($this->folder . '/Show - S01E01-E02.nfo', $this->trash . '/Show - S01E01-E02.nfo', StagedFileRole::Archive, OutputKind::TrashConsumed);
        $files[] = new StagedFile($this->folder . '/' . self::PICTURE, $this->trash . '/0.jpg', StagedFileRole::Archive, OutputKind::TrashConsumed);

        return $files;
    }

    /** @param list<StagedFile> $files */
    private static function rowOf(array $files): StagedOutput
    {
        $bytes = array_sum(array_map(static fn(array $part): int => strlen($part[1]), self::PARTS));
        $original = array_find($files, static fn(StagedFile $file): bool => $file->kind === OutputKind::Trash);
        self::assertNotNull($original);

        return new StagedOutput(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 40, $original->tempPath, strlen(self::BEFORE[self::ORIGINAL_NAME]), self::SPLIT_AT, $files, $bytes, '2026-12-01 10:00:00', reviewReason: StagedOutputRepository::INSTALL_UNFINISHED);
    }

    private function installer(FileTransfer $transfer): StagedOutputInstaller
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $policy = FixedLongNameConfig::policy();

        return new StagedOutputInstaller(
            $transfer,
            OutputTempPaths::alwaysReturning('/unused'),
            $resultHandler,
            $logger,
            self::createStub(FileInstaller::class),
            $policy,
            new JoinedInstallUndo($transfer, $policy, $resultHandler, $logger),
        );
    }

    private function decisions(StagedOutput $row, bool $keepsRow = false, ?FileTransfer $transfer = null): StagedOutputDecisions
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects($keepsRow ? self::never() : self::once())->method('delete')->willReturn(Result::successWithInt(1));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        $copies = self::createStub(\App\Library\Files\TrashCopyRepository::class);
        $copies->method('record')->willReturn(Result::successWithInt(1));
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $transfer ??= FileTransferFactory::sameDevice();
        $policy = FixedLongNameConfig::policy();
        mkdir($this->trash . '/rejected');

        return new StagedOutputDecisions(
            $repository,
            self::createStub(TaskHandler::class),
            self::createStub(TaskJobRepository::class),
            self::createStub(JobSettingsRepository::class),
            $lifecycle,
            self::createStub(StagedOutputNotifier::class),
            $transfer,
            new \Tests\Support\FlatTrashPathProvider(fn(): string => $this->trash . '/rejected'),
            OutputTempPaths::alwaysReturning('/unused'),
            $resultHandler,
            $logger,
            new TaskRegistry(),
            $copies,
            self::createStub(\App\Streaming\HlsSessionStopper::class),
            new JoinedInstallUndo($transfer, $policy, $resultHandler, $logger),
            new SplitInstallUndo($transfer, $policy, $resultHandler, $logger),
        );
    }

    /** @return array<string, string> The folder's files and what each holds, by the path inside it, without its `.tmp`. */
    private function folderContents(): array
    {
        $contents = [];
        $prefix = strlen($this->folder) + 1;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $path = str_replace('\\', '/', $file->getPathname());
            if ($file->isFile() && !str_contains($path, '/.tmp/')) {
                $contents[substr($path, $prefix)] = (string) file_get_contents($path);
            }
        }
        ksort($contents);

        return $contents;
    }

    /** @return list<string> The files of the original that are in the trash. */
    private function trashed(): array
    {
        return array_values(array_filter(glob($this->trash . '/*') ?: [], 'is_file'));
    }

    /** @return list<string> What the rejected outputs in the trash hold, in order. */
    private function rejected(): array
    {
        $held = array_map(static fn(string $path): string => (string) file_get_contents($path), glob($this->trash . '/rejected/*') ?: []);
        sort($held);

        return $held;
    }
}
