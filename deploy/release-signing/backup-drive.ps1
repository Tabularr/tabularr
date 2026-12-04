# The drive a key backup is on, for signing.ps1 and deploy\repository\repository.ps1, which both
# dot-source this file and have $Distro.

# A path as Windows has it. One may be relative to where the caller stands, which .NET and WSL do not
# know, and one may name a drive that is gone, which PowerShell's own resolver refuses.
function Resolve-GivenPath([string] $path) {
    if ($path -match '^[\\/][^\\/]') { $path = (Get-Location -PSProvider FileSystem).Drive.Name + ':' + $path }
    if (-not [IO.Path]::IsPathRooted($path)) { $path = Join-Path (Get-Location -PSProvider FileSystem).ProviderPath $path }
    return [IO.Path]::GetFullPath($path)
}

# The folder the backup named $name is in. The backup itself may be given too, and a copy of it may
# lie in the root of a stick.
function Get-BackupParent([string] $path, [string] $name) {
    $path = Resolve-GivenPath $path
    if ((Split-Path -Leaf $path) -eq $name) { $path = Split-Path -Parent $path }
    return $path
}

# The drive of a path, such as D:, or a stop that says what a backup folder is. Only a step that
# reads takes the root of a drive.
function Get-BackupDrive([string] $path, [switch] $Reading) {
    $full = $path.TrimEnd('\')
    $drive = [IO.Path]::GetPathRoot($full + '\').TrimEnd('\')
    if ($drive -notmatch '^[A-Za-z]:$') { throw 'Name a folder on a drive of this PC, such as <drive>:\Tabularr on a USB stick, with the letter Windows gave it.' }
    if ($full -eq $drive -and -not $Reading) { throw "$path is the root of a drive. Name a folder on it, such as $drive\Tabularr." }
    if ($drive -eq $env:SystemDrive) { throw "$drive is the drive Windows runs from. The backup belongs on a USB stick or another disk." }
    if (-not (Test-Path "$drive\")) { throw "There is no drive $drive. A stick without a letter gets one in Windows' Disk Management." }
    return $drive
}

# What a drive is, in words: its label, and whether it leaves with the stick or stays in this PC.
function Get-DriveWords([string] $drive) {
    $information = New-Object IO.DriveInfo $drive
    $label = ''
    try { $label = $information.VolumeLabel } catch { $label = '' }
    $name = if ($label) { "$drive is the drive `"$label`"" } else { "$drive is a drive without a label" }
    $bus = ''
    try { $bus = "$((Get-Partition -DriveLetter $drive.Substring(0, 1) -ErrorAction Stop | Get-Disk -ErrorAction Stop).BusType)" } catch { $bus = '' }
    $kind = switch ("$($information.DriveType)") {
        'Removable' { 'a removable drive' }
        'Fixed'     { if ($bus -eq 'USB') { 'a disk connected by USB' } else { 'a FIXED drive of this PC. A backup there is lost with the PC' } }
        'Network'   { 'a network drive' }
        default     { "a drive of the kind $($information.DriveType)" }
    }
    return "$name, $kind."
}

# Names the drive and asks, before anything is read from it or written to it.
function Confirm-BackupDrive([string] $path, [switch] $Reading) {
    Write-Host (Get-DriveWords (Get-BackupDrive $path -Reading:$Reading))
    $answer = Read-Host "Go on with ${path}? Type yes"
    if ("$answer".Trim() -notin 'y', 'yes') { throw 'Stopped, and nothing changed.' }
}

# WSL mounts the drives that were there when it started, so a stick put in later has no folder there.
# One pulled out and put back leaves a mount that is none, and is mounted again.
function ConvertTo-MountedPath([string] $path, [switch] $Reading) {
    $drive = Get-BackupDrive $path -Reading:$Reading
    $mount = "/mnt/$($drive.Substring(0, 1).ToLower())"
    & wsl.exe -d $Distro -u root -e sh -c "mountpoint -q $mount || { mkdir -p $mount && mount -t drvfs $drive $mount || { rmdir $mount; exit 1; }; }"
    if ($LASTEXITCODE -ne 0) { throw "Could not open $drive inside $Distro." }
    return $mount + $path.TrimEnd('\').Substring(2).Replace('\', '/')
}
