<#
.SYNOPSIS
    Opens a shortcut in the session of a person who is signed in, with that person's own rights.

.DESCRIPTION
    Dot-sourced by start-tray-again.ps1 and open-windows-again.ps1, which bring back after Setup what
    its sweep closed. A Setup in session 0 cannot start a program in a person's session, and a Setup in
    one person's session runs with administrator rights and reaches no other session. Task Scheduler runs
    a task of a signed-in person in that person's session with their own rights, and registering one for
    another account needs no password. So this registers a one-time scheduled task of the account, as the
    Desktop shape's update does with its 'Tabularr Update' task.

    The task opens the shortcut through explorer.exe, as Setup's finish page does, so the program starts
    from the person's desktop, without a console window, and the task ends at once. This removes the task
    once it ran. A task left behind, by a Setup ended halfway, runs once two minutes later and Windows then
    deletes it, because its one run time has passed.

    An account signed in to two sessions gets one task, which Windows runs in one of them.
#>

# The accounts a list of the sweep names, each once, in the order of the list. A line that is not a
# session and a security identifier is left out, and so are session 0, where no person signs in, and
# $ExceptSession.
function Get-TabularrAccountsInList {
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

# Whether the account signed out since the sweep wrote its list. Windows runs no task of a person who is not
# signed in, so waiting for one would hold up everybody after it. No session the list gives the account
# runs a program any more then, and no desktop of the account runs in another one. Uses
# Get-TabularrProcessSid of stop-install-processes.ps1, which both callers dot-source.
function Test-TabularrSignedOut {
    param([string] $List, [string] $Sid)

    $running = @(Get-Process | ForEach-Object { [string] $_.SessionId } | Sort-Object -Unique)
    foreach ($line in [System.IO.File]::ReadAllLines($List)) {
        $session, $account = $line -split "`t", 2
        if ($account -eq $Sid -and $running -contains $session) {
            return $false
        }
    }
    $desktops = @(Get-CimInstance Win32_Process -Filter "Name='explorer.exe'" -ErrorAction SilentlyContinue |
        Where-Object { (Get-TabularrProcessSid -Process $_) -eq $Sid })
    return $desktops.Count -eq 0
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
function New-TabularrPersonTask {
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

# Registers the task, starts it, waits until it ran, and removes it. Returns whether it ran, and
# Windows' reason when it could not be registered or started.
function Invoke-TabularrPersonTask {
    param([string] $Name, [string] $Sid, [string] $Shortcut, [int] $Seconds)

    try {
        $task = New-TabularrPersonTask -Sid $Sid -Shortcut $Shortcut
        Register-ScheduledTask -TaskName $Name -TaskPath '\' -Action $task.Action -Principal $task.Principal `
            -Settings $task.Settings -Trigger $task.Trigger -Force -ErrorAction Stop | Out-Null
        Start-ScheduledTask -TaskName $Name -TaskPath '\' -ErrorAction Stop
    } catch {
        Unregister-ScheduledTask -TaskName $Name -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue
        return @{ Ran = $false; Reason = $_.Exception.Message }
    }

    # A task that ran has a last run time and is no longer running. 267011 is Task Scheduler's "has not
    # run yet", which stays when the person signed out after Test-TabularrSignedOut looked.
    $deadline = (Get-Date).AddSeconds($Seconds)
    $ran = $false
    while ((Get-Date) -lt $deadline) {
        Start-Sleep -Milliseconds 500
        $info = Get-ScheduledTaskInfo -TaskName $Name -TaskPath '\' -ErrorAction SilentlyContinue
        $state = (Get-ScheduledTask -TaskName $Name -TaskPath '\' -ErrorAction SilentlyContinue).State
        if ($null -ne $info -and $info.LastTaskResult -ne 267011 -and [string]$state -ne 'Running') {
            $ran = $true
            break
        }
    }
    Unregister-ScheduledTask -TaskName $Name -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue
    return @{ Ran = $ran; Reason = '' }
}
