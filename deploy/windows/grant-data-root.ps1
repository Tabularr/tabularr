<#
.SYNOPSIS
    Grant one account access to the Tabularr data root, additively.

.DESCRIPTION
    Dot-source this file to get Grant-TabularrDataRootAccess. It exists because the
    data root's ACL is a place this deployment has already been badly wrong once, and
    there are now two callers that must widen it in exactly the same way:

      - install-service.ps1, when the service runs as a named account rather than
        LocalSystem (a library on a NAS);
      - install-logon-task.ps1, always, because a logon-mode app runs as the user and
        post-install.ps1 has just locked the root down to SYSTEM + Administrators.

    `/inheritance:r` and `/T` are never used here. Together they empty every child file's
    DACL while icacls exits 0 and prints "Failed processing 0 files", and post-install.ps1's
    comments hold the full account. This adds one inheritable ACE to the root, and to each
    folder a link below the root leads to, and touches nothing else. Existing children keep
    inheriting, because post-install.ps1 has reset them to inherit from the root. A grant a
    folder already carries is left alone, because granting it again has Windows rewrite the
    entries of every file below.

    Whatever account is granted here can read config.json, which holds the Mercure JWT
    signing keys and the auth policy, and the database, which holds the login credential.
    That follows from running the app as that account, and it is why the default install
    grants nobody: it is a trade the user makes on the installer's mode page.
#>

# Uses icacls's own principal spelling. LookupAccountName does not understand the `.\name`
# shorthand WinSW documents, so that one form is expanded; every other form (DOMAIN\user,
# MACHINE\user, NT AUTHORITY\LocalService) is already what icacls wants.
function ConvertTo-TabularrIcaclsPrincipal([string] $account) {
    if ($account.StartsWith('.\')) {
        return $env:COMPUTERNAME + '\' + $account.Substring(2)
    }

    return $account
}

# The folder a grant on the data root goes to: the data root itself, or the folder it leads to
# when it is a link, since a grant on a link reaches nothing in it. lock-data-root.ps1 closes
# that folder and reads it by the final path. It is dot-sourced inside this function, so its
# parameters and functions stay local here.
function Get-TabularrDataRootFolder([string] $Path) {
    . (Join-Path $PSScriptRoot 'installer\lock-data-root.ps1')
    if (-not (Test-Path -LiteralPath $Path) -or -not (Test-TabularrLink $Path)) {
        return $Path
    }
    $landing = Get-TabularrLinkLanding $Path

    return $(if ($landing -eq '') { $Path } else { $landing })
}

# The folder Get-TabularrDataRootFolder names and each one a link below it leads to, which
# lock-data-root.ps1 closes too. A link it refuses to follow is granted nothing.
function Get-TabularrDataRootFolders([string] $Path) {
    . (Join-Path $PSScriptRoot 'installer\lock-data-root.ps1')
    $folder = Get-TabularrDataRootFolder $Path
    if (-not (Test-Path -LiteralPath $folder)) {
        return @($folder)
    }
    $plan = Get-TabularrInnerFolders $folder
    if ($plan.Refusal -ne '') {
        return @($folder)
    }

    return @($folder) + @($plan.Folders | ForEach-Object { $_.Landing })
}

# Whether the folder already carries the grant. lock-data-root.ps1 is dot-sourced inside, as in
# Get-TabularrDataRootFolder. A folder whose entries cannot be read is granted.
function Test-TabularrDataRootGranted([string] $Folder, [string] $Principal, [string] $Rights) {
    . (Join-Path $PSScriptRoot 'installer\lock-data-root.ps1')
    try {
        return Test-TabularrFolderGrant $Folder (Get-TabularrAccountSid $Principal) $Rights
    } catch {
        return $false
    }
}

<#
.PARAMETER Account
    The principal to grant, qualified: `.\user`, `MACHINE\user`, `DOMAIN\user`, or an
    NT AUTHORITY built-in.

.PARAMETER DataDir
    The data root.

.PARAMETER Rights
    icacls rights letters. 'M' (modify) is enough for everything the app does and is what
    a logon-mode user gets; 'F' is used for a service account, matching what LocalSystem
    already has.

.OUTPUTS
    Nothing. A failure is reported and swallowed, because the caller is mid-install and a
    permissions problem reads better as a line in the transcript than as an install that
    stops halfway.
#>
function Grant-TabularrDataRootAccess {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $Account,
        [Parameter(Mandatory = $true)] [string] $DataDir,
        [string] $Rights = 'F',
        [string] $LogPrefix = '[grant-data-root]'
    )

    if ([string]::IsNullOrWhiteSpace($Account)) {
        return
    }

    $principal = ConvertTo-TabularrIcaclsPrincipal $Account
    foreach ($folder in @(Get-TabularrDataRootFolders $DataDir)) {
        if (Test-TabularrDataRootGranted $folder $principal $Rights) {
            Write-Host "$LogPrefix $principal already has $Rights on $folder"
            continue
        }
        Write-Host "$LogPrefix granting $principal $Rights on $folder"

        & icacls.exe $folder /grant ($principal + ':(OI)(CI)' + $Rights) /C /Q | Out-Null
        if ($LASTEXITCODE -ne 0) {
            Write-Host "$LogPrefix warning: could not grant $principal access to $folder (icacls exit $LASTEXITCODE); Tabularr will fail to read what it holds"
        }
    }
}
