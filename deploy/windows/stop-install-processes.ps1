<#
.SYNOPSIS
    Stop every process belonging to one Tabularr install that a supervisor stop
    cannot reach.

.DESCRIPTION
    Dot-source this file to get Stop-TabularrInstallProcesses, and Stop-TabularrTrayIcons, which
    it runs first and stop-tray.ps1 runs alone. Setup runs its own copy with -StopIn, as a file
    with quoted arguments, because a path can have an apostrophe, which ends a text inside -Command.

    The app runs its background runner, task workers and mediainfo workers as detached
    children, outside the supervisor's process tree, as deploy\run-app.ps1 explains, so
    stopping the service or ending the scheduled task leaves them running with the app's
    executables mapped. That breaks the two flows that call this. An uninstall leaves
    stopped not meaning stopped, and an upgrade, which uninstalls first, finds {app} locked
    by its own leftover workers while the surviving background runner keeps its lease and
    keeps running old code after the new version starts.

    The supervisor itself is swept, and it goes first. deploy\run-app.ps1 relaunches a
    server that died on its own about five seconds later, so ending the server while the
    supervisor lives buys five seconds and then a brand new frankenphp.exe with {app}'s
    DLLs mapped. An upgrade that loses that race stops on Inno Setup's "DeleteFile failed;
    code 5" over runtime\frankenphp\pthreadVC3.dll, which is how this was found on
    2026-09-19. Ending the supervisor first removes the thing that would restart anything,
    and ending it with /T takes the server it started with it.

    The match is on the app root inside the command line rather than on the image name.
    php.exe on a development box may be a running PHPUnit suite, and frankenphp.exe is both
    the server and, through php-cli, its own children. Only the script path distinguishes
    this install's processes from everyone else's, which is also what keeps two side-by-side
    installs from killing each other.

    install-service.ps1 and install-logon-task.ps1 share it so the two cannot drift.
    Whichever mode is being removed, stopped means the same thing.

.PARAMETER StopIn
    The app root to stop everything in. Without it the file only defines its functions.

.PARAMETER IconsAlone
    With -StopIn, close the tray icons and nothing else.

.PARAMETER ClosedList
    With -IconsAlone, the file to write the session and the account of each icon closed to, one line
    each, which Setup hands to start-tray-again.ps1 once the install finished.

.PARAMETER WindowList
    With -StopIn, the file to add the session and the account of each open Tabularr window to, one line
    each, which Setup hands to open-windows-again.ps1 at its end. Setup gives it to both of its sweeps: the
    first closes the icons alone and runs before the installed scripts end the windows, and the last ends
    a window opened since.
#>
[CmdletBinding()]
param(
    [string] $StopIn = '',
    [switch] $IconsAlone,
    [string] $ClosedList = '',
    [string] $WindowList = ''
)

# The security identifier of a process's account, or '' when Windows does not say. The process still
# closes then, and only its start afterwards is lost.
function Get-TabularrProcessSid {
    param([Parameter(Mandatory = $true)] $Process)

    try {
        return [string] (Invoke-CimMethod -InputObject $Process -MethodName GetOwnerSid -ErrorAction Stop).Sid
    } catch {
        return ''
    }
}

# The icons of this install, in every session, each with the event that asks it to close, its
# session, and the security identifier of its account, which is '' when Windows does not say.
#
# The program is matched on its path, like the executables below. The tray was a script in
# powershell.exe up to the version that made it a program, and an upgrade meets that one, whose
# script is its whole identity. The path follows -File, because a command line that only mentions
# the script is somebody reading about it.
function Get-TabularrTrayIcons {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $AppRoot,
        [string] $LogPrefix = '[stop-install-processes]'
    )

    $program = (Join-Path $AppRoot 'deploy\windows\shell\TabularrTray.exe').Replace('/', '\')
    $script = '-File\s+"?' + [regex]::Escape((Join-Path $AppRoot 'deploy\windows\tabularr-tray.ps1').Replace('/', '\'))
    $icons = @()
    try {
        foreach ($process in @(Get-CimInstance Win32_Process -Filter "Name='TabularrTray.exe' OR Name='powershell.exe'" -ErrorAction Stop)) {
            $processId = [int] $process.ProcessId
            $icon = $null
            if ($process.Name -ieq 'TabularrTray.exe') {
                if ($process.ExecutablePath -and $process.ExecutablePath.Replace('/', '\') -ieq $program) {
                    $icon = @{ Id = $processId; ExitEvent = "Global\TabularrTrayIconExit-$processId" }
                }
            } elseif ($processId -ne $PID -and $process.CommandLine -and $process.CommandLine.Replace('/', '\') -match $script) {
                $icon = @{ Id = $processId; ExitEvent = "Local\TabularrTrayIconExit-$processId" }
            }
            if ($null -ne $icon) {
                $icon.SessionId = [int] $process.SessionId
                $icon.Sid = Get-TabularrProcessSid -Process $process
                $icons += $icon
            }
        }
    } catch {
        Write-Host "$LogPrefix could not enumerate the tray icons; one may stay"
    }
    return $icons
}

# Closes the icons of this install and returns how many there were.
#
# Each is asked to close first, through the event named after its process id, so it removes itself
# from the notification area. A process that is killed leaves a dead icon there until the mouse
# passes over it, which after an upgrade shows as a second icon. One that has not gone after five
# seconds, or that has no event, is killed.
#
# With -ClosedList it writes the session and the account of each icon to that file, so Setup can
# start each again once the install finished, which is the only time the list is written.
function Stop-TabularrTrayIcons {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $AppRoot,
        [string] $LogPrefix = '[stop-install-processes]',
        [string] $ClosedList = ''
    )

    $icons = @(Get-TabularrTrayIcons -AppRoot $AppRoot -LogPrefix $LogPrefix)
    if ($ClosedList -ne '' -and $icons.Count -gt 0) {
        try {
            [System.IO.File]::WriteAllLines($ClosedList, [string[]] @(Format-TabularrSessionLines -Closed $icons))
        } catch {
            Write-Host "$LogPrefix could not write the list of tray icons to start again"
        }
    }
    foreach ($icon in $icons) {
        $icon.Process = Get-Process -Id $icon.Id -ErrorAction SilentlyContinue
        $icon.Asked = $false
        $exitEvent = $null
        try {
            $exitEvent = [System.Threading.EventWaitHandle]::OpenExisting($icon.ExitEvent)
            $icon.Asked = $exitEvent.Set()
        } catch {
            # No event, or one this account may not set.
        } finally {
            if ($null -ne $exitEvent) { $exitEvent.Dispose() }
        }
    }
    foreach ($icon in $icons) {
        $gone = $null -eq $icon.Process
        if (-not $gone) {
            try {
                $gone = $icon.Process.WaitForExit($(if ($icon.Asked) { 5000 } else { 0 }))
            } catch {
                # A process this account may not wait for.
            }
        }
        if ($gone) {
            Write-Host "$LogPrefix closed tray icon (pid $($icon.Id))"
            continue
        }
        Write-Host "$LogPrefix stopping tray icon (pid $($icon.Id))"
        # Alone, because a browser or a window the icon opened can be its child, and neither closes
        # with it.
        Stop-OneTabularrProcess -ProcessId $icon.Id -Alone
    }
    return $icons.Count
}

# One line for each icon or window whose account is known: its session, a tab, and its account's
# security identifier.
function Format-TabularrSessionLines {
    param([object[]] $Closed)

    foreach ($one in $Closed) {
        if ($one.Sid) {
            "{0}`t{1}" -f $one.SessionId, $one.Sid
        }
    }
}

# The process of each open window of this install, in every session. One process holds all the windows
# of a person, and it ends with the last of them, so a process here is a person with a window open.
#
# ExecutablePath rather than CommandLine, because the window is started by a shortcut with no
# arguments, so its command line is its own quoted path, and comparing the property Windows resolved is
# exact where a substring search over a bare path is not. It is null for a process this user cannot
# open, which counts as another install's.
function Get-TabularrWindowProcesses {
    param([Parameter(Mandatory = $true)] [string] $AppRoot)

    $program = (Join-Path $AppRoot 'deploy\windows\shell\TabularrShell.exe').Replace('/', '\')
    return @(Get-CimInstance Win32_Process -Filter "Name='TabularrShell.exe'" -ErrorAction Stop |
        Where-Object { $_.ExecutablePath -and $_.ExecutablePath.Replace('/', '\') -ieq $program })
}

# Adds the session and the account of each open window to the list, each once.
function Add-TabularrOpenWindows {
    param(
        [Parameter(Mandatory = $true)] [string] $AppRoot,
        [Parameter(Mandatory = $true)] [string] $WindowList,
        [string] $LogPrefix = '[stop-install-processes]'
    )

    try {
        $windows = @(Get-TabularrWindowProcesses -AppRoot $AppRoot | ForEach-Object {
                @{ SessionId = [int] $_.SessionId; Sid = Get-TabularrProcessSid -Process $_ }
            })
        $known = @()
        if (Test-Path -LiteralPath $WindowList -PathType Leaf) {
            $known = @([System.IO.File]::ReadAllLines($WindowList))
        }
        $lines = @(@($known) + @(Format-TabularrSessionLines -Closed $windows) | Select-Object -Unique)
        if ($lines.Count -gt $known.Count) {
            [System.IO.File]::WriteAllLines($WindowList, [string[]] $lines)
        }
    } catch {
        Write-Host "$LogPrefix could not write the list of windows to open again"
    }
}

# Every process this install is running, split into the supervisors and everything else,
# because the order they are ended in decides whether anything comes back.
function Get-TabularrInstallProcesses {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $AppRoot,
        [string] $LogPrefix = '[stop-install-processes]'
    )

    # php.exe is matched on <app root>\bin\ alone. On a development checkout, anywhere
    # under the app root would also describe a running PHPUnit suite at vendor\bin\phpunit,
    # and killing that mid-run is how sources end up half-mutated. frankenphp.exe is matched
    # on the app root itself, because the server carries {app}\Caddyfile on its command line
    # and its php-cli workers carry {app}\bin\*.php, and nothing else runs this install's
    # frankenphp.
    #
    # Separators are normalized on both sides. The launchers build their script path in PHP
    # as `dirname(__DIR__, 3) . '/bin/task-worker.php'`, so a running worker shows up with
    # backslashes from the app root and a forward slash before `bin`, and a filter built with
    # Join-Path alone found nothing while the worker was running.
    $binNeedle = ($AppRoot + '\bin\').Replace('/', '\')
    $rootNeedle = $AppRoot.Replace('/', '\')

    # The supervisor is a plain powershell.exe, so its own name says nothing and the script
    # it was given is the whole identity. The needle is the full path to this install's
    # run-app.ps1, not the app root, because every caller of this function is itself a
    # powershell.exe running a script under {app}\deploy\windows, and the app root alone
    # would describe the process doing the sweeping. $PID is excluded for the same reason,
    # one check lower and one that no longer depends on where the callers happen to live.
    $supervisorNeedle = ($AppRoot + '\deploy\run-app.ps1').Replace('/', '\')

    $supervisors = @()
    $others = @()

    try {
        $supervisors = @(Get-CimInstance Win32_Process `
                -Filter "Name='powershell.exe' OR Name='pwsh.exe'" -ErrorAction Stop |
            Where-Object {
                if ($_.ProcessId -eq $PID) { return $false }
                if (-not $_.CommandLine) { return $false }
                return $_.CommandLine.Replace('/', '\').IndexOf(
                    $supervisorNeedle, [System.StringComparison]::OrdinalIgnoreCase) -ge 0
            })
    } catch {
        Write-Host "$LogPrefix could not enumerate supervisors; one may restart the server mid-install"
    }

    # Two of the compiled executables under deploy\windows\shell are swept here, matched on
    # their ExecutablePath under this install root rather than on their names. The third, the
    # tray icon, closes before them, in Stop-TabularrTrayIcons.
    #
    #   TabularrShell.exe  App mode's window. It holds a file inside {app}, so an upgrade
    #                          cannot replace the tree while it lives; and in App mode it is
    #                          the thing the user thinks of AS the app, so leaving a window
    #                          open over an uninstalled install is the worst version of
    #                          "stopped does not mean stopped".
    #   TabularrRun.exe    The scheduled task's action. Ending the task normally takes it
    #                          with it - it is the job object's root - but this function runs
    #                          precisely in the cases where that did not happen: a task that
    #                          was already unregistered, or one whose stop did not land.
    #
    # Neither is in the Win32_Process filter below, because that filter names the two PHP
    # images. They are a separate query, so a machine with neither costs one WMI call rather
    # than a malformed one.
    try {
        $others = @(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='frankenphp.exe'" -ErrorAction Stop |
            Where-Object {
                if (-not $_.CommandLine) { return $false }
                $line = $_.CommandLine.Replace('/', '\')
                if ($_.Name -ieq 'frankenphp.exe') {
                    return $line.IndexOf($rootNeedle, [System.StringComparison]::OrdinalIgnoreCase) -ge 0
                }
                return $line.IndexOf($binNeedle, [System.StringComparison]::OrdinalIgnoreCase) -ge 0
            })
    } catch {
        Write-Host "$LogPrefix could not enumerate processes; skipping leftover-process cleanup"
    }

    # ExecutablePath rather than CommandLine, because the shell is launched by a shortcut
    # with no arguments, so its command line is its own quoted path, and comparing the
    # property Windows resolved is exact where a substring search over a bare path is not. It
    # is null for a process this user cannot open, which counts as another install's.
    try {
        $others += @(Get-CimInstance Win32_Process `
                -Filter "Name='TabularrShell.exe' OR Name='TabularrRun.exe'" -ErrorAction Stop |
            Where-Object {
                $_.ExecutablePath -and
                $_.ExecutablePath.Replace('/', '\').StartsWith($rootNeedle, [System.StringComparison]::OrdinalIgnoreCase)
            })
    } catch {
        Write-Host "$LogPrefix could not enumerate this install's executables; a window may stay open"
    }

    return @{ Supervisors = $supervisors; Others = $others }
}

function Stop-TabularrInstallProcesses {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $AppRoot,
        [string] $LogPrefix = '[stop-install-processes]'
    )

    # Three passes, and the usual machine costs one. The list is re-read rather than reused
    # because a process ended here can start another: the background runner spawns task
    # workers, and a supervisor ended during its own Start-Process leaves behind a server
    # that no snapshot taken before the kill could name. The caller replaces files the
    # moment this returns, so a survivor has to be found here rather than by Inno Setup.
    for ($pass = 1; $pass -le 3; $pass++) {
        # First, because ending a window ends what it started, and an icon a window started would go
        # with it and stay on screen. On every pass, because a window that was still opening has
        # started its icon since the last one.
        Stop-TabularrTrayIcons -AppRoot $AppRoot -LogPrefix $LogPrefix | Out-Null

        $found = Get-TabularrInstallProcesses -AppRoot $AppRoot -LogPrefix $LogPrefix
        $victims = @($found.Supervisors) + @($found.Others)
        if ($victims.Count -eq 0) {
            return
        }

        foreach ($victim in $found.Supervisors) {
            Write-Host "$LogPrefix stopping the supervisor (pid $($victim.ProcessId)); it restarts the server otherwise"
            Stop-OneTabularrProcess -ProcessId $victim.ProcessId
        }

        foreach ($victim in $found.Others) {
            Write-Host "$LogPrefix stopping leftover process (pid $($victim.ProcessId))"
            Stop-OneTabularrProcess -ProcessId $victim.ProcessId
        }

        # Windows closes a killed process's handles as it tears it down, so a file stays
        # locked for a moment after taskkill returns. The next pass's enumeration is the
        # wait: a process that no longer appears no longer holds anything under {app}.
        Start-Sleep -Milliseconds 750
    }

    $left = Get-TabularrInstallProcesses -AppRoot $AppRoot -LogPrefix $LogPrefix
    $stubborn = @($left.Supervisors) + @($left.Others)
    if ($stubborn.Count -gt 0) {
        $pids = ($stubborn | ForEach-Object { $_.ProcessId }) -join ', '
        Write-Host "$LogPrefix these processes are still running from $AppRoot and hold its files: $pids"
    }
}

# One kill, through taskkill rather than Stop-Process, because /T reaches the tree a
# supervisor or a launcher started and Stop-Process does not. -Alone leaves that tree.
function Stop-OneTabularrProcess {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [int] $ProcessId,
        [switch] $Alone
    )

    # A supervisor's /T already took its server, so by the time the second list is walked
    # some of its entries name a process that is gone. Asking first keeps taskkill from
    # writing "process not found" to stderr for each one.
    if ($null -eq (Get-Process -Id $ProcessId -ErrorAction SilentlyContinue)) {
        return
    }

    # No 2>&1 on the native call, because PowerShell 5.1 wraps redirected native stderr
    # in ErrorRecords, which are terminating under 'Stop'. See deploy\run-app.ps1.
    $arguments = @('/PID', $ProcessId, '/F')
    if (-not $Alone) { $arguments += '/T' }
    try { & taskkill.exe @arguments | Out-Null } catch { }
}

if ($StopIn -ne '') {
    if ($WindowList -ne '') {
        Add-TabularrOpenWindows -AppRoot $StopIn -WindowList $WindowList
    }
    if ($IconsAlone) {
        Stop-TabularrTrayIcons -AppRoot $StopIn -ClosedList $ClosedList | Out-Null
    } else {
        Stop-TabularrInstallProcesses -AppRoot $StopIn
    }
}
