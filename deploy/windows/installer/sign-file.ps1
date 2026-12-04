<#
.SYNOPSIS
    Signs Windows programs with Tabularr's certificate profile in Microsoft Artifact Signing.

.DESCRIPTION
    Each file is signed by the 64-bit signtool of the Windows SDK through Microsoft's Artifact
    Signing library, Azure.CodeSigning.Dlib.dll, with a SHA-256 digest and a timestamp from
    Microsoft's timestamp server, and is then checked: signtool verify /pa must pass, and Windows
    must call the signature Valid and timestamped. A file that fails any of that stops the script
    with exit code 1, so a build never goes on with a half-signed set.

    The signing file is a JSON file outside every repository with the account's endpoint, its name,
    the certificate profile, and the App Registration's tenant ID, client ID, and client secret.
    The three values of the App Registration reach signtool's own process alone, as the
    AZURE_TENANT_ID, AZURE_CLIENT_ID, and AZURE_CLIENT_SECRET variables that the library's
    EnvironmentCredential reads. They are never put on a command line or into this shell's
    environment, and every line signtool writes is printed with them hidden, because an Azure
    error message can name the tenant and the client.

    The metadata file the library reads excludes every other Azure credential, so signing never
    uses an Azure sign-in, a managed identity, or a cached token that happens to be on the computer.

.PARAMETER Config
    The signing file, which TABULARR_WINDOWS_SIGNING names.

.PARAMETER Path
    The file to sign. Every parameter is named, because powershell.exe -File passes a list as
    separate arguments, and one taken by its position would land in another parameter.

.PARAMETER CheckOnly
    Check the signing file, signtool, and the library, and sign nothing.

.PARAMETER SignTool
    The signtool.exe to run. Left out, it is the newest 64-bit one of the Windows SDK that is
    10.0.22621.755 or later, which Artifact Signing needs.

.PARAMETER Dlib
    The 64-bit Azure.CodeSigning.Dlib.dll. Left out, it is the one Microsoft's Artifact Signing
    Client Tools install under %LOCALAPPDATA%.

.EXAMPLE
    deploy\windows\installer\sign-file.ps1 -Config $env:TABULARR_WINDOWS_SIGNING -Path TabularrRun.exe
#>
[CmdletBinding(PositionalBinding = $false)]
param(
    [Parameter(Mandatory = $true)] [string] $Config,
    [string] $Path = '',
    [switch] $CheckOnly,
    [string] $SignTool,
    [string] $Dlib
)

$ErrorActionPreference = 'Stop'

$timestampUrl = 'http://timestamp.acs.microsoft.com'
$minimumSignTool = [version] '10.0.22621.755'

function Write-SignLog([string] $message) {
    Write-Host "[sign-file] $message"
}

# Reads the signing file and refuses one that misses a field. A message names the field and never
# its value.
function Read-SigningConfig([string] $file) {
    if ([string]::IsNullOrWhiteSpace($file) -or -not (Test-Path -LiteralPath $file -PathType Leaf)) {
        throw "The signing file '$file' does not exist. TABULARR_WINDOWS_SIGNING names it, as docs/PACKAGING.md `"Signing the Windows programs`" describes."
    }
    try {
        $json = [System.IO.File]::ReadAllText($file) | ConvertFrom-Json
    } catch {
        throw "The signing file $file is not valid JSON. Open it in Notepad and check its quotation marks, commas, and braces."
    }
    $values = @{}
    foreach ($field in @('endpoint', 'account', 'profile', 'tenant_id', 'client_id', 'client_secret')) {
        $value = "$($json.$field)".Trim()
        if ($value -eq '') { throw "The field $field of the signing file $file is empty." }
        $values[$field] = $value
    }
    if ($values['endpoint'] -notmatch '^https://[a-z0-9]+\.codesigning\.azure\.net/?$') {
        throw "The field endpoint of the signing file $file is not an Artifact Signing endpoint, such as https://wus2.codesigning.azure.net/."
    }
    foreach ($field in @('account', 'profile')) {
        if ($values[$field] -notmatch '^[A-Za-z0-9][A-Za-z0-9-]{1,62}$') {
            throw "The field $field of the signing file $file is not the name of an Artifact Signing $field."
        }
    }

    return [pscustomobject]@{
        Endpoint = $values['endpoint']; Account = $values['account']; Profile = $values['profile']
        TenantId = $values['tenant_id']; ClientId = $values['client_id']; ClientSecret = $values['client_secret']
    }
}

# The machine a program file is built for, read from its PE header: 0x8664 for 64-bit x86.
function Get-PeMachine([string] $file) {
    $stream = [System.IO.File]::OpenRead($file)
    try {
        $reader = New-Object System.IO.BinaryReader($stream)
        if ($stream.Length -lt 64 -or $reader.ReadUInt16() -ne 0x5A4D) { return 0 }
        $stream.Position = 0x3C
        $header = $reader.ReadInt32()
        if ($header -lt 0 -or $header + 6 -gt $stream.Length) { return 0 }
        $stream.Position = $header
        if ($reader.ReadUInt32() -ne 0x00004550) { return 0 }

        return [int] $reader.ReadUInt16()
    } finally {
        $stream.Dispose()
    }
}

# The newest 64-bit signtool of the Windows SDK that is new enough for Artifact Signing.
function Find-SignTool {
    $kits = Join-Path ${env:ProgramFiles(x86)} 'Windows Kits\10\bin'
    $found = @(Get-ChildItem -Path (Join-Path $kits '*\x64\signtool.exe') -ErrorAction SilentlyContinue |
            Where-Object { $_.VersionInfo.FileVersionRaw -ge $minimumSignTool } |
            Sort-Object { $_.VersionInfo.FileVersionRaw } |
            Select-Object -Last 1)
    if ($found.Count -eq 0) {
        throw "No 64-bit signtool.exe of version $minimumSignTool or later is under $kits. Install the Windows SDK's Signing Tools for Desktop Apps, or pass -SignTool."
    }

    return $found[0].FullName
}

function Find-Dlib {
    $dll = Join-Path $env:LOCALAPPDATA 'Microsoft\MicrosoftArtifactSigningClientTools\Azure.CodeSigning.Dlib.dll'
    if (-not (Test-Path -LiteralPath $dll -PathType Leaf)) {
        throw "Azure.CodeSigning.Dlib.dll is not at $dll. Install Microsoft's Artifact Signing Client Tools, as docs/PACKAGING.md `"Signing the Windows programs`" describes, or pass -Dlib."
    }

    return $dll
}

# The library is loaded into signtool's process, so both have to be 64-bit.
function Assert-SixtyFourBit([string] $file, [string] $what) {
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw "$what is not at $file." }
    $machine = Get-PeMachine $file
    if ($machine -ne 0x8664) {
        throw ("$what at $file is not a 64-bit program file (machine 0x{0:x4}), and the 64-bit signtool loads only the 64-bit Azure.CodeSigning.Dlib.dll." -f $machine)
    }
}

# Replaces each of the App Registration's values in $text with [hidden].
function Hide-SigningValues([string] $text, $config) {
    foreach ($value in @($config.ClientSecret, $config.ClientId, $config.TenantId)) {
        if (-not [string]::IsNullOrEmpty($value)) { $text = $text.Replace($value, '[hidden]') }
    }

    return $text
}

# Writes the metadata file the library reads, which holds no secret, and answers its path.
function New-SigningMetadata($config) {
    $metadata = [ordered]@{
        Endpoint               = $config.Endpoint
        CodeSigningAccountName = $config.Account
        CertificateProfileName = $config.Profile
        ExcludeCredentials     = @(
            'ManagedIdentityCredential', 'WorkloadIdentityCredential', 'SharedTokenCacheCredential',
            'VisualStudioCredential', 'VisualStudioCodeCredential', 'AzureCliCredential',
            'AzurePowerShellCredential', 'AzureDeveloperCliCredential', 'InteractiveBrowserCredential'
        )
    }
    $file = Join-Path ([System.IO.Path]::GetTempPath()) ('tabularr-signing-' + [guid]::NewGuid().ToString('N') + '.json')
    [System.IO.File]::WriteAllText($file, ($metadata | ConvertTo-Json), (New-Object System.Text.UTF8Encoding($false)))

    return $file
}

# Quotes one argument for a Windows command line.
function ConvertTo-Argument([string] $value) {
    if ($value -ne '' -and $value -notmatch '[\s"]') { return $value }

    return '"' + ($value -replace '(\\*)"', '$1$1\"' -replace '(\\+)$', '$1$1') + '"'
}

# Runs signtool with $arguments, handing the App Registration's three values to its process alone,
# and answers its exit code and what it wrote, with those values hidden.
function Invoke-SignTool([string] $signTool, [string[]] $arguments, $config) {
    $start = New-Object System.Diagnostics.ProcessStartInfo
    $start.FileName = $signTool
    $start.Arguments = (@($arguments | ForEach-Object { ConvertTo-Argument $_ }) -join ' ')
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $start.EnvironmentVariables['AZURE_TENANT_ID'] = $config.TenantId
    $start.EnvironmentVariables['AZURE_CLIENT_ID'] = $config.ClientId
    $start.EnvironmentVariables['AZURE_CLIENT_SECRET'] = $config.ClientSecret
    $process = [System.Diagnostics.Process]::Start($start)
    try {
        $output = $process.StandardOutput.ReadToEndAsync()
        $errors = $process.StandardError.ReadToEndAsync()
        $process.WaitForExit()
        $text = ($output.Result + $errors.Result).Trim()

        return [pscustomobject]@{ Status = $process.ExitCode; Text = (Hide-SigningValues $text $config) }
    } finally {
        $process.Dispose()
    }
}

# Refuses a file Windows does not call validly signed and timestamped, and answers the signer.
function Assert-SignedAndTimestamped([string] $file) {
    $signature = Get-AuthenticodeSignature -LiteralPath $file
    if ("$($signature.Status)" -ne 'Valid') {
        throw "$file is not validly signed after signtool signed it: Windows calls its signature $($signature.Status). $($signature.StatusMessage)"
    }
    if ($null -eq $signature.TimeStamperCertificate) {
        throw "$file is signed but carries no timestamp, so its signature would stop being valid when the certificate expires in three days."
    }

    return $signature.SignerCertificate.Subject
}

function Invoke-SignFile([string] $file, [string] $signTool, [string] $dlib, [string] $metadata, $config) {
    $sign = @('sign', '/fd', 'SHA256', '/tr', $timestampUrl, '/td', 'SHA256', '/dlib', $dlib, '/dmdf', $metadata, $file)
    $run = $null
    # The timestamp server and the signing service each refuse a request now and then, so a refused
    # signing is tried three times. A file signtool did not sign is unchanged, so a retry starts clean.
    foreach ($attempt in 1..3) {
        $run = Invoke-SignTool $signTool $sign $config
        if ($run.Status -eq 0) { break }
        Write-SignLog "signtool could not sign $file on attempt $attempt (exit $($run.Status))"
        if ($attempt -lt 3) { Start-Sleep -Seconds (5 * $attempt) }
    }
    if ($run.Status -ne 0) {
        throw "signtool could not sign $file (exit $($run.Status)). $($run.Text)"
    }
    $verify = Invoke-SignTool $signTool @('verify', '/pa', $file) $config
    if ($verify.Status -ne 0) {
        throw "signtool verify /pa refuses $file (exit $($verify.Status)). $($verify.Text)"
    }
    $signer = Assert-SignedAndTimestamped $file
    Write-SignLog "signed $(Split-Path -Leaf $file), by $signer, with a timestamp"
}

# The script's own run, which the tests leave out when they dot-source the functions above.
if ($MyInvocation.InvocationName -ne '.') {
    $metadata = $null
    try {
        $settings = Read-SigningConfig $Config
        if ([string]::IsNullOrWhiteSpace($SignTool)) { $SignTool = Find-SignTool }
        if ([string]::IsNullOrWhiteSpace($Dlib)) { $Dlib = Find-Dlib }
        # A signtool passed as a .cmd file is a test's stand-in, which has no PE header to read.
        if ([System.IO.Path]::GetExtension($SignTool) -eq '.exe') { Assert-SixtyFourBit $SignTool 'signtool.exe' }
        Assert-SixtyFourBit $Dlib 'Azure.CodeSigning.Dlib.dll'
        if ($CheckOnly) {
            Write-SignLog "signing with the certificate profile $($settings.Profile) of the account $($settings.Account), through $SignTool"
            exit 0
        }
        if ([string]::IsNullOrWhiteSpace($Path)) { throw 'Name the file to sign with -Path.' }
        if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { throw "$Path does not exist, so it cannot be signed." }
        $metadata = New-SigningMetadata $settings
        Invoke-SignFile (Get-Item -LiteralPath $Path).FullName $SignTool $Dlib $metadata $settings
    } catch {
        [Console]::Error.WriteLine("[sign-file] $($_.Exception.Message)")
        exit 1
    } finally {
        if ($null -ne $metadata) { Remove-Item -LiteralPath $metadata -Force -ErrorAction SilentlyContinue }
    }
    exit 0
}
