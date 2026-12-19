<#
.SYNOPSIS
    Starts the checked Setup of an update through Windows' administrator prompt.
.DESCRIPTION
    The in-app update of the Desktop shape runs this. That shape's server runs in the person's own
    session without an elevated token, and Windows refuses to start Setup, which needs one, with
    error 740. Start-Process -Verb RunAs asks Windows for its administrator prompt instead, so the
    person answers Yes and Setup installs the update, as it does from the service, with the same
    /VERYSILENT arguments and the same /UPDATEOUTCOME= file, which src\Updates\UpdateInstaller.php
    reads.

    When the person answers No, Setup never starts, so this writes the refusal into the outcome file
    in Setup's own form, 'refused' on the first line and the reason after it, and the Install Update
    task fails with that reason. It waits for Setup to end, so the task can tell a Setup that ended
    without an outcome from one that is still checking.
.PARAMETER Setup
    The Setup whose SHA-256 the app checked against the signed update feed.
.PARAMETER Log
    Setup's own log.
.PARAMETER Outcome
    The file Setup writes how far it came to.
#>
param(
    [Parameter(Mandatory = $true)] [string] $Setup,
    [Parameter(Mandatory = $true)] [string] $Log,
    [Parameter(Mandatory = $true)] [string] $Outcome
)

$ErrorActionPreference = 'Stop'

# Written under another name first, so the app never reads half of it, as Setup writes its own.
function Write-TabularrUpdateRefusal([string] $Reason) {
    $partial = $Outcome + '.new'
    [System.IO.File]::WriteAllText($partial, "refused`r`n" + $Reason)
    Move-Item -LiteralPath $partial -Destination $Outcome -Force
}

$arguments = @('/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', ('/LOG="' + $Log + '"'), ('/UPDATEOUTCOME="' + $Outcome + '"'))
try {
    $process = Start-Process -FilePath $Setup -ArgumentList $arguments -Verb RunAs -PassThru
} catch {
    # ERROR_CANCELLED, 1223, is the person's No. Anything else is Windows' own reason.
    $code = $_.Exception.InnerException.NativeErrorCode
    if ($null -eq $code) { $code = $_.Exception.NativeErrorCode }
    if ($code -eq 1223) {
        Write-TabularrUpdateRefusal 'You answered No when Windows asked to allow the installer, so nothing was installed.'
    } else {
        Write-TabularrUpdateRefusal ('Windows did not start the installer: ' + $_.Exception.Message)
    }
    exit 3
}

$process.WaitForExit()
exit $process.ExitCode
