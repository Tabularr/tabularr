<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\MediaTable\Fields\TitleDetailFields;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FlatSortPlanBuilder;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every media table query joins `media_title_details` exactly when a column, sort, filter
 * or comparison it carries reads a field that table holds, and the statement runs.
 *
 * A missing join fails with `no such column: mtd.…`. A surplus one is silent, and SQLite
 * keeps it in an aggregate statement such as the count, where it costs a primary-key seek
 * per file.
 */
final class MediaTableTitleDetailsJoinTest extends TestCase
{
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;
    private FolderGroupQueryBuilder $folderBuilder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();
        $this->folderBuilder = new FolderGroupQueryBuilder();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @param list<string> $columns
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('queryProvider')]
    public function testTheQueryJoinsTheSideTableExactlyWhenItReadsIt(string $shape, array $columns, array $rules, string $sort, bool $reads): void
    {
        $state = $this->state($rules, $sort);
        $query = match ($shape) {
            'data'      => $this->builder->buildDataQuery($state, $columns),
            'count'     => $this->builder->buildCountQuery($state, $columns),
            'ids'       => $this->builder->buildAllIdsQuery($state),
            'template'  => $this->builder->buildTemplateFieldValuesQuery([1], $columns),
            'subfolder' => $this->folderBuilder->buildSubfolderStructureQuery('/lib', null, $rules),
            default     => self::fail('Unknown shape ' . $shape),
        };

        self::assertSame($reads, str_contains($query->sql, ltrim(TitleDetailFields::joinSql('mt'))), $shape . ":\n" . $query->sql);
        $this->assertExecutes($query, $shape);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: list<array<string, mixed>>, 3: string, 4: bool}> */
    public static function queryProvider(): array
    {
        $status = ['source' => 'title', 'field' => 'status', 'operator' => 'contains', 'values' => ['end']];
        $genres = ['source' => 'title', 'field' => 'genres', 'operator' => 'eq', 'values' => ['Drama']];
        $title = ['source' => 'title', 'field' => 'title', 'operator' => 'contains', 'values' => ['a']];
        $compare = [
            'source' => 'title', 'field' => 'rating_imdb', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'mediamanager_title', 'field' => 'rating_imdb'],
        ];
        $compareIdentity = [
            'source' => 'title', 'field' => 'release_year', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'mediamanager_title', 'field' => 'year'],
        ];

        return [
            'data, identity columns'      => ['data', ['title.title', 'title.release_year'], [], 'filename', false],
            'data, a detail column'       => ['data', ['title.title', 'title.studio'], [], 'filename', true],
            'data, the genre count'       => ['data', ['calc_title.genre_count'], [], 'filename', true],
            'data, a detail sort'         => ['data', ['file.filename'], [], 'title.rating_imdb', true],
            'count, an identity filter'   => ['count', [], [$title], 'filename', false],
            'count, a detail filter'      => ['count', [], [$status], 'filename', true],
            'count, a detail column only' => ['count', ['title.studio'], [], 'filename', false],
            'ids, a JSON detail filter'   => ['ids', [], [$genres], 'filename', true],
            'ids, a detail comparison'    => ['ids', [], [$compare], 'filename', true],
            'ids, an identity comparison' => ['ids', [], [$compareIdentity], 'filename', false],
            'template, a detail column'   => ['template', ['title.certification'], [], 'filename', true],
            'template, identity columns'  => ['template', ['title.title'], [], 'filename', false],
            'subfolder, a detail filter'  => ['subfolder', [], [$status], 'filename', true],
            'subfolder, no title filter'  => ['subfolder', [], [], 'filename', false],
        ];
    }

    public function testTheFlatSortPlanJoinsTheSideTableForADetailSortOnly(): void
    {
        $detail = FlatSortPlanBuilder::buildFlatSortPlan($this->state([], 'title.rating_imdb'));
        $identity = FlatSortPlanBuilder::buildFlatSortPlan($this->state([], 'title.release_year'));

        self::assertNotNull($detail);
        self::assertNotNull($identity);
        self::assertStringContainsString(TitleDetailFields::joinSql('mt'), $detail->sourceSql);
        self::assertStringNotContainsString('media_title_details', $identity->sourceSql);
        foreach ([$detail->sourceSql, $identity->sourceSql] as $sql) {
            $result = $this->runner->fetchAll($sql, [], 'flat sort plan', 'MediaTableTitleDetailsJoinTest');
            self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $sql);
        }
    }

    /** @param list<array<string, mixed>> $rules */
    private function state(array $rules, string $sort): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort;
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $rules;

        return $state;
    }

    private function assertExecutes(BuiltQuery $query, string $what): void
    {
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'title details join', 'MediaTableTitleDetailsJoinTest');
        self::assertTrue($result->isSuccess(), $what . ': ' . $result->getMessage() . "\n" . $query->sql);
    }
}
