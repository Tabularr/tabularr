<#
.SYNOPSIS
    Asks Tabularr for its first page once, at the end of Setup, so the person's first page opens quickly.

.DESCRIPTION
    Microsoft Defender reads each new PHP file the first time a program opens it, so the first page
    after an install or an update waited about 12 seconds on a computer with two cores, against 3 to
    4 seconds on a later start of the same files. Setup runs this while its own progress still shows,
    so that wait happens here and not in front of the person. It changes no protection.

    It waits until Tabularr serves its pages, which after an update is once it has updated its
    database, asks for the page at the app's address, following the redirect to the sign-in page, and
    then for the stylesheets and scripts that page names. It stops at -Seconds,
    however far it got, so Setup never waits longer on an app that does not answer. It always exits 0,
    because a page not opened here only means the person's first page is slower, and it prints one line
    for Setup's log that says what it did and how long it took.

    post-install.ps1 runs it for the Windows service, after the service answers, and Setup runs it after
    an update from the app has started the Desktop shape's Server again.
#>
param(
    # The data root, whose config.json names the port. Ignored when -Port is given.
    [string] $DataDir = '',
    [int] $Port = 0,
    # How long this step may take in all, waiting for Tabularr included.
    [int] $Seconds = 90
)

$ErrorActionPreference = 'Continue'
$ProgressPreference = 'SilentlyContinue'
. (Join-Path $PSScriptRoot 'app-port.ps1')

# Whether an answer of /api/health says the app serves its pages. It answers 200 while it updates its
# database too, with 'running' as its status, and the page it shows then is the update's own, so only
# the status 'idle' counts.
function Test-TabularrHealthServesPages {
    param([int] $StatusCode, [string] $Content)

    if ($StatusCode -ne 200) {
        return $false
    }
    try {
        return [string] (ConvertFrom-Json -InputObject $Content -ErrorAction Stop).status -eq 'idle'
    } catch {
        return $false
    }
}

# Dot-sourced, it only defines the function above.
if ($MyInvocation.InvocationName -eq '.') {
    return
}

$clock = [System.Diagnostics.Stopwatch]::StartNew()
$port = $Port
if ($port -le 0) {
    $port = Get-TabularrPort -DataDir $DataDir
}

function Get-SecondsLeft {
    return [int][Math]::Floor($Seconds - $clock.Elapsed.TotalSeconds)
}

# Whether the app serves its pages, which it does not while it updates its database after an
# update. The first request after new files waits while Defender reads them, so it gets the time left.
function Test-ServingPages {
    $left = Get-SecondsLeft
    if ($left -lt 1) {
        return $false
    }
    try {
        $health = Invoke-WebRequest -Uri "http://127.0.0.1:$port/api/health" -UseBasicParsing -Proxy $null `
            -TimeoutSec $left -ErrorAction Stop
        return (Test-TabularrHealthServesPages -StatusCode $health.StatusCode -Content $health.Content)
    } catch {
        return $false
    }
}

while (-not (Test-ServingPages)) {
    if ((Get-SecondsLeft) -lt 2) {
        "Tabularr did not serve its pages on port $port within $Seconds seconds, so its first page was not opened."
        exit 0
    }
    Start-Sleep -Seconds 1
}
$answeredAfter = [int]$clock.Elapsed.TotalMilliseconds

# Any answer counts, because the page is asked for only so the files behind it are read once. A
# sign-in page, a redirect, and an error status all mean the app opened what that page needs.
$opened = 0
$content = ''
$left = Get-SecondsLeft
if ($left -ge 1) {
    try {
        $content = (Invoke-WebRequest -Uri "http://127.0.0.1:$port/" -UseBasicParsing -Proxy $null `
            -TimeoutSec $left -ErrorAction Stop).Content
        $opened++
    } catch {
        if ($_.Exception.Response) {
            $opened++
        }
    }
}
$pageAfter = [int]$clock.Elapsed.TotalMilliseconds

$assets = @([regex]::Matches([string]$content, '(?:src|href)="(/assets/[^"#]+)"') |
    ForEach-Object { $_.Groups[1].Value } | Select-Object -Unique)
foreach ($asset in $assets) {
    $left = Get-SecondsLeft
    if ($left -lt 1) {
        break
    }
    try {
        Invoke-WebRequest -Uri ("http://127.0.0.1:$port" + [System.Net.WebUtility]::HtmlDecode($asset)) `
            -UseBasicParsing -Proxy $null -TimeoutSec $left -ErrorAction Stop | Out-Null
        $opened++
    } catch {
        if ($_.Exception.Response) {
            $opened++
        }
    }
}

"Opened the first page of Tabularr on port ${port}: it answered after $answeredAfter ms, the page took " +
    ($pageAfter - $answeredAfter) + " ms, and $opened of " + (1 + $assets.Count) + " requests were answered in " +
    [int]$clock.Elapsed.TotalMilliseconds + " ms."
exit 0
