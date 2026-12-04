<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Web\PlexProvider\PlexProviderHostAddresses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The file in which the background runner keeps the addresses of the Plex connections' host names,
 * which a request to the provider reads instead of asking the resolver.
 */
final class PlexProviderHostAddressesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('plex-provider-hosts');
        $this->clock = new SettableMonotonicClock();
    }


    public function testANameTheRunnerHasNotLookedUpHasNoAddresses(): void
    {
        $store = $this->store();

        self::assertSame([], $store->addresses('attic.lan'));
        self::assertSame([], $store->hosts());
    }

    public function testWhatTheRunnerWroteIsWhatARequestReads(): void
    {
        $runner = $this->store();
        self::assertTrue($runner->write(['attic.lan' => ['192.168.1.20'], 'den.lan' => ['192.168.1.30', '192.168.1.31']]));

        $request = $this->store();
        self::assertSame(['192.168.1.20'], $request->addresses('attic.lan'));
        self::assertSame(['192.168.1.30', '192.168.1.31'], $request->addresses('den.lan'));
        self::assertSame([], $request->addresses('cellar.lan'));
    }

    /** A flood of requests reads the file once every five seconds, and a write is seen after that. */
    public function testTheFileIsReadAgainOnlyAfterFiveSeconds(): void
    {
        $runner = $this->store();
        $request = $this->store();
        $runner->write(['attic.lan' => ['192.168.1.20']]);
        self::assertSame(['192.168.1.20'], $request->addresses('attic.lan'));

        $runner->write(['attic.lan' => ['192.168.1.99']]);
        $this->clock->advance(4.0);
        self::assertSame(['192.168.1.20'], $request->addresses('attic.lan'));
        $this->clock->advance(1.0);
        self::assertSame(['192.168.1.99'], $request->addresses('attic.lan'));
    }

    /** A shorter list replaces a longer one whole, so no name a connection dropped stays behind. */
    public function testAWriteReplacesWhatTheFileHeld(): void
    {
        $store = $this->store();
        $store->write(['a-very-long-host-name-of-a-plex.example.lan' => ['192.168.1.20', '192.168.1.21', '192.168.1.22']]);
        $store->write(['b.lan' => ['10.0.0.2']]);

        self::assertSame(['b.lan' => ['10.0.0.2']], $store->hosts());
        $store->write([]);
        self::assertSame([], $store->hosts());
    }

    public function testAFileThatIsNoJsonHoldsNoAddresses(): void
    {
        @mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/' . PlexProviderHostAddresses::FILE_NAME, '{"attic.lan": ["192.168');

        self::assertSame([], $this->store()->addresses('attic.lan'));
    }

    /**
     * A name with only IPv6 addresses has them, because a Plex reached by such a name would
     * otherwise never count as its connection, and a failed answer of either kind adds none.
     */
    public function testALookUpKeepsTheIpv6AddressesOfTheAaaaRecords(): void
    {
        $aaaa = [
            ['host' => 'plex.example', 'type' => 'AAAA', 'ipv6' => '2001:db8::7'],
            ['host' => 'plex.example', 'type' => 'AAAA', 'ipv6' => '2001:db8::7'],
            ['host' => 'plex.example', 'type' => 'AAAA', 'ipv6' => 'not an address'],
            'not a record',
        ];

        self::assertSame(['2001:db8::7'], PlexProviderHostAddresses::merged(false, $aaaa));
        self::assertSame(['192.0.2.4', '2001:db8::7'], PlexProviderHostAddresses::merged(['192.0.2.4'], $aaaa));
        self::assertSame(['192.0.2.4'], PlexProviderHostAddresses::merged(['192.0.2.4'], false));
        self::assertSame([], PlexProviderHostAddresses::merged(false, false));
    }

    private function store(): PlexProviderHostAddresses
    {
        return new PlexProviderHostAddresses($this->dir . '/' . PlexProviderHostAddresses::FILE_NAME, $this->clock);
    }
}
