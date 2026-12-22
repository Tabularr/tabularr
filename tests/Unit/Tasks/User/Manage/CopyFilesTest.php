<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Plans\CopyPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\CopyFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CopyFilesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use AssertsResults;

    private string $tmp;
    private TaskPlanRegistry $registry;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('copyfiles');
        $this->registry = new TaskPlanRegistry();
    }

    public function testAVideosSidecarsAreCopiedWithIt(): void
    {
        $libRoot = $this->tmp . '/lib';
        $destDir = $libRoot . '/movies';
        mkdir($destDir, 0777, true);
        $src = $this->makeFile('src/a.mkv');
        $srt = $this->makeFile('src/a.en.srt');
        $this->seed($destDir, $src);

        $outcome = $this->runTask($src, [$libRoot]);

        self::assertFileExists($srt);
        self::assertFileExists($destDir . '/a.en.srt');
        self::assertSame([OutputKind::AddIndependent, OutputKind::AddIndependent], array_column($outcome->outputs, 'kind'));
        self::assertSame(['Destination', 'Sidecars'], array_column(array_filter($outcome->report->details ?? [], static fn($detail): bool => $detail->kind === 'tags'), 'label'));
    }

    public function testCopyInsideLibraryDeclaresAddIndependent(): void
    {
        $libRoot = $this->tmp . '/lib';
        $destDir = $libRoot . '/movies';
        mkdir($destDir, 0777, true);
        $src = $this->makeFile('src/a.mkv');
        $this->seed($destDir, $src);

        $outcome = $this->runTask($src, [$libRoot]);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->needsUpdate);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
        self::assertFileExists($src); // source untouched
        self::assertFileExists($destDir . '/a.mkv');
    }

    /**
 * A copy outside every library declares an untracked output rather than nothing.
 *
 * This test asserted `assertCount(0, ...)` until a lab finding. A bare `changed`
 * with no declared output is the shape the effect contract treats as a lie, so the
 * reconciler errored the item and a 2.13 GB copy that had verified perfectly ended
 * its run `completed_with_errors` with a message about an identity contract, which
 * is not something the person who asked for a copy can act on.
 */
    public function testCopyOutsideLibraryDeclaresAnUntrackedOutput(): void
    {
        $libRoot = $this->tmp . '/lib';
        mkdir($libRoot, 0777, true);
        $destDir = $this->tmp . '/outside';
        mkdir($destDir, 0777, true);
        $src = $this->makeFile('src/a.mkv');
        $this->seed($destDir, $src);

        $outcome = $this->runTask($src, [$libRoot]);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->needsUpdate);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::AddUntracked, $outcome->outputs[0]->kind);
        self::assertSame($destDir . '/a.mkv', $outcome->outputs[0]->path);
        self::assertFileExists($destDir . '/a.mkv');
    }

    public function testFolderExpandedCopyHonorsExplicitNewPath(): void
    {
        $libRoot = $this->tmp . '/lib';
        mkdir($libRoot, 0777, true);
        $src = $this->makeFile('src/show/a.mkv');
        // Explicit destination preserves the folder subtree under the library.
        $newPath = $libRoot . '/show' . '/a.mkv';

        $planResult = CopyPlan::fromArray([
            'version'         => 1,
            'destination_dir' => $libRoot,
            'entries'         => [['media_file_id' => 1, 'path' => $src, 'new_path' => $newPath]],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(CopyPlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0]]);

        $outcome = $this->task([$libRoot])->processItem($this->taskRunFile($src));
        self::assertTrue($outcome->isSuccess());
        $value = $outcome->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $value);
        self::assertSame(OutputKind::AddIndependent, $value->outputs[0]->kind);
        self::assertFileExists($newPath);
        self::assertFileExists($src); // source untouched
    }

    /** An existing destination is skipped and both files retain their bytes. */
    public function testCopySkipsAnOccupiedName(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destination = $this->makeFile('dest/a.mkv');
        file_put_contents($destination, 'OCCUPANT');
        $this->seed(dirname($destination), $src);

        $result = $this->task([])->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame('CopyFiles', $result->getCategory());
        self::assertSame('A file with the same name already exists at the destination', $result->getValue()->report?->summary);
        $outcome = $result->getValue();
        self::assertSame([
            ItemResolution::Skipped, false, [], 'content', 'OCCUPANT',
            'Skipped: A file with the same name already exists at the destination.',
        ], [
            $outcome->resolution, $outcome->changed, $outcome->outputs,
            file_get_contents($src), file_get_contents($destination), $result->getMessage(),
        ]);
    }

    /** Missing destination parents are created before a verified copy preserves the source. */
    public function testCopyCreatesMissingDestinationParents(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destination = $this->tmp . '/new' . '/nested';
        $this->seed($destination, $src);

        $result = $this->task([$this->tmp])->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertSame([
            'content', 'content', true, OutputKind::AddIndependent,
            $destination . '/a.mkv',
        ], [
            file_get_contents($src), file_get_contents($destination . '/a.mkv'),
            $outcome->changed, $outcome->outputs[0]->kind, $outcome->outputs[0]->path,
        ]);
    }

    /** A file blocking a destination parent reports a filesystem failure. */
    public function testCopyReportsABlockedDestinationDirectory(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $blocker = $this->makeFile('dest/blocker');
        $destination = $blocker . '/nested';
        $this->seed($destination, $src);

        $result = $this->task([])->processItem($this->taskRunFile($src));

        self::assertSame([true, ResultSubtype::FileSystemFailure,
            "Could not create the destination folder\n" . PathNormalizer::forDisplay($destination), 'content', 'content'], [
                $result->isFailure(), $result->getSubtype(), $result->getMessage(), file_get_contents($src), file_get_contents($blocker),
            ]);
    }

    /** A missing source is skipped without creating a destination tree. */
    public function testCopySkipsAMissingSource(): void
    {
        $src = $this->tmp . '/missing.mkv';
        $destination = $this->tmp . '/dest';
        $this->seed($destination, $src);

        $result = $this->task([])->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertSame([ItemResolution::Skipped, false,
            'Skipped: Source file is missing on disk.'], [
                $result->getValue()->resolution, is_dir($destination), $result->getMessage(),
            ]);
    }

    /** A source already in the destination remains a skipped item. */
    public function testCopySkipsItsOwnSourcePath(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $this->seed(dirname($src), $src);

        $result = $this->task([])->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertSame([ItemResolution::Skipped, 'content',
            'Skipped: File is already in the destination folder.'], [
                $result->getValue()->resolution, file_get_contents($src), $result->getMessage(),
            ]);
    }

    /** An unplanned file is skipped before the destination is selected. */
    public function testCopySkipsAnUnplannedSource(): void
    {
        $src = $this->makeFile('src/a.mkv');

        $result = $this->task([])->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertSame([ItemResolution::Skipped, 'Skipped: No plan entry for this file.'], [
            $result->getValue()->resolution, $result->getMessage(),
        ]);
    }

    /**
     * The copy of a video and of the subtitles that go with it asks the destination's disk for the
     * room of all of them first, with the margin a video keeps, so a disk one byte short copies
     * none of them and says why.
     */
    public function testADestinationDiskWithoutRoomForTheVideoAndItsSidecarsCopiesNone(): void
    {
        $destDir = $this->tmp . '/dest';
        mkdir($destDir);
        $src = $this->makeFile('src/a.mkv');
        $this->makeFile('src/a.en.srt');
        $this->seed($destDir, $src);

        $result = $this->task([], FileTransferFactory::sameDeviceWithFreeSpace(2 * strlen('content') + SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES - 1))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('and Tabularr keeps 256 MB free beside each output it writes, so the copy of ', (string) $result->getCause()?->getMessage());
        self::assertStringContainsString('a.mkv and of the file that goes with it, about 14 B, was not written.', (string) $result->getCause()?->getMessage());
        self::assertSame(['.', '..'], scandir($destDir));
    }

    /** A disk with room for the video and its sidecars and the margin, and no more, copies them. */
    public function testADestinationDiskWithRoomForTheVideoAndItsSidecarsCopiesThem(): void
    {
        $destDir = $this->tmp . '/dest';
        mkdir($destDir);
        $src = $this->makeFile('src/a.mkv');
        $this->makeFile('src/a.en.srt');
        $this->seed($destDir, $src);

        $result = $this->task([], FileTransferFactory::sameDeviceWithFreeSpace(2 * strlen('content') + SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($destDir . '/a.mkv');
        self::assertFileExists($destDir . '/a.en.srt');
    }

    /** A refused transfer reports its error and leaves the source available. */
    public function testCopyReportsATransferFailure(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destination = $this->tmp . '/dest';
        mkdir($destination);
        $this->seed($destination, $src);

        $result = $this->task([], FileTransferFactory::readOnlyUnder($destination))
            ->processItem($this->taskRunFile($src));

        self::assertSame([true, ResultSubtype::FileSystemFailure, 'content', false], [
            $result->isFailure(), $result->getSubtype(), file_get_contents($src),
            is_file($destination . '/a.mkv'),
        ]);
    }

    /** Completion notifies only existing destinations and forwards both notification choices. */
    public function testAfterRunNotifiesExistingExplicitAndBasenameDestinations(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $explicit = $this->makeFile('dest/nested/renamed.mkv');
        $basename = $this->makeFile('dest/a.mkv');
        $planResult = CopyPlan::fromArray([
            'version' => 1,
            'destination_dir' => dirname($basename),
            'ask_connections_to_rescan' => true,
            'entries' => [
                ['media_file_id' => 1, 'path' => $src, 'new_path' => $explicit],
                ['media_file_id' => 2, 'path' => $src],
                ['media_file_id' => 3, 'path' => $this->tmp . '/missing.mkv'],
            ],
        ]);
        $plan = self::assertSucceeded($planResult);
        $this->registry->initialize($plan, []);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterCopy')->with([$explicit, $basename], true);

        $this->task([], broadcaster: $broadcaster)->afterRun();
    }

    /**
     * A run of Copy Files whose plan is read in pages, a few entries at a time, copies every file with its
     * sidecars, fits each name to the files its folder receives, and tells the copies a page at a time, as a
     * run that holds its plan whole does.
     */
    public function testARunWhosePlanIsReadInPagesCopiesEveryFileAndTellsEachCopy(): void
    {
        $entries = [];
        $copies = [];
        foreach (['b', 'a', 'c', 'e', 'd'] as $index => $name) {
            $source = PathNormalizer::normalize($this->makeFile('src/Show/Season 01/' . $name . '.mkv'));
            $this->makeFile('src/Show/Season 01/' . $name . '.en.srt');
            $copy = PathNormalizer::normalize($this->tmp) . '/dest/Show/Season 01/' . $name . '.mkv';
            $entries[] = ['media_file_id' => $index + 1, 'path' => $source, 'new_path' => $copy];
            $copies[] = $copy;
        }
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => PathNormalizer::normalize($this->tmp) . '/dest', 'ask_connections_to_rescan' => true, 'entries' => $entries], 2);
        $told = [];
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('afterCopy')->willReturnCallback(static function (array $paths, bool $ask) use (&$told): void {
            self::assertTrue($ask);
            array_push($told, ...$paths);
        });
        $task = $this->task([], broadcaster: $broadcaster);

        foreach ($entries as $entry) {
            self::assertSucceeded($task->processItem($this->taskRunFile($entry['path'])));
        }
        $task->afterRun();

        foreach ($copies as $copy) {
            self::assertFileExists($copy);
            self::assertFileExists(substr($copy, 0, -4) . '.en.srt', 'the sidecar is copied with its video');
        }
        self::assertEqualsCanonicalizing($copies, $told, 'each copy is told');
        $db->close();
    }

    /**
     * Seeds the registry with a Copy Files plan whose entries are rows of an in-memory database, read
     * `$pageSize` at a time, as a run of Copy Files reads them. Gives the database, which the test closes.
     *
     * @param array<string, mixed> $raw
     */
    private function seedInPages(array $raw, int $pageSize): \App\Core\Database\SqliteConnection
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (1, '24498c2a')"));
        $rows = \App\Tasks\Jobs\JobPlanEntryRepository::on((new \App\Core\Database\SqliteRunnerFactory())->createStatementRunner($db, $logger));
        $entries = $raw['entries'] ?? [];
        self::assertIsArray($entries);
        unset($raw['entries']);
        /** @var list<array<string, mixed>> $entries */
        self::assertTrue($rows->insertEntries(1, $entries, 0, static fn(array $entry): ?string => CopyPlan::folderOfEntry($raw, $entry))->isSuccess());
        $plan = CopyPlan::withoutEntriesFromArray($raw)->getValue();
        self::assertInstanceOf(CopyPlan::class, $plan);
        $this->registry->initializeInPages($plan, \App\Tasks\Jobs\PlanEntriesInRows::of($rows, 1, CopyPlan::class, new ResultHandler($logger), $pageSize));

        return $db;
    }

    // helpers

    /** Every planned result names the file's destination or its refusal. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $source = $this->makeFile('source/a.mkv');
        $destination = $this->tmp . '/lib/dest';
        mkdir($destination, 0777, true);
        if ($case === 'outside') {
            $destination = $this->tmp . '/outside';
            mkdir($destination);
        }
        if ($case === 'same') {
            $destination = dirname($source);
        }
        if ($case === 'folder failure') {
            rmdir($destination);
            file_put_contents($destination, 'blocker');
            $destination .= '/nested';
        }
        if ($case !== 'unplanned') {
            $this->seed($destination, $source);
        }
        if ($case === 'missing') {
            unlink($source);
        }
        if ($case === 'occupied') {
            file_put_contents($destination . '/a.mkv', 'occupant');
        }
        $transfer = match ($case) {
            'folder failure' => FileTransferFactory::readOnlyUnder($destination),
            'transfer failure' => FileTransferFactory::crossDevice(true),
            default => FileTransferFactory::sameDevice(),
        };
        $logger = new \Tests\Support\Logging\SpyLogger();
        $task = $this->task([$this->tmp . '/lib'], transfer: $transfer, logger: $logger, dryRun: $case === 'dry');
        $result = $task->processItem($this->taskRunFile($source));
        if (in_array($case, ['folder failure', 'transfer failure'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($case === 'folder failure' ? 'Could not create the destination folder' : 'Could not copy the file', $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertFileExists($source);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $skip = in_array($case, ['unplanned', 'missing', 'same', 'occupied'], true);
        self::assertSame($skip ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(!$skip && $case !== 'dry', $outcome->changed);
        self::assertSame($case === 'dry', $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        $summary = match ($case) {
            'unplanned' => 'No plan entry for this file',
            'missing' => 'Source file is missing on disk',
            'same' => 'File is already in the destination folder',
            'occupied' => 'A file with the same name already exists at the destination',
            'dry' => 'Would copy to dest',
            'outside' => 'Copied to outside',
            default => 'Copied to dest',
        };
        self::assertSame($summary, $outcome->report?->summary);
        if ($case === 'occupied') {
            $this->assertNormalLog($logger, 'The destination already contains this file name, so the file is skipped.');
            self::assertContains('Destination: ' . PathNormalizer::forDisplay($destination . '/a.mkv'), $logger->messagesAt(\App\Core\Models\LogLevel::Debug));
        }
        if (!$skip) {
            self::assertSame('Destination', $outcome->report->details[0]->label);
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Added, $outcome->report->details[0]->tone);
            self::assertSame([['text' => 'a.mkv', 'title' => $destination . '/a.mkv']], $outcome->report->details[0]->items);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['changed', 'outside', 'dry', 'unplanned', 'missing', 'same', 'occupied', 'folder failure', 'transfer failure'] as $case) {
            yield $case => [$case];
        }
    }

    public function testADeepDestinationFitsTheFileNameAndKeepsEveryFolder(): void
    {
        $source = $this->makeFile('src/' . str_repeat('Title', 24) . '.mkv');
        $folder = $this->tmp . '/deep/' . str_repeat('folder', 6);
        $this->seed($folder, $source);
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($folder) + 65);
        $task = $this->task([], policy: $policy);
        $result = $task->processItem($this->taskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        $actual = $outcome->outputs[0]->path;
        self::assertSame($folder, dirname($actual));
        self::assertNotSame(basename($source), basename($actual));
        self::assertFileExists($actual);
        self::assertFileExists($source);
        self::assertLessThanOrEqual(strlen($folder) + 65, strlen($actual) + 10);
        self::assertNotNull($outcome->report);
        self::assertStringContainsString(basename($source), $outcome->report->toLogLine());
        self::assertStringContainsString(basename($actual), $outcome->report->toLogLine());
        self::assertSame($actual, $this->registry->destinationFor($source, 'unfitted'));
    }

    /** @param list<string> $libraryRoots */
    private function runTask(string $src, array $libraryRoots): ProcessOutcome
    {
        $result = $this->task($libraryRoots)->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        return $outcome;
    }

    private function seed(string $destDir, string $srcPath): void
    {
        $planResult = CopyPlan::fromArray([
            'version'         => 1,
            'destination_dir' => $destDir,
            'entries'         => [['media_file_id' => 1, 'path' => $srcPath]],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(CopyPlan::class, $plan);
        $this->registry->initialize($plan, [$srcPath => $plan->entries()[0]]);
    }

    /** A dry run with an existing destination preserves both files and sends no notification. */
    public function testDryRunKeepsTheSourceAndSuppressesCompletion(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest';
        mkdir($dest);
        $this->seed($dest, $src);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $task = $this->task([], broadcaster: $broadcaster, dryRun: true);

        $result = $task->processItem($this->taskRunFile($src));
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('content', file_get_contents($src));
        self::assertFileDoesNotExist($dest . '/a.mkv');
        $this->makeFile('dest/a.mkv');
        $task->afterRun();
    }

    /** Copy preserves the modification time of the source on the transfer options. */
    public function testCopyPreservesTheSourceModificationTime(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1_700_000_000);
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $outcome = $this->runTask($src, []);

        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($outcome->outputs[0]->path));
        self::assertSame('content', file_get_contents($src));
    }

    /** A dry copy creates no destination directory. */
    public function testDryRunWithMissingParents(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/absent' . '/nested';
        $this->seed($dest, $src);
        $result = $this->task([], dryRun: true)->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('Would copy to nested', $result->getValue()->report?->summary);
        self::assertSame($dest . '/a.mkv', $result->getValue()->report->details[1]->text);
        self::assertSame('content', file_get_contents($src));
        self::assertFileDoesNotExist($dest . '/a.mkv');
        self::assertDirectoryDoesNotExist(dirname($dest));
    }

    /** @param list<string> $libraryRoots */
    private function task(array $libraryRoots, ?FileTransfer $transfer = null, ?LibraryChangeBroadcaster $broadcaster = null, bool $dryRun = false, ?\App\Core\Files\LongNamePolicy $policy = null, ?LoggerInterface $logger = null): CopyFiles
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray($libraryRoots));
        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        $fileTransfer = $this->guardedTransfer($this->tmp, $transfer ?? FileTransferFactory::sameDevice());

        return new CopyFiles(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $guard,
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $fileTransfer,
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner($policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            followingSidecars: new \App\Tasks\User\Manage\FollowingSidecars(new \App\Library\Rename\SidecarFiles($fileTransfer, self::createStub(ResultHandler::class), \Tests\Support\Config\FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository()), $fileTransfer, self::createStub(ResultHandler::class), \Tests\Support\Config\FixedLongNameConfig::policy()),
        );
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function makeFile(string $relative): string
    {
        $path = $this->tmp . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'content');
        return $path;
    }
}
