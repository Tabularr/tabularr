<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\MacOsProcessTable;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/**
 * Drives the `ps` parsing with output captured on the Mac, so the selection is proven on a
 * host that has no `ps` of that shape.
 */
final class MacOsProcessTableTest extends TestCase
{
    private const string BIN = '/opt/homebrew/Cellar/tabularr/0.1.0.10237-beta/libexec/bin';

    private function table(): MacOsProcessTable
    {
        return new MacOsProcessTable(new CommandOutputReader(), HostPlatform::MacOs);
    }

    public function testSelectsTheAppsProcessesAndTheMeasuringOne(): void
    {
        $ps = implode("\n", [
            '    1  12000 /sbin/launchd',
            '65759   2272 bash /opt/homebrew/opt/tabularr/libexec/deploy/run-app.sh',
            '65780 146128 /opt/homebrew/opt/tabularr/libexec/runtime/frankenphp/frankenphp run --config /x/Caddyfile',
            '65801 101152 /opt/homebrew/Cellar/tabularr/0.1.0.10237-beta/libexec/runtime/frankenphp/frankenphp php-cli ' . self::BIN . '/background-runner.php',
            '65809   5984 fswatch -r /Users/Shared/TabularrLab/Movies',
        ]);

        $rows = $this->table()->parse($ps, self::BIN, 65780);

        self::assertSame([65780, 65801], array_keys($rows));
        self::assertSame(146128 * 1024, $rows[65780]['bytes']);
        self::assertSame(101152 * 1024, $rows[65801]['bytes']);
        self::assertStringEndsWith('/bin/background-runner.php', $rows[65801]['cmdline']);
    }

    /** Another install's bin/ is not this app's, though it runs the same script. */
    public function testAnotherInstallIsNotOurs(): void
    {
        $ps = '70000  9000 /x/frankenphp php-cli /Applications/Other/bin/background-runner.php';

        self::assertSame([], $this->table()->parse($ps, self::BIN, 1));
    }

    public function testAHeaderOrBlankLineIsSkipped(): void
    {
        self::assertSame([], $this->table()->parse("  PID    RSS COMMAND\n\n", self::BIN, 1));
    }

    /** Linux reads /proc and Windows CIM, so neither runs `ps`. */
    public function testOffMacOsNothingIsAsked(): void
    {
        $table = new MacOsProcessTable(new CommandOutputReader(), HostPlatform::Linux);

        self::assertFalse($table->isSupported());
        self::assertSame([], $table->appProcesses(self::BIN, 1));
        self::assertSame(SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_MACOS, $table->readingSeconds());
    }
}
