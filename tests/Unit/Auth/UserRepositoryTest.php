<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\UserRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * UserRepository against an in-memory SQLite database.
 *
 * The generation-bump behavior is the security-relevant part: a credential that
 * changed without the generation moving leaves every old session silently valid.
 */
final class UserRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private UserRepository $repo;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE users (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                username           TEXT    NOT NULL,
                password_hash      TEXT    NOT NULL,
                session_generation INTEGER NOT NULL DEFAULT 1,
                last_login_at      TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $this->db->exec('CREATE UNIQUE INDEX idx_users_username ON users(username)');

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $this->repo = new UserRepository(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testNoAccountInitially(): void
    {
        $count = $this->repo->countAll();
        self::assertTrue($count->isSuccess());
        self::assertSame(0, $count->getValue());

        $first = $this->repo->findFirst();
        self::assertTrue($first->isSuccess());
        self::assertNull($first->getValue());
    }

    public function testUpsertCreatesTheAccount(): void
    {
        $result = $this->repo->upsertCredential('owner', 'hash-1');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertGreaterThan(0, $result->getValue());

        $user = $this->repo->findFirst()->getValue();
        self::assertNotNull($user);
        self::assertSame('owner', $user->username);
        self::assertSame('hash-1', $user->passwordHash);
        self::assertGreaterThan(1_700_000_000, $user->sessionGeneration);
    }

    /**
     * A restored backup brings an older generation back. A change after it must not land on a
     * generation the replaced credential had, or its sessions live again.
     */
    public function testAChangeAfterARestoredBackupNeverRepeatsAGeneration(): void
    {
        self::assertTrue($this->repo->upsertCredential('owner', 'first')->isSuccess());
        $this->db->exec('UPDATE users SET session_generation = 1');
        self::assertTrue($this->repo->upsertCredential('owner', 'second')->isSuccess());
        $second = $this->generation();

        $this->db->exec("UPDATE users SET password_hash = 'first', session_generation = 1");
        self::assertTrue($this->repo->renameAccount(1, 'renamed')->isSuccess());
        $third = $this->generation();

        self::assertGreaterThan(1_700_000_000, $second);
        self::assertGreaterThanOrEqual($second, $third, 'a later change is never an earlier generation');
    }

    /** Two changes within one second still differ. */
    public function testChangesWithinOneSecondMoveTheGenerationEachTime(): void
    {
        $id = $this->repo->upsertCredential('owner', 'first')->getValue();
        $seen = [$this->generation()];
        self::assertTrue($this->repo->upsertCredential('owner', 'second')->isSuccess());
        $seen[] = $this->generation();
        self::assertTrue($this->repo->renameAccount($id, 'renamed')->isSuccess());
        $seen[] = $this->generation();
        self::assertTrue($this->repo->bumpSessionGeneration($id)->isSuccess());
        $seen[] = $this->generation();

        $sorted = array_values(array_unique($seen));
        sort($sorted);
        self::assertSame($sorted, $seen);
    }

    private function generation(): int
    {
        $user = $this->repo->findFirst()->getValue();
        self::assertNotNull($user);

        return $user->sessionGeneration;
    }

    /**
     * findFirst() must actually work. It is the read the whole auth path depends on,
     * and it is the one that previously carried a caller-supplied LIMIT that would
     * have collided with fetchOne()'s own.
     */
    public function testFindFirstReturnsTheLowestIdWhenSeveralExist(): void
    {
        self::assertTrue($this->repo->upsertCredential('first', 'hash-1')->isSuccess());
        self::assertTrue($this->repo->upsertCredential('second', 'hash-2')->isSuccess());

        $user = $this->repo->findFirst()->getValue();

        self::assertNotNull($user);
        self::assertSame('first', $user->username);
    }

    public function testFindByUsername(): void
    {
        self::assertTrue($this->repo->upsertCredential('owner', 'hash-1')->isSuccess());

        $found = $this->repo->findByUsername('owner')->getValue();
        self::assertNotNull($found);
        self::assertSame('owner', $found->username);

        $missing = $this->repo->findByUsername('nobody');
        self::assertTrue($missing->isSuccess(), 'An unknown username is a normal outcome, not a failure.');
        self::assertNull($missing->getValue());
    }

    /**
     * Re-setting the password must bump the generation, or every browser that was
     * signed in with the OLD password stays signed in.
     */
    public function testChangingThePasswordBumpsTheGeneration(): void
    {
        self::assertTrue($this->repo->upsertCredential('owner', 'hash-1')->isSuccess());
        $before = $this->generation();

        self::assertTrue($this->repo->upsertCredential('owner', 'hash-2')->isSuccess());

        $user = $this->repo->findFirst()->getValue();
        self::assertNotNull($user);
        self::assertSame('hash-2', $user->passwordHash);
        self::assertGreaterThan($before, $user->sessionGeneration, 'A credential change must invalidate existing sessions.');
    }

    public function testUpsertDoesNotCreateASecondRowForTheSameUsername(): void
    {
        self::assertTrue($this->repo->upsertCredential('owner', 'hash-1')->isSuccess());
        self::assertTrue($this->repo->upsertCredential('owner', 'hash-2')->isSuccess());

        self::assertSame(1, $this->repo->countAll()->getValue());
    }

    /** Renaming is an identity change, so old sessions must not survive it either. */
    public function testRenamingBumpsTheGeneration(): void
    {
        $id = $this->repo->upsertCredential('owner', 'hash-1')->getValue();
        $before = $this->generation();

        self::assertTrue($this->repo->renameAccount($id, 'newname')->isSuccess());

        $user = $this->repo->findFirst()->getValue();
        self::assertNotNull($user);
        self::assertSame('newname', $user->username);
        self::assertGreaterThan($before, $user->sessionGeneration);
    }

    public function testBumpSessionGenerationReturnsTheNewValue(): void
    {
        $id = $this->repo->upsertCredential('owner', 'hash-1')->getValue();
        $before = $this->generation();

        $bumped = $this->repo->bumpSessionGeneration($id);

        self::assertTrue($bumped->isSuccess());
        self::assertGreaterThan($before, $bumped->getValue());
        self::assertSame($this->generation(), $bumped->getValue());
    }

    /**
     * An algorithm upgrade is NOT a credential change from the user's point of view,
     * so it must leave the generation alone. Otherwise simply signing in would log
     * every other browser out.
     */
    public function testReplacingTheHashInPlaceLeavesTheGenerationAlone(): void
    {
        $id = $this->repo->upsertCredential('owner', 'hash-1')->getValue();
        $before = $this->generation();

        self::assertTrue($this->repo->replaceHashInPlace($id, 'rehashed')->isSuccess());

        $user = $this->repo->findFirst()->getValue();
        self::assertNotNull($user);
        self::assertSame('rehashed', $user->passwordHash);
        self::assertSame($before, $user->sessionGeneration);
    }

    public function testTouchLastLoginStampsTheRow(): void
    {
        $id = $this->repo->upsertCredential('owner', 'hash-1')->getValue();
        self::assertNull($this->repo->findFirst()->getValue()?->lastLoginAt);

        self::assertTrue($this->repo->touchLastLogin($id)->isSuccess());

        self::assertNotNull($this->repo->findFirst()->getValue()?->lastLoginAt);
    }

    /** Insert and conflict updates return the matching account identity. */
    public function testUpsertsReturnTheAccountIdRatherThanTheAffectedRowCount(): void
    {
        self::assertSame(1, self::assertSucceeded($this->repo->upsertCredential('first', 'throwaway-hash-1')));
        self::assertSame(2, self::assertSucceeded($this->repo->upsertCredential('second', 'throwaway-hash-2')));
        self::assertSame(1, self::assertSucceeded($this->repo->upsertCredential('first', 'throwaway-hash-3')));
        self::assertSame(2, self::assertSucceeded($this->repo->countAll()));
        self::assertNull(self::assertSucceeded($this->repo->findByUsername('FIRST')));
    }

    /** Renaming returns the account identity and retains the stored credential. */
    public function testRenamingASecondAccountReturnsItsIdAndPreservesItsHash(): void
    {
        self::assertSucceeded($this->repo->upsertCredential('first', 'throwaway-hash-1'));
        $id = self::assertSucceeded($this->repo->upsertCredential('second', 'throwaway-hash-2'));
        $before = self::assertSucceeded($this->repo->findByUsername('second'))->sessionGeneration ?? 0;

        self::assertSame(2, self::assertSucceeded($this->repo->renameAccount($id, 'renamed')));
        $user = self::assertSucceeded($this->repo->findByUsername('renamed'));
        self::assertNotNull($user);
        self::assertSame('throwaway-hash-2', $user->passwordHash);
        self::assertGreaterThan($before, $user->sessionGeneration);
        self::assertNull(self::assertSucceeded($this->repo->findByUsername('second')));
    }

    /** Missing storage returns database failures for every account operation. */
    public function testUnavailableStoragePropagatesFromEveryOperation(): void
    {
        $this->db->exec('DROP TABLE users');

        self::assertTrue($this->repo->findByUsername('fixture')->isDatabaseFailure());
        self::assertTrue($this->repo->findFirst()->isDatabaseFailure());
        self::assertTrue($this->repo->countAll()->isDatabaseFailure());
        self::assertTrue($this->repo->upsertCredential('fixture', 'throwaway-hash')->isDatabaseFailure());
        self::assertTrue($this->repo->renameAccount(1, 'renamed')->isDatabaseFailure());
        self::assertTrue($this->repo->bumpSessionGeneration(1)->isDatabaseFailure());
        self::assertTrue($this->repo->touchLastLogin(1)->isDatabaseFailure());
        self::assertTrue($this->repo->replaceHashInPlace(1, 'throwaway-hash')->isDatabaseFailure());
    }

    /** A trigger that removes the inserted account makes ID resolution fail. */
    public function testAnAccountRemovedDuringUpsertReturnsADatabaseFailure(): void
    {
        $this->db->exec('CREATE TRIGGER remove_inserted_account AFTER INSERT ON users BEGIN DELETE FROM users WHERE id = NEW.id; END');

        self::assertTrue($this->repo->upsertCredential('fixture', 'throwaway-hash')->isDatabaseFailure());
        self::assertSame(0, self::assertSucceeded($this->repo->countAll()));
    }

    /** A rejected credential change must not return success from the unchanged account. */
    public function testARejectedUpsertDoesNotResolveTheExistingAccountAsSuccess(): void
    {
        self::assertSucceeded($this->repo->upsertCredential('fixture', 'throwaway-old-hash'));
        $before = $this->generation();
        $this->db->exec("CREATE TRIGGER refuse_credential BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'fixture refuses credential'); END");

        self::assertTrue($this->repo->upsertCredential('fixture', 'throwaway-new-hash')->isDatabaseFailure());
        $user = self::assertSucceeded($this->repo->findByUsername('fixture'));
        self::assertNotNull($user);
        self::assertSame('throwaway-old-hash', $user->passwordHash);
        self::assertSame($before, $user->sessionGeneration);
    }

    /** A rejected generation update must not return the old generation as success. */
    public function testARejectedGenerationUpdateDoesNotReadBackAsSuccess(): void
    {
        $id = self::assertSucceeded($this->repo->upsertCredential('fixture', 'throwaway-hash'));
        $before = $this->generation();
        $this->db->exec("CREATE TRIGGER refuse_generation BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fixture refuses generation'); END");

        self::assertTrue($this->repo->bumpSessionGeneration($id)->isDatabaseFailure());
        self::assertSame($before, $this->db->querySingle('SELECT session_generation FROM users WHERE id = 1'));
    }
}
