<#
.SYNOPSIS
    Close the Tabularr icon in the notification area, in every session this account may reach.

.DESCRIPTION
    Used by the uninstaller, so an icon does not outlive the app it reports on, and by Setup when
    the icon is declined. It is safe to run by hand and safe to run when nothing is there. Setup
    closes the icons before an upgrade with its own copy of stop-install-processes.ps1, which
    holds the work.

    It is a script rather than a -Command one-liner in the .iss, so the caller's invocation is a
    plain -File with one quoted argument.

.PARAMETER AppRoot
    The install whose icons close. Defaults to the one this file is in.
#>
[CmdletBinding()]
param(
    [string] $AppRoot
)

$ErrorActionPreference = 'Continue'

if ([string]::IsNullOrWhiteSpace($AppRoot)) {
    $AppRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
}

. (Join-Path $PSScriptRoot 'stop-install-processes.ps1')

if ((Stop-TabularrTrayIcons -AppRoot $AppRoot -LogPrefix '[stop-tray]') -eq 0) {
    Write-Host '[stop-tray] no tray icon running'
}

exit 0
