<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * A mapping resolves to the one connection it names, never to every connection of its type.
 *
 * Two Sonarr connections stand in for two instances whose tag ids collide, so a resolver that
 * widened a mapping to its type would hand the drainer both.
 */
final class RemoteTagConnectionResolverTest extends TestCase
{
    /** Resolved requests carry a normalized type, a trimmed credential and the path mappings. */
    public function testRequestsNormalizeTheTypeAndTrimTheCredential(): void
    {
        $connection = new Connection(
            id: 'sonarr-main',
            name: 'Sonarr Main',
            type: 'SONARR',
            enabled: true,
            address: 'localhost',
            port: 8989,
            ssl: false,
            baseUrl: '',
            apiKey: '  secret  ',
            webUrl: '',
            pathMappings: [['remote' => '/tv', 'local' => '/media']],
        );
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$connection]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://example.test');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $resolver = new RemoteTagConnectionResolver($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $registry);
        $target = $resolver->forMapping(1);
        self::assertInstanceOf(RemoteTagConnection::class, $target);
        self::assertSame(
            ['sonarr', 'sonarr', 'secret', [['remote' => '/tv', 'local' => '/media']]],
            [$target->provider, $target->type, $target->credential, $target->pathMappings],
        );
    }

    /** A changed key or a disabled connection shows on the next call of the same instance. */
    public function testEachCallReadsTheConnectionAsItIsNow(): void
    {
        $record = static fn(string $key, bool $enabled): Connection => new Connection(
            id: 'sonarr-main',
            name: 'Sonarr Main',
            type: 'sonarr',
            enabled: $enabled,
            address: 'localhost',
            port: 8989,
            ssl: false,
            baseUrl: '',
            apiKey: $key,
            webUrl: '',
        );
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturnOnConsecutiveCalls(
            [$record('old', true)],
            [$record('new', true)],
            [$record('new', false)],
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://example.test');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $resolver = new RemoteTagConnectionResolver($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $registry);

        $first = $resolver->forMapping(1);
        $second = $resolver->forMapping(1);
        $third = $resolver->forMapping(1);

        self::assertSame(['old', 'new', null], [$first?->credential, $second?->credential, $third]);
    }

    /** A usable record still needs a nonempty request URL and trimmed credential. */
    public function testEmptyRequestUrlOrTrimmedCredentialResolvesToNothing(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        foreach ([['', 'test'], ['http://example.test', '   ']] as [$url, $key]) {
            $connection = new Connection(
                id: 'sonarr-main',
                name: 'Sonarr Main',
                type: 'sonarr',
                enabled: true,
                address: 'localhost',
                port: 8989,
                ssl: false,
                baseUrl: '',
                apiKey: $key,
                webUrl: '',
            );
            $registry = self::createStub(ConnectionRegistry::class);
            $registry->method('getConnections')->willReturn([$connection]);
            $registry->method('buildConnectionBaseUrl')->willReturn($url);
            $resolver = new RemoteTagConnectionResolver($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $registry);
            self::assertNull($resolver->forMapping(1));
        }
    }

    private SqliteConnection $db;

    private RemoteTagConnectionResolver $resolver;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec(
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT NOT NULL, deleted_at TEXT)',
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, deleted_at) VALUES
                (1, 'sonarr-main', NULL), (2, 'sonarr-kids', NULL), (3, 'sonarr-old', '2026-01-01 00:00:00'),
                (4, 'sonarr-off', NULL)",
        ));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->resolver = new RemoteTagConnectionResolver(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            StubConnectionRegistry::of([
                self::sonarr('sonarr-main', 'Sonarr Main'),
                self::sonarr('sonarr-kids', 'Sonarr Kids'),
                self::sonarr('sonarr-old', 'Sonarr Old'),
                self::sonarr('sonarr-off', 'Sonarr Off', enabled: false),
            ]),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAMappingResolvesToExactlyTheConnectionItNames(): void
    {
        $first = $this->resolver->forMapping(1);
        $second = $this->resolver->forMapping(2);

        self::assertInstanceOf(RemoteTagConnection::class, $first);
        self::assertInstanceOf(RemoteTagConnection::class, $second);
        self::assertSame([1, 'Sonarr Main', 'sonarr', 'sonarr'], [$first->connectionId, $first->name, $first->provider, $first->type]);
        self::assertSame([2, 'Sonarr Kids'], [$second->connectionId, $second->name]);
    }

    public function testAConnectionThatIsGoneDeletedOrDisabledResolvesToNothing(): void
    {
        self::assertNull($this->resolver->forMapping(0));
        self::assertNull($this->resolver->forMapping(9));
        self::assertNull($this->resolver->forMapping(3));
        self::assertNull($this->resolver->forMapping(4));
    }

    private static function sonarr(string $id, string $name, bool $enabled = true): Connection
    {
        return new Connection(
            id: $id,
            name: $name,
            type: 'sonarr',
            enabled: $enabled,
            address: 'localhost',
            port: 8989,
            ssl: false,
            baseUrl: '',
            apiKey: 'test',
            webUrl: '',
        );
    }
}
