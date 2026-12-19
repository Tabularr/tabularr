<#
.SYNOPSIS
    Starts the Tabularr tray icon again for each person whose icon Setup closed, in that person's own
    session.

.DESCRIPTION
    Setup closes the tray icon of every signed-in person before it replaces the files, because each
    icon runs the old version's code. A Setup that runs in session 0 cannot start a program in a
    person's session, and that is where the Windows service on Local System runs its own update and
    where a management tool runs a silent install, so every icon stayed closed until its person signed
    in again. A Setup in one person's session starts the icon again only there, and only from its
    finish page or after an update Tabularr started.

    So Setup's sweep, stop-install-processes.ps1 with -ClosedList, writes the session and the account
    of each icon it closed, and Setup runs this once the install finished. For each account it
    registers a one-time scheduled task of that account, as the Desktop shape's update does with its
    'Tabularr Update' task, because Task Scheduler runs a task of a signed-in person in that person's
    session with their own rights, and registering one for another account needs no password. The task
    opens the tray's Startup shortcut through explorer.exe, as the finish page's entry does, so the icon
    starts as it does at sign-in, without a console window, and the task ends at once. This removes the
    task once it ran. A task left behind, by a Setup ended halfway, runs once two minutes later and
    Windows then deletes it, because its one run time has passed.

    An account signed in to two sessions gets one task, which Windows runs in one of them.

    Dot-sourced without -List, it only defines its functions.

.PARAMETER List
    The file the sweep wrote: one line for each icon closed, its session, a tab, and its account's
    security identifier.

.PARAMETER Shortcut
    The tray icon's Startup shortcut, which the task opens.

.PARAMETER ExceptSession
    Setup's own session, when another of Setup's entries starts the icon there, else -1.

.PARAMETER Report
    The file this writes one line to for each account, for Setup's log.

.PARAMETER Seconds
    How long to wait for each task to run before it is removed.
#>
[CmdletBinding()]
param(
    [string] $List = '',
    [string] $Shortcut = '',
    [int] $ExceptSession = -1,
    [string] $Report = '',
    [int] $Seconds = 30
)

$ErrorActionPreference = 'Continue'

$AppRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
. (Join-Path $PSScriptRoot 'stop-install-processes.ps1')

# The accounts to start the icon again for, each once, in the order of the list. A line that is not a
# session and a security identifier is left out, and so is session 0, where no person signs in.
function Get-TabularrTrayAccountsToStart {
    param([string] $List, [int] $ExceptSession = -1)

    $accounts = New-Object System.Collections.Generic.List[string]
    if (-not (Test-Path -LiteralPath $List -PathType Leaf)) {
        return $accounts.ToArray()
    }
    foreach ($line in [System.IO.File]::ReadAllLines($List)) {
        if ($line -notmatch '^(\d+)\t(S-1-\d+(?:-\d+)+)$') {
            continue
        }
        $session = [int] $Matches[1]
        $sid = $Matches[2]
        if ($session -eq 0 -or $session -eq $ExceptSession -or $accounts.Contains($sid)) {
            continue
        }
        $accounts.Add($sid)
    }
    return $accounts.ToArray()
}

function Get-TabularrTrayTaskName {
    param([string] $Sid)

    return 'Tabularr Tray Icon ' + $Sid
}

# The account's name, such as WIN11-LAB\pat, which Task Scheduler shows, or the security identifier
# when Windows cannot name it.
function Get-TabularrAccountName {
    param([string] $Sid)

    try {
        return (New-Object System.Security.Principal.SecurityIdentifier $Sid).Translate([System.Security.Principal.NTAccount]).Value
    } catch {
        return $Sid
    }
}

# The task's parts: it runs as the person, only while they are signed in, without administrator
# rights, and has one run time two minutes ahead, after which Windows deletes it.
function New-TabularrTrayTask {
    param([string] $Sid, [string] $Shortcut)

    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2)
    $trigger.EndBoundary = (Get-Date).AddMinutes(3).ToString('s')
    return @{
        Action    = New-ScheduledTaskAction -Execute 'explorer.exe' -Argument ('"' + $Shortcut + '"')
        Principal = New-ScheduledTaskPrincipal -UserId (Get-TabularrAccountName -Sid $Sid) -LogonType Interactive -RunLevel Limited
        Settings  = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
            -ExecutionTimeLimit (New-TimeSpan -Minutes 1) -DeleteExpiredTaskAfter (New-TimeSpan -Seconds 0)
        Trigger   = $trigger
    }
}

# Registers the task, starts it, waits until it ran, and removes it. Returns one line for Setup's log.
function Start-TabularrTrayAgain {
    param([string] $Sid, [string] $Shortcut, [int] $Seconds)

    $name = Get-TabularrTrayTaskName -Sid $Sid
    $account = Get-TabularrAccountName -Sid $Sid
    try {
        $task = New-TabularrTrayTask -Sid $Sid -Shortcut $Shortcut
        Register-ScheduledTask -TaskName $name -TaskPath '\' -Action $task.Action -Principal $task.Principal `
            -Settings $task.Settings -Trigger $task.Trigger -Force -ErrorAction Stop | Out-Null
        Start-ScheduledTask -TaskName $name -TaskPath '\' -ErrorAction Stop
    } catch {
        Unregister-ScheduledTask -TaskName $name -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue
        return "Could not start the tray icon of $account again: " + $_.Exception.Message
    }

    # A task that ran has a last run time and is no longer running. 267011 is Task Scheduler's "has not
    # run yet", which stays when the person signed out since Setup closed the icon.
    $deadline = (Get-Date).AddSeconds($Seconds)
    $info = $null
    $ran = $false
    while ((Get-Date) -lt $deadline) {
        Start-Sleep -Milliseconds 500
        $info = Get-ScheduledTaskInfo -TaskName $name -TaskPath '\' -ErrorAction SilentlyContinue
        $state = (Get-ScheduledTask -TaskName $name -TaskPath '\' -ErrorAction SilentlyContinue).State
        if ($null -ne $info -and $info.LastTaskResult -ne 267011 -and [string]$state -ne 'Running') {
            $ran = $true
            break
        }
    }
    Unregister-ScheduledTask -TaskName $name -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue
    if (-not $ran) {
        return "The tray icon of $account did not start again within $Seconds seconds, which happens when $account signed out after Setup closed it."
    }

    # explorer.exe hands the shortcut to the person's running desktop and ends with code 1, so the
    # icon itself is what says the start worked.
    $iconDeadline = (Get-Date).AddSeconds(10)
    while ((Get-Date) -lt $iconDeadline) {
        if (@(Get-TabularrTrayIcons -AppRoot $AppRoot | Where-Object { $_.Sid -eq $Sid }).Count -gt 0) {
            return "Started the tray icon of $account again."
        }
        Start-Sleep -Milliseconds 500
    }
    return "The task that starts the tray icon of $account ran, but no tray icon of $account started within 10 seconds."
}

if ($List -ne '') {
    $lines = @()
    $accounts = @(Get-TabularrTrayAccountsToStart -List $List -ExceptSession $ExceptSession)
    if ($accounts.Count -gt 0 -and -not (Test-Path -LiteralPath $Shortcut -PathType Leaf)) {
        $lines += "The tray icon's Startup shortcut $Shortcut is gone, so no tray icon was started again."
    } else {
        foreach ($sid in $accounts) {
            $lines += Start-TabularrTrayAgain -Sid $sid -Shortcut $Shortcut -Seconds $Seconds
        }
    }
    $lines
    if ($Report -ne '' -and $lines.Count -gt 0) {
        try { [System.IO.File]::WriteAllLines($Report, [string[]] $lines) } catch { }
    }
    exit 0
}
