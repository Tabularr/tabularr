<#
.SYNOPSIS
    Render the WinSW manifest for this machine and register the Tabularr service.

.DESCRIPTION
    Renders the deploy\windows\tabularr.xml template into
    <ServiceDir>\tabularr.xml, copies winsw.exe alongside it under the name WinSW
    expects, and installs the service. That file's own comments cover the template.

    WinSW requires the manifest to sit beside the executable and share its base name, so
    the exe is placed as <ServiceDir>\tabularr.exe with <ServiceDir>\tabularr.xml
    next to it.

    Run it from an elevated PowerShell, because registering a service needs administrator
    rights. Without them `winsw install` fails with an access-denied that reads as a bug in
    the manifest.

.PARAMETER WinSw
    Path to a WinSW 2 winsw.exe. An installed app defaults to the copy setup.exe put in
    <app root>\runtime\winsw. Otherwise download WinSW.NET461.exe from
    https://github.com/winsw/winsw/releases; it is 655 KB and runs on the .NET Framework
    every Windows 10 and 11 already has. WinSW 3 reads the service account from another
    element, so -ServiceAccount refuses it.

.PARAMETER FrankenPhp
    Path to frankenphp.exe. An installed app defaults to <app root>\runtime\frankenphp.

.PARAMETER DataDir
    The app data root, where config.json, the databases and the logs live. On a packaged
    install it is %ProgramData%\Tabularr, and on a development host it is the main
    checkout's data directory.

.PARAMETER ServiceDir
    Where to put the service exe + manifest. Defaults to <app root>\deploy\windows\service,
    which is gitignored.

.PARAMETER ServiceAccount
    Run the service as this account instead of LocalSystem, qualified the way Windows
    wants it: `.\LocalUser`, `DOMAIN\User`, or one of the built-ins
    (`NT AUTHORITY\NetworkService`, `NT AUTHORITY\LocalService`).

    post-install.ps1 passes `NT AUTHORITY\NetworkService` when it registers a new service,
    so the web server does not run as SYSTEM. It reaches the network as the machine
    account, as LocalSystem does.

    The other reason to use it is a library on a network share. The machine account is
    one a NAS rarely grants, so `\\nas\media` comes back unreachable under either built-in.
    It does not make a mapped drive letter work, because nothing does for a service, so
    library paths on a share stay UNC. See docs/NETWORK_STORAGE.md.

    The script reads the account back from the service registration once WinSW has
    installed it, and stops before starting the service when it is not the one asked for.

    This script handles two consequences, each of which otherwise leaves a service that
    installs cleanly and will not start. The account is granted "Log on as a service",
    WinSW's <allowservicelogon>. The service's own identity, NT SERVICE\tabularr, is granted
    full control of -DataDir, which post-install.ps1 restricts to SYSTEM and Administrators.
    It is also granted Modify on each local folder config.json names that does not already
    let it change files, and List folder on each folder above one that it cannot list,
    through grant-library-folders.ps1.

    Every grant goes to that identity rather than to the account, and the service's SID type
    is set to unrestricted so its token carries it. Another program running as NetworkService
    is granted nothing. Each granted folder is recorded in granted-folders.txt beside the
    manifest, and -Uninstall removes every entry for the identity from each of them.

    A setup.exe update or repair keeps the account. post-install.ps1 scrubs every explicit
    ACE that is neither SYSTEM nor Administrators off the data root, because a stale one is
    how an old logon-mode account keeps reading config.json, and then runs this script with
    -KeepServiceAccount, which registers the service on the same account and grants the
    data root again.

.PARAMETER ServicePassword
    The account's password. Required with -ServiceAccount unless the account is an
    NT AUTHORITY built-in, which has none.

    It is written into the rendered manifest in clear text, because WinSW has no other way
    to receive it. The manifest's ACL is tightened to Administrators, SYSTEM and the service
    account when a password is present, and a machine administrator can still read it, so
    prefer a dedicated account whose only privilege is reading the share.

.PARAMETER KeepServiceAccount
    Keep the account the registered service runs as, when -ServiceAccount is not given.
    post-install.ps1 passes it for a service setup.exe kept, so an update leaves the service
    on the account it runs as, LocalSystem included. Without it, a run with no
    -ServiceAccount registers LocalSystem.

    An account this script rendered is registered again with the password from the
    manifest beside the service. An account set another way, in services.msc or with
    sc.exe, has no password this script can read, so its registration is kept as it is and
    only the manifest and WinSW are replaced.

.PARAMETER ControlUser
    The account that may start, stop and query the service without elevation, qualified as
    MACHINE\user or DOMAIN\user. It is the person who installs Tabularr, so the tray icon
    and the Start menu shortcut work for them with no UAC prompt. setup.exe passes the
    user signed in to the session it runs in, not the administrator who approved its prompt.

    The grant never carries the right to change the service's configuration. The
    configuration names the program and the account, so that right would let the account
    run a program of its own as SYSTEM.

    A registration this script replaces hands its grants to the new one, so an update by
    the in-app updater, which runs with nobody signed in, keeps them. Removing the
    service removes them, and with -Uninstall that is the whole of their removal.

.PARAMETER Uninstall
    Stop and unregister the service instead of installing it, and remove every folder grant
    granted-folders.txt records and every user's "open the window and tray icon when I sign
    in" Startup shortcut. The removals are appended to the data root's logs\install.log.

.EXAMPLE
    deploy\windows\install-service.ps1 -WinSw C:\tools\winsw.exe -FrankenPhp C:\Users\me\.frankenphp\frankenphp.exe -DataDir C:\ProgramData\Tabularr

.EXAMPLE
    deploy\windows\install-service.ps1 -Uninstall
#>
[CmdletBinding()]
param(
    [string] $WinSw,
    [string] $FrankenPhp,
    [string] $DataDir,
    [string] $Caddyfile,
    [string] $ServiceDir,
    [string] $ServiceAccount,
    [string] $ServicePassword,
    [switch] $KeepServiceAccount,
    [string] $ControlUser,
    [switch] $Uninstall
)

$ErrorActionPreference = 'Stop'

$appRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)

# Shared with install-logon-task.ps1. Both scripts remove an install, and stopped means the
# same thing in either mode. Both may also widen the data root's ACL, which is the one place
# in this deployment where the obvious icacls idiom is destructive.
. (Join-Path $PSScriptRoot 'stop-install-processes.ps1')
. (Join-Path $PSScriptRoot 'grant-data-root.ps1')
. (Join-Path $PSScriptRoot 'grant-library-folders.ps1')
. (Join-Path $PSScriptRoot 'service-account.ps1')
. (Join-Path $PSScriptRoot 'startup-shortcut.ps1')

if ([string]::IsNullOrWhiteSpace($ServiceDir)) {
    $ServiceDir = Join-Path $PSScriptRoot 'service'
}
$serviceExe = Join-Path $ServiceDir 'tabularr.exe'
$grantRecord = Join-Path $ServiceDir 'granted-folders.txt'

function Write-Log([string] $message) {
    Write-Host "[install-service] $message"
}

# Removes the service's folder grants and logs each removal into the data root's install.log,
# which the record's first line names, because an uninstall runs with no transcript.
function Remove-ServiceGrants {
    if (-not (Test-Path -LiteralPath $grantRecord)) {
        return
    }
    $dataRoot = @([System.IO.File]::ReadAllLines($grantRecord) | Where-Object { $_ -ne '' } | Select-Object -First 1)
    $logFile = if ($dataRoot.Count -gt 0) { Join-Path $dataRoot[0] 'logs\install.log' } else { '' }
    Remove-TabularrServiceGrants -Record $grantRecord -Sid (Get-TabularrServiceSid) -LogPrefix '[install-service]' -LogFile $logFile | Out-Null
}

function Stop-InstallProcesses {
    Stop-TabularrInstallProcesses -AppRoot $appRoot -LogPrefix '[install-service]'
}

# What the SCM says about the registration, as one of three words.
#
# `sc.exe query` rather than Get-Service, because Get-Service cannot tell the two failure
# states apart. A service deleted while something still holds a handle to it is marked for
# deletion: it will never start again and it disappears at the next reboot, and it is still
# enumerable, so Get-Service reports it as it reports a live registration. sc.exe
# distinguishes them by exit code, and the difference decides whether an install fails or
# mentions a reboot.
#
#   1060 ERROR_SERVICE_DOES_NOT_EXIST      -> 'absent'
#   1072 ERROR_SERVICE_MARKED_FOR_DELETE   -> 'pending-reboot'
#      0                                   -> 'present'
function Get-ServiceRegistrationState {
    & sc.exe query tabularr | Out-Null
    switch ($LASTEXITCODE) {
        1060 { return 'absent' }
        1072 { return 'pending-reboot' }
        0    { return 'present' }
    }
    # Anything else, such as access denied or a broken SCM, is not an answer, and guessing
    # 'absent' would let a second supervisor through. It counts as still there.
    return 'present'
}

# A deletion is not instant: the SCM removes the registration once the last open handle to
# it closes, and the tray polls Get-Service every five seconds. So give it a moment before
# concluding anything.
function Wait-ServiceUnregistered {
    for ($i = 0; $i -lt 20; $i++) {
        $state = Get-ServiceRegistrationState
        if ($state -ne 'present') { return $state }
        Start-Sleep -Milliseconds 500
    }

    return Get-ServiceRegistrationState
}

# The per-machine files this script renders. They are removed once the registration is gone,
# because with -ServiceAccount the manifest holds that account's password in clear text,
# WinSW taking it no other way, and a machine that has switched to logon mode has no service
# to justify keeping it. [UninstallDelete] covers a full uninstall and this covers the mode
# switch.
function Remove-RenderedService {
    foreach ($stale in @((Join-Path $ServiceDir 'tabularr.xml'), $serviceExe)) {
        if (Test-Path $stale) {
            try {
                Remove-Item -LiteralPath $stale -Force
                Write-Log "removed $stale"
            } catch {
                Write-Log "could not remove $stale ($($_.Exception.Message))"
            }
        }
    }
}

if ($Uninstall) {
    $registered = Get-Service -Name 'tabularr' -ErrorAction SilentlyContinue

    # The sign-in shortcuts users checked in this shape, in every profile, whether or not the
    # service is still registered. See Remove-TabularrSignInShortcuts.
    Remove-TabularrSignInShortcuts -AppDir $appRoot -Shape 'service' -LogPrefix '[install-service]'

    # Tolerant. The uninstaller and the installer's PrepareToInstall call both this and
    # install-logon-task.ps1 -Uninstall, because only one mode is present and neither knows
    # which, so an absent service is the normal outcome for half of all installs rather than
    # a failure to report.
    #
    # The registration is the question rather than the exe. A machine that has switched to
    # logon mode still has deploy\windows\service\tabularr.exe sitting there, removed
    # at uninstall by [UninstallDelete], and running `winsw uninstall` against a service
    # that is not there fails in a way that reads as a broken install.
    if ($null -eq $registered) {
        Write-Log 'no tabularr service registered; nothing to remove'
        Stop-InstallProcesses
        Remove-ServiceGrants
        Remove-RenderedService
        return
    }

    if (Test-Path $serviceExe) {
        Write-Log 'stopping'
        & $serviceExe stop | Write-Host
        if ($LASTEXITCODE -ne 0) {
            Write-Log "stop reported exit code $LASTEXITCODE (already stopped is fine)"
        }
        Write-Log 'uninstalling'
        & $serviceExe uninstall | Write-Host
        if ($LASTEXITCODE -ne 0) {
            # Not fatal. A user switching from service to logon mode otherwise ends up
            # with the logon task registered and the service still there, which is two
            # supervisors on one port and one data root. Every caller of this path treats a
            # non-zero exit as advisory, because PrepareToInstall ignores it and
            # post-install.ps1 logs and carries on, so throwing here only skips the fallback
            # that would have worked. It says so, then insists with the SCM below.
            Write-Log "winsw uninstall reported exit $LASTEXITCODE; falling back to the SCM"
        }
    } else {
        # Registered with its exe gone, which is a half-removed install. The SCM is the
        # only thing left that can clear it.
        Write-Log "service registered but $serviceExe is missing; removing the registration with sc.exe"
    }

    # Read it back. winsw exiting zero is not evidence the registration went: measured on
    # a virtual machine, a mode switch left `tabularr` registered while every step of the
    # switch reported success, and nothing downstream noticed because nothing looked.
    $state = Wait-ServiceUnregistered
    if ($state -eq 'present') {
        Write-Log 'the service is still registered; deleting it through the SCM'
        & sc.exe stop tabularr | Out-Null
        & sc.exe delete tabularr | Write-Host
        $state = Wait-ServiceUnregistered
    }

    Stop-InstallProcesses
    # The service is stopped and no longer reads anything, so the folders it was let into are
    # handed back now, whatever happens to its registration below.
    Remove-ServiceGrants

    if ($state -eq 'pending-reboot') {
        # Finished and not yet invisible, because something holds a handle to the
        # registration, as services.msc and the tray's own Get-Service poll both do. It will
        # not start again and it disappears at the next reboot, so this is a note rather
        # than a failure, and the next `winsw install` of the same name fails until then,
        # which is what the caller needs to be told.
        Write-Log 'the service registration is marked for deletion and disappears at the next reboot'
        Remove-RenderedService
        exit 4
    }

    if ($state -ne 'absent') {
        throw ("The tabularr service could not be unregistered. Something is still " +
            "holding it. Stop it and remove it by hand from an elevated PowerShell:" +
            [Environment]::NewLine + "    sc.exe stop tabularr" +
            [Environment]::NewLine + "    sc.exe delete tabularr")
    }

    Remove-RenderedService
    Write-Log 'done'
    return
}

# An installed app carries both programs in its runtime folder, so the documented steps need
# neither path.
$installedWinSw = Join-Path $appRoot 'runtime\winsw\winsw.exe'
$installedFrankenPhp = Join-Path $appRoot 'runtime\frankenphp\frankenphp.exe'
if ([string]::IsNullOrWhiteSpace($WinSw) -and (Test-Path -LiteralPath $installedWinSw)) { $WinSw = $installedWinSw }
if ([string]::IsNullOrWhiteSpace($FrankenPhp) -and (Test-Path -LiteralPath $installedFrankenPhp)) { $FrankenPhp = $installedFrankenPhp }

foreach ($pair in @(@('WinSw', $WinSw), @('FrankenPhp', $FrankenPhp), @('DataDir', $DataDir))) {
    if ([string]::IsNullOrWhiteSpace($pair[1])) {
        throw "-$($pair[0]) is required when installing."
    }
}

if ([string]::IsNullOrWhiteSpace($Caddyfile)) {
    # The rendered Caddyfile lives in the data root, beside the rendered php.ini and for the
    # same reason: it is generated per machine, so the program directory holds nothing the
    # runtime writes. App\Config\AppDataRoot::caddyfilePath() is the authority.
    $Caddyfile = Join-Path $DataDir 'runtime\Caddyfile'
}

# WinSW reads the text between two percent signs in its manifest, such as %TEMP%, as the name of
# an environment variable and puts its value in its place, and the service manager does the same
# with the service's own path. So every path the manifest or the registration holds is refused
# here, before the old registration is removed, because a lab guest given the data root
# "root %TEMP% x" lost its working service and WinSW then failed on "root C:\WINDOWS\TEMP x\logs".
# Setup refuses such a program folder itself, so only a hand-run reaches this.
foreach ($pair in @(@('The data root', $DataDir), @('The program folder', $appRoot), @('The folder', $ServiceDir), @('The file', $FrankenPhp), @('The file', $Caddyfile))) {
    $first = $pair[1].IndexOf('%')
    if ($first -ge 0 -and $pair[1].IndexOf('%', $first + 1) -gt $first) {
        throw ("$($pair[0]) $($pair[1]) has two percent signs in its name. Windows reads the text " +
            'between two percent signs, such as %TEMP%, as the name of one of its settings and puts ' +
            "that setting's value in its place when it starts the service, so the service could not " +
            'start. Choose a folder whose name has no more than one percent sign.')
    }
}

if (-not (Test-Path $WinSw)) { throw "winsw.exe not found at $WinSw" }
if (-not (Test-Path $FrankenPhp)) { throw "frankenphp.exe not found at $FrankenPhp" }
if (-not (Test-Path $Caddyfile)) {
    throw "Caddyfile not found at $Caddyfile - render one with: php bin/render-caddyfile.php --write"
}

# The data root exists before the service starts, because the service's account is granted
# it below, and creating it lazily under a different account is how two data roots appear on
# one box.
if (-not (Test-Path $DataDir)) {
    New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
    Write-Log "created data root $DataDir"
}
foreach ($sub in @('logs', 'runtime')) {
    $path = Join-Path $DataDir $sub
    if (-not (Test-Path $path)) { New-Item -ItemType Directory -Path $path -Force | Out-Null }
}

if (-not (Test-Path $ServiceDir)) {
    New-Item -ItemType Directory -Path $ServiceDir -Force | Out-Null
}

# Pre-flight the Caddyfile's docroot.
#
# It happens at install time because of how it fails otherwise. frankenphp exits 1 with
# `unable to resolve root symlink`, the supervisor reports that the server exited on its
# own, WinSW restarts it on failure, and the service ends up Stopped. Every component
# behaves correctly and the user sees a service that will not stay up, with the one useful
# line buried in tabularr.err.log. The committed Caddyfile is the Linux deployment's,
# so its root does not exist on any Windows box, and defaulting to it is the first mistake
# anyone makes here.
# As UTF-8, which the renderer writes, because PS 5.1 reads a file without a mark in the ANSI
# code page and a program folder such as "Tabularr Médias" would then not be found.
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

# The substituted values land inside XML text nodes and are escaped, because an install path
# containing `&` would otherwise render a manifest winsw rejects with an opaque XML error.
function ConvertTo-XmlEscaped([string] $value) {
    return [System.Security.SecurityElement]::Escape($value)
}

# The manifest holds a password in clear text, because WinSW accepts it no other way. Its
# ACL is cut down to the three principals that read it: administrators, SYSTEM, and the
# account WinSW runs as, which re-reads this file at every start, so locking that account
# out means the service never starts.
function Protect-Manifest([string] $manifestPath, [string] $account) {
    Write-Log 'restricting the manifest ACL (it contains the service account password)'
    # SIDs rather than names, because 'Administrators' is localized and
    # 'BUILTIN\Administrators' is not what every locale calls it. S-1-5-32-544 is
    # Administrators and S-1-5-18 is SYSTEM. /inheritance:r is safe on a single file, and
    # the trap is /inheritance:r combined with /T.
    $principal = ConvertTo-TabularrIcaclsPrincipal $account
    & icacls.exe $manifestPath /inheritance:r /grant '*S-1-5-32-544:(F)' '*S-1-5-18:(F)' ($principal + ':(R)') /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) {
        Write-Log "warning: could not restrict $manifestPath (icacls exit $LASTEXITCODE); it is readable by local users and contains a password"
    }
}

# The account a registered service runs as, carried over when -KeepServiceAccount asks for it.
# It is read before the manifest is rendered again, because the manifest is where the
# password lives.
$keepRegistrationAs = ''
if ($KeepServiceAccount -and [string]::IsNullOrWhiteSpace($ServiceAccount)) {
    $registration = Get-CimInstance Win32_Service -Filter "Name='tabularr'"
    if ($null -ne $registration -and -not (Test-ServiceRunsAs '' $registration.StartName)) {
        $kept = Get-ManifestServiceAccount (Join-Path $ServiceDir 'tabularr.xml')
        $keptIsUsable = $null -ne $kept -and
            (Test-ServiceRunsAs $kept.Account $registration.StartName) -and
            ((Test-BuiltInServiceAccount $kept.Account) -or $kept.Password -ne '')
        if ($keptIsUsable) {
            $ServiceAccount = $kept.Account
            $ServicePassword = $kept.Password
            Write-Log "keeping the account the service runs as, $ServiceAccount"
        } else {
            $keepRegistrationAs = [string] $registration.StartName
            Write-Log "keeping the registration as it is, because it runs as $keepRegistrationAs, which was set outside this script"
        }
    }
}

# Resolved before anything is written, so a malformed -ServiceAccount, or a WinSW that would
# ignore it, stops the run rather than leaving a half-rendered manifest behind.
$serviceAccountElement = Get-ServiceAccountElement $ServiceAccount $ServicePassword
if (-not [string]::IsNullOrWhiteSpace($ServiceAccount)) {
    Assert-WinSwReadsServiceAccount $WinSw
}
# A kept registration renders no account element, and from here on its account is granted,
# protected and read back like one this script renders.
if ($keepRegistrationAs -ne '') {
    $ServiceAccount = $keepRegistrationAs
}

$template = Join-Path $PSScriptRoot 'tabularr.xml'
# -Encoding UTF8 is required, because the template is BOM-less UTF-8 and a bare Get-Content
# reads it as ANSI and mojibakes any non-ASCII in the service description.
$rendered = (Get-Content -Path $template -Raw -Encoding UTF8).
    Replace('{{APP_ROOT}}', (ConvertTo-XmlEscaped $appRoot)).
    Replace('{{FRANKENPHP_EXE}}', (ConvertTo-XmlEscaped $FrankenPhp)).
    Replace('{{CADDYFILE}}', (ConvertTo-XmlEscaped $Caddyfile)).
    Replace('{{DATA_ROOT}}', (ConvertTo-XmlEscaped $DataDir)).
    Replace('{{SERVICE_ACCOUNT}}', $serviceAccountElement)

$manifest = Join-Path $ServiceDir 'tabularr.xml'
Set-Content -Path $manifest -Value $rendered -Encoding utf8
Write-Log "manifest rendered -> $manifest"

# Every grant names the service's own identity, which Enable-TabularrServiceSid puts in its token
# below, so another program running as the same account is granted nothing.
$serviceSid = Get-TabularrServiceSid
if (-not [string]::IsNullOrWhiteSpace($ServiceAccount)) {
    Write-Log "service will run as $ServiceAccount (default is LocalSystem)"
    $accountSid = Get-ServiceAccountSid $ServiceAccount
    # LocalSystem opens every folder already, and any other account opens only what grants it.
    if ($accountSid -ne 'S-1-5-18') {
        # Full control, matching what LocalSystem has on this folder, because the service
        # stands in for it. A logon-mode user gets Modify. See grant-data-root.ps1, whose
        # icacls cannot name the service before it is registered.
        # A data root that is a link is granted where it leads, since a grant on the link
        # itself reaches nothing in it, and so is each folder a link below it leads to.
        $dataRootFolders = @(Get-TabularrDataRootFolders $DataDir)
        foreach ($dataRootFolder in $dataRootFolders) {
            Write-Log "granting the service (NT SERVICE\tabularr) F on $dataRootFolder"
            $failure = Add-TabularrFolderRule $dataRootFolder $serviceSid 'FullControl' $true
            if ($failure -ne '') {
                Write-Log "warning: could not grant the service access to $dataRootFolder ($failure); Tabularr will fail to read what it holds"
            }
        }
        $granted = @(Grant-TabularrLibraryAccess -Sid $serviceSid -AccountSid ([string] $accountSid) -DataDir $DataDir -LogPrefix '[install-service]')
        Add-TabularrGrantRecord -Record $grantRecord -Paths ($dataRootFolders + @($granted | ForEach-Object { $_.Path }))
    }
}

# The users granted control of the registration about to be replaced, given back once the new
# one is in place. A registration that is kept keeps its grants anyway.
$carriedControlSids = @(Get-ServiceControlSids (Get-ServiceSddl))

# A re-install works over a half-failed earlier attempt. The installer's error dialog tells
# the user to re-run it, so an existing service is not a reason to carry on with a stale
# registration, and winsw prints the complaint and exits non-zero. A kept registration is
# only stopped, so that WinSW can be replaced under it.
$existing = Get-Service -Name 'tabularr' -ErrorAction SilentlyContinue
if ($existing -and $keepRegistrationAs -ne '') {
    Write-Log "service already registered (status: $($existing.Status)); stopping it and keeping its registration"
    Stop-Service -Name 'tabularr' -Force
    Stop-InstallProcesses
} elseif ($existing) {
    Write-Log "service already registered (status: $($existing.Status)); removing the old registration first"
    if (Test-Path $serviceExe) {
        & $serviceExe stop | Write-Host
        & $serviceExe uninstall | Write-Host
        if ($LASTEXITCODE -ne 0) {
            Write-Log "winsw uninstall reported exit $LASTEXITCODE; falling back to the SCM"
        }
    }
    Stop-InstallProcesses

    # The same read-back as the -Uninstall path, and for the same reason: a `winsw install`
    # onto a name that is still registered fails with a message about the name, which reads
    # as a broken manifest rather than as leftovers from the previous install.
    $existingState = Wait-ServiceUnregistered
    if ($existingState -eq 'present') {
        & sc.exe stop tabularr | Out-Null
        & sc.exe delete tabularr | Write-Host
        $existingState = Wait-ServiceUnregistered
    }
    if ($existingState -eq 'pending-reboot') {
        throw ("The previous tabularr service registration is marked for deletion and " +
            "will not release its name until this machine reboots, so a new one cannot be " +
            "registered yet. Reboot and run this script again.")
    }
    if ($existingState -ne 'absent') {
        throw ("The previous tabularr service could not be unregistered. Remove it by " +
            "hand from an elevated PowerShell (sc.exe stop tabularr; sc.exe delete " +
            "tabularr) and run this script again.")
    }
    Start-Sleep -Milliseconds 1500
}

# The stopped service's supervisor stays, with its program and its log open, for as long as any
# process holds the output pipe it reads, such as a Setup an earlier version of the app started.
foreach ($left in @(Get-Process -Name 'tabularr' -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $serviceExe })) {
    Write-Log "ending the stopped service's supervisor (pid $($left.Id))"
    try {
        $left.Kill()
        $left.WaitForExit(5000) | Out-Null
    } catch {
        Write-Log "could not end it ($($_.Exception.Message))"
    }
}

Copy-Item -Path $WinSw -Destination $serviceExe -Force
Write-Log "winsw copied -> $serviceExe"

if ($keepRegistrationAs -eq '') {
    Write-Log 'installing'
    & $serviceExe install | Write-Host
    if ($LASTEXITCODE -ne 0) {
        throw "winsw install failed with exit code $LASTEXITCODE"
    }
}

# Read back, because WinSW registers the service whether or not it understood the account.
$registeredAs = (Get-CimInstance Win32_Service -Filter "Name='tabularr'").StartName
$wantedAs = if ([string]::IsNullOrWhiteSpace($ServiceAccount)) { 'LocalSystem' } else { $ServiceAccount }
if (-not (Test-ServiceRunsAs $ServiceAccount $registeredAs)) {
    throw ("The tabularr service was registered to run as $registeredAs rather than $wantedAs, " +
        "so it was not started. The manifest at $manifest names the account in a form $serviceExe " +
        "did not read. Run this script again with a WinSW $TabularrWinSwMajor winsw.exe, or without " +
        "-ServiceAccount to run the service as LocalSystem.")
}
Write-Log "registered to run as $registeredAs"
# Before the start, because the folders above were granted to this identity alone.
Enable-TabularrServiceSid
Write-Log "the service's token carries NT SERVICE\tabularr ($serviceSid)"
# After the registration, because icacls names NT SERVICE\tabularr only once it exists.
if (-not [string]::IsNullOrWhiteSpace($ServiceAccount) -and -not (Test-BuiltInServiceAccount $ServiceAccount) -and $keepRegistrationAs -eq '') {
    Protect-Manifest $manifest ('*' + $serviceSid)
}
# run-app.ps1 ends a refused start and the in-app Shut down by asking for this service's stop,
# which an account other than LocalSystem may not do until it is granted.
if (-not (Test-ServiceRunsAs '' $registeredAs)) {
    Grant-ServiceStopToServiceSid $registeredAs
    Write-Log 'granted the service (NT SERVICE\tabularr) the right to stop itself'
}
# The tray and the Start menu shortcut control the service from the user's own process. An
# install that cannot name the user still works, and that user's tray asks for elevation.
$controlSids = $carriedControlSids
if (-not [string]::IsNullOrWhiteSpace($ControlUser)) {
    $controlSid = Get-ServiceAccountSid $ControlUser
    if ($controlSid) {
        $controlSids += $controlSid
    } else {
        Write-Log "warning: $ControlUser does not resolve to a SID on this machine, so it was not granted control of the service"
    }
}
foreach ($sid in (Grant-ServiceControlToSids $controlSids)) {
    Write-Log "granted $sid the right to start, stop and query the service"
}
Write-Log 'starting'
& $serviceExe start | Write-Host
if ($LASTEXITCODE -ne 0) {
    throw "winsw start failed with exit code $LASTEXITCODE - see $(Join-Path $DataDir 'logs')"
}

Write-Log 'status:'
& $serviceExe status | Write-Host
