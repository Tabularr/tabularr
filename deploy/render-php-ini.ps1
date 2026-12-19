<#
.SYNOPSIS
    Render deploy\php.windows.ini for this machine's FrankenPHP bundle, and say where the
    result lives so the caller can point PHPRC at it.

.DESCRIPTION
    Dot-source this and call Initialize-TabularrPhpIni. Two callers need the rendered
    ini and they run at different moments:

      - deploy\run-app.ps1, before every launch of the server.
      - deploy\windows\installer\post-install.ps1, before it runs any of the app's CLI
        entry points, including bin\install-tool.php, which needs ext-curl and the CA
        bundle and would otherwise die on an undefined curl_init().

    The FrankenPHP Windows bundle ships no compiled-in extensions and no CA store, so a
    `frankenphp php-cli` invocation with no PHPRC has no sqlite3, no curl and no way to
    validate a certificate. It reports that as an ordinary PHP fatal about an undefined
    function, which reads as an application bug rather than a missing ini. Anything that
    shells out to the bundled runtime for real work renders first and sets PHPRC.

    There is one authority rather than a copy in each caller. The rendering has two
    substitutions. The CA bundle names a path whose absence produces a worse outcome than
    leaving the setting out, so it is written only once the path has been checked. The
    OPcache segment id is new on every render, which is every server start. The extension
    folder is not one of them, because the template names it relative to the PHP binary, as
    its comment says.

    Before it writes anything, the renderer checks that every extension the template loads is
    in the bundle's extension folder, and stops with a sentence naming each missing file when
    one is not, so PHP never starts without one of them, and a file that antivirus took away
    is named where the person reads why Tabularr did not start.
#>

# Writes the authorities Tabularr's PHP trusts on Windows into $Target: the shipped bundle at
# $CaBundle, then each certificate of the Windows root stores that may vouch for a server, and
# returns how many certificates it added. The root stores alone are read, because libcurl's own
# read of the Windows store takes the CA stores too, where any program of the same account can put
# a self-signed certificate without a question, and OpenSSL then trusts it as a root while Windows
# calls it UntrustedRoot. Each certificate is written only when Windows itself accepts it as a
# root for server authentication today, so one that has expired, that names uses without server
# authentication, whose purposes a person turned off in its properties, that a Disallowed store
# holds, or that Windows distrusts through its own list of distrusted roots is left out, and each
# one is written once. The certificate's extended key usage alone cannot tell a root whose
# purposes were turned off from one valid for every purpose, because both read as an empty list,
# which is why Windows judges each one. The file is written beside the ini and renamed into place
# by Move-TabularrFileIntoPlace, so a PHP that reads it meanwhile reads the old file or the new
# one. A store that cannot be read is left out with a warning that names it and why, because the roots it holds are
# then not trusted, and HTTPS to a server one of them vouches for fails. With -OnlyWhenChanged the
# file is written only when what it holds changed, which the supervisor uses while the server
# runs, so a root added to Windows or removed from it counts within a minute rather than from the
# next start. Each request reads the file again, so a running server takes the new file at once.
function Write-TabularrTrustedRoots {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $CaBundle,
        [Parameter(Mandatory = $true)] [string] $Target,
        [string[]] $Stores = @('Cert:\LocalMachine\Root', 'Cert:\LocalMachine\AuthRoot', 'Cert:\CurrentUser\Root'),
        [switch] $OnlyWhenChanged
    )

    $builder = New-Object System.Text.StringBuilder
    $bundle = [System.IO.File]::ReadAllText($CaBundle)
    [void]$builder.Append($bundle)
    if ($bundle.Length -gt 0 -and -not $bundle.EndsWith("`n")) {
        [void]$builder.Append("`n")
    }
    $seen = @{}
    $now = Get-Date
    $added = 0
    foreach ($store in $Stores) {
        try {
            $certificates = @(Get-ChildItem -Path $store -ErrorAction Stop)
        } catch {
            $warning = "[php-ini] WARNING: the Windows certificate store $store could not be read, so the roots it holds are not trusted for HTTPS: $($_.Exception.Message)"
            # The supervisor's Write-Log also writes the line into its own log file, which is the
            # only log the Desktop shape keeps, and every other caller writes it to its console.
            if (Get-Command -Name Write-Log -CommandType Function -ErrorAction SilentlyContinue) {
                Write-Log $warning
            } else {
                Write-Host $warning
            }
            continue
        }
        foreach ($cert in $certificates) {
            if ($cert -isnot [System.Security.Cryptography.X509Certificates.X509Certificate2]) {
                continue
            }
            if ($cert.NotAfter -lt $now -or $seen.ContainsKey($cert.Thumbprint)) {
                continue
            }
            $seen[$cert.Thumbprint] = $true
            $chain = New-TabularrRootChain
            $trusted = $chain.Build($cert)
            $chain.Reset()
            if (-not $trusted) {
                continue
            }
            $base64 = [Convert]::ToBase64String($cert.RawData)
            [void]$builder.Append("-----BEGIN CERTIFICATE-----`n")
            for ($i = 0; $i -lt $base64.Length; $i += 64) {
                [void]$builder.Append($base64.Substring($i, [Math]::Min(64, $base64.Length - $i))).Append("`n")
            }
            [void]$builder.Append("-----END CERTIFICATE-----`n")
            $added++
        }
    }

    $text = $builder.ToString()
    if ($OnlyWhenChanged -and (Test-Path -LiteralPath $Target -PathType Leaf) -and
        [string]::Equals([System.IO.File]::ReadAllText($Target), $text, [System.StringComparison]::Ordinal)) {
        return -1
    }
    $partial = $Target + '.' + [guid]::NewGuid().ToString('N').Substring(0, 8) + '.tmp'
    try {
        [System.IO.File]::WriteAllText($partial, $text)
    } catch {
        Remove-Item -LiteralPath $partial -Force -ErrorAction SilentlyContinue
        throw
    }
    Move-TabularrFileIntoPlace -Source $partial -Target $Target
    return $added
}

# The chain Write-TabularrTrustedRoots judges each root with: valid for server authentication, with
# no flag that lets a fault pass, and no revocation check, because a self-signed root has no authority
# above it to ask. When Windows' lists of trusted and distrusted roots are out of date, building a chain
# makes Windows fetch new ones from Windows Update, and on a network that drops the request rather than
# refusing it Windows waited up to 12 s for that fetch, which every start of the Server waited with it.
# So the chain lets Windows wait one second for each list it fetches, which is longer than such a fetch
# took on a computer online, and a list it could not fetch in time stays as Windows has it, as it does
# on a computer that is offline, and is fetched again the next time a root is judged.
function New-TabularrRootChain {
    $chain = New-Object System.Security.Cryptography.X509Certificates.X509Chain
    $chain.ChainPolicy.RevocationMode = [System.Security.Cryptography.X509Certificates.X509RevocationMode]::NoCheck
    $chain.ChainPolicy.UrlRetrievalTimeout = [TimeSpan]::FromMilliseconds(1000)
    [void]$chain.ChainPolicy.ApplicationPolicy.Add((New-Object System.Security.Cryptography.Oid '1.3.6.1.5.5.7.3.1'))
    return ,$chain
}

# Moves the file at $Source into the place of the file at $Target in one rename, so a process that
# opens $Target meanwhile reads the old file or the new one and never finds none. Move-Item -Force
# in Windows PowerShell deletes the target before it moves the new file in, and a reader that opened
# the file between the two found none, which fails a cURL handshake that reads the file of trusted
# roots then. MoveFileEx renames over the target, which Windows refuses while a reader holds the
# target open without sharing deletion, as OpenSSL does while it reads the file, so the rename is
# tried again for about a second. A rename that still fails removes $Source and throws, so the
# target stays as it was and no partial file is left behind.
function Move-TabularrFileIntoPlace {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $Source,
        [Parameter(Mandatory = $true)] [string] $Target
    )

    if (-not ('TabularrFileRename' -as [type])) {
        Add-Type -TypeDefinition @'
    using System.Runtime.InteropServices;
    public static class TabularrFileRename {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        static extern bool MoveFileExW(string existing, string replacement, int flags);
        // MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH. The answer is 0, or the Windows error.
        public static int Over(string source, string target) {
            return MoveFileExW(source, target, 0x1 | 0x8) ? 0 : Marshal.GetLastWin32Error();
        }
    }
'@
    }
    for ($attempt = 1; ; $attempt++) {
        $code = [TabularrFileRename]::Over($Source, $Target)
        if ($code -eq 0) {
            return
        }
        # 5 is access denied and 32 a sharing violation, which a reader that holds the file causes.
        if ($attempt -ge 20 -or ($code -ne 5 -and $code -ne 32)) {
            Remove-Item -LiteralPath $Source -Force -ErrorAction SilentlyContinue
            throw "$Target could not be replaced, Windows error $code."
        }
        Start-Sleep -Milliseconds 50
    }
}

# The extension files the template at $Template loads, each as the full path at which the PHP
# beside $FrankenPhpExe looks for it. A relative extension_dir is resolved against the bundle's
# folder, which is where Windows looks first for the program it started, and a name written
# without its file name, such as `extension=gd`, is spelled as PHP spells it, `php_gd.dll`.
function Get-TabularrPhpExtensionFiles {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $FrankenPhpExe,
        [Parameter(Mandatory = $true)] [string] $Template
    )

    $bundleDir = Split-Path -Parent $FrankenPhpExe
    $extensionDir = Join-Path $bundleDir 'ext'
    $names = @()
    foreach ($line in [System.IO.File]::ReadAllLines($Template, (New-Object System.Text.UTF8Encoding($false)))) {
        if ($line -match '^\s*extension_dir\s*=\s*"?([^";]+?)"?\s*(;.*)?$') {
            $named = $Matches[1].Trim()
            $extensionDir = if ([System.IO.Path]::IsPathRooted($named)) { $named } else { Join-Path $bundleDir $named }
        } elseif ($line -match '^\s*extension\s*=\s*"?([^";]+?)"?\s*(;.*)?$') {
            $name = $Matches[1].Trim()
            if ($name -notmatch '\.dll$') {
                $name = "php_$name.dll"
            }
            $names += $name
        }
    }
    return @($names | ForEach-Object {
        if ([System.IO.Path]::IsPathRooted($_)) { $_ } else { Join-Path $extensionDir $_ }
    })
}

# A sentence that says which extension files of the bundle are missing and what to do, or an
# empty string when every file the template loads is there. run-app.ps1 refuses a start with
# it, post-install.ps1 stops Setup with it, and Initialize-TabularrPhpIni throws it.
function Get-TabularrPhpExtensionProblem {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $FrankenPhpExe,
        [Parameter(Mandatory = $true)] [string] $AppRoot
    )

    $template = Join-Path $AppRoot 'deploy\php.windows.ini'
    if (-not (Test-Path -LiteralPath $template)) {
        return ''
    }
    $missing = @(Get-TabularrPhpExtensionFiles -FrankenPhpExe $FrankenPhpExe -Template $template |
        Where-Object { -not (Test-Path -LiteralPath $_ -PathType Leaf) })
    if ($missing.Count -eq 0) {
        return ''
    }
    # ASCII only inside the strings, for the reason Initialize-TabularrPhpIni gives below.
    if ($missing.Count -eq 1) {
        $files = "the file $($missing[0])"
        $restore = 'Antivirus may have quarantined it: check its logs, restore the file'
    } else {
        $files = 'the files ' + ($missing -join ', ')
        $restore = 'Antivirus may have quarantined them: check its logs, restore the files'
    }
    return ("Tabularr was not started, because its PHP runtime is missing $files. " +
        "$restore, and exclude $AppRoot. Running Setup again also puts every file of Tabularr back.")
}

# Renders the ini for $FrankenPhpExe's bundle into $DataDir and returns the directory to
# put in PHPRC. It throws when the template is missing, because without it nothing that
# needs an extension can run and continuing would move the failure somewhere less legible.
function Initialize-TabularrPhpIni {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)] [string] $FrankenPhpExe,
        [Parameter(Mandatory = $true)] [string] $DataDir,
        [Parameter(Mandatory = $true)] [string] $AppRoot
    )

    $bundleDir = Split-Path -Parent $FrankenPhpExe
    $template = Join-Path $AppRoot 'deploy\php.windows.ini'
    if (-not (Test-Path $template)) {
        # ASCII only inside a double-quoted PowerShell string. These files are BOM-less
        # UTF-8, Windows PowerShell 5.1 decodes .ps1 as the ANSI codepage, and an em dash's
        # third UTF-8 byte, 0x94, is CP1252's closing curly quote, which ends the string
        # early and makes the whole script a parse error.
        throw "Missing $template - the FrankenPHP Windows bundle ships no extensions, so Tabularr cannot boot without it."
    }

    $extensionProblem = Get-TabularrPhpExtensionProblem -FrankenPhpExe $FrankenPhpExe -AppRoot $AppRoot
    if ($extensionProblem -ne '') {
        throw $extensionProblem
    }

    $targetDir = Join-Path $DataDir 'runtime\php'
    if (-not (Test-Path $targetDir)) {
        New-Item -ItemType Directory -Path $targetDir -Force | Out-Null
    }

    # The CA bundle is rendered in only when it is there. An installed copy always has it,
    # because build-installer.ps1 stages cacert.pem beside frankenphp.exe, and a source
    # checkout pointed at a hand-downloaded bundle does not. Writing the setting
    # unconditionally is the worse failure: cURL rejects a cainfo path that does not exist
    # with CURLE_SSL_CACERT_BADFILE before it reaches the network, so a missing file breaks
    # HTTPS harder than no setting at all.
    $caBundle = Join-Path $bundleDir 'cacert.pem'
    if (Test-Path $caBundle) {
        # The bundle with the Windows root stores beside it, which libcurl's own read of the store
        # would take together with the CA stores. When that file cannot be written, the bundle alone
        # is named, and App\Core\Http\SystemCertificateStore then has libcurl read the store itself.
        $trusted = $caBundle
        try {
            $rootsFile = Join-Path $targetDir 'trusted-roots.pem'
            $added = Write-TabularrTrustedRoots -CaBundle $caBundle -Target $rootsFile
            $trusted = $rootsFile
            Write-Host "[php-ini] trusted roots: the bundle and $added certificates of the Windows root stores in $rootsFile"
        } catch {
            Write-Host "[php-ini] WARNING: the Windows root stores could not be written beside the bundle, so libcurl reads the store itself: $($_.Exception.Message)"
        }
        # PHP's ini reader takes a backslash before another backslash, a dollar sign, or a quote as
        # an escape, so each backslash is written twice and the path is read back as it is.
        $escaped = $trusted.Replace('\', '\\')
        $caLines = "curl.cainfo = `"$escaped`"" + [Environment]::NewLine + "openssl.cafile = `"$escaped`""
        Write-Host "[php-ini] CA bundle: $caBundle"
    } else {
        $caLines = '; No cacert.pem beside the bundle - outbound HTTPS will fail certificate validation.'
        Write-Host '[php-ini] WARNING: no cacert.pem beside the bundle; outbound HTTPS will fail certificate validation.'
    }

    # A new OPcache segment for this start. The template says why each server start gets its
    # own. OPcache builds the segment's name from the id, so a short GUID fragment is enough.
    $cacheId = 'tabularr-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
    $opcacheLines = "opcache.cache_id = $cacheId"

    # The opcache folder beside the ini holds a file cache nothing reads any more, about 18 MB.
    $staleFileCache = Join-Path $targetDir 'opcache'
    if (Test-Path -LiteralPath $staleFileCache) {
        Remove-Item -LiteralPath $staleFileCache -Recurse -Force -ErrorAction SilentlyContinue
    }

    # -Encoding UTF8 on the read, to match the BOM-less UTF-8 WriteAllText below. Without it
    # PS 5.1 decodes the template as the ANSI codepage and re-encodes it as UTF-8, so every
    # em dash in the comments comes out as three mojibake characters. That is harmless to
    # PHP, because it is all comment text, and it makes a reader distrust the rest of the
    # file at the moment they opened it to debug a start-up failure.
    $rendered = (Get-Content -Path $template -Raw -Encoding UTF8).Replace('{{OPCACHE_CACHE_ID}}', $opcacheLines)
    # String.Replace rather than -replace, which is a regex whose replacement treats `$`
    # specially, and this substitutes an absolute path already backslash-escaped above for
    # the ini parser. A directory containing a `$`, such as a UNC admin share, would
    # otherwise be mangled into a capture reference.
    $rendered = $rendered.Replace('{{CA_BUNDLE}}', $caLines)
    $target = Join-Path $targetDir 'php.ini'
    # WriteAllText rather than Set-Content -Encoding utf8, because PS 5.1's utf8 writes a
    # BOM and a BOM-prefixed php.ini is a parse hazard. This writes BOM-less UTF-8, which
    # also keeps a non-ASCII bundle path, such as a user-profile install, intact.
    [System.IO.File]::WriteAllText($target, $rendered)

    Write-Host "[php-ini] rendered for bundle $bundleDir -> $target"

    return $targetDir
}
