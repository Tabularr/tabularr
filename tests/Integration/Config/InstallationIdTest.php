<?php

declare(strict_types=1);

namespace Tests\Integration\Config;

use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\InstallationId;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** An installation names itself once, in its own database, and keeps the name. */
final class InstallationIdTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ?MainDatabase $mainDatabase = null;

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('installation-id');
        $this->migrate();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testTheFirstAskMakesTheNameAndEveryLaterOneReadsIt(): void
    {
        $first = $this->value($this->installation());

        self::assertMatchesRegularExpression('~\A[0-9a-f]{16}\z~', $first);
        self::assertSame($first, $this->value($this->installation()));
        self::assertSame($first, $this->stored());
    }

    /** Two processes ask at once while neither has read the settings yet, and both answer the one stored. */
    public function testTwoAtOnceAgreeOnOneName(): void
    {
        $one = $this->installation();
        $two = $this->installation();

        $names = [$this->value($one), $this->value($two), $this->value($one)];

        self::assertSame([$names[0], $names[0], $names[0]], $names);
    }

    public function testANameFromTheSettingsIsTakenAsItIs(): void
    {
        self::assertSame('00000000000000aa', $this->value($this->installation('00000000000000aa')));
        self::assertSame('', $this->stored(), 'Nothing is written while the settings name it.');
    }

    /** A value nobody could have made is no name, so the installation makes one. */
    public function testAValueThatIsNoNameIsReplaced(): void
    {
        self::assertTrue($this->settings()->upsertRaw(InstallationId::KEY, 'mine')->isSuccess());

        $name = $this->value($this->installation());

        self::assertTrue(InstallationId::isValid($name));
        self::assertSame($name, $this->stored());
    }

    private function value(InstallationId $installation): string
    {
        $value = $installation->value();
        self::assertTrue($value->isSuccess(), $value->getMessage());

        return $value->getValue();
    }

    private function stored(): string
    {
        $row = $this->settings()->getByKey(InstallationId::KEY)->getValue();

        return is_string($row['value'] ?? null) ? $row['value'] : '';
    }

    /** @param string $cached What the settings this process loaded say. */
    private function installation(string $cached = ''): InstallationId
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn($cached);

        return new InstallationId($config, $this->settings(), self::createStub(ResultHandler::class));
    }

    private function settings(): AppSettingsRepository
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1, 'bumped', LogLevel::Debug));

        return new AppSettingsRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $cache, self::createStub(ResultHandler::class));
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function migrate(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug));

        new SchemaMigrator(new SystemMonotonicClock(), $this->mainDatabase(), self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock())->migrate();
    }
}
