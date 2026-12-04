<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Folder View counts follow writes that no code path announces. Each case warms the count of
 * a folder, changes its files the way a task or an outside edit does, and loads it again with
 * no invalidation call in between.
 */
final class FolderCountFreshnessTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;
    use CreatesTemporaryDirectories;

    private string $root;
    private FolderInterleavedPaginator $paginator;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('folder-count-freshness'));
        $this->seedTitle(1, 'Alpha', $this->root . '/Alpha');
        $this->seedTitle(2, 'Beta', $this->root . '/Beta');
        $this->seedFile(100, 1, $this->root . '/Alpha/Season 01/a1.mkv');
        $this->seedFile(101, 1, $this->root . '/Alpha/Season 01/a2.mkv');
        $this->seedFile(200, 2, $this->root . '/Beta/Season 01/b1.mkv');
        $this->paginator = $this->worker();
    }

    /** A paginator with a memo of its own, as each FrankenPHP worker has one over the shared database. */
    private function worker(?FolderCountLock $lock = null): FolderInterleavedPaginator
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
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            $lock ?? new FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
    }

    /**
     * Two requests for one view that no one counted yet, each on its own worker, count it once.
     * The lock here lets the other worker count and store the view while this one waits, then
     * changes the stored count by hand, so a load that shows it read the stored count.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('viewsCountedOnce')]
    public function testARequestThatWaitedReadsTheCountTheOtherWorkerStored(array $rules): void
    {
        $other = $this->worker();
        $waiting = new class (fn() => $this->otherWorkerCounts($other, $rules)) extends FolderCountLock {
            /** @param \Closure(): void $otherWorker */
            public function __construct(private readonly \Closure $otherWorker)
            {
                parent::__construct(sys_get_temp_dir());
            }

            public function run(string $countKey, \Closure $work): mixed
            {
                ($this->otherWorker)();

                return $work();
            }
        };

        self::assertSame(77, $this->filesUnder('/Alpha', $rules, $this->worker($waiting)), 'The waiting request counted the view again.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function viewsCountedOnce(): iterable
    {
        yield 'no filter' => [[]];
        yield 'a filter' => [[['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true]]];
    }

    /** @param list<array<string, mixed>> $rules */
    private function otherWorkerCounts(FolderInterleavedPaginator $other, array $rules): void
    {
        self::assertSame(2, $this->filesUnder('/Alpha', $rules, $other));
        $this->exec('UPDATE cache_folder_counts SET total_files = 77');
    }

    /**
     * A filtered count one worker read is found by the other, which takes the next page while
     * the first answers the folder values beside it, until a table the count reads changes. The
     * stored count is changed by hand here, so a load that shows it read it rather than counting.
     */
    public function testAFilteredCountOneWorkerReadIsFoundByTheOther(): void
    {
        $mkv = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true]];
        self::assertSame(2, $this->filesUnder('/Alpha', $mkv));
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        self::assertSame(99, $this->filesUnder('/Alpha', $mkv, $this->worker()), 'The other worker counted the view again.');

        $this->exec("UPDATE media_files SET deleted_at = '2026-10-21 00:00:00' WHERE id = 101");
        self::assertSame(1, $this->filesUnder('/Alpha', $mkv, $this->worker()), 'A count kept across a change to a file it counts.');
    }

    /**
     * A task that moves a file into another show's folder clears nothing for the destination.
     * The move's insert raises the stamp, so the destination recounts.
     */
    public function testAMoveIntoAnotherFolderRecountsTheDestinationAndTheSource(): void
    {
        self::assertSame(1, $this->filesUnder('/Beta'));
        self::assertSame(2, $this->filesUnder('/Alpha'));
        $destination = $this->root . '/Beta/Season 01/a1.mkv';
        self::assertTrue(mkdir(dirname($destination), 0777, true));
        self::assertTrue(touch($destination));
        $repository = new MediaFileRepository($this->main, $this->logger, $this->factory);
        $lifecycle = new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $repository);

        $moved = $lifecycle->recordFileMoved(100, $destination, '2026-10-21 00:00:00', static fn(): ?string => null);

        self::assertTrue($moved['ok'] ?? false, var_export($moved, true));
        self::assertSame(2, $this->filesUnder('/Beta'));
        self::assertSame(1, $this->filesUnder('/Alpha'));
    }

    /** A run killed after it committed never reaches a closing step, and the count still follows. */
    public function testAWriteWithNoClosingStepRecounts(): void
    {
        self::assertSame(2, $this->filesUnder('/Alpha'));

        $this->exec("UPDATE media_files SET deleted_at = '2026-10-21 00:00:00' WHERE id = 101");

        self::assertSame(1, $this->filesUnder('/Alpha'));
    }

    /** A folder whose files did not change keeps serving its stored count. */
    public function testAnUntouchedFolderIsServedFromTheCache(): void
    {
        self::assertSame(2, $this->filesUnder('/Alpha'));
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        self::assertSame(99, $this->filesUnder('/Alpha'));
    }

    /** @param list<array<string, mixed>> $rules */
    private function filesUnder(string $relative, array $rules = [], ?FolderInterleavedPaginator $paginator = null): int
    {
        $state = MediaQueryState::forFilterRules($rules);
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'folder';
        $state->path = $this->root . $relative;
        $state->mode = 'virtual';

        $page = ($paginator ?? $this->paginator)->fetch($state, []);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return $page->getValue()['total_files'];
    }
}
