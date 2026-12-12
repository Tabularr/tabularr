<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\OtherWriters\Health;

use App\Connections\Registry\Connection;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\SettingsPath;
use App\Nfo\OtherWriters\Health\NfoOtherWriterHealthCheck;
use App\Nfo\OtherWriters\NfoConnectionWriting;
use App\Nfo\OtherWriters\NfoOtherWriterStatus;
use App\Nfo\OtherWriters\NfoOtherWriting;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/** The warning for services that write NFO files where Tabularr does. */
final class NfoOtherWriterHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testEachMediaManagerIsNamedWithWhatTurnsItOff(): void
    {
        $issues = $this->check('sonarr-4k', 'radarr-1')->issues();

        self::assertCount(1, $issues);
        self::assertSame(NfoOtherWriterHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('2 services write NFO files too', $issues[0]->title);
        self::assertStringContainsString('Turn Kodi (XBMC) / Emby off in Sonarr under ' . SettingsPath::Metadata->value, $issues[0]->message);
        self::assertStringContainsString('leave its titles to Radarr.', $issues[0]->message);
        self::assertSame('radarr-1,sonarr-4k', $issues[0]->fingerprint, 'Another one is another warning.');
        self::assertTrue($issues[0]->dismissable);
        self::assertTrue($issues[0]->hasAction());
    }

    public function testOneIsNamedInTheTitle(): void
    {
        self::assertSame('Sonarr-4k writes NFO files too', $this->check('sonarr-4k')->issues()[0]->title);
    }

    public function testAMediaServersLibrariesAreNamed(): void
    {
        $status = self::createStub(NfoOtherWriterStatus::class);
        $status->method('knownIfRead')->willReturn([new NfoConnectionWriting(
            new Connection('jellyfin-1', 'Attic', 'jellyfin', true, '127.0.0.1', 1, false, '', '', ''),
            [new NfoOtherWriting('TV Shows', ['/tv']), new NfoOtherWriting('Movies', ['/movies'])],
        )]);

        $issue = new NfoOtherWriterHealthCheck($status)->issues()[0];
        self::assertSame('Attic writes NFO files too', $issue->title);
        self::assertSame("Attic saves NFO files in TV Shows and Movies. Its file replaces Tabularr's, which then leaves it alone. Clear Nfo under Metadata savers of those libraries there.", $issue->message);
    }

    public function testQuietWhileNoneWritesThem(): void
    {
        self::assertSame([], $this->check()->issues());
    }

    /** A record that did not read keeps Settings, Status from saying that no problem was detected. */
    public function testARecordThatDidNotReadIsNotChecked(): void
    {
        $status = self::createStub(NfoOtherWriterStatus::class);
        $status->method('knownIfRead')->willReturn(null);

        self::assertNotChecked(new NfoOtherWriterHealthCheck($status)->issues(), NfoOtherWriterHealthCheck::KEY);
    }

    private function check(string ...$keys): NfoOtherWriterHealthCheck
    {
        $status = self::createStub(NfoOtherWriterStatus::class);
        $status->method('knownIfRead')->willReturn(array_map(static fn(string $key): NfoConnectionWriting => new NfoConnectionWriting(new Connection($key, ucfirst($key), strstr($key, '-', true) ?: $key, true, '127.0.0.1', 1, false, '', '', ''), [new NfoOtherWriting()]), array_values($keys)));

        return new NfoOtherWriterHealthCheck($status);
    }
}
