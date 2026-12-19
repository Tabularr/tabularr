<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaServer\Health\ProviderPrimaryHealthCheck;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The libraries whose agent has Tabularr as its primary provider: kept on the connection when a
 * reading of the server finds them, said once on the Events page, warned about on Settings, Status
 * until the library is moved back, and said again when it is.
 */
final class ProviderPrimaryLibrariesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ?MainDatabase $mainDatabase = null;

    private SpyLogger $logger;

    /** @var list<string> what the server answers */
    private array $onTheServer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dir = $this->createTemporaryDirectory('provider-primary');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $quiet = self::createStub(LoggerInterface::class);
        $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, $quiet);
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug));
        (new SchemaMigrator(new SystemMonotonicClock(), $this->mainDatabase, $quiet, new RuntimeDatabase($quiet, $dir), $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $this->mainDatabase->getDb()->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, created_at)
                           VALUES (10, 'plex_main', 'Attic', 'plex', 1, 'localhost', 32400, 0, '', '', '', '2026-07-10 00:00:00')");
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
        parent::tearDown();
    }

    public function testALibraryWithTabularrFirstIsWarnedAboutUntilItIsMovedBack(): void
    {
        self::assertSame([], $this->check()->issues());

        $this->onTheServer = ['Series TV-MAIN'];
        self::assertSame(['Series TV-MAIN'], $this->libraries()->read($this->connection())->getValue());
        $issues = $this->check()->issues();
        self::assertCount(1, $issues);
        self::assertSame([HealthSeverity::Warning, 'Series TV-MAIN on Attic has Tabularr as its primary provider', false], [$issues[0]->severity, $issues[0]->title, $issues[0]->dismissable]);
        self::assertStringStartsWith("The agent of Series TV-MAIN on Attic has Tabularr as its primary provider, so Plex matched every item in it again under Tabularr's IDs. Until the library is moved back, chosen posters and the IMDb, TMDB, and TVDB IDs are gone,", $issues[0]->message);
        self::assertStringEndsWith('set Agent to Plex Series, or to Plex Movie for a library of movies, or to the agent Tabularr Metadata Provider (TV Shows) or Tabularr Metadata Provider (Movies) that Add to Plex made, which has one of them as its primary provider.', $issues[0]->message);
        self::assertSame([$issues[0]->message], $this->said(LogLevel::Warning), 'The Events page gets one row.');
        self::assertSame('/help/guides/connections/tabularr-metadata-provider#how-agents-work', $issues[0]->actionUrl, 'Status links the guide where Tabularr shows it.');
        self::assertStringContainsString("\n## How agents work\n", (string) file_get_contents(dirname(__DIR__, 4) . '/site/content/guides/connections/tabularr-metadata-provider.md'));

        self::assertTrue($this->libraries()->read($this->connection())->isSuccess());
        self::assertCount(1, $this->said(LogLevel::Warning), 'A second reading says it no second time.');

        $this->onTheServer = [];
        self::assertTrue($this->libraries()->read($this->connection())->isSuccess());
        self::assertSame([], $this->check()->issues());
        self::assertSame([NameMark::fromStars('Series TV-MAIN on Attic no longer has Tabularr as its primary provider, so *Restore Watch History* can run.')], $this->said(LogLevel::Info));
    }

    public function testSeveralLibrariesAreOneWarning(): void
    {
        $this->libraries()->record($this->connection(), ['A', 'B']);

        $issues = $this->check()->issues();
        self::assertSame('2 libraries on Attic have Tabularr as their primary provider', $issues[0]->title);
        self::assertStringStartsWith('The agent of A and B on Attic has Tabularr as its primary provider, so Plex matched every item in them again', $issues[0]->message);
        self::assertCount(2, $this->said(LogLevel::Warning), 'Each library is its own row on the Events page.');
    }

    /** @return list<string> */
    private function said(LogLevel $level): array
    {
        return array_values(array_map(
            static fn(array $entry): string => is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'],
            array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === $level && is_string($entry['category']) && str_contains($entry['category'], 'ProviderPrimary')),
        ));
    }

    private function libraries(): ProviderPrimaryLibraries
    {
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);
        $setup->method('providerPrimary')->willReturnCallback(fn(): Result => Result::successWithArray($this->onTheServer));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$this->connection()]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://plex');
        self::assertNotNull($this->mainDatabase);
        $quiet = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $repository = new ConnectionRepository($this->mainDatabase, $factory, $quiet, new MediaServerSweepRepository($this->mainDatabase, $factory, $quiet), new ConnectionDataClearRepository($this->mainDatabase, $quiet, $factory));

        return new ProviderPrimaryLibraries($registry, $repository, new MediaServerProviderSetups(['plex' => $setup]), new ResultHandler($this->logger));
    }

    private function check(): ProviderPrimaryHealthCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$this->connection()]);

        return new ProviderPrimaryHealthCheck($registry, $this->libraries());
    }

    private function connection(): Connection
    {
        return new Connection('plex_main', 'Attic', 'plex', true, 'localhost', 32400, false, '', 'key', '');
    }
}
