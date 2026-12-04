<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The sign-in start's PowerShell half, run by Windows PowerShell.
 *
 * The profiles come from a stub of `Get-TabularrStartupFolder`, which gives each account on this
 * machine a folder under the test's own directory, and the registry key is the test's own.
 */
#[RequiresOperatingSystemFamily('Windows')]
final class SignInShortcutPowerShellTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Removing a shape removes every user's shortcut that opens this installation, and neither the
     * other shape's nor a file of the same name that opens something else.
     */
    public function testRemovingAShapeTakesEveryUsersShortcutOfThatShape(): void
    {
        $dir = $this->createTemporaryDirectory('sign-in-shortcuts');

        $output = $this->powershell($dir, <<<'PS1'
            . (Join-Path $windows 'startup-shortcut.ps1')
            function Get-TabularrStartupFolder { param([string] $LogonUser) return (Join-Path $PSScriptRoot $LogonUser) }
            $app = Join-Path $PSScriptRoot 'app'
            $links = New-Object -ComObject WScript.Shell
            function New-Link([string] $sid, [string] $name, [string] $target) {
                $folder = Join-Path $PSScriptRoot $sid
                New-Item -ItemType Directory -Path $folder -Force | Out-Null
                $link = $links.CreateShortcut((Join-Path $folder $name))
                $link.TargetPath = $target
                $link.Save()
            }
            $sids = @(Get-ChildItem 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList' | Select-Object -First 3 | ForEach-Object { $_.PSChildName })
            foreach ($sid in $sids[0, 1]) {
                New-Link $sid 'Tabularr Server.lnk' "$app\deploy\windows\shell\TabularrRun.exe"
                New-Link $sid 'Tabularr.lnk' "$app\deploy\windows\shell\TabularrShell.exe"
            }
            New-Link $sids[2] 'Tabularr Server.lnk' 'C:\Elsewhere\TabularrRun.exe'
            New-Link $sids[2] 'Tabularr.lnk' 'C:\Elsewhere\TabularrShell.exe'
            function Get-Left { return (@(Get-ChildItem $PSScriptRoot -Recurse -Filter *.lnk | ForEach-Object { "$([array]::IndexOf($sids, $_.Directory.Name)) $($_.Name)" } | Sort-Object) -join ', ') }
            foreach ($shape in 'desktop', 'service') {
                Remove-TabularrSignInShortcuts -AppDir $app -Shape $shape *> $null
                "${shape}: $(Get-Left)"
            }
            PS1);

        self::assertSame(
            "desktop: 0 Tabularr.lnk, 1 Tabularr.lnk, 2 Tabularr Server.lnk, 2 Tabularr.lnk\n"
            . 'service: 2 Tabularr Server.lnk, 2 Tabularr.lnk',
            $output,
        );
    }

    /**
     * Removing a shape clears Windows' own switch with the shortcut for every signed-in account, and
     * leaves another shortcut's, a foreign file's, and the switch of an account that is not signed in.
     */
    public function testRemovingAShapeClearsWindowsSwitchOfSignedInAccounts(): void
    {
        $dir = $this->createTemporaryDirectory('sign-in-switches');
        $hives = 'HKCU:\\Software\\TabularrStartupTest-' . getmypid() . '-remove';

        $output = $this->powershell($dir, $this->switchProbe($hives) . <<<'PS1'
            try {
                foreach ($sid in $sids[0, 1, 2]) { New-Switch $sid 'Tabularr Server.lnk'; New-Switch $sid 'Tabularr.lnk' }
                New-Link $sids[0] 'Tabularr Server.lnk' "$app\deploy\windows\shell\TabularrRun.exe"
                New-Link $sids[2] 'Tabularr Server.lnk' 'C:\Elsewhere\TabularrRun.exe'
                New-Link $sids[3] 'Tabularr Server.lnk' "$app\deploy\windows\shell\TabularrRun.exe"
                $said = @(Remove-TabularrSignInShortcuts -AppDir $app -Shape 'desktop' -Users $hives 6>&1 | ForEach-Object { "$_" })
                Get-Switches
                "signed out: " + @($said | Where-Object { $_ -like "*$($sids[3])*not signed in*" }).Count
            } finally { Remove-Item -Path $hives -Recurse -Force -ErrorAction SilentlyContinue }
            PS1);

        self::assertSame("0 Tabularr.lnk, 1 Tabularr.lnk, 2 Tabularr Server.lnk, 2 Tabularr.lnk\nsigned out: 1", $output);
    }

    /** A new Desktop install starts where its choice says, and an update keeps what the user chose in Windows. */
    public function testOnlyANewInstallClearsTheSwitchWhenItWritesTheShortcut(): void
    {
        $dir = $this->createTemporaryDirectory('sign-in-new-install');
        $hives = 'HKCU:\\Software\\TabularrStartupTest-' . getmypid() . '-write';

        $output = $this->powershell($dir, $this->switchProbe($hives) . <<<'PS1'
            foreach ($file in 'shell\TabularrRun.exe', 'start-app.ps1') {
                New-Item -ItemType File -Path "$app\deploy\windows\$file" -Force | Out-Null
            }
            try {
                New-Switch $sids[0] 'Tabularr Server.lnk'
                $null = Set-TabularrStartupShortcut -LogonUser $sids[0] -AppDir $app -Users $hives 6>$null
                "update: $(Get-Switches)"
                $null = Set-TabularrStartupShortcut -LogonUser $sids[0] -AppDir $app -NewInstall -Users $hives 6>$null
                "new install: $(Get-Switches)"
                New-Switch $sids[0] 'Tabularr Server.lnk'
                $removed = Set-TabularrStartupShortcut -LogonUser $sids[0] -AppDir $app -Enabled $false -Users $hives 6>$null
                "removed: $removed $(Get-Switches)"
            } finally { Remove-Item -Path $hives -Recurse -Force -ErrorAction SilentlyContinue }
            PS1);

        self::assertSame("update: 0 Tabularr Server.lnk\nnew install: \nremoved: True", $output);

        self::assertStringContainsString('-Enabled $true -NewInstall:$NewDesktopInstall', $this->read('deploy/windows/installer/post-install.ps1'));
        self::assertStringContainsString("    if not HadDesktopInstallation then\n      Params := Params + ' -NewDesktopInstall';\n", $this->read('deploy/windows/installer/tabularr.iss'));
    }

    /**
     * In a program folder named with letters outside the PC's ANSI code page, such as Cyrillic,
     * Japanese, or an emoji on an English Windows, the shortcut is written whole, so Tabularr
     * starts at sign-in, and removing the shape removes it. The folder's name is built from code
     * points, because Windows PowerShell reads a script without a byte order mark in that code page.
     */
    public function testTheShortcutOfAProgramFolderNamedWithAnyLettersIsWrittenAndRemoved(): void
    {
        $dir = $this->createTemporaryDirectory('sign-in-any-letters');

        $output = $this->powershell($dir, $this->anyLettersProbe() . <<<'PS1'
            $written = Set-TabularrStartupShortcut -LogonUser $sid -AppDir $app -Users $noHives 6>$null
            "written: $written"
            $link = (New-Object -ComObject Shell.Application).NameSpace($startup).ParseName('Tabularr Server.lnk').GetLink
            "the target is the launcher: $($link.Path -eq "$app\deploy\windows\shell\TabularrRun.exe")"
            $starter = '"' + (Join-Path $app 'deploy\windows\start-app.ps1') + '"'
            "the arguments name the starter: $($link.Arguments.Contains($starter))"
            Remove-TabularrSignInShortcuts -AppDir $app -Shape desktop -Users $noHives *> $null
            "left: $(@(Get-ChildItem -LiteralPath $startup -Filter *.lnk).Count)"
            PS1);

        self::assertSame("written: True\nthe target is the launcher: True\nthe arguments name the starter: True\nleft: 0", $output);
    }

    /**
     * The Desktop app writes the shortcut through IShellLinkW, which keeps every letter, so
     * removing the shape reads its target whole and removes the shortcut of a program folder
     * named with letters outside the ANSI code page, rather than leaving it to start a program
     * that is gone at every sign-in.
     */
    public function testRemovingAShapeReadsTheTargetOfAShortcutTheAppWrote(): void
    {
        $dir = $this->createTemporaryDirectory('sign-in-app-written');

        $output = $this->powershell($dir, $this->anyLettersProbe() . <<<'PS1'
            Add-Type -TypeDefinition @'
            using System;
            using System.Runtime.InteropServices;
            using System.Runtime.InteropServices.ComTypes;
            [ComImport, Guid("000214F9-0000-0000-C000-000000000046"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
            interface IAppShellLink {
                void GetPath(IntPtr a, int b, IntPtr c, uint d); void GetIDList(out IntPtr a); void SetIDList(IntPtr a);
                void GetDescription(IntPtr a, int b); void SetDescription([MarshalAs(UnmanagedType.LPWStr)] string a);
                void GetWorkingDirectory(IntPtr a, int b); void SetWorkingDirectory([MarshalAs(UnmanagedType.LPWStr)] string a);
                void GetArguments(IntPtr a, int b); void SetArguments([MarshalAs(UnmanagedType.LPWStr)] string a);
                void GetHotkey(out short a); void SetHotkey(short a); void GetShowCmd(out int a); void SetShowCmd(int a);
                void GetIconLocation(IntPtr a, int b, out int c); void SetIconLocation([MarshalAs(UnmanagedType.LPWStr)] string a, int b);
                void SetRelativePath([MarshalAs(UnmanagedType.LPWStr)] string a, uint b); void Resolve(IntPtr a, uint b);
                void SetPath([MarshalAs(UnmanagedType.LPWStr)] string a);
            }
            [ComImport, Guid("00021401-0000-0000-C000-000000000046")] class AppShellLink { }
            public static class AppWrittenLink {
                public static void Write(string path, string target) {
                    var link = (IAppShellLink) new AppShellLink();
                    link.SetPath(target);
                    ((IPersistFile) link).Save(path, true);
                }
            }
            '@
            New-Item -ItemType Directory -Path $startup -Force | Out-Null
            [AppWrittenLink]::Write((Join-Path $startup 'Tabularr Server.lnk'), "$app\deploy\windows\shell\TabularrRun.exe")
            "before: $(@(Get-ChildItem -LiteralPath $startup -Filter *.lnk).Count)"
            Remove-TabularrSignInShortcuts -AppDir $app -Shape desktop -Users $noHives *> $null
            "left: $(@(Get-ChildItem -LiteralPath $startup -Filter *.lnk).Count)"
            PS1);

        self::assertSame("before: 1\nleft: 0", $output);
    }

    /**
     * The helpers of a test whose program folder is named with accented, Cyrillic, Japanese, and
     * emoji letters, with every account's Startup folder under the test's own directory and no
     * account's registry loaded.
     */
    private function anyLettersProbe(): string
    {
        return <<<'PS1'
            . (Join-Path $windows 'startup-shortcut.ps1')
            $startup = Join-Path $PSScriptRoot 'startup'
            function Get-TabularrStartupFolder { param([string] $LogonUser) return $startup }
            $noHives = 'Registry::HKEY_USERS\TabularrStartupTestNoHive'
            $odd = 'Tabularr M' + [char] 0xE9 + 'dias ' + (-join ([char[]] (0x424, 0x438, 0x43B, 0x44C, 0x43C, 0x44B))) + ' ' + [char] 0x6771 + [char] 0x4EAC + ' ' + [char]::ConvertFromUtf32(0x1F600)
            $app = Join-Path $PSScriptRoot $odd
            foreach ($file in 'shell\TabularrRun.exe', 'start-app.ps1') {
                New-Item -ItemType File -Path "$app\deploy\windows\$file" -Force | Out-Null
            }
            $sid = (Get-ChildItem 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList' | Select-Object -First 1).PSChildName

            PS1;
    }

    /**
     * The helpers of a switch test, over `$hives` in place of HKEY_USERS, where the first three
     * accounts of `$sids` have a hive.
     */
    private function switchProbe(string $hives): string
    {
        return sprintf(<<<'PS1'
            . (Join-Path $windows 'startup-shortcut.ps1')
            function Get-TabularrStartupFolder { param([string] $LogonUser) return (Join-Path $PSScriptRoot $LogonUser) }
            $hives = '%s'
            $app = Join-Path $PSScriptRoot 'app'
            $sids = @(Get-ChildItem 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList' | Select-Object -First 4 | ForEach-Object { $_.PSChildName })
            foreach ($sid in $sids[0, 1, 2]) { New-Item -Path "$hives\$sid\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder" -Force | Out-Null }
            function New-Switch([string] $sid, [string] $name) {
                New-ItemProperty -Path "$hives\$sid\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder" -Name $name -PropertyType Binary -Force -Value ([byte[]] (3, 0, 0, 0)) | Out-Null
            }
            function Get-Switches {
                $found = @()
                foreach ($i in 0, 1, 2) {
                    $key = Get-Item "$hives\$($sids[$i])\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder"
                    foreach ($name in @($key.GetValueNames() | Sort-Object)) { $found += "$i $name" }
                }
                return ($found -join ', ')
            }
            $links = New-Object -ComObject WScript.Shell
            function New-Link([string] $sid, [string] $name, [string] $target) {
                $folder = Join-Path $PSScriptRoot $sid
                New-Item -ItemType Directory -Path $folder -Force | Out-Null
                $link = $links.CreateShortcut((Join-Path $folder $name))
                $link.TargetPath = $target
                $link.Save()
            }

            PS1, $hives);
    }

    /** The tray's check, the tray's words about coming back and the window read one switch. */
    public function testTheTrayAndTheWindowReadTheSwitch(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        self::assertStringContainsString('signInItem.Checked = SignIn.IsOn(shape);', $tray);
        self::assertStringContainsString('? ComingBackText(SignIn.IsOn("desktop"), "at your next sign-in")', $tray);

        $reader = $this->read('deploy/windows/shell/tray/SignIn.cs');
        self::assertStringContainsString('&& !SwitchedOff(StartupApproved, name);', $reader);

        $key = 'Software\\Microsoft\\Windows\\CurrentVersion\\Explorer\\StartupApproved\\StartupFolder';
        self::assertStringContainsString('@"' . $key . '"', $reader);
        self::assertStringContainsString(str_replace('\\', '\\\\', $key), $this->read('desktop/src/settings.rs'));
        self::assertStringContainsString('forget_switch(STARTUP_APPROVED, name);', $this->read('desktop/src/settings.rs'), 'Turning the setting on leaves Windows skipping the shortcut.');
    }

    private function powershell(string $dir, string $body): string
    {
        $script = $dir . '/probe.ps1';
        $windows = str_replace('/', '\\', dirname(__DIR__, 3) . '/deploy/windows');
        file_put_contents($script, "\$ErrorActionPreference = 'Stop'\n\$windows = '$windows'\n" . $body);
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script]);
        $process->setTimeout(null);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return trim(str_replace("\r", '', $process->getOutput()));
    }

    private function read(string $relative): string
    {
        return str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $relative));
    }
}
