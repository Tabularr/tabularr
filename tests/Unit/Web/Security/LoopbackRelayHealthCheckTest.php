<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Web\Security\LoopbackRelayHealthCheck;
use App\Web\Security\LoopbackRelaySighting;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/** The Status row for a relay on this computer, and the sighting file behind it. */
final class LoopbackRelayHealthCheckTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('loopback-relay-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    public function testSaysNothingWithoutASighting(): void
    {
        self::assertSame([], (new LoopbackRelayHealthCheck($this->sighting('100')))->issues());
    }

    public function testNamesTheHostAndTheWayOut(): void
    {
        $this->sighting('100')->record('192.168.1.56:8090');

        $issues = (new LoopbackRelayHealthCheck($this->sighting('100')))->issues();

        self::assertCount(1, $issues);
        self::assertSame(LoopbackRelayHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A relay on this computer lets visitors in as local', $issues[0]->title);
        self::assertSame(
            'A visit from this computer itself asked for 192.168.1.56:8090, which is not the address and port a browser here uses to reach Tabularr.'
            . ' A relay such as socat, ssh -R, or a port forward does this. Remove it, or put a reverse proxy that sends X-Forwarded-For'
            . NameMark::fromStars(' in its place and list it in *Trusted Proxies*.'),
            $issues[0]->message,
        );
        self::assertSame('/settings/security#security-access-policy', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('192.168.1.56:8090', $issues[0]->fingerprint);
    }

    public function testARestartClearsTheRow(): void
    {
        $this->sighting('100')->record('192.168.1.56:8090');

        self::assertSame([], (new LoopbackRelayHealthCheck($this->sighting('101')))->issues());
    }

    public function testTheLatestHostReplacesTheEarlierOne(): void
    {
        $this->sighting('100')->record('192.168.1.56:8090');
        $this->sighting('100')->record('vps.example.net:7676');

        self::assertSame('vps.example.net:7676', $this->sighting('100')->hostSeenByThisProcess());
    }

    public function testAnEmptyHostIsNotRecorded(): void
    {
        $this->sighting('100')->record('');

        self::assertNull($this->sighting('100')->hostSeenByThisProcess());
        self::assertFileDoesNotExist($this->path);
    }

    private function sighting(string $launch): LoopbackRelaySighting
    {
        return new LoopbackRelaySighting($this->path, $launch);
    }
}
