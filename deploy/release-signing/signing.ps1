<#
.SYNOPSIS
    Make, replace, and check the key that signs a release, and sign one with it.

.DESCRIPTION
    Each action that takes -Backup names the drive it is on, and asks before it goes on.

    Each action runs signing.py inside the WSL distribution that builds the Linux packages, where
    the key lives. The paths given here are Windows paths.

.PARAMETER Action
    key-new      Make the active key and the spare, and write both to -Backup.
    key-replace  The spare in -Backup becomes active, and a new spare is made. -Stolen says the
                 key it replaces may be in someone else's hands.
    key-check    Open every key of the backup in -Backup, such as a second copy of it.
    key-restore  Put the signing key of -Backup on a computer that has none.
    key-show     Show the keys, and which of them sign.
    key-publish  Copy the public keys into this repository, to commit.
    sign         Sign the release in -Release, which tools/prepare-release.php wrote.

    docs/PACKAGING.md "The release signing key" says when each is used.

.EXAMPLE
    deploy\release-signing\signing.ps1 key-new -Backup <the stick's letter>:\Tabularr

.EXAMPLE
    deploy\release-signing\signing.ps1 sign -Release D:\Release -ImageDigest sha256:...
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory, Position = 0)]
    [ValidateSet('key-new', 'key-replace', 'key-check', 'key-restore', 'key-show', 'key-publish', 'sign')]
    [string] $Action,
    [string] $Backup,
    [string] $Release,
    [string] $ImageDigest,
    [string] $KeyHome = '/root/.tabularr-release-signing',
    [string] $Distro = 'Debian',
    [switch] $Stolen
)

$ErrorActionPreference = 'Stop'
$repository = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
. (Join-Path $PSScriptRoot 'backup-drive.ps1')

function ConvertTo-LinuxPath([string] $path) {
    $linux = & wsl.exe -d $Distro -e wslpath -a "$path"
    if ($LASTEXITCODE -ne 0) { throw "Could not translate $path into a path inside $Distro." }
    return "$linux".Trim()
}

function Assert-Given([string] $value, [string] $name) {
    if ([string]::IsNullOrWhiteSpace($value)) { throw "$Action needs -$name." }
}

$keys = Join-Path $repository 'src\Updates\release-signing-keys.txt'
$signers = Join-Path $repository 'site\public\release-keys.txt'

if ($Action -eq 'key-publish') {
    foreach ($target in $keys, $signers) {
        $name = Split-Path -Leaf $target
        & wsl.exe -d $Distro -u root -e cp --no-preserve=mode "$KeyHome/public/$name" (ConvertTo-LinuxPath $target)
        if ($LASTEXITCODE -ne 0) { throw "Could not copy $KeyHome/public/$name." }
    }
    Write-Host "Copied the public keys to $keys and $signers. Commit both before the next package build."
    exit 0
}

if ($Backup) { $Backup = Resolve-GivenPath $Backup }
if ($Release) { $Release = Resolve-GivenPath $Release }

$folder = ConvertTo-LinuxPath $PSScriptRoot
$command = @('env', 'PYTHONDONTWRITEBYTECODE=1', 'python3', "$folder/signing.py", $Action, '--home', $KeyHome)
switch ($Action) {
    { $_ -in 'key-new', 'key-replace', 'key-check', 'key-restore' } {
        Assert-Given $Backup 'Backup'
        Confirm-BackupDrive $Backup
        $command += @('--backup', (ConvertTo-MountedPath $Backup))
    }
    'key-replace' { if ($Stolen) { $command += '--stolen' } }
    'sign' {
        Assert-Given $Release 'Release'
        if (-not (Test-Path -LiteralPath $Release -PathType Container)) { throw "There is no folder $Release." }
        $command += @(
            '--release', (ConvertTo-LinuxPath $Release),
            '--current', (ConvertTo-LinuxPath (Join-Path $repository 'site\public\updates.json')),
            '--keys', (ConvertTo-LinuxPath $keys)
        )
        if ($ImageDigest) { $command += @('--image-digest', $ImageDigest) }
    }
}

& wsl.exe -d $Distro -u root -e @command
$exit = $LASTEXITCODE
if ($exit -eq 0 -and $Action -in 'key-new', 'key-replace') {
    # Windows reads the stick itself, so what WSL only kept in memory, or wrote to a stick that was
    # swapped, shows here.
    $written = Join-Path $Backup 'tabularr-release-key'
    $sums = @(& wsl.exe -d $Distro -u root --cd ((ConvertTo-MountedPath $Backup) + '/tabularr-release-key') -e sh -c 'sha256sum *')
    if ($LASTEXITCODE -ne 0 -or $sums.Count -lt 5) { throw "The backup in $written could not be read again. Do not use this key before key-check opens it." }
    foreach ($line in $sums) {
        $hash, $name = "$line" -split '  ', 2
        $file = Join-Path $written $name
        if (-not (Test-Path -LiteralPath $file) -or (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $hash) {
            throw "$file is not the file that was written. Do not use this key before key-check opens its backup."
        }
    }
    Write-Host "The backup is in $written. Copy that folder to a second place, and keep the passphrases apart from both."
}
exit $exit
