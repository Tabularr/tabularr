<#
.SYNOPSIS
    Build, check, and withdraw from the package repositories, and manage their signing key.

.DESCRIPTION
    Each action runs a script of this folder inside the WSL distribution that builds the Linux
    packages, because the tools that sign and index packages are Linux tools. The paths given
    here are Windows paths.

.PARAMETER Action
    sign       Sign the .rpm of -Version in place, once, before tools/prepare-release.php reads it.
    build      Publish -Version, whose .deb and signed .rpm are in -Packages and in the release that
               tools/prepare-release.php wrote to -Release.
    withdraw   Take -Version out of both repositories.
    refresh    Rebuild the indexes from what is published, after a key change.
    check      Compare the web host with what was built.
    key-new, key-replace, key-retire, key-drop, key-keep, key-backup, key-check, key-restore, key-show
               The signing key. docs/PACKAGING.md "The signing key" says when each is used. Each
               of the first six writes the backup to -Backup. key-check opens the backup there,
               such as a second copy of it. Each that takes -Backup names the drive it is on, and
               asks before it goes on.
    key-publish
               Copy the public key files into deploy/repository/keys, to commit.

.EXAMPLE
    deploy\repository\repository.ps1 build -Version 0.1.0.12600~beta -Release <the release's folder>

.EXAMPLE
    deploy\repository\repository.ps1 key-new -Backup <the stick's letter>:\Tabularr
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory, Position = 0)]
    [ValidateSet('sign', 'build', 'withdraw', 'refresh', 'check', 'key-new', 'key-replace', 'key-retire', 'key-drop', 'key-keep', 'key-backup', 'key-check', 'key-restore', 'key-show', 'key-publish')]
    [string] $Action,
    [string] $Version,
    [string[]] $Packages,
    [string] $Release,
    [string[]] $Withdraw = @(),
    [string] $Output = (Join-Path $env:USERPROFILE 'TabularrRepository'),
    [string] $Backup,
    [string] $Fingerprint,
    [string] $KeyHome = '/root/.tabularr-signing',
    [string] $BaseUrl = 'https://packages.tabularr.com',
    [string] $Distro = 'Debian',
    [switch] $Full
)

$ErrorActionPreference = 'Stop'
. (Join-Path (Split-Path -Parent $PSScriptRoot) 'release-signing\backup-drive.ps1')

function ConvertTo-LinuxPath([string] $path) {
    $linux = & wsl.exe -d $Distro -e wslpath -a "$path"
    if ($LASTEXITCODE -ne 0) { throw "Could not translate $path into a path inside $Distro." }
    return "$linux".Trim()
}

function Assert-Given([string] $value, [string] $name) {
    if ([string]::IsNullOrWhiteSpace($value)) { throw "$Action needs -$name." }
}

if ($Action -eq 'key-publish') {
    $keys = Join-Path $PSScriptRoot 'keys'
    if (-not (Test-Path $keys)) { New-Item -ItemType Directory -Path $keys | Out-Null }
    & wsl.exe -d $Distro -u root -e cp --no-preserve=mode "$KeyHome/public/tabularr.gpg" "$KeyHome/public/tabularr.asc" "$KeyHome/public/superseded.txt" (ConvertTo-LinuxPath $keys)
    if ($LASTEXITCODE -ne 0) { throw "Could not copy the public key files of $KeyHome." }
    Write-Host "Copied the public key files to $keys. Commit them before the next package build."
    exit 0
}

if ($Backup) { $Backup = Get-BackupParent $Backup 'tabularr-signing-key' }

$folder = ConvertTo-LinuxPath $PSScriptRoot
$backedUp = 'key-new', 'key-replace', 'key-retire', 'key-drop', 'key-keep', 'key-backup'
if ($Action -like 'key-*') {
    $command = @('bash', "$folder/make-key.sh", $Action.Substring(4), '--home', $KeyHome)
    switch ($Action) {
        { $_ -in 'key-retire', 'key-drop', 'key-keep' } {
            Assert-Given $Fingerprint 'Fingerprint'
            $command += ($Fingerprint -replace '\s', '')
        }
        { $_ -in $backedUp } {
            Assert-Given $Backup 'Backup'
            Confirm-BackupDrive $Backup
            $command += @('--backup', (ConvertTo-MountedPath $Backup))
        }
        { $_ -in 'key-check', 'key-restore' } {
            Assert-Given $Backup 'Backup'
            Confirm-BackupDrive $Backup -Reading
            # Windows reads the stick itself, so a letter that is another stick's shows here.
            if (-not (Test-Path -LiteralPath (Join-Path $Backup 'tabularr-signing-key\sign-with'))) { throw "There is no backup in $Backup." }
            $command += @('--from', ((ConvertTo-MountedPath $Backup -Reading) + '/tabularr-signing-key'))
        }
    }
} else {
    if ($Action -ne 'sign' -and -not (Test-Path $Output)) { New-Item -ItemType Directory -Path $Output | Out-Null }
    $outputLinux = if ($Action -ne 'sign') { ConvertTo-LinuxPath $Output }
    if ($Action -eq 'check') {
        $command = @('python3', "$folder/check_live.py", '--output', $outputLinux, '--base-url', $BaseUrl)
        if ($Full) { $command += '--full' }
    } else {
        $command = @('env', 'PYTHONDONTWRITEBYTECODE=1', 'python3', "$folder/build_repository.py", '--key-home', $KeyHome, '--base-url', $BaseUrl)
        $command += if ($Action -eq 'sign') { '--sign' } else { @('--output', $outputLinux) }
        if ($Action -eq 'withdraw') {
            Assert-Given $Version 'Version'
            $command += @('--withdraw', $Version)
        }
        foreach ($old in $Withdraw) { $command += @('--withdraw', $old) }
        if ($Action -eq 'build') {
            Assert-Given $Release 'Release'
            $command += @('--release', (ConvertTo-LinuxPath (Resolve-GivenPath $Release)))
        }
        if ($Action -in 'sign', 'build') {
            Assert-Given $Version 'Version'
            $command += @('--version', $Version)
            if (-not $Packages) {
                $deploy = Split-Path -Parent $PSScriptRoot
                $Packages = @((Join-Path $deploy 'debian\dist'), (Join-Path $deploy 'rpm\dist'))
            }
            foreach ($path in $Packages) { $command += @('--packages', (ConvertTo-LinuxPath $path)) }
        }
    }
}

& wsl.exe -d $Distro -u root -e @command
$exit = $LASTEXITCODE
if ($exit -eq 0 -and $Action -in $backedUp) {
    $written = Join-Path $Backup 'tabularr-signing-key'
    $listed = "$(& wsl.exe -d $Distro -u root -e cat "$KeyHome/sign-with")".Split() | Where-Object { $_ }
    foreach ($key in $listed) {
        if (-not (Test-Path (Join-Path $written "secret-$key.asc"))) { throw "The backup did not arrive in $written. Do not use this key before it has a backup." }
    }
    Write-Host "The backup is in $written"
}
exit $exit
