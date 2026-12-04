<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\ServedPort;
use App\Core\Net\ThisMachineNames;
use App\Realtime\Mercure\MercureSettingsFactory;
use App\Web\Http\Request;
use App\Web\Security\ClientAddress;
use App\Web\Security\LoopbackRelay;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;

/**
 * The port the running server serves is the one its Caddyfile names, so a port edited in
 * config.json takes over only when the restart renders it.
 */
final class ServedPortTest extends TestCase
{
    use PinsATemporaryDataRoot;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
    }

    public function testTheCaddyfileTheServerRunsOnNamesThePort(): void
    {
        $this->render(7676);

        self::assertSame(7676, ServedPort::of(self::config(7677)));
    }

    public function testWithoutACaddyfileTheSettingIsThePort(): void
    {
        self::assertSame(7677, ServedPort::of(self::config(7677)));
    }

    public function testACaddyfileThatNamesNoPortLeavesTheSetting(): void
    {
        $this->write("{\n\tadmin off\n}\n");

        self::assertSame(7677, ServedPort::of(self::config(7677)));
    }

    /** A reload renders the Caddyfile again, and the next read names the new port. */
    public function testARenderedChangeIsReadAtOnce(): void
    {
        $this->render(7676);
        self::assertSame(7676, ServedPort::of(self::config(7677)));

        $this->render(7677);

        self::assertSame(7677, ServedPort::of(self::config(7677)));
    }

    /** A browser on this computer at the port the server still serves is no relay between the edit and the restart. */
    public function testTheRelayRuleJudgesByThePortTheServerServes(): void
    {
        $this->render(7676);
        $relay = new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['127.0.0.1']), self::config(7677), false);
        $loopback = ClientAddress::fromGlobals(['REMOTE_ADDR' => '127.0.0.1'], []);

        self::assertNull($relay->foreignHostOf(new Request('GET', '/', [], ['host' => 'localhost:7676']), $loopback));
        self::assertSame('localhost:7677', $relay->foreignHostOf(new Request('GET', '/', [], ['host' => 'localhost:7677']), $loopback));
    }

    /** Tabularr publishes live updates to the hub of the server that runs, which is the same site. */
    public function testLiveUpdatesGoToTheHubOfTheServerThatRuns(): void
    {
        $this->render(7676);
        $config = self::config(7677);
        $config->method('getMercureConfigDefaults')->willReturn(new \App\Config\Model\MercureConfigDefaults('', '', '', ''));
        putenv('MERCURE_HUB_URL');

        self::assertSame('http://127.0.0.1:7676/.well-known/mercure', (new MercureSettingsFactory($config))->create()->hubUrl);
    }

    private function render(int $port): void
    {
        $this->write("# Rendered from Caddyfile.template by:  php bin/render-caddyfile.php --write\n{\n\tadmin off\n}\n\n:{$port} {\n\troot * /app/web\n}\n");
    }

    private function write(string $text): void
    {
        $path = AppDataRoot::caddyfilePath();
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $text);
    }

    private static function config(int $port): Config&\PHPUnit\Framework\MockObject\Stub
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingInt')->willReturnCallback(static fn(string $key): int => $key === 'server.port' ? $port : 0);

        return $config;
    }
}
