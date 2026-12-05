<#
.SYNOPSIS
    Supervisor for the app's restart/shutdown controls (Windows / development).

.DESCRIPTION
    The Windows twin of deploy/run-app.sh, and the harness the feature is verified against
    locally. The app cannot stop itself: measured on a Windows 10 host, `exit(0)` inside a
    request under `php -S` ends the request and the same PID goes on serving. It writes a
    one-line intent file instead and this loop does the rest.

    Contract (docs/PROCESS_LIFECYCLE.md):
        <DataDir>\runtime\power-intent  contains "restart" or "shutdown" on line 1.

    This script starts the dev server, polls for that file, stops the server when it
    appears, and either loops (restart) or exits (shutdown).

.PARAMETER Port
    Port for the built-in PHP dev server. 8812, 8822 and 8877 are reserved on this host.

.PARAMETER DataDir
    The app data root. In a worktree it points at the main checkout's data root, or the app
    resolves <worktree>\data and creates an empty database on first boot, and a UI check
    then runs against zero rows that read as the real library.

.PARAMETER Command
    Optional: run something other than the built-in dev server (e.g. frankenphp).

.PARAMETER FrankenPhp
    Path to frankenphp.exe. Supplying it switches this script from the dev server to the
    production shape: worker mode behind the repository's generated Caddyfile, with the
    Mercure hub served by the same binary. It also renders deploy\php.windows.ini and points
    PHPRC at the result, because the Windows bundle ships no compiled-in extensions and
    without that the first request dies on `Class "SQLite3" not found`.

.PARAMETER Caddyfile
    The rendered Caddyfile to run, by default <data root>\runtime\Caddyfile. Generate it
    with `php bin/render-caddyfile.php --write` from this checkout, which serves the folder
    the renderer runs from.

.PARAMETER LogFile
    Also append this supervisor's own output to a file, and send the server's stdout and
    stderr to two files beside it.

    The user-session Desktop install shape needs it and nothing else does. Under WinSW the
    service's <logpath> captures all of this, and a developer running this script by hand is
    reading the console. A logon task has neither, and with -HideConsole there is no console
    at all, so without this a server that refuses to start says nothing.

.PARAMETER HideConsole
    Hide this process's console window immediately.

    Task Scheduler launches powershell.exe in the user's own session, where a console window
    appears on their desktop at every logon. `-WindowStyle Hidden` on the launching command
    line still paints one for a frame or two before it applies, and doing it from inside is
    what removes it. Both are used.

.PARAMETER InstallShape
    How this install is supervised, either `service` or `desktop`. It is exported as
    APP_INSTALL_SHAPE for the app to read through App\Core\Lifecycle\InstallShape, which is
    how the in-app update button knows it cannot elevate in the unelevated shape, and how
    Settings > Schedules knows to say that nothing fires while the Server is stopped. Empty
    means the installer did not install this, which is a development run, and the app treats
    it as unknown rather than guessing.

    `logon` and `app` are refused by the ValidateSet below rather than mapped. Both named a
    per-user scheduled task and meant the same thing to this script, and the distinction is
    gone (docs/DESKTOP.md "Install shapes"). A supervisor is re-registered by every
    install, so a manifest still passing one of them is a broken upgrade worth reporting.

.EXAMPLE
    deploy\run-app.ps1 -Port 8899 -DataDir C:\projects\tabularr\data

.EXAMPLE
    deploy\run-app.ps1 -FrankenPhp C:\Tools\frankenphp\frankenphp.exe -DataDir C:\ProgramData\Tabularr
#>
[CmdletBinding()]
param(
    [int] $Port = 8899,
    [string] $DataDir,
    [string[]] $Command,
    [string] $FrankenPhp,
    [string] $Caddyfile,
    [int] $GracefulStopMilliseconds = 10000,
    [string] $LogFile,
    [ValidateSet('', 'service', 'desktop')] [string] $InstallShape = '',
    [switch] $HideConsole
)

$ErrorActionPreference = 'Stop'

# The start-up timeline, taken before anything else runs. The log file is not open yet, so the
# first lines are written once it is. See Write-StageTime.
$script:scriptStartedAt = Get-Date
$script:stageClock = [System.Diagnostics.Stopwatch]::StartNew()

$caddyfileExplicit = $PSBoundParameters.ContainsKey('Caddyfile')

$appRoot = Split-Path -Parent $PSScriptRoot

# Before anything else that could paint on the user's desktop.
if ($HideConsole) {
    $consoleHider = @'
using System;
using System.Runtime.InteropServices;
public static class TabularrSupervisorConsole {
    [DllImport("kernel32.dll")] public static extern IntPtr GetConsoleWindow();
    [DllImport("user32.dll")] public static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);
    public static void Hide() {
        IntPtr handle = GetConsoleWindow();
        if (handle != IntPtr.Zero) { ShowWindow(handle, 0); }
    }
}
'@
    try {
        Add-Type -TypeDefinition $consoleHider
        [TabularrSupervisorConsole]::Hide()
    } catch {
        # A hidden window is a nicety and never a reason not to start the app.
    }
    $script:consoleHiddenAfter = $script:stageClock.ElapsedMilliseconds
}

if ([string]::IsNullOrWhiteSpace($DataDir)) {
    # The rule App\Config\AppDataRoot applies: TABULARR_DATA_DIR when set, else <app>\data.
    $DataDir = if ($env:TABULARR_DATA_DIR) { $env:TABULARR_DATA_DIR } else { Join-Path $appRoot 'data' }
}
. (Join-Path $PSScriptRoot 'windows\startup-issue.ps1')
. (Join-Path $PSScriptRoot 'windows\app-processes.ps1')

$runtimeDir = Join-Path $DataDir 'runtime'
$intentFile = Join-Path $runtimeDir 'power-intent'
# When this supervisor last stopped the server because someone asked. The app's orphan sweep
# reads it, through App\Core\Lifecycle\StopRecord, so a task the stop ended reads as stopped
# rather than as a failure. This script writes it for a power intent, and
# deploy\windows\stop-service.ps1 writes it for a service stop, which ends this process.
$stopRecordFile = Join-Path $runtimeDir 'stop-requested'
# Present from a refused start until the service's stop hook has read it.
$refusedStartFile = Join-Path $runtimeDir 'refused-start'
$pollMilliseconds = 500
# The finer poll that times the server's bind, and how long it runs at that step.
$bindPollMilliseconds = 100
$bindWatchMilliseconds = 60000
# How often, while the server serves, this supervisor asks it for /api/health, and how long it
# waits for the answer's first bytes. The server starts its background runner again only when
# it boots and when it serves a request, so a runner that stopped while nobody opened a page
# stayed down, with no schedule firing and no watched folder scanned. The request keeps that
# from lasting more than about a minute, as deploy/run-app.sh does.
$runnerCheckSeconds = 60
$runnerCheckWaitMilliseconds = 5000
# How often, while the server serves, this supervisor writes the file of trusted roots again from
# the Windows root stores, which deploy\render-php-ini.ps1 writes at every start. A root removed
# from Windows, or added to it, then counts within this time rather than from the next start. The
# read takes about 15 ms, and the file is written only when what it holds changed.
$trustedRootsCheckSeconds = 60

# Advertise the supervisor to the app. It is a process environment variable rather than a
# Caddyfile `env` directive, which populates only the request environment and is invisible
# at boot.
$env:APP_LIFECYCLE_SUPERVISED = '1'
$env:TABULARR_DATA_DIR = $DataDir
if ($InstallShape -ne '') {
    $env:APP_INSTALL_SHAPE = $InstallShape
}

# Points Caddy's data and config folders at <runtime>\caddy, so Mercure's transport file,
# mercure.db, belongs to this data root. Caddy otherwise keeps both under %AppData%\Caddy, one
# folder per Windows account, and a second FrankenPHP of that account stops at start with
# "invalid transport: timeout" while the first holds the file. Caddy reads XDG_DATA_HOME and
# XDG_CONFIG_HOME before %AppData% on every OS, as the Docker image relies on under /data.
function Set-CaddyStateDirectory([string] $runtimeDirectory) {
    $env:XDG_DATA_HOME = $runtimeDirectory
    $env:XDG_CONFIG_HOME = $runtimeDirectory
}
Set-CaddyStateDirectory $runtimeDir

if (-not (Test-Path $runtimeDir)) {
    New-Item -ItemType Directory -Path $runtimeDir -Force | Out-Null
}

# Where this supervisor's own output goes.
#
# Nowhere, unless -LogFile was given. The service mode has WinSW's <logpath> and a developer
# has a console. The parameter's help says why the logon task has neither.
#
# There is one generation of rollover, at startup only. This file collects a handful of
# lines per launch, so a size cap is about a machine that has been restarting in a loop for
# a month rather than about routine growth, and rotating mid-run would mean holding a handle
# across the roll.
$script:LogFilePath = ''
$script:ServerOutLog = ''
$script:ServerErrLog = ''
if (-not [string]::IsNullOrWhiteSpace($LogFile)) {
    # A bare filename has no parent, and Split-Path returns '' rather than '.' for one.
    # Join-Path with an empty first argument throws, and this file runs under 'Stop', so a
    # hand-run `-LogFile app.log` would take the supervisor down before it started anything,
    # which is the failure this parameter exists to make visible. The manifests pass an
    # absolute path, so this fires only for a person at a prompt.
    $logDir = Split-Path -Parent $LogFile
    if ([string]::IsNullOrWhiteSpace($logDir)) {
        $logDir = (Get-Location).Path
        $LogFile = Join-Path $logDir $LogFile
    }
    if (-not (Test-Path $logDir)) {
        New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    }
    try {
        $existing = Get-Item -LiteralPath $LogFile -ErrorAction SilentlyContinue
        if ($existing -and $existing.Length -gt 5242880) {
            Move-Item -LiteralPath $LogFile -Destination ($LogFile + '.1') -Force
        }
    } catch { }

    $script:LogFilePath = $LogFile
    # Named off the part before the first dot rather than with
    # GetFileNameWithoutExtension. The file given here is `tabularr.out.log`, matching
    # what WinSW writes in the other mode, and dropping only the last extension would name
    # the children `tabularr.out.server.err.log`.
    $logBase = ((Split-Path -Leaf $LogFile) -split '\.')[0]
    $script:ServerOutLog = Join-Path $logDir ($logBase + '.server.out.log')
    $script:ServerErrLog = Join-Path $logDir ($logBase + '.server.err.log')
}

# The service's log is this process's stdout, so the encoder on it is the only writing point
# for every line an operator reads in tabularr.out.log.
#
# Windows PowerShell 5.1 leaves [Console]::OutputEncoding on the OEM console codepage, 437 here,
# which has no em dash. The SMB database refusal's em dash left this process as a lone `?` and
# reached the log as a `?"` where a sentence was meant. Nothing downstream can undo that, because
# the character is gone before WinSW sees a byte, so it is fixed here rather than by spelling the
# message in ASCII.
#
# There is no BOM, because this is a stream rather than a file and WinSW appends these bytes
# to a log that already has content. It is best effort, because a host with no console
# handle throws on the setter and the supervisor still has to start.
try {
    [Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
} catch {
    # Redirected without a console, or a host that will not take the setter. The lines still
    # go out and only a non-ASCII one degrades.
}

function Write-Log([string] $message) {
    $line = "[run-app] $message"
    Write-Host $line
    if ($script:LogFilePath -ne '') {
        # Best effort, always. A supervisor that died because it could not write its own
        # log would be a bad trade for a diagnostic.
        try {
            Add-Content -LiteralPath $script:LogFilePath -Encoding utf8 `
                -Value ((Get-Date).ToString('yyyy-MM-dd HH:mm:ss.fff') + ' ' + $line)
        } catch { }
    }
}

# Logs how long the start-up step that just finished took, and restarts the clock for the next.
#
# A cold start spends seconds before the server binds, and these lines are the only record of
# where. The desktop window writes its own `[shell]` lines into the same file, so one file reads
# from the click to the first answer. See docs/DESKTOP.md "Start-up timeline".
function Write-StageTime([string] $stage) {
    Write-Log ('{0} took {1} ms' -f $stage, $script:stageClock.ElapsedMilliseconds)
    $script:stageClock.Restart()
}

# The first line of every run: when Windows created this powershell.exe, and how long it spent
# loading before this script's first line ran. On a cold start that load is one of the costs.
function Write-SupervisorStarted {
    $created = $null
    try { $created = [System.Diagnostics.Process]::GetCurrentProcess().StartTime } catch { }
    if ($null -eq $created) {
        Write-Log "supervisor started (pid $PID)"
        return
    }
    $loadMilliseconds = [int]($script:scriptStartedAt - $created).TotalMilliseconds
    Write-Log ('supervisor started (pid {0}); powershell.exe was created at {1} and spent {2} ms loading before this script ran' -f
        $PID, $created.ToString('HH:mm:ss.fff'), $loadMilliseconds)
}

Write-SupervisorStarted
if ($HideConsole) {
    Write-Log ('hiding the console took {0} ms' -f $script:consoleHiddenAfter)
}
Write-StageTime 'preparing the supervisor'

# How long the service waits for WinSW to end it after asking for its own stop.
$ownServiceStopWaitSeconds = 60

# How long the service lets WinSW copy its last lines into tabularr.out.log before asking
# for the stop. WinSW drops what it has not copied when it ends this process, and a refusal 2 s
# after the start lost every line of that start on a Windows 11 guest.
$outputDrainSeconds = 3

# Asks the service manager to stop this service, and returns sc.exe's status.
function Request-OwnServiceStop {
    & sc.exe stop tabularr | Out-Null
    return $LASTEXITCODE
}

# Ends the supervisor so that the app stays down, with -Code in the desktop shape.
#
# The service asks the service manager for its own stop instead, because WinSW 2 restarts every
# exit other than 0, and reports a 0 exit as a stop only with full access to the service
# manager. A service account that is not an administrator lacks it, and the service then stays
# Running with nothing in it. install-service.ps1 grants that account the stop.
function Exit-StayingDown([int] $code) {
    if ($InstallShape -ne 'service') {
        exit $code
    }
    [Console]::Out.Flush()
    Start-Sleep -Seconds $outputDrainSeconds
    $status = Request-OwnServiceStop
    if ($status -eq 0) {
        Start-Sleep -Seconds $ownServiceStopWaitSeconds
    } else {
        Write-Log "could not ask the service manager to stop the tabularr service (sc.exe exit $status)"
    }
    exit 0
}

# Ends a start this script refused, with 78, sysexits.h EX_CONFIG, as deploy/run-app.sh does. A
# refusal is a configuration that a restart cannot fix. The reason becomes the startup issue the
# tray and the installer show, and one log line.
function Exit-RefusedStart([string] $reason) {
    Write-StartupIssue $DataDir $reason | Out-Null
    Write-Log $reason
    # The service's stop hook removes the startup issue, and this record has it keep the reason.
    try { Set-Content -LiteralPath $refusedStartFile -Value $reason -Encoding utf8 -ErrorAction Stop } catch { }
    Stop-DetachedChildren
    Exit-StayingDown 78
}

# Render deploy\php.windows.ini for this machine's bundle and point PHPRC at it.
#
# The rendering lives in deploy\render-php-ini.ps1, because the installer needs the same
# file before this supervisor has run: post-install.ps1 shells out to the bundled runtime
# for bin\install-tool.php, which needs ext-curl and the CA bundle. One authority serves two
# callers, and that file says what the substitutions guard against.
#
# PHPRC is set here rather than in the shared function, because it is a property of the
# process about to launch the server. It is set in the launching shell rather than in a
# Caddyfile `env` directive, because Caddy's env populates only the request environment and
# anything a worker needs at boot is invisible there. TABULARR_DATA_DIR is set above for the same
# reason.
. (Join-Path $appRoot 'deploy\render-php-ini.ps1')

# Writes the file of trusted roots again while the server serves, when the rendered ini names it,
# and logs how many certificates it holds once it changed. A failure is logged and the old file
# stays, because the next check tries again and a start renders it anew.
function Update-TrustedRoots([string] $frankenPhpExe) {
    $rootsFile = Join-Path $env:PHPRC 'trusted-roots.pem'
    $caBundle = Join-Path (Split-Path -Parent $frankenPhpExe) 'cacert.pem'
    if (-not (Test-Path -LiteralPath $rootsFile -PathType Leaf) -or -not (Test-Path -LiteralPath $caBundle -PathType Leaf)) {
        return
    }
    try {
        $added = Write-TabularrTrustedRoots -CaBundle $caBundle -Target $rootsFile -OnlyWhenChanged
        if ($added -ge 0) {
            Write-Log "trusted roots changed in Windows, so $rootsFile now holds the bundle and $added certificates of the Windows root stores"
        }
    } catch {
        Write-Log "WARNING: the file of trusted roots could not be written again, so it stays as it was: $($_.Exception.Message)"
    }
}

function Initialize-PhpIni([string] $frankenPhpExe) {
    # An extension file that is missing stays missing until somebody restores it, so the start is
    # refused rather than retried, and the sentence becomes the startup issue the tray shows.
    $extensionProblem = Get-TabularrPhpExtensionProblem -FrankenPhpExe $frankenPhpExe -AppRoot $appRoot
    if ($extensionProblem -ne '') {
        Exit-RefusedStart $extensionProblem
    }
    $env:PHPRC = Initialize-TabularrPhpIni -FrankenPhpExe $frankenPhpExe -DataDir $DataDir -AppRoot $appRoot
    # The segment this launch opens, in the supervisor's own log. The Desktop shape keeps only
    # that file, and a crash on start is read against the segment it opened.
    $segment = Select-String -LiteralPath (Join-Path $env:PHPRC 'php.ini') -Pattern '^opcache\.cache_id = (\S+)' -ErrorAction SilentlyContinue |
        Select-Object -First 1
    if ($null -ne $segment) {
        Write-Log "OPcache segment: $($segment.Matches[0].Groups[1].Value)"
    }
}

# The Windows half of the systemd unit's ExecStartPre, and it is here for the reason that
# one has no leading '-'. provision.php's refusals are fatal, and the one they exist to stop
# is a database directory on a network location. SQLite cannot take its locks there, so the
# app creates an empty database and never serves, which on Windows surfaces as a bare HTTP
# 500 from a service reporting Running, with nothing on the share and no message naming a
# network filesystem, as OS_TESTING_MATRIX.md row M20 records.
#
# It runs on every launch rather than once at install, because db_dir is a setting and the
# configuration that breaks this is usually made long after the install that would have
# caught it. provision is idempotent and prints one line on a healthy install.
#
# It runs after Initialize-PhpIni and never before. The mapped-drive half of the check calls
# GetDriveTypeW through FFI, and FFI arrives with the rendered ini that PHPRC points at.
# Without it the check degrades to the UNC-prefix test and a mapped drive is missed.
function Assert-DataRootIsUsable([string] $frankenPhpExe) {
    $provision = Join-Path $appRoot 'bin\provision.php'
    if (-not (Test-Path $provision)) {
        return
    }

    # Start-Process rather than the call operator, and neither `2>&1` nor `2>`.
    #
    # This script sets $ErrorActionPreference = 'Stop', and Windows PowerShell 5.1 wraps
    # every stderr line of a native command in an ErrorRecord the moment its stderr is
    # redirected at all, so under 'Stop' the first line provision writes throws before
    # $LASTEXITCODE can be read. Measured with `2> $file`: the service stopped, the refusal
    # reached the log as a NativeCommandError stack trace naming run-app.ps1, and the exit
    # code was lost with it. Start-Process hands both streams to files outside the PowerShell
    # error machinery and gives back the real ExitCode.
    #
    # It waits with WaitForExit rather than -Wait. Windows PowerShell 5.1's -Wait checks the
    # process once a second, so a 100 ms provision cost a whole second of every start, measured
    # at 1027 to 1040 ms against 90 to 105 ms. Without -Wait, ExitCode stays empty unless the
    # handle is read while the process runs, because .NET keeps the status only on a handle it
    # already holds, so the handle is read straight after the start.
    $stderrPath = Join-Path $runtimeDir 'provision-preflight.err'
    $stdoutPath = Join-Path $runtimeDir 'provision-preflight.out'
    try {
        $probe = Start-Process -FilePath $frankenPhpExe `
            -ArgumentList @('php-cli', (Format-CommandArgument $provision)) `
            -NoNewWindow -PassThru `
            -RedirectStandardOutput $stdoutPath -RedirectStandardError $stderrPath
    } catch {
        # A file another program has open for a moment frees, so this start is retried.
        Write-StartupIssue $DataDir "The bundled PHP runtime $frankenPhpExe could not start: $($_.Exception.Message)" | Out-Null
        throw
    }
    $null = $probe.Handle
    $probe.WaitForExit()
    $provisionExit = $probe.ExitCode

    # ReadAllLines with an explicit UTF-8 encoder rather than Get-Content.
    #
    # provision writes UTF-8, and Get-Content without -Encoding decodes it as the ANSI
    # codepage, which is a lossy re-spelling of the string this function then logs and
    # throws. Measured on a Windows host, the refusal's em dash came back as the three
    # characters `â€"` and its middle dot as `Â·`.
    # deploy\windows\installer\build-installer.ps1's version stamping has the same hazard and
    # the same remedy.
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)

    if (Test-Path $stdoutPath) {
        foreach ($line in [System.IO.File]::ReadAllLines($stdoutPath, $utf8NoBom)) {
            if ("$line".Trim() -ne '') { Write-Log ([string] $line) }
        }
    }

    $refusal = ''
    if (Test-Path $stderrPath) {
        $refusal = (([System.IO.File]::ReadAllLines($stderrPath, $utf8NoBom)) -join ' ').Trim()
    }

    # A process can end before its handle is read above, and then has no exit status. One Windows
    # cannot load ends that fast, so the runtime is asked again in a call that always has one.
    $runtimeExit = $provisionExit
    if ($null -eq $runtimeExit) {
        & $frankenPhpExe version | Out-Null
        $runtimeExit = $LASTEXITCODE
    }
    # A runtime Windows cannot load stays that way until somebody repairs it, so this is a refusal too.
    $runtimeProblem = Get-TabularrRuntimeProblem $runtimeExit $frankenPhpExe $appRoot
    if ($runtimeProblem -ne '') {
        Exit-RefusedStart $runtimeProblem
    }

    # 78 is provision.php refusing this data root, which the next attempt would refuse again.
    if ($provisionExit -eq 78) {
        Exit-RefusedStart ("Tabularr cannot use its data folder, so it was not started. " + $refusal +
               " Fix that, then start Tabularr again.")
    }
    if ($refusal -ne '') {
        Write-Log $refusal
    }

    if ($provisionExit -ne 0) {
        # Any other failure is thrown rather than logged, because a server must not start on
        # a data root provision could not prepare. The service's failure actions retry it,
        # since a retry may succeed where a refusal never does.
        $failure = "Tabularr cannot use its data folder, so it was not started. " + $refusal +
            " Fix that, then start Tabularr again."
        Write-StartupIssue $DataDir $failure | Out-Null
        throw $failure
    }
}

# Whether the site binds 127.0.0.1 and [::1] alone, which Prepare-Caddyfile reads out of the file.
$script:bindsLoopbackAlone = $false
# Whether the server's port is config.json's server.port, through the Caddyfile this script
# renders, which Prepare-Caddyfile decides. A wait for a held port then ends when it changes.
$script:portFollowsConfig = $false
$usesBuiltInServer = (-not $Command -or $Command.Count -eq 0) -and (-not $FrankenPhp)
$webPortForIssue = $Port
# Whether the Caddyfile gives the server an admin socket to stop it through. Prepare-Caddyfile
# reads it out of the file.
$AdminSocketConfigured = $false

if ($FrankenPhp) {
    if (-not (Test-Path $FrankenPhp)) {
        Exit-RefusedStart "The bundled PHP runtime $FrankenPhp is missing. Antivirus may have quarantined it: check its logs, restore the file, and exclude $appRoot."
    }
    if ([string]::IsNullOrWhiteSpace($Caddyfile)) {
        # The rendered Caddyfile lives in the data root, beside the rendered php.ini and
        # for the same reason: it is generated per machine at install time and again at
        # every start, so the program directory holds nothing the runtime writes.
        # App\Config\AppDataRoot::caddyfilePath() is the authority.
        $Caddyfile = Join-Path $runtimeDir 'Caddyfile'
    }
    $Command = @($FrankenPhp, 'run', '--config', $Caddyfile)
} elseif ($usesBuiltInServer) {
    $Command = @('php', '-S', "127.0.0.1:$Port", '-t', (Join-Path $appRoot 'web'), (Join-Path $appRoot 'web\router.php'))
}

# Start-Process joins an -ArgumentList array with spaces and does not quote the elements, so
# an argument containing a space, such as a docroot under a spaced path, shatters into
# several. This quotes such arguments by the MSVCRT parsing rules, as
# App\Core\Process\CommandLine::quoteFor() does: backslashes are literal
# unless they precede a double quote, so a run of them before an embedded quote doubles and
# the quote itself is escaped, and a trailing run doubles too, or it would escape the
# closing quote.
function Format-CommandArgument([string] $argument) {
    if ($argument -notmatch '[\s"]') {
        return $argument
    }
    $escaped = $argument -replace '(\\*)"', '$1$1\"'
    $escaped = $escaped -replace '(\\+)$', '$1$1'
    return '"' + $escaped + '"'
}

# The supervisor owns the intent file's whole lifecycle. It is cleared before every launch
# and consumed after every stop. Nothing in the app deletes it, because a boot-time cleanup
# inside the app would race a live request under FrankenPHP worker mode, where a lazily
# started thread could delete an intent just written and turn a restart into a permanent
# shutdown.
#
# A half-written file is not possible, because the app writes to a temp file and renames. A file
# another program holds alone cannot be read yet, so it stays, $null is returned, and the next
# look reads it. Taking it for an empty intent would end the supervisor instead of restarting.
function Read-AndClearIntent {
    if (-not (Test-Path $intentFile)) {
        return $null
    }

    try {
        $intent = ((Read-SharedText $intentFile) -split "`n")[0].Trim()
    } catch {
        if (-not $script:heldIntentLogged) {
            Write-Log "could not read $intentFile, so the request waits ($($_.Exception.Message))"
            $script:heldIntentLogged = $true
        }
        return $null
    }

    $script:heldIntentLogged = $false
    Remove-Item -Path $intentFile -Force -ErrorAction SilentlyContinue
    return $intent
}

$script:heldIntentLogged = $false

# How recently an intent must have been written for a RELAUNCH to be called off by it.
$freshIntentSeconds = 120

# Was a shutdown asked for while no server was running?
#
# The inner loop notices the intent file only while the server is alive. Between launches,
# and above all during the five-second backoff after a server that died on its own, a
# shutdown request lands in a window where nobody is looking and the top-of-loop cleanup
# below deletes it unread. The moment a user is most likely to reach for the hard stop, an
# app that will not stay up, is then the moment the request is discarded and the supervisor
# starts the server again.
#
# Two guards cover different things.
#
# The caller skips this on the first launch, because something just started this supervisor
# and a start request outranks an intent file written before it existed. Without that, a
# hard stop issued while the app was already down makes the next start refuse for two
# minutes, which reads as the app being broken.
#
# The freshness bound covers what that cannot. The cleanup below is
# `-ErrorAction SilentlyContinue`, so a file that could not be deleted, because it is held
# open or because of a permissions oddity, would otherwise be re-read as a fresh request on
# every iteration and pin the app down.
#
# The file's own modification time is the clock rather than line 2. Three languages write
# this file, PHP, this script and the tray, and mtime is the same question with the same
# answer for all of them, with no shared parser to keep in step.
function Test-FreshShutdownIntent {
    if (-not (Test-Path $intentFile)) {
        return $false
    }

    try {
        $written = (Get-Item -LiteralPath $intentFile -ErrorAction Stop).LastWriteTimeUtc
    } catch {
        return $false
    }

    # Absolute, so a clock that has stepped backwards does not turn a file written a moment
    # ago into one from the future and therefore stale.
    if ([Math]::Abs(([DateTime]::UtcNow - $written).TotalSeconds) -gt $freshIntentSeconds) {
        return $false
    }

    try {
        return ((Read-SharedText $intentFile) -split "`n")[0].Trim() -eq 'shutdown'
    } catch {
        return $false
    }
}

# Clear a server left behind by a previous run of this supervisor.
#
# The supervisor stops its child on the way out and does not always get to run: a service stop
# ends it from outside, Windows kills at shutdown, and an operator kills things. The
# child is a separate process, so it survives, and it holds the HTTP port and Caddy's admin
# socket. Every subsequent start then dies on the port it cannot bind, and the service flaps: WinSW restarts it, it exits 1 again, and the service ends up
# Stopped while the orphan carries on serving. Measured twice, and the second time the app
# answered a health check while its own service reported Stopped.
#
# The match is on the full command line including this install's Caddyfile, so two installs
# on one box never reach for each other's processes.
function Stop-OrphanedServer {
    if (-not $FrankenPhp) {
        return
    }

    # The needle is spelled the way the launch spells it. The server was started with
    # Format-CommandArgument-quoted arguments, so on a spaced install path, such as the
    # installer's default C:\Program Files\Tabularr, the running command line contains
    # `--config "C:\Program Files\...\Caddyfile"` with the quotes. An unquoted needle
    # matches nothing there, which disables this sweep on the machines it was written for.
    # The same formatter produces the same string, and separators and case are normalized
    # on both sides.
    $needle = ('--config ' + (Format-CommandArgument $Caddyfile)).Replace('/', '\')
    $processes = Get-ProcessCommandLines @('frankenphp.exe')
    if ($null -eq $processes) {
        Write-Log 'could not enumerate processes; skipping orphan check'
        return
    }
    $orphans = @($processes | Where-Object { $_.CommandLine -and $_.CommandLine.Replace('/', '\').IndexOf($needle, [System.StringComparison]::OrdinalIgnoreCase) -ge 0 })

    foreach ($orphan in $orphans) {
        Write-Log "clearing orphaned server from a previous run (pid $($orphan.ProcessId))"
        Stop-ProcessTree $orphan
    }
    if ($orphans.Count -gt 0) {
        Start-Sleep -Milliseconds 1500
    }
}

# Is anything listening on this TCP port? It reads the listener table in process, because
# Get-NetTCPConnection goes through CIM, which costs a second or more on a cold start.
function Test-PortListening([int] $portNumber) {
    try {
        $listeners = [System.Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    } catch {
        return $false
    }
    foreach ($listener in $listeners) {
        if ($listener.Port -eq $portNumber) {
            return $true
        }
    }
    return $false
}

# Asks the server on its port for /api/health and reads the first bytes of the answer, which is
# the request that makes the server start its background runner again when the runner has
# stopped. It waits $runnerCheckWaitMilliseconds at most for the connection and for the answer,
# so a server that does not answer holds the watch loop no longer than that. The site listens on
# every address or on loopback alone, so 127.0.0.1 reaches it either way. Nothing is logged,
# because an answer that does not come is the server's to report.
function Request-ServerHealth([int] $portNumber) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $connecting = $client.BeginConnect('127.0.0.1', $portNumber, $null, $null)
        if (-not $connecting.AsyncWaitHandle.WaitOne($runnerCheckWaitMilliseconds)) {
            return
        }
        $client.EndConnect($connecting)
        $client.SendTimeout = $runnerCheckWaitMilliseconds
        $client.ReceiveTimeout = $runnerCheckWaitMilliseconds
        $stream = $client.GetStream()
        $request = [System.Text.Encoding]::ASCII.GetBytes("GET /api/health HTTP/1.0`r`nHost: 127.0.0.1:$portNumber`r`nAccept: application/json`r`n`r`n")
        $stream.Write($request, 0, $request.Length)
        $answer = New-Object byte[] 64
        $null = $stream.Read($answer, 0, $answer.Length)
    } catch {
        return
    } finally {
        $client.Close()
    }
}

# Keeps the previous launch's server output as `<name>.1` before the next launch truncates it.
#
# A launch that fails is followed by another five seconds later, and without this the second
# one's output replaces the first one's, which is the only record of why it failed. One
# generation is enough, because the supervisor's own log says how many launches there were.
# An empty file is moved too, so the two `.1` files always come from the same launch.
function Move-ServerLogsAside {
    foreach ($serverLog in @($script:ServerOutLog, $script:ServerErrLog)) {
        if (-not (Test-Path -LiteralPath $serverLog)) {
            continue
        }
        try {
            Move-Item -LiteralPath $serverLog -Destination ($serverLog + '.1') -Force -ErrorAction Stop
        } catch {
            Write-Log "could not keep the previous launch's $serverLog ($($_.Exception.Message))"
        }
    }
}

function Stop-Server([System.Diagnostics.Process] $process) {
    if ($process.HasExited) {
        return
    }

    Write-Log "stopping server (pid $($process.Id))"

    # Ask, if there is anything that can be asked.
    #
    # Windows has no SIGTERM, and `taskkill` without /F does not help. Measured on a Windows
    # host against the service's own child, it refuses:
    #
    #     ERROR: The process with PID 26712 could not be terminated.
    #     Reason: This process can only be terminated forcefully (with /F option).
    #
    # A process with no console and no window has nothing to post a close event to, so a
    # graceful stop on Windows comes from the server rather than from the process API.
    # `frankenphp stop --config` is that. It reads the admin socket out of the Caddyfile and
    # posts /stop to it, and the server drains its listeners and exits. The socket in the
    # runtime folder takes the data root's access, so this account reaches it and a standard
    # account does not.
    #
    # `php -S` has no such endpoint and needs none, because the dev server holds no write
    # transaction of its own and SQLite's WAL survives an abrupt stop. A Caddyfile whose
    # admin endpoint is off has none either.
    if ($script:AdminSocketConfigured) {
        $stopper = $null
        try {
            $stopper = Start-Process -FilePath $FrankenPhp -ArgumentList @('stop', '--config', (Format-CommandArgument $Caddyfile)) -NoNewWindow -PassThru
        } catch {
            Write-Log "could not run frankenphp stop ($($_.Exception.Message)); falling through to force"
        }
        if ($stopper -and -not $stopper.WaitForExit(8000)) {
            try { $stopper.Kill() } catch { }
            Write-Log 'frankenphp stop did not answer; falling through to force'
        }
        if ($process.WaitForExit($GracefulStopMilliseconds)) {
            Write-Log 'server stopped gracefully'
            return
        }
        Write-Log "graceful stop did not finish in $([int]($GracefulStopMilliseconds / 1000))s; forcing"
    }

    # Insist.
    #
    # There is no `2>&1` on the native call, and a catch around it. Windows PowerShell 5.1
    # wraps a native command's redirected stderr in ErrorRecords, and with
    # $ErrorActionPreference='Stop', set at the top of this file, that is a terminating
    # error. Measured: `taskkill /PID <pid> /T 2>&1` printed its refusal, the supervisor died
    # mid-restart, WinSW restarted it, and the still-running old server held :8399 and
    # Caddy's admin endpoint, so every relaunch exited 1 and the service ended up Stopped while
    # the original process kept serving. Unredirected stderr goes to the host, WinSW's .err
    # log, and raises nothing.
    try { & taskkill.exe /PID $process.Id /T /F | Out-Null } catch { }

    # Process.Kill($true), which kills the tree, is .NET Core 3.0 and later only, and
    # PowerShell 5.1 runs on .NET Framework, so taskkill /T owns the tree and Kill() is the
    # single-process fallback.
    if (-not $process.HasExited) {
        try { $process.Kill() } catch { }
    }
    $process.WaitForExit(15000) | Out-Null
}

# Killing the server is not always enough to free its port. The app spawns detached worker
# processes, bin/background-runner.php and the task workers, from inside the dev server, and
# on Windows a child of `php -S` inherits the listening socket handle. Measured on a Windows
# host: after the kill, netstat still showed the dead pid as the port's Listen owner, a
# relaunched server started and never received a connection, because the zombie socket soaks
# them up, and killing the surviving detached child released the port at once. Browsers'
# CloseWait entries are a symptom of the same zombie listener.
#
# The source is fixed: under the cli-server SAPI, App\Core\Process\DetachedProcess routes
# through NonInheritingSpawn, whose children inherit no handles. docs/PROCESS_LIFECYCLE.md
# has the mechanism and the measurements.
#
# This check stays regardless. The fix lives in the app, so a worker left over from an older
# build, or from a hand-rolled `php -S` on an older checkout, still holds a port, and that is
# the moment a clear diagnosis is worth having. It waits for the Listen socket to disappear
# before relaunching and, when it will not, says what is holding it rather than booting a
# server that cannot work. Production is unaffected, because deploy/run-app.sh signals
# FrankenPHP rather than killing it.
function Wait-PortReleased([int] $portNumber) {
    for ($i = 0; $i -lt 10; $i++) {
        $listener = Get-NetTCPConnection -LocalPort $portNumber -State Listen -ErrorAction SilentlyContinue
        if (-not $listener) {
            return $true
        }
        Start-Sleep -Milliseconds 500
    }

    Write-Log "port $portNumber is still held by a zombie listen socket after the kill."
    Write-Log "A detached php worker (background runner / task worker) started by the old server"
    Write-Log "inherited its listening socket. Stop those php.exe processes or relaunch"
    Write-Log "with a different -Port; a server started now would accept nothing."
    return $false
}

# Whether this account may bind the server's addresses on the port, as the server binds them.
#
# Go sets neither SO_REUSEADDR nor SO_EXCLUSIVEADDRUSE, and neither does a .NET socket, so Windows
# refuses this bind exactly where it refuses the server's. PHP sets SO_REUSEADDR, which is why
# bin\check-port.php cannot answer this. Nothing listens here, so no client connects and the
# firewall asks nothing.
function Test-ServerCouldBind([int] $portNumber) {
    $addresses = @([System.Net.IPAddress]::IPv6Any)
    if ($script:bindsLoopbackAlone) {
        $addresses = @([System.Net.IPAddress]::Loopback, [System.Net.IPAddress]::IPv6Loopback)
    }
    if (-not [System.Net.Sockets.Socket]::OSSupportsIPv6) {
        $addresses = @($(if ($script:bindsLoopbackAlone) { [System.Net.IPAddress]::Loopback } else { [System.Net.IPAddress]::Any }))
    }
    foreach ($address in $addresses) {
        $socket = New-Object System.Net.Sockets.Socket($address.AddressFamily, [System.Net.Sockets.SocketType]::Stream, [System.Net.Sockets.ProtocolType]::Tcp)
        try {
            if ($address.Equals([System.Net.IPAddress]::IPv6Any)) {
                $socket.DualMode = $true
            }
            $socket.Bind((New-Object System.Net.IPEndPoint($address, $portNumber)))
        } catch {
            return $false
        } finally {
            $socket.Dispose()
        }
    }

    return $true
}

# Asks bin\check-port.php about the port this app needs, and returns its exit status and report.
#
# The status is 0 clear, 2 unreadable and 3 held, as the script documents, and 2 when the script
# is missing or would not run. A port check is never the reason the app does not start.
#
# There is no bind probe here or in the script it calls. On Windows PHP binds a port that is
# demonstrably held, through SO_REUSEADDR, so asking whether it can bind answers yes when
# the real server will answer no. App\Core\Diagnostics\PortListenerTable has the measurements.
function Invoke-PortCheck([string[]] $options) {
    $checker = Join-Path $appRoot 'bin\check-port.php'
    if (-not (Test-Path $checker)) {
        Write-Log 'bin\check-port.php is missing'
        return [pscustomobject]@{ Status = 2; Report = '' }
    }

    # No --web-port in FrankenPHP mode. The port there belongs to the rendered Caddyfile,
    # which came from config.json's server.port, which is what the checker reads by default.
    # Passing this script's -Port, a dev-server default of 8899, would check a port nothing
    # is about to bind.
    $checkArgs = @($checker)
    if ($usesBuiltInServer) {
        $checkArgs += "--web-port=$Port"
    }
    $checkArgs += $options

    # Run by the php that will host the app. A packaged install has no other one, because
    # frankenphp php-cli is it, and it takes the script path positionally rather than
    # through -f.
    #
    # It is wrapped, because this file sets $ErrorActionPreference = 'Stop' and a missing
    # `php` on PATH raises a terminating CommandNotFoundException. Unguarded, a diagnostic
    # added to make start-up failures legible would become a start-up failure itself, and a
    # less legible one, because the supervisor would die before it logged "starting:".
    try {
        if ($FrankenPhp) {
            $checkOutput = @(& $FrankenPhp php-cli @checkArgs)
        } else {
            $checkOutput = @(& php @checkArgs)
        }
        $status = $LASTEXITCODE
    } catch {
        Write-Log "could not run the port check ($($_.Exception.Message))"
        return [pscustomobject]@{ Status = 2; Report = '' }
    }
    return [pscustomobject]@{ Status = $status; Report = ($checkOutput -join [Environment]::NewLine).Trim() }
}

# Publishes why no server runs, for the tray, the window and Start. The wait repeats it, so a
# report that cannot be written is logged once per wait.
function Publish-HeldPort([string] $report) {
    $published = Write-StartupIssue $DataDir ($report + [Environment]::NewLine + [Environment]::NewLine + $StartupIssueWaitingLine)
    if (-not $published -and -not $script:heldPortUnpublished) {
        $script:heldPortUnpublished = $true
        Write-Log 'could not publish the startup issue to the tray'
    }
}

# How long the port check waits for a port that is being released before it calls it held.
# Before a launch, the sweeps have just ended things that were holding it. After a launch that
# failed, a longer wait would count a holder that lets go within it as a crash.
$portSettleSeconds = 5
$portSettleAfterFailureSeconds = 1
# How often a waiting supervisor reads the listener table and looks for a shutdown, which costs a
# few milliseconds. It sets how soon the server starts once a listener lets go.
$heldPortPollMilliseconds = 500
# How often the report is written again. A window reads only a report newer than its own start.
$heldPortPublishSeconds = 5
# How often the whole check runs again while something listens on the port. It names a new holder
# and reads a server.port changed meanwhile.
$heldPortCheckSeconds = 30
# How often it runs while the port is held by a socket that is bound and not listening, which
# only the whole check sees.
$boundPortCheckSeconds = 5
# How long such a socket is waited out before the server is started beside it all the same. The
# trial bind tells when it refuses the server, and a start is the last word. A server it refuses
# is back here within seconds.
$boundPortLaunchSeconds = 300
# How often a port that stays held is named in the log again.
$heldPortReminderSeconds = 3600
# How often a waiting supervisor reads server.port in config.json again. A person who reads that
# the port is held sets another one, and the server starts on it within this time.
$portSettingReadSeconds = 1

# server.port as config.json holds it now, or 0 when the server's port does not come from
# config.json or the file cannot be read. A missing key is the default port, as for the render.
#
# The file is opened with deletion shared, so the app's rename of a saved config.json and this
# read never refuse each other, as in deploy\windows\app-port.ps1.
function Read-ServerPortSetting {
    if (-not $script:portFollowsConfig) {
        return 0
    }
    try {
        $stream = [System.IO.File]::Open((Join-Path $DataDir 'config.json'), [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
        try { $json = (New-Object System.IO.StreamReader $stream).ReadToEnd() } finally { $stream.Dispose() }
        $configured = (ConvertFrom-Json $json).global_config.'server.port'
        if ($null -eq $configured) {
            return 7676
        }
        if ($configured -as [int]) {
            return [int] $configured
        }
        return 0
    } catch {
        return 0
    }
}

# Waits out a port another program holds, for the reason $why gives, and returns $true once the
# port is free, a shutdown was asked for, or only a start can tell. It returns $false at once when
# the port is not held, or when it cannot be read, and the caller then goes on as if nothing held
# it. A socket that is bound, does not listen, and does not refuse the server holds nothing.
#
# A held port does not count toward the failed starts, as in deploy/run-app.sh. Another account
# can hold the port for as long as it likes, and giving up left the Server stopped once that
# account let go. So no server is launched while the port is held, the startup issue says why,
# and the server starts by itself once the port frees.
#
# Nothing is launched to fail either, because the launch does not always fail. Windows lets the
# server bind every address beside another account's 127.0.0.1 or [::1] on the port, and requests
# to 127.0.0.1 then reach that account.
#
# The installer finishes beside a held port and exits 3, as deploy\windows\installer\post-install.ps1
# says.
#
# The message about a held port tells a person to set server.port to a free one. When it changes
# during the wait, the wait ends at once and the loop renders the new port and starts on it. A
# server.port that already differed when the wait began is one the last start could not use, so it
# does not end the wait, which would only repeat that start.
function Wait-HeldPort([string] $why, [int] $settleSeconds) {
    $check = Invoke-PortCheck @("--wait-seconds=$settleSeconds")
    if ($check.Report -ne '') {
        Write-Host $check.Report
    }
    if ($check.Status -ne 3) {
        if ($check.Status -ne 0) {
            # Exit 2 is a listener table that could not be read, which is not a free port.
            Write-Log "port check could not complete (exit $($check.Status)), so nothing waits for the port"
        }
        return $false
    }
    if (-not (Test-PortListening $webPortForIssue) -and (Test-ServerCouldBind $webPortForIssue)) {
        Write-Log "a socket is bound to port $webPortForIssue and does not refuse the server, so nothing waits for the port"
        return $false
    }

    $script:heldPortUnpublished = $false
    $settingAtStart = Read-ServerPortSetting
    $settingRead = [System.Diagnostics.Stopwatch]::StartNew()
    $held = [System.Diagnostics.Stopwatch]::StartNew()
    $reminded = [System.Diagnostics.Stopwatch]::StartNew()
    Write-Log "$why; no server is started while the port is held, and the server starts once it is free"
    while ($true) {
        $report = $check.Report
        $boundOnly = -not (Test-PortListening $webPortForIssue)
        $checkAfterSeconds = if ($boundOnly) { $boundPortCheckSeconds } else { $heldPortCheckSeconds }
        Publish-HeldPort $report
        $checked = [System.Diagnostics.Stopwatch]::StartNew()
        $published = [System.Diagnostics.Stopwatch]::StartNew()
        while ($checked.Elapsed.TotalSeconds -lt $checkAfterSeconds) {
            if (Test-FreshShutdownIntent) {
                return $true
            }
            if ($settingRead.Elapsed.TotalSeconds -ge $portSettingReadSeconds) {
                $settingRead.Restart()
                $setting = Read-ServerPortSetting
                if ($setting -gt 0 -and $setting -ne $settingAtStart -and $setting -ne $webPortForIssue) {
                    Write-Log "server.port is now $setting, so the wait for port $webPortForIssue ends and the server starts on port $setting once it is free"
                    Clear-StartupIssue $DataDir
                    return $true
                }
            }
            if (-not (Test-PortListening $webPortForIssue)) {
                if (-not $boundOnly) {
                    break
                }
                if (Test-ServerCouldBind $webPortForIssue) {
                    Write-Log "the server may bind the port after $([int] $held.Elapsed.TotalSeconds)s; starting the server"
                    Clear-StartupIssue $DataDir
                    return $true
                }
            }
            if ($published.Elapsed.TotalSeconds -ge $heldPortPublishSeconds) {
                Publish-HeldPort $report
                $published.Restart()
            }
            Start-Sleep -Milliseconds $heldPortPollMilliseconds
        }

        if ($boundOnly -and $held.Elapsed.TotalSeconds -ge $boundPortLaunchSeconds) {
            Write-Log "nothing listened on the port for $([int] $held.Elapsed.TotalSeconds)s, only a socket bound to it; starting the server to see whether it binds"
            return $true
        }

        $check = Invoke-PortCheck @('--no-log')
        $seconds = [int] $held.Elapsed.TotalSeconds
        if ($check.Status -eq 0) {
            Write-Log "the port is free after ${seconds}s; starting the server"
            Clear-StartupIssue $DataDir
            return $true
        }
        if ($check.Status -ne 3) {
            Write-Log "the port could not be checked after ${seconds}s (exit $($check.Status)), so the wait for it ends"
            Clear-StartupIssue $DataDir
            return $false
        }
        if ($reminded.Elapsed.TotalSeconds -ge $heldPortReminderSeconds) {
            $reminded.Restart()
            Write-Log "the port is still held after ${seconds}s; the server starts once it is free"
        }
    }
}

# The listeners on this TCP port, each with its OwningProcess and LocalAddress, or $null when
# Windows would not list them.
#
# Get-NetTCPConnection answers through WMI, and with WMI stopped it raises an error rather than
# listing anything. `netstat -ano` reads the same table without WMI, so it is asked then, and
# also when the first read listed nothing while the port listens. Its listeners are the rows whose
# remote end is 0.0.0.0:0 or [::]:0, which keeps the read free of the state's translated name.
function Get-PortListeners([int] $portNumber) {
    # No match is an ObjectNotFound error, which is an answer. Any other error is no answer.
    $cimErrors = @()
    $rows = @()
    $failed = Test-WmiSilent
    try {
        $rows = @(if (-not $failed) { Get-NetTCPConnection -LocalPort $portNumber -State Listen -ErrorAction SilentlyContinue -ErrorVariable cimErrors })
        $failed = $failed -or @($cimErrors | Where-Object { "$($_.CategoryInfo.Category)" -ne 'ObjectNotFound' }).Count -gt 0
    } catch {
        $failed = $true
    }
    if (-not $failed -and ($rows.Count -gt 0 -or -not (Test-PortListening $portNumber))) {
        return , @($rows | ForEach-Object { [pscustomobject]@{ OwningProcess = [int] $_.OwningProcess; LocalAddress = "$($_.LocalAddress)" } })
    }

    try {
        $lines = @(& netstat.exe -ano)
    } catch {
        return $null
    }
    if ($LASTEXITCODE -ne 0) {
        return $null
    }
    $listeners = @()
    foreach ($line in $lines) {
        $fields = @("$line".Trim() -split '\s+')
        if ($fields.Count -lt 5 -or $fields[0] -ne 'TCP' -or ($fields[2] -ne '0.0.0.0:0' -and $fields[2] -ne '[::]:0')) {
            continue
        }
        $separator = $fields[1].LastIndexOf(':')
        if ($separator -lt 1 -or $fields[1].Substring($separator + 1) -ne "$portNumber" -or $fields[-1] -notmatch '^\d+$') {
            continue
        }
        $listeners += [pscustomobject]@{ OwningProcess = [int] $fields[-1]; LocalAddress = $fields[1].Substring(0, $separator).Trim('[', ']') }
    }
    if ($listeners.Count -eq 0 -and (Test-PortListening $portNumber)) {
        return $null
    }
    return , $listeners
}

# The other programs listening on this port beside the server, as "name (pid N) on address" each,
# or $null when Get-PortListeners could not list the listeners.
#
# The server does not share its port. While it is down, another account may listen on 127.0.0.1
# or [::1] on the port, and Windows then lets the server bind every address beside it. A request
# to 127.0.0.1 goes to the more specific listener, so the browser, the window and the server's
# own signed hub requests would reach that account. A listener whose process is not the server
# is such a program. An empty list is the server alone.
function Get-PortSharers([int] $portNumber, [int] $serverPid) {
    $listeners = Get-PortListeners $portNumber
    if ($null -eq $listeners) {
        return $null
    }
    $sharers = @()
    foreach ($listener in $listeners) {
        if ($listener.OwningProcess -eq $serverPid) {
            continue
        }
        $name = 'unknown'
        try { $name = (Get-Process -Id $listener.OwningProcess -ErrorAction Stop).ProcessName } catch { }
        $sharers += "$name (pid $($listener.OwningProcess)) on $($listener.LocalAddress)"
    }
    return , $sharers
}

# Tells every reader that the server serves. The served marker goes first, because readers
# ignore a report older than it, and a report another account holds open cannot be removed.
function Publish-Served {
    if (-not (Write-StartupServed $DataDir)) {
        Write-Log 'could not mark the startup issue as served'
    }
    Clear-StartupIssue $DataDir
}

# A path in the one spelling two paths are compared in: absolute, backslashes, no trailing
# separator, lower case. The renderer writes forward slashes and Windows ignores case.
function ConvertTo-ComparablePath([string] $path) {
    $full = $path
    try { $full = [System.IO.Path]::GetFullPath($path) } catch { }
    return $full.Replace('/', '\').TrimEnd('\').ToLowerInvariant()
}

# The first folder a Caddyfile serves that is not this install's web folder, or '' when every
# root directive in it names this install. A file with no root directive serves nothing of
# this install, so it is named in words. A root that is a placeholder, as the file hand-off's
# root {resp.header.X-Tabularr-File-Root}, names the folder of a file the app checked for each
# response rather than a folder the file serves, so it is passed over.
function Get-ForeignCaddyfileRoot([string] $caddyfilePath) {
    $own = ConvertTo-ComparablePath (Join-Path $appRoot 'web')
    $found = $false
    foreach ($line in [System.IO.File]::ReadAllLines($caddyfilePath)) {
        if ($line -notmatch '^\s*root\s+(?:\*\s+)?(?:"([^"]*)"|([^\s"]+))') {
            continue
        }
        $root = if ($null -ne $Matches[1]) { $Matches[1] } else { $Matches[2] }
        if ($root -match '^\{.*\}$') {
            continue
        }
        $found = $true
        if ((ConvertTo-ComparablePath $root) -ne $own) {
            return $root
        }
    }
    if (-not $found) {
        return "no folder, because $caddyfilePath has no root directive"
    }
    return ''
}

function Prepare-Caddyfile {
    if (-not $FrankenPhp) { return }
    $script:keepStartupIssueWhileServing = $false
    try {
        $defaultCaddyfile = Join-Path $runtimeDir 'Caddyfile'
        $managesCaddyfile = (-not $caddyfileExplicit) -or
            ([System.IO.Path]::GetFullPath($Caddyfile) -eq [System.IO.Path]::GetFullPath($defaultCaddyfile))
        $script:portFollowsConfig = $managesCaddyfile
        if ($managesCaddyfile) {
            try {
                $render = Join-Path $appRoot 'bin\render-caddyfile.php'
                $previousErrorActionPreference = $ErrorActionPreference
                $ErrorActionPreference = 'Continue'
                $renderOutput = @(& $FrankenPhp php-cli $render --write 2>&1)
                $ErrorActionPreference = $previousErrorActionPreference
                $renderExit = $LASTEXITCODE
                $renderText = (($renderOutput | ForEach-Object { "$_" }) -join [Environment]::NewLine).Trim()
                if ($renderExit -ne 0) {
                    if ($renderText -eq '') {
                        $renderText = "Rendering the Caddyfile failed with exit $renderExit."
                    }
                    throw $renderText
                }
                $renderOutput | ForEach-Object { Write-Log "$_" }
            } catch {
                $renderError = $_.Exception.Message
                $issue = "Tabularr could not update its web server's settings: $renderError"
                Write-StartupIssue $DataDir $issue | Out-Null
                $script:keepStartupIssueWhileServing = $true
                $ownWeb = Join-Path $appRoot 'web'
                if (-not (Test-Path -LiteralPath $Caddyfile)) {
                    Exit-RefusedStart "Tabularr could not make its web server's settings, so it was not started: $renderError Fix that, then start Tabularr again."
                }
                # The previous Caddyfile is a fallback only while it serves this install. A
                # data root copied from another install carries that install's Caddyfile, and
                # starting on it serves the other install's code against this data root.
                $foreignRoot = Get-ForeignCaddyfileRoot $Caddyfile
                if ($foreignRoot -ne '') {
                    $refusal = "Tabularr could not make its web server's settings, and the previous ones at $Caddyfile serve $foreignRoot rather than this install's $ownWeb, so it was not started: $renderError Fix that, then start Tabularr again."
                    Exit-RefusedStart $refusal
                }
                Write-Log "$issue Using the existing Caddyfile at $Caddyfile, which serves this install's $ownWeb."
            }
        }
        $caddyText = Get-Content -LiteralPath $Caddyfile -Raw -Encoding UTF8 -ErrorAction Stop
        if ($caddyText -match '(?m)^:(\d+)\s*\{') {
            $script:webPortForIssue = [int]$Matches[1]
        }
        $script:bindsLoopbackAlone = $caddyText -match '(?m)^\s*bind\s+127\.0\.0\.1\s'
        # A Caddyfile with `admin off`, rendered for a data root too deep for a socket path,
        # has nothing to ask, and Stop-Server goes straight to the forced stop.
        $script:AdminSocketConfigured = $caddyText -match '(?m)^\s*admin\s+"unix/'
    } catch {
        if ((Read-StartupIssue $DataDir) -eq '') {
            Write-StartupIssue $DataDir "Tabularr could not prepare its server: $($_.Exception.Message)" | Out-Null
        }
        throw
    }
}

# How long a supervisor waits for an earlier one to leave by itself before it ends it.
$earlierSupervisorWaitSeconds = 10
$script:supervisorLock = $null

# The supervisor the lock file names, as a process, or $null when it names none that still runs.
# Its start time is part of the record, so a recycled process id is not taken for it.
function Get-LockedSupervisor([string] $lockFile) {
    try {
        $stream = [System.IO.File]::Open($lockFile, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
        try { $fields = (New-Object System.IO.StreamReader $stream).ReadToEnd().Trim() -split ' ' } finally { $stream.Dispose() }
        $holder = Get-Process -Id ([int] $fields[0]) -ErrorAction Stop
        if ($holder.Id -ne $PID -and $holder.StartTime.ToUniversalTime().Ticks -eq [long] $fields[1]) {
            return $holder
        }
    } catch { }
    return $null
}

# Holds runtime\supervisor.lock for as long as this supervisor runs, so an installed app has one.
#
# WinSW can end and leave its supervisor running, and Task Scheduler ends a task and leaves one
# too. The service manager or a person then starts another, and each clears the other's server and
# task workers as an orphan's. An earlier supervisor is given time to leave and is then ended, and
# the sweeps below take its server. Several can wait for one, and the next to take the lock is an
# earlier supervisor to the rest, so each holder gets that time. The lock names nobody while it
# passes on, so only one that names nobody for the whole time ends the wait. Only the app's own
# account, SYSTEM, and administrators may open the file. A development run takes no lock, because
# several share one data root.
function Enter-OnlySupervisor {
    if ($InstallShape -eq '') {
        return
    }
    $lockFile = Join-Path $runtimeDir 'supervisor.lock'
    $waited = [System.Diagnostics.Stopwatch]::StartNew()
    $unnamed = [System.Diagnostics.Stopwatch]::StartNew()
    $awaitedId = 0
    $ended = $false
    while ($true) {
        try {
            $script:supervisorLock = [System.IO.File]::Open($lockFile, [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::Read)
            $record = [System.Text.Encoding]::ASCII.GetBytes("$PID $([System.Diagnostics.Process]::GetCurrentProcess().StartTime.ToUniversalTime().Ticks)")
            $script:supervisorLock.SetLength(0)
            $script:supervisorLock.Write($record, 0, $record.Length)
            $script:supervisorLock.Flush()
            return
        } catch [System.IO.IOException] {
            $holder = Get-LockedSupervisor $lockFile
        } catch {
            Write-Log "could not hold $lockFile ($($_.Exception.Message))"
            return
        }
        if ($null -ne $holder) {
            $unnamed.Restart()
            if ($holder.Id -ne $awaitedId) {
                $awaitedId = $holder.Id
                $ended = $false
                $waited.Restart()
            }
        }
        $held = if ($null -eq $holder) { $unnamed } else { $waited }
        if ($held.Elapsed.TotalSeconds -ge $earlierSupervisorWaitSeconds) {
            if ($ended -or $null -eq $holder) {
                Write-Log "could not hold $lockFile, so nothing shows whether another supervisor runs"
                return
            }
            Write-Log "ending an earlier supervisor of this install (pid $($holder.Id))"
            try { $holder.Kill() } catch { Write-Log "could not end it ($($_.Exception.Message))" }
            $ended = $true
            $waited.Restart()
        }
        Start-Sleep -Milliseconds 200
    }
}

Enter-OnlySupervisor
Remove-Item -LiteralPath $refusedStartFile -Force -ErrorAction SilentlyContinue

# Before the first launch only, because a server orphaned by a previous supervisor holds the
# ports this one is about to want. Inside the loop it would be wrong, because by then the
# only matching process is the child this supervisor just stopped or is about to start.
Stop-OrphanedServer

# And the previous run's detached children. The in-loop sweep runs only on an intent-driven
# stop, and a hard stop of the whole tree, from a WinSW timeout, a crash restart, an
# operator's kill or a power cut, leaves the old background runner alive holding its lease.
# The freshly started app's own runner then stands down and the deployment keeps executing
# the code the old runner was started with. Before the first launch every match is from a
# previous run, so this is safe here.
Stop-DetachedChildren

# Last, after both sweeps, because anything still holding the port belongs to someone else,
# which is the only case worth reporting. Run before the sweeps it would describe this
# install's own leftovers, which the sweeps are about to remove.
Clear-StartupIssue $DataDir
Write-StageTime 'clearing what a previous run left'

# A server that died on its own gets restarted, a few times.
#
# A supervisor that exits the moment its child does makes every transient start-up failure
# permanent in logon mode. Measured: the installer started the app, PHP hit the Windows
# OPcache and ASLR fatal that deploy\php.windows.ini documents, frankenphp exited 1, and
# nothing tried again, while the install had already printed that the app should be
# answering. The next start was the user's next logon, hours later, and twelve consecutive
# starts afterwards were clean.
#
# The manifest's <RestartOnFailure> does not cover this. Measured with a probe task of the
# same shape whose action was `cmd /c exit 1`: over eight minutes, with Interval PT1M and
# Count 3, Task Scheduler restarted it zero times. That setting is about a task Windows
# could not start rather than about an action that ran and returned non-zero, so logon mode
# has no restart policy of its own and only service mode does, through WinSW's <onfailure>.
#
# The budget is bounded and counts consecutive failures to start only. A server that served
# its port and then died has shown it can start, so its retry budget resets, and otherwise a box that
# has been up for months would spend its last three crashes' worth of credit and stay down.
# The time it ran is no such evidence, because a start on a busy PC can take minutes to fail.
# A server that dies before it serves every time is broken in a way retrying cannot fix, such
# as a docroot that is gone, and going quiet after five of those leaves the failure legible
# rather than rewriting the same line into the log. A held port is not one of them, because it
# frees with nothing done to this install, so Wait-HeldPort waits it out.
$maxConsecutiveFailedStarts = 5
$failedStartBackoffSeconds = 5
$startedSecondsThreshold = 60
$consecutiveFailedStarts = 0

$firstLaunch = $true

while ($true) {
    # Was the app told to stop while nothing was running to hear it? Test-FreshShutdownIntent
    # documents the gap, where losing the request lets a crash-looping server outlive the
    # user's decision to end it. It is skipped on the first launch, because something just
    # started this supervisor.
    if (-not $firstLaunch -and (Test-FreshShutdownIntent)) {
        Write-Log 'a shutdown was requested while no server was running; not starting another'
        Remove-Item -Path $intentFile -Force -ErrorAction SilentlyContinue
        Clear-StartupIssue $DataDir
        Stop-DetachedChildren
        Exit-StayingDown 0
    }
    $firstLaunch = $false

    # Clear anything left from a previous run before starting. A power cut between the app
    # writing an intent and this loop reading it would otherwise be acted on at the wrong
    # moment, and a stale "shutdown" is the worst version of that.
    Remove-Item -Path $intentFile -Force -ErrorAction SilentlyContinue

    # A fresh id for this launch, inside the loop rather than once above it, because it has
    # to differ after a restart and a restart re-enters here without re-running the script.
    # The page that clicked Restart compares the id it was served with against the one
    # /api/health reports and reloads when they differ, which is how it notices a restart too
    # quick for its once-a-second poll to catch the app down. See
    # App\Core\Lifecycle\LaunchId.
    $env:APP_LAUNCH_ID = [guid]::NewGuid().ToString('N')

    # A launch after the first one is timed from here. The server before it ran, or a port was
    # waited for, and neither is a step of this one.
    $script:stageClock.Restart()

    # Re-rendered on every launch rather than once at startup, because an in-app restart
    # exists to pick up new code and that includes a changed deploy\php.windows.ini, such as
    # a newly required extension after an in-place upgrade. Rendering is one file write.
    if ($FrankenPhp) {
        Initialize-PhpIni $FrankenPhp
        Write-StageTime 'rendering php.ini'
        Assert-DataRootIsUsable $FrankenPhp
        Write-StageTime 'checking the data root'
        Prepare-Caddyfile
        Write-StageTime 'rendering the Caddyfile'
    }

    # The listener table shows a listener on the port in a few milliseconds, and only then is the
    # whole check worth its cost before a launch. It spawns the bundled PHP and reads `netstat -q`
    # for a socket that is bound and not listening, which lists every socket on the machine,
    # TIME_WAIT included. With 34,000 of them it took 1.5 to 3.4 s a port and put 9 s in front of a
    # start that found its ports free. A bound-only socket fails the server's bind at once, and the
    # check after that failure names its holder.
    #
    # After a wait the loop starts over, because hours may have passed. A shutdown may have been
    # asked for, and config.json may name another port, which the Caddyfile is rendered from.
    if ((Test-PortListening $webPortForIssue) -and (Wait-HeldPort 'another program uses the port Tabularr needs' $portSettleSeconds)) {
        $consecutiveFailedStarts = 0
        continue
    }
    Write-StageTime 'checking the ports'

    Write-Log "starting: $($Command -join ' ')"
    $exe = $Command[0]
    $exeArgs = if ($Command.Count -gt 1) { $Command[1..($Command.Count - 1)] } else { @() }

    # The redirect is per launch and truncates, while the supervisor's own log appends. The
    # server's files answer why the run being looked at failed, and Start-Process cannot
    # append to them, while the supervisor's line-per-event history is what makes a restart
    # loop visible. There are two files rather than one, because Start-Process refuses to
    # send both streams to the same path. The previous launch's pair is kept as `.1`, see
    # Move-ServerLogsAside.
    $launchArguments = @{ FilePath = $exe; PassThru = $true; NoNewWindow = $true }
    if ($exeArgs.Count -gt 0) {
        $launchArguments['ArgumentList'] = ($exeArgs | ForEach-Object { Format-CommandArgument $_ }) -join ' '
    }
    if ($script:ServerOutLog -ne '') {
        Move-ServerLogsAside
        $launchArguments['RedirectStandardOutput'] = $script:ServerOutLog
        $launchArguments['RedirectStandardError'] = $script:ServerErrLog
    }
    $server = Start-Process @launchArguments
    # Read now, while the server runs, or a launch that fails within a second reports no exit
    # status. See the same line in Assert-DataRootIsUsable.
    $null = $server.Handle
    # For the fast-failure test below. Taken here rather than from $server.StartTime, which
    # throws once the process has exited, and it has, every time this value is read.
    $launchedAt = Get-Date
    $script:stageClock.Restart()
    $intent = ''
    $listening = $false
    # When the port was first seen listening, which is when the server began to serve.
    $servingSince = $null
    # When the server was last asked for /api/health, which keeps its background runner alive.
    $healthAskedAt = $null
    $trustedRootsCheckedAt = $null
    $watchesBind = $true
    $stoppedForSharing = $false
    $stoppedUnchecked = $false

    while ($true) {
        # The bind is the last start-up step the supervisor can see, so it is logged once, and
        # polled at a finer step to time it to a tenth of a second. A start that takes longer than
        # the watch is still looked for, at the ordinary step, because its listeners are checked then.
        if (-not $listening -and -not $server.HasExited) {
            $listening = Test-PortListening $webPortForIssue
            if ($listening) {
                $servingSince = [System.Diagnostics.Stopwatch]::StartNew()
                $healthAskedAt = [System.Diagnostics.Stopwatch]::StartNew()
                $trustedRootsCheckedAt = [System.Diagnostics.Stopwatch]::StartNew()
                Write-StageTime "binding port $webPortForIssue"
                # A server that came up beside another program's listener is stopped, and the
                # exit below waits for that program to let go. Get-PortSharers says why.
                # A server whose listeners no reader could list is stopped too, because nothing
                # could tell it from one beside another program. That exit counts as a failed
                # start.
                if ($FrankenPhp -or $usesBuiltInServer) {
                    $sharers = Get-PortSharers $webPortForIssue $server.Id
                    if ($null -eq $sharers) {
                        $stoppedUnchecked = $true
                        Write-Log "Windows did not list the programs listening on port $webPortForIssue, through WMI or through netstat, so nothing shows whether another program shares it; stopping the server, which does not share its port"
                        if (-not (Write-StartupIssue $DataDir "Tabularr could not check whether another program is using port $webPortForIssue on this computer, because Windows did not list the programs listening on it. Tabularr does not share its port, so it stopped. Start the Windows Management Instrumentation service, then start Tabularr again.")) {
                            Write-Log 'could not publish the startup issue to the tray'
                        }
                        Stop-Server $server
                    } elseif ($sharers.Count -gt 0) {
                        $stoppedForSharing = $true
                        $shared = $sharers -join ', '
                        Write-Log "another program listens on port $webPortForIssue beside the server: $shared; stopping the server, which does not share its port"
                        if (-not (Write-StartupIssue $DataDir "Another program is using port $webPortForIssue on this computer: $shared. Tabularr does not share its port. Close that program.$([Environment]::NewLine)$([Environment]::NewLine)$StartupIssueWaitingLine")) {
                            Write-Log 'could not publish the startup issue to the tray'
                        }
                        Stop-Server $server
                    } elseif (-not $script:keepStartupIssueWhileServing) {
                        Publish-Served
                    }
                }
            } elseif ($watchesBind -and $script:stageClock.ElapsedMilliseconds -ge $bindWatchMilliseconds) {
                $watchesBind = $false
                Write-Log "port $webPortForIssue was not bound $([int]($bindWatchMilliseconds / 1000))s after the launch; still waiting for it"
            }
        }

        if ($server.HasExited) {
            $intent = Read-AndClearIntent
            if ([string]::IsNullOrWhiteSpace($intent)) {
                # ExitCode is read off the handle taken at the launch. It falls back to
                # 1 if it still comes back empty, because the server exited without being
                # asked to, whether or not the number survived, and "status " reads as a bug
                # in the report rather than in the server.
                $code = 1
                try {
                    if ($null -ne $server.ExitCode) { $code = $server.ExitCode }
                } catch {
                    $code = 1
                }

                $upSeconds = [int]([Math]::Round(((Get-Date) - $launchedAt).TotalSeconds))
                $how = if ($stoppedForSharing) { 'was stopped because another program listens on its port' } elseif ($stoppedUnchecked) { 'was stopped because the programs listening on its port could not be listed' } else { "exited on its own (status $code)" }
                if ($null -ne $servingSince -and $servingSince.Elapsed.TotalSeconds -ge $startedSecondsThreshold) {
                    # It served for a while, so whatever killed it is not a start-up fault
                    # and the earlier failures are not evidence about this one. It counts as
                    # 1 rather than 0, because this death is still a death. A server that
                    # serves a minute and then dies is therefore restarted indefinitely.
                    $consecutiveFailedStarts = 1
                } else {
                    # Swept before the check, so that a holder it finds is not a worker this
                    # server left behind.
                    Stop-DetachedChildren
                    if (Wait-HeldPort "server $how after ${upSeconds}s, and another program uses its port" $portSettleAfterFailureSeconds) {
                        $consecutiveFailedStarts = 0
                        $intent = 'relaunch'
                        break
                    }
                    # A sharer that left before the check is still the reason this server went.
                    if (-not $stoppedForSharing) {
                        $consecutiveFailedStarts++
                    }
                }

                if ($consecutiveFailedStarts -ge $maxConsecutiveFailedStarts) {
                    if ((Read-StartupIssue $DataDir) -eq '') {
                        Write-StartupIssue $DataDir "Tabularr could not start after $maxConsecutiveFailedStarts attempts. The reason is in $(if ($script:ServerErrLog -ne '') { $script:ServerErrLog } else { Join-Path $DataDir 'logs\tabularr.server.err.log' })." | Out-Null
                    }
                    Write-Log "server exited on its own (status $code) after ${upSeconds}s, $consecutiveFailedStarts times in a row; supervisor exiting"
                    if ($script:ServerErrLog -ne '') {
                        Write-Log "what the server said is in $script:ServerErrLog"
                    }
                    # Giving up sweeps the detached children too. Every other way out of
                    # this loop does, on shutdown, on restart and on the backoff path below,
                    # and this one exits from inside it. The background runner is not in the
                    # dead server's process tree, so nothing else reaches it: it would keep
                    # its lease and keep executing, headless, against an app with no web
                    # tier, until the next logon. A supervisor exiting means the app is down
                    # rather than that only the part with a port is.
                    Stop-DetachedChildren
                    exit $code
                }

                $counted = if ($stoppedForSharing) { 'not counted as a failed start' } else { "failed start $consecutiveFailedStarts of $maxConsecutiveFailedStarts" }
                Write-Log "server $how after ${upSeconds}s; restarting in ${failedStartBackoffSeconds}s ($counted)"
                Start-Sleep -Seconds $failedStartBackoffSeconds
                # Through the door an in-app restart uses, so the dead server's detached
                # children are cleared before the next one starts. They are not in its
                # process tree and outlived it: a surviving runner would keep its lease, and
                # a worker that inherited a listening socket would keep the port the relaunch
                # needs. It is named apart from a restart, which also resets the count.
                $intent = 'relaunch'
            }
            break
        }

        if (-not $script:keepStartupIssueWhileServing -and (Read-StartupIssue $DataDir) -ne '') {
            $listeners = Get-PortListeners $webPortForIssue
            if ($null -ne $listeners -and @($listeners | Where-Object { $_.OwningProcess -eq $server.Id }).Count -gt 0) {
                Publish-Served
            }
        }

        $intent = Read-AndClearIntent
        if ($null -ne $intent) {
            Write-Log "intent '$intent' received"
            # Before the stop, because Stop-DetachedChildren below ends the task workers.
            try {
                Set-Content -LiteralPath $stopRecordFile -Value ([DateTime]::UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", [Globalization.CultureInfo]::InvariantCulture)) -Encoding ASCII -ErrorAction Stop
            } catch { }
            Stop-Server $server
            break
        }

        if ($null -ne $servingSince -and $healthAskedAt.Elapsed.TotalSeconds -ge $runnerCheckSeconds) {
            $healthAskedAt.Restart()
            Request-ServerHealth $webPortForIssue
        }

        if ($FrankenPhp -and $null -ne $servingSince -and $trustedRootsCheckedAt.Elapsed.TotalSeconds -ge $trustedRootsCheckSeconds) {
            $trustedRootsCheckedAt.Restart()
            Update-TrustedRoots $FrankenPhp
        }

        if ($listening -or -not $watchesBind) {
            Start-Sleep -Milliseconds $pollMilliseconds
        } else {
            Start-Sleep -Milliseconds $bindPollMilliseconds
        }
    }

    # Both paths clear the detached children, for different reasons. On shutdown, because
    # stopped has to mean stopped. On restart, because restarting exists to pick up new code
    # and a surviving runner would keep its lease and keep the old code running while the new
    # server stands its own runner down.
    Stop-DetachedChildren

    switch ($intent) {
        { $_ -eq 'restart' -or $_ -eq 'relaunch' } {
            # A server that stayed up until it was asked to restart has shown it can start, so
            # the next start gets all its attempts again, as in deploy/run-app.sh. Without
            # this, a held port before the restart left the next held port fewer starts.
            if ($intent -eq 'restart') {
                $consecutiveFailedStarts = 0
            }
            # Only checkable for the built-in server, whose port this script chose. A
            # custom -Command owns its own listener and would need its own check.
            if ($usesBuiltInServer) {
                Wait-PortReleased $Port | Out-Null
            }
            Write-Log 'restarting'
        }
        'shutdown' {
            Clear-StartupIssue $DataDir
            Write-Log 'shutting down; supervisor exiting'
            Exit-StayingDown 0
        }
        default {
            # An unrecognized intent is a contract violation rather than a reason to
            # guess. Staying down is the safe direction, because a wrong "restart" loops
            # forever.
            Write-Log "unrecognized intent '$intent'; supervisor exiting"
            Exit-StayingDown 0
        }
    }
}
