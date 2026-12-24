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
    of each icon it closed, and Setup runs this once the install finished. For each account it opens the
    tray's Startup shortcut in that person's session through a one-time task, as person-task.ps1 says,
    so the icon starts as it does at sign-in.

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
. (Join-Path $PSScriptRoot 'person-task.ps1')

function Get-TabularrTrayTaskName {
    param([string] $Sid)

    return 'Tabularr Tray Icon ' + $Sid
}

# Starts the icon in the person's session and returns one line for Setup's log.
function Start-TabularrTrayAgain {
    param([string] $Sid, [string] $Shortcut, [int] $Seconds)

    $account = Get-TabularrAccountName -Sid $Sid
    $task = Invoke-TabularrPersonTask -Name (Get-TabularrTrayTaskName -Sid $Sid) -Sid $Sid -Shortcut $Shortcut -Seconds $Seconds
    if ($task.Reason -ne '') {
        return "Could not start the tray icon of $account again: " + $task.Reason
    }
    if (-not $task.Ran) {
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
    $accounts = @(Get-TabularrAccountsInList -List $List -ExceptSession $ExceptSession)
    if ($accounts.Count -gt 0 -and -not (Test-Path -LiteralPath $Shortcut -PathType Leaf)) {
        $lines += "The tray icon's Startup shortcut $Shortcut is gone, so no tray icon was started again."
    } else {
        foreach ($sid in $accounts) {
            if (Test-TabularrSignedOut -List $List -Sid $sid) {
                $lines += (Get-TabularrAccountName -Sid $sid) + ' signed out after Setup closed the tray icon, so it was not started again.'
                continue
            }
            $lines += Start-TabularrTrayAgain -Sid $sid -Shortcut $Shortcut -Seconds $Seconds
        }
    }
    $lines
    if ($Report -ne '' -and $lines.Count -gt 0) {
        try { [System.IO.File]::WriteAllLines($Report, [string[]] $lines) } catch { }
    }
    exit 0
}
