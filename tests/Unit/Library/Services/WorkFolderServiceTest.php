<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\TaskTargetRefusalList;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\WorkFolderService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A target outside every library becomes a work folder under the nesting rules of
 * docs/LIBRARY_ACCESS.md "The rules", and removing one purges before it forgets.
 *
 * The refusal list is stubbed to allow, because this host's temp directory sits under the
 * Windows directory it refuses. {@see \Tests\Unit\Library\Access\TaskTargetRefusalListTest}
 * holds the list itself.
 */
#[AllowMockObjectsWithoutExpectations]
final class WorkFolderServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('workfolder');
        mkdir($this->root . '/downloads/Show.S01', 0777, true);
        mkdir($this->root . '/media/Series', 0777, true);
        file_put_contents($this->root . '/downloads/loose.srt', '');
        file_put_contents($this->root . '/downloads/Show.S01/e01.srt', '');
    }

    public function testAnOutsideFolderIsPlannedAsItself(): void
    {
        $result = $this->service()->foldersToCreate([$this->root . '/downloads']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$this->root . '/downloads'], $result->getValue());
    }

    /** A target on a share that gives no answer is refused at once, saying so, and asked from a child. */
    /** A work folder whose path names no folder holds no target, so a task is asked about its own folder. */
    public function testAWorkFolderWhosePathNamesNoFolderHoldsNothing(): void
    {
        $broken = new Library('broken', 'Broken', '', [], LibraryKind::WorkFolder, [['path' => ' /']]);

        self::assertNull(new \ReflectionMethod(WorkFolderService::class, 'owningWorkFolder')->invoke(null, '/downloads/Show.S01', [$broken]));
    }

    public function testATargetOnASilentShareIsRefusedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $service = $this->service(rootGuard: \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/downloads', $disk));

        $result = $service->foldersToCreate(['//nas/downloads/Show.S01']);

        self::assertTrue($result->isFailure());
        self::assertSame('A task cannot run on //nas/downloads/Show.S01 now, because the drive that holds it is not answering.', $result->getMessage());
        self::assertSame(['//nas/downloads'], $disk->asked);
    }

    public function testAFileTargetPlansTheFolderHoldingIt(): void
    {
        $result = $this->service()->foldersToCreate([$this->root . '/downloads/loose.srt']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$this->root . '/downloads'], $result->getValue());
    }

    public function testNestedTargetsCollapseIntoTheOutermostFolder(): void
    {
        $result = $this->service()->foldersToCreate([
            $this->root . '/downloads/Show.S01/e01.srt',
            $this->root . '/downloads',
            $this->root . '/downloads/Show.S01',
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$this->root . '/downloads'], $result->getValue());
    }

    public function testATargetInsideAWorkFolderReusesIt(): void
    {
        $service = $this->service([self::workFolder('downloads', 'downloads', $this->root . '/downloads')]);

        $result = $service->foldersToCreate([$this->root . '/downloads/Show.S01']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    public function testATargetHoldingAWorkFolderIsRefusedNamingIt(): void
    {
        $service = $this->service([self::workFolder('show', 'Show', $this->root . '/downloads/Show.S01')]);

        $result = $service->foldersToCreate([$this->root . '/downloads']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('holds the work folder "Show" at ' . $this->root . '/downloads/Show.S01', $result->getMessage());
        self::assertStringContainsString('Remove it first.', $result->getMessage());
    }

    public function testATargetHoldingALibraryIsRefusedNamingIt(): void
    {
        $service = $this->service([self::library('series', 'Series', $this->root . '/media/Series')]);

        $result = $service->foldersToCreate([$this->root . '/media']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('holds the library "Series"', $result->getMessage());
    }

    public function testAMissingTargetIsRefused(): void
    {
        $result = $this->service()->foldersToCreate([$this->root . '/not-there']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not exist on this machine', $result->getMessage());
    }

    public function testTheRefusalListIsAskedBeforeTheDisk(): void
    {
        $refusals = self::createStub(TaskTargetRefusalList::class);
        $refusals->method('refusal')->willReturn('A task cannot run on /, because it is the root of a filesystem.');

        $result = $this->service(refusals: $refusals)->foldersToCreate(['/']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('root of a filesystem', $result->getMessage());
    }

    /** A new work folder takes neither a key nor a name any row already has, removed rows included. */
    public function testCreateWritesAWorkFolderEntryWithAFreeIdAndName(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listTakenKeysAndNames')->willReturn(Result::successWithArray([
            ['config_key' => 'downloads', 'name' => 'downloads'],
        ]));
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::once())->method('addWorkFolders')
            ->with([[
                'id'          => 'downloads-2',
                'name'        => 'downloads 2',
                'description' => '',
                'kind'        => LibraryKind::WorkFolder->value,
                'paths'       => [[
                    'path'            => $this->root . '/downloads',
                    'media_type'      => 'unknown',
                    'title_depth'     => 1,
                    'connection_id'   => null,
                    'inotify_enabled' => false,
                    'media_servers'   => [],
                ]],
            ]])
            ->willReturn(Result::successWithArray([self::workFolder('downloads-2', 'downloads 2', $this->root . '/downloads')]));

        $result = $this->service(repository: $repository, sync: $sync)->create([$this->root . '/downloads']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $result->getValue());
    }

    public function testCreatingNothingWritesNothing(): void
    {
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::never())->method('addWorkFolders');

        self::assertTrue($this->service(sync: $sync)->create([])->isSuccess());
    }

    /**
     * Removal purges by the work folder's one path, which reads the path range index, and the
     * purge comes before the entry goes.
     */
    public function testRemovalPurgesTheRowsUnderItsPathBeforeTheEntryGoes(): void
    {
        $order = [];
        $purger = $this->createMock(LibraryDataPurger::class);
        $purger->expects(self::never())->method('purgeByLibrary');
        $purger->expects(self::once())->method('purgeByPath')->with($this->root . '/downloads')
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'purge';

                return Result::successWithArray([]);
            });
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::once())->method('removeWorkFolder')->with('downloads')
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'remove';

                return Result::success();
            });

        $result = $this->service(
            entries: [
                self::library('series', 'Series', $this->root . '/media/Series'),
                self::workFolder('downloads', 'downloads', $this->root . '/downloads'),
            ],
            sync: $sync,
            purger: $purger,
        )->remove('downloads');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['purge', 'remove'], $order);
    }

    public function testAFailedPurgeKeepsTheWorkFolder(): void
    {
        $purger = self::createStub(LibraryDataPurger::class);
        $purger->method('purgeByPath')->willReturn(Result::databaseFailure('locked'));
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::never())->method('removeWorkFolder');

        $result = $this->service(
            entries: [self::workFolder('downloads', 'downloads', $this->root . '/downloads')],
            sync: $sync,
            purger: $purger,
        )->remove('downloads');

        self::assertTrue($result->isFailure());
    }

    public function testRemovingALibraryIdIsRefused(): void
    {
        $purger = $this->createMock(LibraryDataPurger::class);
        $purger->expects(self::never())->method('purgeByPath');
        $purger->expects(self::never())->method('purgeByLibrary');

        $result = $this->service(
            entries: [self::library('series', 'Series', $this->root . '/media/Series')],
            purger: $purger,
        )->remove('series');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No work folder has the ID series', $result->getMessage());
    }

    // preview()

    /** A folder outside everything previews the work folder a launch would create, and writes nothing. */
    public function testPreviewNamesTheWorkFolderALaunchWouldCreate(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listTakenKeysAndNames')->willReturn(Result::successWithArray([
            ['config_key' => 'downloads', 'name' => 'downloads'],
        ]));
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::never())->method('addWorkFolders');

        $result = $this->service(repository: $repository, sync: $sync)->preview($this->root . '/downloads/loose.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['status' => 'create', 'name' => 'downloads 2', 'path' => $this->root . '/downloads'], $result->getValue());
    }

    public function testPreviewOfAFolderInsideAWorkFolderNamesThatWorkFolder(): void
    {
        $service = $this->service([self::workFolder('downloads', 'Downloads', $this->root . '/downloads')]);

        foreach ([$this->root . '/downloads', $this->root . '/downloads/Show.S01', $this->root . '/downloads/loose.srt'] as $target) {
            $result = $service->preview($target);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['status' => 'work_folder', 'name' => 'Downloads', 'path' => $this->root . '/downloads'], $result->getValue(), $target);
        }
    }

    /** A library answers before the disk is asked, so a library path on a share that is away still previews. */
    public function testPreviewOfAFolderInsideALibraryNamesTheLibrary(): void
    {
        $result = $this->service([self::library('series', 'Series', $this->root . '/media/Series')])
            ->preview($this->root . '/media/Series/Missing Show');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['status' => 'library', 'name' => 'Series', 'path' => $this->root . '/media/Series'], $result->getValue());
    }

    public function testPreviewRefusesWithTheSentenceTheLaunchWouldUse(): void
    {
        $service = $this->service([self::workFolder('show', 'Show', $this->root . '/downloads/Show.S01')]);

        $result = $service->preview($this->root . '/downloads');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('because it holds the work folder "Show"', $result->getMessage());
        self::assertTrue($service->preview('')->isFailure());
    }

    /** @param list<Library> $entries */
    private function service(
        array                     $entries = [],
        ?TaskTargetRefusalList    $refusals = null,
        ?LibraryRepository        $repository = null,
        ?LibraryConfigSyncService $sync = null,
        ?LibraryDataPurger        $purger = null,
        ?\App\Core\Files\UnreachableRootGuard $rootGuard = null,
    ): WorkFolderService {
        $logger = new SpyLogger();
        if ($refusals === null) {
            $refusals = self::createStub(TaskTargetRefusalList::class);
            $refusals->method('refusal')->willReturn(null);
        }
        if ($repository === null) {
            $repository = self::createStub(LibraryRepository::class);
            $repository->method('listTakenKeysAndNames')->willReturn(Result::successWithArray([]));
        }

        return new WorkFolderService(
            FixedLibraryRegistry::of($entries),
            $refusals,
            $sync ?? self::createStub(LibraryConfigSyncService::class),
            $repository,
            $purger ?? self::createStub(LibraryDataPurger::class),
            $logger,
            new ResultHandler($logger),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    private static function workFolder(string $id, string $name, string $path): Library
    {
        return new Library($id, $name, '', [new LibraryPath($path, 'unknown', 1, null, false)], LibraryKind::WorkFolder);
    }

    private static function library(string $id, string $name, string $path): Library
    {
        return new Library($id, $name, '', [new LibraryPath($path, 'series', 1, null, false)]);
    }
}
