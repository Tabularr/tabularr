<?php

declare(strict_types=1);

namespace Tests\Integration\MetadataProvider;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MetadataProvider\Repositories\MetadataProviderTokenRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The login tokens in the attached `runtime` schema: one per provider and key hash, found only
 * while it lives past the registry's margin, replaced by the next login and dropped on a refusal.
 */
final class MetadataProviderTokenRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('provider-tokens') . '/db';
        if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
            self::fail('Could not create the temporary database directory.');
        }
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $attached = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->mainDatabase->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testAFreshInstallHoldsNoToken(): void
    {
        $found = $this->repository()->find('thetvdb', 'hash');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame('', $found->getValue());
    }

    public function testASavedTokenIsFoundByItsServiceAndKeyHashAlone(): void
    {
        $tokens = $this->repository();
        self::assertTrue($tokens->save('thetvdb', 'hash-a', 'token-a', time() + 30 * 86_400)->isSuccess());

        self::assertSame('token-a', $tokens->find('thetvdb', 'hash-a')->getValue());
        self::assertSame('', $tokens->find('thetvdb', 'hash-b')->getValue(), 'A changed key never reuses the old key\'s token.');
        self::assertSame('', $tokens->find('themoviedb', 'hash-a')->getValue());
    }

    public function testTheNextLoginReplacesTheToken(): void
    {
        $tokens = $this->repository();
        self::assertTrue($tokens->save('thetvdb', 'hash', 'old', time() + 30 * 86_400)->isSuccess());
        self::assertTrue($tokens->save('thetvdb', 'hash', 'new', time() + 30 * 86_400)->isSuccess());

        self::assertSame('new', $tokens->find('thetvdb', 'hash')->getValue());
    }

    public function testATokenWithinTheMarginOfItsExpiryIsNotFound(): void
    {
        $tokens = $this->repository();
        self::assertTrue($tokens->save('thetvdb', 'hash', 'ending', time() + SettingsRegistry::METADATA_PROVIDER_TOKEN_EXPIRY_MARGIN_SECONDS - 60)->isSuccess());

        self::assertSame('', $tokens->find('thetvdb', 'hash')->getValue());
    }

    public function testALoginDeletesTheTokensOfOtherKeysThatHaveExpired(): void
    {
        $tokens = $this->repository();
        self::assertNotNull($this->mainDatabase);
        self::assertTrue($tokens->save('thetvdb', 'key-in-use', 'living', time() + 30 * 86_400)->isSuccess());
        // The token of a key the connection no longer holds, which no login replaces any more.
        self::assertTrue($tokens->save('thetvdb', 'key-replaced', 'expired', time() - 60)->isSuccess());

        self::assertTrue($tokens->save('thetvdb', 'key-new', 'fresh', time() + 30 * 86_400)->isSuccess());

        $rows = (new SqliteRunnerFactory())->createStatementRunner($this->mainDatabase->getDb(), self::createStub(LoggerInterface::class))
            ->fetchAll('SELECT key_hash FROM "runtime"."metadataprovider_tokens" ORDER BY key_hash', [], 'tokens held');
        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        $held = array_column($rows->getValue(), 'key_hash');
        self::assertSame(['key-in-use', 'key-new'], $held);
    }

    public function testForgetDropsTheToken(): void
    {
        $tokens = $this->repository();
        self::assertTrue($tokens->save('thetvdb', 'hash', 'refused', time() + 30 * 86_400)->isSuccess());

        self::assertTrue($tokens->forget('thetvdb', 'hash')->isSuccess());
        self::assertSame('', $tokens->find('thetvdb', 'hash')->getValue());
    }

    private function repository(): MetadataProviderTokenRepository
    {
        self::assertNotNull($this->mainDatabase);

        return new MetadataProviderTokenRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }
}
