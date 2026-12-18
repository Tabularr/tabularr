<#
.SYNOPSIS
    Writes each library path the data root names to a report, one per line.

.DESCRIPTION
    Each line is the library's name, a tab, then the path as Tabularr stores it. Setup reads the
    report to warn before it switches to the Windows service, and service-reach.iss decides which
    of the paths the service cannot open.

    The paths come from libraries-and-connections.json, the copy of the libraries and the
    connections that Tabularr writes beside config.json after every change, or from config.json
    while there is no copy yet, as after a version that kept the libraries in config.json.

    A data root with neither file writes an empty report and exits 0, because a fresh install
    has no libraries. A file that cannot be read exits 2 with an empty report, and Setup then
    warns about nothing rather than stopping the install.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)] [string] $DataDir,
    [Parameter(Mandatory = $true)] [string] $Report
)

$ErrorActionPreference = 'Stop'

# As in startup-issue.ps1, which this script runs without. The app replaces config.json by a
# rename, which refuses for a moment every reader that does not share deletion.
function Read-SharedText([string] $Path) {
    $stream = [System.IO.File]::Open($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
    try {
        return (New-Object System.IO.StreamReader $stream).ReadToEnd()
    } finally {
        $stream.Dispose()
    }
}

# The file that names the libraries: the copy Tabularr writes beside config.json after every change
# of a library, or config.json itself while no copy is there yet, as after a version that kept the
# libraries in config.json, until the first start of the update moves them.
function Get-TabularrLibrariesFile([string] $DataDir) {
    $copy = Join-Path $DataDir 'libraries-and-connections.json'
    if (Test-Path -LiteralPath $copy) { return $copy }
    return Join-Path $DataDir 'config.json'
}

$lines = New-Object System.Collections.Generic.List[string]
$code = 0
try {
    $librariesPath = Get-TabularrLibrariesFile $DataDir
    if (Test-Path -LiteralPath $librariesPath) {
        $config = Read-SharedText $librariesPath | ConvertFrom-Json
        foreach ($library in @($config.libraries)) {
            if ($null -eq $library) { continue }
            $name = [string]$library.name
            if ($name.Trim() -eq '') { $name = [string]$library.id }
            foreach ($entry in @($library.paths)) {
                if ($null -eq $entry) { continue }
                $path = ([string]$entry.path).Trim()
                if ($path -ne '') { $lines.Add($name.Trim() + "`t" + $path) }
            }
        }
    }
} catch {
    $lines.Clear()
    $code = 2
}

# UTF-8 with a byte order mark, which is what Windows PowerShell's UTF8 writes and what
# LoadStringsFromFile needs to read a name outside the ANSI codepage.
Set-Content -LiteralPath $Report -Value $lines.ToArray() -Encoding UTF8
exit $code
