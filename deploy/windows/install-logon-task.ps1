<#
.SYNOPSIS
    Register Tabularr as a per-user scheduled task, so the Server runs inside that
    user's session. The task has no trigger, and the Startup shortcut or the app starts it.

.DESCRIPTION
    The twin of install-service.ps1 for the Desktop shape, which puts the Server inside a
    user's session rather than in a service's own.

    It exists because of one Windows rule: a drive letter, and a virtual drive's UNC name,
    belongs to the logon session that created it. No service logon session has the user's
    `Z:`, whichever account the service runs as, so a library on a RaiDrive, rclone or
    Google Drive mount is reachable only by an app running inside the session that owns the
    mount.

    The task is always registered without a trigger. When Windows starts the Server is a
    Startup shortcut the user toggles in Settings > Desktop without reinstalling anything,
    rather than a property of the installation. A new Desktop install gets that shortcut
    from post-install.ps1, so the Server is up from the next sign-in until the user turns it
    off. See docs/DESKTOP.md "Starting", and deploy/windows/README.md,
    "Why on-by-default is right".

    This renders deploy\windows\tabularr-task.xml for this machine and registers it.
    The action is deploy\run-app.ps1, as the service's is. The template's comments say why
    every setting in it is the way it is, and in particular why the task runs at
    LeastPrivilege.

    Run it from an elevated PowerShell, because registering a task that runs as another
    account needs administrator rights, and so does granting the data root.

.PARAMETER FrankenPhp
    Path to frankenphp.exe.

.PARAMETER DataDir
    The app data root, where config.json, the databases and the logs live.

.PARAMETER Caddyfile
    The rendered Caddyfile to serve. Defaults to <app root>\Caddyfile.

.PARAMETER LogonUser
    The account whose session the app runs in, qualified as `MACHINE\user` or
    `DOMAIN\user`. A bare name is qualified with this computer. It is the account whose
    drive mappings the app can see, so it is the account the person logs in as rather than
    the one that approved the UAC prompt.

    It is granted Modify on -DataDir, because the app runs as it and post-install.ps1 has
    restricted that folder to SYSTEM and Administrators. The account can therefore read
    config.json, with the Mercure signing keys and the auth policy, and the database, with
    the login credential. That follows from the mode, is stated on the installer's mode
    page, and is why the default install grants nobody.

.PARAMETER TaskName
    Scheduled task name. Defaults to "Tabularr", which the tray and the installer use
    too.

.PARAMETER NoStart
    Accepted and ignored, because this script never starts the task. See the note at the
    bottom of the file. It is kept so existing callers, the installer among them, keep
    working.

.PARAMETER Uninstall
    End and unregister the task instead of installing it. With no task it reports that and
    exits zero, because the uninstaller calls this whichever mode was installed.

.EXAMPLE
    deploy\windows\install-logon-task.ps1 -FrankenPhp C:\...\frankenphp.exe -DataDir C:\ProgramData\Tabularr -LogonUser MYPC\me

.EXAMPLE
    deploy\windows\install-logon-task.ps1 -Uninstall
#>
[CmdletBinding()]
param(
    [string] $FrankenPhp,
    [string] $DataDir,
    [string] $Caddyfile,
    [string] $LogonUser,
    [string] $TaskName = 'Tabularr',
    [switch] $NoStart,
    [switch] $Uninstall,
    [switch] $KeepStartupShortcut
)

$ErrorActionPreference = 'Stop'

$appRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)

. (Join-Path $PSScriptRoot 'stop-install-processes.ps1')
. (Join-Path $PSScriptRoot 'grant-data-root.ps1')
. (Join-Path $PSScriptRoot 'startup-shortcut.ps1')

function Write-Log([string] $message) {
    Write-Host "[install-logon-task] $message"
}

function Get-TabularrTask([string] $name) {
    try {
        return Get-ScheduledTask -TaskName $name -ErrorAction Stop
    } catch {
        return $null
    }
}

# Uninstall, tolerantly. The uninstaller and the installer's PrepareToInstall both call this
# and install-service.ps1 -Uninstall, because only one of the two modes is present and
# neither knows which, so an absent task is a normal outcome rather than a failure.
if ($Uninstall) {
    # Every user's "start the Server when I sign in" shortcut, whether or not the task is still
    # registered. The task names one account, and another administrator of the machine can have
    # checked it, as can the account an earlier install ran for. Left behind, it tries to start a
    # deleted program at every sign-in.
    #
    # It cannot be an [UninstallDelete] line in the .iss as the tray's is. That one lives in
    # {commonstartup}, while this is per-user so the app can toggle it without elevation,
    # and Inno's {userstartup} resolves to whichever administrator is running the
    # uninstaller rather than the person the app was installed for.
    #
    # -KeepStartupShortcut covers the upgrade. The installer's PrepareToInstall calls this
    # script to clear the way for new files, so without the distinction every upgrade
    # switches off "start the Server when I sign in" for anyone who turned it on in the app,
    # and nothing else records that setting. A real uninstall passes nothing and the
    # shortcut goes.
    if (-not $KeepStartupShortcut) {
        Remove-TabularrSignInShortcuts -AppDir $appRoot -Shape 'desktop' -LogPrefix '[install-logon-task]'
    }

    $existing = Get-TabularrTask $TaskName
    if ($null -eq $existing) {
        Write-Log "no scheduled task named '$TaskName'; nothing to remove"
        Stop-TabularrInstallProcesses -AppRoot $appRoot -LogPrefix '[install-logon-task]'
        return
    }

    Write-Log 'ending the task'
    # Ends the action process and the tree Task Scheduler put in its job object. The
    # detached workers are not in it, which is what the sweep below is for.
    #
    # The supervisor is not in it either, because run-app.ps1 is launched detached, so this
    # call alone leaves it and frankenphp running. That is why the tray and the shell stop
    # the app by writing a power intent. This caller is an uninstall, and
    # Stop-TabularrInstallProcesses below sweeps by full image path, which reaches
    # everything a graceful stop would and everything it would not. Asking politely first
    # and waiting for a drain would only delay removing the files, so this one stays a
    # sweep rather than a power intent.
    try { Stop-ScheduledTask -TaskName $TaskName -ErrorAction Stop } catch {
        Write-Log "could not end the task ($($_.Exception.Message)); unregistering anyway"
    }

    # The account the task runs for loses its shortcut whatever program it opens, because
    # that is the account this install wrote it for. The task's own principal is read before
    # unregistering, because it is the only record of that account.
    if (-not $KeepStartupShortcut) {
        $registeredFor = ''
        try { $registeredFor = $existing.Principal.UserId } catch { }
        if (-not [string]::IsNullOrWhiteSpace($registeredFor)) {
            Set-TabularrStartupShortcut -LogonUser $registeredFor -AppDir $appRoot -Enabled $false `
                -LogPrefix '[install-logon-task]' | Out-Null
        }
    }

    Write-Log 'unregistering'
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false

    Stop-TabularrInstallProcesses -AppRoot $appRoot -LogPrefix '[install-logon-task]'
    Write-Log 'done'
    return
}

# Install.
foreach ($pair in @(@('FrankenPhp', $FrankenPhp), @('DataDir', $DataDir), @('LogonUser', $LogonUser))) {
    if ([string]::IsNullOrWhiteSpace($pair[1])) {
        throw "-$($pair[0]) is required when installing."
    }
}
if (-not (Test-Path $FrankenPhp)) { throw "frankenphp.exe not found at $FrankenPhp" }

if ([string]::IsNullOrWhiteSpace($Caddyfile)) {
    # The rendered Caddyfile lives in the data root, beside the rendered php.ini and for the
    # same reason: it is generated per machine, so the program directory holds nothing the
    # runtime writes. App\Config\AppDataRoot::caddyfilePath() is the authority.
    $Caddyfile = Join-Path $DataDir 'runtime\Caddyfile'
}
if (-not (Test-Path $Caddyfile)) {
    throw "Caddyfile not found at $Caddyfile - render one with: php bin/render-caddyfile.php --write"
}

# A bare name means an account on this computer. Everything else is left alone, because
# DOMAIN\user and NT AUTHORITY\... are already qualified.
if ($LogonUser -notmatch '\\') {
    $LogonUser = $env:COMPUTERNAME + '\' + $LogonUser
}

# Resolve the account before anything is written. An account that does not exist otherwise
# surfaces as a Register-ScheduledTask failure whose message names neither the account nor
# the reason, at the end of an install wizard.
try {
    $sid = (New-Object System.Security.Principal.NTAccount($LogonUser)).Translate(
        [System.Security.Principal.SecurityIdentifier])
    Write-Log "logon user $LogonUser resolves to $($sid.Value)"
} catch {
    throw ("-LogonUser '$LogonUser' is not an account on this machine or its domain. " +
        "Use the account you actually sign in with, qualified as MACHINE\user or DOMAIN\user.")
}

# The data root exists before the app starts, because creating it lazily under a different
# account is how two data roots appear on one box.
if (-not (Test-Path $DataDir)) {
    New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
    Write-Log "created data root $DataDir"
}
foreach ($sub in @('logs', 'runtime')) {
    $path = Join-Path $DataDir $sub
    if (-not (Test-Path $path)) { New-Item -ItemType Directory -Path $path -Force | Out-Null }
}

# Pre-flight the Caddyfile's docroot, for the reason install-service.ps1 does. Without it
# frankenphp exits 1 with `unable to resolve root symlink`, the supervisor burns its five
# restart attempts on a fault no retry can fix, and the user is left with a task that will
# not stay up and one useful line buried in a log. Task Scheduler retries nothing here,
# because <RestartOnFailure> does not fire on a non-zero action exit. See
# tabularr-task.xml.
$caddyText = Get-Content -Path $Caddyfile -Raw -Encoding UTF8
$rootMatch = [regex]::Match($caddyText, '(?m)^\s*root\s+\*\s+(.+?)\s*$')
if ($rootMatch.Success) {
    $docRoot = $rootMatch.Groups[1].Value.Trim('"')
    if (-not (Test-Path $docRoot)) {
        throw "The Caddyfile at $Caddyfile serves '$docRoot', which does not exist on this machine. " +
              "Render it from this install, which serves the folder the renderer runs from: php bin/render-caddyfile.php --write"
    }
    Write-Log "caddyfile docroot ok: $docRoot"
} else {
    Write-Log "warning: no 'root *' directive found in $Caddyfile - cannot pre-check the docroot"
}

# The account reads its own config.json and writes the databases and logs.
# post-install.ps1 restricts the data root to SYSTEM and Administrators, so without this the
# app starts and dies at every logon complaining about config.json rather than about
# permissions. Modify rather than Full, because nothing here rewrites the folder's
# permissions.
Grant-TabularrDataRootAccess -Account $LogonUser -DataDir $DataDir -Rights 'M' -LogPrefix '[install-logon-task]'

# The grant is then proved, because in this mode it is the difference between an install
# that works and one that dies at every logon. Grant-TabularrDataRootAccess reports a
# failure and swallows it, which is right for its other caller, where a service account is
# an optional extra, and wrong here: without this ACE the app cannot open its own
# config.json, and the symptom is a task that starts, exits, is retried three times and
# leaves a line in a log the user has no reason to open. Failing the install puts it in the
# wizard's error box, which names install.log.
#
# The comparison is by SID rather than by name, because the ACE may come back as a raw
# SecurityIdentifier, the name may be localized, and matching 'MYPC\me' against 'me' would
# pass on the wrong thing.
foreach ($dataRootFolder in @(Get-TabularrDataRootFolders $DataDir)) {
    $granted = $false
    try {
        foreach ($ace in (Get-Acl -LiteralPath $dataRootFolder).Access) {
            $identity = $ace.IdentityReference
            if ($identity -is [System.Security.Principal.SecurityIdentifier]) {
                $aceSid = $identity.Value
            } else {
                try {
                    $aceSid = $identity.Translate([System.Security.Principal.SecurityIdentifier]).Value
                } catch {
                    continue
                }
            }
            if ($aceSid -eq $sid.Value) {
                $granted = $true
                break
            }
        }
    } catch {
        throw ("Could not read back the permissions on $dataRootFolder ($($_.Exception.Message)). " +
            "Tabularr runs as $LogonUser and must be able to read its own files there.")
    }

    if (-not $granted) {
        throw ("$LogonUser was not granted access to $dataRootFolder, so Tabularr would fail to start at " +
            "every logon complaining about its files rather than about permissions. Grant it by " +
            "hand from an elevated PowerShell and run this script again: " +
            "icacls `"$dataRootFolder`" /grant `"${LogonUser}:(OI)(CI)M`"")
    }
}
Write-Log "confirmed $LogonUser can reach $DataDir"

# The substituted values land inside XML text nodes and are escaped, because an install path
# containing `&` would otherwise render a manifest Task Scheduler rejects with an opaque
# error.
function ConvertTo-XmlEscaped([string] $value) {
    return [System.Security.SecurityElement]::Escape($value)
}

# Where run-app.ps1 writes the supervisor's own output. Nothing captures it in this mode,
# because there is no WinSW <logpath>, and the console it would print to is hidden. The name
# matches the service mode's, so deploy\windows\README.md points at one file either way.
$supervisorLog = Join-Path $DataDir 'logs\tabularr.out.log'

# What Task Scheduler launches: TabularrRun.exe when it is there, powershell.exe when it
# is not.
#
# The launcher is why no console flashes when the app starts. powershell.exe is a console
# application, so Windows shows its console before the first argument is read, and
# `-WindowStyle Hidden` and run-app.ps1's -HideConsole are early enough to shorten that and
# not to stop it. A GUI-subsystem process has no console to show. See
# deploy\windows\shell\TabularrRun.cs.
#
# The fallback is for a development checkout, where deploy\windows\shell\dist has never been
# built, because the exe is a build artifact rather than a tracked file. Registering the task
# does not fail over a cosmetic, and it says when it registers the worse task. A packaged
# install always has the exe, because build-installer.ps1 fails the build without it.
$taskCommand = Join-Path $PSScriptRoot 'shell\TabularrRun.exe'
if (-not (Test-Path $taskCommand)) {
    Write-Log "warning: $taskCommand is missing, so the task will run powershell.exe directly"
    Write-Log '         (a console window will flash when Tabularr starts; build it with deploy\windows\shell\build-shell.ps1)'
    $taskCommand = 'powershell.exe'
} else {
    Write-Log "task action: $taskCommand"
}

$template = Join-Path $PSScriptRoot 'tabularr-task.xml'
# -Encoding UTF8 is required, because the template is BOM-less UTF-8 and a bare Get-Content
# reads it as ANSI and mojibakes any non-ASCII in the description.
$rendered = (Get-Content -Path $template -Raw -Encoding UTF8).
    Replace('{{TASK_COMMAND}}', (ConvertTo-XmlEscaped $taskCommand)).
    Replace('{{TASK_USER}}', (ConvertTo-XmlEscaped $LogonUser)).
    Replace('{{APP_ROOT}}', (ConvertTo-XmlEscaped $appRoot)).
    Replace('{{FRANKENPHP_EXE}}', (ConvertTo-XmlEscaped $FrankenPhp)).
    Replace('{{CADDYFILE}}', (ConvertTo-XmlEscaped $Caddyfile)).
    Replace('{{DATA_ROOT}}', (ConvertTo-XmlEscaped $DataDir)).
    Replace('{{SUPERVISOR_LOG}}', (ConvertTo-XmlEscaped $supervisorLog))

# Every placeholder has to be gone. A typo in a name above leaves `{{SOMETHING}}` in the
# XML, and Task Scheduler accepts it inside an <Arguments> string, so the app launches with
# a literal `-DataDir "{{DATA_ROOT}}"`, PowerShell takes the braces as the path, and the
# supervisor exits before starting anything, when the only log is one nobody has been given
# a reason to open.
$leftover = [regex]::Match($rendered, '\{\{[A-Z_]+\}\}')
if ($leftover.Success) {
    throw "The task manifest still contains the placeholder $($leftover.Value) after rendering. This is a bug in install-logon-task.ps1, not a machine problem."
}

# Registered from the XML string rather than from a file. `schtasks /Create /XML` requires
# the file to be UTF-16 and rejects UTF-8 with "The task XML is malformed", which the
# template's own `encoding="UTF-16"` declaration would lie about. Passing the text to
# Register-ScheduledTask removes the encoding question.
#
# -Force replaces an existing registration, so a repair or a mode switch does not need the
# old one removed first.
Write-Log "registering scheduled task '$TaskName' for $LogonUser"
Register-ScheduledTask -TaskName $TaskName -Xml $rendered -Force | Out-Null

$registered = Get-TabularrTask $TaskName
if ($null -eq $registered) {
    throw "The scheduled task '$TaskName' was not registered, and Register-ScheduledTask did not say why."
}
Write-Log 'registered; the task has no trigger, so the Startup shortcut or Tabularr starts it'

# Registering is not starting, and this script does not start the Server.
#
# Starting one here would leave a Server running behind an installer that was not asked to
# launch the program, which is the windowless Server the tray indicator exists to reveal.
# Whoever wants it running says so, through the finish page's checkbox, the Start menu, the
# tray's Start item, the window, or the next sign-in, which post-install.ps1's Startup
# shortcut covers.
#
# That also removes a failure this script could do nothing about.
# <LogonType>InteractiveToken means Task Scheduler needs a signed-in session to borrow a
# token from, so a silent or remote install had nothing to start and said so in a log nobody
# reads.
if ($NoStart) {
    Write-Log '-NoStart given (accepted; this script does not start the task in any case)'
}
