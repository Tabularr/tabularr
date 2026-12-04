<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Core\Net\ThisMachineNames;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\Web\PlexProvider\PlexProviderHostAddresses;
use App\Web\PlexProvider\PlexProviderHostLookupDuty;
use App\Web\PlexProvider\PlexProviderServers;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The background runner's lookups of the host names Plex connections name: once a minute, a new name
 * at once, nothing while the provider is off, and no lookup of an address or of this machine.
 */
final class PlexProviderHostLookupDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private SettableMonotonicClock $clock;

    private bool $on = true;

    /** @var list<string> */
    private array $asked = [];

    /** @var array<string, list<string>> */
    private array $names = ['attic.lan' => ['192.168.1.20'], 'den.lan' => ['192.168.1.30']];

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('plex-provider-lookup');
        $this->clock = new SettableMonotonicClock();
        $this->connections = [
            new Connection('attic-plex', 'Attic', 'plex', true, 'Attic.LAN.', 32400, false, '', 'key', ''),
            new Connection('here-plex', 'Here', 'plex', true, 'localhost', 32400, false, '', 'key', ''),
            new Connection('host-plex', 'Host', 'plex', true, 'tabularr-host', 32400, false, '', 'key', ''),
            new Connection('ip-plex', 'IP', 'plex', true, '192.168.1.50', 32400, false, '', 'key', ''),
        ];
    }


    public function testItLooksUpOnlyTheNamesThatNeedALookup(): void
    {
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['attic.lan'], $this->asked);
        self::assertSame(['attic.lan' => ['192.168.1.20']], $this->store()->hosts());
    }

    public function testItLooksEveryNameUpAgainOnceAMinute(): void
    {
        $duty = $this->duty();
        self::tick($duty);
        self::assertSame(5, $duty->secondsUntilNextTick());

        $this->clock->advance(5.0);
        self::tick($duty);
        self::assertSame(['attic.lan'], $this->asked, 'Within the minute nothing is looked up again.');

        $this->names['attic.lan'] = ['192.168.1.99'];
        $this->clock->advance(55.0);
        self::tick($duty);
        self::assertSame(['attic.lan', 'attic.lan'], $this->asked);
        self::assertSame(['192.168.1.99'], $this->store()->addresses('attic.lan'));
    }

    /** A connection saved a moment ago is looked up at the next pass, and a removed one leaves the file. */
    public function testANewNameIsLookedUpAtTheNextPassAndAGoneOneLeaves(): void
    {
        $duty = $this->duty();
        self::tick($duty);

        $this->connections[] = new Connection('den-plex', 'Den', 'plex', true, 'den.lan', 32400, false, '', 'key', '');
        $this->clock->advance(5.0);
        self::tick($duty);
        self::assertSame(['attic.lan', 'den.lan'], $this->asked, 'Only the new name is looked up.');
        self::assertSame(['attic.lan' => ['192.168.1.20'], 'den.lan' => ['192.168.1.30']], $this->store()->hosts());

        array_shift($this->connections);
        $this->clock->advance(5.0);
        self::tick($duty);
        self::assertSame(['attic.lan', 'den.lan'], $this->asked);
        self::assertSame(['den.lan' => ['192.168.1.30']], $this->store()->hosts());
    }

    public function testNothingIsLookedUpWhileTheProviderIsOff(): void
    {
        $this->on = false;
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame([], $this->asked);
        self::assertFileDoesNotExist($this->dir . '/' . PlexProviderHostAddresses::FILE_NAME);
    }

    public function testANameNoLookupAnswersHasNoAddresses(): void
    {
        $this->names = [];
        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(['attic.lan' => []], $this->store()->hosts());
    }

    private function duty(): PlexProviderHostLookupDuty
    {
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(fn(): bool => $this->on);

        return new PlexProviderHostLookupDuty(
            new PlexProviderServers(StubConnectionRegistry::ofCallback(fn(): array => $this->connections), new MediaServerProviderSetups(['plex' => $setup])),
            $this->store(),
            new ThisMachineNames($this->clock, static fn(): array => ['tabularr-host', '192.168.1.40']),
            $config,
            $this->clock,
            function (string $host): array {
                $this->asked[] = $host;

                return $this->names[$host] ?? [];
            },
        );
    }

    /** One pass, which may or may not have work to do, and never fails here. */
    private static function tick(PlexProviderHostLookupDuty $duty): void
    {
        $result = $duty->tick();
        self::assertFalse($result->isFailure(), $result->getMessage());
    }

    private function store(): PlexProviderHostAddresses
    {
        return new PlexProviderHostAddresses($this->dir . '/' . PlexProviderHostAddresses::FILE_NAME, $this->clock);
    }
}
