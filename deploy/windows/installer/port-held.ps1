<#
.SYNOPSIS
    What Setup says when another program holds Tabularr's port, and what its Use Port button does.

.DESCRIPTION
    tabularr.iss runs this after post-install.ps1 exits 3, in an interactive install only, so a
    silent install shows nothing, changes nothing, and keeps its exit code and its log.

    -Action Describe writes the dialog to -Out, one line for each part, in the order Setup shows
    them. A line starts with what it is: p= a paragraph, offer= the paragraph about the Use Port
    button, config= the path of config.json, command= the PowerShell command that moves the
    firewall rules, free= the port the button offers, or 0 when it offers none, and own= 1 when
    Tabularr's own copy holds the port.

    The holder is Tabularr's own only when it runs from Tabularr's program folder or runs under
    Tabularr's service, because any program can be called frankenphp.exe. Every other holder is
    named by its full path and process ID.

    A port the button offers is one that no socket holds and that this script could bind on every
    IPv4 and IPv6 address with exclusive use, which also refuses a port Windows reserves for
    Hyper-V. The search starts at the next port up.

    -Action Switch moves Tabularr from -Port to -To. It checks again that -To is free, saves it in
    config.json through bin\provision.php, which writes the file as Tabularr does and keeps every
    other key, moves the firewall rules named Tabularr and Tabularr Server through
    deploy\windows\firewall-rule.ps1, as a run of Setup does, moves the Start menu
    shortcut that opens Tabularr in a browser, and starts Tabularr on the new port. When a step
    fails, every step before it is undone in the opposite order, so config.json and the firewall
    rules are both on the old port or both on the new one. -Out then names the step and the
    reason.

    The functions take what they ask of the machine as parameters where a test needs to stand in
    for it. tests\Unit\Deployment\PortHeldSetupScriptTest.php runs them.
#>
param(
    [ValidateSet('', 'Describe', 'Switch')] [string] $Action = '',
    [int] $Port = 0,
    [int] $To = 0,
    [string] $AppDir = '',
    [string] $DataDir = '',
    [ValidateSet('', 'service', 'desktop')] [string] $Shape = '',
    [string] $BrowserShortcut = '',
    [string] $Out = ''
)

$TabularrPortServiceName = 'tabularr'
$TabularrPortTaskName = 'Tabularr'
# How far above the held port the search for a free one goes.
$TabularrPortSearchSpan = 100

# Every process, by ID, with its name, its path, and the ID of the process that started it.
function Get-TabularrProcessTable {
    $table = @{}
    foreach ($process in @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue)) {
        $table[[int] $process.ProcessId] = [pscustomobject]@{
            Id     = [int] $process.ProcessId
            Name   = "$($process.Name)"
            Path   = "$($process.ExecutablePath)"
            Parent = [int] $process.ParentProcessId
        }
    }
    return $table
}

# The process ID of Tabularr's service, or 0 when it has none or does not run.
function Get-TabularrServiceProcessId {
    $service = Get-CimInstance Win32_Service -Filter "Name='$TabularrPortServiceName'" -ErrorAction SilentlyContinue
    if ($null -eq $service) {
        return 0
    }
    return [int] $service.ProcessId
}

# The IDs of the processes whose sockets listen on, or are bound to, $Port.
function Get-TabularrPortListenerIds([int] $Port) {
    $rows = @(Get-NetTCPConnection -LocalPort $Port -ErrorAction SilentlyContinue |
        Where-Object { "$($_.State)" -eq 'Listen' -or "$($_.State)" -eq 'Bound' })
    return @($rows | ForEach-Object { [int] $_.OwningProcess } | Sort-Object -Unique)
}

# Whether the process runs from Tabularr's program folder, or under Tabularr's service, which
# started it or one of the processes that started it.
function Test-TabularrOwnProcess {
    param(
        [Parameter(Mandatory = $true)] [int] $ProcessId,
        [Parameter(Mandatory = $true)] [hashtable] $Processes,
        [Parameter(Mandatory = $true)] [string] $AppDir,
        [int] $ServiceProcessId = 0
    )

    $process = $Processes[$ProcessId]
    if ($null -eq $process) {
        return $false
    }
    $folder = $AppDir.TrimEnd('\') + '\'
    if ($process.Path -ne '' -and $process.Path.StartsWith($folder, [StringComparison]::OrdinalIgnoreCase)) {
        return $true
    }
    if ($ServiceProcessId -le 0) {
        return $false
    }
    # A parent ID can name a process that ended and whose ID Windows gave to another, so the walk
    # stops at an ID it has seen and after a few steps.
    $seen = @{}
    $current = $process
    for ($step = 0; $step -lt 16 -and $null -ne $current; $step++) {
        if ($current.Id -eq $ServiceProcessId) {
            return $true
        }
        if ($seen.ContainsKey($current.Id) -or $current.Parent -le 0) {
            return $false
        }
        $seen[$current.Id] = $true
        $current = $Processes[$current.Parent]
    }
    return $false
}

# The programs that hold $Port, each with its ID, name, path, and whether it is Tabularr's own.
function Get-TabularrPortHolders {
    param(
        [Parameter(Mandatory = $true)] [AllowEmptyCollection()] [int[]] $ProcessIds,
        [Parameter(Mandatory = $true)] [hashtable] $Processes,
        [Parameter(Mandatory = $true)] [string] $AppDir,
        [int] $ServiceProcessId = 0
    )

    $holders = @()
    foreach ($id in $ProcessIds) {
        $process = $Processes[$id]
        $holders += [pscustomobject]@{
            Id   = $id
            Name = $(if ($null -ne $process) { $process.Name } else { '' })
            Path = $(if ($null -ne $process) { $process.Path } else { '' })
            Own  = (Test-TabularrOwnProcess -ProcessId $id -Processes $Processes -AppDir $AppDir -ServiceProcessId $ServiceProcessId)
        }
    }
    return $holders
}

# Whether no socket holds $Port and this process could bind it on every address with exclusive use.
# It binds without listening, because a program that listens on every interface makes Windows
# Firewall ask whether to allow it, and Setup would then show a question about Windows PowerShell.
function Test-TabularrPortFree([int] $Port) {
    if ($Port -lt 1 -or $Port -gt 65535) {
        return $false
    }
    if (@(Get-TabularrPortListenerIds $Port).Count -gt 0) {
        return $false
    }
    foreach ($address in @([System.Net.IPAddress]::Any, [System.Net.IPAddress]::IPv6Any)) {
        $socket = New-Object System.Net.Sockets.Socket $address.AddressFamily, ([System.Net.Sockets.SocketType]::Stream), ([System.Net.Sockets.ProtocolType]::Tcp)
        $socket.ExclusiveAddressUse = $true
        try {
            $socket.Bind((New-Object System.Net.IPEndPoint $address, $Port))
        } catch {
            return $false
        } finally {
            $socket.Close()
        }
    }
    return $true
}

# The first port above $From that $IsFree accepts, or 0 when none within the search span does.
function Find-TabularrFreePort {
    param(
        [Parameter(Mandatory = $true)] [int] $From,
        [scriptblock] $IsFree = { param([int] $candidate) Test-TabularrPortFree $candidate }
    )

    $last = [Math]::Min(65535, $From + $TabularrPortSearchSpan)
    for ($candidate = $From + 1; $candidate -le $last; $candidate++) {
        if (& $IsFree $candidate) {
            return $candidate
        }
    }
    return 0
}

# One holder as a sentence names it.
function Format-TabularrHolder($Holder) {
    if ($Holder.Id -eq 0) {
        return 'Windows itself, which reserves the port'
    }
    if ($Holder.Path -ne '') {
        return "$($Holder.Path), with the process ID $($Holder.Id)"
    }
    if ($Holder.Name -ne '') {
        return "$($Holder.Name), with the process ID $($Holder.Id), whose folder Windows did not say"
    }
    return "a program with the process ID $($Holder.Id), which Windows did not name"
}

# Names joined as a sentence lists them, with a comma before the last of three or more.
function Join-TabularrWords([string[]] $Words) {
    if ($Words.Count -le 1) {
        return ($Words -join '')
    }
    if ($Words.Count -eq 2) {
        return "$($Words[0]) and $($Words[1])"
    }
    return (($Words[0..($Words.Count - 2)] -join ', ') + ', and ' + $Words[-1])
}

# The command that moves the firewall rule named Tabularr to $Port, which an administrator runs in
# PowerShell. It is the command src\Core\Diagnostics\PortRole.php gives.
function Get-TabularrFirewallCommand([int] $Port) {
    return "Set-NetFirewallRule -DisplayName Tabularr -LocalPort $Port"
}

# The dialog's lines, as the description at the top of this file lists them.
function Get-TabularrPortHeldDialog {
    param(
        [Parameter(Mandatory = $true)] [int] $Port,
        [Parameter(Mandatory = $true)] [object[]] $Holders,
        [Parameter(Mandatory = $true)] [int] $FreePort,
        [Parameter(Mandatory = $true)] [string] $Shape,
        [Parameter(Mandatory = $true)] [string] $ConfigPath
    )

    $own = @($Holders | Where-Object { $_.Own })
    $lines = @()
    if ($own.Count -gt 0) {
        $names = @($own | ForEach-Object { Format-TabularrHolder $_ })
        $lines += "own=1"
        $lines += "free=0"
        $lines += "p=Another copy of Tabularr is using port $Port, so this one cannot start. That copy is $(Join-TabularrWords $names)."
        $lines += "p=To use that copy, open it at http://localhost:$Port/ in a browser."
        if ($Shape -eq 'service') {
            $then = 'Tabularr Server, which is waiting, then starts by itself.'
        } else {
            $then = 'Then open Tabularr from the Start menu.'
        }
        $lines += "p=To use this one instead, stop that copy first. Click Stop Server in the menu of its Tabularr icon in the notification area, or end the process in Task Manager. $then"
        return $lines
    }

    $names = @($Holders | ForEach-Object { Format-TabularrHolder $_ })
    if ($Holders.Count -eq 1) {
        $lines += "p=Another program is using port $Port, so Tabularr cannot start. The program is $($names[0])."
        $that = 'that program'
    } else {
        $lines += "p=Other programs are using port $Port, so Tabularr cannot start. They are $(Join-TabularrWords $names)."
        $that = 'those programs'
    }
    $lines += "own=0"
    $lines += "free=$FreePort"
    if ($Shape -eq 'service') {
        $lines += "p=You can close $that, and Tabularr Server, which is waiting, then starts by itself. Or you can give Tabularr another port."
    } else {
        $lines += "p=You can close $that and then open Tabularr from the Start menu, or you can give Tabularr another port."
    }

    $example = $FreePort
    if ($FreePort -gt 0) {
        $lines += "offer=Click Use Port $FreePort to give Tabularr port $FreePort, which is free now. Setup then saves the port in config.json, moves the Windows Firewall rule named Tabularr to it, and starts Tabularr."
    } elseif ($Port -lt 65535) {
        $example = $Port + 1
    } else {
        $example = $Port - 1
    }
    if ($Shape -eq 'service') {
        $after = 'Tabularr Server, which is waiting, starts on the new port within a few seconds.'
    } else {
        $after = 'Then open Tabularr from the Start menu.'
    }
    $lines += "p=To give Tabularr another port yourself, set ""server.port"" to a free port, such as $example, in the file below, and save it. $after If Windows does not let you save the file, open it in an editor that runs as an administrator."
    $lines += "config=$ConfigPath"
    $lines += "p=If other devices on your network use Tabularr, the Windows Firewall rule named Tabularr has to allow the new port too. Running Setup again moves it, or an administrator can run this command in PowerShell:"
    $lines += "command=$(Get-TabularrFirewallCommand $example)"
    return $lines
}

# Runs each step's Do in order. When one throws, the Undo of every step before it runs in the
# opposite order, and the answer names the step that failed, why, and whether every undo worked.
# Do and Undo each take their step, which carries what they need and what Do saw for Undo, because
# a closure bound with GetNewClosure would not see the functions of this script.
function Invoke-TabularrPortSwitch {
    param(
        [Parameter(Mandatory = $true)] [object[]] $Steps
    )

    $done = @()
    foreach ($step in $Steps) {
        try {
            & $step.Do $step | Out-Null
            $done += $step
        } catch {
            $reason = "$($_.Exception.Message)".Trim()
            $notUndone = @()
            for ($index = $done.Count - 1; $index -ge 0; $index--) {
                if ($null -eq $done[$index].Undo) {
                    continue
                }
                try {
                    & $done[$index].Undo $done[$index] | Out-Null
                } catch {
                    $notUndone += "$($done[$index].Name) ($("$($_.Exception.Message)".Trim()))"
                }
            }
            return [pscustomobject]@{ Ok = $false; Step = $step.Name; Reason = $reason; NotUndone = $notUndone }
        }
    }
    return [pscustomobject]@{ Ok = $true; Step = ''; Reason = ''; NotUndone = @() }
}

# The bytes of a file, or $null when it does not exist, and the undo that puts it back as it was.
function Save-TabularrFileState([string] $Path) {
    if (Test-Path -LiteralPath $Path -PathType Leaf) {
        return , [System.IO.File]::ReadAllBytes($Path)
    }
    return $null
}

function Restore-TabularrFileState([string] $Path, $Bytes) {
    if ($null -eq $Bytes) {
        if (Test-Path -LiteralPath $Path -PathType Leaf) {
            Remove-Item -LiteralPath $Path -Force
        }
        return
    }
    [System.IO.File]::WriteAllBytes($Path, [byte[]] $Bytes)
}

# The step that saves $To as server.port in config.json through bin\provision.php. $Php is the
# program and its first arguments, such as frankenphp.exe php-cli. $PhpRc answers the folder of the
# php.ini PHP runs with, which the step puts in PHPRC for that one run, because the bundled PHP
# loads no extension without one and provisioning needs mbstring. Its undo puts back config.json
# and the record of a changed port that provision may write, byte for byte.
function New-TabularrConfigPortStep {
    param(
        [Parameter(Mandatory = $true)] [int] $To,
        [Parameter(Mandatory = $true)] [string] $DataDir,
        [Parameter(Mandatory = $true)] [string] $Provision,
        [Parameter(Mandatory = $true)] [string[]] $Php,
        [Parameter(Mandatory = $true)] [scriptblock] $PhpRc
    )

    return [pscustomobject]@{
        Name      = "save port $To in config.json"
        To        = $To
        DataDir   = $DataDir
        Provision = $Provision
        Php       = $Php
        PhpRc     = $PhpRc
        Files     = @((Join-Path $DataDir 'config.json'), (Join-Path $DataDir 'runtime\port-changed.json'))
        Saved     = @{}
        Do        = {
            param($step)
            foreach ($file in $step.Files) {
                $step.Saved[$file] = Save-TabularrFileState $file
            }
            $arguments = @()
            if ($step.Php.Count -gt 1) {
                $arguments = $step.Php[1..($step.Php.Count - 1)]
            }
            $iniDir = [string] (& $step.PhpRc | Select-Object -Last 1)
            $previous = $env:TABULARR_DATA_DIR
            $previousRc = $env:PHPRC
            $env:TABULARR_DATA_DIR = $step.DataDir
            $env:PHPRC = $iniDir
            try {
                $output = @(& $step.Php[0] @arguments $step.Provision "--port=$($step.To)" 2>&1)
                $code = $LASTEXITCODE
            } finally {
                $env:TABULARR_DATA_DIR = $previous
                $env:PHPRC = $previousRc
            }
            if ($code -ne 0) {
                throw (($output | ForEach-Object { "$_" }) -join ' ').Trim()
            }
        }
        Undo      = {
            param($step)
            foreach ($file in $step.Files) {
                Restore-TabularrFileState $file $step.Saved[$file]
            }
        }
    }
}

# The step that moves the firewall rules named Tabularr and Tabularr Server to $To through
# deploy\windows\firewall-rule.ps1, as a run of Setup does. A rule that is not there is not added,
# because a person who removed it, or a machine that forbids it, keeps that choice. Its undo moves
# each rule it moved back to the port that rule had.
function New-TabularrFirewallPortStep([int] $From, [int] $To, [string] $FirewallScript, [string] $Program) {
    return [pscustomobject]@{
        Name           = "move the Windows Firewall rule named Tabularr to port $To"
        From           = $From
        To             = $To
        FirewallScript = $FirewallScript
        Program        = $Program
        Moved          = @{}
        Do             = {
            param($step)
            . $step.FirewallScript
            if (@(Get-NetFirewallRule -DisplayName $TabularrFirewallRuleName -ErrorAction SilentlyContinue).Count -gt 0) {
                Set-TabularrFirewallRule -Port $step.To | Out-Null
                $step.Moved['port'] = $true
            }
            if (@(Get-NetFirewallRule -DisplayName $TabularrServerFirewallRuleName -ErrorAction SilentlyContinue).Count -gt 0) {
                Set-TabularrServerFirewallRule -Program $step.Program -Port $step.To | Out-Null
                $step.Moved['server'] = $true
            }
        }
        Undo           = {
            param($step)
            . $step.FirewallScript
            if ($step.Moved.ContainsKey('server')) {
                Set-TabularrServerFirewallRule -Program $step.Program -Port $step.From | Out-Null
            }
            if ($step.Moved.ContainsKey('port')) {
                Set-TabularrFirewallRule -Port $step.From | Out-Null
            }
        }
    }
}

# The step that points the Start menu shortcut that opens Tabularr in a browser at $To. Only the
# service shape has one, and a shortcut that is not there is left alone.
function New-TabularrShortcutPortStep([int] $From, [int] $To, [string] $Shortcut) {
    return [pscustomobject]@{
        Name     = "move the Start menu shortcut $([System.IO.Path]::GetFileNameWithoutExtension($Shortcut)) to port $To"
        From     = $From
        To       = $To
        Shortcut = $Shortcut
        Saved    = @{}
        Do       = {
            param($step)
            if ($step.Shortcut -eq '' -or -not (Test-Path -LiteralPath $step.Shortcut -PathType Leaf)) {
                return
            }
            $step.Saved['bytes'] = Save-TabularrFileState $step.Shortcut
            $text = [System.IO.File]::ReadAllText($step.Shortcut)
            $moved = $text -replace "(?m)^URL=http://localhost:$($step.From)/", "URL=http://localhost:$($step.To)/"
            [System.IO.File]::WriteAllText($step.Shortcut, $moved, [System.Text.Encoding]::ASCII)
        }
        Undo     = {
            param($step)
            if ($step.Saved.ContainsKey('bytes')) {
                Restore-TabularrFileState $step.Shortcut $step.Saved['bytes']
            }
        }
    }
}

# Whether anything answers HTTP on 127.0.0.1:$Port within $Seconds. Any status counts, because
# Tabularr answers a request without a sign-in with a redirect, which Windows PowerShell reports as
# an error that is silenced here, while a port nothing listens on throws.
function Wait-TabularrAnswer([int] $Port, [int] $Seconds) {
    $deadline = (Get-Date).AddSeconds($Seconds)
    while ((Get-Date) -lt $deadline) {
        try {
            Invoke-WebRequest -Uri "http://127.0.0.1:$Port/" -UseBasicParsing -TimeoutSec 5 -MaximumRedirection 0 -ErrorAction SilentlyContinue | Out-Null
            return $true
        } catch {
            if ($_.Exception.Response) {
                return $true
            }
        }
        Start-Sleep -Seconds 1
    }
    return $false
}

# The step that starts Tabularr on $To and waits until it answers there. The service's supervisor,
# which waits for the held port, reads server.port every second and starts on the new one, and a
# stopped service is started. The Desktop shape starts its task.
function New-TabularrStartStep([int] $To, [string] $Shape) {
    return [pscustomobject]@{
        Name  = "start Tabularr on port $To"
        To    = $To
        Shape = $Shape
        Do    = {
            param($step)
            if ($step.Shape -eq 'service') {
                $service = Get-Service -Name $TabularrPortServiceName -ErrorAction Stop
                if ("$($service.Status)" -ne 'Running') {
                    Start-Service -Name $TabularrPortServiceName -ErrorAction Stop
                }
            } else {
                Start-ScheduledTask -TaskName $TabularrPortTaskName -ErrorAction Stop
            }
            if (-not (Wait-TabularrAnswer $step.To 60)) {
                throw "nothing answered on port $($step.To) within a minute, and what Tabularr said is in the logs folder of its data folder"
            }
        }
        Undo  = {
            param($step)
            # A server that started after the wait ended runs on the new port, so it is stopped, and
            # the service waits again on the old port that config.json names once more.
            if ($step.Shape -eq 'service') {
                Restart-Service -Name $TabularrPortServiceName -Force -ErrorAction Stop
            } else {
                Stop-ScheduledTask -TaskName $TabularrPortTaskName -ErrorAction Stop
            }
        }
    }
}

# What the dialog says about a switch that failed.
function Format-TabularrSwitchFailure($Result, [int] $From) {
    $text = "Setup could not $($Result.Step)"
    if ($Result.Reason -ne '') {
        $text += ", because $($Result.Reason.TrimEnd('.'))"
    }
    $text += '.'
    if ($Result.NotUndone.Count -eq 0) {
        $text += " Tabularr still uses port $From, and config.json and the firewall rule named Tabularr are as they were."
    } else {
        $text += " Setup also could not undo the step to $(Join-TabularrWords $Result.NotUndone), so check config.json and the firewall rules named Tabularr and Tabularr Server before you start Tabularr."
    }
    return $text
}

if ($Action -eq 'Describe') {
    $processes = Get-TabularrProcessTable
    $holders = @(Get-TabularrPortHolders -ProcessIds @(Get-TabularrPortListenerIds $Port) -Processes $processes `
            -AppDir $AppDir -ServiceProcessId (Get-TabularrServiceProcessId))
    if ($holders.Count -eq 0) {
        # The port came free since post-install.ps1 looked, which the dialog cannot describe.
        Set-Content -LiteralPath $Out -Value @('free=0', 'own=0') -Encoding UTF8
        exit 4
    }
    $free = 0
    if (@($holders | Where-Object { $_.Own }).Count -eq 0) {
        $free = Find-TabularrFreePort -From $Port
    }
    $dialog = Get-TabularrPortHeldDialog -Port $Port -Holders $holders -FreePort $free -Shape $Shape -ConfigPath (Join-Path $DataDir 'config.json')
    Set-Content -LiteralPath $Out -Value $dialog -Encoding UTF8
    exit 0
}

if ($Action -eq 'Switch') {
    $frankenPhp = Join-Path $AppDir 'runtime\frankenphp\frankenphp.exe'
    $steps = @(
        [pscustomobject]@{
            Name = "use port $To, because another program took it since Setup looked"
            To   = $To
            Do   = { param($step) if (-not (Test-TabularrPortFree $step.To)) { throw '' } }
            Undo = $null
        },
        (New-TabularrConfigPortStep -To $To -DataDir $DataDir -Provision (Join-Path $AppDir 'bin\provision.php') -Php @($frankenPhp, 'php-cli') -PhpRc {
            . (Join-Path $AppDir 'deploy\render-php-ini.ps1')
            Initialize-TabularrPhpIni -FrankenPhpExe $frankenPhp -DataDir $DataDir -AppRoot $AppDir 6>$null
        }),
        (New-TabularrFirewallPortStep $Port $To (Join-Path $AppDir 'deploy\windows\firewall-rule.ps1') $frankenPhp),
        (New-TabularrShortcutPortStep $Port $To $BrowserShortcut),
        (New-TabularrStartStep $To $Shape)
    )
    $result = Invoke-TabularrPortSwitch -Steps $steps
    if ($result.Ok) {
        Set-Content -LiteralPath $Out -Value @('result=ok', "port=$To") -Encoding UTF8
        exit 0
    }
    $lines = @('result=failed', "step=$($result.Step)", "failure=$(Format-TabularrSwitchFailure $result $Port)")
    if ($result.Step -like 'use port *') {
        $lines += 'taken=1'
    }
    Set-Content -LiteralPath $Out -Value $lines -Encoding UTF8
    exit 1
}
