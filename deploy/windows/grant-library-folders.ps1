<#
.SYNOPSIS
    Grant the service's own identity Modify on each local folder the data root names that it
    cannot already change, and List folder on each folder above it that it cannot list.

.DESCRIPTION
    Dot-source this file to get Grant-TabularrLibraryAccess, Add-TabularrGrantRecord and
    Remove-TabularrServiceGrants. install-service.ps1 calls the first for an account other
    than LocalSystem, after it grants the data root, records every folder it granted, and
    removes those grants when the service is removed.

    The grantee is NT SERVICE\tabularr, the identity Windows puts in the service's token once
    its SID type is unrestricted (service-account.ps1). Another program running as the same
    account does not carry it, so it is granted nothing.

    The folders are the library paths in libraries-and-connections.json, the copy of the
    libraries that Tabularr writes beside config.json, or in config.json while there is no copy
    yet, and the folders config.json's global_config names for the database, backups, library lists, trash, temporary files and
    transcodes, each when it sits on a local or removable disk. A UNC path is left alone,
    because only the share decides who opens it. A drive letter that is not a local disk is
    left alone, because a service has no drive letters of its own (docs/NETWORK_STORAGE.md).

    A folder is granted only when no allow entry for the service, its account, or a group
    every account belongs to, already carries Modify into its files and subfolders. Most
    folders on a drive's root already do, through Authenticated Users. A folder under a user
    profile does not, and that is the case the grant exists for. One inheritable entry goes on
    the folder, and Windows carries it down to what the folder holds.

    PHP looks each part of a path up in the folder above it, so a granted folder stays unseen
    while a folder above it refuses a listing. Each folder above that the service cannot list
    gets List folder and Synchronize on itself alone, nearest first, up to the first folder it
    can already list. That lets the service read the names, sizes and dates of what those
    folders hold, and never the contents of a file.

    A folder whose path holds a link is granted where the path leads, since an entry on a link
    reaches nothing in it. Each link, the folders above it and the folders above the one it
    leads to get List folder the same way. Nothing is granted through a link a standard
    account made, because that account chose where it leads, or through a link to a share.
#>

. (Join-Path $PSScriptRoot 'startup-issue.ps1')

# Groups every account the service runs as belongs to: Everyone, Authenticated Users and
# Users. An allow entry for any of them reaches the account too.
$TabularrLibraryGroupSids = @('S-1-1-0', 'S-1-5-11', 'S-1-5-32-545')

# The global_config keys that name a folder the app writes to.
$TabularrFolderSettingKeys = @('db_dir', 'db_backup_dir', 'library_list_dir', 'trash_dir', 'temp_dir', 'transcode_dir')

# The file that names the libraries: the copy Tabularr writes beside config.json after every change
# of a library, or config.json itself while no copy is there yet, as after a version that kept the
# libraries in config.json, until the first start of the update moves them.
function Get-TabularrLibrariesFile([string] $DataDir) {
    $copy = Join-Path $DataDir 'libraries-and-connections.json'
    if (Test-Path -LiteralPath $copy) { return $copy }
    return Join-Path $DataDir 'config.json'
}

# The local folders the data root names, each once, libraries first.
function Get-TabularrLocalLibraryFolders([string] $DataDir) {
    $configPath = Join-Path $DataDir 'config.json'
    $librariesPath = Get-TabularrLibrariesFile $DataDir
    $config = $null
    $libraries = $null
    try {
        if (Test-Path -LiteralPath $configPath) { $config = Read-SharedText $configPath | ConvertFrom-Json }
        if (Test-Path -LiteralPath $librariesPath) { $libraries = Read-SharedText $librariesPath | ConvertFrom-Json }
    } catch {
        return @()
    }
    if ($null -eq $config -and $null -eq $libraries) {
        return @()
    }

    $paths = New-Object System.Collections.Generic.List[string]
    foreach ($library in @($(if ($null -ne $libraries) { $libraries.libraries } else { @() }))) {
        if ($null -eq $library) { continue }
        foreach ($entry in @($library.paths)) {
            if ($null -ne $entry) { $paths.Add([string] $entry.path) }
        }
    }
    foreach ($key in $TabularrFolderSettingKeys) {
        if ($null -ne $config -and $null -ne $config.global_config -and $null -ne $config.global_config.$key) {
            $paths.Add([string] $config.global_config.$key)
        }
    }

    $folders = New-Object System.Collections.Generic.List[string]
    foreach ($raw in $paths) {
        $path = $raw.Trim() -replace '/', '\'
        if ($path -notmatch '^[A-Za-z]:(\\|$)') { continue }
        if (-not (Test-TabularrLocalDisk $path.Substring(0, 1))) { continue }
        if (-not (Test-Path -LiteralPath $path -PathType Container)) { continue }
        $known = $false
        foreach ($folder in $folders) {
            if ($folder -ieq $path) { $known = $true; break }
        }
        if (-not $known) { $folders.Add($path) }
    }

    return $folders.ToArray()
}

# Whether the drive letter is a fixed or removable disk of this machine.
function Test-TabularrLocalDisk([string] $letter) {
    try {
        $type = ([System.IO.DriveInfo]::new($letter)).DriveType
    } catch {
        return $false
    }

    return $type -eq [System.IO.DriveType]::Fixed -or $type -eq [System.IO.DriveType]::Removable
}

# An entry's access mask with its generic bits mapped to the file rights they stand for.
#
# An entry Windows inherits from a drive's root, such as Authenticated Users on C:\, holds its
# rights for files and subfolders as GENERIC_READ, GENERIC_WRITE and GENERIC_EXECUTE rather
# than as Modify, so a check on the Modify bits alone misses it.
function ConvertTo-TabularrFileRights([long] $mask) {
    $rights = $mask -band 0x0FFFFFFF
    if ($mask -band 0x10000000) { $rights = $rights -bor 0x1F01FF }
    if ($mask -band 2147483648) { $rights = $rights -bor 0x120089 }
    if ($mask -band 0x40000000) { $rights = $rights -bor 0x120116 }
    if ($mask -band 0x20000000) { $rights = $rights -bor 0x1200A0 }

    return $rights
}

# Whether allow entries for the SIDs already give Modify on the folder itself and carry it into
# its files and subfolders. The two halves may come from different entries.
function Test-TabularrFolderAllowsModify([string] $Path, [string[]] $Sids) {
    $modify = [long][System.Security.AccessControl.FileSystemRights]::Modify
    $inherits = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit'
    try {
        $rules = (Get-Acl -LiteralPath $Path).GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])
    } catch {
        return $false
    }

    $folder = $false
    $contents = $false
    foreach ($rule in $rules) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if ($Sids -notcontains $rule.IdentityReference.Value) { continue }
        # The mask is a signed 32-bit value, and GENERIC_READ is its sign bit.
        $raw = [long][int]$rule.FileSystemRights
        if ($raw -lt 0) { $raw += 4294967296 }
        $rights = ConvertTo-TabularrFileRights $raw
        if (($rights -band $modify) -ne $modify) { continue }

        if (($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly) -eq 0) {
            $folder = $true
        }
        if ((($rule.InheritanceFlags -band $inherits) -eq $inherits) -and
            (($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::NoPropagateInherit) -eq 0)) {
            $contents = $true
        }
    }

    return $folder -and $contents
}

# FILE_LIST_DIRECTORY and SYNCHRONIZE, which PHP needs on a folder to look a name up in it.
# Measured on a Windows 11 lab clone on 2026-11-20: read attributes, list folder alone, and read
# attributes with synchronize each left the folder below unseen.
$TabularrListFolderRights = 0x100001

# Whether allow entries for the SIDs let them list the folder itself.
function Test-TabularrFolderAllowsListing([string] $Path, [string[]] $Sids) {
    try {
        $rules = (Get-Acl -LiteralPath $Path).GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])
    } catch {
        return $false
    }

    $rights = 0
    foreach ($rule in $rules) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if ($Sids -notcontains $rule.IdentityReference.Value) { continue }
        if (($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly) -ne 0) { continue }
        $raw = [long][int]$rule.FileSystemRights
        if ($raw -lt 0) { $raw += 4294967296 }
        $rights = $rights -bor (ConvertTo-TabularrFileRights $raw)
    }

    return ($rights -band $TabularrListFolderRights) -eq $TabularrListFolderRights
}

# -Path, or the volume mounted there when it is a mount point, as \\?\Volume{...}\. Windows reads
# and writes the mount point's own entries under its path, with a trailing separator as well.
function Get-TabularrMountedFolder([string] $Path) {
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction SilentlyContinue
    if ($null -ne $item -and $item.LinkType) {
        $target = [string] (@($item.Target) | Select-Object -First 1)
        if ($target -match '^Volume\{[^}]+\}\\?$') { return '\\?\' + $target }
    }

    return $Path
}

# Where a grant on a configured folder goes. Folder is the folder the path leads to, or '' when
# nothing is granted there. Links are the links on the way, which need listing too. Untrusted
# names each of those a standard account made. Problem says why Folder is '' when a person
# needs to know, and is '' for a share. lock-data-root.ps1 reads the links and is dot-sourced
# inside this function, so its parameters and functions stay local here.
function Get-TabularrGrantTarget([string] $Path) {
    . (Join-Path $PSScriptRoot 'installer\lock-data-root.ps1')
    $target = @{ Folder = $Path; Links = @(); Untrusted = @(); Problem = '' }
    # A cloud storage folder is a reparse point with no link type, and is a plain folder here.
    $target.Links = @(Get-TabularrLinkChain $Path | Where-Object { (Get-Item -LiteralPath $_ -Force).LinkType })
    if ($target.Links.Count -eq 0) {
        return $target
    }

    $trusted = Get-TabularrTrustedOwnerSids
    foreach ($link in $target.Links) {
        $owner = Get-TabularrOwnerSid $link
        if (-not $trusted.Contains($owner)) { $target.Untrusted += "$link ($owner)" }
    }
    $landing = Get-TabularrLinkLanding $Path
    $target.Folder = ''
    if ($landing -eq '') {
        $target.Problem = 'it leads to a folder Setup cannot open'
    } elseif ($landing -match '^[A-Za-z]:\\' -and (Test-TabularrLocalDisk $landing.Substring(0, 1))) {
        $target.Folder = Get-TabularrMountedFolder $landing
    }

    return $target
}

# The folders above $Folder the SIDs cannot list, nearest first, up to the first one they can.
# The root of a mounted volume has none, and a mount point among them is the volume's root.
function Get-TabularrUnlistedParents([string] $Folder, [string[]] $Sids) {
    $parents = @()
    if ($Folder.StartsWith('\\?\')) {
        return $parents
    }
    $parent = Split-Path -Parent $Folder
    while (-not [string]::IsNullOrEmpty($parent)) {
        $listed = Get-TabularrMountedFolder $parent
        if (Test-TabularrFolderAllowsListing $listed $Sids) {
            break
        }
        $parents += $listed
        $next = Split-Path -Parent $parent
        if ($next -eq $parent) {
            break
        }
        $parent = $next
    }

    return $parents
}

# Adds one allow entry for a SID to a folder, and returns '' or why it could not. Windows names
# NT SERVICE\tabularr only once the service is registered, and icacls refuses a SID it cannot
# name, with exit 1332, so the entry is written through .NET, which takes the SID as it is. An
# allow entry it writes carries Synchronize as well. $Inherit carries the entry to the
# folder's files and subfolders, and without it the entry is on the folder alone. An entry the
# folder already carries is left alone, because writing it again has Windows rewrite the entries
# of everything below.
function Add-TabularrFolderRule([string] $Path, [string] $Sid, [string] $Rights, [bool] $Inherit) {
    $inheritance = if ($Inherit) { 'ContainerInherit, ObjectInherit' } else { 'None' }
    try {
        $folder = New-Object System.IO.DirectoryInfo $Path
        $acl = $folder.GetAccessControl([System.Security.AccessControl.AccessControlSections]::Access)
        $wanted = New-Object System.Security.AccessControl.FileSystemAccessRule(
            (New-Object System.Security.Principal.SecurityIdentifier $Sid),
            [System.Security.AccessControl.FileSystemRights] $Rights,
            [System.Security.AccessControl.InheritanceFlags] $inheritance,
            [System.Security.AccessControl.PropagationFlags]::None,
            [System.Security.AccessControl.AccessControlType]::Allow)
        foreach ($rule in $acl.GetAccessRules($true, $false, [System.Security.Principal.SecurityIdentifier])) {
            if ($rule.IdentityReference.Value -eq $Sid -and
                $rule.AccessControlType -eq $wanted.AccessControlType -and
                $rule.FileSystemRights -eq $wanted.FileSystemRights -and
                $rule.InheritanceFlags -eq $wanted.InheritanceFlags -and
                $rule.PropagationFlags -eq $wanted.PropagationFlags) {
                return ''
            }
        }
        $acl.AddAccessRule($wanted)
        $folder.SetAccessControl($acl)
    } catch {
        return $_.Exception.Message
    }

    return ''
}

# Removes every allow entry for a SID from a folder, and returns '' or why it could not. A deny
# entry someone else put there stays.
function Remove-TabularrFolderRules([string] $Path, [string] $Sid) {
    try {
        $folder = New-Object System.IO.DirectoryInfo $Path
        $acl = $folder.GetAccessControl([System.Security.AccessControl.AccessControlSections]::Access)
        $acl.RemoveAccessRuleAll((New-Object System.Security.AccessControl.FileSystemAccessRule(
            (New-Object System.Security.Principal.SecurityIdentifier $Sid),
            [System.Security.AccessControl.FileSystemRights]::Read,
            [System.Security.AccessControl.AccessControlType]::Allow)))
        $folder.SetAccessControl($acl)
    } catch {
        return $_.Exception.Message
    }

    return ''
}

<#
.PARAMETER Sid
    The SID of the service's own identity, NT SERVICE\tabularr.

.PARAMETER AccountSid
    The SID of the account the service runs as. A folder that already lets it in needs no
    grant, because the service's token carries it as well.

.PARAMETER DataDir
    The data root, whose copy of the libraries names them.

.OUTPUTS
    One object per grant, with the Path and the Grant, Modify or List. A failure is reported
    and swallowed, as Grant-TabularrDataRootAccess does, because the caller is mid-install.
#>
function Grant-TabularrLibraryAccess {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $Sid,
        [string] $AccountSid = '',
        [Parameter(Mandatory = $true)] [string] $DataDir,
        [string] $LogPrefix = '[grant-library-folders]'
    )

    $reaching = @($Sid) + @($AccountSid | Where-Object { $_ }) + $TabularrLibraryGroupSids
    $granted = @()
    $listed = @()
    foreach ($configured in (Get-TabularrLocalLibraryFolders $DataDir)) {
        try {
            $target = Get-TabularrGrantTarget $configured
        } catch {
            $target = @{ Folder = ''; Links = @(); Untrusted = @(); Problem = $_.Exception.Message }
        }
        $folder = $target.Folder
        $allowed = $folder -ne '' -and (Test-TabularrFolderAllowsModify $folder $reaching)
        $parents = @()
        if ($folder -ne '') {
            # PHP reads a link's own entries before it follows it.
            foreach ($link in $target.Links) {
                if (-not (Test-TabularrFolderAllowsListing $link $reaching)) { $parents += $link }
                $parents += @(Get-TabularrUnlistedParents $link $reaching)
            }
            $parents += @(Get-TabularrUnlistedParents $folder $reaching)
        }
        if ($allowed -and $parents.Count -eq 0) {
            continue
        }
        if ($target.Untrusted.Count -gt 0) {
            Write-Host "$LogPrefix warning: granted nothing for $configured, because it leads through links a standard account made: $($target.Untrusted -join '; '). Name the folder it leads to in Tabularr, or have an administrator make the link"
            continue
        }
        if ($folder -eq '') {
            if ($target.Problem -ne '') {
                Write-Host "$LogPrefix warning: granted nothing for $configured ($($target.Problem)); the library will not scan until the service can open it"
            }
            continue
        }

        if (-not $allowed) {
            Write-Host "$LogPrefix granting the service (NT SERVICE\tabularr) Modify on $folder"
            $failure = Add-TabularrFolderRule $folder $Sid 'Modify' $true
            if ($failure -ne '') {
                Write-Host "$LogPrefix warning: could not grant the service access to $folder ($failure); the library will not scan until it can"
                continue
            }
            $granted += [pscustomobject]@{ Path = $folder; Grant = 'Modify' }
        }

        foreach ($parent in $parents) {
            if ($listed -contains $parent) {
                continue
            }
            Write-Host "$LogPrefix granting the service (NT SERVICE\tabularr) List folder on $parent, that folder only, so it can reach $configured"
            $failure = Add-TabularrFolderRule $parent $Sid 'ListDirectory' $false
            if ($failure -ne '') {
                Write-Host "$LogPrefix warning: could not let the service list $parent ($failure); $configured stays unseen until it can"
                break
            }
            $listed += $parent
            $granted += [pscustomobject]@{ Path = $parent; Grant = 'List' }
        }
    }

    return $granted
}

<#
.SYNOPSIS
    Adds folders to the record of what Setup granted the service, each once, in order.

.DESCRIPTION
    The record lives beside the service's manifest, so an upgrade keeps it and an uninstall
    reads it before the folder goes. Its first line is the data root.
#>
function Add-TabularrGrantRecord([string] $Record, [string[]] $Paths) {
    $all = New-Object System.Collections.Generic.List[string]
    if (Test-Path -LiteralPath $Record) {
        foreach ($line in [System.IO.File]::ReadAllLines($Record)) {
            if ($line -ne '') { $all.Add($line) }
        }
    }
    foreach ($path in $Paths) {
        if ([string]::IsNullOrWhiteSpace($path)) { continue }
        $known = $false
        foreach ($entry in $all) {
            if ($entry -ieq $path) { $known = $true; break }
        }
        if (-not $known) { $all.Add($path) }
    }
    [System.IO.File]::WriteAllLines($Record, $all.ToArray())
}

<#
.SYNOPSIS
    Removes every entry for the service's own identity from each recorded folder, then the
    record.

.DESCRIPTION
    No other program holds NT SERVICE\tabularr, so every entry naming it on a recorded folder
    is one Setup made. A folder that no longer exists is skipped.

.OUTPUTS
    The folders whose entries were removed.
#>
function Remove-TabularrServiceGrants {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $Record,
        [Parameter(Mandatory = $true)] [string] $Sid,
        [string] $LogPrefix = '[grant-library-folders]',
        [string] $LogFile = ''
    )

    if (-not (Test-Path -LiteralPath $Record)) {
        return @()
    }

    # An uninstall runs with no transcript, so each line also goes to the log file when its
    # folder still exists.
    $say = {
        param([string] $line)
        Write-Host $line
        if ($LogFile -ne '' -and (Test-Path -LiteralPath (Split-Path -Parent $LogFile))) {
            try { [System.IO.File]::AppendAllText($LogFile, $line + [Environment]::NewLine) } catch { }
        }
    }
    $removed = @()
    foreach ($path in [System.IO.File]::ReadAllLines($Record)) {
        if ($path -eq '' -or -not [System.IO.Directory]::Exists($path)) { continue }
        $failure = Remove-TabularrFolderRules $path $Sid
        if ($failure -ne '') {
            & $say "$LogPrefix warning: could not remove the service's access from $path ($failure)"
            continue
        }
        & $say "$LogPrefix removed the service's access from $path"
        $removed += $path
    }
    Remove-Item -LiteralPath $Record -Force -ErrorAction SilentlyContinue

    return $removed
}
