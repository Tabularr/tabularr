<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\RecoveryAccount;
use App\Auth\RecoveryAccountInstaller;
use App\Auth\UserRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The account chosen on the recovery page lands only in a database that has none.
 */
final class RecoveryAccountInstallerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private RecoveryAccount $account;
    private RecoveryAccountInstaller $installer;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE users (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                username           TEXT    NOT NULL UNIQUE,
                password_hash      TEXT    NOT NULL,
                session_generation INTEGER NOT NULL DEFAULT 1,
                last_login_at      TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $users = new UserRepository($mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $this->account = RecoveryAccount::in($this->createTemporaryDirectory('recovery-installer') . '/runtime');
        $this->installer = new RecoveryAccountInstaller($this->account, $users);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testNothingWaitingChangesNothing(): void
    {
        $result = $this->installer->install();

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM users'));
    }

    public function testTheSavedAccountLandsInAnEmptyDatabaseAndTheFileGoes(): void
    {
        $hash = password_hash('a long password', PASSWORD_DEFAULT);
        $this->account->store('owner', $hash);

        $result = $this->installer->install();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertSame('Created the sign-in account owner chosen on the database recovery page.', $result->getMessage());
        self::assertSame('owner', $this->db->querySingle('SELECT username FROM users'));
        self::assertSame($hash, $this->db->querySingle('SELECT password_hash FROM users'));
        self::assertFalse($this->account->exists());
    }

    public function testAnExistingAccountIsNeverReplaced(): void
    {
        $this->db->exec("INSERT INTO users (username, password_hash) VALUES ('kept', 'kept-hash')");
        $this->account->store('intruder', 'intruder-hash');

        $result = $this->installer->install();

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM users'));
        self::assertSame('kept-hash', $this->db->querySingle("SELECT password_hash FROM users WHERE username = 'kept'"));
        self::assertFalse($this->account->exists());
    }

    public function testAnUnreadableFileIsRemovedAndReported(): void
    {
        $this->account->store('owner', 'hash');
        file_put_contents($this->accountPath(), '{not json');

        $result = $this->installer->install();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be read', $result->getMessage());
        self::assertFalse($this->account->exists());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM users'));
    }

    private function accountPath(): string
    {
        $path = (new \ReflectionProperty(RecoveryAccount::class, 'path'))->getValue($this->account);
        self::assertIsString($path);

        return $path;
    }
}
