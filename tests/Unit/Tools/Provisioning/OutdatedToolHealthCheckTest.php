<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\OutdatedToolHealthCheck;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/** A tool the app installed and a later build pins a newer version of is named, on Windows alone. */
final class OutdatedToolHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot = '';
    private string|false $originalDataDir = false;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('outdated-tools');
        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->originalDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->originalDataDir);
        AppDataRoot::resetForTests();
    }

    public function testEachToolOlderThanItsPinIsNamedWithTheWayToUpdateIt(): void
    {
        $this->install(ToolPackage::Ffmpeg, '9.0.1');
        $this->install(ToolPackage::MediaInfo, '26.05');
        $this->install(ToolPackage::MkvToolNix, '100.0');

        $issues = $this->issues();

        self::assertSame(
            ['tools.ffmpeg.outdated', 'tools.mediainfo.outdated', 'tools.mkvtoolnix.outdated'],
            array_map(static fn(HealthIssue $issue): string => $issue->key, $issues),
        );
        $pin = (new ToolDownloadCatalog())->for(ToolPackage::Ffmpeg)->version;
        self::assertSame('FFmpeg is out of date', $issues[0]->title);
        self::assertSame(
            'Tabularr installed FFmpeg 9.0.1, and this version of Tabularr installs FFmpeg ' . $pin . '. A newer version can fix security '
            . 'problems in how it reads media files. Nothing is downloaded until you update it.',
            $issues[0]->message,
        );
        self::assertSame(['/settings/tools#external-tools', 'Update FFmpeg'], [$issues[0]->actionUrl, $issues[0]->actionLabel]);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertFalse($issues[0]->dismissable);
    }

    /** @return iterable<string, array{?string}> */
    public static function versionsThatAreNotOlder(): iterable
    {
        yield 'the pinned one' => [(new ToolDownloadCatalog())->for(ToolPackage::MediaInfo)->version];
        yield 'a newer one, after a downgrade of the app' => ['99.1'];
        yield 'none, because the app installed nothing' => [null];
    }

    #[DataProvider('versionsThatAreNotOlder')]
    public function testAToolThatIsNotOlderShowsNothing(?string $version): void
    {
        $this->install(ToolPackage::MediaInfo, $version);

        self::assertSame([], $this->issues());
    }

    /** A later version's number is read as numbers, because 26.10 comes after 26.9. */
    public function testVersionsAreComparedAsNumbers(): void
    {
        $this->install(ToolPackage::MediaInfo, '26.9');

        self::assertCount(1, $this->issues());
    }

    public function testACopyNoTaskRunsShowsNothing(): void
    {
        $this->install(ToolPackage::MediaInfo, '26.05');
        $own = $this->createTemporaryDirectory('own-tools');

        self::assertSame([], $this->issues([
            ExternalTool::MediaInfo->value => PortableExecutable::plant($own, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE),
        ]));
    }

    #[DataProvider('otherPlatforms')]
    public function testOtherSystemsShowNothing(HostPlatform $platform): void
    {
        $this->install(ToolPackage::MediaInfo, '26.05');

        self::assertSame([], $this->issues([], $platform));
    }

    /** @return iterable<string, array{HostPlatform}> */
    public static function otherPlatforms(): iterable
    {
        foreach (HostPlatform::cases() as $platform) {
            if (!$platform->isWindows()) {
                yield $platform->name => [$platform];
            }
        }
    }

    /**
     * @param array<string, string> $configured
     * @return list<HealthIssue>
     */
    private function issues(array $configured = [], HostPlatform $platform = HostPlatform::Windows): array
    {
        foreach (ToolPackage::cases() as $package) {
            foreach ($package->tools() as $tool) {
                $installed = ManagedToolPaths::packageDir($package) . DIRECTORY_SEPARATOR . $tool->value . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
                if (is_file($installed)) {
                    $configured += [$tool->value => $installed];
                }
            }
        }

        return (new OutdatedToolHealthCheck(
            new ToolInventory(new ToolDownloadCatalog(), ToolAvailabilityFactory::configured($configured), new ResultHandler(new SpyLogger())),
            $platform,
        ))->issues();
    }

    private function install(ToolPackage $package, ?string $version): void
    {
        $directory = ManagedToolPaths::packageDir($package);
        mkdir($directory, 0o777, true);
        foreach ($package->tools() as $tool) {
            PortableExecutable::plant($directory, $tool->value, PortableExecutable::SUBSYSTEM_CONSOLE);
        }
        if ($version !== null) {
            file_put_contents(ManagedToolPaths::markerPath($package), json_encode(['version' => $version]));
        }
    }
}
