<#
.SYNOPSIS
    Install Tabularr from a built setup.exe, verify it, and uninstall it again.

.DESCRIPTION
    The Windows column of the install checks in docs/PACKAGING.md,
    scripted so a release can be re-verified the same way twice. It is the installer's
    equivalent of build-deb.sh and the shell matrix.

    Run it on a disposable machine, a VM or Windows Sandbox, rather than on a working box.
    It registers a service, opens a firewall port and installs into Program Files. The
    uninstall reverses all of that except %ProgramData%\Tabularr, which is kept, because
    it holds the library database. Delete that by hand.

    A clean VM is a better test than a development machine as well as a safer one. A
    development host already has PHP, FrankenPHP and the repository, so a payload missing one
    of them passes there by borrowing, and the point of the exercise is a machine that has
    none.

.PARAMETER Setup
    Path to Tabularr-<version>-setup.exe.

.PARAMETER Dir
    The program folder Setup installs into, passed to setup.exe as /DIR=. It defaults to
    Tabularr in Program Files. A folder named with accented, Cyrillic, Japanese, or emoji letters
    is checked the same way, because every shortcut's target is read through the shell's
    IShellLinkW, which keeps every letter, rather than through WScript.Shell, which turns the
    letters the PC's code page cannot write into question marks.

.PARAMETER Port
    The port the app answers on. It matches server.port, which defaults to 7676.

.PARAMETER KeepInstalled
    Skip the uninstall, to poke at a live install afterwards. Its data root is kept
    either way.

.PARAMETER Shape
    Which supervisor to install and verify: `service`, this script's default, or `desktop`,
    the user-session shape and what a fresh install picks on its own. The script passes it to
    setup.exe as /SHAPE= either way, so a pass verifies the shape it names whatever Setup's
    default is.

    `desktop` proves something only while the account it runs as is signed in. The task
    borrows an interactive session's token, so on a VM reached over a remote session with
    nobody at the console it registers correctly and never starts, which is the shape
    behaving as designed and cannot be told from a broken one here. Run this pass at the
    console.

.PARAMETER ExpectStartAtLogon
    Assert that the install ends with the user's "start the Server when I sign in" Startup
    shortcut present.

    It is for the migration row from the older logon mode. A fresh Desktop install now writes
    the shortcut by default. An existing Desktop install preserves the shortcut's current
    state, including its absence when the user chose on-demand startup.

.EXAMPLE
    .\verify-install.ps1 -Setup .\Tabularr-0.1.0-beta-setup.exe

.EXAMPLE
    .\verify-install.ps1 -Setup .\Tabularr-0.1.0-beta-setup.exe -Shape desktop

.EXAMPLE
    # The migration row: install the PREVIOUS setup.exe in logon mode first, then
    .\verify-install.ps1 -Setup .\Tabularr-0.1.0-beta-setup.exe -Shape desktop -ExpectStartAtLogon
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)] [string] $Setup,
    [string] $Dir = (Join-Path $env:ProgramFiles 'Tabularr'),
    [int] $Port = 7676,
    [ValidateSet('service', 'desktop')] [string] $Shape = 'service',
    [switch] $ExpectStartAtLogon,
    [switch] $KeepInstalled
)

$ErrorActionPreference = 'Stop'

$script:Failures = 0
$dataRoot = Join-Path $env:ProgramData 'Tabularr'
$configPath = Join-Path $dataRoot 'config.json'

# The arrow of a settings path in a printed line. PowerShell 5.1 reads this file as ANSI, so
# the character cannot be written literally.
$settingsArrow = [char]0x2192

function Check([string] $name, [bool] $ok, [string] $detail = '') {
    $status = if ($ok) { 'PASS' } else { $script:Failures++; 'FAIL' }
    $line = "[{0}] {1}" -f $status, $name
    if ($detail -ne '') { $line += "  ($detail)" }
    Write-Host $line
}

# A row this computer cannot check, with why, which counts as no failure. A sealed lab guest
# resolves no outside name, so the TLS probe below cannot reach mediaarea.net there.
function Skip([string] $name, [string] $why) {
    Write-Host ("[SKIP] {0}  ({1})" -f $name, $why)
}

# How many triggers a registered task has, which is zero on every install in every shape.
# This is what proves an upgrade removed the trigger the older logon mode carried.
#
# It is not `@($task.Triggers).Count`. Get-ScheduledTask hands back $null rather than an
# empty collection for a task with no triggers, and PowerShell's `@($null)` is an array of
# one, so that spelling answers 1 for a triggerless task and the assertion fails against a
# machine whose exported XML has an empty <Triggers />.
function Get-TriggerCount($task) {
    if ($null -eq $task -or $null -eq $task.Triggers) { return 0 }

    return @($task.Triggers).Count
}

# The status of one request, or 0 when nothing answered.
function Get-HttpStatus([string] $Uri) {
    try {
        $r = Invoke-WebRequest -Uri $Uri -UseBasicParsing -TimeoutSec 5
        return [int]$r.StatusCode
    } catch {
        $code = $_.Exception.Response.StatusCode.value__
        if ($code) { return [int]$code }
        return 0
    }
}

# What /migration-status says of the database update, such as running, or '' when it says nothing.
function Get-MigrationState {
    try {
        $r = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/migration-status" -UseBasicParsing -TimeoutSec 5
        return "$(($r.Content | ConvertFrom-Json).status)"
    } catch {
        return ''
    }
}

# The app's first answer, or 0 when nothing answered within the seconds given. A redirect to the
# login page or an auth challenge proves it is serving. The app answers 503 while it updates its
# database, which can take longer than a start, so a 503 while /migration-status says the update is
# running is waited through for up to $updateSeconds, and only an answer past that fails the row.
function Wait-Http([int] $timeoutSeconds = 60, [int] $updateSeconds = 600) {
    $start = Get-Date
    while ($true) {
        $code = Get-HttpStatus "http://127.0.0.1:$Port/"
        if ($code -eq 503 -and (Get-MigrationState) -eq 'running') {
            if ((Get-Date) -ge $start.AddSeconds($updateSeconds)) { return $code }
        } elseif ($code -ne 0) {
            return $code
        } elseif ((Get-Date) -ge $start.AddSeconds($timeoutSeconds)) {
            return 0
        }
        Start-Sleep -Seconds 2
    }
}

# As in startup-issue.ps1, which this script runs without. The app replaces config.json by a
# rename, which refuses for a moment every reader that does not share deletion.
function Read-SharedText([string] $Path) {
    $stream = [System.IO.File]::Open($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
    try {
        return (New-Object System.IO.StreamReader $stream).ReadToEnd()
    } finally {
        $stream.Dispose()
    }
}

# Reads a key's SHA-256 prefix, never the value, because a freshly minted signing key must
# not reach a console, a transcript or a CI log.
function Get-KeyFingerprint([string] $key) {
    if (-not (Test-Path $configPath)) { return $null }
    $config = Read-SharedText $configPath | ConvertFrom-Json
    $value = [string]$config.global_config.$key
    if ([string]::IsNullOrWhiteSpace($value)) { return $null }
    $sha = [System.Security.Cryptography.SHA256]::Create()
    $hash = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($value))
    return @{ Length = $value.Length; Fingerprint = ([BitConverter]::ToString($hash) -replace '-', '').Substring(0, 16) }
}

# The "start the Server when I sign in" shortcut in this account's Startup folder, or $null for
# an account that has no Startup folder.
#
# SYSTEM has none, and the lab runs this script as SYSTEM through a scheduled task on a clone
# with nobody signed in, because setup.exe hangs over SSH. Such an account has no shortcut.
function Get-ServerStartupLink {
    $folder = [Environment]::GetFolderPath('Startup')
    if ([string]::IsNullOrEmpty($folder)) { return $null }

    return Join-Path $folder 'Tabularr Server.lnk'
}

if (-not (Test-Path $Setup)) { throw "setup.exe not found: $Setup" }
$Setup = (Resolve-Path $Setup).Path

Write-Host "=== T3: install ==="
$preExisting = Test-Path $dataRoot
if ($preExisting) { Write-Host "note: $dataRoot already exists - this is a REINSTALL (T14), not a fresh install (T5)" }
$startupLink = Get-ServerStartupLink
if ($Shape -eq 'desktop' -and $null -eq $startupLink) {
    throw 'The desktop shape needs a signed-in account with a Startup folder, and this one has none.'
}
$hadDesktopTask = $null -ne (Get-ScheduledTask -TaskName 'Tabularr' -ErrorAction SilentlyContinue)
$hadStartupLink = ($null -ne $startupLink) -and (Test-Path -LiteralPath $startupLink)

# /VERYSILENT so it does not wait on a wizard, and /NORESTART so a reboot is this script's
# decision. /SHAPE, with /LOGONUSER beside it for the Desktop shape, is how a silent install
# picks a supervisor, because the wizard's shape page is what /VERYSILENT skips. It is passed
# for the service too, because a fresh install left to choose takes the Desktop shape.
$setupArgs = @('/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', "/SHAPE=$Shape")
# /DIR= is quoted, because Start-Process joins its arguments with spaces and quotes none of them.
$setupArgs += "/DIR=`"$Dir`""
# The Desktop shape has to be told whose session it runs in.
#
# The account name comes from the token rather than from $env:USERDOMAIN. On a machine that
# is not domain-joined that variable can hold the literal string "WORKGROUP" rather than the
# computer name, which is what an OpenSSH session on a standalone Windows box gives. The
# installer then rejects `WORKGROUP\lab` and says to use the account the person signs in
# with, post-install throws while registering the task, and setup.exe hangs rather than
# returning a failure. From here that is an install step that never comes back, with nothing
# above it in the log to say why.
#
# Measured on the lab's Windows 11 guest. WindowsIdentity reports the qualified name the
# token carries, `WIN11-LAB\lab`, in every case.
if ($Shape -eq 'desktop') {
    $setupArgs += "/LOGONUSER=$([Security.Principal.WindowsIdentity]::GetCurrent().Name)"
}
$p = Start-Process -FilePath $Setup -ArgumentList $setupArgs -Wait -PassThru
Check 'installer exit code 0' ($p.ExitCode -eq 0) "exit=$($p.ExitCode)"

# Where the app was installed. It is assigned above the supervisor checks below, because they
# read it, and a block that references it while it is still $null takes the whole script down
# at `Join-Path $null ...` under $ErrorActionPreference='Stop' rather than failing one row.
$installDir = $Dir

# Shortcuts are read through the copy of startup-shortcut.ps1 that the install ships, whose
# [TabularrShortcuts.Link]::Target reads a target with every letter, as Tabularr wrote it.
. (Join-Path $installDir 'deploy\windows\startup-shortcut.ps1')
Initialize-TabularrShortcutType

# Wait for the install to have finished before reading what it produced.
#
# `Start-Process -Wait` on setup.exe returns when setup exits, which is not the moment
# post-install.ps1 has finished re-registering the supervisor, and on a reinstall the old
# mode's registration sits there until it does. Measured on a shape switch, this read came
# back with the old task, so the triggerless-task assertion failed against a machine that was
# correct a second later. tabularr.iss documents the same class of trap for the
# uninstaller: the process waited for is not the process doing the work.
#
# The signal is the registered task's own -InstallShape argument, because the run of
# install-logon-task.ps1 this install performed wrote it.
#
# It is weaker than it was. With one shape word, a stale Desktop-shape registration satisfies
# it immediately, and what still makes it a real wait is the switch from a service. The
# trigger assertion below covers what this can no longer see: an upgrade from the older logon
# mode lands with the trigger gone, and a stale registration still has it.
if ($Shape -eq 'desktop') {
    $settleDeadline = (Get-Date).AddSeconds(120)
    while ((Get-Date) -lt $settleDeadline) {
        try {
            $xml = [xml](Export-ScheduledTask -TaskName 'Tabularr' -ErrorAction Stop)
            if ($xml.Task.Actions.Exec.Arguments -match '-InstallShape\s+desktop\b') { break }
        } catch {
            # Not registered yet, because PrepareToInstall removes both shapes before the
            # files land.
        }
        Start-Sleep -Seconds 2
    }
}

# Both directions, always. Asserting only that the chosen supervisor is registered passes on
# a machine carrying both, which is a second server fighting for one port and one data root
# and is what post-install.ps1's remove-the-other-mode step exists to prevent. The absence
# assertion is what catches a failed mode switch.
$svc = Get-Service tabularr -ErrorAction SilentlyContinue
$task = $null
try { $task = Get-ScheduledTask -TaskName 'Tabularr' -ErrorAction Stop } catch { }

# The task launches through TabularrRun.exe, and this is the only structural check there
# can be for a launch that flashes no console at the user.
#
# powershell.exe is a console application, and Windows shows its console before the first
# argument is parsed, so -WindowStyle Hidden and run-app.ps1's -HideConsole are both too late.
# A GUI-subsystem task action is the mechanism, and a packaged install that fell back to
# powershell.exe, which install-logon-task.ps1 does when the launcher was never built, would
# work while flashing a console at every launch.
if ($Shape -eq 'desktop') {
    if ($task) {
        $action = @($task.Actions)[0].Execute
        Check 'task launches through TabularrRun.exe (no console flash)' `
            ($action -like '*TabularrRun.exe') "action=$action"
    }
}

if ($Shape -eq 'desktop') {
    # The Desktop shape: registered, unelevated, triggerless, and not running.
    Check 'desktop-shape task registered' ($null -ne $task)
    Check 'no service left behind' ($null -eq $svc) 'a shape switch must remove the other supervisor'
    if ($task) {
        Check 'desktop-shape task runs unelevated' ($task.Principal.RunLevel -eq 'Limited') "runlevel=$($task.Principal.RunLevel)"

        # Always triggerless, in every install and every upgrade. A trigger here would start
        # the Server at sign-in for everyone, behind the setting that decides that, and on
        # an upgrade from the older logon mode it says the conversion did not happen.
        $triggerCount = Get-TriggerCount $task
        Check 'task has NO trigger' ($triggerCount -eq 0) "triggers=$triggerCount"

        # It must not be running. Finishing an install is not a request to launch the
        # program, and a Server left running is one the user never started, with nothing on
        # screen representing it.
        Check 'the Server is not running after install' ($task.State -ne 'Running') "state=$($task.State)"
    }

    # The logon shortcut, in both directions. It is the setting the older logon mode's
    # trigger became, and the one thing an upgrade could drop without saying so.
    #
    # It is asserted per user rather than from {commonstartup}, because it lives in this
    # account's profile so the app can toggle it without elevation, which also means a pass
    # run as a different account than the install targeted reads the wrong folder.
    $expectStartupLink = $ExpectStartAtLogon -or -not $hadDesktopTask -or $hadStartupLink
    if ($expectStartupLink) {
        Check 'the recommended "start at sign-in" shortcut is present' (Test-Path -LiteralPath $startupLink) $startupLink
        if (Test-Path -LiteralPath $startupLink) {
            $link = (New-Object -ComObject WScript.Shell).CreateShortcut($startupLink)
            # It starts the Server rather than a window. -ServerOnly is what keeps a window
            # from appearing on every boot for someone who asked only for the Server.
            Check 'the Startup shortcut starts the Server, not a window' `
                ($link.Arguments -like '*-ServerOnly*') "args=$($link.Arguments)"
            $target = [TabularrShortcuts.Link]::Target($startupLink)
            Check 'the Startup shortcut runs the GUI launcher (no console flash)' `
                ($target -like '*TabularrRun.exe') "target=$target"
        }
    } else {
        Check 'an existing Desktop opt-out remains off' (-not (Test-Path -LiteralPath $startupLink)) $startupLink
    }

    # The window, and the task launcher beside it.
    $shellDir = Join-Path $installDir 'deploy\windows\shell'
    foreach ($shipped in @('TabularrShell.exe', 'TabularrRun.exe', 'TabularrTray.exe')) {
        Check "shell payload: $shipped" (Test-Path (Join-Path $shellDir $shipped))
    }

    # And what must not be here. The app's window is a Tauri app, which links its webview
    # binding statically and needs none of the three Microsoft.Web.WebView2 SDK DLLs a C#
    # window ships. Their presence is the tell for a stale build, from a dist folder that was
    # never cleaned or an installer built from a half-reverted branch, and everything else
    # about such a build looks right. build-installer.ps1 makes the same assertion against
    # the staged tree.
    foreach ($banned in @('Microsoft.Web.WebView2.Core.dll',
            'Microsoft.Web.WebView2.WinForms.dll', 'WebView2Loader.dll')) {
        Check "shell payload does NOT carry $banned" (-not (Test-Path (Join-Path $shellDir $banned)))
    }

    # The Rust source is build-time material and never reaches an install, which is the rule
    # the installer-directory allowlist applies to the C# source and the build scripts.
    Check 'desktop\ (Rust source) is not installed' (-not (Test-Path (Join-Path $installDir 'desktop')))

    # The Start menu entry points at the window rather than at a URL. A URL shortcut clicked
    # with the app closed opens a browser tab against a port nothing is listening on.
    $appLink = Join-Path ([System.Environment]::GetFolderPath('CommonPrograms')) 'Tabularr\Tabularr.lnk'
    if (Test-Path $appLink) {
        $target = [TabularrShortcuts.Link]::Target($appLink)
        Check 'Start menu shortcut opens the window' ($target -like '*TabularrShell.exe') "target=$target"
    } else {
        Check 'Start menu shortcut present' $false $appLink
    }

    # Start it now, by the route a user does, so everything below this point is exercised
    # against a running app rather than skipped: the hub check, provisioning idempotence and
    # the health endpoint. It is also the only scripted proof that the triggerless task is
    # startable on demand, which is the other half of the invariant above.
    Write-Host 'starting the Server the way the Startup shortcut does (start-app.ps1 -ServerOnly)...'
    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass `
        -File (Join-Path $installDir 'deploy\windows\start-app.ps1') -ServerOnly -Quiet
    $deadline = (Get-Date).AddSeconds(90)
    while ((Get-ScheduledTask -TaskName 'Tabularr').State -ne 'Running' -and (Get-Date) -lt $deadline) {
        Start-Sleep -Seconds 2
    }
    $state = (Get-ScheduledTask -TaskName 'Tabularr').State
    Check 'the Server starts on demand' ($state -eq 'Running') "state=$state"
} else {
    Check 'service registered' ($null -ne $svc)
    # The service manager folds a display name that equals the id apart from case into the id.
    Check 'service display name is Tabularr Server' ($null -ne $svc -and $svc.DisplayName -ceq 'Tabularr Server') "displayName=$($svc.DisplayName)"
    Check 'no logon task left behind' ($null -eq $task) 'a shape switch must remove the other supervisor'

    # And no Startup shortcut either, which is the other half of the same switch and the one
    # that survives it. Nothing in the service shape reads that shortcut, so a leftover sits
    # in Startup running `start-app.ps1 -ServerOnly` at every sign-in for a machine whose
    # Server is already up. It stays silent until the day the service is stopped, and then
    # produces a UAC prompt at logon from a program the user believed they had reconfigured.
    #
    # It means something only over a machine that had one, so run the previous setup.exe in
    # logon mode, or this one with -Shape desktop and the setting on, before this pass, as
    # the migration row needs. On a fresh service install there was never a shortcut.
    $strandedLink = Get-ServerStartupLink
    Check 'no Startup shortcut left behind by a switch to the service' `
        (($null -eq $strandedLink) -or -not (Test-Path -LiteralPath $strandedLink)) `
        $(if ($null -eq $strandedLink) { 'this account has no Startup folder' } else { $strandedLink })
    if ($svc) {
        $deadline = (Get-Date).AddSeconds(60)
        while ($svc.Status -ne 'Running' -and (Get-Date) -lt $deadline) {
            Start-Sleep -Seconds 2; $svc.Refresh()
        }
        Check 'service running' ($svc.Status -eq 'Running') "status=$($svc.Status)"
    }
}

$code = Wait-Http
Check "HTTP on port $Port" ($code -ge 200 -and $code -lt 400) "status=$code"

try {
    $health = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/api/health" -UseBasicParsing -TimeoutSec 5
    Check '/api/health answers 200' ($health.StatusCode -eq 200)
} catch {
    Check '/api/health answers 200' $false $_.Exception.Message
}

Write-Host ''
Write-Host "=== T4: provisioning ==="
Check 'config.json created' (Test-Path $configPath)
# The port rule and the Server's, because a port rule alone lets Windows ask about frankenphp.exe at the Server's first
# start and add rules that block it on Public networks.
$portRule = @(Get-NetFirewallRule -DisplayName 'Tabularr' -ErrorAction SilentlyContinue)
Check 'firewall rule for the port added' ($portRule.Count -eq 1) "rules=$($portRule.Count)"
$serverRule = @(Get-NetFirewallRule -DisplayName 'Tabularr Server' -ErrorAction SilentlyContinue)
$serverProgram = "$(@($serverRule | Get-NetFirewallApplicationFilter | ForEach-Object { $_.Program }) -join ', ')"
Check 'firewall rule for the Server allows frankenphp.exe' `
    ($serverRule.Count -eq 1 -and $serverProgram -ieq (Join-Path $installDir 'runtime\frankenphp\frankenphp.exe')) "program=$serverProgram"
# And the rule that blocks php.exe, because without one Windows asks about it during the first scan.
$phpRule = @(Get-NetFirewallRule -DisplayName 'Tabularr PHP' -ErrorAction SilentlyContinue)
$phpProgram = "$(@($phpRule | Get-NetFirewallApplicationFilter | ForEach-Object { $_.Program }) -join ', ')"
Check 'firewall rule for PHP blocks php.exe' `
    ($phpRule.Count -eq 1 -and "$($phpRule[0].Action)" -eq 'Block' -and $phpProgram -ieq (Join-Path $installDir 'runtime\frankenphp\php.exe')) "program=$phpProgram"
# Rendered into the DATA ROOT, beside the rendered php.ini - post-install.ps1 writes
# "$DataDir\runtime\Caddyfile". It used to land in the install directory; nothing the
# runtime writes lives under %ProgramFiles% any more, which is the same change that lets
# the container image run as any uid.
Check 'Caddyfile rendered' (Test-Path (Join-Path $dataRoot 'runtime\Caddyfile')) $dataRoot
# The admin endpoint is a socket in the runtime folder, which only SYSTEM and Administrators
# can open, and never a TCP port that any account on the machine can reach.
$caddyfileText = ''
try { $caddyfileText = Get-Content -LiteralPath (Join-Path $dataRoot 'runtime\Caddyfile') -Raw -Encoding UTF8 -ErrorAction Stop } catch { }
Check 'Caddy admin endpoint is a socket in the runtime folder' ($caddyfileText -match '(?m)^\s*admin\s+"unix/[^"]+/runtime/admin\.sock\|0600"\s*$')

$pub = Get-KeyFingerprint 'mercure_publisher_jwt_key'
$sub = Get-KeyFingerprint 'mercure_subscriber_jwt_key'
Check 'publisher key minted' ($null -ne $pub) $(if ($pub) { "len=$($pub.Length) fp=$($pub.Fingerprint)" })
Check 'subscriber key minted' ($null -ne $sub) $(if ($sub) { "len=$($sub.Length) fp=$($sub.Fingerprint)" })
Check 'keys are distinct' ($null -ne $pub -and $null -ne $sub -and $pub.Fingerprint -ne $sub.Fingerprint)

# The data root holds both signing keys, the login credential and the auth policy.
# post-install.ps1 replaces the inherited ACL with SYSTEM + Administrators only.
$acl = Get-Acl $dataRoot
$identities = $acl.Access | ForEach-Object { $_.IdentityReference.Value }
$hasUsers = $identities -match 'BUILTIN\\Users|Everyone|Authenticated Users'
Check 'data root ACL excludes ordinary users' (-not $hasUsers) ($identities -join ', ')
# An owner, the service's account for every file it writes, may only read the entries.
$ownerRights = @($acl.GetAccessRules($true, $false, [System.Security.Principal.SecurityIdentifier]) | Where-Object { $_.IdentityReference.Value -eq 'S-1-3-4' })
Check 'data root lets an owner only read its entries' ($ownerRights.Count -eq 1 -and $ownerRights[0].FileSystemRights -eq [System.Security.AccessControl.FileSystemRights]::ReadPermissions) "$($ownerRights | ForEach-Object { $_.FileSystemRights })"
# The startup problem's folder is the one place local users may read, so the tray and the
# window of any account show why the app did not start.
$startupFolder = Join-Path $dataRoot 'runtime\startup'
$startupUsers = @()
if (Test-Path -LiteralPath $startupFolder) {
    $startupUsers = @((Get-Acl -LiteralPath $startupFolder).GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]) | Where-Object { $_.IdentityReference.Value -eq 'S-1-5-32-545' })
}
$startupRights = [System.Security.AccessControl.FileSystemRights]::Read -bor [System.Security.AccessControl.FileSystemRights]::Synchronize
Check 'startup problem folder lets local users read it, and only read' ($startupUsers.Count -eq 1 -and $startupUsers[0].FileSystemRights -eq $startupRights) "$($startupUsers | ForEach-Object { $_.FileSystemRights })"

# The other half of that check. Asserting that an ACL excludes ordinary users passes on an
# ACL that excludes everyone, which is what `icacls /inheritance:r /grant …(OI)(CI)F /T`
# produces: it strips inheritance from every leaf file and grants them nothing, because
# (OI)(CI) are inheritance flags that mean nothing on a file. The result is an empty DACL
# with no access for SYSTEM, the owning account or anyone else, and icacls exits 0
# throughout. The only visible symptom was that install.log could not be opened by an
# elevated administrator.
#
# It is asserted on every file the install produces rather than on one. On a first install
# only install.log exists early enough to be hit, and a repair would reach config.json and
# the databases.
foreach ($item in @(
    @{ Name = 'install.log'; Path = Join-Path $dataRoot 'logs\install.log' },
    @{ Name = 'config.json'; Path = $configPath }
)) {
    if (-not (Test-Path $item.Path)) {
        Check "$($item.Name) has a usable ACL" $false 'file not found'
        continue
    }
    $fileAcl = Get-Acl -LiteralPath $item.Path
    $readable = $false
    try { [void](Read-SharedText $item.Path); $readable = $true } catch { }
    Check "$($item.Name) ACL is not empty" ($fileAcl.Access.Count -gt 0) "aces=$($fileAcl.Access.Count)"
    Check "$($item.Name) readable by an elevated admin" $readable
}

Write-Host ''
Write-Host "=== The bundled runtime's own dependencies ==="
# These are why the first VM install failed. frankenphp.exe and php8ts.dll import
# VCRUNTIME140.dll, and other bundled DLLs pull in VCRUNTIME140_1.dll and MSVCP140.dll. None
# is part of a clean Windows install and the FrankenPHP bundle does not carry them, so the
# runtime dies at load with 0xC0000135 before executing a line of its own code, which the
# installer reports as "Provisioning failed (exit -1073741515)" and blames the wrong step.
# build-installer.ps1 ships them app-local.
#
# They are asserted rather than trusted, because this check is worthless on the machine that
# built the installer: a development box has the redistributable, so the app runs there
# whether or not the payload carries anything. Only a clean guest can tell.
$runtimeDir = Join-Path $installDir 'runtime\frankenphp'
$bundledPhp = Join-Path $runtimeDir 'frankenphp.exe'
foreach ($crt in @('vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll')) {
    Check "$crt shipped app-local" (Test-Path (Join-Path $runtimeDir $crt))
}
if (Test-Path $bundledPhp) {
    # The claim is that the image loads. Test-Path proves the file exists, which is a
    # different claim and was already true when this failed.
    & $bundledPhp version | Out-Null
    Check 'bundled runtime starts' ($LASTEXITCODE -eq 0) "exit=$LASTEXITCODE$(if ($LASTEXITCODE -eq -1073741515) { ' (0xC0000135 STATUS_DLL_NOT_FOUND)' })"
}

# libsqlite3.dll is the one build-sqlite.ps1 compiled without /Qspectre, not the bundle's.
# The build writes libsqlite3.build.json beside it, and the installed DLL's SHA-256 must match.
$sqliteDll = Join-Path $runtimeDir 'libsqlite3.dll'
$sqliteRecord = Join-Path $runtimeDir 'libsqlite3.build.json'
if ((Test-Path $sqliteDll) -and (Test-Path $sqliteRecord)) {
    $sqliteBuild = Get-Content -LiteralPath $sqliteRecord -Raw | ConvertFrom-Json
    $sqliteHash = (Get-FileHash -LiteralPath $sqliteDll -Algorithm SHA256).Hash.ToLowerInvariant()
    Check 'libsqlite3.dll is the one the build produced' ($sqliteHash -eq $sqliteBuild.sha256) `
        "SQLite $($sqliteBuild.version), sha256 $sqliteHash, built $($sqliteBuild.sha256)"
} else {
    Check 'libsqlite3.dll is the one the build produced' $false "libsqlite3.dll or libsqlite3.build.json is missing from $runtimeDir"
}

# build-installer.ps1 leaves out the bundle's programs and libraries Tabularr never runs, and a signed
# build signs every program and library it ships but the C++ runtime, which Microsoft signed, and
# every PowerShell script, so a signed Setup installs no program file or script that Windows does not
# call validly signed.
foreach ($unused in @('deplister.exe', 'php-cgi.exe', 'php-win.exe', 'phpdbg.exe', 'php8apache2_4.dll', 'php8phpdbg.dll', 'phar.phar.bat', 'pharcommand.phar', 'lib\enchant\libenchant2_hunspell.dll')) {
    Check "$unused is not installed" (-not (Test-Path -LiteralPath (Join-Path $runtimeDir $unused)))
}
if ("$((Get-AuthenticodeSignature -LiteralPath $Setup).Status)" -eq 'Valid') {
    # Filtered by extension rather than -Include, which PowerShell 5.1 ignores beside -LiteralPath.
    $unsignedPrograms = @(Get-ChildItem -LiteralPath $installDir -Recurse -File |
            Where-Object { $_.Extension -in @('.exe', '.dll', '.ps1', '.psm1', '.psd1') -and "$((Get-AuthenticodeSignature -LiteralPath $_.FullName).Status)" -ne 'Valid' } |
            ForEach-Object { $_.FullName.Substring($installDir.TrimEnd('\').Length + 1) })
    Check 'every program, library, and script a signed Setup installs is signed' ($unsignedPrograms.Count -eq 0) ($unsignedPrograms -join ', ')
}

Write-Host ''
Write-Host "=== T17: TLS trust and the external tools ==="
# The CA bundle. Without it the bundled runtime can validate no certificate, so every tool
# download and every HTTPS integration fails with "unable to get local issuer certificate".
# Measured against the real bundle, which ships no CA store of its own.
$caBundle = Join-Path $installDir 'runtime\frankenphp\cacert.pem'
Check 'CA bundle shipped' (Test-Path $caBundle) $caBundle

# Presence is not the claim that matters, because the rendered php.ini has to point at it. A
# staged file nothing references fails the way a missing one does and looks fine.
$renderedIni = Join-Path $dataRoot 'runtime\php\php.ini'
if (Test-Path $renderedIni) {
    $iniText = Get-Content -Path $renderedIni -Raw -Encoding UTF8
    Check 'php.ini sets curl.cainfo' ($iniText -match '(?m)^\s*curl\.cainfo\s*=')
    Check 'php.ini sets openssl.cafile' ($iniText -match '(?m)^\s*openssl\.cafile\s*=')
    Check 'php.ini has no unrendered placeholder' (-not ($iniText -match '\{\{')) 'a literal {{...}} means deploy\render-php-ini.ps1 did not substitute it'

    # Each server start has its own OPcache segment, so it never opens one an older server
    # created, and no file cache, which crashes two threads that fill it at once. The
    # template says both.
    Check 'php.ini gives the server its own OPcache segment' ($iniText -match '(?m)^\s*opcache\.cache_id\s*=\s*tabularr-[0-9a-f]{12}\s*$') 'without it a second server can open the first one''s segment and refuse to start'
    Check 'php.ini sets no OPcache file cache' (-not ($iniText -match '(?m)^\s*opcache\.file_cache\s*=')) 'two PHP threads filling a cold file cache at once crash the server'
}

# The extractor, and its license, because 7za.exe is LGPL and this redistributes it.
$sevenZa = Join-Path $installDir 'runtime\7zip\7za.exe'
Check '7za.exe shipped' (Test-Path $sevenZa) $sevenZa
Check '7-Zip license shipped' (Test-Path (Join-Path $installDir 'runtime\7zip\License.txt'))

# End to end, and the only assertion here that proves the feature: whether the runtime
# reaches an upstream host over TLS. It is the call the tool installer makes, and it is what
# failed on the first machine this was tried on.
#
# PHPRC is required for this probe. The bundle has no compiled-in extensions, so a php-cli
# invocation without it has no ext-curl, and the probe would die on an undefined curl_init()
# and be reported as a TLS failure on a machine whose TLS is fine. The rendered ini is what
# the app runs with, so pointing at it is also what makes this probe representative.
if ((Test-Path $bundledPhp) -and (Test-Path $renderedIni)) {
    $previousPhpRc = $env:PHPRC
    $env:PHPRC = Split-Path -Parent $renderedIni

    $tlsProbe = Join-Path $env:TEMP 'tabularr-verify-tls.php'
    Set-Content -LiteralPath $tlsProbe -Encoding ascii -Value @'
<?php
if (!function_exists('curl_init')) {
    fwrite(STDOUT, 'FAIL ext-curl is not loaded - php.ini was not found by this process');
    exit(1);
}
$ch = curl_init('https://mediaarea.net/');
curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 30]);
$ok = curl_exec($ch);
if ($ok === false && curl_errno($ch) === CURLE_COULDNT_RESOLVE_HOST) {
    fwrite(STDOUT, 'SKIP mediaarea.net does not resolve on this computer, so no certificate was checked: ' . curl_error($ch));
    exit(3);
}
fwrite(STDOUT, $ok === false ? 'FAIL ' . curl_error($ch) : 'OK');
exit($ok === false ? 1 : 0);
'@
    # No 2>&1, because PowerShell 5.1 wraps a native command's stderr in ErrorRecords and
    # flips $? to false even on a clean exit. The probe writes its diagnosis to stdout for
    # that reason, and $LASTEXITCODE is the verdict.
    # Exit code 3 is a name that does not resolve, as on a computer with no outside network, where
    # no certificate was seen to check. Every other failure, a bad certificate above all, fails.
    $tlsOutput = & $bundledPhp php-cli $tlsProbe
    if ($LASTEXITCODE -eq 3) {
        Skip 'runtime validates a real TLS certificate' "$tlsOutput"
    } else {
        Check 'runtime validates a real TLS certificate' ($LASTEXITCODE -eq 0) "$tlsOutput"
    }
    Remove-Item -LiteralPath $tlsProbe -Force -ErrorAction SilentlyContinue

    $env:PHPRC = $previousPhpRc
} elseif (Test-Path $bundledPhp) {
    Write-Host "note: no rendered php.ini at $renderedIni - skipping the TLS probe (it would only prove ext-curl is missing)"
}

# The sibling CLI every background process is launched with.
#
# App\Core\Process\PhpCliCommand answers what runs a bin/*.php child here, and on Windows it
# answers with the php.exe beside frankenphp.exe rather than `frankenphp php-cli`. That is
# worth about 58 MB of private memory per resident process, because the host binary starts
# the whole Go runtime even in CLI mode.
#
# It rests on two facts this block proves, because both fail silently at run time:
#
#   1. The sibling exists. PhpCliCommand only stats it, so if a future bundle drops it the
#      code falls back to php-cli and nothing says the saving has stopped happening.
#   2. The sibling can run the app, from the same build and with no fewer extensions than
#      the server. A bundled runtime invoked without its ini has no extensions and dies on
#      an undefined curl_init() or SQLite3, which names nothing about ini files. That
#      failure lands in a detached background process whose log nobody reads, leaving an
#      install with no scheduler and no watcher while the web tier looks fine.
#
# The probe is parity with the server rather than deploy\check-runtime-extensions.php. That
# gate belongs to the Linux packages and requires pcntl, which does not exist on Windows, so
# the frankenphp host fails it identically and running it here would be a permanently red row
# that says nothing about the CLI. Parity is also the stronger question, because whatever the
# server is equipped with, the child matches, and that stays true when the required set
# changes.
#
# It is written to a file rather than passed with -r, because PowerShell 5.1 mangles quotes
# on their way to a native executable and an inline -r with a quoted string died on
# "Undefined constant".
$siblingCli = Join-Path $runtimeDir 'php.exe'
Check 'a real PHP CLI ships beside frankenphp.exe' (Test-Path $siblingCli) $siblingCli
if ((Test-Path $siblingCli) -and (Test-Path $bundledPhp) -and (Test-Path $renderedIni)) {
    $previousPhpRc = $env:PHPRC
    $env:PHPRC = Split-Path -Parent $renderedIni

    $identityProbe = Join-Path $env:TEMP 'tabularr-verify-cli-identity.php'
    Set-Content -LiteralPath $identityProbe -Encoding ascii -Value @'
<?php
$extensions = array_map('strtolower', get_loaded_extensions());
sort($extensions);
fwrite(STDOUT, PHP_VERSION . '|zts' . PHP_ZTS . '|' . implode(',', $extensions));
'@
    $siblingIdentity = & $siblingCli $identityProbe
    $hostIdentity = & $bundledPhp php-cli $identityProbe
    Remove-Item -LiteralPath $identityProbe -Force -ErrorAction SilentlyContinue

    $siblingParts = "$siblingIdentity".Split('|')
    $hostParts = "$hostIdentity".Split('|')
    if ($siblingParts.Count -eq 3 -and $hostParts.Count -eq 3) {
        Check 'the background CLI is the same PHP build as the server' `
            ($siblingParts[0] -eq $hostParts[0] -and $siblingParts[1] -eq $hostParts[1]) `
            "cli=$($siblingParts[0])/$($siblingParts[1]) server=$($hostParts[0])/$($hostParts[1])"

        # FrankenPHP 1.13 registers its own frankenphp-cli module under php-cli. It belongs to
        # the host binary, so php.exe never has it, and the app needs nothing from it.
        $siblingExt = @($siblingParts[2].Split(',') | Where-Object { $_ })
        $hostExt = @($hostParts[2].Split(',') | Where-Object { $_ -and $_ -notlike 'frankenphp*' })
        $missing = @($hostExt | Where-Object { $siblingExt -notcontains $_ })
        Check 'the background CLI loads every extension the server does' `
            ($missing.Count -eq 0) `
            $(if ($missing.Count -eq 0) { "$($siblingExt.Count) extensions" } else { "missing: $($missing -join ', ')" })
    } else {
        Check 'the background CLI reports its identity' $false "cli='$siblingIdentity' server='$hostIdentity'"
    }

    $env:PHPRC = $previousPhpRc
} elseif (Test-Path $siblingCli) {
    Write-Host "note: no rendered php.ini - skipping the background-CLI parity probes"
}

# The tools themselves. An absent tool is not a failure, because the checkboxes are opt-out
# and a silent install (T14) or a machine with no internet ends up without them. What is
# asserted is the implication: a tool that was installed runs, from a directory the service
# account can reach.
#
# It checks every executable the catalog promises rather than a sample. MKVToolNix's three
# binaries are three files in one download, and an archive that lost one would pass a check
# that ran mkvmerge alone and then fail on the first track edit.
# Tests\Unit\Deployment\ExternalToolDeploymentVocabularyTest gates this list against
# App\Tools\Provisioning\ToolDownloadCatalog, so a version bump that moves a path cannot
# leave an unverified binary here.
$toolsRoot = Join-Path $dataRoot 'tools'
if (Test-Path $toolsRoot) {
    foreach ($tool in @(
        @{ Name = 'ffmpeg';      Path = 'ffmpeg\bin\ffmpeg.exe';      Args = '-version' },
        @{ Name = 'ffprobe';     Path = 'ffmpeg\bin\ffprobe.exe';     Args = '-version' },
        @{ Name = 'mediainfo';   Path = 'mediainfo\MediaInfo.exe';    Args = '--Version' },
        @{ Name = 'mkvmerge';    Path = 'mkvtoolnix\mkvmerge.exe';    Args = '--version' },
        @{ Name = 'mkvextract';  Path = 'mkvtoolnix\mkvextract.exe';  Args = '--version' },
        @{ Name = 'mkvpropedit'; Path = 'mkvtoolnix\mkvpropedit.exe'; Args = '--version' }
    )) {
        $exe = Join-Path $toolsRoot $tool.Path
        if (-not (Test-Path $exe)) { continue }

        & $exe $tool.Args | Out-Null
        Check "$($tool.Name) runs" ($LASTEXITCODE -eq 0) "exit=$LASTEXITCODE"
    }

    # The positive ACL assertion, for the reason T4 carries one. The data root is locked to
    # SYSTEM and Administrators and these files are executed by the service, and an
    # inherited but empty DACL passes every existence check above and then fails at the one
    # moment it matters. Checking that the ACE exists is the half that cannot be faked.
    $toolsAcl = Get-Acl $toolsRoot
    $serviceCanRead = $toolsAcl.Access | Where-Object {
        $_.IdentityReference.Value -match 'SYSTEM|Administrators' -and
        $_.FileSystemRights.ToString() -match 'FullControl|ReadAndExecute|Modify'
    }
    Check 'tools dir grants the service read+execute' ($null -ne $serviceCanRead) (($toolsAcl.Access | ForEach-Object { $_.IdentityReference.Value }) -join ', ')
} else {
    Write-Host "note: no tools installed - fine if the checkboxes were cleared, or setup had no internet"
}

Write-Host ''
Write-Host "=== T16: the port pre-flight ==="
# The clash itself is not simulated here, because by this point the app is the thing holding
# the port. What can be checked is that the checker ships, runs and agrees with reality. Its
# verdict on a port the app is serving is held, and a checker that reported clear here would
# report clear during a real clash.
$checker = Join-Path $installDir 'bin\check-port.php'
Check 'check-port.php shipped' (Test-Path $checker) $checker
if ((Test-Path $checker) -and (Test-Path $bundledPhp)) {
    # TABULARR_DATA_DIR, for the reason install-service.ps1 sets it around its own call. Without it
    # AppDataRoot falls back to <app>\data and the checker resolves that install's
    # config.json from a directory the installer never created. Measured on the first clean
    # VM pass, the remedy line named "C:/Program Files/Tabularr/data/config.json", a
    # file that does not exist, while the real one sits in %ProgramData%. The verdicts were
    # unaffected, because an explicit --web-port needs no config, so both rows passed while
    # the block underneath them told the operator to edit the wrong file.
    #
    # It also stops the checker creating that directory. BootError and FileLogSink @mkdir
    # their log directory, so the fallback left a data\logs tree inside Program Files that
    # the uninstaller does not track and would not remove.
    $previousDataDir = $env:TABULARR_DATA_DIR
    $env:TABULARR_DATA_DIR = $dataRoot
    try {
        # The preference is lowered across both calls.
        #
        # This block asserts that the checker reports the app's own port as held, so the
        # thing being verified is that it prints its "Another program is using port 7676" report,
        # which BootError sends to stderr among other places. PowerShell 5.1 wraps a native
        # command's stderr in ErrorRecords whenever its output is redirected, and
        # `| Out-Null` is a redirection, so under 'Stop' the success case of this check was a
        # terminating error that took the whole script down before the Check row ran.
        #
        # The file-wide `2>&1` gate in PowerShellScriptsAreAsciiOutsideCommentsTest does not
        # catch this form, because there is no `2>&1` here and only a pipe.
        #
        # $LASTEXITCODE is the contract either way and stderr is not.
        $previousPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'

        # Exit 3 means held. The app is running on this port, so held is the correct
        # answer, and any other answer means the check cannot see listeners on this machine.
        & $bundledPhp php-cli $checker --web-port=$Port | Out-Null
        $heldExit = $LASTEXITCODE

        # And the complementary half, so a checker that answered held unconditionally fails.
        # Port 1 is reserved by IANA and nothing on a Windows box listens there.
        & $bundledPhp php-cli $checker --web-port=1 | Out-Null
        $clearExit = $LASTEXITCODE

        $ErrorActionPreference = $previousPreference

        Check 'port checker sees the running app as holding its port' ($heldExit -eq 3) "exit=$heldExit"
        Check 'port checker reports an unused port as clear' ($clearExit -eq 0) "exit=$clearExit"
    } finally {
        $env:TABULARR_DATA_DIR = $previousDataDir
    }
}

# Asserted because the failure above shows it is possible to put one there. Nothing creates a
# data root inside the install directory, which is what TABULARR_DATA_DIR and %ProgramData% are for,
# and anything that does survives the uninstall, because Inno removes only what it installed.
Check 'no stray data root inside the install directory' `
    (-not (Test-Path (Join-Path $installDir 'data'))) (Join-Path $installDir 'data')

Write-Host ''
Write-Host "=== Tray indicator ==="
$trayProgram = Join-Path $installDir 'deploy\windows\shell\TabularrTray.exe'
Check 'tray program shipped' (Test-Path $trayProgram)
if (Test-Path $trayProgram) {
    $trayNames = (Get-Item $trayProgram).VersionInfo
    Check 'Windows calls the tray Tabularr' `
        ($trayNames.FileDescription -eq 'Tabularr' -and $trayNames.ProductName -eq 'Tabularr') `
        "description=$($trayNames.FileDescription) product=$($trayNames.ProductName)"
}
Check 'tray stop script shipped' (Test-Path (Join-Path $installDir 'deploy\windows\stop-tray.ps1'))
# The tray was a script with its icons beside it, which an upgrade removes.
foreach ($retired in @('tabularr-tray.ps1', 'tray-icons')) {
    Check "no $retired is installed" (-not (Test-Path (Join-Path $installDir "deploy\windows\$retired")))
}
# The Startup shortcut brings the icon back at every logon, and without it the tray is a
# one-shot the user never sees again. It is present only when the installer task was
# selected, which /VERYSILENT accepts by default.
$startupLink = Join-Path ([System.Environment]::GetFolderPath('CommonStartup')) 'Tabularr Tray.lnk'
# The same assertion in both shapes.
#
# An argument that the Desktop shape has a window and a taskbar button, so an indicator
# answers a question already on screen, holds only while the window is open, and the window
# is not what runs the app: the server is a background process under a scheduled task and can
# outlive it. A windowless server with nothing on screen reporting it is the failure the tray
# exists to show, so the task is offered in every shape, checked by default, and /VERYSILENT
# accepts it.
Check 'tray starts at logon' (Test-Path $startupLink) $startupLink
foreach ($trayLink in @($startupLink, (Join-Path ([System.Environment]::GetFolderPath('CommonPrograms')) 'Tabularr\Tabularr Tray Icon.lnk'))) {
    if (Test-Path $trayLink) {
        # The arguments are read through WScript.Shell, which reads an empty text right.
        $target = [TabularrShortcuts.Link]::Target($trayLink)
        $arguments = (New-Object -ComObject WScript.Shell).CreateShortcut($trayLink).Arguments
        Check "$(Split-Path -Leaf $trayLink) starts the tray program" `
            ($target -eq $trayProgram -and $arguments -eq '') "target=$target $arguments"
    }
}

Write-Host ''
Write-Host "=== T7: the hub must reject an unauthenticated subscribe ==="
try {
    $r = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/.well-known/mercure?match=test" -UseBasicParsing -TimeoutSec 4
    Check 'anonymous subscribe rejected' $false "got $($r.StatusCode) - the hub is OPEN"
} catch {
    $code = $_.Exception.Response.StatusCode.value__
    Check 'anonymous subscribe rejected' ($code -eq 401 -or $code -eq 403) "status=$code"
}

Write-Host ''
Write-Host "=== T6: provisioning is idempotent (restart must not re-mint) ==="
if ($Shape -eq 'desktop') {
    # It goes through the power intent, because Stop-ScheduledTask does not stop this app
    # and a stop-wait-start here produces a mess rather than a restart. Ending the task
    # returns it to `Ready` while the detached supervisor and its frankenphp keep serving, so
    # the Start below launches a second supervisor, whose orphan sweep kills the first one's
    # server, which the first one reads as a crash and replaces five seconds later. That is
    # two supervisors and two servers on one port, and the rows after it still went green, so
    # this harness was reporting on a restart that never happened the way it said.
    #
    # The supervisor does the whole thing from one word, draining, relaunching and minting a
    # new launch id, and never leaves its loop, so Task Scheduler's missing restart verb and
    # its MultipleInstancesPolicy=IgnoreNew stop being this script's problem.
    $intentDir = Join-Path $dataRoot 'runtime'
    if (-not (Test-Path $intentDir)) { New-Item -ItemType Directory -Path $intentDir -Force | Out-Null }
    $intentTmp = Join-Path $intentDir "power-intent.verify-$PID.tmp"
    Set-Content -LiteralPath $intentTmp -Encoding utf8 -Value @('restart', ([DateTime]::UtcNow.ToString('o')))
    Move-Item -LiteralPath $intentTmp -Destination (Join-Path $intentDir 'power-intent') -Force

    # The supervisor polls twice a second and then drains, so it is given long enough to
    # have taken the server down before Wait-Http believes the answer.
    Start-Sleep -Seconds 3
} else {
    Restart-Service tabularr -Force
}
Start-Sleep -Seconds 5
$code = Wait-Http
$pub2 = Get-KeyFingerprint 'mercure_publisher_jwt_key'
Check 'app answers after restart' ($code -ge 200 -and $code -lt 400) "status=$code"
Check 'keys unchanged by a restart' ($null -ne $pub2 -and $pub.Fingerprint -eq $pub2.Fingerprint)

Write-Host ''
Write-Host "=== MANUAL STEPS (a script cannot judge these) ==="
Write-Host "  * Reboot the VM and confirm the service comes back on its own."
Write-Host "  * Open http://localhost:$Port/ and press the in-app Restart button;"
Write-Host "    the app should come back and the SERVICE should stay Running."
Write-Host "  * Press Shut down; the app should stop and STAY stopped."
Write-Host "    (These exercise the power-intent contract - docs/PROCESS_LIFECYCLE.md.)"
Write-Host ''
# The maintenance page and the two data-deletion prompts are wizard surfaces, and this script
# installs with /VERYSILENT, which is the mode that skips them. They cannot be driven from
# here, so they are listed rather than faked: a scripted row that exercised the silent path
# would report the wizard as verified while never having shown it. See docs/PACKAGING.md
# "Maintenance, upgrade, and removal".
Write-Host "  * Re-run setup.exe INTERACTIVELY over this install. A maintenance page should"
Write-Host "    appear after Welcome, preselected on repair/upgrade, naming the direction."
Write-Host "    (Keep an older build around to see 'Upgrade' and 'Downgrade' as well.)"
Write-Host "  * On that page choose Remove WITHOUT checking the data checkbox: the app goes,"
Write-Host "    $dataRoot STAYS."
Write-Host "  * Re-install, then Remove WITH the checkbox checked: a second confirmation"
Write-Host "    should default to No, and only after confirming does the data root go."
Write-Host "  * Uninstall once from Apps & features. A 'Your Tabularr data' page should"
Write-Host "    appear after the confirmation, with the delete checkbox UNCHECKED; run it both"
Write-Host "    ways, and once more pressing Cancel on that page (nothing may be removed)."
Write-Host "  * Settings $settingsArrow Status: the update card should name tabularr.com and its last check."
Write-Host "    Set updates.feed_url in config.json to a test manifest to exercise Check Now and"
Write-Host "    the update itself."
Write-Host "  * The shape page: re-run setup.exe INTERACTIVELY and confirm it appears after the"
Write-Host "    destination page, preselected on whatever is registered right now, and that BOTH"
Write-Host "    options, their descriptions AND the closing note are visible without scrolling."
Write-Host "    Check it at 125% display scaling too. (It carried three options until the"
Write-Host "    client/server split; dropping one bought back roughly a third of the surface,"
Write-Host "    but the note still has to fit.)"
Write-Host "  * There is no account page any more. Confirm the task is registered for the user"
Write-Host "    who was AT THE KEYBOARD, which is the interesting case only when Setup was"
Write-Host "    elevated by a DIFFERENT administrator than the one signed in:"
Write-Host "        (Get-ScheduledTask 'Tabularr').Principal.UserId"
Write-Host "    /LOGONUSER=DOMAIN\user is the escape hatch for installing for somebody else."
Write-Host "  * The desktop shortcut checkbox: leave it checked and confirm an icon appears that"
Write-Host "    opens the app; re-run Setup with it CLEARED and confirm the icon is removed."
Write-Host "  * The post-install step: its status line must name what is actually happening"
Write-Host "    (no 'Configuring the service' on an App-mode install, no 'downloading the media"
Write-Host "    tools' when every tool box was cleared), and the progress bar must ANIMATE as a"
Write-Host "    marquee rather than sitting full and still."
Write-Host "  * Switch modes both ways and confirm exactly ONE supervisor survives each time"
Write-Host "    (Get-Service tabularr; Get-ScheduledTask 'Tabularr')."
Write-Host "  * After switching logon -> service, check the data root no longer grants the old"
Write-Host "    account:  icacls $dataRoot"
Write-Host "    Only SYSTEM and Administrators may appear. An explicit ACE survives"
Write-Host "    /inheritance:r, so this is the check that a stale grant was actually removed"
Write-Host "    rather than merely no longer used."
Write-Host "  * Re-run setup.exe INTERACTIVELY over a LOGON-mode install, ideally as a different"
Write-Host "    administrator, then repeat silently (/VERYSILENT with no /LOGONUSER). The task's"
Write-Host "    principal must be UNCHANGED both times - an upgrade must never move the app into"
Write-Host "    a different session:"
Write-Host "    (Get-ScheduledTask 'Tabularr').Principal.UserId"
Write-Host "  * In logon mode: sign out and confirm the app stops answering; sign in and confirm"
Write-Host "    it comes back on its own, with no console window flashing on the desktop."
Write-Host "  * In logon mode: map a drive only your session has (or install RaiDrive), add it as"
Write-Host "    a library path, and scan. This is the whole point of the mode; nothing else in"
Write-Host "    this file proves it."
Write-Host "  * The tray in logon mode: Start Server / Restart Server / Stop Server must work"
Write-Host "    with NO UAC prompt. Then 'Exit': it must ASK whether to stop the app as well -"
Write-Host "    No closes only the icon and leaves the app serving, Yes stops it too, Cancel"
Write-Host "    does neither. With the app already stopped it must not ask at all."
Write-Host "  * The tray in the DESKTOP shape, which is the surface this pass exists to cover."
Write-Host "    Open the app, then END TabularrShell.exe from Task Manager: the window goes"
Write-Host "    and the icon must STAY GREEN, because the server did not go with it. Then"
Write-Host "    'Stop Server' - the confirm must mention closing the window - and it goes gray."
Write-Host "  * ** The tray's Open item, from the state that is now the DEFAULT. ** Open the app,"
Write-Host "    close its window (keep-in-tray on, so the Server keeps serving), then click"
Write-Host "    'Open Tabularr'. It must bring back the WINDOW - not a browser tab, which"
Write-Host "    is what it did before, and which quietly replaces the desktop app with a browser"
Write-Host "    the first time anyone closes a window. Click it AGAIN with the window already"
Write-Host "    open: it must raise that window, not stack a second one (--focus)."
Write-Host "  * The tray's Start Server item must NOT open a window: stop the app, click Start,"
Write-Host "    and confirm the icon goes green with no TabularrShell.exe on screen. That is"
Write-Host "    what Open is for, and the two items are deliberately different now."
Write-Host "  * The tray's SHUTTING-DOWN state, which no Windows API reports and which nothing"
Write-Host "    here can assert. Press the in-app Restart: the icon must turn RED and read"
Write-Host "    'restarting' within a few seconds, then go green again. Press the in-app Shut"
Write-Host "    down: red 'shutting down', then gray. In SERVICE mode this is the harder case -"
Write-Host "    a restart never touches the service, so the SCM says Running throughout and the"
Write-Host "    port is the only observable."
Write-Host "  * Start Menu > Tabularr: BOTH entries. 'Tabularr' opens the page;"
Write-Host "    'Start Tabularr' must bring the app back after an in-app Shut down - with a"
Write-Host "    UAC prompt in service mode and none in logon mode - and then open it. Test it"
Write-Host "    with the tray icon closed, which is the situation it exists for."
Write-Host "  * The tools page on a machine that ALREADY has ffmpeg/mediainfo/mkvtoolnix:"
Write-Host "    each detected package must come up UNCHECKED with a note under the list saying"
Write-Host "    so. Check one anyway and confirm install.log shows it installing our own copy"
Write-Host "    rather than 'already provided by this system - skipped'."
Write-Host "  * A machine with NONE of them: all three still checked, no note, unchanged."
Write-Host "  * The installed tree must have NO docs folder:  dir '$installDir\docs'"
Write-Host ''
Write-Host "  --- The window (run this script with -Shape desktop; these are the windowed surfaces) ---"
Write-Host "  * The shape page must offer TWO options, with 'Always running' preselected on a"
Write-Host "    fresh install."
Write-Host "  * ** The desktop app is installed in BOTH shapes. ** After a SERVICE install,"
Write-Host "    Start menu > Tabularr must still open a window, and it must attach to the"
Write-Host "    already-running service rather than trying to start anything."
Write-Host "  * ** No console window may flash ** when the app starts - opening the window from"
Write-Host "    the Start menu or the desktop, and at sign-in when the Startup shortcut is"
Write-Host "    present. That is what"
Write-Host "    TabularrRun.exe exists for; confirm the task actually uses it:"
Write-Host "    (Get-ScheduledTask 'Tabularr').Actions.Execute"
Write-Host "  * The window must open with NO focus ring drawn round the 'Tabularr' brand"
Write-Host "    link in the top bar. Pressing Tab afterwards must still move focus into the page."
Write-Host "  * After a fresh Desktop-shape install NOTHING is running - that is correct. The"
Write-Host "    finish page's 'Open Tabularr' is what starts it for the first time."
Write-Host "  * Start menu > Tabularr opens a WINDOW (not a browser tab) with its own"
Write-Host "    taskbar entry. ** Launch it a SECOND time: a SECOND WINDOW must open ** onto the"
Write-Host "    same app, Explorer-style. Ctrl+N must do the same from inside a window."
Write-Host "  * ** Closing a non-last window asks nothing and stops nothing. ** With two windows"
Write-Host "    open, close one: no dialog, no toast, the Server still answering on port $Port."
Write-Host "  * ** Closing the LAST window leaves the Server running, by default. ** It must"
Write-Host "    close at once, raise a Windows toast saying the Server is still running, and"
Write-Host "    leave (Get-ScheduledTask 'Tabularr').State -> Running. Reopening must"
Write-Host "    attach to the SAME server (no second frankenphp, same launch id on /api/health)."
Write-Host "  * Then turn OFF Settings $settingsArrow Desktop $settingsArrow 'Keep running when I close the window' and"
Write-Host "    close the last window again: now it must stop within a few seconds"
Write-Host "    (State -> Ready, nothing on port $Port), and there must be NO toast."
Write-Host "  * ** The busy-quit dialog. ** Start a library scan, then close the window. It must"
Write-Host "    NAME the running task and offer Quit anyway / keep running / go back. Take each"
Write-Host "    branch once: 'keep running' must close the window and leave the app serving"
Write-Host "    (reopening reattaches to it rather than starting a second one)."
Write-Host "  * Sign out of the app (or let the session expire), then close the window: it must"
Write-Host "    say it could not ask the app to stop and offer to stop it anyway."
Write-Host "  * In-app Restart from inside the window: the page must come back on its own."
Write-Host "    The window is never navigated away, so there must be no browser error page."
Write-Host "  * Settings $settingsArrow Schedules must carry the note about nothing firing while the Server"
Write-Host "    is stopped. The topbar power menu must say 'Quit', not 'Shut down'."
Write-Host "  * ** Settings $settingsArrow Desktop exists in the WINDOW and not in a browser tab. ** Open the"
Write-Host "    same install in a browser: the sidebar entry must be absent, and navigating to"
Write-Host "    /settings/desktop directly must explain where those settings live rather than"
Write-Host "    404 or show dead toggles."
Write-Host "  * Check 'Start the Server when I sign in' and confirm the shortcut appears at"
Write-Host "    [Environment]::GetFolderPath('Startup')\'Tabularr Server.lnk'; uncheck it"
Write-Host "    and confirm it goes. Sign out and back in with it ON: the Server must be up and"
Write-Host "    NO window may open."
Write-Host "  * ** WebView2 missing. ** On a Windows 10 image with no Edge WebView2 runtime,"
Write-Host "    the shortcut must open the default browser plus a small window offering Open"
Write-Host "    and Quit - not an error, and nothing downloaded."
Write-Host "  * ** WebView2 present but BROKEN ** (rename its install folder): the window must"
Write-Host "    name the reason, open the browser on its own, AND offer a CLICKABLE link to"
Write-Host "    the app. This is a different code path from the one above and is the one the"
Write-Host "    owner actually hit."
Write-Host "  * ** In BOTH of those, closing the window must not strand a Server nobody can"
Write-Host "    see. ** With 'keep running' OFF it must stop the app outright"
Write-Host "    ((Get-ScheduledTask 'Tabularr').State -> Ready, nothing on port $Port);"
Write-Host "    with it ON the tray icon must be there saying the Server is up."
Write-Host "  * The app's OWN Quit (topbar power menu) must close the window as well as stop the"
Write-Host "    app. It used to leave the window sitting over a server that had already gone."
Write-Host "  * ** Quitting must WAIT for the app to go. ** Close the window with nothing running:"
Write-Host "    it must say 'Stopping Tabularr...' and stay until the port is silent, and"
Write-Host "    closing it again during that wait must close it at once. Reopening immediately"
Write-Host "    after it goes must give a working window, not a page that dies underneath you."
Write-Host "  * ** Sign out of Windows with TWO app windows open. ** Neither may appear on the"
Write-Host "    'these apps are preventing you from signing out' screen, and neither may raise"
Write-Host "    a dialog. Sign back in: nothing is running, and opening the app works normally."
Write-Host "    (The window procedure is chained PER WINDOW; one shared slot used to hand the"
Write-Host "    first window's messages to the second window's handler.)"
Write-Host "  * ** Drag a row onto a folder row, in the same window and then into a SECOND"
Write-Host "    window. ** Both must offer Move here / Copy here / Cancel and then actually move"
Write-Host "    the file, with the row leaving the table. Dragging the same row out to Explorer"
Write-Host "    must still COPY it, and dragging a file IN from Explorer must still import."
Write-Host "  * ** Drag a row that is NOT currently checked. ** It must become the selection as"
Write-Host "    the drag begins; the previously-checked rows must not stay lit."
Write-Host "  * ** Scroll a large folder, minimize the window mid-scroll, restore it and keep"
Write-Host "    scrolling. ** Rows must keep loading."
Write-Host "  * On a machine with NO WebView2 runtime, the installer must say so on the shape"
Write-Host "    page itself - before the choice, not after the install."
Write-Host "  * Switch Desktop shape -> service and back, and confirm exactly ONE supervisor"
Write-Host "    survives each time, and that the task still has NO triggers afterwards."
Write-Host "  * ** The catch-up for an install older than the sign-in default. ** Install a"
Write-Host "    setup.exe older than SignInDefaultSinceVersion in the Desktop shape, delete the"
Write-Host "    Startup shortcut, then upgrade with this one: the shortcut must be back. Delete"
Write-Host "    it again and upgrade once more: it must stay gone."
Write-Host "  * ** The upgrade from the old logon mode. ** Install the PREVIOUS setup.exe with"
Write-Host "    /MODE=logon, then upgrade with this one and re-run this script with"
Write-Host "    -Shape desktop -ExpectStartAtLogon: the trigger must be gone and the Startup"
Write-Host "    shortcut must have taken its place."

if ($KeepInstalled) {
    Write-Host ''
    Write-Host "-KeepInstalled given; leaving it installed. Failures so far: $script:Failures"
    exit ([int]($script:Failures -gt 0))
}

Write-Host ''
Write-Host "=== T12/T13: uninstall ==="
$uninstaller = Get-ChildItem -LiteralPath $installDir -Filter 'unins*.exe' -ErrorAction SilentlyContinue |
    Select-Object -First 1
if ($null -eq $uninstaller) {
    Check 'uninstaller found' $false 'no unins*.exe under Program Files\Tabularr'
} else {
    $u = Start-Process -FilePath $uninstaller.FullName -ArgumentList '/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART' -Wait -PassThru
    Check 'uninstaller exit code 0' ($u.ExitCode -eq 0) "exit=$($u.ExitCode)"
    Start-Sleep -Seconds 5

    Check 'service unregistered' ($null -eq (Get-Service tabularr -ErrorAction SilentlyContinue))
    # Both, whichever was installed. An uninstall that removed only the mode it guessed
    # would leave a scheduled task pointing at a deleted directory, retried at every logon.
    $taskAfter = $null
    try { $taskAfter = Get-ScheduledTask -TaskName 'Tabularr' -ErrorAction Stop } catch { }
    Check 'logon task unregistered' ($null -eq $taskAfter)
    Check 'firewall rule removed' ($null -eq (Get-NetFirewallRule -DisplayName 'Tabularr' -ErrorAction SilentlyContinue))
    Check 'firewall rule for the Server removed' ($null -eq (Get-NetFirewallRule -DisplayName 'Tabularr Server' -ErrorAction SilentlyContinue))
    Check 'firewall rule for PHP removed' ($null -eq (Get-NetFirewallRule -DisplayName 'Tabularr PHP' -ErrorAction SilentlyContinue))
    # Whatever their names, because Windows names the rules it adds while it asks about a program
    # after the program's own description.
    $installedFrankenPhp = Join-Path $installDir 'runtime\frankenphp\frankenphp.exe'
    $frankenPhpRulesLeft = @(Get-NetFirewallApplicationFilter -ErrorAction SilentlyContinue |
        Where-Object { [Environment]::ExpandEnvironmentVariables("$($_.Program)".Trim('"')) -ieq $installedFrankenPhp })
    Check 'no firewall rule for frankenphp.exe left' ($frankenPhpRulesLeft.Count -eq 0) "rules=$($frankenPhpRulesLeft.Count)"
    # The tray is the only piece that lives in a user's session, so nothing else in the
    # uninstall reaches it, and an icon still reporting on an app that is gone is the
    # leftover a user notices.
    Check 'tray startup shortcut removed' (-not (Test-Path $startupLink))
    # This row proves nothing after a silent install, because the finish-page [Run] entry
    # carries `skipifsilent`, so /VERYSILENT never starts the tray and the uninstall has
    # nothing to stop. To make it mean something, start the tray by hand from the Start Menu
    # "Tray Icon" shortcut, re-run with -KeepInstalled, then uninstall.
    $trayStillRunning = @(Get-CimInstance Win32_Process -Filter "Name='TabularrTray.exe'" -ErrorAction SilentlyContinue)
    Check 'tray process stopped' ($trayStillRunning.Count -eq 0) "$($trayStillRunning.Count) still running"
    # The library database is not collateral damage.
    Check 'DATA ROOT KEPT' (Test-Path $dataRoot) $dataRoot
    Check 'config.json kept' (Test-Path $configPath)
    # The other side: everything that is not the data root goes. Inno removes the
    # files it installed and any directory left empty, so a surviving install directory
    # means something put a file there that the installer did not, such as a stray data
    # root, a log or a crash dump. They are named rather than counted, because a count is
    # unactionable.
    $leftovers = @(Get-ChildItem -LiteralPath $installDir -Recurse -Force -ErrorAction SilentlyContinue |
        Where-Object { -not $_.PSIsContainer } | Select-Object -First 10 -ExpandProperty FullName)
    Check 'install directory removed' (-not (Test-Path $installDir)) `
        $(if ($leftovers.Count) { 'left behind: ' + ($leftovers -join ', ') } else { $installDir })
}

Write-Host ''
if ($script:Failures -eq 0) {
    Write-Host 'ALL CHECKS PASSED.' -ForegroundColor Green
} else {
    Write-Host "$script:Failures CHECK(S) FAILED." -ForegroundColor Red
}
Write-Host "Reminder: $dataRoot is intentionally left behind. Delete it by hand."
exit ([int]($script:Failures -gt 0))
