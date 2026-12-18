<#
.SYNOPSIS
    Checks the data root before Setup copies anything, and closes it to every account but
    SYSTEM and Administrators without changing anything a link in it names.

.DESCRIPTION
    The data root holds both Mercure signing keys in config.json, the login credential in the
    database and the auth policy. %ProgramData%'s own entries let every local account read
    all of that, and an account that creates %ProgramData%\Tabularr before Setup owns it and
    may put anything in it, links and junctions included.

    A data root that is a link an administrator made is the folder it leads to, when that folder
    carries the entries an earlier close gave it. A folder without them is refused, and the close
    closes the link as well. Setup checks and closes that folder as it does an unlinked data root, and
    refuses a link a standard account made on the way to it. It refuses a link to the root of a drive
    or share, or to a drive mounted in a folder, whose permissions belong to everything on it, and to a
    folder Windows keeps for every program. It refuses when another account owns or may move a
    folder above that folder or above a link on the way, because that account could put a data
    folder of its own where the link leads. It refuses a link that leads nowhere for the
    same reason.

    A link to a folder an administrator made below the data root, such as databases as a
    junction to another drive, is refused and closed the same way. One that leads back into the
    data root has nothing more to close. A symbolic link to a file is left as it is.

    Where a link below the data root leads to a library, to a folder that holds one, or to a
    folder inside one, every entry stays as it is, and Setup logs it. The link's own entries are
    closed with the root's. The libraries are the paths libraries-and-connections.json names, the
    copy Tabularr writes in the data root after every change of a library, or config.json while
    there is no copy yet, as after a version that kept the libraries there.

    Without a switch, Setup runs this copy from its own temporary folder in PrepareToInstall,
    before anything is stopped or copied. It exits 1 and names the folder when the data root
    is or holds a link -Close would refuse: any link in a root an account other than SYSTEM
    or Administrators owns, and a link a standard account made anywhere. It exits 0
    otherwise.

    With -Prepare, Setup runs this copy from the same temporary folder at the end of
    PrepareToInstall, once the downgrade check has passed and the running app has stopped,
    still before any file is copied. It creates the data root and its logs and runtime
    subfolders when they do not exist, each closed to every account but SYSTEM and
    Administrators, and closes an existing root the same way, so the root is never open to
    another account through the file copy. %ProgramData%'s own entries would otherwise let
    every local account create files and links in a root Setup creates, for the whole copy,
    and an Administrators-owned root keeps whatever they put there. The close may remove
    the running app's own data-root grant, which post-install.ps1 grants again, so it runs only
    once nothing else can stop Setup. It exits 1 without creating anything when the data root
    is or holds a link the check refuses.

    With -Close, post-install.ps1 runs the installed copy. It makes Administrators own a data
    root anyone else owns, gives the root SYSTEM's and Administrators' entries alone, and has
    everything in it inherit them. It exits 2 without changing anything when the data root is
    a link another account made, or holds one, or leads to a folder the check refuses. It exits
    0 otherwise, warnings included. -Report names a file for the lines Setup copies into its
    log.

    -Prepare and -Close leave a data root an earlier close finished as it is, with the app's
    own grant. Only SYSTEM, Administrators and the app could have changed anything in it
    since, and closing it again rewrites the entries of every file, which takes minutes with a
    large artwork cache. Test-TabularrDataRootClosed says what counts as finished. Each folder
    a link below the root leads to is left or closed on its own.

.PARAMETER Account
    The Desktop shape's account, MACHINE\user or DOMAIN\user, whose Modify grant a finished
    data root may carry. Without it, that grant is the service's own full control.
#>
param(
    [string] $DataDir = '',
    [string] $Report = '',
    [string] $Account = '',
    [switch] $Prepare,
    [switch] $Close
)

# The owners Setup leaves in place. A data root anyone else owns becomes Administrators'.
$TabularrDataRootOwners = @('S-1-5-18', 'S-1-5-32-544')

# Delete, delete children, change permissions, take ownership, and generic all. An account
# holding one of them on a folder can move that folder, or one in it, away. The root of a
# drive or share cannot be moved, so delete does not count there.
$TabularrMoveRights = 0x100D0040
$TabularrVolumeMoveRights = 0x100C0040

# The SID of NT SERVICE\tabularr, which Get-TabularrServiceSid in service-account.ps1 derives.
# Setup runs this file alone from its temporary folder, so the value is written out here.
$TabularrDataRootServiceSid = 'S-1-5-80-903710829-906727006-437359954-487035435-4215636635'

# The SID that owns -Path itself. A link's is its own, never its target's.
function Get-TabularrOwnerSid([string] $Path) {
    return (Get-Acl -LiteralPath $Path).GetOwner([System.Security.Principal.SecurityIdentifier]).Value
}

# Whether an item is a link icacls could follow: any folder that is a reparse point, such as a
# junction or a mount point, and a file that is a symbolic link. A Unix socket is a file with a
# reparse point of its own and names nothing, so it is a plain file here.
function Test-TabularrLinkItem([System.IO.FileSystemInfo] $Item) {
    if (-not ($Item.Attributes -band [System.IO.FileAttributes]::ReparsePoint)) { return $false }
    if ($Item -is [System.IO.DirectoryInfo]) { return $true }
    return $Item.LinkType -eq 'SymbolicLink'
}

function Test-TabularrLink([string] $Path) {
    return Test-TabularrLinkItem (Get-Item -LiteralPath $Path -Force)
}

# -Path when it is a link, else each link, junction or mount point below it, which icacls /T
# follows into the folder or file it names. A folder that cannot be listed in full is
# reported too, since a link may sit inside it.
function Get-TabularrDataRootLinks([string] $Path) {
    if (Test-TabularrLink $Path) { return @($Path) }
    $listErrors = @()
    $links = @(Get-ChildItem -LiteralPath $Path -Recurse -Force -Attributes ReparsePoint -ErrorAction SilentlyContinue -ErrorVariable listErrors |
        Where-Object { Test-TabularrLinkItem $_ } | ForEach-Object { $_.FullName })
    foreach ($listError in $listErrors) {
        $links += "a folder Setup cannot list ($($listError.TargetObject))"
    }
    return $links
}

# Why Setup must not install over -Path, or '' when it may.
function Get-TabularrDataRootRefusal([string] $Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return '' }
    $owner = Get-TabularrOwnerSid $Path
    if ($TabularrDataRootOwners -contains $owner) { return '' }
    $links = @(Get-TabularrDataRootLinks $Path)
    if ($links.Count -eq 0) { return '' }
    return "The data folder $Path belongs to another account ($(Get-TabularrAccountName $owner)) and holds links to other places, which Setup does not change: $($links -join '; '). Remove the links, or the folder $Path if nothing in it is yours."
}

# Runs icacls with each argument list in -Batches, in order, on what each folder inside -Path
# holds, one folder at a time. A folder's own items are named by icacls's wildcard without /T,
# which changes a link itself and never what it names, and /L does the same for a symbolic
# link. A folder is listed only after its items have been changed, so an account that lost
# its rights there cannot swap a folder for a link before Setup walks into it. Returns the
# links it left and what failed.
function Invoke-TabularrIcaclsInside([string] $Path, [object[]] $Batches) {
    $links = @()
    $failures = @()
    $folders = New-Object System.Collections.Generic.Queue[string]
    $folders.Enqueue($Path)
    while ($folders.Count -gt 0) {
        $folder = $folders.Dequeue()
        if (-not (Get-ChildItem -LiteralPath $folder -Force -ErrorAction SilentlyContinue)) { continue }
        foreach ($batch in $Batches) {
            & icacls.exe (Join-Path $folder '*') @batch /L /C /Q | Out-Null
            if ($LASTEXITCODE -ne 0) { $failures += "icacls $($batch[0]) exit $LASTEXITCODE in $folder" }
        }
        $listErrors = @()
        foreach ($item in @(Get-ChildItem -LiteralPath $folder -Force -ErrorAction SilentlyContinue -ErrorVariable listErrors)) {
            if (Test-TabularrLinkItem $item) {
                $links += $item.FullName
            } elseif ($item.PSIsContainer) {
                $folders.Enqueue($item.FullName)
            }
        }
        foreach ($listError in $listErrors) { $failures += "could not list $($listError.TargetObject)" }
    }
    return @{ Links = $links; Failures = $failures }
}

# Why post-install must not touch -Path at all, or ''. A data root that is itself a link
# another account made names a folder of that account's choosing.
function Get-TabularrRootLinkRefusal([string] $Path) {
    if (-not (Test-TabularrLink $Path)) { return '' }
    $owner = Get-TabularrOwnerSid $Path
    if ($TabularrDataRootOwners -contains $owner) { return '' }
    return "The data folder $Path is a link that another account ($(Get-TabularrAccountName $owner)) made, so Setup changes nothing in it. Remove the link."
}

# SYSTEM, the Administrators group, and every account in it. An administrator may already
# choose what the service reads, so a link one of them made is trusted; a link a standard
# account made is not. The local group is read by its SID, since names are localized, and each
# member defensively, since Get-LocalGroupMember throws on an orphaned member. A group that
# cannot be read at all leaves only the two well-known SIDs, so an administrator's own link is
# then named rather than silently kept, never the other way round.
function Get-TabularrTrustedOwnerSids() {
    $sids = [System.Collections.Generic.HashSet[string]]::new()
    foreach ($well in $TabularrDataRootOwners) { [void] $sids.Add($well) }
    try {
        foreach ($member in @(Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction Stop)) {
            try { [void] $sids.Add($member.SID.Value) } catch { }
        }
    } catch { }
    return $sids
}

# Why Setup must not close -Path, or ''. A link a standard account made below the data root
# names a folder of that account's choosing, which the service would then use, so the whole
# close stops and the link is named rather than left in place for the service. A link an
# administrator made is trusted, and Get-TabularrInnerFolders checks where it leads.
# A folder the close cannot list may hide a link, so it counts as one.
function Get-TabularrUntrustedLinkRefusal([string] $Path) {
    $links = @(Get-TabularrDataRootLinks $Path)
    if ($links.Count -eq 0) { return '' }
    $trusted = Get-TabularrTrustedOwnerSids
    $untrusted = @()
    foreach ($link in $links) {
        if (-not (Test-Path -LiteralPath $link)) { $untrusted += $link; continue }
        $owner = Get-TabularrOwnerSid $link
        if (-not $trusted.Contains($owner)) { $untrusted += "$link ($(Get-TabularrAccountName $owner))" }
    }
    if ($untrusted.Count -eq 0) { return '' }
    return "The data folder $Path holds links a standard account made, which Setup does not change: $($untrusted -join '; '). Remove the links, or the folder $Path if nothing in it is yours."
}

# Reads the final path Windows opens for a path, through every link and mount point on the way.
$TabularrFinalPathSource = @'
using System;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;

public static class TabularrFinalPath
{
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetFinalPathNameByHandleW(SafeFileHandle handle, StringBuilder buffer, uint length, uint flags);

    // Opens with no access and backup semantics, which a folder needs, and shares everything.
    public static string Of(string path)
    {
        using (SafeFileHandle handle = CreateFileW(path, 0, 7, IntPtr.Zero, 3, 0x02000000, IntPtr.Zero))
        {
            if (handle.IsInvalid) { return null; }
            StringBuilder buffer = new StringBuilder(32768);
            uint length = GetFinalPathNameByHandleW(handle, buffer, (uint) buffer.Capacity, 0);
            return (length == 0 || length >= buffer.Capacity) ? null : buffer.ToString();
        }
    }
}
'@

# The folder -Path leads to, by the final path Windows opens, in a spelling icacls takes:
# D:\Data for \\?\D:\Data and \\server\share for \\?\UNC\server\share. '' when it leads nowhere.
function Get-TabularrLinkLanding([string] $Path) {
    if (-not ('TabularrFinalPath' -as [type])) { Add-Type -TypeDefinition $TabularrFinalPathSource }
    $final = [TabularrFinalPath]::Of($Path)
    if ($null -eq $final) { return '' }
    if ($final.StartsWith('\\?\UNC\')) { return '\\' + $final.Substring(8) }
    if ($final -match '^\\\\\?\\[A-Za-z]:\\') { return $final.Substring(4) }
    return $final
}

# The volume mounted in the folder -Path, as \\?\Volume{...}\, or '' when it is no mount point.
# Windows reads a mount point's own entries under its path, never the mounted volume's.
function Get-TabularrMountedVolume([string] $Path) {
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction SilentlyContinue
    if ($null -eq $item -or -not $item.LinkType) { return '' }
    $target = [string] (@($item.Target) | Select-Object -First 1)
    if ($target -match '^(Volume\{[^}]+\})\\?$') { return '\\?\' + $Matches[1] + '\' }
    return ''
}

# Whether -Path is the folder -Folder or lies in it. Both are final paths.
function Test-TabularrWithin([string] $Path, [string] $Folder) {
    return ($Path.TrimEnd('\') + '\').StartsWith($Folder.TrimEnd('\') + '\', [System.StringComparison]::OrdinalIgnoreCase)
}

# Whether -Path is a folder Windows keeps for every program and account, holds one, or lies in
# Windows' own. Closing one would take it from everything else that uses it.
function Test-TabularrSystemFolder([string] $Path) {
    if ($env:SystemRoot -and (Test-TabularrWithin $Path $env:SystemRoot)) { return $true }
    $users = if ($env:PUBLIC) { Split-Path -Parent $env:PUBLIC } else { '' }
    foreach ($folder in @($env:SystemRoot, $env:ProgramFiles, $env:ProgramW6432, ${env:ProgramFiles(x86)}, $env:ProgramData, $users)) {
        if ($folder -and (Test-TabularrWithin $folder $Path)) { return $true }
    }
    return $false
}

# Whether -Path is the root of a drive, a share or a volume, whose entries every folder on it
# inherits.
function Test-TabularrVolumeRoot([string] $Path) {
    if ($Path -match '^\\\\\?\\Volume\{[^}]+\}\\?$') { return $true }
    try {
        return [System.IO.Path]::GetPathRoot($Path).TrimEnd('\') -eq $Path.TrimEnd('\')
    } catch {
        return $false
    }
}

# Each link Windows follows from -Path on, in order: -Path itself when it is a link, then the
# first link in the path its target names, and so on, up to the 63 links Windows follows. A
# mount point, whose target is a volume, and a reparse point that is no link are walked past,
# since the rest of the path lies below them. A target inside a volume named by its GUID is
# read by that volume's drive letter, and the walk ends when it has none.
function Get-TabularrLinkChain([string] $Path) {
    $chain = @()
    $current = $Path
    for ($hop = 0; $hop -lt 63; $hop++) {
        $pathRoot = [System.IO.Path]::GetPathRoot($current)
        $parts = @($current.Substring($pathRoot.Length).Split('\', [System.StringSplitOptions]::RemoveEmptyEntries))
        $prefix = $pathRoot
        $next = ''
        for ($i = 0; $i -lt $parts.Count; $i++) {
            $prefix = Join-Path $prefix $parts[$i]
            $item = Get-Item -LiteralPath $prefix -Force -ErrorAction SilentlyContinue
            if ($null -eq $item) { return $chain }
            if (-not (Test-TabularrLinkItem $item)) { continue }
            $chain += $prefix
            $target = [string] (@($item.Target) | Select-Object -First 1)
            if ($target -eq '' -or $target -match '^Volume\{[^}]+\}\\?$') { continue }
            if ($target -match '^(Volume\{[^}]+\}\\)(.+)$') {
                $inside = $Matches[2]
                $volume = Get-TabularrLinkLanding ('\\?\' + $Matches[1])
                if ($volume -eq '') { return $chain }
                $target = Join-Path $volume $inside
            }
            if (-not [System.IO.Path]::IsPathRooted($target)) { $target = Join-Path (Split-Path -Parent $prefix) $target }
            if ($i + 1 -lt $parts.Count) { $target = Join-Path $target ($parts[($i + 1)..($parts.Count - 1)] -join '\') }
            try { $next = [System.IO.Path]::GetFullPath($target) } catch { return $chain }
            break
        }
        if ($next -eq '') { return $chain }
        $current = $next
    }
    return $chain
}

# The SIDs that may own or move a folder above the data root: the owners a link is trusted
# from, TrustedInstaller, which owns the system drive's root, CREATOR OWNER, which reaches only
# an account that may create there, and OWNER RIGHTS, which narrows what an owner holds.
function Get-TabularrTrustedFolderSids() {
    return @(Get-TabularrTrustedOwnerSids) + @(
        'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464',
        'S-1-3-0',
        'S-1-3-4'
    )
}

# Each folder above -Path, nearest first, up to the root of its drive, share, or volume.
function Get-TabularrFoldersAbove([string] $Path) {
    $folders = @()
    $current = $Path.TrimEnd('\')
    while (-not (Test-TabularrVolumeRoot $current)) {
        $cut = $current.LastIndexOf('\')
        if ($cut -le 0) { break }
        $current = $current.Substring(0, $cut)
        # D: alone names the current folder on that drive, and a volume opens only with its slash.
        $bare = $current -match '^[A-Za-z]:$' -or $current -match '^\\\\\?\\Volume\{[^}]+\}$'
        $folders += $(if ($bare) { $current + '\' } else { $current })
    }
    return $folders
}

# The account's name as Windows shows it, or its SID when no account holds it any more.
function Get-TabularrAccountName([string] $Sid) {
    try {
        return (New-Object System.Security.Principal.SecurityIdentifier $Sid).Translate([System.Security.Principal.NTAccount]).Value
    } catch {
        return $Sid
    }
}

# Each account not in -Trusted that owns the folder -Path or may move it, with -VolumeRoot what
# it holds, as "<path> (<account> may move it)". An entry only what the folder holds inherits does
# not count. A folder whose entries cannot be read counts as one, since they may allow it.
function Get-TabularrMoveOpenings([string] $Path, [string[]] $Trusted, [switch] $VolumeRoot) {
    $rights = if ($VolumeRoot) { $TabularrVolumeMoveRights } else { $TabularrMoveRights }
    $what = if ($VolumeRoot) { 'may move what it holds' } else { 'may move it' }
    $openings = @()
    try {
        $acl = Get-Acl -LiteralPath $Path -ErrorAction Stop
        $owner = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
        $rules = @($acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]))
    } catch {
        return @("$Path (Setup cannot read its permissions)")
    }
    if ($Trusted -notcontains $owner) { $openings += "$Path ($(Get-TabularrAccountName $owner) owns it)" }
    foreach ($rule in $rules) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if ($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly) { continue }
        if (([int] $rule.FileSystemRights -band $rights) -eq 0) { continue }
        $sid = $rule.IdentityReference.Value
        if ($Trusted -notcontains $sid) { $openings += "$Path ($(Get-TabularrAccountName $sid) $what)" }
    }
    return @($openings | Select-Object -Unique)
}

# Why Setup must not use the folder a data root link leads to when another account could put
# its own in that place, or ''. That account moves a folder above it, or above a link on the
# way, while the app is stopped, and makes its own with its own config.json. A drive mounted in
# a folder above is checked as the root of a drive too. The walk up stops at a folder in
# -Closed, which Setup closes itself.
function Get-TabularrFoldersAboveRefusal([string] $Subject, [string[]] $Links, [string] $Landing, [string[]] $Closed = @()) {
    $trusted = Get-TabularrTrustedFolderSids
    $openings = @()
    foreach ($start in (@($Links) + @($Landing))) {
        foreach ($folder in @(Get-TabularrFoldersAbove $start)) {
            if (@($Closed | Where-Object { Test-TabularrWithin $folder $_ }).Count -gt 0) { break }
            $openings += @(Get-TabularrMoveOpenings $folder $trusted -VolumeRoot:(Test-TabularrVolumeRoot $folder))
            $volume = Get-TabularrMountedVolume $folder
            if ($volume -ne '') {
                $openings += @(Get-TabularrMoveOpenings $volume $trusted -VolumeRoot | ForEach-Object { $_.Replace($volume, $folder) })
            }
        }
    }
    $openings = @($openings | Select-Object -Unique)
    if ($openings.Count -eq 0) { return '' }
    return "$Subject is a link to $Landing. Another account could put its own data folder in that place, because it owns or may move a folder above it, or above a link on the way: $($openings -join '; '). Point the link at a folder directly on a drive whose top level only administrators may change, such as D:\TabularrData, or take that right away from each account named."
}

# Where the link -Path leads, as Chain, Landing, Untrusted, and Refusal. Refusal says why Setup must
# not close that folder, or is ''. Untrusted says whether a standard account's link is why. A link
# a standard account made on the way names a folder of that
# account's choosing. The root of a drive or share, a drive mounted in a folder, and a folder of
# Windows' own hold more than the app's data. A link that leads nowhere lets another account
# make the folder. -Subject starts the sentence.
function Get-TabularrLinkTarget([string] $Path, [string] $Subject) {
    $target = @{ Chain = @(Get-TabularrLinkChain $Path); Landing = ''; Untrusted = $false; Refusal = '' }
    $trusted = Get-TabularrTrustedOwnerSids
    $untrusted = @()
    foreach ($link in $target.Chain) {
        $owner = Get-TabularrOwnerSid $link
        if (-not $trusted.Contains($owner)) { $untrusted += "$link ($(Get-TabularrAccountName $owner))" }
    }
    if ($untrusted.Count -gt 0) {
        $target.Untrusted = $true
        $target.Refusal = "$Subject leads through links a standard account made, which Setup does not follow: $($untrusted -join '; '). Remove the links, or point the link elsewhere."
        return $target
    }
    $landing = Get-TabularrLinkLanding $Path
    if ($landing -eq '') {
        $named = [string] (@((Get-Item -LiteralPath $Path -Force).Target) | Select-Object -First 1)
        $target.Refusal = "$Subject is a link to a folder Setup cannot open ($named). Make that folder available, or point the link at another one."
        return $target
    }
    $target.Landing = $landing
    if (Test-TabularrVolumeRoot $landing) {
        $target.Refusal = "$Subject is a link to $landing, the root of a drive or share, whose permissions Setup does not change. Point the link at a folder of its own."
    } elseif ((Get-TabularrMountedVolume $landing.TrimEnd('\')) -ne '') {
        $target.Refusal = "$Subject is the root of a drive mounted in the folder $($landing.TrimEnd('\')), whose permissions Setup does not change. Use a link to a folder of its own on that drive."
    } elseif (Test-TabularrSystemFolder $landing) {
        $target.Refusal = "$Subject is a link to $landing, which Windows and other programs use too, so Setup does not change its permissions. Point the link at a folder of its own."
    }
    return $target
}

# Why Setup must not use the folder a data root link leads to, or ''. That folder is the data
# root the service reads, so it is checked as one. So is one below a folder another account
# may move.
#
# Last, Setup's own entries must be on the folder, because the link's owner does not show who chose
# where it leads.
function Get-TabularrLandingRefusal([string] $Path) {
    if (-not (Test-TabularrLink $Path)) { return '' }
    $subject = "The data folder $Path"
    $target = Get-TabularrLinkTarget $Path $subject
    if ($target.Refusal -ne '') { return $target.Refusal }
    $landing = $target.Landing
    $refusal = Get-TabularrFoldersAboveRefusal $subject $target.Chain $landing
    if ($refusal -ne '') { return $refusal }
    $refusal = Get-TabularrDataRootRefusal $landing
    if ($refusal -eq '') { $refusal = Get-TabularrUntrustedLinkRefusal $landing }
    if ($refusal -ne '') { return "$subject is a link to $landing. $refusal" }
    if (Test-TabularrClosedBySetup (Get-Acl -LiteralPath $landing).GetSecurityDescriptorBinaryForm()) { return '' }
    return "$subject is a link to $landing, a folder Setup has not closed to other accounts. Setup uses a linked data folder only with its own permissions on it. Remove the link, run Setup, and then move the data folder there with its permissions and make the link again."
}

# Whether a folder carries the entries Setup's close gives one, which no other program writes: it
# inherits nothing, SYSTEM or Administrators own it, both hold all rights, and OWNER RIGHTS holds
# Read permissions alone. Only an administrator can give a folder such an owner.
function Test-TabularrClosedBySetup([byte[]] $Security) {
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor ($Security, 0)
    if ($TabularrDataRootOwners -notcontains $descriptor.Owner.Value -or $null -eq $descriptor.DiscretionaryAcl) { return $false }
    if (-not ($descriptor.ControlFlags -band [System.Security.AccessControl.ControlFlags]::DiscretionaryAclProtected)) { return $false }
    $lines = @($descriptor.DiscretionaryAcl | ForEach-Object { '{0} {1:X} {2}' -f $_.SecurityIdentifier.Value, [int] $_.AccessMask, $_.AceQualifier })
    foreach ($needed in 'S-1-5-18 1F01FF AccessAllowed', 'S-1-5-32-544 1F01FF AccessAllowed', 'S-1-3-4 20000 AccessAllowed') {
        if ($lines -notcontains $needed) { return $false }
    }
    return $true
}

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

# Each library path a data root folder names, in Windows' spelling, with the folder it leads to
# when that is another one, as Folders. Unreadable says that the file is there and cannot be read,
# so nothing shows where the libraries are.
function Get-TabularrLibraryFolders([string] $Path) {
    $read = @{ Folders = @(); Unreadable = $false }
    $file = Get-TabularrLibrariesFile $Path
    if (-not (Test-Path -LiteralPath $file)) { return $read }
    try {
        $config = Read-SharedText $file | ConvertFrom-Json
    } catch {
        $read.Unreadable = $true
        return $read
    }
    foreach ($library in @($config.libraries)) {
        if ($null -eq $library) { continue }
        foreach ($entry in @($library.paths)) {
            if ($null -eq $entry) { continue }
            $folder = ([string] $entry.path).Trim().Replace('/', '\')
            if ($folder -eq '') { continue }
            $read.Folders += $folder
            # A share leads nowhere else, and asking one that does not answer takes a minute.
            if ($folder.StartsWith('\\')) { continue }
            try {
                $landing = Get-TabularrLinkLanding $folder
                if ($landing -ne '' -and $landing -ne $folder) { $read.Folders += $landing }
            } catch { }
        }
    }
    return $read
}

# The library folder that is -Folder, holds it, or lies in it, or ''.
function Get-TabularrLibraryAt([string] $Folder, [string[]] $Libraries) {
    if ($Folder -eq '') { return '' }
    foreach ($library in $Libraries) {
        if ((Test-TabularrWithin $Folder $library) -or (Test-TabularrWithin $library $Folder)) { return $library }
    }
    return ''
}

# The folder a link names, for one that leads nowhere, and '' when it names none.
function Get-TabularrNamedTarget([System.IO.FileSystemInfo] $Item) {
    $named = [string] (@($Item.Target) | Select-Object -First 1)
    if ($named -eq '') { return '' }
    if (-not [System.IO.Path]::IsPathRooted($named)) { $named = Join-Path (Split-Path -Parent $Item.FullName) $named }
    try { return [System.IO.Path]::GetFullPath($named) } catch { return '' }
}

# The folders outside -Path that links below it lead to, as Folders, each with its Link and
# Landing, and Refusal, why Setup must not close one of them, or ''. -Path is a data root folder
# that is no link. A link in one of those folders counts as one below the data root too. A
# folder that lies in -Path or in another of them is closed with it, so it is left out. A file
# link, and a reparse point that is no link, such as a cloud storage folder, are not followed.
#
# A link to a library, to a folder that holds one, or to one inside one is in Libraries instead,
# with its Link, Landing, and Library. Setup changes nothing there and lists nothing below it. One
# that leads through a standard account's link is refused like any other. With a config.json that
# cannot be read every link is there, with no Library.
function Get-TabularrInnerFolders([string] $Path) {
    $plan = @{ Refusal = ''; Folders = @(); Libraries = @() }
    $links = New-Object System.Collections.Generic.Queue[string]
    foreach ($link in @(Get-TabularrDataRootLinks $Path)) { $links.Enqueue($link) }
    if ($links.Count -eq 0) { return $plan }

    $root = Get-TabularrLinkLanding $Path
    $libraries = Get-TabularrLibraryFolders $Path
    $found = @()
    while ($links.Count -gt 0) {
        $link = $links.Dequeue()
        $item = Get-Item -LiteralPath $link -Force -ErrorAction SilentlyContinue
        if ($null -eq $item -or $item -isnot [System.IO.DirectoryInfo] -or -not $item.LinkType) { continue }
        $subject = "The folder $link in the data folder"
        $target = Get-TabularrLinkTarget $link $subject
        if (-not $target.Untrusted) {
            $landing = if ($target.Landing -ne '') { $target.Landing } else { Get-TabularrNamedTarget $item }
            $library = Get-TabularrLibraryAt $landing $libraries.Folders
            if (($library -ne '' -or ($libraries.Unreadable -and $landing -ne '')) -and -not (Test-TabularrWithin $landing $root)) {
                $plan.Libraries += @{ Link = $link; Landing = $landing; Library = $library }
                continue
            }
        }
        if ($target.Refusal -ne '') { $plan.Refusal = $target.Refusal; return $plan }
        $landing = $target.Landing
        $known = @($root) + @($found | ForEach-Object { $_.Landing })
        if (@($known | Where-Object { Test-TabularrWithin $landing $_ }).Count -gt 0) { continue }
        if (Test-TabularrWithin $root $landing) {
            $plan.Refusal = "$subject is a link to $landing, which holds the data folder itself, so Setup does not change its permissions. Point the link at a folder of its own."
            return $plan
        }
        $found += @{ Link = $link; Landing = $landing; Chain = $target.Chain }
        foreach ($inner in @(Get-TabularrDataRootLinks $landing)) { $links.Enqueue($inner) }
    }

    foreach ($folder in $found) {
        $holders = @($found | Where-Object { $_.Landing -ne $folder.Landing -and (Test-TabularrWithin $folder.Landing $_.Landing) })
        if ($holders.Count -eq 0) { $plan.Folders += $folder }
    }
    $closed = @($Path, $root) + @($plan.Folders | ForEach-Object { $_.Landing })
    foreach ($folder in $plan.Folders) {
        $subject = "The folder $($folder.Link) in the data folder"
        $plan.Refusal = Get-TabularrFoldersAboveRefusal $subject $folder.Chain $folder.Landing $closed
        if ($plan.Refusal -ne '') { return $plan }
        $refusal = Get-TabularrDataRootRefusal $folder.Landing
        if ($refusal -eq '') { $refusal = Get-TabularrUntrustedLinkRefusal $folder.Landing }
        if ($refusal -ne '') {
            $plan.Refusal = "$subject is a link to $($folder.Landing). $refusal"
            return $plan
        }
    }
    return $plan
}

# Why Setup must not close a folder a link below the data root leads to, or ''.
function Get-TabularrInnerRefusal([string] $Path) {
    $folder = $Path
    if (Test-TabularrLink $Path) { $folder = Get-TabularrLinkLanding $Path }
    return (Get-TabularrInnerFolders $folder).Refusal
}

# Why post-install must not close -Path, or ''.
function Get-TabularrCloseRefusal([string] $Path) {
    $refusal = Get-TabularrRootLinkRefusal $Path
    if ($refusal -eq '') { $refusal = Get-TabularrUntrustedLinkRefusal $Path }
    if ($refusal -eq '') { $refusal = Get-TabularrLandingRefusal $Path }
    if ($refusal -eq '') { $refusal = Get-TabularrInnerRefusal $Path }
    return $refusal
}

# Why Setup must not start on -Path, or ''. It refuses before anything is stopped or copied
# every link the close in post-install.ps1 refuses, so a refusal never comes after the file copy
# and leaves the app unregistered.
function Get-TabularrInstallRefusal([string] $Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return '' }
    $refusal = Get-TabularrDataRootRefusal $Path
    if ($refusal -eq '') { $refusal = Get-TabularrCloseRefusal $Path }
    return $refusal
}

# The SID of an account in icacls's spelling, *S-1-5-... included, or '' when it has none.
function Get-TabularrAccountSid([string] $Account) {
    if ($Account -match '^\*?(S-1-[0-9-]+)$') { return $Matches[1] }
    $name = if ($Account.StartsWith('.\')) { $env:COMPUTERNAME + '\' + $Account.Substring(2) } else { $Account }
    try {
        return (New-Object System.Security.Principal.NTAccount $name).Translate([System.Security.Principal.SecurityIdentifier]).Value
    } catch {
        return ''
    }
}

# An entry as one comparable line: the SID, the access mask, the inheritance and propagation
# flags, and whether it allows or denies.
function Get-TabularrRuleLine([System.Security.AccessControl.FileSystemAccessRule] $Rule) {
    return '{0} {1:X} {2} {3} {4}' -f $Rule.IdentityReference.Value, [int] $Rule.FileSystemRights, [int] $Rule.InheritanceFlags, [int] $Rule.PropagationFlags, $Rule.AccessControlType
}

# The line of the entry that icacls's (OI)(CI)F or (OI)(CI)M leaves on a folder.
function Get-TabularrGrantLine([string] $Sid, [string] $Rights) {
    $mask = if ($Rights -eq 'F') { 0x1F01FF } else { 0x1301BF }
    return '{0} {1:X} 3 0 Allow' -f $Sid, $mask
}

# Whether a folder already carries the grant. Granting it again changes nothing, and Windows
# still rewrites the entries of everything in the folder.
function Test-TabularrFolderGrant([string] $Path, [string] $Sid, [string] $Rights) {
    if ($Sid -eq '') { return $false }
    $wanted = Get-TabularrGrantLine $Sid $Rights
    foreach ($rule in (Get-Acl -LiteralPath $Path).GetAccessRules($true, $false, [System.Security.Principal.SecurityIdentifier])) {
        if ((Get-TabularrRuleLine $rule) -eq $wanted) { return $true }
    }
    return $false
}

# Whether an earlier close finished this data root and only SYSTEM, Administrators and the app
# could have changed anything in it since. SYSTEM or Administrators own it, it inherits nothing,
# and it holds the close's entries and at most the app's own grant besides. Its OWNER RIGHTS
# entry is inherit only, which Set-TabularrDataRootFinished writes once every item in it has
# been reset. A Setup stopped in the middle of its walk leaves a closed root over files other
# accounts may still change, and that root is closed again.
#
# What lies directly in the root is read too, config.json included. An item there that is
# protected, or has an entry of its own or none at all, has Setup close the root again, so
# running it again repairs one. So does one with an entry for an account the root gives
# nothing, which an item moved in from another folder on the drive keeps.
function Test-TabularrDataRootClosed([string] $Path, [string] $Account) {
    if ($TabularrDataRootOwners -notcontains (Get-TabularrOwnerSid $Path)) { return $false }
    $acl = Get-Acl -LiteralPath $Path
    if (-not $acl.AreAccessRulesProtected) { return $false }

    $needed = @((Get-TabularrGrantLine 'S-1-5-18' 'F'), (Get-TabularrGrantLine 'S-1-5-32-544' 'F'), 'S-1-3-4 20000 3 2 Allow')
    $appGrant = Get-TabularrGrantLine $TabularrDataRootServiceSid 'F'
    if ($Account -ne '') { $appGrant = Get-TabularrGrantLine (Get-TabularrAccountSid $Account) 'M' }
    $lines = @($acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]) | ForEach-Object { Get-TabularrRuleLine $_ })
    foreach ($line in $lines) {
        if ($needed -notcontains $line -and $line -ne $appGrant) { return $false }
    }
    foreach ($line in $needed) {
        if ($lines -notcontains $line) { return $false }
    }

    $rootSids = @($lines | ForEach-Object { $_.Split(' ')[0] })
    foreach ($item in @(Get-ChildItem -LiteralPath $Path -Force -ErrorAction Stop)) {
        if (Test-TabularrLinkItem $item) { continue }
        $itemAcl = Get-Acl -LiteralPath $item.FullName -ErrorAction Stop
        if ($itemAcl.AreAccessRulesProtected -or $itemAcl.Access.Count -eq 0) { return $false }
        foreach ($rule in $itemAcl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])) {
            if (-not $rule.IsInherited -or $rootSids -notcontains $rule.IdentityReference.Value) { return $false }
        }
    }
    return $true
}

# Writes a folder's entries through a handle to that folder alone. icacls and .NET rewrite the
# entries of everything below it as well.
$TabularrFolderEntriesSource = @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;

public static class TabularrFolderEntries
{
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);

    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern bool SetKernelObjectSecurity(SafeFileHandle handle, uint information, byte[] descriptor);

    // Opens to read and write the entries, and a link itself rather than what it names.
    public static void Set(string path, byte[] descriptor)
    {
        using (SafeFileHandle handle = CreateFileW(path, 0x60000, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
        {
            if (handle.IsInvalid) { throw new Win32Exception(); }
            // The entries, still protected from the parent's.
            if (!SetKernelObjectSecurity(handle, 0x80000004, descriptor)) { throw new Win32Exception(); }
        }
    }
}
'@

# Records on the data root that a close reset every item in it, by making its OWNER RIGHTS entry
# inherit only. What the root holds inherits the same entry either way, so nothing below it is
# written. Only an account that may rewrite the root's entries could write this one.
function Set-TabularrDataRootFinished([string] $Path) {
    if (-not ('TabularrFolderEntries' -as [type])) { Add-Type -TypeDefinition $TabularrFolderEntriesSource }
    # Read raw, because .NET's own rules add Synchronize to every entry they write.
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor ((Get-Acl -LiteralPath $Path).GetSecurityDescriptorBinaryForm(), 0)
    for ($i = 0; $i -lt $descriptor.DiscretionaryAcl.Count; $i++) {
        $ace = $descriptor.DiscretionaryAcl[$i]
        if ($ace.AceType -eq 'AccessAllowed' -and $ace.SecurityIdentifier.Value -eq 'S-1-3-4') {
            $ace.AceFlags = [System.Security.AccessControl.AceFlags] 'ObjectInherit, ContainerInherit, InheritOnly'
        }
    }
    $bytes = New-Object byte[] $descriptor.BinaryLength
    $descriptor.GetBinaryForm($bytes, 0)
    [TabularrFolderEntries]::Set($Path, $bytes)
}

# Creates the data root and its logs and runtime subfolders when they are absent, each closed
# to every account but SYSTEM and Administrators, and closes an existing root the same way, so
# the root is never open to another account through Setup's file copy. Returns the log lines.
function New-TabularrDataRootClosed([string] $Path, [string] $Account) {
    $notes = @()
    $created = -not (Test-Path -LiteralPath $Path)
    if ($created) {
        New-Item -ItemType Directory -Path $Path -Force | Out-Null
    }

    # Close-TabularrDataRoot strips %ProgramData%'s inherited entries and sets the closed ACL.
    # On a root this just created it has nothing inside to walk, and on an existing one that no
    # close finished it owns and resets what it holds. The subfolders are made afterwards, so they inherit the closed ACL.
    $notes += @(Close-TabularrDataRoot $Path $Account)
    if ($created) {
        $notes += "created the data root closed to every account but SYSTEM and Administrators"
    }
    foreach ($sub in @('logs', 'runtime')) {
        $subPath = Join-Path $Path $sub
        if (-not (Test-Path -LiteralPath $subPath)) {
            New-Item -ItemType Directory -Path $subPath -Force | Out-Null
        }
    }
    return $notes
}

# Closes the link -Path itself, and returns why Setup must not use where it leads now, or ''. The
# check ran while other accounts could still change the link, so it runs again. Users keep reading
# the link, because the app's account looks it up on the way to every file.
function Get-TabularrClosedLinkRefusal([string] $Path) {
    if (-not (Test-Path -LiteralPath $Path) -or -not (Test-TabularrLink $Path)) { return '' }
    if (-not ('TabularrFolderEntries' -as [type])) { Add-Type -TypeDefinition $TabularrFolderEntriesSource }
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor 'D:P(A;;FA;;;SY)(A;;FA;;;BA)(A;;0x1200a9;;;BU)'
    $bytes = New-Object byte[] $descriptor.BinaryLength
    $descriptor.GetBinaryForm($bytes, 0)
    try {
        [TabularrFolderEntries]::Set($Path, $bytes)
    } catch {
        return "The data folder $Path is a link Setup could not close to other accounts ($($_.Exception.Message)). Remove the link."
    }
    return Get-TabularrCloseRefusal $Path
}

# Closes the data root and returns the lines for the install log. A data root that is a link
# an administrator made is closed where it leads, and so is a link below it, both of which
# Get-TabularrCloseRefusal has checked. The links below are read again once the root is closed
# and no other account can add one, and one planted since the check is followed nowhere.
function Close-TabularrDataRoot([string] $Path, [string] $Account) {
    $notes = @()
    $folder = $Path
    if (Test-TabularrLink $Path) {
        $folder = Get-TabularrLinkLanding $Path
        if ($folder -eq '') {
            return @("warning: the data root $Path is a link to a folder Setup cannot open, so its permissions are left as they are")
        }
        $notes += "the data root $Path is a link to $folder, so Setup closes that folder"
    }
    $notes += @(Close-TabularrDataRootFolder $folder $Account)

    $refusal = Get-TabularrUntrustedLinkRefusal $folder
    if ($refusal -ne '') { return $notes + @("warning: $refusal") }
    $plan = Get-TabularrInnerFolders $folder
    if ($plan.Refusal -ne '') { return $notes + @("warning: $($plan.Refusal)") }
    foreach ($left in $plan.Libraries) {
        $why = "the library folder $($left.Library) is there"
        if ($left.Library -eq '') { $why = "the file that names the libraries cannot be read, so nothing shows whether a library is there" }
        $notes += "left $($left.Landing) as it is, where $($left.Link) leads, because $why"
    }
    foreach ($inner in $plan.Folders) {
        $notes += "$($inner.Link) in the data root is a link to $($inner.Landing), so Setup closes that folder"
        $notes += @(Close-TabularrDataRootFolder $inner.Landing $Account | ForEach-Object { "$($inner.Landing)`: $_" })
    }
    return $notes
}

# Closes a data root folder that is not a link and returns the lines for the install log.
function Close-TabularrDataRootFolder([string] $Path, [string] $Account) {
    $notes = @()
    $owner = Get-TabularrOwnerSid $Path
    $ownerTrusted = $TabularrDataRootOwners -contains $owner
    if (Test-TabularrLink $Path) {
        return @("warning: the data root $Path is a link, which Setup does not follow, so its permissions are left as they are")
    }
    try {
        if (Test-TabularrDataRootClosed $Path $Account) {
            return @("the data root is already closed to every account but SYSTEM, Administrators and Tabularr's own, so Setup leaves the permissions in it as they are")
        }
    } catch {
        $notes += "could not read whether the data root is already closed ($($_.Exception.Message)), so Setup closes it"
    }

    # Whoever owns a folder or file may rewrite its entries whatever they say, so a data root
    # someone else created becomes Administrators'. The root alone here, and what it holds
    # below later. /L acts on the root's own entry even were the root a link, so a root swapped
    # for a link between the link check above and here is never followed into another folder.
    if (-not $ownerTrusted) {
        & icacls.exe $Path /setowner '*S-1-5-32-544' /L /C /Q | Out-Null
        if ($LASTEXITCODE -eq 0) {
            $notes += "made Administrators own the data root and everything in it, which $owner owned"
        } else {
            $notes += "warning: could not make Administrators own the data root, which $owner owns (icacls exit $LASTEXITCODE)"
        }
    }

    # The root alone, with inheritable entries, and the items in it reset to inherit them.
    # With /T, /inheritance:r would leave every file protected with an empty DACL, which no
    # account may read and which icacls reports as a success. An inheritable OWNER RIGHTS
    # entry holding Read permissions alone gives any owner that instead of the right to
    # rewrite the entries. The service keeps full control through its own identity's entry.
    # /grant:r replaces the inherit-only OWNER RIGHTS entry a finished close left, so the root
    # reads as finished again only once this close has reset everything in it.
    # /L for the same reason as /setowner above: the root's own entry, never a link's target.
    & icacls.exe $Path /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-3-4:(OI)(CI)(RC)' /L /C /Q | Out-Null
    $rootExit = $LASTEXITCODE

    # /inheritance:r keeps explicit entries. A grant from an earlier install shape, such as
    # the Desktop shape's account, would keep Modify on config.json and the database, so every
    # explicit entry but SYSTEM's, Administrators' and OWNER RIGHTS' goes, by SID, because
    # names are localized and a deleted account has none. A deny entry is not Setup's to undo.
    $keepSids = @('S-1-5-18', 'S-1-5-32-544', 'S-1-3-4')
    $scrubbed = @()
    foreach ($ace in (Get-Acl -LiteralPath $Path).Access) {
        if ($ace.IsInherited) { continue }
        $identity = $ace.IdentityReference
        if ($identity -is [System.Security.Principal.SecurityIdentifier]) {
            $aceSid = $identity.Value
        } else {
            try {
                $aceSid = $identity.Translate([System.Security.Principal.SecurityIdentifier]).Value
            } catch {
                $aceSid = [string] $identity.Value
            }
        }
        if ($keepSids -contains $aceSid -or $scrubbed -contains $aceSid) { continue }
        $scrubbed += $aceSid
        $principalSpec = if ($aceSid -match '^S-1-') { '*' + $aceSid } else { $aceSid }
        & icacls.exe $Path /remove:g $principalSpec /L /C /Q | Out-Null
        if ($LASTEXITCODE -eq 0 -and $aceSid -like 'S-1-5-80-*') {
            $notes += "removed the service's own data-root grant ($aceSid), which the service registration grants again"
        } elseif ($LASTEXITCODE -eq 0) {
            $notes += "removed a leftover data-root grant for $aceSid (a previous install shape's account)"
        } else {
            $notes += "warning: could not remove the leftover data-root grant for $aceSid (icacls exit $LASTEXITCODE)"
        }
    }

    # The root is tested for a link once more, right before the walk reads what it holds. The
    # root calls above used /L and changed nothing outside, so a root swapped for a link up to
    # this point is caught here and its contents are left untouched rather than walked into.
    if (Test-TabularrLink $Path) {
        $notes += "warning: the data root $Path became a link while it was being closed, so its contents were left as they are"
        return $notes
    }

    # Administrators take each item before it is reset when the root was someone else's, so
    # an entry that shuts Administrators out cannot stop the reset.
    $batches = @()
    if (-not $ownerTrusted) { $batches += , @('/setowner', '*S-1-5-32-544') }
    $batches += , @('/reset')
    $walk = Invoke-TabularrIcaclsInside $Path $batches
    foreach ($link in $walk.Links) {
        $notes += "left the link $link itself as it is"
    }

    if ($rootExit -ne 0 -or $walk.Failures.Count -gt 0) {
        $notes += "warning: could not tighten the data root ACL (icacls exit $rootExit; $($walk.Failures -join '; ')); Tabularr still works, but local users can read config.json"
    } else {
        $notes += 'data root ACL restricted to SYSTEM + Administrators, and an owner may only read its entries'
        try {
            Set-TabularrDataRootFinished $Path
        } catch {
            $notes += "could not record that the data root is closed ($($_.Exception.Message)), so the next Setup closes it again"
        }
    }

    # icacls reports success for an ACL that denies everyone, so an empty one is checked here.
    if ((Get-Acl -LiteralPath $Path).Access.Count -eq 0) {
        $notes += 'warning: the data root ended up with an EMPTY ACL - nothing can read it. Reset it with: icacls "' + $Path + '" /reset /T'
    }
    return $notes
}

if ($DataDir -ne '') {
    $lines = @()
    $code = 0
    if ($Close) {
        # A failure to tighten is a warning, as the app still works. A link another account
        # made, as the root, below it or on the way to where it leads, stops the install,
        # because the service would use it.
        try {
            $refusal = Get-TabularrCloseRefusal $DataDir
            if ($refusal -eq '') { $refusal = Get-TabularrClosedLinkRefusal $DataDir }
            if ($refusal -ne '') {
                $lines += $refusal
                $code = 2
            } else {
                $lines += @(Close-TabularrDataRoot $DataDir $Account)
            }
        } catch {
            $lines += "warning: could not tighten the data root ACL ($($_.Exception.Message))"
        }
    } elseif ($Prepare) {
        # The root is created or closed before any file is copied. A link the check refuses,
        # planted since the check, stops Setup with nothing created.
        try {
            $refusal = Get-TabularrInstallRefusal $DataDir
            if ($refusal -eq '') { $refusal = Get-TabularrClosedLinkRefusal $DataDir }
            if ($refusal -ne '') {
                $lines += $refusal
                $code = 1
            } else {
                $lines += @(New-TabularrDataRootClosed $DataDir $Account)
            }
        } catch {
            $lines += "Setup could not prepare the data folder $DataDir`: $($_.Exception.Message)"
            $code = 1
        }
    } else {
        try {
            $refusal = Get-TabularrInstallRefusal $DataDir
            if ($refusal -ne '') {
                $lines += $refusal
                $code = 1
            } else {
                $lines += "The data folder $DataDir is safe to install into."
            }
        } catch {
            $lines += "Setup could not check the data folder $DataDir`: $($_.Exception.Message)"
            $code = 1
        }
    }
    if ($Report -ne '') {
        Set-Content -LiteralPath $Report -Value ($lines -join [Environment]::NewLine) -Encoding UTF8
    } else {
        $lines
    }
    exit $code
}
