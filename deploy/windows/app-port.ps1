<#
.SYNOPSIS
    Where the app answers on this machine: its port, and whether anything is listening.

.DESCRIPTION
    Dot-sourced by start-app.ps1, which runs in a user's session. The tray icon asks the same in
    C#, in shell\tray, and the window in Rust, and all three have to give one answer. Whether the
    port is held, and by what, is a more detailed question, which bin\check-port.php answers.

    Nothing here is elevated, nothing here writes, and nothing here throws.
#>

. (Join-Path $PSScriptRoot 'service-control.ps1')

# server.port for this installation, or 7676.
#
# config.json is usually not readable here, because post-install.ps1 restricts the data root
# to SYSTEM and Administrators, since it holds the Mercure signing keys and the login
# credential, and these scripts run as an ordinary user. The default is then the right
# answer, because 7676 is the number the installer opens in the firewall and puts on its
# finish page, so an unreadable config is not worth a complaint.
#
# In the Desktop shape the account has Modify on the data root, so the real value is read.
# The read is best effort in both.
function Get-TabularrPort {
    param(
        [string] $DataDir
    )

    $port = Read-TabularrPort -DataDir $DataDir
    if ($port -eq 0) { return 7676 }

    return $port
}

# The port as above, or 0 where this account cannot read config.json, so that 7676 is a guess.
function Read-TabularrPort {
    param(
        [string] $DataDir
    )

    if ([string]::IsNullOrWhiteSpace($DataDir)) {
        $DataDir = Join-Path $env:ProgramData 'Tabularr'
    }

    $configPath = Join-Path $DataDir 'config.json'
    try {
        # Deletion is shared, so that the app's rename of a saved config.json and this read never
        # refuse each other. Get-Content does not share it.
        $stream = [System.IO.File]::Open($configPath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
        try { $json = (New-Object System.IO.StreamReader $stream).ReadToEnd() } finally { $stream.Dispose() }
        $configured = (ConvertFrom-Json $json).global_config.'server.port'
        if ($configured -as [int]) { return [int] $configured }
        return 7676
    } catch {
        # Unreadable or malformed.
        return 0
    }
}

# Whether the Windows service is registered, also for an account that may not read it.
#
# Get-Service leaves out a service this account may not query, so it answers for one that is not
# there. The service manager refuses that account with access denied instead. It also refuses an
# account that may not ask it anything, and the registration's key tells the two apart, because
# every local account may read it.
function Test-TabularrServiceRegistered {
    param(
        [string] $ServiceName = 'tabularr'
    )

    $controller = $null
    try {
        Add-Type -AssemblyName System.ServiceProcess
        $controller = New-Object System.ServiceProcess.ServiceController $ServiceName
        # The method, because PowerShell answers $null for a property whose getter throws.
        $null = $controller.get_Status()
        return $true
    } catch {
        return (Test-TabularrAccessDenied $_.Exception) -and
            (Test-Path -LiteralPath "HKLM:\SYSTEM\CurrentControlSet\Services\$ServiceName")
    } finally {
        if ($null -ne $controller) {
            $controller.Dispose()
        }
    }
}

# Which install shape this machine has: 'service', 'desktop' or 'none'.
#
# It is answered by looking at the machine rather than by reading a marker written at
# install time. An install, an uninstall or a shape switch can happen underneath a tray icon
# or a shell started hours earlier, and a stale answer drives the wrong supervisor.
#
# The distinction is whether a Windows service runs the Server, which starts at boot,
# outlives every window and needs elevation to stop, or whether a per-user task the Desktop
# app starts on demand does. The service is asked about first, because a machine should
# never have both and the service is the thing that starts at boot.
#
# Whether the Server starts at sign-in is a per-user Startup shortcut the user toggles in
# Settings > Desktop rather than a trigger on the task. Nothing in this deployment asks
# about task triggers, and the task is registered without one.
function Get-TabularrInstallShape {
    param(
        [string] $ServiceName = 'tabularr',
        [string] $TaskName = 'Tabularr'
    )

    if (Test-TabularrServiceRegistered -ServiceName $ServiceName) {
        return 'service'
    }

    $task = $null
    try {
        $task = Get-ScheduledTask -TaskName $TaskName -ErrorAction Stop
    } catch {
        # Get-ScheduledTask throws when the task is absent rather than returning nothing,
        # which is not the shape the rest of this reads.
        return 'none'
    }

    if ($null -eq $task) {
        return 'none'
    }

    return 'desktop'
}

# Whether another account of this computer has the scheduled task, which Get-TabularrInstallShape
# answers as 'none'. Windows shows a task to the account it runs as and to administrators, and refuses
# any other account its registration, which tells the two apart. -Key is for the tests.
function Test-TabularrOfAnotherAccount {
    param(
        [string] $TaskName = 'Tabularr',
        [string] $Key = 'SOFTWARE\Microsoft\Windows NT\CurrentVersion\Schedule\TaskCache\Tree'
    )

    try {
        $opened = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey("$Key\$TaskName")
        if ($null -ne $opened) {
            $opened.Dispose()
        }
        return $false
    } catch {
        return $_.Exception.GetBaseException() -is [System.Security.SecurityException]
    }
}

# Does anything listen on that TCP port, on any address?
#
# True when the listener table cannot be read, because then only a connect can tell.
function Test-TabularrListening {
    param(
        [int] $Port
    )

    try {
        $listeners = [System.Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    } catch {
        return $true
    }
    foreach ($listener in $listeners) {
        if ($listener.Port -eq $Port) {
            return $true
        }
    }

    return $false
}

# Is Tabularr answering on that port?
#
# It connects rather than binds. A bind probe is worthless, because on Windows PHP binds a
# port that is demonstrably held, through SO_REUSEADDR, so asking whether it can bind
# answers yes about a port the real server owns. See App\Core\Diagnostics\PortListenerTable.
# The health response identifies the app, so a different server on the same port does not
# get opened as Tabularr. It is a 200 while the app serves and a 503 while it waits for a
# person, and either one opens the app, because the page then says what to do. A 503 throws.
# PowerShell 7 leaves its body in ErrorDetails, and Windows PowerShell 5.1 only in the
# response stream.
#
# A port with no listener is answered from the listener table, in a few milliseconds. Windows
# refuses a connect to it only after about two seconds of retries, so the request below spent
# its whole timeout there, measured at 1011 to 1063 ms, ahead of every start from sign-in.
function Test-TabularrAnswering {
    param(
        [int] $Port,
        [int] $TimeoutMilliseconds = 1000
    )

    if (-not (Test-TabularrListening -Port $Port)) {
        return $false
    }

    $seconds = [Math]::Max(1, [int][Math]::Ceiling($TimeoutMilliseconds / 1000))
    try {
        $body = (Invoke-WebRequest -Uri "http://127.0.0.1:$Port/api/health" `
            -TimeoutSec $seconds -UseBasicParsing -Proxy $null -ErrorAction Stop).Content
    } catch {
        $failed = $_.Exception.Response
        if ($null -eq $failed -or [int]$failed.StatusCode -ne 503) {
            return $false
        }
        if ($null -ne $_.ErrorDetails) {
            $body = $_.ErrorDetails.Message
        } else {
            try {
                $reader = New-Object System.IO.StreamReader($failed.GetResponseStream())
                try { $body = $reader.ReadToEnd() } finally { $reader.Dispose() }
            } catch {
                return $false
            }
        }
    }

    try {
        return ((ConvertFrom-Json -InputObject $body).service -eq 'tabularr')
    } catch {
        return $false
    }
}

# Whether an answer of /api/health says the app serves its pages. It answers 200 while it updates its
# database too, with 'running' as its status, and the page it shows then is the update's own, so only
# the status 'idle' counts.
function Test-TabularrHealthServesPages {
    param([int] $StatusCode, [string] $Content)

    if ($StatusCode -ne 200) {
        return $false
    }
    try {
        return [string] (ConvertFrom-Json -InputObject $Content -ErrorAction Stop).status -eq 'idle'
    } catch {
        return $false
    }
}
