<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Files\WritePolicy;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\UnrecordedTrashFinder;
use App\Library\Owed\OwedWorkLedger;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * Files already in a trash with no record are found, and recorded or deleted when a person
 * chose that (goal 3). A file the app did not name, and one a record names, are never touched.
 */
final class UnrecordedTrashFinderTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private string $library;
    private string $trash;

    protected function setUp(): void
    {
        parent::setUp();
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('unrecorded-trash'));
        $this->library = $root . '/tv';
        $this->trash = $this->library . '/.trash';
        mkdir($this->trash . '/MoveToTrash/Show/Season 01', 0777, true);
        mkdir($this->library . '/Show/Season 01', 0777, true);
        $this->seedTrack();
        $this->exec("UPDATE media_files SET file_path = '{$this->library}/Show/Season 01/e1.mkv', deleted_at = '2026-11-01 00:00:00', deleted_reason = 'trashed' WHERE id = 1");
    }

    public function testOnlyTheAppsCopiesThatNoRecordNamesAreFound(): void
    {
        $base = $this->trash . '/MoveToTrash/Show/Season 01/';
        foreach (['e1.mkv.trashed', 'e2.mkv.trashed', 'e3.mkv.trashed', 'e4.mkv.trashed', 'someone-elses.mkv'] as $name) {
            file_put_contents($base . $name, 'bytes');
        }
        $this->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (9, '{$base}e2.mkv.trashed')");
        $this->exec("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at) VALUES (0, 's', 1, 't', 'replaced', '{$base}e3.mkv.trashed', '2026-11-25 00:00:00')");
        self::assertSucceeded((new OwedTrashRecords($this->main, $this->factory, $this->logger, new OwedWorkLedger($this->main, $this->logger, $this->factory)))->owe($base . 'e4.mkv.trashed', '/x', '/x'));

        $finder = $this->finder();
        self::assertSame([$this->trash], $finder->roots()['roots']);
        self::assertSame([$base . 'e1.mkv.trashed'], self::assertSucceeded($finder->unrecordedUnder($this->trash)));
    }

    public function testACopyOfASoftDeletedFileBecomesItsTrashRecord(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1_1.mkv.trashed';
        file_put_contents($copy, 'bytes');

        self::assertTrue(self::assertSucceeded($this->finder()->record($copy, $this->trash, 30, 'ee46c31f')));

        self::assertSame([['media_file_id' => 1, 'trashed_path' => $copy, 'deleted_at' => null]], $this->rows('SELECT media_file_id, trashed_path, deleted_at FROM media_file_trash_entries'));
    }

    public function testACopyOfNoKnownFileBecomesAFoundCopy(): void
    {
        $copy = $this->trash . '/MoveToTrash/Other/x.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'bytes');

        self::assertFalse(self::assertSucceeded($this->finder()->record($copy, $this->trash, 30, 'ee46c31f')));

        self::assertSame([['role' => TrashCopyRole::FOUND, 'trash_path' => $copy, 'job_id' => 30]], $this->rows('SELECT role, trash_path, job_id FROM task_trash_copies'));
        self::assertSame([], self::assertSucceeded($this->finder()->unrecordedUnder($this->trash)));
    }

    public function testDeleteRemovesOnlyACopyNoRecordNames(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        $kept = $this->trash . '/MoveToTrash/Show/Season 01/e2.mkv.trashed';
        file_put_contents($copy, 'bytes');
        file_put_contents($kept, 'bytes');
        $this->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (9, '{$kept}')");

        self::assertTrue(self::assertSucceeded($this->finder()->delete($copy, $this->trash)));
        self::assertFalse(self::assertSucceeded($this->finder()->delete($kept, $this->trash)));
        self::assertTrue($this->finder()->delete($this->library . '/Show/Season 01/e9.mkv.trashed', $this->trash)->isFailure());

        self::assertFileDoesNotExist($copy);
        self::assertFileExists($kept);
    }

    /** Library Access set to read only keeps a found copy where it is, as Empty Trash does. */
    public function testDeleteLeavesACopyUnderReadOnlyLibraryAccess(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        file_put_contents($copy, 'bytes');

        $deleted = $this->finder(FixedWritePolicy::globallyReadOnly())->delete($copy, $this->trash);

        self::assertTrue($deleted->isFailure());
        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $deleted->getMessage());
        self::assertFileExists($copy);
    }

    private function finder(?WritePolicy $policy = null): UnrecordedTrashFinder
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn('');
        $libraries = FixedLibraryRegistry::withPaths([new LibraryPath($this->library, 'series', 1, null, false)]);
        $locations = TrashLocationsFactory::forConfig($config, $libraries);

        return new UnrecordedTrashFinder(
            $this->main,
            $this->factory,
            $locations,
            $libraries,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, new MediaFileRepository($this->main, $this->logger, $this->factory)),
            new TrashCopyRepository($this->main, $this->factory, $locations, $this->logger),
            $policy ?? FixedWritePolicy::readAndWrite(),
            $this->logger,
        );
    }
}
