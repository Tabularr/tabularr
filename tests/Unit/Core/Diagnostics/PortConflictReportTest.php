<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\PortConflictReport;
use App\Core\Diagnostics\PortListener;
use App\Core\Diagnostics\PortRole;
use PHPUnit\Framework\TestCase;

/**
 * The wording is the feature, so the wording is pinned.
 *
 * A bind clash already "reports itself" today, in the sense that something non-zero
 * happens; what it does not do is tell anyone which port, what has it, or what to do. These
 * assertions are deliberately about content rather than exact phrasing: they fail if the
 * message stops naming the port, the holder or a remedy, and tolerate rewording.
 */
final class PortConflictReportTest extends TestCase
{
    /**
     * A holder is another copy of Tabularr only when it runs from Tabularr's program folder, because
     * any program can be called frankenphp, and every other holder is named by its full path.
     */
    public function testOnlyAProgramFromTabularrsFolderIsCalledAnotherCopy(): void
    {
        $report = new PortConflictReport();
        $app = 'C:\Program Files\Tabularr';

        $elsewhere = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe', 'C:\Tools\frankenphp.exe')], self::CONFIG_PATH, $app);
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $elsewhere));
        self::assertSame('Another program is using port 7676, so Tabularr cannot start.', $elsewhere[0]);
        self::assertSame('  It is C:\Tools\frankenphp.exe (pid 7).', $elsewhere[1]);

        $unknown = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe')], self::CONFIG_PATH, $app);
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $unknown));
        self::assertSame('  It is frankenphp.exe (pid 7).', $unknown[1]);

        $prefix = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe', 'C:\Program Files\Tabularr Old\frankenphp.exe')], self::CONFIG_PATH, $app);
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $prefix));

        $own = $report->lines(7676, PortRole::WebServer, [
            new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe', 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe'),
            new PortListener('::', 7676, 7, 'frankenphp.exe', 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe'),
        ], self::CONFIG_PATH, $app . '\\');
        self::assertSame('Another copy of Tabularr is using port 7676, so this one cannot start.', $own[0]);
        self::assertSame('  It is c:\program files\tabularr\runtime\frankenphp\frankenphp.exe (pid 7).', $own[1], 'One program on two addresses is named once.');
        self::assertSame('  Open that copy, or stop it before you start this one.', $own[2]);

        $linux = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 9, 'frankenphp', '/opt/tabularr/runtime/frankenphp/frankenphp')], '/var/lib/tabularr/config.json', '/opt/tabularr');
        self::assertSame('Another copy of Tabularr is using port 7676, so this one cannot start.', $linux[0]);
        $otherCase = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 9, 'frankenphp', '/opt/Tabularr/runtime/frankenphp')], '/var/lib/tabularr/config.json', '/opt/tabularr');
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $otherCase), 'A Linux path is matched with its letter case.');
    }

    public function testTheWebServerReportIncludesEveryOrderedRemedy(): void
    {
        $windows = (new PortConflictReport())->lines(7676, PortRole::WebServer, [], self::CONFIG_PATH);
        self::assertSame([
            'Another program is using port 7676, so Tabularr cannot start.',
            '  Close it, or give Tabularr another port:',
            '  set "server.port" to a free one, such as 7677, in',
            '  C:\ProgramData\Tabularr\config.json,',
            '  as an administrator if Windows refuses to open it,',
            '  then start Tabularr again.',
            '  If other devices on your network use Tabularr,',
            '  the Windows Firewall rule named Tabularr has to',
            '  allow the new port. Running the installer again',
            '  moves it, or, for port 7677, an administrator',
            '  runs this command in PowerShell:',
            '  Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677',
        ], $windows);

        $linux = (new PortConflictReport())->lines(65535, PortRole::WebServer, [], '/data/config.json');
        self::assertSame([
            'Another program is using port 65535, so Tabularr cannot start.',
            '  Close it, or give Tabularr another port:',
            '  set "server.port" to a free one, such as 65534, in',
            '  /data/config.json,',
            '  then start Tabularr again.',
        ], $linux);
    }

    /** The setting the report names is one the app declares, and the window wraps a longer line at about 48 letters. */
    public function testTheReportNamesADeclaredSettingInLinesTheWindowHolds(): void
    {
        $lines = (new PortConflictReport())->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7054, 'python3')], '/var/lib/tabularr/config.json');

        self::assertMatchesRegularExpression('/set "([^"]+)"/', implode("\n", $lines));
        preg_match('/set "([^"]+)"/', implode("\n", $lines), $named);
        self::assertSame(7676, SettingsRegistry::defaultInt($named[1] ?? ''));
        foreach (array_slice($lines, 1) as $line) {
            self::assertLessThanOrEqual(52, strlen($line), $line);
        }
        // On Windows the command stays on one line, so it is copied whole, and the window wraps it.
        $windows = (new PortConflictReport())->lines(7676, PortRole::WebServer, [], self::CONFIG_PATH);
        foreach (array_slice($windows, 1, -1) as $line) {
            self::assertLessThanOrEqual(52, strlen($line), $line);
        }
    }

    private const string CONFIG_PATH = 'C:\ProgramData\Tabularr\config.json';

    /**
     * A wslrelay.exe holder points the reader into WSL, once, where the real server runs.
     *
     * On 2026-11-08 an old package's service inside the build distribution held [::1]:7676 this
     * way, and the dialog named only wslrelay.exe.
     */
    public function testAWslrelayHolderPointsIntoWsl(): void
    {
        $report = new PortConflictReport();
        $lines = $report->lines(7676, PortRole::WebServer, [
            new PortListener('[::1]', 7676, 41704, 'wslrelay.exe'),
            new PortListener('127.0.0.1', 7676, 41704, 'WSLRELAY.EXE'),
        ], self::CONFIG_PATH);

        $text = implode("\n", $lines);
        self::assertSame(1, substr_count($text, 'a server inside a WSL distribution or Docker Desktop holds it'));
        self::assertStringNotContainsString('Another copy', $text);

        $other = implode("\n", $report->lines(7676, PortRole::WebServer, [new PortListener('[::1]', 7676, 9, 'wslrelay-helper.exe')], self::CONFIG_PATH));
        self::assertStringNotContainsString('WSL distribution', $other);
    }

    public function testNamesThePortTheHolderAndAWayOut(): void
    {
        $lines = (new PortConflictReport())->lines(
            7676,
            PortRole::WebServer,
            [new PortListener('0.0.0.0', 7676, 4242, 'frankenphp.exe')],
            self::CONFIG_PATH,
        );

        $text = implode("\n", $lines);

        self::assertStringContainsString('7676', $text, 'the port must be named');
        self::assertStringContainsString('Another program is using port 7676', $text);
        self::assertStringContainsString('4242', $text, 'the holding pid must be named');
        self::assertStringContainsString('frankenphp.exe', $text, 'the holding process must be named');
        self::assertStringContainsString('server.port', $text, 'the setting to change must be named');
        self::assertStringContainsString(self::CONFIG_PATH, $text, 'the file to change it in must be named');
    }

    public function testReportsEveryHolderNotJustTheFirst(): void
    {
        $lines = (new PortConflictReport())->lines(
            7676,
            PortRole::WebServer,
            [
                new PortListener('0.0.0.0', 7676, 11, 'one.exe'),
                new PortListener('[::]', 7676, 22, 'two.exe'),
            ],
            self::CONFIG_PATH,
        );

        $text = implode("\n", $lines);

        self::assertStringContainsString('  They are one.exe (pid 11) and two.exe (pid 22).', $text);
    }

    /** An unnamed process degrades to a stated unknown, never to a blank or a wrong name. */
    public function testAnUnresolvedProcessNameIsStatedAsUnknown(): void
    {
        $lines = (new PortConflictReport())->lines(
            7676,
            PortRole::WebServer,
            [new PortListener('0.0.0.0', 7676, 4242, '')],
            self::CONFIG_PATH,
        );

        self::assertStringContainsString('It is a program the system does not name (pid 4242).', implode("\n", $lines));
    }

    /**
     *  "Could not determine" must never read as "free".
     *
     * This is the line that keeps the check honest when the host cannot be asked at all.
     * a denied `netstat`, an `ss` that is not installed. Silence there would turn a broken
     * check into a permanently reassuring one.
     */
    public function testUndeterminableStateSaysSoAndDoesNotClaimThePortIsFree(): void
    {
        $lines = (new PortConflictReport())->unknownLines(7676, 'netstat is not recognized');

        $text = implode("\n", $lines);

        self::assertStringContainsString('could not check whether port 7676 is free', $text);
        self::assertStringContainsString('7676', $text);
        self::assertStringContainsString('netstat is not recognized', $text, 'the reason must survive into the message');
        // Not a conflict claim either. An unanswerable check must not invent a holder.
        self::assertStringNotContainsString('Another program is using', $text);
        // And it must leave the reader with the next move, since this is the one branch
        // where the tool cannot decide for them.
        self::assertStringContainsString('another program may be using the port', $text);
    }
}
