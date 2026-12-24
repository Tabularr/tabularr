<#
.SYNOPSIS
    Opens Tabularr's window again for each person whose window Setup ended, in that person's own session.

.DESCRIPTION
    Setup ends every open Tabularr window before it replaces the files, because a window holds one of
    them. A person who clicked Install Update then sat before an empty desktop, and started Tabularr by
    hand. So Setup's sweep, stop-install-processes.ps1 with -WindowList, writes the session and the account
    of each window before anything ends it, and Setup runs this at its end, once the Server answers or
    did not start, in which case the window says why.

    For each account it opens a shortcut to TabularrShell.exe in that person's session through a one-time
    task, as person-task.ps1 says, so the window runs with the person's own rights. The shortcut passes
    --after-update=window, and desktop\src\open_windows.rs then opens each window on the page it showed.
    explorer.exe takes no arguments for the program it opens, so the shortcut carries them. This writes it
    into the program folder, which every person may read and only an administrator may change, and removes
    it afterwards. An [Icons] entry of Setup could not stay there, because the next Setup's
    retired-program-files.ps1 removes each file an earlier one installed that the payload does not hold.

    Dot-sourced without -List, it only defines its functions.

.PARAMETER List
    The file the sweep wrote: one line for each window, its session, a tab, and its account's security
    identifier.

.PARAMETER ExceptSession
    Setup's own session, when its finish page offers to open Tabularr there, else -1.

.PARAMETER Report
    The file this writes one line to for each account, for Setup's log.

.PARAMETER Seconds
    How long to wait for each task to run before it is removed.
#>
[CmdletBinding()]
param(
    [string] $List = '',
    [int] $ExceptSession = -1,
    [string] $Report = '',
    [int] $Seconds = 30
)

$ErrorActionPreference = 'Continue'

$AppRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
. (Join-Path $PSScriptRoot 'stop-install-processes.ps1')
. (Join-Path $PSScriptRoot 'person-task.ps1')
. (Join-Path $PSScriptRoot 'startup-shortcut.ps1')

function Get-TabularrWindowTaskName {
    param([string] $Sid)

    return 'Tabularr Window ' + $Sid
}

# Writes the shortcut and returns its path. It starts the window outside the program folder, as Setup's
# own shortcuts do, because Windows cannot remove a folder that a program works in.
function New-TabularrAfterUpdateShortcut {
    param([Parameter(Mandatory = $true)] [string] $AppRoot)

    $folder = Join-Path $AppRoot 'deploy\windows\shell'
    $shortcut = Join-Path $folder 'Tabularr After Update.lnk'
    Initialize-TabularrShortcutType
    [TabularrShortcuts.Link]::Write($shortcut, (Join-Path $folder 'TabularrShell.exe'), '--after-update=window', '%USERPROFILE%', 'Open Tabularr')
    return $shortcut
}

# Opens the window in the person's session and returns one line for Setup's log.
function Open-TabularrWindowAgain {
    param([string] $AppRoot, [string] $Sid, [string] $Shortcut, [int] $Seconds)

    $account = Get-TabularrAccountName -Sid $Sid
    $task = Invoke-TabularrPersonTask -Name (Get-TabularrWindowTaskName -Sid $Sid) -Sid $Sid -Shortcut $Shortcut -Seconds $Seconds
    if ($task.Reason -ne '') {
        return "Could not open the window of $account again: " + $task.Reason
    }
    if (-not $task.Ran) {
        return "The window of $account did not open again within $Seconds seconds, which happens when $account signed out after Setup closed it."
    }

    # explorer.exe hands the shortcut to the person's running desktop, so the window's own process is
    # what says the start worked.
    $deadline = (Get-Date).AddSeconds(20)
    while ((Get-Date) -lt $deadline) {
        $open = @(Get-TabularrWindowProcesses -AppRoot $AppRoot |
            Where-Object { (Get-TabularrProcessSid -Process $_) -eq $Sid })
        if ($open.Count -gt 0) {
            return "Opened the window of $account again."
        }
        Start-Sleep -Milliseconds 500
    }
    return "The task that opens the window of $account ran, but no window of $account opened within 20 seconds."
}

if ($List -ne '') {
    $lines = @()
    $accounts = @()
    foreach ($sid in Get-TabularrAccountsInList -List $List -ExceptSession $ExceptSession) {
        if (Test-TabularrSignedOut -List $List -Sid $sid) {
            $lines += (Get-TabularrAccountName -Sid $sid) + ' signed out after Setup closed the window, so it was not opened again.'
        } else {
            $accounts += $sid
        }
    }
    if ($accounts.Count -gt 0) {
        $shortcut = ''
        try {
            $shortcut = New-TabularrAfterUpdateShortcut -AppRoot $AppRoot
        } catch {
            $lines += 'Could not write the shortcut that opens the windows again: ' + $_.Exception.Message
        }
        if ($shortcut -ne '') {
            foreach ($sid in $accounts) {
                $lines += Open-TabularrWindowAgain -AppRoot $AppRoot -Sid $sid -Shortcut $shortcut -Seconds $Seconds
            }
            Remove-Item -LiteralPath $shortcut -Force -ErrorAction SilentlyContinue
        }
    }
    $lines
    if ($Report -ne '' -and $lines.Count -gt 0) {
        try { [System.IO.File]::WriteAllLines($Report, [string[]] $lines) } catch { }
    }
    exit 0
}
