<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ApiToken;
use App\Auth\ApiTokenExpiry;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Unit tests for ApiTokenService. Mint/verify round-trip, revocation, and
 * scope normalization, using a real repository over an in-memory database.
 */
final class ApiTokenServiceTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private ApiTokenRepository $repo;
    private ApiTokenService $service;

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

        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $this->repo = new ApiTokenRepository($mainDatabase, $logger, new SqliteRunnerFactory());
        $this->service = new ApiTokenService($this->repo, new ResultHandler($logger), $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testMintThenVerifyRoundTrip(): void
    {
        $mint = $this->service->mint('Sonarr', ['tasks:run', 'tasks:read']);
        $this->assertTrue($mint->isSuccess());

        $payload = $mint->getValue();
        $plaintext = $payload['token'];
        $this->assertStringStartsWith('tbr_', $plaintext);

        $verify = $this->service->verify($plaintext);
        $this->assertTrue($verify->isSuccess());
        $this->assertSame('Sonarr', $verify->getValue()->label);
    }

    public function testVerifyRejectsUnknownToken(): void
    {
        $this->assertTrue($this->service->mint('Sonarr', ['tasks:run'])->isSuccess());

        $verify = $this->service->verify('tbr_totally_made_up');
        $this->assertTrue($verify->isFailure());
    }

    /** A token made before tokens started with tbr_ is refused even while a row holds it. */
    public function testVerifyRejectsAStoredTokenWithoutTheCurrentPrefix(): void
    {
        $old = 'old_0123456789abcdef0123456789abcdef0123456789abcdef';
        $this->assertTrue($this->repo->create('Sonarr', $old, ['tasks:run'], [], null)->isSuccess());

        $this->assertTrue($this->service->verify($old)->isFailure());
        $this->assertFalse(ApiTokenService::hasCurrentPrefix($old));
        $this->assertTrue(ApiTokenService::hasCurrentPrefix('tbr_0123'));
    }

    public function testVerifyRejectsBlankToken(): void
    {
        $this->assertTrue($this->service->verify('')->isFailure());
        $this->assertTrue($this->service->verify('   ')->isFailure());
    }

    public function testVerifyRejectsRevokedToken(): void
    {
        $plaintext = $this->service->mint('Cron', ['tasks:run'])->getValue()['token'];
        // Revoke the only token (id 1).
        $this->assertTrue($this->repo->revoke(1)->isSuccess());

        $verify = $this->service->verify($plaintext);
        $this->assertTrue($verify->isFailure());
    }

    /**
     * The shipped default is a token that never expires.
     *
     * Every token minted before the column existed has no date, and a mint that quietly
     * started attaching one would stop working integrations a month after an upgrade
     * nobody connected to it.
     */
    public function testATokenMintedWithNoChoiceNeverExpires(): void
    {
        $model = $this->service->mint('Sonarr', ['tasks:run'])->getValue()['model'];

        self::assertNull($model->expiresAt);
        self::assertFalse($model->isExpired());
        self::assertTrue($model->isUsable());
    }

    /** A chosen span becomes a stored date, so the token carries when it stops. */
    public function testAChosenSpanIsStoredAsTheDateItLandsOn(): void
    {
        $before = time();
        $mint = $this->service->mint('Bazarr', ['tasks:run'], [], ApiTokenExpiry::Days30);
        self::assertTrue($mint->isSuccess());

        $stored = $this->repo->findById(1)->getValue();
        self::assertInstanceOf(ApiToken::class, $stored);
        self::assertNotNull($stored->expiresAt);

        $expiresAt = strtotime($stored->expiresAt . ' UTC');
        self::assertIsInt($expiresAt);
        self::assertGreaterThanOrEqual($before + (30 * 86400), $expiresAt);
        self::assertLessThanOrEqual(time() + (30 * 86400), $expiresAt);
        self::assertFalse($stored->isExpired(), 'a token minted for 30 days is not expired today');
    }

    /**
     * A token whose date has passed does not authenticate.
     *
     * The date is back-dated in the table rather than waited for, and it is a whole day
     * back so no clock skew between the insert and the read can put it in the future.
     */
    public function testVerifyRejectsAnExpiredToken(): void
    {
        $plaintext = $this->service->mint('Cron', ['tasks:run'], [], ApiTokenExpiry::Days30)->getValue()['token'];
        self::assertTrue($this->service->verify($plaintext)->isSuccess(), 'it works before the date');

        $this->db->exec("UPDATE api_tokens SET expires_at = datetime('now', '-1 day') WHERE id = 1");

        $verify = $this->service->verify($plaintext);

        self::assertTrue($verify->isFailure());
        self::assertStringContainsString('expired', $verify->getMessage());
    }

    /**
     * The boundary is the moment itself, not the day.
     *
     * A token whose date is one second from now still works, and one whose date is one
     * second past does not. `<=` rather than `<` is deliberate: a token is good until its
     * moment and not through it.
     */
    public function testTheExpiryBoundaryIsTheMomentAndNotTheDay(): void
    {
        $plaintext = $this->service->mint('Edge', ['tasks:run'], [], ApiTokenExpiry::Year)->getValue()['token'];

        $this->db->exec("UPDATE api_tokens SET expires_at = datetime('now', '+1 minute') WHERE id = 1");
        self::assertTrue($this->service->verify($plaintext)->isSuccess(), 'a minute of life left');

        $this->db->exec("UPDATE api_tokens SET expires_at = datetime('now', '-1 minute') WHERE id = 1");
        self::assertTrue($this->service->verify($plaintext)->isFailure(), 'a minute past');
    }

    /**
     * A stored date nothing can read counts as expired.
     *
     * The column is written by this app from one enum, so a value that will not parse is a
     * corrupted row, and the safe reading of a corrupted credential is that it does not
     * authenticate. Reading it as "no expiry" would turn corruption into a token that
     * never stops.
     */
    public function testAnUnreadableExpiryDateCountsAsExpired(): void
    {
        $plaintext = $this->service->mint('Corrupt', ['tasks:run'], [], ApiTokenExpiry::Days90)->getValue()['token'];

        $this->db->exec("UPDATE api_tokens SET expires_at = 'not a date' WHERE id = 1");

        self::assertTrue($this->service->verify($plaintext)->isFailure());

        $stored = $this->repo->findById(1)->getValue();
        self::assertInstanceOf(ApiToken::class, $stored);
        self::assertTrue($stored->isExpired());
    }

    /**
     * An internal token has no expiry, whatever the user-facing default becomes.
     *
     * The app mints one when it finds none, so a date on it would be a clock that makes it
     * re-mint and nothing safer. This asserts the internal path rather than the constant,
     * because the two mints are deliberately separate vocabularies.
     */
    public function testAnInternalTokenNeverExpires(): void
    {
        $model = $this->service
            ->mintInternal('Memory release', [ApiTokenService::SCOPE_SYSTEM_MEMORY])
            ->getValue()['model'];

        self::assertNull($model->expiresAt);
    }

    public function testMintRejectsEmptyLabel(): void
    {
        $this->assertTrue($this->service->mint('  ', ['tasks:run'])->isFailure());
    }

    public function testMintRejectsWhenNoValidScopes(): void
    {
        // All scopes unknown to normalized to empty to rejected.
        $this->assertTrue($this->service->mint('X', ['bogus:scope'])->isFailure());
    }

    public function testNormalizeScopesFiltersUnknownAndDeduplicates(): void
    {
        $normalized = $this->service->normalizeScopes(['tasks:run', 'bogus', 'tasks:run', 'tasks:read']);
        $this->assertSame(['tasks:run', 'tasks:read'], $normalized);
    }

    public function testMintedTokenIsStoredInPlaintextAndVerifiesRoundTrip(): void
    {
        $plaintext = $this->service->mint('Sonarr', ['tasks:read'])->getValue()['token'];

        // The token is stored verbatim (Sonarr/Plex-style, so it can be re-shown and
        // copied) and is itself the authentication lookup key. There is no hash.
        $row = $this->db->querySingle('SELECT token FROM api_tokens WHERE id = 1', true);
        $this->assertIsArray($row);
        $this->assertSame($plaintext, $row['token']);

        $verified = $this->service->verify($plaintext);
        $this->assertTrue($verified->isSuccess(), $verified->getMessage());
        $this->assertSame($plaintext, $verified->getValue()->token);
    }

    public function testVerifyRejectsATokenThatMerelySharesTheDisplayPrefix(): void
    {
        $plaintext = $this->service->mint('Sonarr', ['tasks:read'])->getValue()['token'];

        $this->assertTrue($this->service->verify(substr($plaintext, 0, 12))->isFailure());
        $this->assertTrue($this->service->verify($plaintext . 'x')->isFailure());
    }

    // internal scopes

    // The app provisions itself a token for the idle memory release. The two mint
    // paths must not be able to speak each other's vocabulary, in either direction.
    // that separation is the only thing stopping the settings UI's "grant everything"
    // default from handing a user token the power to drop the web tier's caches.

    public function testTheUserFacingMintCannotGrantAnInternalScope(): void
    {
        $mint = $this->service->mint('Sneaky', [ApiTokenService::SCOPE_SYSTEM_MEMORY]);

        // Rejected outright rather than silently filtered down to an empty scope list
        // that then mints a do-nothing token.
        $this->assertTrue($mint->isFailure());
        $this->assertSame([], $this->service->normalizeScopes([ApiTokenService::SCOPE_SYSTEM_MEMORY]));
    }

    public function testTheGrantEverythingDefaultDoesNotIncludeInternalScopes(): void
    {
        // ApiTokenController falls back to SCOPES when the request names none, so an
        // internal scope reaching that list is exactly what would hand a "grant
        // everything" user token the power to drop the web tier's caches.

        // Stated as a set intersection, not a loop over INTERNAL_SCOPES: the way this
        // leak would actually happen is somebody moving 'system:memory' INTO SCOPES,
        // which empties INTERNAL_SCOPES. A loop then runs zero times and the leak
        // reads as a pass. The emptiness guard below is the load-bearing half.
        $this->assertNotSame(
            [],
            ApiTokenService::INTERNAL_SCOPES,
            'INTERNAL_SCOPES is empty — there is nothing left being held apart from the user-grantable set.',
        );

        $this->assertSame(
            [],
            array_values(array_intersect(ApiTokenService::INTERNAL_SCOPES, ApiTokenService::SCOPES)),
            'An internal scope is present in SCOPES, the list the settings UI grants by default.',
        );

        // Anchored on the literal too, so the guard still means something if either
        // constant is renamed or re-pointed.
        $this->assertContains('system:memory', ApiTokenService::INTERNAL_SCOPES);
        $this->assertNotContains('system:memory', ApiTokenService::SCOPES);
    }

    public function testTheInternalMintCannotGrantAUserScope(): void
    {
        $this->assertTrue($this->service->mintInternal('System', ['tasks:run'])->isFailure());
    }

    public function testAnInternalTokenVerifiesAndIsRecognizableAsInternal(): void
    {
        $mint = $this->service->mintInternal('System', [ApiTokenService::SCOPE_SYSTEM_MEMORY]);
        $this->assertTrue($mint->isSuccess());

        $verified = $this->service->verify($mint->getValue()['token']);
        $this->assertTrue($verified->isSuccess());

        $token = $verified->getValue();
        $this->assertTrue($token->hasScope(ApiTokenService::SCOPE_SYSTEM_MEMORY));
        $this->assertFalse($token->hasScope('tasks:run'));
        $this->assertTrue($token->isInternal());
    }

    public function testAnOrdinaryTokenIsNotInternal(): void
    {
        $token = $this->service->verify($this->service->mint('Sonarr', ['tasks:read'])->getValue()['token'])->getValue();

        $this->assertFalse($token->isInternal());
    }
    /**
     * A bearer header that is present but empty must be refused as "no token", not
     * looked up. The lookup is a query on a value that cannot be in the table, on a
     * request that has not authenticated - the one class of request an unauthenticated
     * caller can send in unlimited numbers.
     *
     * Kills `ApiTokenService.php:311:ReturnRemoval`.
     */
    public function testAnEmptyTokenNeverReachesTheRepository(): void
    {
        $repository = $this->createMock(ApiTokenRepository::class);
        $repository->expects($this->never())->method('findByToken');

        $logger = self::createStub(LoggerInterface::class);
        $service = new ApiTokenService($repository, new ResultHandler($logger), $logger);

        self::assertTrue($service->verify('')->isFailure());
        self::assertTrue($service->verify('   ')->isFailure());
    }

    /**
     * `Authorization: Bearer <token>` arrives with whatever whitespace the client and
     * the proxies in between left on it. Kills `ApiTokenService.php:309:UnwrapTrim`.
     */
    public function testAPaddedBearerTokenStillVerifies(): void
    {
        $plaintext = $this->service->mint('Sonarr', ['tasks:read'])->getValue()['token'];

        self::assertTrue($this->service->verify('  ' . $plaintext . "\n")->isSuccess());
    }

    /**
     * The audit stamp is how the user tells a live integration from an abandoned one
     * on the API Tokens page; without it every token reads as never used and revoking
     * the dead ones becomes guesswork.
     *
     * Kills `ApiTokenService.php:329:MethodCallRemoval`.
     */
    public function testVerifyingATokenStampsItsLastUsedTime(): void
    {
        $plaintext = $this->service->mint('Sonarr', ['tasks:read'])->getValue()['token'];

        self::assertNull($this->db->querySingle('SELECT last_used_at FROM api_tokens WHERE id = 1'));

        self::assertTrue($this->service->verify($plaintext)->isSuccess());

        self::assertNotNull($this->db->querySingle('SELECT last_used_at FROM api_tokens WHERE id = 1'));
    }

    /**
     * Both halves of {@see ApiTokenService::mintInternal()} take caller-shaped input,
     * and both trim it: a label of spaces is no label, and a padded scope is the scope.
     *
     * Kills `ApiTokenService.php:235:UnwrapTrim` and `:242:UnwrapTrim`.
     */
    public function testMintInternalTrimsItsLabelAndItsScopes(): void
    {
        self::assertTrue($this->service->mintInternal("  \t ", [ApiTokenService::SCOPE_SYSTEM_MEMORY])->isFailure());

        $padded = $this->service->mintInternal('memory releaser', [' ' . ApiTokenService::SCOPE_SYSTEM_MEMORY . ' ']);
        self::assertTrue($padded->isSuccess());
        self::assertSame([ApiTokenService::SCOPE_SYSTEM_MEMORY], $padded->getValue()['model']->scopes);
    }

    /** Kills `ApiTokenService.php:344:UnwrapTrim`. */
    public function testNormalizeScopesTrimsBeforeMatching(): void
    {
        self::assertSame(['tasks:read'], $this->service->normalizeScopes([' tasks:read ']));
    }

    /** Minting preserves normalized identity, secret geometry, and caller mappings. */
    public function testMintPreservesTheNormalizedCredentialAndCallerMappings(): void
    {
        $mappings = [['remote' => '/caller', 'local' => '/library']];
        $mint = self::assertSucceeded($this->service->mint('  Fixture  ', [' tasks:read ', 'tasks:read'], $mappings));

        self::assertMatchesRegularExpression('/^tbr_[0-9a-f]{64}$/D', $mint['token']);
        self::assertSame('Fixture', $mint['model']->label);
        self::assertSame(['tasks:read'], $mint['model']->scopes);
        self::assertSame($mappings, $mint['model']->pathMappings);
        $stored = self::assertSucceeded($this->repo->findById($mint['model']->id));
        self::assertNotNull($stored);
        self::assertSame($mappings, $stored->pathMappings);
        self::assertSame($mint['token'], $stored->token);
    }

    /** Internal credentials hold unique internal scopes without caller mappings. */
    public function testInternalMintDeduplicatesAndRejectsForeignScopes(): void
    {
        $mint = self::assertSucceeded($this->service->mintInternal('  Fixture  ', [
            ' ',
            'tasks:read',
            ' system:memory ',
            'system:memory',
        ]));

        self::assertSame('Fixture', $mint['model']->label);
        self::assertSame(['system:memory'], $mint['model']->scopes);
        self::assertSame([], $mint['model']->pathMappings);
        self::assertNull($mint['model']->expiresAt);
    }

    /** Credential storage failures propagate through both mint paths and verification. */
    public function testStorageFailuresPropagateThroughMintAndVerify(): void
    {
        $this->db->exec('DROP TABLE api_tokens');

        self::assertTrue($this->service->mint('Fixture', ['tasks:read'])->isDatabaseFailure());
        self::assertTrue($this->service->mintInternal('Fixture', ['system:memory'])->isDatabaseFailure());
        self::assertTrue($this->service->verify('tbr_throwaway_missing')->isDatabaseFailure());
    }

    /** A rejected audit update leaves an authenticated credential usable. */
    public function testAnAuditStampFailureDoesNotRefuseAValidCredential(): void
    {
        $mint = self::assertSucceeded($this->service->mint('Fixture', ['tasks:read']));
        $this->db->exec("CREATE TRIGGER refuse_audit_stamp BEFORE UPDATE OF last_used_at ON api_tokens BEGIN SELECT RAISE(ABORT, 'fixture refuses audit stamp'); END");

        $verified = self::assertSucceeded($this->service->verify($mint['token']));
        self::assertSame($mint['token'], $verified->token);
        self::assertNull($this->db->querySingle('SELECT last_used_at FROM api_tokens WHERE id = 1'));
    }

}
