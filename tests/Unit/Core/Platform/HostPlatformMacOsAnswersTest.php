<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Platform;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Diagnostics\LibcMallocTrimmer;
use App\Core\Diagnostics\MacOsPortListenerTable;
use App\Core\Diagnostics\PortListenerTableFactory;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\MountTable;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use App\Library\Watch\WatcherCapability;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a Mac gets from every class that takes the host platform as an argument.
 *
 * Each answer is the one the class gave when it read `PHP_OS_FAMILY` and found `Darwin`, so
 * a Mac keeps the side of each branch it took before `HostPlatform` existed. A Mac branch
 * written later changes one of these on purpose. `TrashPathProviderTest` holds the trash
 * folder's answer, because it needs that class's library fixtures.
 */
final class HostPlatformMacOsAnswersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private HostPlatform $mac;
    private string $root = '';

    protected function setUp(): void
    {
        $this->mac = HostPlatform::fromFamily('Darwin');
        $this->root = $this->createTemporaryDirectory('mac-answers') . '/mac-answers';
        mkdir($this->root . '/a', 0777, true);
        mkdir($this->root . '/b', 0777, true);
    }

    public function testTheFilesystemTypeComesFromTheMountTableAndNeverFromWindows(): void
    {
        file_put_contents($this->root . '/mounts', "/dev/disk1s1 / apfs rw 0 0\n");
        $reader = new FilesystemTypeReader(
            $this->root . '/mounts',
            $this->mac,
            static fn(string $driveRoot): never => self::fail('a Mac asked for a Windows drive type'),
        );

        self::assertSame('apfs', $reader->forPath('/Users/media/databases'));
    }

    public function testTheAllocatorIsNotTrimmedOrProbed(): void
    {
        $logger = new SpyLogger();

        self::assertNull((new LibcMallocTrimmer($logger, $this->mac))->trim());
        self::assertSame([], $logger->entries);
    }

    public function testPortListenersAreReadThroughTheMacTable(): void
    {
        self::assertInstanceOf(MacOsPortListenerTable::class, (new PortListenerTableFactory())->forHost($this->mac));
    }

    /** A Mac does not read the mount table, so two mount points cannot veto one device. */
    public function testTheMountTableCannotVetoASameDeviceAnswer(): void
    {
        file_put_contents(
            $this->root . '/mounts',
            '/dev/disk1 ' . $this->root . "/a apfs rw 0 0\n" . '/dev/disk1 ' . $this->root . "/b apfs rw 0 0\n",
        );
        $identity = new DeviceIdentity(
            self::createStub(LoggerInterface::class),
            FileTransferFactory::inheritedPermissions(),
            new MountTable($this->root . '/mounts'),
            $this->mac,
        );
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertTrue($identity->sameDevice($source, $this->root . '/b'));
    }

    public function testThePackageManagerIsHomebrewWithNoSudo(): void
    {
        $manager = HostPackageManager::forHost($this->mac, "ID=debian\n", false);

        self::assertSame(HostDistribution::Homebrew, $manager->distribution);
        self::assertSame('macOS', $manager->hostName);
        self::assertSame(['brew install media-info fswatch'], $manager->instruction([HostPackage::Fswatch, HostPackage::MediaInfo])->commands);
        self::assertSame(['brew update', 'brew upgrade tabularr'], $manager->appUpdate()->commands);
    }

    public function testTheWatcherRunsThroughFswatch(): void
    {
        $capability = new WatcherCapability($this->mac, static fn(): bool => false, null, null, static fn(): bool => true);

        self::assertTrue($capability->isSupported());
        self::assertFalse($capability->isMissingInotifyTools());
        self::assertNull($capability->maxUserWatches());
        self::assertSame('', $capability->unsupportedReason());
    }

    public function testANeighboringPhpIsNotClaimedBesideFrankenPhp(): void
    {
        $host = $this->root . '/frankenphp';
        foreach (['frankenphp', 'php', 'php.exe'] as $name) {
            file_put_contents($this->root . '/' . $name, '');
        }

        self::assertSame([$host, 'php-cli'], PhpCliCommand::forBinary($host, $this->mac));
        self::assertSame([$host, 'php-cli'], PhpCliCommand::forHost('', $host, $this->mac));
    }

    public function testTheWindowsProcessTableIsNotAsked(): void
    {
        self::assertFalse((new WindowsProcessTable(new CommandOutputReader(), $this->mac))->isSupported());
    }
}
