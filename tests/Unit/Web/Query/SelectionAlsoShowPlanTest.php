<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The selection a dialog asks about under Also Show seeks the selected files and the folders and
 * titles that hold them, and never reads the whole library.
 *
 * The Delete dialog asked which selected files the filters show with the membership compiled
 * inline, which read every file the filter matches in the library: 1.8 to 2 seconds for one
 * selected file on a library of more than 500,000 files, three times for each open. The library here holds
 * Alpha, whose episode E1 matches in its own folder and whose E2 lies in another folder, Beta,
 * which holds no match, and an untitled clip beside an untitled match.
 */
final class SelectionAlsoShowPlanTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        (new CurrentSchema($database, new SchemaDdlOperations($database, new SpyLogger())))->create();
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);

        $this->seedTitle(1, 'Alpha', '/lib/Alpha');
        $this->seedFile(1, 1, '/lib/Alpha/Season 01/Alpha E1.mkv');
        $this->seedFile(2, 1, '/lib/Alpha/Season 02/Alpha E2.mkv');
        $this->seedTitle(2, 'Beta', '/lib/Beta');
        $this->seedFile(3, 2, '/lib/Beta/Beta E5.mkv');
        $this->seedFile(4, 2, '/lib/Beta/Beta E6.mkv');
        $this->insert('media_files', ['id' => 5, 'file_path' => '/lib/Loose/clip E1.mkv', 'filename' => 'clip E1.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00']);
        $this->insert('media_files', ['id' => 6, 'file_path' => '/lib/Loose/clip E9.mkv', 'filename' => 'clip E9.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00']);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{AdditionalFiles, list<int>, list<string>}> */
    public static function selections(): iterable
    {
        foreach ([AdditionalFiles::WholeFolder, AdditionalFiles::WholeTitle] as $mode) {
            yield $mode->name . ', one file' => [$mode, [2], []];
            yield $mode->name . ', one folder' => [$mode, [], ['/lib/Beta']];
            yield $mode->name . ', files and a folder' => [$mode, [2, 6], ['/lib/Beta']];
        }
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folders
     */
    #[DataProvider('selections')]
    public function testTheSelectionSeeksItsFilesAndNeverScansTheLibrary(AdditionalFiles $mode, array $fileIds, array $folders): void
    {
        $plan = $this->plan((new MediaTableQueryBuilder())->buildSelectionIdsQuery($this->state($mode), $fileIds, $folders));

        self::assertDoesNotMatchRegularExpression('/\bSCAN (mf|media_files|sel|scope_f)\b/', $plan, 'The selection reads the whole library: ' . $plan);
    }

    public function testWholeFolderShowsTheFilesOfAFolderThatHoldsAMatch(): void
    {
        self::assertSame([1], $this->ids(AdditionalFiles::WholeFolder, [1, 2, 3]));
        self::assertSame([5, 6], $this->ids(AdditionalFiles::WholeFolder, [5, 6]));
    }

    public function testWholeTitleShowsEveryFileOfATitleThatHoldsAMatchAndTheFolderOfAnUntitledMatch(): void
    {
        self::assertSame([1, 2], $this->ids(AdditionalFiles::WholeTitle, [1, 2, 3, 4]));
        self::assertSame([2], $this->ids(AdditionalFiles::WholeTitle, [2]));
        self::assertSame([6], $this->ids(AdditionalFiles::WholeTitle, [6]));
        self::assertSame([1, 2], $this->ids(AdditionalFiles::WholeTitle, [], ['/lib/Alpha/Season 02', '/lib/Alpha/Season 01']));
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return list<int>
     */
    private function ids(AdditionalFiles $mode, array $fileIds, array $folders = []): array
    {
        $query = (new MediaTableQueryBuilder())->buildSelectionIdsQuery($this->state($mode), $fileIds, $folders);
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? 0), $this->rows($query));
        sort($ids);

        return $ids;
    }

    /** The table filtered to the files named E1, as a dialog asks about it, with Also Show on. */
    private function state(AdditionalFiles $mode): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['E1'], 'enabled' => true]];
        $state->additionalFiles = $mode;

        return AdditionalFilesMaterializer::inlineState($state);
    }

    private function plan(BuiltQuery $query): string
    {
        $rows = $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings));

        return implode(' | ', array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $rows));
    }

    /** @return list<array<string, mixed>> */
    private function rows(BuiltQuery $query): array
    {
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
