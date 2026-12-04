<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DeviceIdentity;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\DeviceStatBoundary;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins device-number decisions and hard-link fallback cleanup in temporary directories. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DeviceIdentityCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    #[DataProvider('probeAnswers')]
    public function testUnknownDeviceNumbersUseTheHardLinkAnswerAndLeaveNoProbe(bool $refused): void
    {
        $root = $this->createTemporaryDirectory('device-probe');
        mkdir($root . '/source');
        mkdir($root . '/target');
        $source = $root . '/source/movie.mkv';
        file_put_contents($source, 'original');
        DeviceStatBoundary::$devices = [$root . '/source' => 0, $root . '/target' => 0];
        DeviceStatBoundary::$linksRefused = $refused;

        $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
        self::assertSame(!$refused, $identity->sameDevice($source, $root . '/target'));
        self::assertSame(['.', '..'], scandir($root . '/target'));
        self::assertSame('original', file_get_contents($source));
    }

    /** @return iterable<string, array{bool}> */
    public static function probeAnswers(): iterable
    {
        yield 'hard links supported' => [false];
        yield 'hard links refused' => [true];
    }

    public function testDifferentDeviceNumbersRefuseTheRenameWithoutCreatingATempDirectory(): void
    {
        $root = $this->createTemporaryDirectory('different-device');
        mkdir($root . '/source');
        mkdir($root . '/target');
        DeviceStatBoundary::$devices = [$root . '/source' => 10, $root . '/target' => 20];

        $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
        self::assertFalse($identity->sameDevice($root . '/source/gone.mkv', $root . '/target'));
    }

    public function testABlockedProbeDirectoryLeavesTheAnswerUndetermined(): void
    {
        $root = $this->createTemporaryDirectory('blocked-device-probe');
        mkdir($root . '/source');
        mkdir($root . '/target');
        $source = $root . '/source/movie.mkv';
        file_put_contents($source, 'original');
        file_put_contents($root . '/target/.tmp', 'obstruction');
        DeviceStatBoundary::$devices = [$root . '/source' => 0];

        $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
        self::assertNull($identity->sameDevice($source, $root . '/target'));
    }

    public function testAnExistingTempDirectoryKeepsItsOtherFiles(): void
    {
        $root = $this->createTemporaryDirectory('shared-device-probe');
        mkdir($root . '/source');
        mkdir($root . '/target/.tmp', 0777, true);
        $source = $root . '/source/movie.mkv';
        file_put_contents($source, 'original');
        file_put_contents($root . '/target/.tmp/keep', 'staging');
        DeviceStatBoundary::$devices = [$root . '/source' => 0];

        $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
        self::assertTrue($identity->sameDevice($source, $root . '/target'));
        self::assertSame(['.', '..', 'keep'], scandir($root . '/target/.tmp'));
    }
}
