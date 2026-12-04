<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The rule Setup adds to Windows Firewall, run by Windows PowerShell against stand-ins of the
 * firewall's cmdlets, which record what Setup asked of them and change nothing on this computer.
 * A function of the same name as a cmdlet is found first, so the script calls the stand-ins.
 */
#[RequiresOperatingSystemFamily('Windows')]
final class WindowsFirewallRulePowerShellTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A first install adds the rule on the port config.json names. */
    public function testAFirstInstallAddsTheRuleOnTheConfiguredPort(): void
    {
        self::assertSame(
            "firewall rule added for TCP 7690\nnew Tabularr 7690 Any",
            $this->probe([], 'Set-TabularrFirewallRule -Port 7690'),
        );
    }

    /**
     * After a port change, the next run of Setup moves the rule an earlier run added to the new port,
     * where it said the rule was already present and left it on the old port.
     */
    public function testTheNextInstallMovesTheRuleToAChangedPort(): void
    {
        self::assertSame(
            "firewall rule moved from TCP 7676 to TCP 7677, because server.port is 7677\nset Tabularr 7677",
            $this->probe([['Tabularr', 7676, null]], 'Set-TabularrFirewallRule -Port 7677'),
        );
    }

    /** A rule already on the port is left as it is. */
    public function testARuleOnThePortIsLeftAlone(): void
    {
        self::assertSame('firewall rule already allows TCP 7677', $this->probe([['Tabularr', 7677, null]], 'Set-TabularrFirewallRule -Port 7677'));
    }

    /** Setup opens the port that config.json names, and the port it is passed only when the file names none it can read. */
    public function testSetupOpensThePortConfigJsonNames(): void
    {
        $postInstall = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1'));

        self::assertStringContainsString("Set-TabularrFirewallRule -Port \$rulePort", $postInstall);
        self::assertStringContainsString("\$rulePort = Read-TabularrPort -DataDir \$DataDir", $postInstall);
    }

    /** The program Setup names in the Server's rule, as an install to the default folder has it. */
    private const string FRANKENPHP = 'C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe';

    /** A first install adds the Server's rule for frankenphp.exe on the port, as the port rule's. */
    public function testAFirstInstallAddsTheServerRuleForFrankenPhpOnThePort(): void
    {
        self::assertSame(
            'firewall rule added for ' . self::FRANKENPHP . " on TCP 7690\nnew Tabularr Server " . self::FRANKENPHP . ' TCP 7690 Any Allow Inbound',
            $this->probe([], 'Set-TabularrServerFirewallRule -Program \'' . self::FRANKENPHP . '\' -Port 7690'),
        );
    }

    /**
     * The Server's rule covers the profiles the port rule covers and no other, because a rule
     * for the program must not open Tabularr on a network the port rule leaves closed.
     */
    public function testTheServerRuleCoversTheProfilesThePortRuleCovers(): void
    {
        $port = $this->probe([], 'Set-TabularrFirewallRule -Port 7676');
        $server = $this->probe([], 'Set-TabularrServerFirewallRule -Program \'' . self::FRANKENPHP . '\' -Port 7676');

        self::assertSame(1, preg_match('/^new Tabularr 7676 (\S+)$/m', $port, $portProfile), $port);
        self::assertSame(1, preg_match('/^new Tabularr Server .* TCP 7676 (\S+) Allow Inbound$/m', $server, $serverProfile), $server);
        self::assertSame($portProfile[1] ?? null, $serverProfile[1] ?? null);
    }

    /** After a port change, the next run of Setup moves the Server's rule to the new port. */
    public function testTheNextInstallMovesTheServerRuleToAChangedPort(): void
    {
        self::assertSame(
            'firewall rule for the Server moved from ' . self::FRANKENPHP . ' on TCP 7676 to ' . self::FRANKENPHP . " on TCP 7677\nset Tabularr Server " . self::FRANKENPHP . ' 7677',
            $this->probe([['Tabularr Server', 7676, self::FRANKENPHP]], 'Set-TabularrServerFirewallRule -Program \'' . self::FRANKENPHP . '\' -Port 7677'),
        );
    }

    /** An install to another folder moves the Server's rule to the frankenphp.exe it installed. */
    public function testAnInstallToAnotherFolderMovesTheServerRuleToItsProgram(): void
    {
        $moved = 'D:\Apps\Tabularr\runtime\frankenphp\frankenphp.exe';

        self::assertSame(
            'firewall rule for the Server moved from ' . self::FRANKENPHP . ' on TCP 7676 to ' . $moved . " on TCP 7676\nset Tabularr Server " . $moved . ' 7676',
            $this->probe([['Tabularr Server', 7676, self::FRANKENPHP]], 'Set-TabularrServerFirewallRule -Program \'' . $moved . '\' -Port 7676'),
        );
    }

    /** A Server rule already on the program and the port is left alone, whatever the letter case of its path. */
    public function testAServerRuleOnTheProgramAndPortIsLeftAlone(): void
    {
        self::assertSame(
            'firewall rule already allows ' . self::FRANKENPHP . ' on TCP 7676',
            $this->probe([['Tabularr Server', 7676, strtolower(self::FRANKENPHP)]], 'Set-TabularrServerFirewallRule -Program \'' . self::FRANKENPHP . '\' -Port 7676'),
        );
    }

    /** Setup adds the Server's rule for the frankenphp.exe it installed, on the port it opens. */
    public function testSetupAddsTheServerRuleForTheFrankenPhpItInstalled(): void
    {
        $postInstall = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1'));

        self::assertStringContainsString('Set-TabularrServerFirewallRule -Program $frankenPhp -Port $rulePort', $postInstall);
        self::assertStringContainsString("\$frankenPhp = Join-Path \$AppDir 'runtime\\frankenphp\\frankenphp.exe'", $postInstall);
    }

    /** The program Setup names in the rule for PHP, as an install to the default folder has it. */
    private const string PHP = 'C:\Program Files\Tabularr\runtime\frankenphp\php.exe';

    /**
     * A first install adds a rule that blocks connections to php.exe from the network. PHP on
     * Windows opens a socket that listens on every address for a moment each time Tabularr reads a
     * child process's output under a time limit, and without a rule that names php.exe Windows
     * asked about it during the first scan and added rules of its own. php.exe takes no connection
     * from the network, so the rule blocks, and the socket pair still connects over loopback,
     * which Windows Firewall does not filter.
     */
    public function testAFirstInstallAddsARuleThatBlocksPhpFromTheNetwork(): void
    {
        self::assertSame(
            'firewall rule added that blocks connections from the network to ' . self::PHP . "\nnew Tabularr PHP " . self::PHP . '   Any Block Inbound',
            $this->probe([], 'Set-TabularrPhpFirewallRule -Program \'' . self::PHP . '\''),
        );
    }

    /** An install to another folder moves the rule for PHP to the php.exe it installed. */
    public function testAnInstallToAnotherFolderMovesThePhpRuleToItsProgram(): void
    {
        $moved = 'D:\Apps\Tabularr\runtime\frankenphp\php.exe';

        self::assertSame(
            'firewall rule for PHP moved from ' . self::PHP . ' to ' . $moved . "\nset Tabularr PHP " . $moved,
            $this->probe([['Tabularr PHP', 0, self::PHP]], 'Set-TabularrPhpFirewallRule -Program \'' . $moved . '\''),
        );
    }

    /** A rule for PHP already on the program is left alone, whatever the letter case of its path. */
    public function testAPhpRuleOnTheProgramIsLeftAlone(): void
    {
        self::assertSame(
            'firewall rule already blocks connections from the network to ' . self::PHP,
            $this->probe([['Tabularr PHP', 0, strtolower(self::PHP)]], 'Set-TabularrPhpFirewallRule -Program \'' . self::PHP . '\''),
        );
    }

    /** Setup adds the rule for the php.exe it installed. */
    public function testSetupAddsThePhpRuleForThePhpItInstalled(): void
    {
        $postInstall = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1'));

        self::assertStringContainsString('Set-TabularrPhpFirewallRule -Program $php', $postInstall);
        self::assertMatchesRegularExpression('/^\$php += Join-Path \$AppDir \'runtime\\\\frankenphp\\\\php\.exe\'$/m', $postInstall);
    }

    /** The Windows Firewall rules a computer holds after Windows asked about an earlier install's Server. */
    private const array RULES_AFTER_WINDOWS_ASKED = [
        ['Tabularr', 7676, null],
        ['Tabularr Server', 7676, self::FRANKENPHP],
        ['Tabularr PHP', 0, self::PHP, 'Block'],
        // Windows' own two rules, one for TCP and one for UDP, which name the program in lowercase.
        ['The modern PHP app server', 0, 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe', 'Block'],
        ['The modern PHP app server', 0, 'c:\program files\tabularr\runtime\frankenphp\frankenphp.exe', 'Block'],
        // A rule a person made for the same program, which names it through the environment.
        ['My PHP', 0, '%ProgramFiles%\Tabularr\runtime\frankenphp\frankenphp.exe', 'Allow'],
        // Windows' own two rules for php.exe, which an install from before the Tabularr PHP rule got
        // when Windows asked about it during the first scan, named after its description, CLI.
        ['CLI', 0, 'c:\program files\tabularr\runtime\frankenphp\php.exe', 'Block'],
        ['CLI', 0, 'c:\program files\tabularr\runtime\frankenphp\php.exe', 'Block'],
        // A rule a person made for the same php.exe.
        ['Tabularr helper', 0, 'C:\Program Files\Tabularr\runtime\frankenphp\php.exe', 'Allow'],
        // Rules that are not about this install's frankenphp.exe or php.exe taking connections.
        ['The modern PHP app server', 0, 'D:\Other\runtime\frankenphp\frankenphp.exe', 'Block'],
        ['CLI', 0, 'D:\Other\runtime\frankenphp\php.exe', 'Block'],
        ['PHP out', 0, self::PHP, 'Allow', 'Outbound'],
        ['FrankenPHP out', 0, self::FRANKENPHP, 'Allow', 'Outbound'],
        ['Tabularr old', 7000, null, 'Block'],
    ];

    /** What both Setup and the uninstaller remove of RULES_AFTER_WINDOWS_ASKED by the program the rules name. */
    private const string REMOVED_BY_PROGRAM = "'The modern PHP app server' (Block), 'The modern PHP app server' (Block), 'My PHP' (Allow)";

    /** What both Setup and the uninstaller remove of RULES_AFTER_WINDOWS_ASKED for php.exe. */
    private const string REMOVED_FOR_PHP = "'CLI' (Block), 'CLI' (Block), 'Tabularr helper' (Allow)";

    /**
     * Setup removes every inbound rule whose program is the frankenphp.exe it installs, whatever the
     * rule's name or action, so the Block rules Windows added while it asked about an earlier install
     * no longer win over its allow rules on a Public network. It keeps the Server's own rule, which it
     * moves afterwards, and every rule of another program, folder, or direction, and every rule that
     * names no program, whatever its name.
     */
    public function testSetupRemovesEveryInboundRuleForItsFrankenPhp(): void
    {
        self::assertSame(
            'removed 3 inbound firewall rules for ' . self::FRANKENPHP . ': ' . self::REMOVED_BY_PROGRAM . "\n"
            . "removed The modern PHP app server Block\nremoved The modern PHP app server Block\nremoved My PHP Allow",
            $this->probe(self::RULES_AFTER_WINDOWS_ASKED, 'Remove-TabularrProgramFirewallRules -Program \'' . self::FRANKENPHP . '\' -Keep $TabularrServerFirewallRuleName'),
        );
    }

    /** With no other rule for its frankenphp.exe, Setup removes nothing and says so. */
    public function testSetupRemovesNothingWhenOnlyItsOwnRuleNamesItsFrankenPhp(): void
    {
        self::assertSame(
            'no other inbound firewall rule names ' . self::FRANKENPHP,
            $this->probe([['Tabularr', 7676, null], ['Tabularr Server', 7676, self::FRANKENPHP]], 'Remove-TabularrProgramFirewallRules -Program \'' . self::FRANKENPHP . '\' -Keep $TabularrServerFirewallRuleName'),
        );
    }

    /** Setup removes the rules for its frankenphp.exe before it adds its own, and only when it may touch the firewall. */
    public function testSetupRemovesTheRulesForItsFrankenPhpBeforeItAddsItsOwn(): void
    {
        $postInstall = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1'));
        $remove = strpos($postInstall, 'Remove-TabularrProgramFirewallRules -Program $frankenPhp -Keep $TabularrServerFirewallRuleName');

        self::assertNotFalse($remove, 'Setup does not remove the rules for its frankenphp.exe.');
        self::assertGreaterThan((int) strpos($postInstall, 'if (-not $SkipFirewall) {'), $remove);
        self::assertLessThan((int) strpos($postInstall, 'Set-TabularrFirewallRule -Port $rulePort'), $remove);
    }

    /**
     * The uninstaller removes Setup's three rules by their names and every other inbound rule whose
     * program is the frankenphp.exe or the php.exe it removes, which includes the rules Windows added
     * for php.exe on an install from before the Tabularr PHP rule, so no rule for either is left, and
     * it leaves every rule of another program, folder, or direction, and every other rule that names
     * no program.
     */
    public function testTheUninstallerRemovesEveryInboundRuleForItsFrankenPhpAndPhp(): void
    {
        $script = "& '" . str_replace('/', '\\', dirname(__DIR__, 3) . '/deploy/windows/remove-firewall-rules.ps1') . "' -AppDir 'C:\\Program Files\\Tabularr'";

        self::assertSame(
            'removed 3 inbound firewall rules for ' . self::FRANKENPHP . ': ' . self::REMOVED_BY_PROGRAM . "\n"
            . 'removed 3 inbound firewall rules for ' . self::PHP . ': ' . self::REMOVED_FOR_PHP . "\n"
            . "removed Tabularr\nremoved Tabularr Server\nremoved Tabularr PHP\nremoved The modern PHP app server Block\nremoved The modern PHP app server Block\nremoved My PHP Allow"
            . "\nremoved CLI Block\nremoved CLI Block\nremoved Tabularr helper Allow",
            $this->probe(self::RULES_AFTER_WINDOWS_ASKED, $script),
        );
        self::assertSame(
            'no other inbound firewall rule names ' . self::FRANKENPHP . "\n" . 'no other inbound firewall rule names ' . self::PHP . "\nremoved Tabularr Server",
            $this->probe([['Tabularr Server', 7676, self::FRANKENPHP]], $script),
        );
    }

    /**
     * Setup removes every inbound rule for the php.exe it installs but its own Tabularr PHP rule, so
     * the rules Windows added while it asked about php.exe on an earlier install are gone after the
     * next Setup, and not only after an uninstall.
     */
    public function testSetupRemovesEveryOtherInboundRuleForItsPhp(): void
    {
        self::assertSame(
            'removed 3 inbound firewall rules for ' . self::PHP . ': ' . self::REMOVED_FOR_PHP . "\n"
            . "removed CLI Block\nremoved CLI Block\nremoved Tabularr helper Allow",
            $this->probe(self::RULES_AFTER_WINDOWS_ASKED, 'Remove-TabularrProgramFirewallRules -Program \'' . self::PHP . '\' -Keep $TabularrPhpFirewallRuleName'),
        );

        $postInstall = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1'));
        $remove = strpos($postInstall, 'Remove-TabularrProgramFirewallRules -Program $php -Keep $TabularrPhpFirewallRuleName');
        self::assertNotFalse($remove, 'Setup does not remove the other rules for its php.exe.');
        self::assertGreaterThan((int) strpos($postInstall, 'if (-not $SkipFirewall) {'), $remove);
        self::assertLessThan((int) strpos($postInstall, 'Set-TabularrPhpFirewallRule -Program $php'), $remove);
    }

    /** The uninstaller runs that script with the folder it uninstalls, quoted, so a folder of any name reaches it whole. */
    public function testTheUninstallerRunsTheScriptWithItsFolder(): void
    {
        $iss = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');

        self::assertTrue(
            str_contains(
                str_replace("\r", '', $iss),
                "-File \"\"{app}\\deploy\\windows\\remove-firewall-rules.ps1\"\" -AppDir \"\"{app}\"\"\"; \\\n    RunOnceId: \"RemoveTabularrFirewallRule\"",
            ),
            'The uninstaller does not run remove-firewall-rules.ps1 with the folder it uninstalls.',
        );
    }

    /**
     * Runs `$call` against stand-ins of the firewall's cmdlets, which record what was asked of
     * them as lines after what the call answered.
     *
     * @param list<array{0: string, 1: int, 2: string|null, 3?: string, 4?: string}> $existing The
     *        rules Windows Firewall holds: the display name, the port, the program or null for a
     *        port rule, the action, which is Allow unless given, and the direction, which is
     *        Inbound unless given. Each gets a name of its own, as Windows gives each rule one.
     */
    private function probe(array $existing, string $call): string
    {
        $dir = $this->createTemporaryDirectory('firewall-rule');
        $script = $dir . '/probe.ps1';
        $windows = str_replace('/', '\\', dirname(__DIR__, 3) . '/deploy/windows');
        $rules = implode(', ', array_map(
            static fn(int $index, array $rule): string => "[pscustomobject] @{ Name = '{rule-{$index}}'; DisplayName = '{$rule[0]}'; Port = {$rule[1]}; Program = '"
                . ($rule[2] ?? 'Any') . "'; Action = '" . ($rule[3] ?? 'Allow') . "'; Direction = '" . ($rule[4] ?? 'Inbound') . "' }",
            array_keys($existing),
            $existing,
        ));
        file_put_contents($script, <<<PS1
            \$ErrorActionPreference = 'Stop'
            . '$windows\\firewall-rule.ps1'
            \$global:rules = @($rules)
            \$global:calls = @()
            function Get-NetFirewallRule {
                param([string] \$DisplayName, [string] \$Name, \$ErrorAction)
                if (\$Name) { return @(\$global:rules | Where-Object { \$_.Name -eq \$Name }) }
                return @(\$global:rules | Where-Object { \$_.DisplayName -eq \$DisplayName })
            }
            function Get-NetFirewallPortFilter { param(\$AssociatedNetFirewallRule) return [pscustomobject] @{ LocalPort = "\$(\$AssociatedNetFirewallRule.Port)" } }
            function Get-NetFirewallApplicationFilter {
                param(\$AssociatedNetFirewallRule, \$ErrorAction)
                if (\$null -ne \$AssociatedNetFirewallRule) { return [pscustomobject] @{ InstanceID = \$AssociatedNetFirewallRule.Name; Program = "\$(\$AssociatedNetFirewallRule.Program)" } }
                return @(\$global:rules | ForEach-Object { [pscustomobject] @{ InstanceID = \$_.Name; Program = \$_.Program } })
            }
            function New-NetFirewallRule {
                param(\$DisplayName, \$Direction, \$Action, \$Program, \$Protocol, \$LocalPort, \$Profile)
                \$global:calls += if (\$Program) { "new \$DisplayName \$Program \$Protocol \$LocalPort \$Profile \$Action \$Direction" } else { "new \$DisplayName \$LocalPort \$Profile" }
                return [pscustomobject] @{}
            }
            function Set-NetFirewallRule {
                param(\$DisplayName, \$Program, \$Protocol, \$LocalPort)
                \$global:calls += if (\$Program) { "set \$DisplayName \$Program \$LocalPort" } else { "set \$DisplayName \$LocalPort" }
            }
            function Remove-NetFirewallRule {
                param([string] \$DisplayName, [string] \$Name, \$ErrorAction)
                if (\$Name) {
                    \$rule = @(\$global:rules | Where-Object { \$_.Name -eq \$Name })[0]
                    \$global:rules = @(\$global:rules | Where-Object { \$_.Name -ne \$Name })
                    \$global:calls += "removed \$(\$rule.DisplayName) \$(\$rule.Action)"
                    return
                }
                if (@(\$global:rules | Where-Object { \$_.DisplayName -eq \$DisplayName }).Count -eq 0) {
                    Write-Error "No MSFT_NetFirewallRule objects found with property 'DisplayName' equal to '\$DisplayName'." -ErrorAction \$ErrorAction
                    return
                }
                \$global:rules = @(\$global:rules | Where-Object { \$_.DisplayName -ne \$DisplayName })
                \$global:calls += "removed \$DisplayName"
            }
            $call
            \$global:calls

            PS1);
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script]);
        $process->setTimeout(120);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return trim(str_replace("\r", '', $process->getOutput()));
    }
}
