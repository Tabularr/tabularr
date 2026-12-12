<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInstallState;
use App\Tools\Provisioning\ToolInstallStatus;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * What the settings card says, and what the Install button therefore offers.
 *
 * Two facts, deliberately kept apart, and every case here is about not confusing them:
 * the marker says which release this app installed, the availability probe says
 * whether anything runs. A card that folded them together would either hide the fix for a
 * broken managed install behind an "Installed" label, or nag a user who already has the
 * tool from its own installer.
 *
 * PATH is REPLACED rather than prepended in setUp: the development host has a real ffmpeg, and
 * prepending would make "reports nothing available" a claim about the machine rather than
 * about the code.
 */
final class ToolInventoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot = '';
    private string $binDir = '';
    private string|false $originalDataDir = false;
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('tool-inventory') . '/tool-inventory';
        $this->binDir = $this->dataRoot . '/bin';
        mkdir($this->binDir, 0o777, true);

        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();

        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        putenv('PATH=' . $this->binDir);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->originalPath ?? ''));

        if (is_string($this->originalDataDir)) {
            putenv('TABULARR_DATA_DIR=' . $this->originalDataDir);
        } else {
            putenv('TABULARR_DATA_DIR');
        }
        AppDataRoot::resetForTests();

    }

    public function testEveryPackageIsReportedOnce(): void
    {
        $statuses = $this->inventory()->statuses();

        self::assertSame(
            array_map(static fn(ToolPackage $p): string => $p->value, ToolPackage::cases()),
            array_map(static fn(object $s): string => $s->package->value, $statuses),
        );
    }

    public function testAPackageWithNoMarkerIsNotInstalled(): void
    {
        $status = $this->inventory()->status(ToolPackage::MediaInfo);

        self::assertNull($status->installedVersion);
        self::assertSame(ToolInstallState::NotInstalled, $status->state());
        self::assertTrue($status->state()->isActionable());
        self::assertSame('Install', $status->state()->actionLabel());
    }

    public function testAMarkerAtThePinnedVersionIsUpToDateAndOffersNoAction(): void
    {
        $catalog = new ToolDownloadCatalog();
        $this->writeMarker(ToolPackage::MediaInfo, $catalog->for(ToolPackage::MediaInfo)->version);

        $status = $this->inventory()->status(ToolPackage::MediaInfo);

        self::assertSame(ToolInstallState::UpToDate, $status->state());
        // The installer answers a no-op for a current version, so a button here would
        // promise a download that never happens.
        self::assertFalse($status->state()->isActionable());
    }

    public function testAMarkerAtAnOlderVersionOffersAnUpdate(): void
    {
        $this->writeMarker(ToolPackage::MediaInfo, '0.0.1-ancient');

        $status = $this->inventory()->status(ToolPackage::MediaInfo);

        self::assertSame('0.0.1-ancient', $status->installedVersion);
        self::assertSame(ToolInstallState::UpdateAvailable, $status->state());
        self::assertSame('Update', $status->state()->actionLabel());
    }

    /**
     * An unreadable marker must read as "nothing installed", not as an install whose
     * version happens to be unknown. The first leads to a re-install, the second to a
     * card claiming a state nobody can verify.
     */
    public function testAMalformedMarkerReadsAsNotInstalled(): void
    {
        $dir = ManagedToolPaths::packageDir(ToolPackage::MediaInfo);
        mkdir($dir, 0o777, true);
        file_put_contents(ManagedToolPaths::markerPath(ToolPackage::MediaInfo), 'not json at all');

        self::assertSame(ToolInstallState::NotInstalled, $this->inventory()->status(ToolPackage::MediaInfo)->state());
    }

    public function testAToolOnPathWithNoMarkerCountsAsProvidedByTheSystem(): void
    {
        $this->plant('mediainfo');

        $status = $this->inventory()->status(ToolPackage::MediaInfo);

        self::assertTrue($status->isRunnable());
        self::assertTrue($status->isProvidedBySystem());
        self::assertSame([], $status->missingTools);
        self::assertNotNull($status->resolvedPath);
        // Still offered. The user may want a pinned build. But the card can now say the
        // box already works instead of reporting a fault.
        self::assertSame(ToolInstallState::NotInstalled, $status->state());
    }

    /** The marker says what this app installed, and the paths say which copy runs. */
    public function testACustomPathThatRunsInPlaceOfTheAppsOwnCopyIsNotCalledTheAppsOwn(): void
    {
        $this->writeMarker(ToolPackage::MediaInfo, '26.05');
        $own = ManagedToolPaths::packageDir(ToolPackage::MediaInfo) . DIRECTORY_SEPARATOR . 'mediainfo.exe';
        file_put_contents($own, "stand-in\n");
        chmod($own, 0o755);
        $this->plant('mediainfo');
        $custom = $this->binDir . DIRECTORY_SEPARATOR . 'mediainfo' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');

        $overridden = $this->mediaInfoStatus(['mediainfo' => $custom], $own);
        self::assertSame([basename($custom), '26.05', false, ''], [basename((string) $overridden->resolvedPath), $overridden->installedVersion, $overridden->runsManagedCopy, $overridden->runningVersion()]);

        // Windows finds its file under any letter case.
        $spelled = PHP_OS_FAMILY === 'Windows' ? strtoupper($own) : $own;
        foreach ([[], ['mediainfo' => $own], ['mediainfo' => $spelled]] as $paths) {
            $managed = $this->mediaInfoStatus($paths, $own);
            self::assertSame([true, '26.05'], [$managed->runsManagedCopy, $managed->runningVersion()]);
        }
    }

    /**
     * The state that would otherwise hide behind an "Installed" badge: a marker claiming
     * a release, and not one binary that runs (a deleted tree, an antivirus quarantine).
     */
    public function testAMarkerWithNoRunnableBinaryIsInstalledButNotRunnable(): void
    {
        $catalog = new ToolDownloadCatalog();
        $this->writeMarker(ToolPackage::Ffmpeg, $catalog->for(ToolPackage::Ffmpeg)->version);

        $status = $this->inventory()->status(ToolPackage::Ffmpeg);

        self::assertSame(ToolInstallState::UpToDate, $status->state());
        self::assertFalse($status->isRunnable());
        self::assertFalse($status->isProvidedBySystem());
        self::assertSame(['FFmpeg', 'FFprobe'], $status->missingTools);
    }

    /** A package is only "ready" when every executable it ships resolves. */
    public function testAPartiallyPresentPackageNamesWhatIsMissing(): void
    {
        $this->plant('ffmpeg');

        $status = $this->inventory()->status(ToolPackage::Ffmpeg);

        self::assertFalse($status->isRunnable());
        self::assertSame(['FFprobe'], $status->missingTools);
        // The half that does work still tells the card where it runs from.
        self::assertNotNull($status->resolvedPath);
    }

    public function testTheAdvertisedVersionAndSizeComeFromTheCatalog(): void
    {
        $download = (new ToolDownloadCatalog())->for(ToolPackage::MkvToolNix);
        $status = $this->inventory()->status(ToolPackage::MkvToolNix);

        self::assertSame($download->version, $status->availableVersion);
        self::assertSame($download->bytes, $status->downloadBytes);
    }

    /** @param array<string, string> $paths the custom paths, beside the app's own copy at `$own` */
    private function mediaInfoStatus(array $paths, string $own): ToolInstallStatus
    {
        $availability = ToolAvailabilityFactory::over(ToolPaths::settings($paths), ManagedTools::at(['mediainfo' => $own]));

        return (new ToolInventory(new ToolDownloadCatalog(), $availability, resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger())))
            ->status(ToolPackage::MediaInfo);
    }

    private function inventory(): ToolInventory
    {
        return new ToolInventory(new ToolDownloadCatalog(), ToolAvailabilityFactory::configured(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );
    }

    /** A file the OS would actually run under $name, honoring the platform's rule. */
    private function plant(string $name): void
    {
        $path = $this->binDir . DIRECTORY_SEPARATOR . $name
            . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        // A program holds something, because Tabularr does not run a copy it installed that is empty.
        file_put_contents($path, "stand-in\n");
        chmod($path, 0o755);
    }

    private function writeMarker(ToolPackage $package, string $version): void
    {
        $dir = ManagedToolPaths::packageDir($package);
        mkdir($dir, 0o777, true);
        file_put_contents(
            ManagedToolPaths::markerPath($package),
            (string) json_encode(['package' => $package->value, 'version' => $version]),
        );
    }
}
