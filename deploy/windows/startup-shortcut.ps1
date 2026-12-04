<#
.SYNOPSIS
    The Startup shortcut that starts Tabularr Server when a user signs in.

.DESCRIPTION
    Dot-sourced by the installer's post-install.ps1, by install-service.ps1 and
    install-logon-task.ps1, which remove every user's sign-in shortcut, and by
    verify-install.ps1. It is the second implementation of this shortcut. The first is in the
    Desktop app itself, in desktop\src\settings.rs, which is what a user drives when they check
    "Start the Server when I sign in" in Settings > Desktop.

    The two agree on the name and the target, or the app writes one shortcut and reads
    another, which is a settings page whose checkbox does not stick or a duplicate that starts a
    second supervisor at every sign-in. Gated by
    AppStartSurfaceDeploymentTest::testTheLogonShortcutIsSpelledTheSameWayInBothLanguages.

    The installer needs its own copy for the upgrade. An install in the older logon mode had
    a task with a logon trigger, and the shape conversion removes that trigger, so without
    writing this an upgrade stops starting the Server at sign-in for the users who chose it.
    The installer knows it is migrating, because the .iss reads the trigger before
    PrepareToInstall unregisters the task, and the app cannot know, because by the time it
    runs the evidence is gone.

    The installer is not the user, and the Startup folder belongs to the user.
    post-install.ps1 runs elevated as whichever administrator approved the UAC prompt, which
    on a managed machine is a different account from the person at the keyboard, the
    distinction tabularr.iss documents for the task's principal.
    [Environment]::GetFolderPath('Startup') here would name the administrator's Startup
    folder, and the shortcut would start a Server in the wrong session or in no session. The
    account is therefore resolved to a SID, the SID to a profile directory, and the shortcut
    written there.

    Folder redirection, from a roaming or GPO-redirected Start Menu, is not followed,
    because the profile layout is read from the registry rather than from the redirected
    target. That is rare on a home media box and a wrong shortcut is cosmetic, because the
    user can check the box in the app, which resolves the folder from inside their own
    session.
#>

# The file name in the Startup folder. It is frozen, because desktop\src\settings.rs writes
# and deletes this exact name and verify-install.ps1 asserts it.
$script:TabularrStartupShortcutName = 'Tabularr Server.lnk'

# The Service shape's sign-in shortcut, which opens the window and the tray icon. Only the app
# writes it, in desktop\src\settings.rs, and Remove-TabularrSignInShortcuts below removes it.
$script:TabularrWindowShortcutName = 'Tabularr.lnk'

# Shortcuts are written and read through the shell's IShellLinkW, as desktop\src\settings.rs
# writes them, rather than through WScript.Shell. WScript.Shell refuses a target whose letters
# the PC's ANSI code page cannot write, such as a Cyrillic, a Japanese, or an emoji letter on an
# English Windows, and writes such letters in the arguments as question marks, so in a program
# folder named with them it wrote no sign-in shortcut, and it read the target of a shortcut the
# app wrote with question marks, so the shortcut was left behind when the shape was removed.
function Initialize-TabularrShortcutType {
    if ('TabularrShortcuts.Link' -as [type]) {
        return
    }
    Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.Runtime.InteropServices.ComTypes;
using System.Text;

namespace TabularrShortcuts
{
    [ComImport, Guid("000214F9-0000-0000-C000-000000000046"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    interface IShellLinkW
    {
        void GetPath([Out, MarshalAs(UnmanagedType.LPWStr)] StringBuilder file, int size, IntPtr findData, uint flags);
        void GetIDList(out IntPtr idList);
        void SetIDList(IntPtr idList);
        void GetDescription([Out, MarshalAs(UnmanagedType.LPWStr)] StringBuilder name, int size);
        void SetDescription([MarshalAs(UnmanagedType.LPWStr)] string name);
        void GetWorkingDirectory([Out, MarshalAs(UnmanagedType.LPWStr)] StringBuilder dir, int size);
        void SetWorkingDirectory([MarshalAs(UnmanagedType.LPWStr)] string dir);
        void GetArguments([Out, MarshalAs(UnmanagedType.LPWStr)] StringBuilder args, int size);
        void SetArguments([MarshalAs(UnmanagedType.LPWStr)] string args);
        void GetHotkey(out short hotkey);
        void SetHotkey(short hotkey);
        void GetShowCmd(out int showCmd);
        void SetShowCmd(int showCmd);
        void GetIconLocation([Out, MarshalAs(UnmanagedType.LPWStr)] StringBuilder path, int size, out int index);
        void SetIconLocation([MarshalAs(UnmanagedType.LPWStr)] string path, int index);
        void SetRelativePath([MarshalAs(UnmanagedType.LPWStr)] string path, uint reserved);
        void Resolve(IntPtr window, uint flags);
        void SetPath([MarshalAs(UnmanagedType.LPWStr)] string file);
    }

    [ComImport, Guid("00021401-0000-0000-C000-000000000046")]
    class ShellLink { }

    public static class Link
    {
        public static void Write(string path, string target, string arguments, string workingDirectory, string description)
        {
            IShellLinkW link = (IShellLinkW) new ShellLink();
            link.SetPath(target);
            link.SetArguments(arguments);
            link.SetWorkingDirectory(workingDirectory);
            link.SetDescription(description);
            ((IPersistFile) link).Save(path, true);
        }

        // The target as it is stored, without following the shortcut to where the file is now.
        public static string Target(string path)
        {
            IShellLinkW link = (IShellLinkW) new ShellLink();
            ((IPersistFile) link).Load(path, 0);
            StringBuilder target = new StringBuilder(32768);
            link.GetPath(target, target.Capacity, IntPtr.Zero, 4);
            return target.ToString();
        }
    }
}
'@
}

# That user's Startup folder, or '' when it cannot be resolved.
#
# -LogonUser is accepted as either a qualified name or a raw SID string, because the two
# callers hand over different things. post-install.ps1 passes the account the wizard
# resolved, as MACHINE\user, while the uninstall path reads the scheduled task's own
# principal, which Task Scheduler stores as a SID. Translating a SID string as though it
# were a name throws, and the symptom is a Startup shortcut left behind pointing at a
# program that no longer exists.
function Get-TabularrStartupFolder {
    param(
        [Parameter(Mandatory = $true)] [string] $LogonUser
    )

    $sid = Get-TabularrStartupSid $LogonUser
    if ($sid -eq '') {
        return ''
    }

    $profilePath = $null
    try {
        $key = "HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\$sid"
        $profilePath = (Get-ItemProperty -Path $key -Name 'ProfileImagePath' -ErrorAction Stop).ProfileImagePath
    } catch {
        # No profile means the account has never signed in on this machine, so there is no
        # Startup folder to write into and nothing to migrate.
        return ''
    }

    if ([string]::IsNullOrWhiteSpace($profilePath) -or -not (Test-Path -LiteralPath $profilePath)) {
        return ''
    }

    # These four segments are not localized on disk. They have been fixed since Vista, and
    # only their display names are translated, through desktop.ini. Building the path is
    # therefore safe, and it is the only option, because SHGetKnownFolderPath resolves the
    # calling user's folders, which is the thing that is wrong here.
    return (Join-Path $profilePath 'AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup')
}

# Clears Windows' own switch for a sign-in shortcut of one account.
#
# Task Manager and Settings keep a switched-off shortcut's file and record the choice in the
# account's registry under the shortcut's name, where app-port.ps1 reads it. Windows would skip
# a shortcut written later under that name. Only a signed-in account's registry is loaded, and
# Setup loads no other account's. The switch of an account that is not signed in stays until the
# account turns the setting on in Tabularr, or Setup writes its shortcut while it is signed in.
function Clear-TabularrStartupSwitch {
    param(
        [Parameter(Mandatory = $true)] [string] $Sid,
        [Parameter(Mandatory = $true)] [string] $ShortcutName,
        [string] $Users = 'Registry::HKEY_USERS',
        [string] $LogPrefix = '[startup-shortcut]'
    )

    $hive = "$Users\$Sid"
    if (-not (Test-Path -LiteralPath $hive)) {
        Write-Host "$LogPrefix left Windows' switch for $ShortcutName of $Sid as it is, because that account is not signed in"
        return
    }
    $key = "$hive\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder"
    try {
        $null = Get-ItemPropertyValue -LiteralPath $key -Name $ShortcutName -ErrorAction Stop
    } catch {
        return
    }
    try {
        Remove-ItemProperty -LiteralPath $key -Name $ShortcutName -ErrorAction Stop
        Write-Host "$LogPrefix cleared Windows' switch for $ShortcutName of $Sid"
    } catch {
        Write-Host "$LogPrefix could not clear Windows' switch for $ShortcutName of $Sid ($($_.Exception.Message))"
    }
}

# The account's SID, from a qualified name or a SID string, or '' when it has none.
function Get-TabularrStartupSid([string] $LogonUser) {
    if ($LogonUser -match '^S-1-') {
        return $LogonUser
    }
    try {
        return (New-Object System.Security.Principal.NTAccount($LogonUser)).Translate(
            [System.Security.Principal.SecurityIdentifier]).Value
    } catch {
        return ''
    }
}

# Remove one shape's sign-in shortcut from every profile on this machine, with Windows' own switch
# for it, so a later install starts where its choice says.
#
# install-service.ps1 -Uninstall calls it for the Service shape's and install-logon-task.ps1
# -Uninstall for the Desktop shape's, which both run at uninstall and when Setup moves the
# machine to the other shape. Nothing in the other shape reads the shortcut, and after an
# uninstall there is nothing for it to open, so a shortcut left behind would run at every
# sign-in with no setting showing it, or fail. Each user wrote theirs in their own session, so
# this walks every profile rather than the caller's or the task's. A file under that name that
# does not open this installation's program is somebody else's and is left alone.
function Remove-TabularrSignInShortcuts {
    param(
        [Parameter(Mandatory = $true)] [string] $AppDir,
        [Parameter(Mandatory = $true)] [ValidateSet('desktop', 'service')] [string] $Shape,
        [string] $Users = 'Registry::HKEY_USERS',
        [string] $LogPrefix = '[startup-shortcut]'
    )

    $name = $script:TabularrWindowShortcutName
    $program = Join-Path $AppDir 'deploy\windows\shell\TabularrShell.exe'
    if ($Shape -eq 'desktop') {
        $name = $script:TabularrStartupShortcutName
        $program = Join-Path $AppDir 'deploy\windows\shell\TabularrRun.exe'
    }
    $profiles = @(Get-ChildItem -Path 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList' -ErrorAction SilentlyContinue)

    foreach ($entry in $profiles) {
        $folder = Get-TabularrStartupFolder -LogonUser $entry.PSChildName
        if ([string]::IsNullOrWhiteSpace($folder)) {
            continue
        }
        $shortcut = Join-Path $folder $name
        if (-not (Test-Path -LiteralPath $shortcut)) {
            Clear-TabularrStartupSwitch -Sid $entry.PSChildName -ShortcutName $name -Users $Users -LogPrefix $LogPrefix
            continue
        }

        $target = ''
        try {
            Initialize-TabularrShortcutType
            $target = [TabularrShortcuts.Link]::Target($shortcut)
        } catch {
            $target = ''
        }
        if ($target -ne $program) {
            Write-Host "$LogPrefix left $shortcut, which opens '$target' rather than this installation"
            continue
        }

        Remove-Item -LiteralPath $shortcut -Force -ErrorAction SilentlyContinue
        if (Test-Path -LiteralPath $shortcut) {
            Write-Host "$LogPrefix could not remove $shortcut"
        } else {
            Write-Host "$LogPrefix removed $shortcut"
            Clear-TabularrStartupSwitch -Sid $entry.PSChildName -ShortcutName $name -Users $Users -LogPrefix $LogPrefix
        }
    }
}

# Create or remove the shortcut for that user. Returns $true when the folder ended up in the
# state that was asked for.
#
# It runs TabularrRun.exe rather than powershell.exe, and start-app.ps1 with
# -ServerOnly:
#   - TabularrRun.exe is a GUI-subsystem launcher, so no console flashes at sign-in.
#     powershell.exe is a console application and shows one before -WindowStyle Hidden can
#     be read, at every boot.
#   - -ServerOnly is what makes this start the Server rather than the window.
#     start-app.ps1's ordinary Desktop-shape answer is to open TabularrShell.exe, which
#     at sign-in would put a window on screen that nobody asked for.
#
# Removing the shortcut clears Windows' own switch for it. Writing it clears the switch only with
# -NewInstall, because an update keeps what the user chose in Windows.
function Set-TabularrStartupShortcut {
    param(
        [Parameter(Mandatory = $true)] [string] $LogonUser,
        [Parameter(Mandatory = $true)] [string] $AppDir,
        [bool] $Enabled = $true,
        [switch] $NewInstall,
        [string] $Users = 'Registry::HKEY_USERS',
        [string] $LogPrefix = '[startup-shortcut]'
    )

    $folder = Get-TabularrStartupFolder -LogonUser $LogonUser
    if ([string]::IsNullOrWhiteSpace($folder)) {
        Write-Host "$LogPrefix could not find a Startup folder for $LogonUser; skipping"
        return $false
    }

    $shortcut = Join-Path $folder $script:TabularrStartupShortcutName

    if (-not $Enabled) {
        if (Test-Path -LiteralPath $shortcut) {
            Remove-Item -LiteralPath $shortcut -Force -ErrorAction SilentlyContinue
        }
        if (Test-Path -LiteralPath $shortcut) {
            return $false
        }
        Clear-TabularrStartupSwitch -Sid (Get-TabularrStartupSid $LogonUser) -ShortcutName $script:TabularrStartupShortcutName -Users $Users -LogPrefix $LogPrefix
        return $true
    }

    $launcher = Join-Path $AppDir 'deploy\windows\shell\TabularrRun.exe'
    $starter  = Join-Path $AppDir 'deploy\windows\start-app.ps1'

    if (-not (Test-Path -LiteralPath $launcher)) {
        Write-Host "$LogPrefix $launcher is missing; not writing a shortcut that would flash a console"
        return $false
    }
    if (-not (Test-Path -LiteralPath $starter)) {
        Write-Host "$LogPrefix $starter is missing; nothing to point the shortcut at"
        return $false
    }

    if (-not (Test-Path -LiteralPath $folder)) {
        New-Item -ItemType Directory -Path $folder -Force | Out-Null
    }

    try {
        Initialize-TabularrShortcutType
        $arguments = ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden ' +
            '-File "' + $starter + '" -ServerOnly -Quiet')
        # The working folder is outside the program folder, which Windows cannot remove while a
        # process has it as its own.
        [TabularrShortcuts.Link]::Write($shortcut, $launcher, $arguments, '%USERPROFILE%', 'Start Tabularr Server when I sign in')
    } catch {
        Write-Host "$LogPrefix could not write $shortcut ($($_.Exception.Message))"
        return $false
    }

    Write-Host "$LogPrefix wrote $shortcut"
    if ($NewInstall) {
        Clear-TabularrStartupSwitch -Sid (Get-TabularrStartupSid $LogonUser) -ShortcutName $script:TabularrStartupShortcutName -Users $Users -LogPrefix $LogPrefix
    }
    return (Test-Path -LiteralPath $shortcut)
}
