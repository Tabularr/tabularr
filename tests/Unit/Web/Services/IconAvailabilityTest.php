<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\IconCacheStore;
use App\Web\Services\IconAvailability;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A CSS mask that cannot load paints nothing and raises no event, so the row shows a gap
 * and the page never finds out. This is the only place that can know, and what it answers
 * decides whether a mask is emitted at all.
 */
final class IconAvailabilityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ICONIFY_HOST = 'api.iconify.design';
    private const string SELFHST_HOST = 'cdn.jsdelivr.net';
    private const int UNDELIVERED_TTL = SettingsRegistry::ICON_UNDELIVERED_TTL_SECONDS;

    private IconCacheStore $store;
    private IconAvailability $availability;

    protected function setUp(): void
    {
        $dataDir = $this->createTemporaryDirectory('iconavail');

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dataDir);
        $config->method('getDbDir')->willReturn($dataDir);

        $this->store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        $this->availability = new IconAvailability($this->store);
    }

    /**
     * An icon nothing is recorded about draws, because the browser is about to fetch it
     * and the ordinary case is that it arrives. Answering no here would blank the first
     * render of every icon a user picks.
     */
    public function testAnUnknownIconDrawsOnAReachableCatalog(): void
    {
        self::assertTrue($this->availability->iconifyWillDraw('mdi', 'rocket'));
        self::assertTrue($this->availability->selfhstWillDraw('sonarr'));
    }

    /**
     * This is the case measured on the offline lab guest: an icon fetched while the
     * machine had a connection keeps rendering from the cache under the data root, and it
     * must keep rendering while the catalog is unreachable.
     */
    public function testACachedIconDrawsWhileTheCatalogIsUnreachable(): void
    {
        $this->store->storeBody(
            IconCacheStore::iconKey('iconify', 'mdi', 'rocket'),
            '<svg/>',
            'image/svg+xml',
        );
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertTrue($this->availability->iconifyWillDraw('mdi', 'rocket'));
    }

    /** The icon this install has never downloaded, on the machine that cannot download it. */
    public function testAnUncachedIconDoesNotDrawWhileTheCatalogIsUnreachable(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertFalse($this->availability->iconifyWillDraw('mdi', 'rocket'));
    }

    /**
     * A catalog that answers 404 is reachable and has nothing, which is the same blank
     * mask by a different route and is remembered per icon rather than per host.
     */
    public function testAnIconTheCatalogHasNoneOfDoesNotDraw(): void
    {
        $this->store->storeMiss(IconCacheStore::iconKey('iconify', 'mdi', 'nosuch'));

        self::assertFalse($this->availability->iconifyWillDraw('mdi', 'nosuch'));
    }

    /** The two catalogs are two hosts, so one being down says nothing about the other. */
    public function testOneCatalogBeingDownDoesNotSilenceTheOther(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertFalse($this->availability->iconifyWillDraw('mdi', 'rocket'));
        self::assertTrue($this->availability->selfhstWillDraw('sonarr'));

        $this->store->markHostDown(self::SELFHST_HOST);

        self::assertFalse($this->availability->selfhstWillDraw('sonarr'));
    }

    /**
     * The answer is per icon and not per page. Two icons from one collection can be in
     * different states, which is what a cached hit beside an uncached name looks like.
     */
    public function testTwoIconsFromOneCollectionAnswerSeparately(): void
    {
        $this->store->storeBody(
            IconCacheStore::iconKey('iconify', 'mdi', 'rocket'),
            '<svg/>',
            'image/svg+xml',
        );
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertTrue($this->availability->iconifyWillDraw('mdi', 'rocket'));
        self::assertFalse($this->availability->iconifyWillDraw('mdi', 'movie'));
    }
    /**
     * The health row exists because the fallback is silent, so the only honest moment to
     * raise it is the one where a row loses the icon its style named.
     */
    public function testAnIconThatWillNotDrawRaisesTheHealthMarker(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertFalse($this->store->hadUndeliveredIcon(self::UNDELIVERED_TTL));

        $this->availability->iconifyWillDraw('mdi', 'rocket');

        self::assertTrue($this->store->hadUndeliveredIcon(self::UNDELIVERED_TTL));
    }

    /** A catalog that answers 404 costs the row its icon too, so it is recorded the same. */
    public function testAnIconTheCatalogHasNoneOfRaisesTheHealthMarker(): void
    {
        $this->store->storeMiss(IconCacheStore::iconKey('iconify', 'mdi', 'nosuch'));

        $this->availability->iconifyWillDraw('mdi', 'nosuch');

        self::assertTrue($this->store->hadUndeliveredIcon(self::UNDELIVERED_TTL));
    }

    /**
     * Nothing was lost, so nothing is reported. This is what keeps an install whose icons
     * are all cached, and one that never picked a catalog icon, off the health list while
     * the catalog is unreachable.
     */
    public function testAnIconThatDrawsRaisesNoHealthMarker(): void
    {
        $this->store->storeBody(
            IconCacheStore::iconKey('iconify', 'mdi', 'rocket'),
            '<svg/>',
            'image/svg+xml',
        );
        $this->store->markHostDown(self::ICONIFY_HOST);

        self::assertTrue($this->availability->iconifyWillDraw('mdi', 'rocket'));
        self::assertFalse($this->store->hadUndeliveredIcon(self::UNDELIVERED_TTL));
    }

    /**
     * The icon chooser previews every search result through the same proxy endpoint a row
     * uses. Asking the proxy is therefore not the question the health row answers, and an
     * unknown icon has to leave the marker alone however unreachable the catalog is.
     */
    public function testAnUnknownIconOnAReachableCatalogRaisesNoHealthMarker(): void
    {
        self::assertTrue($this->availability->iconifyWillDraw('mdi', 'rocket'));

        self::assertFalse($this->store->hadUndeliveredIcon(self::UNDELIVERED_TTL));
    }
}
