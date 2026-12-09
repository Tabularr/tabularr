<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/** The JSON style match set of {@see MediaRowEnrichmentRepository}, read from the whole document. */
final class MediaRowEnrichmentRepositoryJsonStyleTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private MediaRowEnrichmentRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->repository = new MediaRowEnrichmentRepository($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnUnknownColumnGroupIsRefusedRatherThanNamedInSql(): void
    {
        $result = $this->repository->fetchJsonBlobStyleMatches(
            'not_a_group',
            new SqlFragment('1 = 1'),
            [100],
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not_a_group', $result->getMessage());
    }

    public function testNoIdsMeansNoMatchesAndNoQuery(): void
    {
        $result = $this->repository->fetchJsonBlobStyleMatches('general', new SqlFragment('1 = 1'), []);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /**
     * The rendered cell cannot answer this: a General-grain `extra`/`misc` value is
     * projected as a capped preview, so a style evaluated against the cell decorates far
     * fewer files than the identically-worded filter finds. The match therefore stays in
     * SQL, over the whole document, and only a set of ids comes back.
     */
    public function testTheMatchReadsTheWholeDocumentAndComesBackAsASetOfIds(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E03.mkv');
        // The needle sits well past any display cap, which is the whole point.
        $this->seedGeneral(100, misc: str_repeat('x', 4000) . '"IsTruncated":true');
        $this->seedGeneral(101, misc: 'short and clean');
        $this->seedGeneral(102, misc: str_repeat('y', 4000) . '"IsTruncated":true');

        $matches = $this->successArray($this->repository->fetchJsonBlobStyleMatches(
            'general',
            new SqlFragment('misc_json LIKE :v1', [':v1' => ['%IsTruncated%', SQLITE3_TEXT]]),
            [100, 101, 102],
        ));

        self::assertSame([100 => true, 102 => true], $matches);
    }

    /**
     * A style's condition names its column with the table's own name, as the style query
     * builders write it, so the query must not rename the table under it.
     */
    public function testAConditionThatNamesItsTableStillReadsTheTable(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedGeneral(100, misc: 'needle');
        $this->seedGeneral(101, misc: 'clean');

        $matches = $this->successArray($this->repository->fetchJsonBlobStyleMatches(
            'general',
            new SqlFragment('"mediainfo_general_tracks"."misc_json" LIKE :v1', [':v1' => ['%needle%', SQLITE3_TEXT]]),
            [100, 101],
        ));

        self::assertSame([100 => true], $matches);
    }

    public function testTheIdListIsScopedSoAMatchOutsideThePageIsNotReturned(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedGeneral(100, misc: 'needle');
        $this->seedGeneral(101, misc: 'needle');

        $matches = $this->successArray($this->repository->fetchJsonBlobStyleMatches(
            'general',
            new SqlFragment('misc_json LIKE :v1', [':v1' => ['%needle%', SQLITE3_TEXT]]),
            [100],
        ));

        self::assertSame([100 => true], $matches);
    }
}
