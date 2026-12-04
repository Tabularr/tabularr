<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Cache\VersionedCache;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Library\Libraries\LibraryRepository;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\DefaultFolderViewCount;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Services\WorkFolderScope;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The run that added files counts the default Folder view again as it ends, so the first page of
 * that view after a scan reads the kept count rather than counting it, see
 * {@see DefaultFolderViewCount}. Each case changes the kept count by hand after the run, so a page
 * that shows the changed number read it rather than counting.
 */
final class DefaultFolderViewCountTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        // A work folder, which the page hides, so the run has to hide it too to find the page's count.
        $this->exec("INSERT INTO libraries (id, name, kind) VALUES (1, 'Shows', 'library'), (2, 'Work', 'work_folder')");
        $this->seedTitle(1, 'Alpha', '/media/Alpha');
        $this->seedFile(100, 1, '/media/Alpha/Season 01/a1.mkv');
        $this->seedFile(101, 1, '/media/Alpha/Season 01/a2.mkv');
    }

    public function testThePageAfterARunThatAddedAFileReadsTheCountTheRunKept(): void
    {
        self::assertSame(2, $this->pageFiles(), 'The page counts the view the first time.');
        $this->seedFile(102, 1, '/media/Alpha/Season 02/a3.mkv');

        $this->runEnd()->countAfterRun();
        $this->exec('UPDATE cache_folder_counts SET total_files = 77');

        self::assertSame(77, $this->pageFiles(), 'The page counted the view again after the run ended.');
    }

    public function testARunCountsNothingWhenNoPageCountedTheView(): void
    {
        $this->seedFile(102, 1, '/media/Alpha/Season 02/a3.mkv');

        $this->runEnd()->countAfterRun();

        self::assertSame([], $this->rows('SELECT cache_key FROM cache_folder_counts'));
    }

    public function testARunThatAddedNoFileKeepsTheCountThePageStored(): void
    {
        self::assertSame(2, $this->pageFiles());
        $this->exec('UPDATE cache_folder_counts SET total_files = 55');

        $this->runEnd()->countAfterRun();

        self::assertSame(55, $this->pageFiles(), 'The run counted a view whose count was current.');
    }

    /** The files the Media page's default Folder view shows, built as its request builds it. */
    private function pageFiles(): int
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/', [
            'view' => 'folder', 'filter_preset_id' => '__none__', 'library_ids' => '', 'sort' => 'filename', 'dir' => 'asc',
        ]));
        WorkFolderScope::apply($state, [2]);
        $page = $this->paginator()->fetch($state, []);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return $page->getValue()['total_files'];
    }

    private function runEnd(): DefaultFolderViewCount
    {
        $handler = new ResultHandler($this->logger);

        return new DefaultFolderViewCount(
            $this->paginator(),
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            new LibraryRepository(new SystemMonotonicClock(), $this->main, $this->factory, $this->logger, self::createStub(VersionedCache::class), $handler),
            $this->logger,
            $handler,
        );
    }

    /** A paginator with a memo of its own, as each process has one over the shared database. */
    private function paginator(): FolderInterleavedPaginator
    {
        return new FolderInterleavedPaginator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $this->factory,
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            new ResultHandler($this->logger),
            RowHydratorFactory::withoutDiskCheck(),
            new TransientCountMemo(new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(FolderStructureKeeper::class),
            new FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
    }
}
