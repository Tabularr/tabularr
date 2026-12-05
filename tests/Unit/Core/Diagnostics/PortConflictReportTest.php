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
        self::assertSame(['Another program is using port 7676, so Tabularr cannot start:', '    C:\Tools\frankenphp.exe (pid 7)', ''], array_slice($elsewhere, 0, 3));
        self::assertContains('- Close that program.', $elsewhere);

        $unknown = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe')], self::CONFIG_PATH, $app);
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $unknown));
        self::assertSame('    frankenphp.exe (pid 7)', $unknown[1]);

        $prefix = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe', 'C:\Program Files\Tabularr Old\frankenphp.exe')], self::CONFIG_PATH, $app);
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $prefix));

        $own = $report->lines(7676, PortRole::WebServer, [
            new PortListener('0.0.0.0', 7676, 7, 'frankenphp.exe', 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe'),
            new PortListener('::', 7676, 7, 'frankenphp.exe', 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe'),
        ], self::CONFIG_PATH, $app . '\\');
        self::assertSame(['Another copy of Tabularr is using port 7676, so this one cannot start:', '    c:\program files\tabularr\runtime\frankenphp\frankenphp.exe (pid 7)'], array_slice($own, 0, 2), 'One program on two addresses is named once.');
        self::assertSame(['', 'To start this one, do one of these:', '- Open that copy instead of this one.', '- Stop that copy.'], array_slice($own, 2, 4), 'Each choice is said once, in one list.');
        self::assertStringStartsWith('- Give Tabularr another port.', $own[6]);

        $linux = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 9, 'frankenphp', '/opt/tabularr/runtime/frankenphp/frankenphp')], '/var/lib/tabularr/config.json', '/opt/tabularr');
        self::assertSame('Another copy of Tabularr is using port 7676, so this one cannot start:', $linux[0]);
        $otherCase = $report->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 9, 'frankenphp', '/opt/Tabularr/runtime/frankenphp')], '/var/lib/tabularr/config.json', '/opt/tabularr');
        self::assertStringNotContainsString('copy of Tabularr', implode("\n", $otherCase), 'A Linux path is matched with its letter case.');
    }

    /**
     * Each program that holds the port stands on a line of its own, indented by four spaces as the
     * config.json path and the command are, so a long path is never broken inside a sentence, and
     * several programs are each named once.
     */
    public function testEachProgramThatHoldsThePortStandsOnALineOfItsOwn(): void
    {
        $lines = (new PortConflictReport())->lines(7676, PortRole::WebServer, [
            new PortListener('0.0.0.0', 7676, 10436, 'powershell.exe', 'C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe'),
            new PortListener('::', 7676, 10436, 'powershell.exe', 'C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe'),
            new PortListener('127.0.0.1', 7676, 4242, 'python.exe', 'C:\Tools\python.exe'),
        ], self::CONFIG_PATH);

        self::assertSame([
            'Other programs are using port 7676, so Tabularr cannot start:',
            '    C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe (pid 10436)',
            '    C:\Tools\python.exe (pid 4242)',
            '',
            'To start Tabularr, do one of these:',
            '- Close those programs.',
        ], array_slice($lines, 0, 6));
    }

    public function testTheWebServerReportIncludesEveryOrderedRemedy(): void
    {
        $windows = (new PortConflictReport())->lines(7676, PortRole::WebServer, [], self::CONFIG_PATH);
        self::assertSame([
            'Another program is using port 7676, so Tabularr cannot start.',
            '',
            'To start Tabularr, do one of these:',
            '- Close the program that uses the port.',
            '- Give Tabularr another port. Set "server.port" to a free one, such as 7677, in this file, as an administrator if Windows refuses to open it, and then start Tabularr again:',
            '    C:\ProgramData\Tabularr\config.json',
            '',
            'If other devices on your network use Tabularr, the Windows Firewall rule named Tabularr has to allow the new port. Running the installer again moves it, or an administrator runs this command in PowerShell:',
            '    Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677',
        ], $windows);

        $linux = (new PortConflictReport())->lines(65535, PortRole::WebServer, [], '/data/config.json');
        self::assertSame([
            'Another program is using port 65535, so Tabularr cannot start.',
            '',
            'To start Tabularr, do one of these:',
            '- Close the program that uses the port.',
            '- Give Tabularr another port. Set "server.port" to a free one, such as 65534, in this file, and then start Tabularr again:',
            '    /data/config.json',
        ], $linux);
    }

    /**
     * The setting the report names is one the app declares, and no sentence is broken by hand. The
     * window wraps each line at its own width, so every line that is not a path or a command ends
     * a sentence, and the path and the command stand on lines of their own, indented by four
     * spaces, which the window shows in a monospace font and a log keeps whole.
     */
    public function testTheReportNamesADeclaredSettingInWholeSentences(): void
    {
        $lines = (new PortConflictReport())->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7054, 'python3')], '/var/lib/tabularr/config.json');

        preg_match('/Set "([^"]+)"/', implode("\n", $lines), $named);
        self::assertSame(7676, SettingsRegistry::defaultInt($named[1] ?? ''));
        $windows = (new PortConflictReport())->lines(7676, PortRole::WebServer, [new PortListener('0.0.0.0', 7676, 7, 'one.exe')], self::CONFIG_PATH);
        foreach ([...$lines, ...$windows] as $line) {
            if ($line === '' || str_starts_with($line, '    ')) {
                continue;
            }
            self::assertMatchesRegularExpression('/[.:]$/', $line, 'A sentence is broken by hand: ' . $line);
        }
        self::assertContains('    /var/lib/tabularr/config.json', $lines);
        self::assertContains('    Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677', $windows);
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

        self::assertStringContainsString("\n    one.exe (pid 11)\n    two.exe (pid 22)\n", $text);
        self::assertContains('- Close those programs.', $lines);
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

        self::assertContains('    a program the system does not name (pid 4242)', $lines);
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
