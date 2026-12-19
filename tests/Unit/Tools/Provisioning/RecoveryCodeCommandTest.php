<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\RecoveryCodeCommand;
use PHPUnit\Framework\TestCase;

/**
 * The command under the Recovery Code field reads the code file at its real path, in the way of
 * each kind of install, so a person runs it as shown without finding the data folder first.
 */
final class RecoveryCodeCommandTest extends TestCase
{
    public function testEachKindOfInstallReadsTheFileAtItsRealPath(): void
    {
        $command = static fn(HostDistribution $distribution, string $path, AppInstall $install = AppInstall::Package, string $hostName = 'plex'): RecoveryCodeCommand
            => RecoveryCodeCommand::forHost(new HostPackageManager($distribution, 'host', $install), $path, $hostName);

        $linux = $command(HostDistribution::Debian, '/var/lib/tabularr/runtime/database-recovery-code');
        self::assertSame(['a terminal', 'sudo cat /var/lib/tabularr/runtime/database-recovery-code'], [$linux->where, $linux->command]);
        self::assertSame("sudo cat '/srv/my media/runtime/database-recovery-code'", $command(HostDistribution::Debian, '/srv/my media/runtime/database-recovery-code')->command, 'A path with a space is quoted.');

        $windows = $command(HostDistribution::Windows, 'C:/ProgramData/Tabularr/runtime/database-recovery-code');
        self::assertSame(['PowerShell run as administrator', "Get-Content -LiteralPath 'C:\\ProgramData\\Tabularr\\runtime\\database-recovery-code'"], [$windows->where, $windows->command]);

        $mac = $command(HostDistribution::Homebrew, '/Users/pat/Library/Application Support/Tabularr/runtime/database-recovery-code', AppInstall::MacApp);
        self::assertSame(['Terminal', "cat '/Users/pat/Library/Application Support/Tabularr/runtime/database-recovery-code'"], [$mac->where, $mac->command]);

        self::assertSame('docker exec 3f2a9c1b7d4e cat /data/runtime/database-recovery-code', $command(HostDistribution::Container, '/data/runtime/database-recovery-code', AppInstall::Docker, '3f2a9c1b7d4e')->command, 'A container named by its ID is named in the command.');
        self::assertSame('docker exec <container name> cat /data/runtime/database-recovery-code', $command(HostDistribution::Container, '/data/runtime/database-recovery-code', AppInstall::Docker, 'tabularr')->command, 'A host name that is not an ID gives a placeholder.');
        self::assertSame('podman exec ' . str_repeat('ab', 32) . ' cat /data/runtime/database-recovery-code', $command(HostDistribution::Container, '/data/runtime/database-recovery-code', AppInstall::Podman, str_repeat('ab', 32))->command);
    }
}
