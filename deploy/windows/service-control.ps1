<#
.SYNOPSIS
    Starts the Tabularr service from the signed-in user's own process.

.DESCRIPTION
    Dot-sourced by app-port.ps1 for start-app.ps1, which runs in a user's session. The tray icon
    starts and stops the service in C#, in shell\tray\Supervisor.cs, by the same rules.

    Setup grants the user who installs Tabularr the right to start, stop and query the
    service, so for that user these calls succeed unelevated and Windows shows no prompt. Any
    other account is refused with access denied, and the caller then relaunches elevated, which
    shows a UAC prompt. service-account.ps1 writes the grant, and docs/DESKTOP.md "Service
    control" says who holds it.

    Nothing here is elevated and nothing here throws.
#>

# Whether an exception, or one it wraps, is Windows refusing access.
function Test-TabularrAccessDenied([System.Exception] $exception) {
    for ($current = $exception; $null -ne $current; $current = $current.InnerException) {
        if ($current -is [System.ComponentModel.Win32Exception] -and $current.NativeErrorCode -eq 5) {
            return $true
        }
    }
    return $false
}

# Whether the service runs or is on its way up. One this account may not read answers false, and
# the start that follows reports the refusal.
function Test-TabularrServiceUp($controller) {
    try {
        return @('Running', 'StartPending', 'ContinuePending') -contains "$($controller.Status)"
    } catch {
        return $false
    }
}

# Asks the service to start and returns without waiting for it to get there.
#
# The answer is an object with Outcome and Message. Outcome is 'requested', 'denied' when this
# account holds no grant, or 'failed'. A service that runs already counts as requested, which
# Windows reports as error 1056.
#
# It reads the state first, because Windows refuses an account without the grant before it says that
# the service runs, and the caller would then ask for approval nothing needs.
function Start-TabularrService {
    param(
        [string] $ServiceName = 'tabularr'
    )

    $controller = $null
    try {
        Add-Type -AssemblyName System.ServiceProcess
        $controller = New-Object System.ServiceProcess.ServiceController $ServiceName
        if (-not (Test-TabularrServiceUp $controller)) {
            $controller.Start()
        }
        return [pscustomobject] @{ Outcome = 'requested'; Message = '' }
    } catch {
        $exception = $_.Exception
        if (Test-TabularrAccessDenied $exception) {
            return [pscustomobject] @{ Outcome = 'denied'; Message = $exception.Message }
        }
        for ($current = $exception; $null -ne $current; $current = $current.InnerException) {
            if ($current -is [System.ComponentModel.Win32Exception] -and $current.NativeErrorCode -eq 1056) {
                return [pscustomobject] @{ Outcome = 'requested'; Message = '' }
            }
        }
        return [pscustomobject] @{ Outcome = 'failed'; Message = $exception.Message }
    } finally {
        if ($null -ne $controller) {
            $controller.Dispose()
        }
    }
}
