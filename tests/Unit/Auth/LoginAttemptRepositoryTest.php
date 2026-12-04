<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\AuthAttemptKind;
use App\Auth\LoginAttemptRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * LoginAttemptRepository against an in-memory SQLite database.
 *
 * The windowing and per-IP isolation are what make the rate limit a rate limit rather
 * than a permanent lockout or a global one. The table holds both doors, the browser
 * sign-in and the API's bearer check, and every read and write names which, so a failure at
 * one never counts against the other.
 */
final class LoginAttemptRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private LoginAttemptRepository $repo;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE login_attempts (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                ip           TEXT    NOT NULL,
                username     TEXT    NOT NULL DEFAULT '',
                succeeded    INTEGER NOT NULL DEFAULT 0,
                kind         TEXT    NOT NULL DEFAULT 'login',
                attempted_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $this->repo = new LoginAttemptRepository(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testFailuresAreCountedInsideTheWindow(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        self::assertSame(2, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
    }

    /** Successes must not count towards the failure threshold. */
    public function testSuccessesAreNotCountedAsFailures(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', true, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        self::assertSame(1, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
    }

    /**
     * Per-IP isolation: one host burning through its allowance must not throttle
     * everyone else. That would turn the limiter into a denial-of-service tool.
     */
    public function testFailuresAreCountedPerIp(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('192.168.1.4', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        self::assertSame(2, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(1, $this->repo->countRecentFailures('192.168.1.4', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(0, $this->repo->countRecentFailures('10.0.0.1', 15, AuthAttemptKind::Login)->getValue());
    }

    /**
     * The ceiling counts recent failures across every address and leaves out the buckets with
     * the given prefix, successes, the other door and rows past the window.
     */
    public function testFailuresAreCountedAcrossEveryAddressOutsideAPrefix(): void
    {
        foreach (['203.0.113.9', '192.168.1.4', '2001:db8:1:2::/64', 'browser:abc', 'browser:def'] as $bucket) {
            self::assertTrue($this->repo->record($bucket, 'owner', false, AuthAttemptKind::Login)->isSuccess());
        }
        self::assertTrue($this->repo->record('10.0.0.1', 'owner', true, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('10.0.0.2', '', false, AuthAttemptKind::ApiToken)->isSuccess());
        $this->db->exec(
            "INSERT INTO login_attempts (ip, username, succeeded, attempted_at)
             VALUES ('10.0.0.3', 'owner', 0, datetime('now', '-60 minutes'))",
        );

        self::assertSame(3, $this->repo->countRecentFailuresOutside('browser:', 15, AuthAttemptKind::Login)->getValue());
    }

    /** Attempts outside the trailing window have aged out. */
    public function testFailuresOutsideTheWindowAreIgnored(): void
    {
        $this->db->exec(
            "INSERT INTO login_attempts (ip, username, succeeded, attempted_at)
             VALUES ('203.0.113.9', 'owner', 0, datetime('now', '-60 minutes'))",
        );
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        self::assertSame(1, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(2, $this->repo->countRecentFailures('203.0.113.9', 120, AuthAttemptKind::Login)->getValue());
    }

    /**
     * A successful sign-in clears the slate, so someone who mistyped four times is not
     * still throttled afterwards.
     */
    public function testClearForRemovesOnlyThatIpsFailures(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('192.168.1.4', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        self::assertTrue($this->repo->clearFor('203.0.113.9', AuthAttemptKind::Login)->isSuccess());

        self::assertSame(0, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(1, $this->repo->countRecentFailures('192.168.1.4', 15, AuthAttemptKind::Login)->getValue());
    }

    /**
     * The two doors are counted apart.
     *
     * Without this the API's failures would throttle the browser sign-in and the sign-in's
     * would throttle the API, and one successful sign-in would clear an API caller's whole
     * history. That is the column's entire reason to exist, so it is asserted rather than
     * assumed from the WHERE clause.
     */
    public function testEachDoorIsCountedOnItsOwn(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', '', false, AuthAttemptKind::ApiToken)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', '', false, AuthAttemptKind::ApiToken)->isSuccess());

        self::assertSame(1, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(2, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::ApiToken)->getValue());
    }

    /** Clearing one door's history leaves the other's standing. */
    public function testClearingOneDoorLeavesTheOther(): void
    {
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());
        self::assertTrue($this->repo->record('203.0.113.9', '', false, AuthAttemptKind::ApiToken)->isSuccess());

        self::assertTrue($this->repo->clearFor('203.0.113.9', AuthAttemptKind::Login)->isSuccess());

        self::assertSame(0, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->getValue());
        self::assertSame(1, $this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::ApiToken)->getValue());
    }

    /** The pruner is the one read that means both doors, because retention is one policy. */
    public function testPruneDeletesOnlyExpiredRows(): void
    {
        $this->db->exec(
            "INSERT INTO login_attempts (ip, username, succeeded, attempted_at)
             VALUES ('203.0.113.9', 'owner', 0, datetime('now', '-40 days'))",
        );
        self::assertTrue($this->repo->record('203.0.113.9', 'owner', false, AuthAttemptKind::Login)->isSuccess());

        $pruned = $this->repo->pruneOlderThan(30);

        self::assertTrue($pruned->isSuccess());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM login_attempts'));
    }

    /** Successful audit rows store one and survive failure-history clearing. */
    public function testSuccessfulAttemptsStoreTheBooleanAuditValue(): void
    {
        self::assertSame(1, self::assertSucceeded($this->repo->record('203.0.113.9', 'fixture', true, AuthAttemptKind::Login)));

        $row = $this->db->querySingle('SELECT ip, username, succeeded, kind FROM login_attempts', true);
        self::assertSame([
            'ip' => '203.0.113.9',
            'username' => 'fixture',
            'succeeded' => 1,
            'kind' => 'login',
        ], $row);
        self::assertSame(0, self::assertSucceeded($this->repo->clearFor('203.0.113.9', AuthAttemptKind::Login)));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM login_attempts'));
    }

    /** Missing audit storage returns failures instead of empty history. */
    public function testUnavailableStoragePropagatesFromEveryOperation(): void
    {
        $this->db->exec('DROP TABLE login_attempts');

        self::assertTrue($this->repo->record('203.0.113.9', 'fixture', false, AuthAttemptKind::Login)->isDatabaseFailure());
        self::assertTrue($this->repo->countRecentFailures('203.0.113.9', 15, AuthAttemptKind::Login)->isDatabaseFailure());
        self::assertTrue($this->repo->clearFor('203.0.113.9', AuthAttemptKind::Login)->isDatabaseFailure());
        self::assertTrue($this->repo->pruneOlderThan(30)->isDatabaseFailure());
    }
}
