<#
.SYNOPSIS
    Lists this machine's processes and stops the ones the app started for itself.

.DESCRIPTION
    Dot-sourced by run-app.ps1 and stop-service.ps1, which run as the app's own account. Each
    defines Write-Log and $appRoot, the folder the app is installed in.

    Every list is read through WMI first. With WMI stopped, or with no answer within 10 seconds, it
    comes from the process API, which needs none. A process is ended through a handle to it, and only
    while it is the one that was listed, so a recycled process id ends nothing else.
#>

# Loads TabularrProcess, which reads a process's command line and its parent through the process
# API and needs no WMI. It is compiled on the first read WMI could not answer, so a start with WMI
# running never pays for it.
function Initialize-ProcessReader {
    if ('TabularrProcess' -as [type]) {
        return
    }
    Add-Type -TypeDefinition @'
    using System;
    using System.Runtime.InteropServices;
    public static class TabularrProcess {
        [DllImport("kernel32.dll")] static extern IntPtr OpenProcess(uint access, bool inherit, int processId);
        [DllImport("kernel32.dll")] static extern bool CloseHandle(IntPtr handle);
        [DllImport("ntdll.dll")] static extern int NtQueryInformationProcess(IntPtr process, int infoClass, IntPtr info, int length, out int returned);
        // PROCESS_QUERY_LIMITED_INFORMATION, and ProcessCommandLineInformation, which answers a
        // UNICODE_STRING followed by its text.
        const uint QueryLimited = 0x1000;
        const int CommandLineInformation = 60;
        public static string CommandLine(int processId) {
            IntPtr process = OpenProcess(QueryLimited, false, processId);
            if (process == IntPtr.Zero) { return ""; }
            try {
                int length;
                NtQueryInformationProcess(process, CommandLineInformation, IntPtr.Zero, 0, out length);
                if (length <= 0) { return ""; }
                IntPtr buffer = Marshal.AllocHGlobal(length);
                try {
                    if (NtQueryInformationProcess(process, CommandLineInformation, buffer, length, out length) != 0) { return ""; }
                    int bytes = Marshal.ReadInt16(buffer) & 0xFFFF;
                    IntPtr text = Marshal.ReadIntPtr(buffer, IntPtr.Size);
                    return text == IntPtr.Zero ? "" : Marshal.PtrToStringUni(text, bytes / 2);
                } finally {
                    Marshal.FreeHGlobal(buffer);
                }
            } finally {
                CloseHandle(process);
            }
        }
        // The id of the process that started this one, the sixth value of ProcessBasicInformation,
        // or 0 when this account may not read it.
        public static int Parent(int processId) {
            IntPtr process = OpenProcess(QueryLimited, false, processId);
            if (process == IntPtr.Zero) { return 0; }
            IntPtr buffer = Marshal.AllocHGlobal(6 * IntPtr.Size);
            try {
                int length;
                if (NtQueryInformationProcess(process, 0, buffer, 6 * IntPtr.Size, out length) != 0) { return 0; }
                return Marshal.ReadIntPtr(buffer, 5 * IntPtr.Size).ToInt32();
            } finally {
                Marshal.FreeHGlobal(buffer);
                CloseHandle(process);
            }
        }
    }
'@
}

# How long WMI has to answer, and how long it is not asked again once it did not.
$wmiTimeoutSeconds = 10
$wmiRetrySeconds = 60
$script:wmiSilence = $null

# Whether WMI did not answer a moment ago.
function Test-WmiSilent {
    return $null -ne $script:wmiSilence -and $script:wmiSilence.Elapsed.TotalSeconds -lt $wmiRetrySeconds
}

# The processes WMI lists, or $null when it does not answer. A WMI that hangs stalls a start or a
# stop once and not at every list.
function Get-WmiProcesses([string] $filter) {
    if (Test-WmiSilent) {
        return $null
    }
    $script:wmiSilence = $null
    try {
        $arguments = @{ ClassName = 'Win32_Process'; Property = @('ProcessId', 'ParentProcessId', 'Name', 'CreationDate', 'CommandLine'); OperationTimeoutSec = $wmiTimeoutSeconds; ErrorAction = 'Stop' }
        if ($filter -ne '') {
            $arguments['Filter'] = $filter
        }
        return , @(Get-CimInstance @arguments)
    } catch {
        $script:wmiSilence = [System.Diagnostics.Stopwatch]::StartNew()
        if (-not $script:processApiNoted) {
            $script:processApiNoted = $true
            Write-Log 'WMI did not list the processes, so they are read through the process API'
        }
        return $null
    }
}

# The running processes with one of these image names, each as its ProcessId, CommandLine, and
# Started, or $null when neither read could list them. Through the process API, a process this
# account may not open has no command line and is left out. Every caller looks for this install's
# own processes, which run as this account.
function Get-ProcessCommandLines([string[]] $imageNames) {
    $listed = Get-WmiProcesses (($imageNames | ForEach-Object { "Name='$_'" }) -join ' OR ')
    if ($null -ne $listed) {
        return , @($listed | ForEach-Object { [pscustomobject]@{ ProcessId = [int] $_.ProcessId; CommandLine = "$($_.CommandLine)"; Started = $_.CreationDate } })
    }

    try {
        Initialize-ProcessReader
        $names = @($imageNames | ForEach-Object { [System.IO.Path]::GetFileNameWithoutExtension($_) })
        $rows = @()
        foreach ($process in @(Get-Process -Name $names -ErrorAction SilentlyContinue)) {
            $commandLine = [TabularrProcess]::CommandLine($process.Id)
            $started = $null
            try { $started = $process.StartTime } catch { }
            if ($commandLine -ne '') {
                $rows += [pscustomobject]@{ ProcessId = [int] $process.Id; CommandLine = $commandLine; Started = $started }
            }
        }
        return , $rows
    } catch {
        return $null
    }
}

# Every running process as its ProcessId, ParentProcessId, Name, and Started, through WMI, or
# through the process API when WMI does not answer or does not list this very process. A process
# whose start this account may not read is left out of the second list.
function Get-ProcessParents {
    $listed = Get-WmiProcesses ''
    if ($null -ne $listed -and @($listed | Where-Object { $_.ProcessId -eq $PID }).Count -gt 0) {
        return , @($listed | Where-Object { $null -ne $_.CreationDate } | ForEach-Object {
                [pscustomobject]@{ ProcessId = [int] $_.ProcessId; ParentProcessId = [int] $_.ParentProcessId; Name = "$($_.Name)"; Started = [DateTime] $_.CreationDate }
            })
    }

    Initialize-ProcessReader
    $rows = @()
    foreach ($process in @(Get-Process)) {
        $started = $null
        try { $started = $process.StartTime } catch { }
        if ($null -eq $started) {
            continue
        }
        $rows += [pscustomobject]@{ ProcessId = [int] $process.Id; ParentProcessId = [TabularrProcess]::Parent($process.Id); Name = "$($process.ProcessName).exe"; Started = [DateTime] $started }
    }
    return , $rows
}

# Appends to $found each process among $processes that one in $parents started, with the whole
# tree under it, each after its own children. A process counts as a child only when it started
# after its parent, so a recycled process id adopts nothing, and under a parent this script has
# ended, only when it started before that end. The script's own process is left out.
function Add-Descendants([object[]] $parents, [object[]] $processes, [System.Collections.Generic.List[object]] $found) {
    foreach ($parent in $parents) {
        foreach ($child in $processes) {
            if ($child.ParentProcessId -ne $parent.ProcessId -or $child.ProcessId -eq $PID -or $child.Started -lt $parent.Started) {
                continue
            }
            if ($null -ne $parent.EndedAt -and $child.Started -gt $parent.EndedAt) {
                continue
            }
            if (@($found | Where-Object { $_.ProcessId -eq $child.ProcessId }).Count -gt 0) {
                continue
            }
            Add-Descendants @($child) $processes $found
            $found.Add($child)
        }
    }
}

# Ends the process a row names, only while the process with that id is the one that was listed, and
# returns whether it did. The end is noted before the handle goes, so until then no other process
# can have the id.
function Stop-ListedProcess($row) {
    $process = $null
    try {
        $process = [System.Diagnostics.Process]::GetProcessById($row.ProcessId)
        $null = $process.Handle
        if ($null -ne $row.Started -and [Math]::Abs(($process.StartTime - [DateTime] $row.Started).TotalMilliseconds) -lt 50) {
            $process.Kill()
            $null = $process.WaitForExit(2000)
            return $true
        }
    } catch {
        # Already gone, which is the outcome this wants.
    } finally {
        $row | Add-Member -NotePropertyName EndedAt -NotePropertyValue ([DateTime]::Now) -Force
        if ($null -ne $process) {
            $process.Dispose()
        }
    }
    return $false
}

# Ends a listed process and the tree under it, children first. taskkill /T would, and it goes by
# the process id alone and asks WMI.
function Stop-ProcessTree($listed) {
    $found = New-Object 'System.Collections.Generic.List[object]'
    $processes = Get-ProcessParents
    $row = $processes | Where-Object { $_.ProcessId -eq $listed.ProcessId -and $null -ne $listed.Started -and [Math]::Abs(($_.Started - [DateTime] $listed.Started).TotalMilliseconds) -lt 50 } | Select-Object -First 1
    if ($null -ne $row) {
        Add-Descendants @($row) $processes $found
        $found.Add($row)
    }
    foreach ($process in $found) {
        $null = Stop-ListedProcess $process
    }
}

# Stop the background processes the app spawned for itself.
#
# The web process launches the background runner, task workers and mediainfo workers as
# detached children through App\Core\Process\DetachedProcess, so a request never waits on
# them. They are not in the server's process tree, so stopping the server does not reach
# them and `taskkill /T` has nothing to walk. systemd kills the whole cgroup on Linux, and
# this is the Windows equivalent.
#
# It matters most for a leftover background runner, the process that fires schedules and
# watches the library. It holds its lease, so the next app start finds one already running
# and stands down with "Another background runner holds the lease - exiting", and the
# surviving process goes on serving the deployment with the code it started with. Nothing
# looks broken and deploys stop taking effect.
#
# The match is on the app root inside the command line rather than on the image name.
# `php.exe` on a development host may be a running PHPUnit suite, and `frankenphp.exe` is
# both the server and, through `php-cli`, its own children. Only the script path
# distinguishes this app's processes from anyone else's.
function Stop-DetachedChildren {
    # Separators are not consistent in these command lines, and matching one spelling
    # matches nothing. The launchers build their script path in PHP as
    # `dirname(__DIR__, 3) . '/bin/task-worker.php'`, so the running task worker shows up as
    #     "...\path-translation-windows-ba8434/bin/task-worker.php"
    # with backslashes from the app root and then a forward slash before `bin`. A filter
    # built with Join-Path, all backslashes, found zero matches while the worker was
    # running. Both sides are normalized to one separator before comparing.
    $binPrefix = ($appRoot + '\bin\').Replace('/', '\')
    $processes = Get-ProcessCommandLines @('php.exe', 'frankenphp.exe')
    if ($null -eq $processes) {
        Write-Log 'could not enumerate processes; skipping detached-child cleanup'
        return
    }
    $victims = @($processes | Where-Object { $_.CommandLine -and $_.CommandLine.Replace('/', '\').Contains($binPrefix) })

    foreach ($victim in $victims) {
        Write-Log "stopping detached child (pid $($victim.ProcessId))"
        Stop-ProcessTree $victim
    }
}
