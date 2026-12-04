<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;

/**
 * macOS has no `/proc`, so the descriptor loop walks `/dev/fd` there. A `/proc` glob on a Mac
 * matches nothing and closes nothing, and the child inherits the listener and the session
 * file, the outage the prologue exists for.
 */
final class ProcessUtilsMacOsPrologueTest extends TestCase
{
    public function testTheMacWalksDevFdUnderBashAndUnderSh(): void
    {
        $bash = ProcessUtils::shellWithFdCleanupUnder('run-me', '/bin/bash', HostPlatform::MacOs);
        $sh = ProcessUtils::shellWithFdCleanupUnder('run-me', '', HostPlatform::MacOs);

        self::assertStringContainsString('/dev/fd/[0-9]*', $bash);
        self::assertStringContainsString('/dev/fd/[3-9]', $sh);
        self::assertStringNotContainsString('/proc/', $bash . $sh);
    }

    public function testLinuxKeepsProc(): void
    {
        $bash = ProcessUtils::shellWithFdCleanupUnder('run-me', '/usr/bin/bash', HostPlatform::Linux);

        self::assertStringContainsString('/proc/self/fd/[0-9]*', $bash);
        self::assertStringNotContainsString('/dev/fd/', $bash);
    }

    public function testTheDetachedSpawnCarriesTheMacLoop(): void
    {
        $command = ProcessUtils::detachedShellCommandUnder('/opt/tabularr/frankenphp php-cli run.php', '/tmp/x.log', '/bin/bash', HostPlatform::MacOs);

        self::assertLessThan(strpos($command, 'exec /opt'), strpos($command, '/dev/fd/'));
    }
}
