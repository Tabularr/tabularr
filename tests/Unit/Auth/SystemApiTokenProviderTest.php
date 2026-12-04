<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\SystemApiTokenProvider;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Find-or-create for the app's own bearer token, over a real repository and a real
 * in-memory database. The interesting behavior is what the table already contains,
 * which a mocked repository would only assert back at itself.
 */
final class SystemApiTokenProviderTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private ApiTokenRepository $repo;
    private ApiTokenService $service;
    private SystemApiTokenProvider $provider;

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

        $resultHandler = new ResultHandler($logger);
        $this->repo = new ApiTokenRepository($mainDatabase, $logger, new SqliteRunnerFactory());
        $this->service = new ApiTokenService($this->repo, $resultHandler, $logger);
        $this->provider = new SystemApiTokenProvider($this->repo, $this->service, $resultHandler, $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function tokenCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM api_tokens');
    }

    public function testItMintsOnFirstUse(): void
    {
        $result = $this->provider->memoryReleaseToken();

        self::assertTrue($result->isSuccess());
        self::assertStringStartsWith('tbr_', $result->getValue());
        self::assertSame(1, $this->tokenCount());
    }

    public function testItReusesTheExistingTokenInsteadOfMintingEveryTime(): void
    {
        $first = $this->provider->memoryReleaseToken()->getValue();
        $second = $this->provider->memoryReleaseToken()->getValue();
        $third = $this->provider->memoryReleaseToken()->getValue();

        // The scheduler process restarts routinely (planned recycle every ~24h, plus
        // every deploy). Minting per call would leave a growing pile of live
        // credentials behind, each of which still authenticates.
        self::assertSame($first, $second);
        self::assertSame($first, $third);
        self::assertSame(1, $this->tokenCount());
    }

    public function testTheMintedTokenHoldsTheInternalScopeAndNothingElse(): void
    {
        $plaintext = $this->provider->memoryReleaseToken()->getValue();

        $token = $this->service->verify($plaintext)->getValue();
        self::assertSame([ApiTokenService::SCOPE_SYSTEM_MEMORY], $token->scopes);
        self::assertTrue($token->isInternal());
    }

    public function testAUserTokenIsNeverMistakenForTheInternalOne(): void
    {
        self::assertTrue($this->service->mint('Sonarr', ApiTokenService::SCOPES)->isSuccess());

        self::assertTrue($this->provider->memoryReleaseToken()->isSuccess());

        // Lookup is by scope, so a table full of user tokens still gets its own row.
        self::assertSame(2, $this->tokenCount());
    }

    public function testARevokedInternalTokenIsReplacedRatherThanReused(): void
    {
        $first = $this->provider->memoryReleaseToken()->getValue();
        self::assertTrue($this->repo->revoke(1)->isSuccess());

        $second = $this->provider->memoryReleaseToken()->getValue();

        // A revoked token authenticates as nothing, so reusing it would silently
        // disable auto-release forever.
        self::assertNotSame($first, $second);
        self::assertSame(2, $this->tokenCount());
        self::assertTrue($this->service->verify($second)->isSuccess());
    }
    /**
     * THE LOOKUP WALKS PAST WHAT DOES NOT MATCH - IT DOES NOT STOP AT IT.
     *
     * `listAll()` is newest-first, so any token the user mints AFTER the internal one
     * sits in front of it. Stopping at the first non-matching row therefore means the
     * app's own token is invisible the moment a user token is newer than it, and every
     * subsequent call mints another one: a pile of live credentials, each of which
     * authenticates, growing by one per scheduler restart.
     *
     * {@see testAUserTokenIsNeverMistakenForTheInternalOne()} cannot see this - it mints
     * the user token FIRST, so the internal one is at the head of the list and is
     * returned before any walking happens.
     *
     * Kills `SystemApiTokenProvider.php:109:Continue_`.
     */
    public function testANewerUserTokenDoesNotHideTheInternalOneBehindIt(): void
    {
        $first = $this->provider->memoryReleaseToken()->getValue();

        // Minted second, so listAll() returns it first - and it holds no internal scope.
        self::assertTrue($this->service->mint('Sonarr', ApiTokenService::SCOPES)->isSuccess());

        self::assertSame($first, $this->provider->memoryReleaseToken()->getValue());
        self::assertSame(2, $this->tokenCount(), 'A third token means the existing one was not found.');
    }

    public function testAnExpiredInternalTokenIsReplacedAndRetained(): void
    {
        $expiredId = self::assertSucceeded($this->repo->create(
            'Expired fixture',
            'tbr_throwaway_expired_internal',
            [ApiTokenService::SCOPE_SYSTEM_MEMORY],
            [],
            '2000-01-01 00:00:00',
        ));

        $replacement = self::assertSucceeded($this->provider->memoryReleaseToken());
        self::assertNotSame('tbr_throwaway_expired_internal', $replacement);
        $model = self::assertSucceeded($this->service->verify($replacement));
        self::assertSame([ApiTokenService::SCOPE_SYSTEM_MEMORY], $model->scopes);
        self::assertNull($model->expiresAt);
        self::assertSame($replacement, self::assertSucceeded($this->provider->memoryReleaseToken()));
        self::assertSame(2, $this->tokenCount());
        $expired = self::assertSucceeded($this->repo->findById($expiredId));
        self::assertNotNull($expired);
        self::assertTrue($expired->isExpired());
        self::assertFalse($expired->isRevoked());
        self::assertTrue($this->service->verify('tbr_throwaway_expired_internal')->isFailure());
    }

    public function testANewerExpiredTokenDoesNotHideAUsableInternalToken(): void
    {
        $usable = self::assertSucceeded($this->provider->memoryReleaseToken());
        self::assertSucceeded($this->repo->create(
            'Expired fixture',
            'tbr_throwaway_newer_expired_internal',
            [ApiTokenService::SCOPE_SYSTEM_MEMORY],
            [],
            '2000-01-01 00:00:00',
        ));

        self::assertSame($usable, self::assertSucceeded($this->provider->memoryReleaseToken()));
        self::assertSame(2, $this->tokenCount());
    }

    public function testAnInvalidExpiryIsReplaced(): void
    {
        self::assertSucceeded($this->repo->create(
            'Invalid expiry fixture',
            'tbr_throwaway_invalid_expiry_internal',
            [ApiTokenService::SCOPE_SYSTEM_MEMORY],
            [],
            'invalid',
        ));

        $replacement = self::assertSucceeded($this->provider->memoryReleaseToken());
        self::assertSucceeded($this->service->verify($replacement));
        self::assertSame(2, $this->tokenCount());
    }

    public function testAFutureExpiryKeepsTheExistingInternalToken(): void
    {
        self::assertSucceeded($this->repo->create(
            'Future expiry fixture',
            'tbr_throwaway_future_internal',
            [ApiTokenService::SCOPE_SYSTEM_MEMORY],
            [],
            '2999-01-01 00:00:00',
        ));

        self::assertSame('tbr_throwaway_future_internal', self::assertSucceeded($this->provider->memoryReleaseToken()));
        self::assertSame(1, $this->tokenCount());
    }

    public function testLookupFailureDoesNotMintAnotherCredential(): void
    {
        $this->db->exec('DROP TABLE api_tokens');

        self::assertTrue($this->provider->memoryReleaseToken()->isDatabaseFailure());
    }

    /** A rejected token insert surfaces its database failure without creating a row. */
    public function testProvisioningFailurePropagates(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_token_insert BEFORE INSERT ON api_tokens BEGIN SELECT RAISE(ABORT, 'fixture refuses provisioning'); END");

        self::assertTrue($this->provider->memoryReleaseToken()->isDatabaseFailure());
        self::assertSame(0, $this->tokenCount());
    }

}
