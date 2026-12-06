<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Persistence for local user accounts (the users table).
 *
 * Only ever holds a `password_hash` produced by {@see \App\Web\Security\PasswordHasher};
 * a plaintext password never reaches this class. The app is single-user in the UI, so
 * {@see findFirst()} is the usual read, and the table is keyed by username, so a second
 * account is a data change rather than a migration.
 */
class UserRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    private const string SELECT_COLUMNS
        = 'id, username, password_hash, session_generation, last_login_at, created_at, updated_at';

    /** The current time in seconds, in SQL. */
    private const string NOW = "CAST(strftime('%s', 'now') AS INTEGER)";

    public function __construct(
        MainDatabase                   $mainDatabase,
        private readonly LoggerInterface  $logger,
        SqliteRunnerFactory               $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger);
    }

    /**
     * Look up an account by username (case-sensitive, matching the unique index).
     *
     * @return Result<User|null> Null means there is no such account, which is a normal
     *         outcome on a failed login rather than an error.
     */
    public function findByUsername(string $username): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . self::SELECT_COLUMNS . ' FROM users WHERE username = :username',
            [':username' => [$username, SQLITE3_TEXT]],
            'findByUsername',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            /** @var Result<User|null> */
            return Result::success('No account for username.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<User|null> */
        return Result::successWithObject(User::fromRow($row), 'Account resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The single account, for the single-user UI. Lowest id wins so the answer is
     * stable if a second row ever exists.
     *
     * @return Result<User|null>
     */
    public function findFirst(): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . self::SELECT_COLUMNS . ' FROM users ORDER BY id ASC',
            [],
            'findFirst',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            /** @var Result<User|null> */
            return Result::success('No account configured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<User|null> */
        return Result::successWithObject(User::fromRow($row), 'Account resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> Number of configured accounts. */
    public function countAll(): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS c FROM users',
            [],
            'countAll',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        return Result::successWithInt(Cast::toInt($row['c'] ?? 0), 'Accounts counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Create the account or replace its credential, and move `session_generation`
     * so every existing session is invalidated by the change.
     *
     * It moves to the time, or one past the stored value when that is later. A plain count repeats
     * after a restored backup or a new database, and a session of the replaced credential would
     * then match the next one.
     *
     * The bump is part of this statement rather than a follow-up UPDATE, because a
     * credential that changed without the generation moving leaves an old session valid,
     * which is the failure this column prevents.
     *
     * @return Result<int> The account id.
     */
    public function upsertCredential(string $username, #[\SensitiveParameter] string $passwordHash): Result
    {
        $result = $this->sqliteStatementRunner->execute(
            'INSERT INTO users (username, password_hash, session_generation, created_at, updated_at)
                  VALUES (:username, :hash, ' . self::NOW . ', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(username) DO UPDATE SET
                    password_hash      = excluded.password_hash,
                    session_generation = MAX(users.session_generation + 1, ' . self::NOW . '),
                    updated_at         = CURRENT_TIMESTAMP',
            [
                ':username' => [$username, SQLITE3_TEXT],
                ':hash'     => [$passwordHash, SQLITE3_TEXT],
            ],
            'upsertCredential',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return $this->resolveIdForUsername($username);
    }

    /**
     * Rename the account without touching its password, bumping the generation:
     * a username change is an identity change, so old sessions must not survive it.
     *
     * @return Result<int> The account id.
     */
    public function renameAccount(int $id, string $username): Result
    {
        $result = $this->sqliteStatementRunner->execute(
            'UPDATE users
                SET username           = :username,
                    session_generation = MAX(session_generation + 1, ' . self::NOW . '),
                    updated_at         = CURRENT_TIMESTAMP
              WHERE id = :id',
            [
                ':username' => [$username, SQLITE3_TEXT],
                ':id'       => [$id, SQLITE3_INTEGER],
            ],
            'renameAccount',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt($id, 'Account renamed to "' . LogText::name($username) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Invalidate every session for this account by moving the generation forward.
     *
     * @return Result<int> The new generation.
     */
    public function bumpSessionGeneration(int $id): Result
    {
        $result = $this->sqliteStatementRunner->execute(
            'UPDATE users SET session_generation = MAX(session_generation + 1, ' . self::NOW . '), updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'bumpSessionGeneration',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $readResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT session_generation FROM users WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'bumpSessionGeneration read-back',
            LogCategory::forClass(self::class),
        );
        if ($readResult->isFailure()) {
            return $readResult;
        }

        $row = $readResult->getValue();
        return Result::successWithInt(
            Cast::toInt($row['session_generation'] ?? 1, 1),
            'Session generation bumped.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Best-effort "last seen" stamp after a successful login. A failure here must
     * never block a valid sign-in.
     *
     * @return Result<int> Rows affected.
     */
    public function touchLastLogin(int $id): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'touchLastLogin',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Stores a re-hashed password after an algorithm upgrade, without bumping the
     * generation. The credential is unchanged from the user's point of view, so logging
     * every browser out would be a surprise.
     *
     * @return Result<int> Rows affected.
     */
    public function replaceHashInPlace(int $id, #[\SensitiveParameter] string $passwordHash): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':hash' => [$passwordHash, SQLITE3_TEXT],
                ':id'   => [$id, SQLITE3_INTEGER],
            ],
            'replaceHashInPlace',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id behind a username, needed because SQLite's `lastInsertRowID()` is
     * meaningless after an `ON CONFLICT DO UPDATE` that took the update branch.
     *
     * @return Result<int>
     */
    private function resolveIdForUsername(string $username): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM users WHERE username = :username',
            [':username' => [$username, SQLITE3_TEXT]],
            'resolveIdForUsername',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            return Result::databaseFailure('Account vanished immediately after upsert: ' . LogText::name($username))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(Cast::toInt($row['id'] ?? 0), 'Credential stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
