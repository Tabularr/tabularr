<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Mirrors: src/Web/Query/FolderStructureKeeper.php
 *
 * A filtered Folder view by name keeps its folders, so each later block reads them from the kept
 * table rather than running the structure query again. Every block of every page size is the
 * block a paginator that keeps nothing gives, before and after a write, and a write to a file
 * the structure reads fills it again, while a view with no filter is never kept.
 */
final class FolderStructureKeeperTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private MainDatabase $database;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn(':memory:');
        $this->database = $database;
        $this->logger = new SpyLogger();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $this->logger)))->create();

        // Twelve folders of one to four files, two of them spelled with other capital letters,
        // and a subtitle in each, which the filter leaves out.
        $file = 1;
        foreach (range(1, 12) as $title) {
            $folder = '/lib/' . ($title === 5 ? 'show 04' : sprintf('Show %02d', $title));
            $this->seedTitle($title, 'Show ' . $title, $folder);
            foreach (range(1, 1 + $title % 4) as $episode) {
                $this->seedFile($file++, $title, sprintf('%s/E%02d.mkv', $folder, $episode));
            }
            $this->seedFile($file++, $title, $folder . '/E01.srt');
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryBlockIsTheBlockAPaginatorThatKeepsNothingGives(): void
    {
        $keeping = $this->paginator(true);
        $fresh = $this->paginator(false);
        foreach ([1, 2, 3, 5, 7, 40] as $perPage) {
            for ($page = 1; $page <= (int) ceil(40 / $perPage) + 1; $page++) {
                self::assertSame($this->block($fresh, $page, $perPage), $this->block($keeping, $page, $perPage), "Page {$page} of {$perPage} rows.");
            }
        }
        self::assertGreaterThan(10, $this->logged('Folder structure kept'));
        // Twelve folders, two of which differ only in capital letters, are eleven groups.
        self::assertSame(11, $this->readNow(), 'A folder was read more than once.');
        self::assertSame($this->outline($fresh), $this->outline($keeping), 'The outline differs.');
    }

    /** Natural sorting orders the folders by another rule, so its structure is kept whole. */
    public function testNaturalSortingKeepsTheWholeStructureAndGivesTheSameBlocks(): void
    {
        $keeping = $this->paginator(true);
        $fresh = $this->paginator(false);
        foreach ([1, 3, 6] as $perPage) {
            for ($page = 1; $page <= (int) ceil(40 / $perPage) + 1; $page++) {
                self::assertSame($this->block($fresh, $page, $perPage, true), $this->block($keeping, $page, $perPage, true), "Page {$page} of {$perPage} rows, sorted naturally.");
            }
        }
        self::assertSame(11, $this->readNow(), 'The natural order was read more than once.');
    }

    public function testAWriteToAFileTheStructureReadsFillsItAgain(): void
    {
        $keeping = $this->paginator(true);
        $fresh = $this->paginator(false);
        $this->block($keeping, 1, 4);
        $this->block($keeping, 2, 4);
        $read = $this->readNow();
        self::assertGreaterThan(0, $read);
        self::assertLessThan(11, $read, 'Two blocks of four rows read every folder.');

        // A rename moves a file to the last folder, a new file opens a folder, and a deleted
        // file empties one.
        self::assertTrue($this->db->exec("UPDATE media_files SET file_path = '/lib/Show 12/E09.mkv', filename = 'E09.mkv' WHERE id = 1"));
        foreach ([1, 2, 3, 4, 5] as $page) {
            self::assertSame($this->block($fresh, $page, 4), $this->block($keeping, $page, 4), "Page {$page} after the rename.");
        }
        $this->seedTitle(13, 'Show 13', '/lib/Show 00');
        $this->seedFile(500, 13, '/lib/Show 00/E01.mkv');
        self::assertSame($this->block($fresh, 1, 4), $this->block($keeping, 1, 4), 'The first page after a new file.');
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-12-01 00:00:00' WHERE file_path LIKE '/lib/Show 02/%'"));
        foreach ([1, 2, 3] as $page) {
            self::assertSame($this->block($fresh, $page, 4), $this->block($keeping, $page, 4), "Page {$page} after a delete.");
        }
    }

    public function testAViewWithNoFilterIsNeverKept(): void
    {
        $keeping = $this->paginator(true);
        $state = $this->state(1, 4);
        $state->filterRules = [];
        self::assertTrue($keeping->fetch($state, [])->isSuccess());
        self::assertSame(0, $this->logged('Folder structure'));
    }

    private function paginator(bool $keeps): FolderInterleavedPaginator
    {
        $factory = new SqliteRunnerFactory();
        $handler = new ResultHandler($this->logger);
        $probe = new ConnectionChangeProbe($this->database, $factory, $this->logger, $handler);

        return new FolderInterleavedPaginator(
            new SystemMonotonicClock(),
            $this->database,
            $this->logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $factory,
            new MissingCountCache(),
            $handler,
            RowHydratorFactory::withoutDiskCheck(),
            new TransientCountMemo($probe),
            self::createStub(FolderSetMaterializer::class),
            $keeps ? new FolderStructureKeeper(new SystemMonotonicClock(), $this->database, $factory, $this->logger, $handler, $probe, \Tests\Support\Web\SharedQuerySetsFixture::store($this->database, $this->logger)) : self::createStub(FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
    }

    private function state(int $page, int $perPage, bool $natural = false): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'id';
        $state->dir = 'asc';
        $state->page = $page;
        $state->perPage = $perPage;
        $state->view = 'folder';
        $state->mode = 'virtual';
        $state->path = '';
        $state->naturalSort = $natural;
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'and', 'enabled' => true]];

        return $state;
    }

    /** @return array{ids: list<int>, plan: mixed, rows: int, files: int} */
    private function block(FolderInterleavedPaginator $paginator, int $page, int $perPage, bool $natural = false): array
    {
        $result = $paginator->fetch($this->state($page, $perPage, $natural), []);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();

        return ['ids' => array_map(static fn($row): int => $row->id, $value['rows']), 'plan' => $value['folder_plan'], 'rows' => $value['total_rows'], 'files' => $value['total_files']];
    }

    /** @return list<array{label: string, count: int}> */
    private function outline(FolderInterleavedPaginator $paginator): array
    {
        $result = $paginator->outline($this->state(1, 4), []);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** How many folders the kept structures read, by what their log lines say. */
    private function readNow(): int
    {
        $read = 0;
        foreach ($this->logger->entries as $entry) {
            if (is_string($entry['message']) && preg_match('/^Folder structure kept \([\d,]+ folders, ([\d,]+) read now/', $entry['message'], $found) === 1) {
                $read += (int) str_replace(',', '', $found[1]);
            }
        }

        return $read;
    }

    private function logged(string $start): int
    {
        return count(array_filter($this->logger->entries, static fn(array $entry): bool => is_string($entry['message']) && str_starts_with($entry['message'], $start)));
    }
}
