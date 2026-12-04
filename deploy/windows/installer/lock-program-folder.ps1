<#
.SYNOPSIS
    Closes the program folder to every account that is not an administrator, before Setup
    runs anything from it or copies a file into it.

.DESCRIPTION
    Setup runs scripts and programs from the program folder as an administrator, and the
    service runs them as its own account. Under Program Files only administrators can change
    them. A folder chosen elsewhere, such as C:\Tabularr, inherits the drive root's entries,
    which let every signed-in account change the files in it, so any of them could add a line
    to a script that later runs elevated.

    Setup runs this copy from its own temporary folder at the start of PrepareToInstall. A
    folder that only administrators own and change is left as it is, so a Program Files
    install is untouched. Any other folder, a new one included, becomes Administrators' and
    gets the entries Program Files has: SYSTEM and Administrators full control, and Users and
    app packages read and run.

    Exit codes: 0 the folder was closed already, 10 it was open and is closed now, 1 it could
    not be closed. Setup runs nothing from a folder that was open, since its files may have
    been changed, and installs nothing into one it could not close. -Report names a file for
    the lines Setup copies into its log.
#>
param(
    [string] $AppDir = '',
    [string] $Report = ''
)

# SYSTEM, Administrators and TrustedInstaller own and change Program Files. CREATOR OWNER
# reaches only an account that may create there, and OWNER RIGHTS narrows what an owner holds.
$TabularrProgramFolderTrusted = @(
    'S-1-5-18',
    'S-1-5-32-544',
    'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464',
    'S-1-3-0',
    'S-1-3-4'
)

# Write data, append data, write extended attributes, delete children, write attributes,
# delete, change permissions, take ownership, generic all and generic write.
$TabularrChangeRights = 0x500D0156

# Delete children, delete, change permissions, take ownership and generic all. An account
# holding one of them on a folder above can move the program folder away and put its own in
# its place.
$TabularrMoveRights = 0x100D0040

# The SIDs this check trusts: the fixed ones and each member of the local Administrators
# group, whose members already hold everything an administrator does.
function Get-TabularrTrustedSids {
    $sids = @($TabularrProgramFolderTrusted)
    try {
        $name = (New-Object System.Security.Principal.SecurityIdentifier 'S-1-5-32-544').Translate([System.Security.Principal.NTAccount]).Value.Split('\')[-1]
        $group = [ADSI]"WinNT://./$name,group"
        foreach ($member in @($group.psbase.Invoke('Members'))) {
            $bytes = $member.GetType().InvokeMember('objectSid', 'GetProperty', $null, $member, $null)
            $sids += (New-Object System.Security.Principal.SecurityIdentifier ($bytes, 0)).Value
        }
    } catch {
        # Without the members, an administrator's own account counts as untrusted, which
        # closes a folder that was safe already and costs only the time it takes.
    }
    return $sids
}

# Why a folder is open: an owner that is not trusted, or an Allow entry that gives an
# untrusted account a right in -Rights, on the folder or on what it holds.
function Get-TabularrFolderOpenings([string] $Path, [string[]] $Trusted, [int] $Rights = $TabularrChangeRights, [switch] $ThisFolderOnly) {
    $acl = (Get-Item -LiteralPath $Path -Force).GetAccessControl([System.Security.AccessControl.AccessControlSections]'Access, Owner')
    $openings = @()
    $owner = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    if ($Trusted -notcontains $owner) {
        $openings += "$Path is owned by $owner"
    }
    foreach ($rule in $acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if ($ThisFolderOnly -and ($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly)) { continue }
        $sid = $rule.IdentityReference.Value
        if ($Trusted -contains $sid) { continue }
        if (([int] $rule.FileSystemRights -band $Rights) -eq 0) { continue }
        $openings += "$sid may change $Path ($($rule.FileSystemRights))"
    }
    return $openings
}

# Each folder above -Path that an untrusted account owns or may move, nearest first.
function Get-TabularrParentOpenings([string] $Path, [string[]] $Trusted) {
    $openings = @()
    $parent = [System.IO.Path]::GetDirectoryName([System.IO.Path]::GetFullPath($Path))
    while ($parent) {
        if (Test-Path -LiteralPath $parent -PathType Container) {
            $openings += @(Get-TabularrFolderOpenings $parent $Trusted $TabularrMoveRights -ThisFolderOnly)
        }
        $parent = [System.IO.Path]::GetDirectoryName($parent)
    }
    return $openings
}

# Each link, junction or mount point in -Path or below, which icacls /T follows into the folder
# or file it names. Windows PowerShell lists a link without walking into it. A folder that
# cannot be listed in full is reported too, since a link may sit inside it.
function Get-TabularrFolderLinks([string] $Path) {
    $listErrors = @()
    $links = @(Get-ChildItem -LiteralPath $Path -Recurse -Force -Attributes ReparsePoint -ErrorAction SilentlyContinue -ErrorVariable listErrors |
        ForEach-Object { $_.FullName })
    foreach ($listError in $listErrors) {
        $links += "a folder Setup cannot list ($($listError.TargetObject))"
    }
    return $links
}

# Make Administrators own the folder and everything in it, give the folder Program
# Files' entries alone, and let everything in it inherit them. Returns '' or what failed.
function Close-TabularrProgramFolder([string] $Path, [string[]] $Trusted) {
    # icacls /T follows a link into the folder it names, so a link another account put here
    # would hand that folder to Administrators and reset its entries to its parent's, which
    # can open a protected folder to every account. Setup puts no link in a program folder.
    $links = @(Get-TabularrFolderLinks $Path)
    if ($links.Count -gt 0) { return "it holds a link to somewhere else, which Setup does not follow: $($links -join '; ')" }

    & icacls.exe $Path /setowner '*S-1-5-32-544' /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { return "icacls could not make Administrators own it (exit $LASTEXITCODE)" }

    # The root alone, with inheritable entries. With /T, /inheritance:r would leave every
    # file with no entries at all, as post-install.ps1 explains for the data root.
    & icacls.exe $Path /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-32-545:(OI)(CI)RX' '*S-1-15-2-1:(OI)(CI)RX' '*S-1-15-2-2:(OI)(CI)RX' /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { return "icacls could not replace the folder's entries (exit $LASTEXITCODE)" }

    # An entry someone added by hand outlives /inheritance:r, so every other granted entry goes.
    $kept = @('S-1-5-18', 'S-1-5-32-544', 'S-1-5-32-545', 'S-1-15-2-1', 'S-1-15-2-2')
    $acl = (Get-Item -LiteralPath $Path -Force).GetAccessControl([System.Security.AccessControl.AccessControlSections]::Access)
    $extra = @($acl.GetAccessRules($true, $false, [System.Security.Principal.SecurityIdentifier]) |
        Where-Object { $_.AccessControlType -eq [System.Security.AccessControl.AccessControlType]::Allow -and $kept -notcontains $_.IdentityReference.Value } |
        ForEach-Object { $_.IdentityReference.Value } | Select-Object -Unique)
    foreach ($sid in $extra) {
        & icacls.exe $Path /remove:g ('*' + $sid) /C /Q | Out-Null
        if ($LASTEXITCODE -ne 0) { return "icacls could not remove the entry for $sid (exit $LASTEXITCODE)" }
    }

    if (Get-ChildItem -LiteralPath $Path -Force -ErrorAction SilentlyContinue) {
        & icacls.exe (Join-Path $Path '*') /reset /T /C /Q | Out-Null
        if ($LASTEXITCODE -ne 0) { return "icacls could not reset what the folder holds (exit $LASTEXITCODE)" }
    }

    # The service manifest can hold the service account's password. The reset above gave it
    # Users read, so it goes back to SYSTEM, Administrators and the service's identity until
    # install-service.ps1 protects it again.
    $manifest = Join-Path $Path 'deploy\windows\service\tabularr.xml'
    if (Test-Path -LiteralPath $manifest -PathType Leaf) {
        & icacls.exe $manifest /inheritance:r /grant:r '*S-1-5-18:F' '*S-1-5-32-544:F' /C /Q | Out-Null
        if ($LASTEXITCODE -ne 0) { return "icacls could not close the service manifest (exit $LASTEXITCODE)" }
        # A machine without the service has no such identity, and the grant fails harmlessly.
        & icacls.exe $manifest /grant 'NT SERVICE\tabularr:R' /C /Q | Out-Null
    }

    $left = @(Get-TabularrFolderOpenings $Path $Trusted)
    if ($left.Count -gt 0) { return "it is still open: $($left -join '; ')" }
    return ''
}

if ($AppDir -ne '') {
    $lines = @()
    $code = 0
    try {
        if (-not (Test-Path -LiteralPath $AppDir)) {
            New-Item -ItemType Directory -Force -Path $AppDir | Out-Null
        }
        $trusted = Get-TabularrTrustedSids
        $openings = @(Get-TabularrFolderOpenings $AppDir $trusted)
        if ($openings.Count -eq 0) {
            $lines += "The program folder $AppDir is closed to accounts that are not administrators."
        } else {
            $lines += "The program folder $AppDir was open to other accounts: $($openings -join '; ')"
            $failure = Close-TabularrProgramFolder $AppDir $trusted
            if ($failure -ne '') {
                $lines += "Setup could not close it: $failure"
                $code = 1
            } else {
                $lines += 'Setup made Administrators its owner and closed it to accounts that are not administrators.'
                $code = 10
            }
        }
        foreach ($opening in Get-TabularrParentOpenings $AppDir $trusted) {
            $lines += "Warning: a folder above the program folder is open, so another account could move it: $opening"
        }
    } catch {
        $lines += "Setup could not check the program folder: $($_.Exception.Message)"
        $code = 1
    }
    if ($Report -ne '') {
        Set-Content -LiteralPath $Report -Value ($lines -join [Environment]::NewLine) -Encoding UTF8
    }
    exit $code
}
