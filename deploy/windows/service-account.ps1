<#
.SYNOPSIS
    Renders and checks the account the Tabularr service runs as.

.DESCRIPTION
    Dot-sourced by install-service.ps1, which renders the account and reads it back, and by
    installer\build-installer.ps1, which refuses to ship a WinSW that would not read it.

    It also writes the two grants the service's security descriptor carries: the stop its own
    account needs, and the start, stop and query that let the user who installed Tabularr
    control it from the tray without a UAC prompt.

    The installer ships WinSW 2, which reads the account from <domain> and <user> and ignores
    WinSW 3's <username>. A manifest in the other form registers the service on LocalSystem
    while every step reports success. On a Windows 11 lab clone on 2026-10-10 the service
    stayed on LocalSystem that way, and the <domain> and <user> form put it on the account.
#>

# The WinSW major version whose <serviceaccount> form Get-ServiceAccountElement renders.
$TabularrWinSwMajor = 2

# The SIDs of the accounts the SCM spells in more than one way.
$TabularrWellKnownServiceSids = @{
    'localsystem'                 = 'S-1-5-18'
    'nt authority\system'         = 'S-1-5-18'
    'nt authority\localservice'   = 'S-1-5-19'
    'nt authority\local service'  = 'S-1-5-19'
    'nt authority\networkservice' = 'S-1-5-20'
    'nt authority\network service' = 'S-1-5-20'
}

# The name the service is registered under, which its own SID is derived from.
$TabularrServiceName = 'tabularr'

# The SID of NT SERVICE\tabularr, the service's own identity. Windows derives it from the
# service's name: S-1-5-80 and the SHA-1 of the upper-cased name in UTF-16, read as five
# 32-bit numbers. Computing it needs no registered service, so the grants that come before
# registration can name it.
function Get-TabularrServiceSid([string] $name = $TabularrServiceName) {
    $bytes = [System.Text.Encoding]::Unicode.GetBytes($name.ToUpperInvariant())
    $sha1 = [System.Security.Cryptography.SHA1]::Create()
    try {
        $hash = $sha1.ComputeHash($bytes)
    } finally {
        $sha1.Dispose()
    }
    $parts = for ($i = 0; $i -lt 20; $i += 4) { [System.BitConverter]::ToUInt32($hash, $i) }

    return 'S-1-5-80-' + ($parts -join '-')
}

# Makes Windows put NT SERVICE\tabularr in the service's token, and reads it back. Every folder
# grant goes to that identity rather than to the account the service runs as, so another
# program running as NetworkService is granted nothing. WinSW 2 has no element for it, and a
# registration WinSW replaces starts at SERVICE_SID_TYPE_NONE, so each registration sets it.
function Enable-TabularrServiceSid {
    & sc.exe sidtype $TabularrServiceName unrestricted | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "sc.exe sidtype $TabularrServiceName unrestricted failed with exit $LASTEXITCODE."
    }
    $answer = (& sc.exe qsidtype $TabularrServiceName) -join ' '
    if ($answer -notmatch 'SERVICE_SID_TYPE:\s*UNRESTRICTED') {
        throw "The $TabularrServiceName service's SID type reads '$answer' after it was set to unrestricted, so the service would reach none of the folders granted to NT SERVICE\$TabularrServiceName."
    }
}

# An NT AUTHORITY or NT SERVICE built-in has no password, and passing one makes WinSW fail
# the logon.
function Test-BuiltInServiceAccount([string] $account) {
    return $account -match '^(NT AUTHORITY|NT SERVICE)\\'
}

# The <serviceaccount> element in WinSW 2's form, or '' to leave the service on LocalSystem.
#
# WinSW wants the account qualified. A bare "media" is read as a domain-less name and the
# logon fails with a message naming neither the account nor the reason, so it is refused here.
function Get-ServiceAccountElement([string] $account, [string] $password) {
    if ([string]::IsNullOrWhiteSpace($account)) {
        return ''
    }
    if ($account -notmatch '^(?<domain>[^\\]+)\\(?<user>[^\\]+)$') {
        throw "-ServiceAccount must be qualified: '.\$account' for a local account, 'DOMAIN\$account' for a domain one."
    }
    $domain = $Matches['domain']
    $user = $Matches['user']

    $isBuiltIn = Test-BuiltInServiceAccount $account
    if ($isBuiltIn -and -not [string]::IsNullOrEmpty($password)) {
        throw "-ServicePassword must be omitted for the built-in account $account, which has none."
    }
    if (-not $isBuiltIn -and [string]::IsNullOrEmpty($password)) {
        throw "-ServicePassword is required for $account. Only NT AUTHORITY built-ins may omit it."
    }

    $lines = @('<serviceaccount>')
    $lines += '    <domain>' + [System.Security.SecurityElement]::Escape($domain) + '</domain>'
    $lines += '    <user>' + [System.Security.SecurityElement]::Escape($user) + '</user>'
    if (-not $isBuiltIn) {
        $lines += '    <password>' + [System.Security.SecurityElement]::Escape($password) + '</password>'
    }
    # WinSW grants SeServiceLogonRight itself; without it Windows refuses the logon.
    $lines += '    <allowservicelogon>true</allowservicelogon>'
    $lines += '</serviceaccount>'

    return ($lines -join "`n    ")
}

# The account and password a rendered manifest names, as @{ Account; Password }, or $null.
#
# The SCM never hands a service's password back, and WinSW reads it from the manifest alone,
# so this file is the one place a re-registration can take it from.
function Get-ManifestServiceAccount([string] $manifestPath) {
    if ([string]::IsNullOrWhiteSpace($manifestPath) -or -not (Test-Path -LiteralPath $manifestPath)) {
        return $null
    }
    try {
        [xml] $document = [System.IO.File]::ReadAllText($manifestPath)
    } catch {
        return $null
    }
    $element = $document.service.serviceaccount
    if ($null -eq $element) {
        return $null
    }
    $domain = [string] $element.domain
    $user = [string] $element.user
    if ([string]::IsNullOrWhiteSpace($domain) -or [string]::IsNullOrWhiteSpace($user)) {
        return $null
    }
    return @{ Account = "$domain\$user"; Password = [string] $element.password }
}

# The SID an account name stands for, or $null when this machine cannot resolve it.
function Get-ServiceAccountSid([string] $account) {
    $known = $TabularrWellKnownServiceSids[$account.ToLowerInvariant()]
    if ($known) {
        return $known
    }
    $name = $account -replace '^\.\\', ($env:COMPUTERNAME + '\')
    try {
        return ([System.Security.Principal.NTAccount]::new($name)).Translate([System.Security.Principal.SecurityIdentifier]).Value
    } catch {
        return $null
    }
}

# Whether the SCM's StartName for the service is the account asked for. An empty $expected
# means LocalSystem. Names that do not resolve on this machine are compared as names.
function Test-ServiceRunsAs([string] $expected, [string] $startName) {
    if ([string]::IsNullOrWhiteSpace($expected)) {
        $expected = 'LocalSystem'
    }
    $expectedSid = Get-ServiceAccountSid $expected
    $actualSid = Get-ServiceAccountSid $startName
    if ($expectedSid -and $actualSid) {
        return $expectedSid -eq $actualSid
    }
    $local = $env:COMPUTERNAME + '\'
    return ($expected -replace '^\.\\', $local) -ieq ($startName -replace '^\.\\', $local)
}

# The service rights each grant carries, as access masks. In a service's SDDL, CC is
# SERVICE_QUERY_CONFIG, LC SERVICE_QUERY_STATUS, SW SERVICE_ENUMERATE_DEPENDENTS, RP
# SERVICE_START, WP SERVICE_STOP and LO SERVICE_INTERROGATE.
#
# Neither mask carries DC, SERVICE_CHANGE_CONFIG, nor SD, WD, WO, GA or GW. The configuration
# names the program and the account, so an account that may change it can point the service
# at a program of its own and run that program as SYSTEM.
$TabularrServiceStopRights = 0xA4       # LCWPLO
$TabularrServiceControlRights = 0xBD    # CCLCSWRPWPLO
$TabularrServiceForbiddenRights = 0x500D0002   # DC, SD, WD, WO, GA and GW

# The SIDs that name a service account rather than a person. A grant to one of them is
# skipped, because each already controls the service or runs it.
$TabularrServiceSids = @('S-1-5-18', 'S-1-5-19', 'S-1-5-20')

# The service's SDDL with an ACE that grants one SID the rights in $mask, unchanged when an
# allow ACE for that SID already grants all of them. The new ACE goes after any deny ACEs,
# which keeps the DACL in canonical order.
function Add-ServiceAce([string] $sddl, [string] $sid, [int] $mask) {
    if (($mask -band $TabularrServiceForbiddenRights) -ne 0) {
        throw "Refusing to grant rights that change the service's configuration: 0x$($mask.ToString('X'))"
    }
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor $sddl
    $dacl = $descriptor.DiscretionaryAcl
    if ($null -eq $dacl) {
        throw "The service's security descriptor has no DACL to add to: $sddl"
    }
    $target = New-Object System.Security.Principal.SecurityIdentifier $sid
    $at = 0
    foreach ($ace in $dacl) {
        if ($ace -isnot [System.Security.AccessControl.CommonAce]) { continue }
        if ($ace.AceQualifier -eq [System.Security.AccessControl.AceQualifier]::AccessDenied) {
            $at++
            continue
        }
        if ($ace.AceQualifier -eq [System.Security.AccessControl.AceQualifier]::AccessAllowed `
            -and $ace.SecurityIdentifier -eq $target -and ($ace.AccessMask -band $mask) -eq $mask) {
            return $sddl
        }
    }
    $dacl.InsertAce($at, (New-Object System.Security.AccessControl.CommonAce (
        [System.Security.AccessControl.AceFlags]::None,
        [System.Security.AccessControl.AceQualifier]::AccessAllowed,
        $mask, $target, $false, $null)))
    return $descriptor.GetSddlForm([System.Security.AccessControl.AccessControlSections]::All)
}

# The SIDs holding the control grant in an SDDL, so a registration that is replaced can hand
# them to the new one. An ACE counts when it allows exactly the control rights, which is the
# ACE Grant-ServiceControlToSids writes. An empty SDDL holds none.
function Get-ServiceControlSids([string] $sddl) {
    if ([string]::IsNullOrWhiteSpace($sddl)) {
        return @()
    }
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor $sddl
    $sids = @()
    foreach ($ace in $descriptor.DiscretionaryAcl) {
        if ($ace -is [System.Security.AccessControl.CommonAce] `
            -and $ace.AceQualifier -eq [System.Security.AccessControl.AceQualifier]::AccessAllowed `
            -and $ace.AccessMask -eq $TabularrServiceControlRights) {
            $sids += $ace.SecurityIdentifier.Value
        }
    }
    return $sids
}

# The tabularr service's SDDL, or '' when no service is registered.
function Get-ServiceSddl {
    $sddl = ((& sc.exe sdshow tabularr) | Where-Object { $_ }) -join ''
    if ($LASTEXITCODE -ne 0) {
        return ''
    }
    return $sddl
}

# Writes the service's SDDL, or does nothing when it is unchanged.
function Set-ServiceSddl([string] $before, [string] $after) {
    if ($after -eq $before) {
        return
    }
    & sc.exe sdset tabularr $after | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "sc.exe sdset tabularr failed with exit $LASTEXITCODE."
    }
}

# Lets the service's own identity stop the service, so run-app.ps1 can end a refused start and
# the in-app Shut down. WinSW 2 reports a stop of its own only with full access to the service
# manager, which an account that is not an administrator does not have, and the service then
# stays Running with nothing in it. The grant names NT SERVICE\tabularr rather than the
# account, so another program running as NetworkService cannot stop Tabularr. LocalSystem can
# stop it already.
function Grant-ServiceStopToServiceSid([string] $account) {
    if (Test-ServiceRunsAs '' $account) {
        return
    }
    $sddl = Get-ServiceSddl
    if ($sddl -eq '') {
        throw 'sc.exe sdshow tabularr found no service to grant.'
    }
    Set-ServiceSddl $sddl (Add-ServiceAce $sddl (Get-TabularrServiceSid) $TabularrServiceStopRights)
}

# Lets each SID start, stop and query the service, so the tray and the Start menu shortcut
# control it from that user's own process with no UAC prompt. A service account SID is
# skipped. Returns the SIDs it granted.
function Grant-ServiceControlToSids([string[]] $sids) {
    $sddl = Get-ServiceSddl
    if ($sddl -eq '') {
        throw 'sc.exe sdshow tabularr found no service to grant.'
    }
    $granted = $sddl
    $grantees = @()
    foreach ($sid in ($sids | Where-Object { $_ } | Select-Object -Unique)) {
        if ($TabularrServiceSids -contains $sid) {
            continue
        }
        $granted = Add-ServiceAce $granted $sid $TabularrServiceControlRights
        $grantees += $sid
    }
    Set-ServiceSddl $sddl $granted
    return $grantees
}

# Whether a WinSW file version is the major version this script renders the account for.
function Test-WinSwReadsServiceAccount([string] $fileVersion) {
    $parsed = $null
    if (-not [version]::TryParse(($fileVersion -replace '[^0-9.].*$', ''), [ref] $parsed)) {
        return $false
    }
    return $parsed.Major -eq $TabularrWinSwMajor
}

# Stops when a winsw.exe would ignore the account this script renders.
function Assert-WinSwReadsServiceAccount([string] $winSw) {
    $fileVersion = (Get-Item -LiteralPath $winSw).VersionInfo.FileVersion
    if (-not (Test-WinSwReadsServiceAccount $fileVersion)) {
        throw ("$winSw is WinSW $fileVersion. The service account is rendered in WinSW " +
            "$TabularrWinSwMajor's <domain> and <user>, which another major version ignores, " +
            "and the service would run as LocalSystem. Use WinSW $TabularrWinSwMajor.x, " +
            "WinSW.NET461.exe from https://github.com/winsw/winsw/releases.")
    }
}
