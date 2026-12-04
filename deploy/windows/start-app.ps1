<#
.SYNOPSIS
    Start Tabularr, whichever way this machine is set up to run it, and open it.

.DESCRIPTION
    The way back after the in-app Shut down button. That button stops the app and nothing in
    the UI can start it again, because by then there is no UI, so the other answers are the
    tray menu, which a user can decline at install time and can close, and
    `Start-Service tabularr` typed at a prompt. The Start Menu shortcut points here.

    It asks the machine which shape it is in, through Get-TabularrInstallShape in
    deploy\windows\app-port.ps1. That is the question the tray and TabularrShell.exe
    ask, from the same implementation, and it is answered by looking rather than by reading a
    marker written at install time, so it cannot go stale against the machine it describes.

    The two shapes need different things:

      - The Desktop shape's task belongs to the signed-in user, and opening Tabularr
        there means the window. It opens TabularrShell.exe, which starts the task
        itself. Starting the task alone would produce a Server with nothing on screen
        representing it, which is the state the tray indicator exists to make visible and
        not what a person who clicked a shortcut asked for. -ServerOnly is the one caller
        that wants the headless half, and it is described below.
      - The service shape starts the service from this process, unelevated. Setup grants
        the user who installs Tabularr the right to start, stop and query it, so for that
        user Windows shows no prompt. Any other account is refused, and for that account
        this relaunches itself elevated for the one call, which shows a UAC prompt.
        docs/DESKTOP.md "Service control" says who holds the grant.

    The elevated half does not open the browser, because it would open it as administrator
    and an elevated browser inherits the token for every page it visits. The elevated
    relaunch is given -StartOnly and does one thing, while the original unelevated process
    waits for the port and opens the page.

.PARAMETER ServiceName
    The Windows service to start in service mode. Defaults to tabularr.

.PARAMETER TaskName
    The scheduled task to start in the Desktop shape. Defaults to "Tabularr", which
    deploy\windows\install-logon-task.ps1 registers.

.PARAMETER DataDir
    The app data root, used only to look for config.json's server.port. Defaults to
    %ProgramData%\Tabularr.

.PARAMETER Port
    Override the port instead of resolving it.

.PARAMETER NoBrowser
    Start the app but do not open a browser. What the tray icon's Start item passes.

.PARAMETER Quiet
    Never show a message box. Failures still go to the console and the exit code.

.PARAMETER StartOnly
    Internal. Start the supervisor and return without waiting or opening anything, which is
    the shape the elevated relaunch above runs in.

.PARAMETER ServerOnly
    Start the Server and never open a window, whatever the shape.

    The "start the Server when I sign in" Startup shortcut passes it. Without it the Desktop
    shape's answer to starting the app is to open TabularrShell.exe, which is right for a
    Start menu click and wrong at sign-in, where the user asked for the Server to be up and
    not for a window at every boot. The window and the Server are separate things
    (docs/DESKTOP.md "Install shapes"), and this flag says which one is wanted.

    It implies -NoBrowser, because a browser tab at every logon is the same imposition.

.EXAMPLE
    powershell -NoProfile -ExecutionPolicy Bypass -File deploy\windows\start-app.ps1
#>
[CmdletBinding()]
param(
    [string] $ServiceName = 'tabularr',
    [string] $TaskName = 'Tabularr',
    [string] $DataDir,
    [int] $Port,
    [switch] $NoBrowser,
    [switch] $Quiet,
    [switch] $StartOnly,
    [switch] $ServerOnly
)

# Not 'Stop'. Every failure here has a better answer than a PowerShell stack trace in a
# window the user cannot see: a message box, or a non-zero exit code the caller reads.
$ErrorActionPreference = 'Continue'

. (Join-Path $PSScriptRoot 'app-port.ps1')
. (Join-Path $PSScriptRoot 'startup-issue.ps1')
. (Join-Path $PSScriptRoot 'user-session.ps1')

Set-TabularrWorkingFolder

if ([string]::IsNullOrWhiteSpace($DataDir)) {
    $DataDir = Join-Path $env:ProgramData 'Tabularr'
}
$portIsKnown = $true
if (-not $PSBoundParameters.ContainsKey('Port')) {
    $Port = Get-TabularrPort -DataDir $DataDir
    $portIsKnown = (Read-TabularrPort -DataDir $DataDir) -ne 0
}
$appUrl = "http://localhost:$Port/"

function Write-Log([string] $message) {
    Write-Host "[start-app] $message"
}

# Adds a line to the supervisor's start-up timeline, best effort, in its format. A start from
# sign-in goes through here rather than through the window, so this is its half of the record.
# See docs/DESKTOP.md "Start-up timeline".
function Write-StartTimeline([string] $message) {
    $logDir = Join-Path $DataDir 'logs'
    if (-not (Test-Path -LiteralPath $logDir)) {
        return
    }
    try {
        Add-Content -LiteralPath (Join-Path $logDir 'tabularr.out.log') -Encoding utf8 `
            -Value ((Get-Date).ToString('yyyy-MM-dd HH:mm:ss.fff') + ' [start-app] ' + $message)
    } catch { }
}

# How long ago Windows created this powershell.exe, in milliseconds, or -1 when it cannot say.
function Get-MillisecondsSinceProcessStart {
    try {
        return [int]((Get-Date) - [System.Diagnostics.Process]::GetCurrentProcess().StartTime).TotalMilliseconds
    } catch {
        return -1
    }
}

# The only channel a user who double-clicked a Start Menu shortcut has. The shortcut runs
# this hidden, so a Write-Host goes nowhere they will look.
function Show-Message([string] $text, [string] $icon) {
    Write-Log $text
    if ($Quiet -or $StartOnly) {
        return
    }
    try {
        Enable-TabularrSharpDrawing
        Add-Type -AssemblyName System.Windows.Forms
        [System.Windows.Forms.MessageBox]::Show(
            $text, 'Tabularr',
            [System.Windows.Forms.MessageBoxButtons]::OK,
            $icon) | Out-Null
    } catch {
        # A message box is a nicety and the exit code is the contract.
    }
}

function Test-Elevated {
    try {
        $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = New-Object System.Security.Principal.WindowsPrincipal($identity)
        return $principal.IsInRole([System.Security.Principal.WindowsBuiltInRole]::Administrator)
    } catch {
        return $false
    }
}

# Which shape is this machine in? One authority, app-port.ps1, shared with the tray and
# TabularrShell.exe.
$installShape = Get-TabularrInstallShape -ServiceName $ServiceName -TaskName $TaskName

# -ServerOnly is about what to start rather than about what to open afterwards. Folding it in
# here once keeps every later `-not $NoBrowser` true without repeating the pair.
if ($ServerOnly) {
    $NoBrowser = $true
}

if (($installShape -eq 'none') -and (Test-TabularrOfAnotherAccount -TaskName $TaskName)) {
    if (Test-TabularrAnswering -Port $Port) {
        Show-Message ("Tabularr runs in another Windows account on this computer. Open " +
            "http://127.0.0.1:$Port/ in a browser.") 'Information'
        exit 1
    }
    if (-not $portIsKnown) {
        Show-Message ("This Windows account cannot see which port Tabularr uses. Ask the person who " +
            "installed it.") 'Information'
        exit 1
    }
    Show-Message ("Tabularr runs in another Windows account on this computer, so that account has to " +
        "start it.") 'Information'
    exit 1
}

if ($installShape -eq 'none') {
    Show-Message ("Tabularr Server is not set up on this computer, so nothing can start it." +
        [Environment]::NewLine + [Environment]::NewLine +
        "Run the Tabularr setup again to finish the install. Your library and settings are kept.") 'Error'
    exit 1
}

# Open it.
#
# The Desktop shape opens the window rather than the task, which is what opening Tabularr
# means to the person who clicked. Starting the task alone would leave a Server
# serving with nothing on screen representing it. TabularrShell.exe starts the task
# itself, so nothing is skipped by going through it, and when a window is already open it
# opens another one, because on Windows every launch of a program with several windows opens a
# new one, as a launch of Chrome, Edge, or File Explorer does.
#
# This runs before the "already answering" check below. Closing the window and leaving the
# Server in the tray is the default, so an app that is up with no window is the ordinary
# state, and it is the state somebody is in when they ask to open the app. Answering that
# with a browser tab hands them a lesser copy of an app whose real window is one launch away.
#
# -ServerOnly is the exception. The Startup shortcut written by Settings > Desktop passes it,
# and there the user asked for the headless half: the Server up at sign-in and no window.
# Going through the window would open one on every boot, which is the imposition the setting
# exists to avoid. -StartOnly is the same case from the elevated relaunch.
#
# The wait-and-open-a-page code below is skipped on the window path, because the shell does
# its own waiting behind its own splash and a browser tab alongside the window would be a
# second copy of the app.
if (($installShape -eq 'desktop') -and (-not $ServerOnly) -and (-not $StartOnly)) {
    $shellExe = Join-Path $PSScriptRoot 'shell\TabularrShell.exe'
    if (Test-Path $shellExe) {
        Write-Log "opening Tabularr's window ($shellExe)"
        try {
            Start-Process -FilePath $shellExe -ErrorAction Stop | Out-Null
            exit 0
        } catch {
            Show-Message ("Tabularr could not be opened." + [Environment]::NewLine + [Environment]::NewLine +
                $_.Exception.Message) 'Error'
            exit 1
        }
    }
    # No window to open, from a payload that did not ship the shell or from a checkout.
    # Falling through beats failing, and it says so.
    Write-Log "Tabularr's window is missing ($shellExe); falling back to the port"
}

# An app that is already up is opened rather than started, and a user who clicked Start
# because they could not find the app gets what they were after. In the Desktop shape the
# window path above has answered this, so what reaches here is a service install, a
# -ServerOnly start, or a checkout with no shell.
if (Test-TabularrAnswering -Port $Port) {
    Write-Log "already answering on port $Port"
    if (-not $NoBrowser -and -not $StartOnly) {
        Start-Process $appUrl
    }
    exit 0
}

# Start it.

$launchRequestedAt = [DateTime]::UtcNow

if ($installShape -eq 'desktop') {
    Write-Log "starting the scheduled task '$TaskName'"
    $askedAfter = Get-MillisecondsSinceProcessStart
    $ask = [System.Diagnostics.Stopwatch]::StartNew()
    try {
        Start-ScheduledTask -TaskName $TaskName -ErrorAction Stop
        Write-StartTimeline ('asked Task Scheduler to start the Server {0} ms after powershell.exe was created; the ask took {1} ms' -f
            $askedAfter, $ask.ElapsedMilliseconds)
    } catch {
        # The task runs with InteractiveToken, so Task Scheduler needs the account to be
        # signed in to have a token to borrow. Started by anyone else, or while that user is
        # signed out, there is nothing to run it as, and the failure says so.
        #
        # The person running this is signed in, because they just launched it, so the likely
        # cause is a task registered for a different account.
        Show-Message ("Tabularr Server could not be started." + [Environment]::NewLine + [Environment]::NewLine +
            "Tabularr runs in another Windows account on this computer, so that account has to " +
            "start it." + [Environment]::NewLine + [Environment]::NewLine +
            $_.Exception.Message) 'Error'
        exit 1
    }
} elseif ((Test-Elevated) -or $StartOnly) {
    Write-Log "starting the '$ServiceName' service"
    try {
        Start-Service -Name $ServiceName -ErrorAction Stop
    } catch {
        Show-Message ("Tabularr Server could not be started." + [Environment]::NewLine + [Environment]::NewLine +
            $_.Exception.Message) 'Error'
        exit 1
    }
} else {
    Write-Log "starting the '$ServiceName' service"
    $start = Start-TabularrService -ServiceName $ServiceName
    if ($start.Outcome -eq 'failed') {
        Show-Message ("Tabularr Server could not be started." + [Environment]::NewLine + [Environment]::NewLine +
            $start.Message) 'Error'
        exit 1
    }
    if ($start.Outcome -eq 'denied') {
        # -StartOnly on the relaunch, so the elevated copy cannot reach the browser-opening code
        # below. See the header. -Quiet too, because two message boxes for one failure, one of
        # them from a process the user did not knowingly start, is worse than one.
        Write-Log 'this account holds no grant on the service; asking for administrator rights'
        $relaunch = @(
            '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', ('"' + $PSCommandPath + '"'),
            '-ServiceName', ('"' + $ServiceName + '"'),
            '-StartOnly', '-Quiet', '-NoBrowser'
        )
        try {
            $elevated = Start-Process -FilePath 'powershell.exe' -Verb RunAs -WindowStyle Hidden `
                -ArgumentList $relaunch -PassThru -ErrorAction Stop
            # -PassThru through ShellExecute does not always hand back a Process object. Not
            # having one costs the wait rather than the start, so it is not worth failing over.
            if ($null -ne $elevated) {
                $elevated.WaitForExit(60000) | Out-Null
            }
        } catch {
            # The likely cause is the user declining the UAC prompt, which is an answer rather
            # than an error, so this says what happened and stops rather than reporting a fault
            # they would go looking for.
            Show-Message ("Starting Tabularr Server needs administrator approval, and it was " +
                "not given.") 'Information'
            exit 1
        }
    }
}

if ($StartOnly) {
    exit 0
}

# Wait for it to answer.
#
# The supervisor being started is not the same as the app being up. It renders php.ini,
# clears orphaned servers from a previous run and pre-flights the ports before frankenphp
# binds anything. 90 seconds covers that on a cold disk and is short enough that a user is
# not left looking at nothing. A startup problem written since ends the wait, because a server that
# waits for a held port answers only once another program lets go. The clock ends it too, because
# each look at a port another program holds takes a second of its own.
Write-Log "waiting for Tabularr to answer on port $Port"
$answered = $false
$waited = [System.Diagnostics.Stopwatch]::StartNew()
while ($waited.Elapsed.TotalSeconds -lt 90) {
    if (Test-TabularrAnswering -Port $Port) {
        $answered = $true
        break
    }
    $startupIssue = Read-StartupIssueAfter $DataDir $launchRequestedAt
    if ($startupIssue -ne '') {
        Show-Message $startupIssue 'Error'
        exit 1
    }
    Start-Sleep -Seconds 1
}

if (-not $answered) {
    Show-Message ("Tabularr was started, but it has not answered on port $Port yet." +
        [Environment]::NewLine + [Environment]::NewLine +
        "Open " + $appUrl.TrimEnd('/') + " in a minute. If it still does not answer, the reason is in " +
        (Join-Path $DataDir 'logs') + ". As a Windows Service, an administrator can open that " +
        "folder.") 'Warning'
    exit 1
}

Write-Log "answering on port $Port"
if ($installShape -eq 'desktop') {
    Write-StartTimeline ('the Server answered {0} ms after the start was asked' -f
        [int]([DateTime]::UtcNow - $launchRequestedAt).TotalMilliseconds)
}
if (-not $NoBrowser) {
    Start-Process $appUrl
}
exit 0
