<#
.SYNOPSIS
    Starts the checked Setup of an update through Windows' administrator prompt.
.DESCRIPTION
    The in-app update of the Desktop shape runs this. That shape's server runs in the person's own
    session without an elevated token, and Windows refuses to start Setup, which needs one, with
    error 740. Starting it with the runas verb asks Windows for its administrator prompt instead, so the
    person answers Yes and Setup installs the update, as it does from the service, with the same
    /UPDATEOUTCOME= file, which src\Updates\UpdateInstaller.php reads. Here a person looks on, so Setup shows
    a small window with its progress, while the service's /VERYSILENT Setup runs where nobody could see one.

    The server runs inside TabularrRun.exe's job object, which ends every process in it when the
    job closes, and Setup ends TabularrRun.exe when it removes the scheduled task it replaces. An
    elevated process started from inside the job is in the job too, so a Setup started from here
    would end itself halfway, with the task already removed, measured on a Windows 11 lab guest.
    So the copy the server starts registers a one-time scheduled task of the signed-in person,
    'Tabularr Update', and starts it. Task Scheduler starts that copy outside the job, with
    -FromTask, and it removes the task, asks for the prompt, and starts Setup. The person's own
    task needs no administrator rights to register, and it runs in their session, where the
    prompt shows.

    The task starts its copy through TabularrRun.exe, which starts powershell.exe without a
    console, because powershell.exe started by itself shows its console for a moment before
    -WindowStyle Hidden hides it. It is a copy beside Setup, because Setup replaces the one in the
    program folder, which a running copy would hold, and ends every TabularrRun.exe there, whose job
    would end Setup with it. A program folder without one, as a build from a checkout may be,
    starts powershell.exe as before.

    When the person answers No, Setup never starts, so this writes the refusal into the outcome file
    in Setup's own form, 'refused' on the first line and the reason after it, and the Install Update
    task fails with that reason. The task's copy waits for Setup to end.
.PARAMETER Setup
    The Setup whose SHA-256 the app checked against the signed update feed.
.PARAMETER Log
    Setup's own log.
.PARAMETER Outcome
    The file Setup writes how far it came to.
.PARAMETER FromTask
    Given by the 'Tabularr Update' task, whose copy runs outside the server's job and starts Setup.
#>
param(
    [Parameter(Mandatory = $true)] [string] $Setup,
    [Parameter(Mandatory = $true)] [string] $Log,
    [Parameter(Mandatory = $true)] [string] $Outcome,
    [switch] $FromTask
)

$ErrorActionPreference = 'Stop'

# Written under another name first, so the app never reads half of it, as Setup writes its own.
function Write-TabularrUpdateRefusal([string] $Reason) {
    $partial = $Outcome + '.new'
    [System.IO.File]::WriteAllText($partial, "refused`r`n" + $Reason)
    Move-Item -LiteralPath $partial -Destination $Outcome -Force
}

$taskName = 'Tabularr Update'

if (-not $FromTask) {
    try {
        $self = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
        $argument = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "' + $PSCommandPath + '"' `
            + ' -Setup "' + $Setup + '" -Log "' + $Log + '" -Outcome "' + $Outcome + '" -FromTask'
        $launcher = 'powershell.exe'
        $runner = Join-Path $PSScriptRoot 'shell\TabularrRun.exe'
        if (Test-Path -LiteralPath $runner) {
            $launcher = Join-Path (Split-Path -Parent $Setup) 'TabularrRun.exe'
            Copy-Item -LiteralPath $runner -Destination $launcher -Force
        }
        $action = New-ScheduledTaskAction -Execute $launcher -Argument $argument
        $principal = New-ScheduledTaskPrincipal -UserId $self -LogonType Interactive -RunLevel Limited
        $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 2)
        Register-ScheduledTask -TaskName $taskName -TaskPath '\' -Action $action -Principal $principal -Settings $settings -Force | Out-Null
        Start-ScheduledTask -TaskName $taskName -TaskPath '\'
    } catch {
        Write-TabularrUpdateRefusal ('Windows did not let Tabularr start the installer: ' + $_.Exception.Message)
        exit 3
    }
    # The app reads this copy's end as Setup's, so it waits until Setup or the task's copy has
    # written how far it came, which Setup does before it stops the server. Half an hour is longer
    # than anyone leaves Windows' prompt open.
    $deadline = (Get-Date).AddMinutes(30)
    while (-not (Test-Path -LiteralPath $Outcome) -and (Get-Date) -lt $deadline) {
        Start-Sleep -Milliseconds 500
    }
    if (-not (Test-Path -LiteralPath $Outcome)) {
        Unregister-ScheduledTask -TaskName $taskName -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue
        Write-TabularrUpdateRefusal 'Windows did not start the installer within half an hour, so nothing was installed.'
        exit 3
    }
    exit 0
}

# The task has done its part once it started this copy, so nothing of it stays behind.
Unregister-ScheduledTask -TaskName $taskName -TaskPath '\' -Confirm:$false -ErrorAction SilentlyContinue

# /SILENT shows Setup's progress in the person's session and asks nothing, and /NOCANCEL leaves no way to stop it halfway.
$arguments = @('/SILENT', '/NOCANCEL', '/SUPPRESSMSGBOXES', '/NORESTART', ('/LOG="' + $Log + '"'), ('/UPDATEOUTCOME="' + $Outcome + '"'))
# Process.Start rather than Start-Process, because Windows PowerShell 5.1's Start-Process reports a
# No as an error that carries no code, and Process.Start's Win32Exception carries 1223.
$info = New-Object System.Diagnostics.ProcessStartInfo
$info.FileName = $Setup
$info.Arguments = $arguments -join ' '
$info.Verb = 'runas'
$info.UseShellExecute = $true
try {
    $process = [System.Diagnostics.Process]::Start($info)
} catch {
    # ERROR_CANCELLED, 1223, is the person's No, and also a prompt nobody answered, which Windows closes
    # by itself. Anything else is Windows' own reason.
    $code = $_.Exception.InnerException.NativeErrorCode
    if ($null -eq $code) { $code = $_.Exception.NativeErrorCode }
    if ($code -eq 1223) {
        Write-TabularrUpdateRefusal 'You did not allow the installer when Windows asked, so nothing was installed.'
    } else {
        Write-TabularrUpdateRefusal ('Windows did not start the installer: ' + $_.Exception.Message)
    }
    exit 3
}

$process.WaitForExit()
exit $process.ExitCode
