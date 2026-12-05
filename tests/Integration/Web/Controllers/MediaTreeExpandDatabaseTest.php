<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Web\Controllers\MediaTreeController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\TreeRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\TreeExpansionPlan;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Expand All answers the rows the tree shows when every folder under a folder is opened one
 * listing at a time, in parts of at most TreeExpansionPlan::PART_ROWS rows, and stops top down
 * at its room.
 */
final class MediaTreeExpandDatabaseTest extends ControllerDatabaseTest
{
    /** Files below the fixture's library, beside the fixture's own Example folder. */
    private const array FILES = [
        'Alpha Show/Season 01/a e1.mkv',
        'Alpha Show/Season 01/a e2.mkv',
        'Alpha Show/Season 02/a e3.mkv',
        'Alpha Show/extras.mkv',
        'beta show/Season 01/b e1.mkv',
        "Odd ' & % _ [name]/Sub/deeper/x.mkv",
        'Odd \' & % _ [name]/top.mkv',
        'Zed (2020)/Zed (2020).mkv',
        'loose.mkv',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->replaceService(UnreachableRootGuard::class, ProbeGuardFactory::probesEverything());
        $id = 10;
        foreach (self::FILES as $file) {
            $this->db->exec(sprintf(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, 1, '%s', '%s', 'mkv', 10, 1, '2026-10-0%d 00:00:00')",
                $id,
                \SQLite3::escapeString($this->libraryPath . '/' . $file),
                \SQLite3::escapeString(basename($file)),
                $id % 9 + 1,
            ));
            $id++;
        }
    }

    public function testOneRequestListsWhatOpeningEveryFolderListsInTurn(): void
    {
        $expanded = $this->expand($this->libraryPath);

        self::assertFalse($expanded['stopped']);
        self::assertSame(count($expanded['rows']), $expanded['rows_total']);
        self::assertSame($this->walk($this->libraryPath, 2), $this->shape($expanded['rows']));
        // Every folder arrives open, so the tree shows its rows at once.
        foreach ($expanded['rows'] as $row) {
            if ($row['kind'] === 'folder') {
                self::assertTrue($row['attrs']['expanded'] ?? null, Cast::toString($row['id']));
            }
        }
    }

    public function testAFolderBelowTheLibraryExpandsAtItsDepth(): void
    {
        $folder = $this->libraryPath . "/Odd ' & % _ [name]";

        self::assertSame($this->walk($folder, 3), $this->shape($this->expand($folder, ['depth' => '3'])['rows']));
    }

    public function testAFilterNarrowsTheExpansionAsItNarrowsEachListing(): void
    {
        $filters = self::createStub(MediaFilterRuleResolver::class);
        $filters->method('resolveFilterRulesWithErrorsFromContext')->willReturn([
            'rules' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['e1'], 'enabled' => true]], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => [],
        ]);
        $this->replaceService(MediaFilterRuleResolver::class, $filters);

        $expanded = $this->expand($this->libraryPath);

        self::assertSame($this->walk($this->libraryPath, 2), $this->shape($expanded['rows']));
        self::assertSame(
            ['Alpha Show', 'Season 01', '10', 'beta show', 'Season 01', '14'],
            array_values(array_map(static fn(array $row): string => basename(Cast::toString($row['id'])), $expanded['rows'])),
        );
    }

    public function testTheExpansionStopsTopDownAtItsRoom(): void
    {
        // The library lists 5 folders and a file, and everything below it is 21 rows. In a room
        // of 13 its 6 rows leave 7, Alpha Show's 6 fit and leave 1, and beta show's 2 do not
        // fit, so beta show opens as far as its 1 row and the expansion stops there.
        $expanded = $this->expand($this->libraryPath, ['room' => '13']);

        self::assertTrue($expanded['stopped']);
        self::assertSame(21, $expanded['rows_total']);
        $open = array_values(array_map(
            static fn(array $row): string => basename(Cast::toString($row['id'])),
            array_filter($expanded['rows'], static fn(array $row): bool => $row['kind'] === 'folder' && ($row['attrs']['expanded'] ?? false) === true),
        ));
        self::assertSame(['Alpha Show', 'Season 01', 'Season 02', 'beta show'], $open);
        self::assertCount(13, $expanded['rows']);
    }

    public function testTheRoomNeverPassesTheLimit(): void
    {
        $expanded = $this->expand($this->libraryPath, ['room' => '1000000']);

        self::assertSame(SettingsRegistry::treeExpandAllRows(SettingsRegistry::defaultInt('ui.tree_expand_all_rows')), $expanded['limit']);
        self::assertSame(TreeExpansionPlan::PART_ROWS, $expanded['limit']);
        self::assertFalse($expanded['stopped']);
        self::assertSame(1, $expanded['parts']);
    }

    public function testAHigherLimitAnswersInPartsThatTogetherHoldEveryRowInTheTreesOrder(): void
    {
        $this->insertMany('Big A/Disc 1', 3000, 100);
        $this->insertMany('Big A', 1500, 4000);
        $this->insertMany('Big B', 2500, 6000);
        $this->service(Config::class)->setDatabaseSettings(['ui.tree_expand_all_rows' => '10000']);

        $first = $this->expand($this->libraryPath);
        self::assertSame(10000, $first['limit']);
        self::assertSame(2, $first['parts']);
        self::assertFalse($first['stopped']);
        $second = $this->expand($this->libraryPath, ['part' => '1']);
        self::assertSame(1, $second['part']);
        $rows = [...$first['rows'], ...$second['rows']];

        // No part holds more rows than one part may, and together they are the whole tree once.
        self::assertLessThanOrEqual(TreeExpansionPlan::PART_ROWS, count($first['rows']));
        self::assertLessThanOrEqual(TreeExpansionPlan::PART_ROWS, count($second['rows']));
        self::assertSame($first['rows_total'], count($rows));
        self::assertSame(count($rows), count(array_unique(array_map(static fn(array $row): string => Cast::toString($row['id']), $rows))));
        // Each file comes after its folder's row, and a folder's files after the folders in it.
        $seen = [];
        foreach ($rows as $row) {
            $parent = Cast::toString($row['attrs']['parent_path'] ?? '');
            self::assertTrue($parent === $this->libraryPath || isset($seen[$parent]), 'The row of ' . Cast::toString($row['id']) . ' came before its folder.');
            if ($row['kind'] === 'folder') {
                $seen[Cast::toString($row['id'])] = true;
            }
        }
        // A part past the last one answers no rows.
        self::assertSame([], $this->expand($this->libraryPath, ['part' => '2'])['rows']);
    }

    public function testTheDefaultLimitStopsWhereAHigherOneGoesOn(): void
    {
        $this->insertMany('Big A', 3000, 100);
        $this->insertMany('Big B', 3000, 4000);

        $expanded = $this->expand($this->libraryPath);

        self::assertTrue($expanded['stopped']);
        self::assertFalse($expanded['stopped_at_large_folder']);
        self::assertSame(1, $expanded['parts']);
        self::assertLessThanOrEqual(TreeExpansionPlan::PART_ROWS, count($expanded['rows']));
    }

    public function testAFolderWithMoreFilesOfItsOwnThanAPartStaysClosedWhateverTheLimit(): void
    {
        $this->insertMany('Huge', TreeExpansionPlan::PART_ROWS + 1, 100);
        $this->service(Config::class)->setDatabaseSettings(['ui.tree_expand_all_rows' => '50000']);

        $expanded = $this->expand($this->libraryPath);

        self::assertTrue($expanded['stopped']);
        self::assertTrue($expanded['stopped_at_large_folder']);
        $huge = array_values(array_filter($expanded['rows'], fn(array $row): bool => $row['id'] === $this->libraryPath . '/Huge'));
        self::assertCount(1, $huge);
        self::assertNotTrue($huge[0]['attrs']['expanded'] ?? false);
    }

    public function testAPathOutsideEveryLibraryIsRefusedBeforeAnyRead(): void
    {
        $repository = $this->createMock(TreeRepository::class);
        $repository->expects(self::never())->method('fetchFolderStructure');
        $this->replaceService(TreeRepository::class, $repository);

        $this->assertJsonResponse(
            $this->service(MediaTreeController::class)->treeExpand($this->request($this->root . '/elsewhere')),
            403,
            ['ok' => false, 'error' => 'The folder is outside every library.'],
        );
    }

    public function testAFailedStructureReadAnswersAnError(): void
    {
        $repository = self::createStub(TreeRepository::class);
        $repository->method('fetchFolderStructure')->willReturn(Result::databaseFailure('Read failed'));
        $this->replaceService(TreeRepository::class, $repository);

        $this->assertJsonResponse(
            $this->service(MediaTreeController::class)->treeExpand($this->request($this->libraryPath)),
            500,
            ['ok' => false, 'error' => 'Failed to load folder contents.'],
        );
    }

    /**
     * What the tree shows after opening a folder and every folder below it one listing at a
     * time, each with the depth of its rows, as the tree view does.
     *
     * @return list<array{string, string, int, string}>
     */
    private function walk(string $path, int $depth): array
    {
        $shown = [];
        foreach ($this->listing($path, $depth) as $row) {
            $shown[] = $this->shapeOf($row);
            if ($row['kind'] === 'folder') {
                array_push($shown, ...$this->walk(Cast::toString($row['id']), $depth + 1));
            }
        }

        return $shown;
    }

    /**
     * @param list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}> $rows
     * @return list<array{string, string, int, string}>
     */
    private function shape(array $rows): array
    {
        return array_map(fn(array $row): array => $this->shapeOf($row), $rows);
    }

    /**
     * A row as the comparison reads it: its id, kind, depth and folder, and its cells.
     *
     * @param array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>} $row
     * @return array{string, string, int, string}
     */
    private function shapeOf(array $row): array
    {
        return [
            Cast::toString($row['id']) . ' ' . $row['kind'],
            Cast::toString($row['attrs']['parent_path'] ?? ''),
            Cast::toInt($row['attrs']['depth'] ?? 0),
            implode('|', $row['cells']),
        ];
    }

    /**
     * @return list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>
     */
    private function listing(string $path, int $depth): array
    {
        $response = $this->service(MediaTreeController::class)->treeRows($this->request($path, ['depth' => (string) $depth, 'sort' => 'filename', 'dir' => 'asc']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->decode($response)['data']['rows'];
    }

    /**
     * @param array<string, string> $query
     * @return array{rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>, stopped: bool, stopped_at_large_folder: bool, rows_total: int, limit: int, part: int, parts: int}
     */
    private function expand(string $path, array $query = []): array
    {
        $response = $this->service(MediaTreeController::class)->treeExpand($this->request($path, $query + ['depth' => '2', 'sort' => 'filename', 'dir' => 'asc']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->decode($response)['data'];
    }

    /** @return array{data: array{rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>, stopped: bool, stopped_at_large_folder: bool, rows_total: int, limit: int, part: int, parts: int}} */
    private function decode(Response $response): array
    {
        /** @var array{data: array{rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>, stopped: bool, stopped_at_large_folder: bool, rows_total: int, limit: int, part: int, parts: int}} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /** Adds `$count` files to a folder of the library, with ids from `$firstId`, in one statement. */
    private function insertMany(string $folder, int $count, int $firstId): void
    {
        $this->db->exec(sprintf(
            "WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i + 1 < %d)
             INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT %d + i, 1, '%s/' || printf('f%%05d.mkv', i), printf('f%%05d.mkv', i), 'mkv', 10, 1, '2026-10-01 00:00:00' FROM n",
            $count,
            $firstId,
            \SQLite3::escapeString($this->libraryPath . '/' . $folder),
        ));
    }

    /** @param array<string, string> $extra */
    private function request(string $path, array $extra = []): Request
    {
        return new Request('GET', '/', $extra + ['path' => $path, 'library_id' => '1', 'column_preset_id' => 'fixture']);
    }
}
