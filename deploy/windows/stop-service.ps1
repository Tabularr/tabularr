<#
.SYNOPSIS
    Records a service stop, then ends the service's supervisor and everything it started.

.DESCRIPTION
    WinSW runs this script as the manifest's <stoparguments> when the service manager stops the
    service, a system shutdown included. It first writes the stop record,
    <data root>\runtime\stop-requested, which App\Core\Lifecycle\StopRecord reads, so the orphan
    sweep ends a task this stop cut off as canceled rather than failed. It then asks each task
    worker to write the results its run holds and end, as SIGTERM does on Linux, with a Ctrl+Break
    of the worker's console, which bin\windows\console-stop.php sends, and waits a few seconds for
    them. It then ends the supervisor's process tree, each process after its children, as WinSW's own kill does, and the
    app's detached processes, whose parent has ended. With WMI stopped it reads the processes
    through the process API. It removes the startup problem, unless the supervisor refused to
    start and asked for this stop itself, because that refusal is why the service is down.

    Last, it waits until WinSW has closed the service's logs. The service reads as stopped once
    this script exits, and a start that finds a log still open crashes the new WinSW and leaves
    its supervisor running without one.

    WinSW 2 starts it with the service's own arguments appended, so -DataDir arrives from the
    supervisor's command line. The script declares no parameters, so the rest of that command
    line lands unused in $args rather than failing the binding. WinSW waits for the supervisor
    and for this script, and kills nothing itself while this hook is set, so every path through
    here ends the supervisor.
#>

$ErrorActionPreference = 'Stop'

# The value after -DataDir in the arguments WinSW appended, else the service's TABULARR_DATA_DIR.
function Get-StopDataRoot([object[]] $arguments) {
    for ($i = 0; $i -lt $arguments.Count - 1; $i++) {
        if ("$($arguments[$i])" -ieq '-DataDir') {
            return "$($arguments[$i + 1])"
        }
    }

    return "$env:TABULARR_DATA_DIR"
}

function Write-Log([string] $message) {
    Write-Host "[stop-service] $message"
}

# Writes the UTC time of this stop in the shape run-app.ps1 writes for a power intent.
function Write-StopRecord([string] $dataRoot) {
    if ($dataRoot -eq '') {
        return
    }
    try {
        $runtime = Join-Path $dataRoot 'runtime'
        if (-not (Test-Path -LiteralPath $runtime)) {
            New-Item -ItemType Directory -Path $runtime -Force | Out-Null
        }
        Set-Content -LiteralPath (Join-Path $runtime 'stop-requested') -Value ([DateTime]::UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", [Globalization.CultureInfo]::InvariantCulture)) -Encoding ASCII -ErrorAction Stop
    } catch {
        # A stop the record could not describe still has to stop.
    }
}

# The processes this stop has still to end, children first: every other child of this script's
# parent, the WinSW wrapper, with the whole tree under it, and what the processes in $ended
# started before they ended. The wrapper's console host is left alone.
function Get-SupervisorTree([object[]] $processes, [object[]] $ended) {
    $found = New-Object 'System.Collections.Generic.List[object]'
    $me = $processes | Where-Object { $_.ProcessId -eq $PID } | Select-Object -First 1
    $wrapper = $processes | Where-Object { $null -ne $me -and $_.ProcessId -eq $me.ParentProcessId -and $_.Started -le $me.Started } | Select-Object -First 1
    if ($null -ne $wrapper) {
        foreach ($supervisor in $processes) {
            if ($supervisor.ParentProcessId -ne $wrapper.ProcessId -or $supervisor.ProcessId -eq $PID -or
                $supervisor.Name -ieq 'conhost.exe' -or $supervisor.Started -lt $wrapper.Started) {
                continue
            }
            Add-Descendants @($supervisor) $processes $found
            $found.Add($supervisor)
        }
    }
    Add-Descendants $ended $processes $found

    $left = @()
    foreach ($row in $found) {
        if (@($ended | Where-Object { $_.ProcessId -eq $row.ProcessId -and $_.Started -eq $row.Started }).Count -eq 0) {
            $left += $row
        }
    }
    return , $left
}

# Ends what can be named without a list of the processes: the supervisor runtime\supervisor.lock
# names, and every process that runs a program of this install's own runtime folder.
function Stop-WithoutAList([string] $dataRoot) {
    try {
        $stream = [System.IO.File]::Open((Join-Path $dataRoot 'runtime\supervisor.lock'), [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
        try { $fields = (New-Object System.IO.StreamReader $stream).ReadToEnd().Trim() -split ' ' } finally { $stream.Dispose() }
        $supervisor = Get-Process -Id ([int] $fields[0]) -ErrorAction Stop
        if ($supervisor.Id -ne $PID -and $supervisor.StartTime.ToUniversalTime().Ticks -eq [long] $fields[1]) {
            $supervisor.Kill()
        }
    } catch { }
    foreach ($process in @(Get-Process -Name 'frankenphp', 'php' -ErrorAction SilentlyContinue)) {
        try {
            if ("$($process.Path)".StartsWith((Join-Path $appRoot 'runtime\'), [System.StringComparison]::OrdinalIgnoreCase)) {
                $process.Kill()
            }
        } catch { }
    }
}

# Whether the supervisor refused to start and asked for this stop, which run-app.ps1 records just
# before it asks. The record is for one stop, so it goes.
function Read-RefusedStart([string] $dataRoot) {
    $record = Join-Path $dataRoot 'runtime\refused-start'
    $refused = Test-Path -LiteralPath $record
    Remove-Item -LiteralPath $record -Force -ErrorAction SilentlyContinue

    return $refused
}

# How long the stop waits for the task workers it asked to end.
$workerStopSeconds = 5

# How long it waits instead while a run writes into a person's own file where it stands, because a
# worker ended while it puts such a file back leaves the file damaged.
$inPlaceEditSeconds = 60

# Whether a run edits a file where it stands now, which it says with a lock on this file. See
# App\Core\Process\InPlaceEdit.
function Test-InPlaceEdit([string] $dataRoot) {
    try {
        $stream = [System.IO.File]::Open((Join-Path $dataRoot 'runtime\in-place-edit.lock'), [System.IO.FileMode]::Open, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]'ReadWrite, Delete')
    } catch {
        return $false
    }
    try {
        $stream.Lock(0, 1)
        $stream.Unlock(0, 1)
        return $false
    } catch {
        return $true
    } finally {
        $stream.Dispose()
    }
}

# Asks each task worker of this install to write the results its run holds and end, and waits up
# to $workerStopSeconds for them. A worker ended at once loses the results of the files it
# finished in the last second or so, which it writes in groups. The Ctrl+Break goes through
# console-stop.php run by the worker's own program, with the install's php.ini, which loads the
# FFI it needs. A worker that was not asked, or did not end in time, is ended with the rest.
function Request-TaskWorkerStops([string] $dataRoot) {
    $helper = Join-Path $appRoot 'bin\windows\console-stop.php'
    if (-not (Test-Path -LiteralPath $helper)) {
        return
    }
    $script = ($appRoot + '\bin\task-worker.php').Replace('/', '\')
    $processes = Get-ProcessCommandLines @('php.exe', 'frankenphp.exe')
    if ($null -eq $processes) {
        return
    }
    $workers = @($processes | Where-Object { $_.CommandLine -and $_.CommandLine.Replace('/', '\').Contains($script) })
    if ($workers.Count -eq 0) {
        return
    }
    $ini = Join-Path $dataRoot 'runtime\php'
    if ($dataRoot -ne '' -and (Test-Path -LiteralPath (Join-Path $ini 'php.ini'))) {
        $env:PHPRC = $ini
    }
    $asked = @()
    foreach ($worker in $workers) {
        try {
            $process = [System.Diagnostics.Process]::GetProcessById($worker.ProcessId)
            $program = $process.MainModule.FileName
            $arguments = @($helper, "$($worker.ProcessId)")
            if ([System.IO.Path]::GetFileName($program) -ieq 'frankenphp.exe') {
                $arguments = @('php-cli') + $arguments
            }
            & $program @arguments | Out-Null
            # 0xC000013A says it was sent too: the helper is on the worker's console when it sends.
            if ($LASTEXITCODE -eq 0 -or $LASTEXITCODE -eq -1073741510) {
                Write-Log "asked task worker (pid $($worker.ProcessId)) to write what it holds"
                $asked += $process
            } else {
                $process.Dispose()
            }
        } catch {
            # A worker that ended meanwhile, or one this account cannot read, is ended with the rest.
        }
    }
    $waited = [System.Diagnostics.Stopwatch]::StartNew()
    foreach ($process in $asked) {
        $left = [Math]::Max(0, [int] ($workerStopSeconds * 1000 - $waited.ElapsedMilliseconds))
        while (-not $process.WaitForExit($left) -and $waited.Elapsed.TotalSeconds -lt $inPlaceEditSeconds -and (Test-InPlaceEdit $dataRoot)) {
            $left = 1000
        }
        $process.Dispose()
    }
}

# How long the stop waits for WinSW to close the service's logs.
$logReleaseSeconds = 10

# Whether no process has the file open for writing. A file that is not there is open nowhere, and
# one this account may not read answers for nothing.
function Test-FileReleased([string] $path) {
    try {
        [System.IO.File]::Open($path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::Read).Dispose()
        return $true
    } catch [System.IO.FileNotFoundException], [System.IO.DirectoryNotFoundException], [System.UnauthorizedAccessException] {
        return $true
    } catch {
        return $false
    }
}

# Waits until WinSW has closed both logs, which it does once no process holds the supervisor's
# output any more.
function Wait-ServiceLogsReleased([string] $dataRoot) {
    $waited = [System.Diagnostics.Stopwatch]::StartNew()
    foreach ($name in @('tabularr.out.log', 'tabularr.err.log')) {
        while (-not (Test-FileReleased (Join-Path $dataRoot "logs\$name"))) {
            if ($waited.Elapsed.TotalSeconds -ge $logReleaseSeconds) {
                return
            }
            Start-Sleep -Milliseconds 50
        }
    }
}

$dataRoot = Get-StopDataRoot $args
$appRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
Write-StopRecord $dataRoot

try {
    . (Join-Path $PSScriptRoot 'app-processes.ps1')
    try {
        Request-TaskWorkerStops $dataRoot
    } catch {
        Write-Log "could not ask the task workers to stop ($($_.Exception.Message))"
    }
    # Read again until nothing is left, because a process ended here may have started another
    # since the list was read.
    $ended = @()
    for ($round = 1; $round -le 5; $round++) {
        $tree = Get-SupervisorTree (Get-ProcessParents) $ended
        if ($tree.Count -eq 0) {
            break
        }
        foreach ($row in $tree) {
            $null = Stop-ListedProcess $row
            $ended += $row
        }
    }
} catch {
    Write-Log "could not list the processes ($($_.Exception.Message))"
    Stop-WithoutAList $dataRoot
}
try {
    Stop-DetachedChildren
} catch {
    Write-Log "could not end the detached processes ($($_.Exception.Message))"
}

# After the processes, because a supervisor that still waits for its port writes its report again.
try {
    . (Join-Path $PSScriptRoot 'startup-issue.ps1')
    if ($dataRoot -ne '' -and -not (Read-RefusedStart $dataRoot)) {
        Clear-StoppedStartupIssue $dataRoot
    }
} catch {
    # The service stops whether or not its report went.
}

if ($dataRoot -ne '') {
    Wait-ServiceLogsReleased $dataRoot
}

exit 0
