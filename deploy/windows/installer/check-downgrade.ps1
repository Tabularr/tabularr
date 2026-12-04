<#
.SYNOPSIS
    Runs the data compatibility check using the installed PHP runtime before files move.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)] [string] $AppDir,
    [Parameter(Mandatory = $true)] [string] $DataDir,
    [Parameter(Mandatory = $true)] [string] $Checker,
    [Parameter(Mandatory = $true)] [int] $TargetDatabaseSchema,
    [Parameter(Mandatory = $true)] [int] $TargetMinimumDatabaseSchema,
    [Parameter(Mandatory = $true)] [int] $TargetConfigSchema,
    [Parameter(Mandatory = $true)] [string] $TargetVersion,
    [Parameter(Mandatory = $true)] [string] $Report
)

$ErrorActionPreference = 'Stop'
try {
    $frankenPhp = Join-Path $AppDir 'runtime\frankenphp\frankenphp.exe'
    $phpIni = Join-Path $DataDir 'runtime\php\php.ini'
    if (-not (Test-Path -LiteralPath $frankenPhp) -or -not (Test-Path -LiteralPath $phpIni)) {
        throw 'The installed PHP runtime or php.ini is missing.'
    }

    $env:PHPRC = Split-Path -Parent $phpIni
    $result = @(& $frankenPhp php-cli $Checker $DataDir $TargetDatabaseSchema $TargetMinimumDatabaseSchema $TargetConfigSchema $TargetVersion)
    $code = $LASTEXITCODE
    if (-not $code) { $code = 0 }
    Set-Content -LiteralPath $Report -Value ($result -join [Environment]::NewLine) -Encoding UTF8
    exit $code
} catch {
    Set-Content -LiteralPath $Report -Value "Cannot check this installation before downgrading: $($_.Exception.Message)" -Encoding UTF8
    exit 2
}
