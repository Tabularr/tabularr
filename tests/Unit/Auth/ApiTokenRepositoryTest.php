<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ApiTokenRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Unit tests for ApiTokenRepository against an in-memory SQLite database.
 */
#[AllowMockObjectsWithoutExpectations]
final class ApiTokenRepositoryTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    use AssertsResults;

    private SqliteConnection $db;
    private ApiTokenRepository $repo;
    /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE api_tokens (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                label        TEXT    NOT NULL,
                token        TEXT    NOT NULL UNIQUE,
                scopes       TEXT    NOT NULL DEFAULT \'\',
                path_mappings_json TEXT   NOT NULL DEFAULT \'\',
                revoked_at   TEXT,
                expires_at   TEXT,
                last_used_at TEXT,
                created_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );

        $this->logger = $this->createMock(LoggerInterface::class);
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $this->repo = new ApiTokenRepository($mainDatabase, $this->logger, new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUnencodablePathMappingsReturnFailureWithoutWriting(): void
    {
        $result = $this->repo->create('Rejected', 'fixture-token', ['tasks:run'], [['remote' => "/remote/\xFF", 'local' => '/local']]);
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::InvalidJsonFailure, $result->getSubtype());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM api_tokens'));
    }

    public function testCreateAndFindByToken(): void
    {
        $createResult = $this->repo->create('Sonarr', 'tbr_fulltoken_abc', ['tasks:run', 'tasks:read']);
        $this->assertTrue($createResult->isSuccess());
        $this->assertSame(1, $createResult->getValue());

        $findResult = $this->repo->findByToken('tbr_fulltoken_abc');
        $this->assertTrue($findResult->isSuccess());
        $token = $findResult->getValue();
        $this->assertNotNull($token);
        $this->assertSame('Sonarr', $token->label);
        $this->assertSame('tbr_fulltoken_abc', $token->token);
        // Derived from the token, not read back from a stored column.
        $this->assertSame('tbr_fulltoke', $token->displayPrefix());
        $this->assertSame(['tasks:run', 'tasks:read'], $token->scopes);
        $this->assertFalse($token->isRevoked());
    }

    /**
     * A stored path_mappings_json value that cannot be decoded degrades to "no rules" so the
     * caller stays online - but silently, that is indistinguishable from translating
     * correctly right up until the task runs against a path the server cannot see. The
     * warning is the only place the mismatch surfaces.
     */
    public function testAnUndecodablePathMappingsColumnIsReported(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('path_mappings_json'));

        $this->assertTrue($this->repo->create('Bazarr', 'tbr_full_bad', ['tasks:run'])->isSuccess());
        $this->db->exec("UPDATE api_tokens SET path_mappings_json = 'not json at all' WHERE id = 1");

        $token = $this->repo->findByToken('tbr_full_bad')->getValue();
        $this->assertNotNull($token);
        $this->assertSame([], $token->pathMappings);
    }

    /** One line per token per process - findByToken() runs on every API request. */
    public function testTheUndecodableWarningIsNotRepeatedPerLookup(): void
    {
        $this->logger->expects($this->once())->method('warning');

        $this->assertTrue($this->repo->create('Bazarr', 'tbr_full_bad', ['tasks:run'])->isSuccess());
        $this->db->exec("UPDATE api_tokens SET path_mappings_json = '{\"not\":\"a list\"}' WHERE id = 1");

        $this->assertTrue($this->repo->findByToken('tbr_full_bad')->isSuccess());
        $this->assertTrue($this->repo->findByToken('tbr_full_bad')->isSuccess());
        $this->assertTrue($this->repo->listAll()->isSuccess());
    }

    /** A token with no mappings at all is the norm and must stay silent. */
    public function testAnEmptyPathMappingsColumnIsNotReported(): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertTrue($this->repo->create('Sonarr', 'tbr_full_ok', ['tasks:run'])->isSuccess());

        $this->assertTrue($this->repo->findByToken('tbr_full_ok')->isSuccess());
    }

    public function testFindByTokenReturnsNullWhenAbsent(): void
    {
        $findResult = $this->repo->findByToken('does-not-exist');
        $this->assertTrue($findResult->isSuccess());
        $this->assertNull($findResult->getValue());
    }

    public function testRevokeMarksTokenRevoked(): void
    {
        $this->assertTrue($this->repo->create('Cron', 'tbr_full_xyz', ['tasks:run'])->isSuccess());

        $revokeResult = $this->repo->revoke(1);
        $this->assertTrue($revokeResult->isSuccess());

        $token = $this->repo->findByToken('tbr_full_xyz')->getValue();
        $this->assertNotNull($token);
        $this->assertTrue($token->isRevoked());
    }

    public function testTouchLastUsedStampsTimestamp(): void
    {
        $this->assertTrue($this->repo->create('Script', 'tbr_full_s', ['tasks:read'])->isSuccess());
        $this->assertNull($this->repo->findByToken('tbr_full_s')->getValue()?->lastUsedAt);

        $this->assertTrue($this->repo->touchLastUsed(1)->isSuccess());

        $this->assertNotNull($this->repo->findByToken('tbr_full_s')->getValue()?->lastUsedAt);
    }

    public function testListAllReturnsNewestFirst(): void
    {
        $this->assertTrue($this->repo->create('First', 'tbr_full_1', ['tasks:read'])->isSuccess());
        $this->assertTrue($this->repo->create('Second', 'tbr_full_2', ['tasks:read'])->isSuccess());

        $listResult = $this->repo->listAll();
        $this->assertTrue($listResult->isSuccess());
        $tokens = $listResult->getValue();
        $this->assertCount(2, $tokens);
        // Ordered by id DESC as a tiebreak on identical created_at.
        $this->assertSame('Second', $tokens[0]->label);
        $this->assertSame('First', $tokens[1]->label);
    }

    /** Path mappings survive the round-trip through the JSON column. */
    public function testPathMappingsRoundTrip(): void
    {
        $mappings = [
            ['remote' => '/data/media', 'local' => '/srv/library/media'],
            ['remote' => '/data/movies', 'local' => '/srv/library/media/Movies'],
        ];
        $this->assertTrue($this->repo->create('Bazarr', 'tbr_bazarr', ['tasks:run'], $mappings)->isSuccess());

        $token = $this->repo->findByToken('tbr_bazarr')->getValue();
        $this->assertNotNull($token);
        $this->assertSame($mappings, $token->pathMappings);
    }

    /**
     * No mappings stores '' rather than '[]', so "this caller has no dialect" has one
     * spelling in the column. The same one every pre-v68 row already holds.
     */
    public function testNoPathMappingsStoresTheEmptyString(): void
    {
        $this->assertTrue($this->repo->create('Sonarr', 'tbr_sonarr', ['tasks:run'])->isSuccess());

        $stored = $this->db->querySingle("SELECT path_mappings_json FROM api_tokens WHERE token = 'tbr_sonarr'");
        $this->assertSame('', $stored);

        $token = $this->repo->findByToken('tbr_sonarr')->getValue();
        $this->assertNotNull($token);
        $this->assertSame([], $token->pathMappings);
    }

    /** A second insert returns its row identity rather than its affected row count. */
    public function testCreateReturnsTheInsertedIdAfterTheFirstRow(): void
    {
        self::assertSame(1, self::assertSucceeded($this->repo->create('First', 'tbr_throwaway_first', ['tasks:read'])));
        $id = self::assertSucceeded($this->repo->create('Second', 'tbr_throwaway_second', ['tasks:run']));

        self::assertSame(2, $id);
        $token = self::assertSucceeded($this->repo->findById($id));
        self::assertNotNull($token);
        self::assertSame('Second', $token->label);
        self::assertSame('tbr_throwaway_second', $token->token);
        self::assertSame(['tasks:run'], $token->scopes);
        self::assertNull(self::assertSucceeded($this->repo->findById(999)));
    }

    public function testDuplicateTokensReturnADatabaseFailure(): void
    {
        self::assertSucceeded($this->repo->create('First', 'tbr_throwaway_duplicate', ['tasks:read']));

        self::assertTrue($this->repo->create('Duplicate', 'tbr_throwaway_duplicate', ['tasks:read'])->isDatabaseFailure());
        self::assertCount(1, self::assertSucceeded($this->repo->listAll()));
    }

    /** Missing storage returns database failures for reads and writes. */
    public function testUnavailableStoragePropagatesFromEveryOperation(): void
    {
        $this->db->exec('DROP TABLE api_tokens');

        self::assertTrue($this->repo->create('Fixture', 'tbr_throwaway_missing', ['tasks:read'])->isDatabaseFailure());
        self::assertTrue($this->repo->findById(1)->isDatabaseFailure());
        self::assertTrue($this->repo->findByToken('tbr_throwaway_missing')->isDatabaseFailure());
        self::assertTrue($this->repo->listAll()->isDatabaseFailure());
        self::assertTrue($this->repo->revoke(1)->isDatabaseFailure());
        self::assertTrue($this->repo->touchLastUsed(1)->isDatabaseFailure());
    }

    /** Whitespace represents absent mappings without a malformed-data warning. */
    public function testWhitespaceMappingsDoNotProduceAWarning(): void
    {
        $this->logger->expects($this->never())->method('warning');
        self::assertSucceeded($this->repo->create('Fixture', 'tbr_throwaway_blank_mappings', ['tasks:read']));
        $this->db->exec("UPDATE api_tokens SET path_mappings_json = '   ' WHERE id = 1");

        $token = self::assertSucceeded($this->repo->findById(1));
        self::assertNotNull($token);
        self::assertSame([], $token->pathMappings);
    }
}
