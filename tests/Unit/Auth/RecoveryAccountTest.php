<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\RecoveryAccount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The account file the recovery page writes and the next start reads.
 */
final class RecoveryAccountTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $runtimeDir;

    protected function setUp(): void
    {
        $this->runtimeDir = $this->createTemporaryDirectory('recovery-account') . '/runtime';
    }

    public function testAStoredAccountReadsBackAndClears(): void
    {
        $account = RecoveryAccount::in($this->runtimeDir);

        self::assertTrue($account->store('owner', '$2y$12$hash'));
        self::assertTrue($account->exists());
        self::assertSame(['username' => 'owner', 'passwordHash' => '$2y$12$hash'], $account->read());

        $account->clear();

        self::assertFalse($account->exists());
        self::assertNull($account->read());
    }

    public function testTheFileHoldsNoPlaintextField(): void
    {
        $account = RecoveryAccount::in($this->runtimeDir);
        $account->store('owner', '$2y$12$hash');

        $data = json_decode((string) file_get_contents($this->runtimeDir . '/' . RecoveryAccount::FILE_NAME), true);

        self::assertSame(['username' => 'owner', 'password_hash' => '$2y$12$hash'], $data);
    }

    public function testAFileWithoutBothFieldsIsNoAccount(): void
    {
        mkdir($this->runtimeDir);
        file_put_contents($this->runtimeDir . '/' . RecoveryAccount::FILE_NAME, '{"username":"owner"}');

        self::assertNull(RecoveryAccount::in($this->runtimeDir)->read());
    }
}
