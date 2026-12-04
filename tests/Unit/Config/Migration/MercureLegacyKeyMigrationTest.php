<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\MercureLegacyKeyMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Retiring `mercure_publisher_key` / `mercure_subscriber_key` from config.json.
 *
 * The behaviors worth pinning are the two that end badly if they regress: the keys must
 * actually leave the document (an unread key that stays forever is the dead weight the
 * retirement exists to remove), and a populated legacy key beside an EMPTY jwt twin must
 * hand its value over before it goes. Deleting the only copy there takes the hub down
 * silently, with the app signing with nothing while Caddy still expects that key.
 */
final class MercureLegacyKeyMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private LoggerInterface&Stub $logger;
    private string $configPath;
    /** @var list<string> */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->notices = [];
        $this->logger->method('notice')->willReturnCallback(function (string $message): void {
            $this->notices[] = $message;
        });
        $this->configPath = $this->createTemporaryDirectory('mercure-legacy-migration') . '/mercure-legacy-migration.json';
    }

    /** The ordinary upgrade: both spellings present and identical, so the drop is pure. */
    public function testBothRetiredKeysAreRemovedWhenTheJwtKeysAlreadyHoldTheValue(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'      => 'pub-secret',
            'mercure_publisher_jwt_key'  => 'pub-secret',
            'mercure_subscriber_key'     => 'sub-secret',
            'mercure_subscriber_jwt_key' => 'sub-secret',
        ]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());

        $globalConfig = $this->readGlobalConfig();
        self::assertArrayNotHasKey('mercure_publisher_key', $globalConfig);
        self::assertArrayNotHasKey('mercure_subscriber_key', $globalConfig);
        self::assertSame('pub-secret', $globalConfig['mercure_publisher_jwt_key']);
        self::assertSame('sub-secret', $globalConfig['mercure_subscriber_jwt_key']);
        self::assertSame('/tmp/trash', $globalConfig['trash_dir'], 'the rest of global_config must survive');
        self::assertSame([], $this->notices, 'nothing moved, so nothing to announce');
    }

    /**
 * The case that would take a live hub down. An install whose keys were minted by
 * hand before the jwt spelling existed carries the value in the legacy key only. So
 * the jwt key inherits it before the delete, and the move is said out loud.
 */
    public function testAnEmptyJwtKeyInheritsTheLegacyValueBeforeTheDelete(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'      => 'hand-minted-pub',
            'mercure_publisher_jwt_key'  => '',
            'mercure_subscriber_key'     => 'hand-minted-sub',
            'mercure_subscriber_jwt_key' => '',
        ]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());

        $globalConfig = $this->readGlobalConfig();
        self::assertSame('hand-minted-pub', $globalConfig['mercure_publisher_jwt_key']);
        self::assertSame('hand-minted-sub', $globalConfig['mercure_subscriber_jwt_key']);
        self::assertArrayNotHasKey('mercure_publisher_key', $globalConfig);
        self::assertArrayNotHasKey('mercure_subscriber_key', $globalConfig);

        self::assertCount(2, $this->notices);
        foreach ($this->notices as $notice) {
            self::assertStringNotContainsString('hand-minted', $notice, 'a secret must never reach the log');
        }
    }

    /**
 * A whitespace-only jwt key is empty by the same `trim()` test every other reader of
 * these keys applies. It must inherit, not be treated as already populated.
 */
    public function testAWhitespaceOnlyJwtKeyCountsAsEmptyAndInherits(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'     => 'hand-minted-pub',
            'mercure_publisher_jwt_key' => '   ',
        ]);

        self::assertTrue($this->migration()->run()->isSuccess());

        self::assertSame('hand-minted-pub', $this->readGlobalConfig()['mercure_publisher_jwt_key']);
    }

    /** A populated jwt key always wins: the retired twin never overwrites the live owner. */
    public function testAPopulatedJwtKeyIsNeverOverwrittenByTheRetiredTwin(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'     => 'stale-value',
            'mercure_publisher_jwt_key' => 'the-live-key',
        ]);

        self::assertTrue($this->migration()->run()->isSuccess());

        $globalConfig = $this->readGlobalConfig();
        self::assertSame('the-live-key', $globalConfig['mercure_publisher_jwt_key']);
        self::assertArrayNotHasKey('mercure_publisher_key', $globalConfig);
        self::assertSame([], $this->notices);
    }

    /**
     * The empty string the shipped template seeded is exactly what has to go, and
     * `isset()` would call it absent. So it must be removed without minting anything.
 */
    public function testAnEmptyRetiredKeyIsRemovedWithoutTouchingItsJwtTwin(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'     => '',
            'mercure_publisher_jwt_key' => 'the-live-key',
        ]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());

        $globalConfig = $this->readGlobalConfig();
        self::assertArrayNotHasKey('mercure_publisher_key', $globalConfig);
        self::assertSame('the-live-key', $globalConfig['mercure_publisher_jwt_key']);
    }

    /**
 * The key's own presence is the marker, so a clean document must be a pure read: no
 * write, and. The part that matters on a FrankenPHP box. No `schema_version` /
 * cache-bump churn on every single boot.
 */
    public function testACleanDocumentIsNotRewritten(): void
    {
        $this->writeDocument([
            'mercure_publisher_jwt_key'  => 'pub-secret',
            'mercure_subscriber_jwt_key' => 'sub-secret',
        ]);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /** Idempotent: the second boot after the retirement finds nothing and writes nothing. */
    public function testASecondRunIsANoOp(): void
    {
        $this->writeDocument([
            'mercure_publisher_key'     => 'pub-secret',
            'mercure_publisher_jwt_key' => 'pub-secret',
        ]);

        self::assertSame(1, $this->migration()->run()->getValue());
        $afterFirst = (string) file_get_contents($this->configPath);

        self::assertSame(0, $this->migration()->run()->getValue());
        self::assertSame($afterFirst, (string) file_get_contents($this->configPath));
    }

    /**
 * A document with no `global_config` at all. A hand-trimmed config.json, or one a
 * failed write left half-formed. There is nothing to retire, so it must read as clean
 * and touch nothing: opening `mutate()` here would write a `global_config` section and
 * a `schema_version` into a file the user did not ask this class to reshape.
 */
    public function testADocumentWithNoGlobalConfigSectionIsLeftAlone(): void
    {
        $this->writeRawDocument(['schema_version' => 3, 'connections' => [], 'libraries' => []]);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /**
 * The same, for a `global_config` that is present but not an array. `hasRetiredKey()`
 * asks `is_array()` before indexing for exactly this: a scalar there must be reported
 * as "nothing to retire", not crash the boot on an array offset.
 */
    public function testANonArrayGlobalConfigIsLeftAlone(): void
    {
        $this->writeRawDocument(['schema_version' => 3, 'global_config' => 'not-an-array']);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /** An unreadable document travels as a failure. It is not "already clean". */
    public function testAnUnreadableDocumentIsAFailure(): void
    {
        file_put_contents($this->configPath, '{ not json');

        $result = $this->migration()->run();

        self::assertTrue($result->isFailure());
    }

    // helpers

    /** @param array<string, mixed> $globalConfig */
    private function writeDocument(array $globalConfig): void
    {
        $this->writeRawDocument([
            'schema_version' => 3,
            'global_config'  => array_merge(['trash_dir' => '/tmp/trash'], $globalConfig),
            'connections'    => [],
            'libraries'      => [],
        ]);
    }

    /** The whole document, for the cases that are about its shape rather than its keys. */
    private function writeRawDocument(mixed $document): void
    {
        file_put_contents($this->configPath, (string) json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function readGlobalConfig(): array
    {
        $result = (new ConfigDocumentLoader())->load($this->configPath);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $document = $result->getValue();
        self::assertArrayHasKey('global_config', $document);
        self::assertIsArray($document['global_config']);
        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $document['global_config'];

        return $globalConfig;
    }

    private function migration(): MercureLegacyKeyMigration
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        return new MercureLegacyKeyMigration(
            new ConfigJsonStore(
                new ConfigDocumentLoader(),
                new ConfigNormalizer(),
                $versionedCache,
                $resultHandler,
            ),
            new ConfigDocumentLoader(),
            $config,
            $resultHandler,
            $this->logger,
        );
    }
}
