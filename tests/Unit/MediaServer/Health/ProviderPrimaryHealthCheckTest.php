<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Health;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Health\HealthSeverity;
use App\MediaServer\Health\ProviderPrimaryHealthCheck;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * Settings, Status warns while a library's agent has Tabularr as its primary provider, one warning
 * for each connection, and is quiet once no library has. The titles come from what the last reading
 * of the server kept, because a check may not call a server. ProviderPrimaryLibrariesTest follows a
 * library there and back through the readings.
 */
final class ProviderPrimaryHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testItIsQuietWhileNoLibraryHasTabularrAsItsPrimaryProvider(): void
    {
        self::assertSame([], $this->check([])->issues());
        self::assertSame([], $this->check(['plex_gone' => ['TV']])->issues(), 'A connection that is gone or turned off is not warned about.');
    }

    public function testItWarnsAboutEachConnectionWithSuchALibrary(): void
    {
        $issues = $this->check(['plex_main' => ['Series TV-MAIN']])->issues();

        self::assertCount(1, $issues);
        self::assertSame('mediaserver.provider_primary.plex_main', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Series TV-MAIN on Attic has Tabularr as its primary provider', $issues[0]->title);
        self::assertStringStartsWith('The agent of Series TV-MAIN on Attic has Tabularr as its primary provider', $issues[0]->message);
        self::assertFalse($issues[0]->dismissable, 'It clears only when the library is moved back.');
        self::assertSame('/help/guides/connections/tabularr-metadata-provider#how-agents-work', $issues[0]->actionUrl);
        self::assertSame('Read About Agents', $issues[0]->actionLabel);
        self::assertSame('Series TV-MAIN', $issues[0]->fingerprint);
    }

    public function testSeveralLibrariesOfOneServerAreOneWarning(): void
    {
        $issues = $this->check(['plex_main' => ['A', 'B']])->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 libraries on Attic have Tabularr as their primary provider', $issues[0]->title);
        self::assertSame('A,B', $issues[0]->fingerprint, 'A third library makes it a new warning.');
    }

    /** A record of the libraries that did not read keeps Settings, Status from saying that no problem was detected. */
    public function testARecordThatDidNotReadIsNotChecked(): void
    {
        self::assertNotChecked($this->check(null)->issues(), ProviderPrimaryHealthCheck::KEY);
    }

    /** @param array<string, list<string>>|null $held */
    private function check(?array $held): ProviderPrimaryHealthCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([new Connection('plex_main', 'Attic', 'plex', true, 'localhost', 32400, false, '', 'key', '')]);
        $libraries = self::createStub(ProviderPrimaryLibraries::class);
        $libraries->method('heldIfRead')->willReturn($held);

        return new ProviderPrimaryHealthCheck($registry, $libraries);
    }
}
