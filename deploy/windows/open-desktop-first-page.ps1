<#
.SYNOPSIS
    Starts the Desktop shape's Server once at the end of Setup, asks it for its first page, and stops it
    again, so the person's first page opens quickly.

.DESCRIPTION
    A Desktop install starts no Server in Setup, because finishing an install is not a request to run
    the program. So the first start happened in front of the person, and on a Windows 11 lab guest with
    two cores the first page after a fresh install took about a minute, most of it Microsoft Defender
    reading each new file the first time a program opens it. post-install.ps1 runs this while Setup's
    progress still shows, so that wait happens here. It changes no protection.

    It starts the Server's scheduled task, which runs as the person it was registered for, in their
    session, so the data root's files the first start makes are theirs. A task that does not start, as
    when that person is not signed in to Windows, ends this at once. It then runs open-first-page.ps1,
    and then asks the Server to stop through its power intent, the file the window writes when it
    cannot ask the page, so run-app.ps1 stops the Server as it does for a person's Exit. A Server that
    was already running is left running, because somebody started it.

    After an update the Server first updates its database, and a Server still doing that when the page
    step ends is left running, because a stop would end the update halfway.

    It always exits 0, because a page not opened here only means the person's first page is slower,
    and it prints one line for each step for post-install.ps1's log.
#>
[CmdletBinding()]
param(
    [string] $DataDir = '',
    [string] $TaskName = 'Tabularr',
    # How long open-first-page.ps1 may take, the Server's first start included.
    [int] $Seconds = 150
)

$ErrorActionPreference = 'Continue'
$ProgressPreference = 'SilentlyContinue'
. (Join-Path $PSScriptRoot 'open-first-page.ps1')

# Asks run-app.ps1 to stop the Server, as App\Core\Lifecycle\PowerIntentFile and the window do: the
# action and the time, written under another name and renamed, because the supervisor reads the file
# twice a second and must never read half of it.
function Write-TabularrShutdownIntent {
    param([Parameter(Mandatory = $true)] [string] $DataDir)

    $runtime = Join-Path $DataDir 'runtime'
    $intent = Join-Path $runtime 'power-intent'
    $partial = $intent + '.' + $PID + '.tmp'
    [System.IO.File]::WriteAllText($partial, "shutdown`n" + [DateTime]::UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss'+00:00'") + "`n",
        (New-Object System.Text.UTF8Encoding $false))
    Move-Item -LiteralPath $partial -Destination $intent -Force
}

# Whether the Server answers that it serves its pages, rather than that it updates its database.
function Test-TabularrServerIdle {
    param([string] $DataDir)

    try {
        $health = Invoke-WebRequest -Uri ('http://127.0.0.1:' + (Get-TabularrPort -DataDir $DataDir) + '/api/health') `
            -UseBasicParsing -Proxy $null -TimeoutSec 10 -ErrorAction Stop
        return (Test-TabularrHealthServesPages -StatusCode $health.StatusCode -Content $health.Content)
    } catch {
        return $false
    }
}

function Get-TabularrTaskState {
    param([string] $TaskName)

    try {
        return [string] (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop).State
    } catch {
        return ''
    }
}

if ($DataDir -eq '') {
    return
}

$wasRunning = (Get-TabularrTaskState -TaskName $TaskName) -eq 'Running'
if (-not $wasRunning) {
    try {
        Start-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop
    } catch {
        "Could not start the Server to open its first page: " + $_.Exception.Message
        exit 0
    }
    $deadline = (Get-Date).AddSeconds(10)
    while ((Get-TabularrTaskState -TaskName $TaskName) -ne 'Running' -and (Get-Date) -lt $deadline) {
        Start-Sleep -Milliseconds 250
    }
    if ((Get-TabularrTaskState -TaskName $TaskName) -ne 'Running') {
        'The Server did not start, which happens when the person it runs for is not signed in to Windows, so its first page was not opened.'
        exit 0
    }
}

& powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'open-first-page.ps1') `
    -DataDir $DataDir -Seconds $Seconds

if ($wasRunning) {
    'The Server was already running, so it was left running.'
    exit 0
}

# After an update the Server updates its database first, which can outlast the page step's limit, and a
# stop now would end that update halfway, so the Server keeps running until it is done.
if (-not (Test-TabularrServerIdle -DataDir $DataDir)) {
    'The Server is still updating its database, so it was left running to finish the update.'
    exit 0
}

try {
    Write-TabularrShutdownIntent -DataDir $DataDir
} catch {
    'Could not ask the Server to stop again, so it keeps running: ' + $_.Exception.Message
    exit 0
}
$clock = [System.Diagnostics.Stopwatch]::StartNew()
while ((Get-TabularrTaskState -TaskName $TaskName) -eq 'Running' -and $clock.Elapsed.TotalSeconds -lt 60) {
    Start-Sleep -Milliseconds 500
}
if ((Get-TabularrTaskState -TaskName $TaskName) -eq 'Running') {
    'Asked the Server to stop again, but it was still running after 60 seconds.'
} else {
    'Stopped the Server again after ' + [int]$clock.Elapsed.TotalMilliseconds + ' ms, so nothing is left running.'
}
exit 0
