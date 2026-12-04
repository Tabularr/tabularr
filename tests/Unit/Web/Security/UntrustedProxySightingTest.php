<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\ClientAddress;
use App\Web\Security\UntrustedProxySighting;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/**
 * The observation behind a health check: a local peer relaying requests without being a trusted
 * proxy.
 */
final class UntrustedProxySightingTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('untrusted-proxy-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    public function testRecordsALocalPeerThatRelayedWithoutBeingTrusted(): void
    {
        $sighting = new UntrustedProxySighting($this->path, '100');

        $sighting->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));

        self::assertSame('172.18.0.5', $sighting->peerSeenByThisProcess());
    }

    public function testIgnoresAPlainRequestAndARemoteForger(): void
    {
        $sighting = new UntrustedProxySighting($this->path, '100');

        $sighting->record(new ClientAddress('192.168.1.20', '192.168.1.20'));
        $sighting->record(new ClientAddress('203.0.113.9', '203.0.113.9', true));

        self::assertFileDoesNotExist($this->path);
        self::assertNull($sighting->peerSeenByThisProcess());
    }

    public function testAnEarlierServerProcessDoesNotCount(): void
    {
        (new UntrustedProxySighting($this->path, '100'))->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));

        $afterRestart = new UntrustedProxySighting($this->path, '101');
        self::assertNull($afterRestart->peerSeenByThisProcess());

        $afterRestart->record(new ClientAddress('10.0.0.7', '10.0.0.7', true));
        self::assertSame('10.0.0.7', $afterRestart->peerSeenByThisProcess());
    }

    public function testKeepsTheFileWhileTheSamePeerRelays(): void
    {
        $sighting = new UntrustedProxySighting($this->path, '100');
        $sighting->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));
        touch($this->path, 1_000_000);
        clearstatcache();

        $sighting->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));
        clearstatcache();

        self::assertSame(1_000_000, filemtime($this->path));
    }

    public function testAnUnreadableFileIsNoSighting(): void
    {
        file_put_contents($this->path, 'not json');

        self::assertNull((new UntrustedProxySighting($this->path, '100'))->peerSeenByThisProcess());
    }
}
