<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\IconCacheStore;
use App\Web\Services\IconCatalogHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The row is the only place the user learns that the icon they picked is not the one on
 * their rows. The row itself falls back silently, which is the right thing for the row and
 * says nothing, so a check that stays quiet here leaves the fallback unexplained.
 */
final class IconCatalogHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataDir;
    private IconCacheStore $store;
    private IconCatalogHealthCheck $check;

    protected function setUp(): void
    {
        $this->dataDir = $this->createTemporaryDirectory('iconhealth');

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->dataDir);
        $config->method('getDbDir')->willReturn($this->dataDir);

        $this->store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        $this->check = new IconCatalogHealthCheck($this->store);
    }

    /**
     * Most installs never pick a catalog icon, and a permanent warning about a network
     * they have no use for teaches an owner to ignore the status page. The condition is
     * that a page asked for an icon and got nothing.
     */
    public function testAnInstallThatNeverMissedAnIconIsToldNothing(): void
    {
        self::assertSame([], $this->check->issues());
    }

    public function testAnUndeliveredIconRaisesOneWarning(): void
    {
        $this->store->markIconUndelivered();

        $issues = $this->check->issues();

        self::assertCount(1, $issues);
        self::assertSame('icons.undelivered', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertTrue($issues[0]->hasAction());
    }

    /**
     * The message names what the user is looking at. Someone who has not read this list
     * sees a row wearing the wrong icon and has no way to connect that to the network.
     */
    public function testTheMessageNamesTheFallbackTheUserIsSeeing(): void
    {
        $this->store->markIconUndelivered();

        $issues = $this->check->issues();

        self::assertSame(
            'A style names an icon Tabularr has never downloaded and cannot reach, so rows matching that style show the file-type icon in'
            . ' the Filename column and no icon in other columns. Give Tabularr access to the internet, or pick a Font Awesome icon in the'
            . ' style, which needs none.',
            $issues[0]->message,
        );
    }

    /**
     * It outlives the host marker, which is 2 minutes and is about how long a catalog is
     * left alone. A row that cleared while the user was still on the page would report the
     * thing they can see as fixed.
     */
    public function testTheRowOutlivesTheHostMarker(): void
    {
        $this->store->markIconUndelivered();
        $this->age(SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS + 60);

        self::assertCount(1, $this->check->issues());
    }

    /** Nothing clears the marker, so the row goes by ageing out and by nothing else. */
    public function testTheRowClearsOnceTheMarkerAgesOut(): void
    {
        $this->store->markIconUndelivered();
        $this->age(SettingsRegistry::ICON_UNDELIVERED_TTL_SECONDS + 60);

        self::assertSame([], $this->check->issues());
    }

    /**
     * A check runs on the request path behind the topbar badge and may not be the thing
     * that needs debugging. With nowhere to write there is no marker, and no marker is no
     * issue rather than an error about the cache directory.
     */
    public function testNoWritableLocationIsQuietRatherThanAFault(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('');
        $config->method('getDbDir')->willReturn('');
        $store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        $store->markIconUndelivered();

        self::assertSame([], (new IconCatalogHealthCheck($store))->issues());
    }

    private function age(int $seconds): void
    {
        $path = $this->dataDir . '/cache/icons/undelivered.marker';
        self::assertFileExists($path);
        touch($path, time() - $seconds);
        clearstatcache(true, $path);
    }
}
