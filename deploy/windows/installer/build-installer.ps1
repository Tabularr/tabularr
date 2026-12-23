<#
.SYNOPSIS
    Stage the payload and compile the Tabularr Windows installer.

.DESCRIPTION
    Produces one setup.exe holding the app, a production vendor/, FrankenPHP and WinSW, so
    the person installing it installs nothing else.

    It is staged rather than compiled from the working tree. The tree carries .git, tests/, a
    development data/ with a real database, .claude/ worktrees and node_modules, and shipping
    those ranges from wasteful to a data leak. Copying to a staging directory makes the
    payload an allowlist rather than an exclude list nobody re-checks.

.PARAMETER FrankenPhpDir
    The extracted FrankenPHP Windows bundle, the folder holding frankenphp.exe and ext\. Left out,
    the build takes the zip deploy\frankenphp.json pins. It downloads it from FrankenPHP's release,
    and from this release's own files when the one there is another, and keeps it in -CacheDir.

.PARAMETER WinSw
    Path to winsw.exe. See deploy\windows\README.md for where to get it.

.PARAMETER OutputDir
    Where the setup.exe lands. Defaults to deploy\windows\installer\dist.

.PARAMETER Iscc
    Path to Inno Setup's compiler. Found automatically if installed in the usual places.

.PARAMETER VcRedistDir
    A Microsoft.VC14x.CRT\x64 folder from a Visual Studio redistributable, found
    automatically under either Program Files\Microsoft Visual Studio. Its DLLs ship beside
    frankenphp.exe, because the FrankenPHP bundle does not carry them and a clean Windows
    install does not have them.

.PARAMETER SkipComposer
    Reuse the staging vendor/ from a previous run. It is for iterating on the .iss.

.PARAMETER ProviderKeys
    The JSON file holding the TMDB and TheTVDB project keys, `themoviedb` and `thetvdb`, which
    the installer carries. Defaults to the file TABULARR_PROVIDER_KEYS names. It lives outside
    every repository, and the build stops before staging anything without it.

.PARAMETER WithoutProviderKeys
    Build an installer that carries neither project key, and read no key file. Its TMDB and
    TheTVDB connections ask for the user's own keys, and no release takes it.

.PARAMETER WorkDir
    The folder this build stages and compiles in. Defaults to a folder of this checkout's own
    under %LOCALAPPDATA%\tabularr-build. A build refuses to start when its staged paths
    would pass MAX_PATH, and a shorter folder here is the fix.

.PARAMETER WindowsSigning
    The signing file of Tabularr's Artifact Signing account, which sign-file.ps1 reads. Defaults
    to the file TABULARR_WINDOWS_SIGNING names. With it, the build signs TabularrRun.exe,
    TabularrShell.exe, TabularrTray.exe, every program and library of the FrankenPHP bundle it
    ships, libsqlite3.dll, winsw.exe, 7za.exe, the uninstaller, and Setup. Without it,
    the build makes an unsigned Setup and says so, which serves a test but no release, because
    tools\prepare-release.php refuses an unsigned Setup.

.NOTES
    Staging happens in a folder of the checkout's own outside the repository. See the
    comment at $workRoot.

.EXAMPLE
    deploy\windows\installer\build-installer.ps1 -WinSw C:\tools\winsw.exe
#>
[CmdletBinding()]
param(
    [string] $FrankenPhpDir,
    [Parameter(Mandatory = $true)] [string] $WinSw,
    [string] $OutputDir,
    [string] $Iscc,
    [string] $VcRedistDir,
    [string] $CacheDir,
    [switch] $SkipComposer,
    [string] $WorkDir,
    [string] $ProviderKeys = $env:TABULARR_PROVIDER_KEYS,
    [switch] $WithoutProviderKeys,
    [string] $WindowsSigning = $env:TABULARR_WINDOWS_SIGNING
)

$ErrorActionPreference = 'Stop'

$installerDir = $PSScriptRoot
$appRoot = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $installerDir))
. (Join-Path $installerDir 'vc-runtime.ps1')

# The folder a checkout builds in: %LOCALAPPDATA%\tabularr-build\<8 hex>, named by a hash
# of the checkout's own path.
#
# Each checkout gets its own, so two checkouts build at the same time without deleting each
# other's stage. The base is not the temp directory, because a session can point TEMP at a
# long folder of its own, and staged files then pass MAX_PATH, which Copy-Item and ISCC cannot
# write past. The longest staged file was 91 characters below the stage on 2026-10-11.
function Get-BuildWorkRoot([string] $checkout, [string] $base) {
    $key = [System.IO.Path]::GetFullPath($checkout).TrimEnd('\').ToLowerInvariant()
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $digest = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($key))
    } finally {
        $sha.Dispose()
    }

    return Join-Path $base (-join ($digest[0..3] | ForEach-Object { $_.ToString('x2') }))
}

# Holds build.lock in the work root open with no sharing until the build ends, so a second
# build of the same checkout stops at once instead of deleting the first one's stage.
# Windows releases the file when this process exits, however it exits.
function Lock-BuildWorkRoot([string] $workRoot) {
    New-Item -ItemType Directory -Path $workRoot -Force | Out-Null
    $lockPath = Join-Path $workRoot 'build.lock'
    try {
        return [System.IO.File]::Open($lockPath, [System.IO.FileMode]::OpenOrCreate,
            [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::None)
    } catch [System.IO.IOException] {
        throw ("Another installer build of this checkout is running, because $lockPath is open. " +
            'Wait for it to finish, or build from another checkout, which builds in a folder of its own.')
    }
}

# The longest file path and the longest folder path the files under $source take once copied
# to $destination.
function Measure-CopiedPaths([string] $source, [string] $destination) {
    $sourceRoot = [System.IO.Path]::GetFullPath($source).TrimEnd('\')
    $target = $destination.TrimEnd('\')
    $longest = [pscustomobject]@{ File = ''; Folder = '' }
    foreach ($file in Get-ChildItem -LiteralPath $sourceRoot -Recurse -Force -File) {
        $copied = $target + $file.FullName.Substring($sourceRoot.Length)
        if ($copied.Length -gt $longest.File.Length) { $longest.File = $copied }
        $folder = Split-Path -Parent $copied
        if ($folder.Length -gt $longest.Folder.Length) { $longest.Folder = $folder }
    }

    return $longest
}

# Windows' MAX_PATH is 260 characters with the terminating NUL, and a folder has to leave 12
# of them for an 8.3 file name, which is why the limits are 259 and 247.
function Assert-FitsUnderMaxPath($longest) {
    if ($longest.File.Length -gt 259) {
        throw ("$($longest.File) is $($longest.File.Length) characters, past the 259 Windows allows " +
            'Copy-Item and ISCC. Pass -WorkDir with a shorter folder.')
    }
    if ($longest.Folder.Length -gt 247) {
        throw ("$($longest.Folder) is $($longest.Folder.Length) characters, past the 247 Windows allows " +
            'a folder. Pass -WorkDir with a shorter folder.')
    }
}

# Runs `frankenphp php-cli` with $arguments and returns its exit status and every line it wrote.
# The PHP it starts reads the ini in $phpIniDir and the data root in $dataRoot, the two variables
# run-app.ps1 gives a server, and the build's own environment is put back afterwards.
function Invoke-BundledPhpCli([string] $frankenPhpExe, [string] $phpIniDir, [string] $dataRoot, [string[]] $arguments) {
    $saved = @{ PHPRC = $env:PHPRC; TABULARR_DATA_DIR = $env:TABULARR_DATA_DIR }
    $previousPreference = $ErrorActionPreference
    try {
        $env:PHPRC = $phpIniDir
        $env:TABULARR_DATA_DIR = $dataRoot
        $ErrorActionPreference = 'Continue'
        $lines = @(& $frankenPhpExe php-cli @arguments 2>&1 | ForEach-Object { "$_" })
        $ErrorActionPreference = $previousPreference
        return [pscustomobject]@{ Status = $LASTEXITCODE; Lines = $lines }
    } finally {
        $ErrorActionPreference = $previousPreference
        $env:PHPRC = $saved.PHPRC
        $env:TABULARR_DATA_DIR = $saved.TABULARR_DATA_DIR
    }
}

# Refuses a bundle folder in which a file the list names is missing or is another file.
# deploy\windows\frankenphp-files.json lists every file of the pinned zip. PowerShell reads the
# hashes, because a changed frankenphp.exe could not be asked about itself.
function Assert-BundleFiles([string] $folder, [string] $list) {
    $files = (Get-Content -LiteralPath $list -Raw | ConvertFrom-Json).files.PSObject.Properties
    if (@($files).Count -lt 20) { throw "$list names $(@($files).Count) files, fewer than any bundle holds." }
    foreach ($file in $files) {
        $path = Join-Path $folder ($file.Name -replace '/', '\')
        if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
            throw "$path is missing from the FrankenPHP bundle. Extract the Windows zip deploy\frankenphp.json pins there again, or restore the file if antivirus quarantined it."
        }
        $actual = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($actual -ne $file.Value) {
            throw "$path is not the file of the pinned FrankenPHP bundle (expected sha256 $($file.Value), actual $actual). Extract the Windows zip deploy\frankenphp.json pins there again."
        }
    }
    Write-Log "the $(@($files).Count) files of the pinned FrankenPHP bundle are in $folder"
}

# Copies the listed files of the bundle and no other, and checks the copies.
function Copy-BundleFiles([string] $from, [string] $to, [string] $list) {
    foreach ($file in (Get-Content -LiteralPath $list -Raw | ConvertFrom-Json).files.PSObject.Properties) {
        $relative = $file.Name -replace '/', '\'
        $target = Join-Path $to $relative
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
        Copy-Item -LiteralPath (Join-Path $from $relative) -Destination $target -Force
    }
    Assert-BundleFiles $to $list
}

# Copies the C++ runtime's own libraries from a redistributable folder and answers their names. Any
# other file there is left out, and one Microsoft did not sign stops the build.
function Copy-VcRuntime([string] $from, [string] $to) {
    foreach ($library in Get-ChildItem -LiteralPath $from -Filter '*.dll' -File) {
        if ($library.Name -notmatch '^(concrt140|vccorlib140|msvcp140(_[a-z0-9_]+)?|vcruntime140(_[a-z0-9]+)?)\.dll$') { continue }
        $target = Join-Path $to $library.Name
        Copy-Item -LiteralPath $library.FullName -Destination $target -Force
        $signature = Get-AuthenticodeSignature -LiteralPath $target
        if ("$($signature.Status)" -ne 'Valid' -or $signature.SignerCertificate.Subject -notmatch '(^|, )O=Microsoft Corporation(,|$)') {
            throw "$($library.FullName) does not carry Microsoft's signature ($($signature.Status)). Pass -VcRedistDir with the folder of a Visual Studio redistributable."
        }
        $library.Name
    }
}

# Get-FileVersion and Find-VcRedistDir come from vc-runtime.ps1, which deploy\build.ps1 -CheckOnly
# reads too, so the check finds the runtime this build takes.

# The version of the linker that wrote a PE file, from its optional header, such as 14.51 for the
# toolset of Visual Studio 2026, or nothing for a file that is not a PE file.
function Get-LinkerVersion([string] $path) {
    $stream = [IO.File]::OpenRead($path)
    try {
        $head = New-Object byte[] 4096
        $read = $stream.Read($head, 0, $head.Length)
    } finally {
        $stream.Dispose()
    }
    if ($read -lt 0x40 -or $head[0] -ne 0x4D -or $head[1] -ne 0x5A) { return $null }
    $pe = [BitConverter]::ToInt32($head, 0x3C)
    if ($pe -lt 0 -or $pe + 0x1C -gt $read -or $head[$pe] -ne 0x50 -or $head[$pe + 1] -ne 0x45) { return $null }
    return [version]::new($head[$pe + 0x1A], $head[$pe + 0x1B])
}

# Refuses a C++ runtime older than the Microsoft toolset that linked any file of the bundle,
# because Microsoft supports a runtime only at the version of the newest toolset that built a
# program or a later one. A file another linker wrote, such as the lld that links frankenphp.exe,
# names another major version and is not compared.
function Assert-VcRuntimeCoversBundle([string] $staged) {
    $runtime = Get-FileVersion (Join-Path $staged 'vcruntime140.dll')
    $runtime = [version]::new($runtime.Major, $runtime.Minor)
    $newest = $null
    $linkedBy = ''
    foreach ($file in Get-ChildItem -LiteralPath $staged -Recurse -File) {
        if ($file.Extension -notin @('.exe', '.dll')) { continue }
        if ($file.Name -match '^(concrt140|vccorlib140|msvcp140(_[a-z0-9_]+)?|vcruntime140(_[a-z0-9]+)?)\.dll$') { continue }
        $linker = Get-LinkerVersion $file.FullName
        if ($null -eq $linker -or $linker.Major -ne 14) { continue }
        if ($null -eq $newest -or $linker -gt $newest) {
            $newest = $linker
            $linkedBy = $file.Name
        }
    }
    if ($null -ne $newest -and $runtime -lt $newest) {
        throw "The C++ runtime $runtime in $staged is older than the toolset $newest that linked $linkedBy, and Microsoft supports a C++ runtime only at the version of that toolset or a later one. Install the Visual Studio Build Tools with the C++ workload of that version or a later one, or pass -VcRedistDir with the Microsoft.VC14x.CRT\x64 folder of a newer redistributable."
    }
}

# Refuses a staged runtime that holds a file neither the list nor the build put there, or one that
# changed since. $added holds the SHA-256 of each file the build put there itself.
function Assert-StagedRuntime([string] $folder, [string] $list, [hashtable] $added) {
    $expected = @{}
    foreach ($file in (Get-Content -LiteralPath $list -Raw | ConvertFrom-Json).files.PSObject.Properties) {
        $expected[$file.Name -replace '/', '\'] = $file.Value
    }
    foreach ($name in $added.Keys) { $expected[$name] = $added[$name] }
    $root = (Get-Item -LiteralPath $folder).FullName.TrimEnd('\')
    foreach ($file in Get-ChildItem -LiteralPath $root -Recurse -Force -File) {
        $name = $file.FullName.Substring($root.Length + 1)
        if (-not $expected.ContainsKey($name)) { throw "$($file.FullName) is no file of the pinned FrankenPHP bundle and none the build adds." }
        if ((Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -ne $expected[$name]) { throw "$($file.FullName) changed after it was staged." }
    }
}

# Refuses a file whose SHA-256 differs. It runs after every download and on every cache hit, because
# anything can write to the cache, and most builds use the cached copy.
function Assert-FileHash([string] $path, [string] $expected, [string] $what) {
    $actual = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actual -ne $expected) {
        throw "$what does not match its pinned SHA-256." + [Environment]::NewLine +
            "  expected $expected" + [Environment]::NewLine +
            "  actual   $actual" + [Environment]::NewLine +
            "Delete $path and re-run. If the hash still differs, upstream re-published the file: verify the new bytes by hand before changing the pin."
    }
}

# The pinned Windows zip and the three addresses it is published at.
#
# FrankenPHP builds its newest release again each night under the same tag, so the file there can
# stop being the pinned one. The website keeps a copy of every pinned zip under its SHA-256, at
# https://tabularr.com/runtime/<sha256>/<file>, so every commit can be built whether or not a
# release was cut. A release of Tabularr publishes the pinned file beside its packages, under the
# tag of the version this checkout is. TABULARR_RUNTIME_URL names another folder of the website's
# copies, such as a copy on this computer.
function Read-FrankenPhpPin([string] $pinFile, [string] $versionSource) {
    $pin = Get-Content -LiteralPath $pinFile -Raw | ConvertFrom-Json
    $constants = @{}
    foreach ($name in @('VERSION', 'CHANNEL', 'REPOSITORY_URL', 'WEBSITE')) {
        $constants[$name] = [regex]::Match($versionSource, "const\s+string\s+$name\s*=\s*'([^']*)'").Groups[1].Value
    }
    if ("$($pin.windows.sha256)" -notmatch '^[0-9a-f]{64}$' -or "$($pin.windows.published_as)" -notmatch '^[A-Za-z0-9._-]+$' -or
        $constants['VERSION'] -eq '' -or $constants['REPOSITORY_URL'] -eq '' -or $constants['WEBSITE'] -eq '') {
        throw "$pinFile pins no Windows zip, or src\Core\AppVersion.php names no release or no website."
    }
    $release = $constants['VERSION']
    if ($constants['CHANNEL'] -ne '') { $release = "$release-$($constants['CHANNEL'])" }
    $upstream = "$($pin.release)" -replace '/releases/tag/', '/releases/download/'
    $website = "$($constants['WEBSITE'])/runtime"
    if (-not [string]::IsNullOrWhiteSpace($env:TABULARR_RUNTIME_URL)) { $website = $env:TABULARR_RUNTIME_URL }

    return [pscustomobject]@{
        Name     = "$($pin.windows.published_as)"
        Sha256   = "$($pin.windows.sha256)"
        Upstream = "$upstream/$($pin.windows.asset)"
        Website  = "$($website.TrimEnd('/'))/$($pin.windows.sha256)/$($pin.windows.published_as)"
        Release  = "$($constants['REPOSITORY_URL'])/releases/download/v$release/$($pin.windows.published_as)"
    }
}

# The pinned zip, from the cache or from the first address that serves it. When no address does,
# it stops the build and names what each one answered.
function Get-PinnedFrankenPhp($pin, [string] $cacheDir) {
    $zip = Join-Path $cacheDir $pin.Name
    if ((Test-Path -LiteralPath $zip) -and (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -eq $pin.Sha256) {
        Write-Log "taking $($pin.Name) from $cacheDir"
        return $zip
    }
    $part = "$zip.part"
    $said = @()
    foreach ($url in @($pin.Upstream, $pin.Website, $pin.Release)) {
        Write-Log "downloading $url"
        try {
            $ProgressPreference = 'SilentlyContinue'
            Invoke-WebRequest -Uri $url -OutFile $part -UseBasicParsing -TimeoutSec 600
            $actual = (Get-FileHash -LiteralPath $part -Algorithm SHA256).Hash.ToLowerInvariant()
        } catch {
            $said += "$url could not be read: $($_.Exception.Message)"
            Write-Log $said[-1]
            continue
        }
        if ($actual -eq $pin.Sha256) {
            Move-Item -LiteralPath $part -Destination $zip -Force
            Write-Log "it is the pinned file (sha256 $actual)"
            return $zip
        }
        $said += "$url is another file (sha256 $actual)"
        Write-Log $said[-1]
    }
    if (Test-Path -LiteralPath $part) { Remove-Item -LiteralPath $part -Force }
    throw ("The FrankenPHP Windows zip deploy\frankenphp.json pins could not be downloaded (expected sha256 $($pin.Sha256))." +
        [Environment]::NewLine + '  ' + ($said -join ([Environment]::NewLine + '  ')) + [Environment]::NewLine +
        'Pass -FrankenPhpDir with the folder of an extracted copy, or move the pin as docs/PACKAGING.md "Re-pinning a replaced asset" describes.')
}

# Reads the pin of the certificate list, with the name of the list's file and its address.
#
# The address is made from the date. curl.se keeps the file of every date, so the bytes behind it
# never change, and a pin whose date is not its hash's finds another file or none.
function Read-CaListPin([string] $pinFile) {
    $pin = Get-Content -LiteralPath $pinFile -Raw | ConvertFrom-Json
    $date = [datetime]::MinValue
    if (-not [datetime]::TryParseExact("$($pin.date)", 'yyyy-MM-dd', [cultureinfo]::InvariantCulture, 'None', [ref] $date) -or
        "$($pin.sha256)" -notmatch '^[0-9a-f]{64}$' -or $pin.release_days -isnot [int] -or $pin.release_days -lt 1) {
        throw "$pinFile does not pin a certificate list by its date and SHA-256."
    }
    $name = "cacert-$($pin.date).pem"

    return [pscustomobject]@{
        Date = $date; Name = $name; Sha256 = $pin.sha256; Url = "https://curl.se/ca/$name"; ReleaseDays = $pin.release_days
    }
}

# Refuses a certificate list other than the pinned one, and answers how many certificates it holds.
# The count catches a pin that was taken from a page that is no list.
function Assert-CaList([string] $path, $pin) {
    Assert-FileHash $path $pin.Sha256 "The certificate list $($pin.Name)"
    $count = ([regex]::Matches((Get-Content -LiteralPath $path -Raw), '-----BEGIN CERTIFICATE-----')).Count
    if ($count -lt 50) {
        throw "$path holds only $count certificates, so it is not the Mozilla list. Pin the list again, as docs/PACKAGING.md describes."
    }

    return $count
}

# Warns about a certificate list too old for a release. A build never fails on the list's age, so an
# old version can still be built. tools\prepare-release.php refuses to publish such a build.
function Write-CaListAge($pin, [datetime] $today) {
    $days = ($today.Date - $pin.Date).Days
    if ($days -gt $pin.ReleaseDays) {
        Write-Warning "The certificate list $($pin.Name) is $days days old, and a release takes one of at most $($pin.ReleaseDays). Refresh it with: python deploy\windows\installer\pin-cacert.py <date>"
    }
}

# Refuses a frankenphp.exe other than the one deploy\frankenphp.json pins. The check is
# deploy\check-frankenphp-pin.php, which the .deb and .rpm builds run on their binary.
function Assert-FrankenPhpIsPinned([string] $frankenPhpExe, [string] $phpIniDir, [string] $dataRoot, [string] $check) {
    $run = Invoke-BundledPhpCli $frankenPhpExe $phpIniDir $dataRoot @($check, '--platform=windows', "--binary=$frankenPhpExe")
    $said = ($run.Lines -join ' ').Trim()
    if ($run.Status -ne 0) {
        throw "$frankenPhpExe cannot be bundled, because it is not the pinned FrankenPHP (exit $($run.Status)). $said"
    }
    Write-Log $said
}

# Refuses a FrankenPHP whose php-cli does not hand a script its arguments from $argv[1].
# post-install.ps1 runs bin\ scripts through php-cli, and on FrankenPHP 1.13.0 they read the wrong
# arguments. The check is deploy\linux\check-php-cli-argv.php, which the .deb and .rpm builds run.
function Assert-PhpCliPassesArgumentsInPlace([string] $frankenPhpExe, [string] $phpIniDir, [string] $dataRoot, [string] $check) {
    $run = Invoke-BundledPhpCli $frankenPhpExe $phpIniDir $dataRoot @($check, 'first', 'second')
    $said = ($run.Lines -join ' ').Trim()
    if ($run.Status -ne 0) {
        throw "$frankenPhpExe cannot be bundled, because its php-cli does not pass a script its arguments in place (exit $($run.Status)). $said"
    }
    Write-Log $said
}

# Refuses a FrankenPHP whose Mercure the render refuses, by provisioning a throwaway data root and
# rendering through the binary as every start does. The render exits 78 with MercureModule's
# message for any Mercure but 1.x, as in the .deb and .rpm builds. A build-info the render could
# not read is refused too, because a start would then run its Mercure unchecked.
function Assert-RenderServesBundledMercure([string] $frankenPhpExe, [string] $phpIniDir, [string] $dataRoot, [string] $appTree) {
    $provision = Invoke-BundledPhpCli $frankenPhpExe $phpIniDir $dataRoot @((Join-Path $appTree 'bin\provision.php'))
    if ($provision.Status -ne 0) {
        throw "Provisioning a throwaway data root for the Mercure check failed (exit $($provision.Status)). $(($provision.Lines -join ' ').Trim())"
    }
    $render = Invoke-BundledPhpCli $frankenPhpExe $phpIniDir $dataRoot @((Join-Path $appTree 'bin\render-caddyfile.php'), '--write', '--details', "--frankenphp=$frankenPhpExe")
    $said = ($render.Lines -join ' ').Trim()
    if ($render.Status -ne 0) {
        throw "$frankenPhpExe cannot be bundled, because the render refuses its Mercure (exit $($render.Status)). $said Bundle a FrankenPHP whose build-info shows Mercure 1.x."
    }
    $line = @($render.Lines | Where-Object { $_ -match 'mercure:' }) | Select-Object -First 1
    if ($null -eq $line -or $line -match 'mercure: not read') {
        throw "The render could not read $frankenPhpExe build-info, so a start would run its Mercure unchecked. $said"
    }
    Write-Log ('Mercure' + ($line -replace '^.*mercure', ''))
}

# Runs sign-file.ps1 with the signing file and $arguments in a PowerShell of its own, which hands the
# App Registration's values to signtool's process alone, so this build never holds them.
function Invoke-SignScript([string] $script, [string] $config, [string[]] $arguments) {
    $previousPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $script -Config $config @arguments
        $status = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousPreference
    }
    if ($status -ne 0) {
        throw "Signing failed (exit $status), and sign-file.ps1 said why above. A build that signs stops rather than ship a program unsigned."
    }
}

# Refuses a signed frankenphp.exe that is anything but the pinned file with a signature added.
#
# Signing changes three things: the checksum in the optional header, the entry of the certificate
# table among the data directories, and the table itself, appended after at most seven zero bytes
# that align it. The check puts the unsigned file's bytes back at the two header fields, cuts the
# file where the zero bytes begin, and compares the SHA-256 with the pin, so the pin still checks
# every byte upstream wrote.
function Assert-SignedCopyOfPinned([string] $signed, [string] $unsigned, [string] $pinnedSha256) {
    $original = [System.IO.File]::ReadAllBytes($unsigned)
    $bytes = [System.IO.File]::ReadAllBytes($signed)
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        if (-not (($sha.ComputeHash($original) | ForEach-Object { $_.ToString('x2') }) -join '').Equals($pinnedSha256)) {
            throw "$unsigned is not the pinned file, so its signed copy cannot be compared with the pin."
        }
        $header = [BitConverter]::ToInt32($original, 0x3C)
        $optional = $header + 24
        $magic = [BitConverter]::ToUInt16($original, $optional)
        if ([BitConverter]::ToUInt32($original, $header) -ne 0x00004550 -or $magic -notin @(0x10B, 0x20B)) {
            throw "$unsigned is not a program file."
        }
        $checksum = $optional + 64
        $directory = $optional + $(if ($magic -eq 0x20B) { 144 } else { 128 })
        if ([BitConverter]::ToUInt64($original, $directory) -ne 0) {
            throw "$unsigned carries a signature already, which no pinned upstream file does."
        }
        $table = [BitConverter]::ToUInt32($bytes, $directory)
        $tableSize = [BitConverter]::ToUInt32($bytes, $directory + 4)
        if ($table -lt $original.Length -or $table - $original.Length -gt 7 -or $table + $tableSize -ne $bytes.Length) {
            throw "$signed holds more than the pinned file and a signature at its end."
        }
        for ($i = $original.Length; $i -lt $table; $i++) {
            if ($bytes[$i] -ne 0) { throw "$signed holds more than the pinned file and a signature at its end." }
        }
        $restored = New-Object byte[] $original.Length
        [Array]::Copy($bytes, $restored, $original.Length)
        [Array]::Copy($original, $checksum, $restored, $checksum, 4)
        [Array]::Copy($original, $directory, $restored, $directory, 8)
        $actual = ($sha.ComputeHash($restored) | ForEach-Object { $_.ToString('x2') }) -join ''
    } finally {
        $sha.Dispose()
    }
    if ($actual -ne $pinnedSha256) {
        throw "$signed is not the pinned file with a signature added (expected sha256 $pinnedSha256 without its signature, actual $actual)."
    }
}

# Signs $staged, a copy of the pinned file $unsigned, proves the signed copy is the pinned file with a
# signature added, and answers its new SHA-256. sign-file.ps1's lines go to the build's log, so they
# are not part of the answer.
function Invoke-SignPinnedCopy([string] $staged, [string] $unsigned, [string] $pinnedSha256, [string] $script, [string] $config) {
    Invoke-SignScript $script $config @('-Path', $staged) | Out-Host
    Assert-SignedCopyOfPinned $staged $unsigned $pinnedSha256

    return (Get-FileHash -LiteralPath $staged -Algorithm SHA256).Hash.ToLowerInvariant()
}

# The programs and libraries of the FrankenPHP bundle that Tabularr never runs or loads, which the
# install leaves out. frankenphp.exe serves the pages and runs scripts through php-cli, and the
# php.exe beside it runs the background scripts, as App\Core\Process\PhpCliCommand says, so both
# stay. php-cgi.exe, php-win.exe, and phpdbg.exe are other ways to start the same PHP, which nothing
# starts; deplister.exe lists a program's libraries for PHP's own build; php8apache2_4.dll is the
# module the Apache web server loads; php8phpdbg.dll is phpdbg.exe's library; phar.phar.bat is a
# batch file, which cannot carry a signature, that runs pharcommand.phar, PHP's own tool for making
# phar archives; and libenchant2_hunspell.dll is a plugin that only libenchant2.dll loads, which the
# trim leaves out with the enchant extension.
function Get-UnusedBundleFiles {
    return @('deplister.exe', 'php-cgi.exe', 'php-win.exe', 'phpdbg.exe', 'php8apache2_4.dll', 'php8phpdbg.dll',
        'phar.phar.bat', 'pharcommand.phar', 'lib\enchant\libenchant2_hunspell.dll')
}

# Removes the files Get-UnusedBundleFiles names from a staged runtime, with each folder that leaves
# empty. A name the runtime does not hold stops the build, because a bundle pinned again without it
# means the list has to be read again.
function Remove-UnusedBundleFiles([string] $runtime) {
    $root = (Get-Item -LiteralPath $runtime).FullName.TrimEnd('\')
    foreach ($name in Get-UnusedBundleFiles) {
        $path = Join-Path $root $name
        if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
            throw "$path is not in the FrankenPHP bundle, so the list of the bundle's files Tabularr never runs, in build-installer.ps1, has to be read again."
        }
        Remove-Item -LiteralPath $path -Force
        $folder = Split-Path -Parent $path
        while ($folder.Length -gt $root.Length -and @(Get-ChildItem -LiteralPath $folder -Force).Count -eq 0) {
            Remove-Item -LiteralPath $folder -Force
            $folder = Split-Path -Parent $folder
        }
    }
}

# Signs every program and library of the pinned bundle that a staged runtime still holds, except the
# files in $skip, which the build put there itself, and answers each signed file's new SHA-256 by
# its name below the runtime. $unsigned is the bundle's own copy, which the pin checked, and each
# signed copy is proved to be its pinned file with a signature added.
function Invoke-SignBundle([string] $runtime, [string] $unsigned, [string] $list, [string[]] $skip, [string] $script, [string] $config) {
    $signed = @{}
    foreach ($file in (Get-Content -LiteralPath $list -Raw | ConvertFrom-Json).files.PSObject.Properties) {
        $name = $file.Name -replace '/', '\'
        $staged = Join-Path $runtime $name
        if ($name -notmatch '\.(exe|dll)$' -or $skip -contains $name -or -not (Test-Path -LiteralPath $staged -PathType Leaf)) { continue }
        $signed[$name] = Invoke-SignPinnedCopy $staged (Join-Path $unsigned $name) $file.Value $script $config
    }

    return $signed
}

# The PowerShell scripts a stage holds, by their paths below it, which is every script Setup installs
# or runs while it installs, in the order Sort-Object gives.
function Get-StagedScripts([string] $stage) {
    $root = (Get-Item -LiteralPath $stage).FullName.TrimEnd('\')

    return @(Get-ChildItem -LiteralPath $root -Recurse -File -Force |
            Where-Object { $_.Extension -in @('.ps1', '.psm1', '.psd1') } |
            ForEach-Object { $_.FullName.Substring($root.Length + 1) } |
            Sort-Object)
}

# Signs every PowerShell script in the stage through sign-file.ps1, which refuses a script Windows
# does not call validly signed and timestamped afterwards, and answers the scripts it signed. A script
# is signed by a signature block appended at its end, so a script that does not end with one stops
# the build, and a stage with no script at all stops it too, because the list of what Setup installs
# would then be wrong.
function Invoke-SignStagedScripts([string] $stage, [string] $script, [string] $config) {
    $root = (Get-Item -LiteralPath $stage).FullName.TrimEnd('\')
    $scripts = @(Get-StagedScripts $root)
    if ($scripts.Count -eq 0) {
        throw "$root holds no PowerShell script, so the stage is not the one Setup installs."
    }
    foreach ($name in $scripts) {
        $path = Join-Path $root $name
        Invoke-SignScript $script $config @('-Path', $path) | Out-Host
        if (-not [System.IO.File]::ReadAllText($path).TrimEnd().EndsWith('# SIG # End signature block')) {
            throw "$path carries no signature block after sign-file.ps1 signed it, so it would ship unsigned."
        }
    }

    return $scripts
}

# Writes the lists of the scripts Setup holds and of those the build signed beside Setup, as
# <Setup>.scripts.json, with Setup's SHA-256, which build.ps1 copies into the build record and
# tools/prepare-release.php reads.
function Write-ScriptRecord([string] $setup, [string[]] $scripts, [string[]] $signed) {
    $record = [ordered]@{
        setup_sha256   = (Get-FileHash -LiteralPath $setup -Algorithm SHA256).Hash.ToLowerInvariant()
        scripts        = @($scripts)
        signed_scripts = @($signed)
    }
    # Without a byte order mark, which PHP's JSON reader refuses.
    [System.IO.File]::WriteAllText("$setup.scripts.json", ($record | ConvertTo-Json) + "`n", (New-Object System.Text.UTF8Encoding($false)))
}

# The work root lives outside the tree being staged. Under deploy\windows\installer\ it sits
# inside deploy\, so copying deploy\ into the stage copies the stage into itself. Copy-Item
# enumerates as it goes, so it feeds on its own output, and the measured result was 1.7 GB and
# still climbing. Nothing warns, and the only symptom is a build that never finishes.
if ([string]::IsNullOrWhiteSpace($WorkDir)) {
    $workRoot = Get-BuildWorkRoot $appRoot (Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'tabularr-build')
} else {
    $workRoot = [System.IO.Path]::GetFullPath($WorkDir)
}
$stageDir = Join-Path $workRoot 'stage'
if ([string]::IsNullOrWhiteSpace($OutputDir)) {
    $OutputDir = Join-Path $installerDir 'dist'
}

# Third-party build inputs that are fetched rather than committed: the CA bundle and the
# 7-Zip extractor. They are kept outside the source tree and outside $stageDir, because the
# stage is deleted and rebuilt on every run and re-downloading about 2 MB each time is slow
# and one more way for a build to fail on a flaky connection. They sit beside dist\ by
# default, which is gitignored for the same reason.
if ([string]::IsNullOrWhiteSpace($CacheDir)) {
    $CacheDir = Join-Path $installerDir 'build-cache'
}
if (-not (Test-Path $CacheDir)) {
    New-Item -ItemType Directory -Path $CacheDir -Force | Out-Null
}

function Write-Log([string] $message) {
    Write-Host "[build-installer] $message"
}

# Locate the tools.
if ([string]::IsNullOrWhiteSpace($Iscc)) {
    $candidates = @(
        "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe",
        "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
        "$env:ProgramFiles\Inno Setup 6\ISCC.exe"
    )
    $Iscc = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
}
if (-not $Iscc -or -not (Test-Path $Iscc)) {
    throw "Inno Setup's compiler (ISCC.exe) not found. Install it (winget install JRSoftware.InnoSetup) or pass -Iscc."
}
if (-not [string]::IsNullOrWhiteSpace($FrankenPhpDir) -and -not (Test-Path (Join-Path $FrankenPhpDir 'frankenphp.exe'))) {
    throw "frankenphp.exe not found in $FrankenPhpDir"
}
if (-not (Test-Path $WinSw)) { throw "winsw.exe not found at $WinSw" }
# The installed install-service.ps1 renders the service account for one WinSW major version,
# and the copy shipped here is the one it runs.
. (Join-Path $appRoot 'deploy\windows\service-account.ps1')
Assert-WinSwReadsServiceAccount $WinSw

# The version comes from the app's own authority. It is read out of App\Core\AppVersion
# rather than restated here, because a second copy of a version is a second thing to forget
# on release day. It is parsed rather than executed, so this script needs no PHP of its own.
$versionSource = Get-Content -Path (Join-Path $appRoot 'src\Core\AppVersion.php') -Raw
$core = [regex]::Match($versionSource, "const\s+string\s+VERSION\s*=\s*'([^']+)'")
$channel = [regex]::Match($versionSource, "const\s+string\s+CHANNEL\s*=\s*'([^']*)'")
if (-not $core.Success) { throw 'Could not read VERSION from src\Core\AppVersion.php' }
$databaseSchemaSource = Get-Content -Path (Join-Path $appRoot 'src\Core\Database\Migration\SchemaMigrator.php') -Raw
$databaseSchemaMatch = [regex]::Match($databaseSchemaSource, 'const\s+int\s+SCHEMA_VERSION\s*=\s*(\d+)')
$databaseMinimumSchemaMatch = [regex]::Match($databaseSchemaSource, 'const\s+int\s+MIN_SUPPORTED_VERSION\s*=\s*(\d+)')
$configSchemaSource = Get-Content -Path (Join-Path $appRoot 'src\Config\ConfigSchema.php') -Raw
$configSchemaMatch = [regex]::Match($configSchemaSource, 'const\s+int\s+VERSION\s*=\s*(\d+)')
if (-not $databaseSchemaMatch.Success -or -not $databaseMinimumSchemaMatch.Success -or -not $configSchemaMatch.Success) {
    throw 'Could not read the database and config schema versions for downgrade checks.'
}
$databaseSchemaVersion = [int]$databaseSchemaMatch.Groups[1].Value
$databaseMinimumSchemaVersion = [int]$databaseMinimumSchemaMatch.Groups[1].Value
$configSchemaVersion = [int]$configSchemaMatch.Groups[1].Value

# The base offset every build number carries, read from deploy/build-number-base. git counts
# this repository's history and the offset covers the history that precedes it, so the number
# keeps rising across a republished repository. An unreadable offset is fatal for the reason
# an uncountable history is: a build that drops it publishes a version lower than one already
# released and nothing downstream can tell. See docs/VERSIONING.md, "Build-number base".
function Get-BuildNumberBase {
    param([Parameter(Mandatory = $true)][string]$Root)

    $path = Join-Path $Root 'deploy\build-number-base'
    if (-not (Test-Path -LiteralPath $path)) {
        throw "The build-number base file is missing: $path. Every build number carries this offset; a build without it publishes a version lower than one already released."
    }
    $value = (Get-Content -LiteralPath $path -TotalCount 1).Trim()
    if ($value -notmatch '^\d+$') {
        throw "The build-number base file must hold a plain integer, got '$value' from $path."
    }
    return [int]$value
}

# The build number is the count git already keeps.
#
# It is the fourth segment, as in Sonarr's 4.0.10.2544. Nothing here stores or increments a
# counter, because `git rev-list --count` is one. It moves on every commit and merge, never
# goes backwards, needs no release-day bookkeeping, and stays recoverable for any past commit
# through `git rev-list --count <sha>`, which is what makes a version in a bug report point
# at an exact tree.
#
# It is stamped into the staged copy of AppVersion.php below and never into the committed
# one, which keeps BUILD = '' so a developer checkout is never mistaken for a release.
#
# A missing build number throws rather than falling back to an unstamped build. An installer
# that cannot say which commit produced it is what this segment exists to prevent, and the
# absence would surface months later in a bug report.
#
# ErrorActionPreference drops to Continue across the git calls, for the reason the composer
# call below gives: under 'Stop', PowerShell 5.1 turns anything a native command writes to
# stderr into a terminating error, so a git that failed for a nameable reason, such as not
# being a repository or having no commits, would die as an opaque NativeCommandError before
# the checks here could produce a better message. $LASTEXITCODE says whether git worked.
$previousPreference = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
try {
    $buildNumber = "$(& git --no-replace-objects -C $appRoot rev-list --count HEAD)".Trim()
    $buildExit = $LASTEXITCODE
    $commitHash = "$(& git -C $appRoot rev-parse --short HEAD)".Trim()
    $commitExit = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $previousPreference
}
if ($buildExit -ne 0 -or $buildNumber -notmatch '^\d+$') {
    throw "Could not count commits in $appRoot (git exit $buildExit, got '$buildNumber'). A packaged build must be traceable to the commit it was cut from, so this is fatal. Build from the git repository, with git on PATH."
}
$buildNumber = "$([int]$buildNumber + (Get-BuildNumberBase -Root $appRoot))"
if ($commitExit -ne 0 -or $commitHash -notmatch '^[0-9a-f]+$') {
    throw "Could not read the current commit in $appRoot (git exit $commitExit, got '$commitHash')."
}

# What this build is, 0.1.0.1845-beta: the installer's file name and the version the installed app
# reports. A release's tag and URLs carry no build number, and tools/prepare-release.php owns those.
$version = "$($core.Groups[1].Value).$buildNumber"
if ($channel.Success -and $channel.Groups[1].Value -ne '') {
    $version = "$version-$($channel.Groups[1].Value)"
}
Write-Log "building $version (commit $commitHash)"

# The lock is released on the way out of a failed build as well, so a retry in the same
# PowerShell session is not refused by the build that just failed.
$buildLock = Lock-BuildWorkRoot $workRoot
trap {
    if ($null -ne $buildLock) { $buildLock.Dispose() }
    break
}
Write-Log "building in $workRoot"

# The zip is extracted in the work root, outside the repository, as the stage is.
if ([string]::IsNullOrWhiteSpace($FrankenPhpDir)) {
    $pinnedZip = Get-PinnedFrankenPhp (Read-FrankenPhpPin (Join-Path $appRoot 'deploy\frankenphp.json') $versionSource) $CacheDir
    $FrankenPhpDir = Join-Path $workRoot 'frankenphp-zip'
    if (Test-Path -LiteralPath $FrankenPhpDir) { Remove-Item -LiteralPath $FrankenPhpDir -Recurse -Force }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::ExtractToDirectory($pinnedZip, $FrankenPhpDir)
}

# Every file is compared before the first of them runs.
$bundleFiles = Join-Path $appRoot 'deploy\windows\frankenphp-files.json'
Assert-BundleFiles $FrankenPhpDir $bundleFiles

# Everything below runs and stages a copy that holds the listed files alone, because Windows loads a
# library that lies beside a program before its own.
$bundleDir = Join-Path $workRoot 'frankenphp'
if (Test-Path -LiteralPath $bundleDir) { Remove-Item -LiteralPath $bundleDir -Recurse -Force }
Copy-BundleFiles $FrankenPhpDir $bundleDir $bundleFiles
$frankenPhpExe = Join-Path $bundleDir 'frankenphp.exe'

# The bundled runtime has to run the scripts the installer runs, so it is checked before anything
# is staged, through an ini rendered for it into a throwaway data root, as run-app.ps1 renders one.
$runtimeCheckRoot = Join-Path $workRoot 'runtime-check'
if (Test-Path -LiteralPath $runtimeCheckRoot) { Remove-Item -LiteralPath $runtimeCheckRoot -Recurse -Force }
. (Join-Path $appRoot 'deploy\render-php-ini.ps1')
$runtimeCheckIni = Initialize-TabularrPhpIni -FrankenPhpExe $frankenPhpExe -DataDir $runtimeCheckRoot -AppRoot $appRoot
Write-Log "checking that $frankenPhpExe is the pinned FrankenPHP"
Assert-FrankenPhpIsPinned $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot (Join-Path $appRoot 'deploy\check-frankenphp-pin.php')
Write-Log "checking that $frankenPhpExe passes a script its arguments in place"
Assert-PhpCliPassesArgumentsInPlace $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot (Join-Path $appRoot 'deploy\linux\check-php-cli-argv.php')

# An installer carries the provider project keys, stamped after staging, unless the caller asks
# for one without them. The file is checked here, because finding it missing at the stamp would
# cost the whole stage first.
if ($WithoutProviderKeys) {
    Write-Log 'building without the TMDB and TheTVDB project keys'
} else {
    $keysCheck = Invoke-BundledPhpCli $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot @(
        (Join-Path $appRoot 'deploy\stamp-provider-keys.php'),
        '--check',
        "--keys=$ProviderKeys",
        '--keys-option=Pass its path with -ProviderKeys, or set TABULARR_PROVIDER_KEYS to it.',
        '--without-option=-WithoutProviderKeys'
    )
    if ($keysCheck.Status -ne 0) { throw ($keysCheck.Lines -join "`n") }
}

# A build signs when a signing file is named, and checks the file, signtool, and the library here,
# because finding one of them missing at the first signature would cost the whole stage first. A
# named file that cannot sign stops the build, because whoever named it meant the build to sign.
$signScript = Join-Path $installerDir 'sign-file.ps1'
$signing = -not [string]::IsNullOrWhiteSpace($WindowsSigning)
if ($signing) {
    Invoke-SignScript $signScript $WindowsSigning @('-CheckOnly')
} else {
    Write-Log 'TABULARR_WINDOWS_SIGNING is not set, so this Setup and the programs in it are unsigned. It serves a test, and a release refuses it.'
}

# The checkout's own files are measured before anything is copied, because Copy-Item fails
# past MAX_PATH halfway through the stage with an error that does not say why.
$payload = @('src', 'bin', 'deploy', 'web', 'api', 'Caddyfile.template', 'composer.json', 'composer.lock', 'README.md', 'LICENSE', 'NOTICE', 'THIRD-PARTY-NOTICES.txt')
foreach ($item in $payload) {
    $source = Join-Path $appRoot $item
    if (Test-Path -LiteralPath $source -PathType Container) {
        Assert-FitsUnderMaxPath (Measure-CopiedPaths $source (Join-Path $stageDir $item))
    }
}

# Stage.
if (Test-Path $stageDir) {
    if ($SkipComposer) {
        # Where-Object rather than Get-ChildItem -Exclude. With -LiteralPath and no
        # wildcard, -Exclude is unreliable in PowerShell 5.1 and removed vendor\ too, so
        # the next step failed on a missing autoloader, which reads as a composer problem
        # rather than a housekeeping one.
        Get-ChildItem -LiteralPath $stageDir |
            Where-Object { $_.Name -ne 'vendor' } |
            Remove-Item -Recurse -Force
    } else {
        Remove-Item -LiteralPath $stageDir -Recurse -Force
    }
}
New-Item -ItemType Directory -Path $stageDir -Force | Out-Null

# An allowlist holding everything the running app needs and nothing else, so no data/, which
# would be someone's real library, no tests/, no .git and no .claude.
#
# There is no docs/ either. Nothing in the installed tree opens a file under it, because
# every mention across src\, web\, bin\ and deploy\ is prose inside a comment or an error
# message pointing a developer at the repository. Shipping it puts about 40 internal
# engineering documents, work orders, bug write-ups, server hostnames and paths, on every
# user's disk, where they are indistinguishable from user-facing help. The app's own help
# lives in the UI. README.md stays, because it is the one document written for the reader of
# the tree. $payload is the list measured above.
foreach ($item in $payload) {
    $source = Join-Path $appRoot $item
    if (-not (Test-Path $source)) {
        Write-Log "skipping missing payload item: $item"
        continue
    }
    Copy-Item -LiteralPath $source -Destination $stageDir -Recurse -Force
}
# A config.json left in src\Config seeds a new data root, and it holds credentials.
$seedConfig = Join-Path $stageDir 'src\Config\config.json'
if (Test-Path -LiteralPath $seedConfig) { Remove-Item -LiteralPath $seedConfig -Force }
# The staged deploy\ carries no previous build's output and no machine's service. The stage
# itself is elsewhere, as above, and dist\ and a rendered service directory still sit in the
# source tree.
#
# This list is why setup.exe once tripled in size with no visible cause. The .iss installs
# `{#StageDir}\*` wholesale, so the stage is the payload, and `deploy\` holds every other
# platform's build output as well as this one's. Building a .deb first put two 46 MB packages
# inside the Windows installer, taking it from 48 MB to 141 MB, because `deploy\debian\dist\`
# had stopped being empty. Nothing warned, and the installer simply got bigger.
#
# There are three such build-output directories, and `deploy\docker\dist\` is the largest,
# because it holds a `docker save` archive of the whole container image, several hundred MB
# uncompressed. It is listed below before it was ever written to, which is the only order in
# which this class of bug does not happen once first.
#
# This therefore removes other-platform trees, build inputs, build output and developer
# tooling. The git hooks belong to this repository, build.ps1 and build.cmd exist to produce
# this installer, and website.ps1 and website.cmd upload the websites, so shipping any of them
# inside it is the leak the Windows supervisor pair once was inside the .deb.
foreach ($junk in @(
        'debian',                   # other platform - and where a built .deb lands
        'rpm',                      # other platform - and where a built .rpm lands
        'arch',                     # other platform - and where a built Arch package lands
        'docker',                   # other platform - and where a saved image archive lands
        'linux',                    # the shared Linux stager and its systemd unit
        'podman',                   # other platform
        'macos',                    # other platform - and where a built macOS tarball lands
        'homebrew',                 # the macOS formula
        'lab',                      # Proxmox test-lab tooling - runs on the development host, never installed
        'notices',                  # the notices builder and its inputs; THIRD-PARTY-NOTICES.txt is staged at the root
        'repository',               # the package repository's builder and its public keys; Linux only
        'release-signing',          # the signing key's scripts; the public keys ship in src\Updates
        'windows\sqlite',           # the libsqlite3.dll build script, its manifest and its cache
        'windows\frankenphp-files.json',  # the bundle's file list, checked before it is copied
        'windows\pin-frankenphp-files.py',
        'run-app.sh',               # the Linux supervisor; systemd runs it, Windows never does
        'php.posix.ini',            # the php.ini run-app.sh names; Windows renders php.windows.ini
        'notify-status.php',        # run-app.sh's status line sender for an older systemd
        'tabularr-update.php',      # the Linux packages' root updater
        'put-back-settings.php',    # the Linux packages' settings put back on going back a version
        'restart-after-failed-setup.sh', # the Linux packages' restart after a step of theirs failed
        'delete-data-root.sh',      # the Linux packages' deletion of the data root after a removal
        'windows\service',          # rendered per machine at install time
        'windows\tray-icons',       # compiled into TabularrTray.exe
        'git-hooks',                # tooling belonging to the repository, not the app
        'build.ps1',
        'build.cmd',
        'website.ps1',              # builds and uploads the websites from the maintainer's PC
        'website.cmd',
        'build-number-base',     # a build-time input; the number is already stamped
        'frankenphp.json',       # the runtime pin, checked before the runtime is bundled
        'check-frankenphp-pin.php',
        'check-update-keys.php', # checked on the trimmed runtime below
        'stamp-provider-keys.php'  # the key stamper; the keys are already stamped
    )) {
    $path = Join-Path $stageDir "deploy\$junk"
    if (Test-Path $path) { Remove-Item -LiteralPath $path -Recurse -Force }
}

# The installer's own directory is pruned to an allowlist rather than to a list of
# exclusions, because everything in it but one file is build-time material: the .iss sources,
# this script, the fetched 7-Zip and CA build cache, dist\ and the version-compare prover's
# dist-check\. The next thing added there would otherwise ship by default. post-install.ps1,
# the downgrade check, the library lister, the program folder lock, the data root lock, the
# data deletion, the dialog about a held port, and the removal of retired program files are
# exceptions, because Setup and the uninstaller run them.
# verify-install.ps1 is named only in .iss comments and never executed, so it stays behind
# with the rest.
$installerStage = Join-Path $stageDir 'deploy\windows\installer'
if (Test-Path $installerStage) {
    Get-ChildItem -LiteralPath $installerStage -Force |
        Where-Object { $_.Name -notin @('post-install.ps1', 'check-downgrade.ps1', 'list-library-paths.ps1', 'lock-program-folder.ps1', 'lock-data-root.ps1', 'delete-data-root.ps1', 'port-held.ps1', 'retired-program-files.ps1') } |
        Remove-Item -Recurse -Force
}

# Stamp the build number into the staged AppVersion.
#
# This is the only place in the repository where a version is written rather than read, and
# it writes to a copy. The repository's own AppVersion.php keeps BUILD = '', so a checkout
# goes on reporting 0.1.0-beta while everything that ships reports 0.1.0.1845-beta and
# carries the commit it was built from. From here on the installed app's single authority
# answers the full version.
#
# It uses ReadAllText and WriteAllText with an explicit no-BOM UTF-8 encoder rather than
# Get-Content and Set-Content, because of two hazards:
#   * Get-Content decodes UTF-8 as the ANSI codepage on Windows, so AppVersion.php's comment
#     characters come back mojibaked and are written back that way.
#   * Set-Content -Encoding utf8 writes a BOM in PowerShell 5.1, and a BOM ahead of `<?php`
#     is output before headers, which breaks every response the app makes.
#
# It is anchored on the committed spelling. A pattern that stops matching stops the build,
# which beats shipping an unstamped installer.
$stagedVersionFile = Join-Path $stageDir 'src\Core\AppVersion.php'
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$stagedSource = [System.IO.File]::ReadAllText($stagedVersionFile, $utf8NoBom)

$buildPattern = "(const\s+string\s+BUILD\s*=\s*)''"
$commitPattern = "(const\s+string\s+COMMIT\s*=\s*)''"
if ([regex]::Matches($stagedSource, $buildPattern).Count -ne 1) {
    throw "Expected exactly one unstamped BUILD constant in $stagedVersionFile. src\Core\AppVersion.php must keep the committed spelling (const string BUILD = '' with an empty literal) for the build to stamp it."
}
if ([regex]::Matches($stagedSource, $commitPattern).Count -ne 1) {
    throw "Expected exactly one unstamped COMMIT constant in $stagedVersionFile. src\Core\AppVersion.php must keep the committed spelling (const string COMMIT = '' with an empty literal) for the build to stamp it."
}
$stagedSource = $stagedSource -replace $buildPattern, ('${1}' + "'$buildNumber'")
$stagedSource = $stagedSource -replace $commitPattern, ('${1}' + "'$commitHash'")
[System.IO.File]::WriteAllText($stagedVersionFile, $stagedSource, $utf8NoBom)
Write-Log "stamped build $buildNumber (commit $commitHash) into the staged AppVersion"

# Stamp the metadata provider project keys into the staged ProviderProjectKeys.
#
# It is the build number's arrangement, through the stamper the Linux stager and the image run.
# The repository's file keeps both constants empty, so a checkout asks for the user's own key,
# and only the staged copy carries the project's. The stamper refuses a missing or malformed
# key and a reshaped constant, and never prints a key. Tests\Unit\Deployment\ProviderKeyStampTest
# gates it.
if (-not $WithoutProviderKeys) {
    $stampRun = Invoke-BundledPhpCli $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot @(
        (Join-Path $appRoot 'deploy\stamp-provider-keys.php'),
        "--keys=$ProviderKeys",
        "--target=$(Join-Path $stageDir 'src\Connections\Registry\ProviderProjectKeys.php')"
    )
    $stampSaid = ($stampRun.Lines -join ' ').Trim()
    if ($stampRun.Status -ne 0) { throw "The provider keys could not be stamped (exit $($stampRun.Status)). $stampSaid" }
    Write-Log $stampSaid
}

Write-Log 'app tree staged'

# vendor/.
if (-not $SkipComposer) {
    Write-Log 'composer install --no-dev (this is the shipped vendor/)'
    Push-Location $stageDir
    try {
        # ErrorActionPreference drops to Continue for this one call. PowerShell 5.1 wraps
        # a native command's stderr in ErrorRecords, and under 'Stop' those are
        # terminating, so anything composer writes to stderr kills the build before the
        # exit-code check below runs. Measured on a Windows host: PHP 8.5 prints
        # "PHP Deprecated: PHP Startup: session.sid_length INI setting is deprecated" on
        # every invocation, so the build died with NativeCommandError at a composer run
        # that had not failed. $LASTEXITCODE says whether composer worked and stderr does
        # not. post-install.ps1 has the same trap and the same fix.
        $previousPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        # --no-scripts is required here. This runs inside $stageDir, which is the $payload
        # allowlist above and has no `tools/`. composer.json's post-install-cmd is
        # `@php tools/patches/apply-patches.php`, so without the flag composer runs a script
        # whose file is not in the tree, reports "Could not open input file" and exits 1,
        # which the check below reads as a failed vendor install. A production --no-dev tree
        # has nothing to patch in any case, because the only patched package,
        # infection/infection, is a dev dependency.
        # Tests\Unit\Deployment\StagedPayloadComposerScriptsTest gates this.
        #
        # --classmap-authoritative stays because the program folder changes only through a
        # newer installer, never through a checkout synced over it, so the map always matches
        # the tree it shipped with. A Linux package keeps PSR-4 as a fallback for that reason.
        # Tests\Unit\Deployment\ShippedClassMapTest pins each shape's choice.
        & composer install --no-dev --no-scripts --classmap-authoritative --no-interaction --quiet
        $composerExit = $LASTEXITCODE
        $ErrorActionPreference = $previousPreference
        if ($composerExit -ne 0) { throw "composer install failed (exit $composerExit)" }
    } finally {
        Pop-Location
    }
}
if (-not (Test-Path (Join-Path $stageDir 'vendor\autoload.php'))) {
    throw 'Staged vendor/ has no autoloader - the app would not boot.'
}

# A library's own tests, which Composer installs with it where its archive holds them, and which the
# app never runs.
foreach ($library in @(Get-ChildItem -Path (Join-Path $stageDir 'vendor\*\*') -Directory)) {
    foreach ($tests in @(Get-ChildItem -LiteralPath $library.FullName -Directory | Where-Object { $_.Name -in @('test', 'tests') })) {
        Write-Log "left out vendor\$($library.Parent.Name)\$($library.Name)\$($tests.Name)"
        Remove-Item -LiteralPath $tests.FullName -Recurse -Force
    }
}

# help\.
#
# The app shows the website's guide and manual pages as its help, built into help\ by
# tools\build-help.php. The build renders Markdown with league/commonmark and symfony/yaml,
# which the shipped --no-dev vendor\ leaves out. It runs on the site's own packages instead,
# installed from site\composer.lock into a scratch copy of site\ under the work root, outside
# the stage, and takes the staged autoloader for the App\ classes it links with. The scratch
# copy is removed, so no site\ file and no site vendor\ reaches the installer.
# Tests\Unit\Deployment\InstallerPayloadTest gates it. See docs/HELP_PAGES.md "The build".
Write-Log "building help\ from the website's pages"
$helpSite = Join-Path $workRoot 'help-site'
if (Test-Path -LiteralPath $helpSite) { Remove-Item -LiteralPath $helpSite -Recurse -Force }
New-Item -ItemType Directory -Path $helpSite -Force | Out-Null
foreach ($item in @('src', 'content', 'data', 'composer.json', 'composer.lock')) {
    Copy-Item -LiteralPath (Join-Path $appRoot "site\$item") -Destination $helpSite -Recurse -Force
}
$siteShots = Join-Path $appRoot 'site\public\shots'
if (Test-Path -LiteralPath $siteShots) {
    New-Item -ItemType Directory -Path (Join-Path $helpSite 'public') -Force | Out-Null
    Copy-Item -LiteralPath $siteShots -Destination (Join-Path $helpSite 'public') -Recurse -Force
}
# ErrorActionPreference drops to Continue for the reason the vendor install above gives.
$previousPreference = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
& composer install "--working-dir=$helpSite" --no-dev --no-scripts --no-interaction --quiet
$composerExit = $LASTEXITCODE
$ErrorActionPreference = $previousPreference
if ($composerExit -ne 0) { throw "composer install of the site's packages for the help build failed (exit $composerExit)" }
$helpBuild = Invoke-BundledPhpCli $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot @(
    (Join-Path $appRoot 'tools\build-help.php'),
    "--out=$(Join-Path $stageDir 'help')",
    "--site=$helpSite",
    "--autoload=$(Join-Path $stageDir 'vendor\autoload.php')",
    "--autoload=$(Join-Path $helpSite 'vendor\autoload.php')"
)
Remove-Item -LiteralPath $helpSite -Recurse -Force -ErrorAction SilentlyContinue
if ($helpBuild.Status -ne 0) {
    throw "The help build failed (exit $($helpBuild.Status)). $(($helpBuild.Lines -join ' ').Trim())"
}
Write-Log (($helpBuild.Lines -join ' ').Trim())

# The staged tree renders through the runtime about to be bundled, as post-install.ps1 and every
# start do, so the build and the install apply MercureModule's one rule.
Write-Log "checking the Mercure module of $frankenPhpExe"
Assert-RenderServesBundledMercure $frankenPhpExe $runtimeCheckIni $runtimeCheckRoot $stageDir
Remove-Item -LiteralPath $runtimeCheckRoot -Recurse -Force -ErrorAction SilentlyContinue

# The bundled runtimes.
#
# libwatcher-c.dll is not optional payload, even though server.worker_watch defaults to
# false. It is a load-time import of frankenphp.exe, so omitting it means the service never
# starts, with 0xC0000135 and no message naming the file. It is also the file antivirus
# heuristics flag. See deploy\windows\README.md.
$runtimeDir = Join-Path $stageDir 'runtime'
New-Item -ItemType Directory -Path (Join-Path $runtimeDir 'frankenphp') -Force | Out-Null
New-Item -ItemType Directory -Path (Join-Path $runtimeDir 'winsw') -Force | Out-Null
Copy-BundleFiles $bundleDir (Join-Path $runtimeDir 'frankenphp') $bundleFiles
Copy-Item -LiteralPath $WinSw -Destination (Join-Path $runtimeDir 'winsw\winsw.exe') -Force

$watcher = Join-Path $runtimeDir 'frankenphp\libwatcher-c.dll'
if (-not (Test-Path $watcher)) {
    throw "libwatcher-c.dll is missing from $FrankenPhpDir. frankenphp.exe imports it at load time, so an installer built without it produces a service that never starts. Restore it (antivirus may have quarantined it) before building."
}

# Only the extensions deploy\php.windows.ini loads ship.
#
# The bundle carries 36 php_*.dll files and the ini loads a handful, so the rest are removed
# with the libraries only they import: libpq for pgsql, libenchant2 and its GLib trio for
# enchant, libsasl for ldap and libsodium for sodium. A kept extension that needs a removed
# library would fail to load, and the check below runs every one the ini names.
$stagedRuntime = Join-Path $runtimeDir 'frankenphp'
$iniExtensions = @(Get-Content -LiteralPath (Join-Path $appRoot 'deploy\php.windows.ini') |
    Where-Object { $_ -match '^\s*extension\s*=\s*(php_[a-z0-9_]+\.dll)\s*$' } |
    ForEach-Object { $Matches[1].ToLowerInvariant() })
if ($iniExtensions.Count -lt 5) {
    throw "deploy\php.windows.ini names $($iniExtensions.Count) extension(s), fewer than the app loads. Refusing to remove the rest."
}
$removedExtensions = @(Get-ChildItem -LiteralPath (Join-Path $stagedRuntime 'ext') -Filter 'php_*.dll' |
    Where-Object { $iniExtensions -notcontains $_.Name.ToLowerInvariant() })
$removedExtensions | Remove-Item -Force
$extensionOnlyLibraries = @('libpq.dll', 'libenchant2.dll', 'glib-2.dll', 'gmodule-2.dll', 'gobject-2.dll', 'libsasl.dll', 'libsodium.dll')
foreach ($library in $extensionOnlyLibraries) {
    Remove-Item -LiteralPath (Join-Path $stagedRuntime $library) -Force -ErrorAction SilentlyContinue
}
Write-Log ("kept $($iniExtensions.Count) extension(s), removed $($removedExtensions.Count) and " +
    "$($extensionOnlyLibraries.Count) libraries only they import")

# The bundle's programs and libraries that Tabularr never runs are left out too, so none of them is
# installed, signed, or judged by antivirus. Get-UnusedBundleFiles says why each one is unused.
Remove-UnusedBundleFiles $stagedRuntime
Write-Log "left out the $(@(Get-UnusedBundleFiles).Count) programs and libraries of the bundle that Tabularr never runs"

# libsqlite3.dll is rebuilt from the pinned amalgamation without /Qspectre and replaces the
# bundle's copy. The bundle's DLL makes every SQLite operation cost about 1.45 times as much.
# See deploy/windows/README.md, "The bundled SQLite library".
#
# libsqlite3.build.json ships beside it, and verify-install.ps1 checks the installed DLL's
# SHA-256 against it. The build is not bit-reproducible, so the record is the only hash to
# compare with.
$sqliteDist = Join-Path $workRoot 'sqlite'
Write-Log 'building libsqlite3.dll without /Qspectre'
# A signed build has build-sqlite.ps1 sign the DLL before it writes the record, so the record's
# SHA-256, which verify-install.ps1 compares the installed DLL with, is the signed file's.
$sqliteSigning = $(if ($signing) { $WindowsSigning } else { '' })
& (Join-Path $appRoot 'deploy\windows\sqlite\build-sqlite.ps1') -FrankenPhpDir $bundleDir -OutputDir $sqliteDist -WorkDir (Join-Path $workRoot 'sqlite-build') -WindowsSigning $sqliteSigning
$builtSqlite = Join-Path $sqliteDist 'libsqlite3.dll'
$sqliteRecord = Join-Path $sqliteDist 'libsqlite3.build.json'
if (-not (Test-Path $builtSqlite) -or -not (Test-Path $sqliteRecord)) {
    throw "libsqlite3.dll or libsqlite3.build.json is missing from $sqliteDist after build-sqlite.ps1. An installer built without it ships the bundle's /Qspectre DLL and every query runs about 1.45 times slower."
}
Copy-Item -LiteralPath $builtSqlite -Destination (Join-Path $runtimeDir 'frankenphp\libsqlite3.dll') -Force
Copy-Item -LiteralPath $sqliteRecord -Destination (Join-Path $runtimeDir 'frankenphp\libsqlite3.build.json') -Force
$stagedSqliteHash = (Get-FileHash -LiteralPath (Join-Path $runtimeDir 'frankenphp\libsqlite3.dll') -Algorithm SHA256).Hash.ToLowerInvariant()
if ($stagedSqliteHash -ne (Get-Content -LiteralPath $sqliteRecord -Raw | ConvertFrom-Json).sha256) {
    throw "The staged libsqlite3.dll is not the one build-sqlite.ps1 produced (sha256 $stagedSqliteHash)."
}
Write-Log "libsqlite3.dll staged (sha256 $stagedSqliteHash)"

# The Visual C++ runtime, app-local.
#
# The FrankenPHP bundle does not carry it and the app cannot start without it.
# frankenphp.exe and php8ts.dll both import VCRUNTIME140.dll, and other bundled DLLs pull in
# VCRUNTIME140_1.dll and MSVCP140.dll. Those come from the Microsoft Visual C++ 2015-2022
# Redistributable, which is not part of a clean Windows 10 or 11 install. The
# api-ms-win-crt-* imports are the UCRT and do ship with Windows.
#
# Measured on a clean VM: without these, frankenphp.exe dies at load with 0xC0000135 before a
# line of its own code runs, so the installer's first use of it fails with
# `exit -1073741515` and no indication of the cause. It passes every test on a development
# box, which has the redistributable because Visual Studio put it there, which is the
# borrowing the clean-VM pass exists to catch and why verify-install.ps1 is never run here.
#
# They are app-local rather than chained through vc_redist.x64.exe. This installer's premise
# is that the user installs nothing else, local deployment of these DLLs is a supported
# Microsoft redistribution mode, and the executable's own directory is searched before the
# system paths. It costs about 1.8 MB against a 44 MB payload. The trade is servicing,
# because an app-local CRT does not get Windows Update's security fixes, and it is why the
# folder is copied whole rather than by hand-picking the three names above: the closure of
# what those DLLs themselves import is not obvious, and a hand-picked list that is one name
# short fails the way this bug did.
if ([string]::IsNullOrWhiteSpace($VcRedistDir)) {
    $VcRedistDir = Find-VcRedistDir (Get-VcRedistRoots)
}
if (-not $VcRedistDir -or -not (Test-Path $VcRedistDir)) {
    throw "The Visual C++ redistributable DLLs were not found. Without them the installed app dies at startup with 0xC0000135 on any machine that has no VC++ runtime - which is most clean Windows installs. Install the Visual Studio 2026 Build Tools with the C++ workload, whose toolset linked the bundled PHP, or pass -VcRedistDir pointing at a Microsoft.VC14x.CRT\\x64 folder."
}
$vcLibraries = @(Copy-VcRuntime $VcRedistDir $stagedRuntime)

# Presence is not enough, so this asserts the three names the bundle imports. A redist folder
# for the wrong architecture copies cleanly and satisfies nothing.
foreach ($crt in @('vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll')) {
    if (-not (Test-Path (Join-Path $runtimeDir "frankenphp\$crt"))) {
        throw "$crt is missing after copying from $VcRedistDir. That folder is not an x64 VC++ redistributable."
    }
}
Assert-VcRuntimeCoversBundle $stagedRuntime
Write-Log "runtimes bundled (VC++ CRT from $VcRedistDir)"

# The CA bundle.
#
# The FrankenPHP Windows bundle ships no CA certificates and its OpenSSL has no usable
# default store on Windows, so without this file every outbound HTTPS request from the
# installed app fails with "unable to get local issuer certificate". Measured against the
# real bundle. It affects any HTTPS Servarr, Plex or Mercure target as well as the tool
# downloads, and it stays invisible because the usual setup is plaintext HTTP on the LAN and
# because Settings, Security lets a user turn verification off, which turns the fault into a
# downgrade.
#
# It is placed beside frankenphp.exe, where deploy\render-php-ini.ps1 looks for it when it
# renders the php.ini, which names it only when it is there. It is Mozilla's set, as curated and
# published by the cURL project, in the one dated file cacert.json pins. The cache names the file by
# its date too, so a list an older pin left there is not read.
$caPin = Read-CaListPin (Join-Path $installerDir 'cacert.json')
$caBundle = Join-Path $CacheDir $caPin.Name
if (-not (Test-Path -LiteralPath $caBundle)) {
    Write-Log "downloading $($caPin.Name) (Mozilla CA bundle, via curl.se)"
    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $ProgressPreference = 'SilentlyContinue'
        Invoke-WebRequest -Uri $caPin.Url -OutFile $caBundle -UseBasicParsing -TimeoutSec 120
    } finally {
        $ErrorActionPreference = $previousPreference
    }
}
if (-not (Test-Path -LiteralPath $caBundle)) {
    throw "$($caPin.Name) could not be downloaded. Without it the installed app cannot validate any TLS certificate, so tool downloads and every HTTPS integration fail. Fetch $($caPin.Url) by hand into $CacheDir and re-run."
}
$caCount = Assert-CaList $caBundle $caPin
Copy-Item -LiteralPath $caBundle -Destination (Join-Path $stagedRuntime 'cacert.pem') -Force
Write-Log "certificate list $($caPin.Name) staged ($caCount certificates)"

# The files of the runtime that are not the pinned zip's, as the build put them there. The certificate
# list has to stay the pinned one.
$addedFiles = @{ 'cacert.pem' = $caPin.Sha256 }
foreach ($name in @('libsqlite3.dll', 'libsqlite3.build.json') + $vcLibraries) {
    $addedFiles[$name] = (Get-FileHash -LiteralPath (Join-Path $stagedRuntime $name) -Algorithm SHA256).Hash
}

# A signed build signs every program and library of the bundle it ships, frankenphp.exe, php.exe,
# php8ts.dll, the extensions, and the libraries they load, because antivirus judges an unsigned
# program by its bytes alone, as ESET judged libwatcher-c.dll. The pin checked the unsigned copies
# above, and each signed one has to be its copy with a signature added and nothing else, so the
# pinned hash still covers every byte FrankenPHP wrote. The files the build put there itself are
# skipped: libsqlite3.dll is signed where it is built, and Microsoft signed the C++ runtime. The
# checks below run the signed copies, so a signature that broke one would stop the build.
$stagedExe = Join-Path $stagedRuntime 'frankenphp.exe'
if ($signing) {
    $signedBundle = Invoke-SignBundle $stagedRuntime $bundleDir $bundleFiles @($addedFiles.Keys) $signScript $WindowsSigning
    foreach ($name in $signedBundle.Keys) { $addedFiles[$name] = $signedBundle[$name] }
    Write-Log "signed the $($signedBundle.Count) programs and libraries of the bundle, and without its signature each one is the pinned file"
}

# Every extension the ini loads still loads from the trimmed runtime, checked once the CA
# bundle is staged so the rendered php.ini finds it. composer.json's required
# extensions are compiled in or loaded, and ffi and gd are the suggested ones Windows loads.
$trimCheckRoot = Join-Path $workRoot 'trim-check'
if (Test-Path -LiteralPath $trimCheckRoot) { Remove-Item -LiteralPath $trimCheckRoot -Recurse -Force }
$trimCheckIni = Initialize-TabularrPhpIni -FrankenPhpExe $stagedExe -DataDir $trimCheckRoot -AppRoot $appRoot
$trimCheck = Invoke-BundledPhpCli $stagedExe $trimCheckIni $trimCheckRoot @((Join-Path $appRoot 'deploy\check-runtime-extensions.php'), '--with-suggested=ffi,gd')
$said = ($trimCheck.Lines -join ' ').Trim()
if ($trimCheck.Status -ne 0 -or $said -match 'Unable to load|Warning') {
    throw "The trimmed runtime does not load every extension it needs (exit $($trimCheck.Status)). $said"
}
Write-Log $said

# Setup has to carry both signing keys, and the trimmed runtime has to check a signature with
# them. A package without either would be offered no update it could trust.
$keyCheck = Invoke-BundledPhpCli $stagedExe $trimCheckIni $trimCheckRoot @((Join-Path $appRoot 'deploy\check-update-keys.php'), "--app=$stageDir")
$said = ($keyCheck.Lines -join ' ').Trim()
if ($keyCheck.Status -ne 0) { throw "The update feed could not be checked (exit $($keyCheck.Status)). $said" }
Write-Log $said
Remove-Item -LiteralPath $trimCheckRoot -Recurse -Force -ErrorAction SilentlyContinue

# The archive extractor.
#
# 7za.exe unpacks the tool downloads, both .7z and .zip, for bin\install-tool.php. It is not
# in the repository, because like the VC++ DLLs it is third-party payload, fetched here and
# cached. The bootstrap is two pinned downloads, where 7zr.exe extracts 7za.exe from the
# "Extra" package, because that package is itself a .7z and nothing on a clean build host is
# guaranteed to open one.
#
# 7za.exe is LGPL, with BSD-3 for parts, and this redistributes it, so its License.txt ships
# beside it. Do not drop that file to save 4 KB.
#
# Both downloads are SHA-256 pinned. This binary ships to every user machine, where it is the
# extractor for downloads pinned to the byte, so an unverified fetch here would be the one
# unpinned link in a chain whose point is pinning, and a compromised build-host fetch would
# propagate into every installer cut from it.
#
# Both downloads name their release, so the bytes behind a URL never change and a pin holds
# across a 7-Zip release. Only the GitHub release page keeps a 7zr.exe per version, because
# upstream's own `/a/7zr.exe` is a single path that every release overwrites, which broke this
# pin once. The two downloads come from the same release, 26.02, and one moving without the
# other is what the 7za.exe pin below would catch.
#
# The two extracted files are pinned as well as their two sources, because the cache
# short-circuits the download once it holds them, so a build that verified only the downloads
# would leave the files that ship unchecked on every run after the first.
$sevenZrSha256      = '56b8cc9f4971cef253644fafe54063ed7fdca551d4dee0f8c6baa81b855acd72'
$sevenExtraSha256   = '081df9e9311dfd9c9e0e98c1c80180b99bb51e4cb24156b5f3057fe3c259d70a'
$sevenZaSha256      = 'bfb34635f295df13ea1677c0d51d08fafd2da21a1c0bea252df6342d40e511a0'
$sevenLicenseSha256 = '39d2187b942cc88818dd959e53c6b7dddd152097a42061467c4d56050168d646'

# WinSW.NET461.exe of WinSW 2.12.0, which runs the service. The staged copy is checked, because the
# file beside the build is one a person downloaded once.
$winSwSha256 = 'b5066b7bbdfba1293e5d15cda3caaea88fbeab35bd5b38c41c913d492aadfc4f'
Assert-FileHash (Join-Path $runtimeDir 'winsw\winsw.exe') $winSwSha256 'winsw.exe, from WinSW 2.12.0,'
# A signed build signs the staged copy, which has to be the pinned file with a signature added, as
# the bundle's programs are. The file beside the build stays unsigned, so its pin holds next time.
$winSwShipped = $winSwSha256
if ($signing) {
    $winSwShipped = Invoke-SignPinnedCopy (Join-Path $runtimeDir 'winsw\winsw.exe') $WinSw $winSwSha256 $signScript $WindowsSigning
    Write-Log 'winsw.exe is signed, and without its signature it is the pinned file'
}

$sevenZipDir = Join-Path $runtimeDir '7zip'
New-Item -ItemType Directory -Path $sevenZipDir -Force | Out-Null
$sevenZa = Join-Path $CacheDir '7za.exe'
$sevenZaLicense = Join-Path $CacheDir '7zip-License.txt'
if (-not (Test-Path $sevenZa) -or -not (Test-Path $sevenZaLicense)) {
    $sevenZr = Join-Path $CacheDir '7zr.exe'
    $sevenExtra = Join-Path $CacheDir '7z-extra.7z'
    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $ProgressPreference = 'SilentlyContinue'
        if (-not (Test-Path $sevenZr)) {
            Write-Log 'downloading 7zr.exe (extractor bootstrap)'
            Invoke-WebRequest -Uri 'https://github.com/ip7z/7zip/releases/download/26.02/7zr.exe' -OutFile $sevenZr -UseBasicParsing -TimeoutSec 120
        }
        if (-not (Test-Path $sevenExtra)) {
            Write-Log 'downloading the 7-Zip Extra package'
            Invoke-WebRequest -Uri 'https://www.7-zip.org/a/7z2602-extra.7z' -OutFile $sevenExtra -UseBasicParsing -TimeoutSec 180
        }
    } finally {
        $ErrorActionPreference = $previousPreference
    }

    # Verified before 7zr.exe is executed and before the archive is handed to it. Running an
    # unverified binary to unpack an unverified archive would check the payload after the
    # code that could have compromised the build host had run.
    if (-not (Test-Path $sevenZr)) {
        throw '7zr.exe could not be downloaded. Fetch https://github.com/ip7z/7zip/releases/download/26.02/7zr.exe by hand into the build cache and re-run. Take it from the release page rather than https://www.7-zip.org/a/7zr.exe, which serves whichever release is current.'
    }
    if (-not (Test-Path $sevenExtra)) {
        throw 'The 7-Zip Extra package could not be downloaded. Fetch https://www.7-zip.org/a/7z2602-extra.7z by hand into the build cache and re-run.'
    }
    Assert-FileHash $sevenZr $sevenZrSha256 '7zr.exe'
    Assert-FileHash $sevenExtra $sevenExtraSha256 'The 7-Zip Extra package'

    # `e` rather than `x`, because both wanted files are taken flat out of the archive, and
    # License.txt is renamed on the way into the cache so it cannot collide with anything
    # else there.
    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $sevenZr e $sevenExtra "-o$CacheDir" -y '7za.exe' 'License.txt' | Out-Null
    } finally {
        $ErrorActionPreference = $previousPreference
    }
    $extractedLicense = Join-Path $CacheDir 'License.txt'
    if (Test-Path $extractedLicense) { Move-Item -LiteralPath $extractedLicense -Destination $sevenZaLicense -Force }
}
if (-not (Test-Path $sevenZa)) {
    throw '7za.exe could not be produced. Without it the installed app cannot unpack a downloaded tool, so the FFmpeg/MediaInfo/MKVToolNix checkboxes silently do nothing. Fetch https://www.7-zip.org/a/7z2602-extra.7z by hand, extract 7za.exe + License.txt into the build cache, and re-run.'
}
if (-not (Test-Path $sevenZaLicense)) {
    throw 'The 7-Zip License.txt is missing. 7za.exe is LGPL and we redistribute it, so the license text has to ship with it.'
}
# Outside the block above, so they run on the cache-hit path too, which is the path that
# skipped every other check.
Assert-FileHash $sevenZa $sevenZaSha256 '7za.exe'
Assert-FileHash $sevenZaLicense $sevenLicenseSha256 'The 7-Zip License.txt'
Copy-Item -LiteralPath $sevenZa -Destination (Join-Path $sevenZipDir '7za.exe') -Force
Copy-Item -LiteralPath $sevenZaLicense -Destination (Join-Path $sevenZipDir 'License.txt') -Force
# A signed build signs the staged copy as it signs winsw.exe, and the cached one stays unsigned.
$sevenZaShipped = $sevenZaSha256
if ($signing) {
    $sevenZaShipped = Invoke-SignPinnedCopy (Join-Path $sevenZipDir '7za.exe') $sevenZa $sevenZaSha256 $signScript $WindowsSigning
    Write-Log '7za.exe is signed, and without its signature it is the pinned file'
}
Write-Log 'archive extractor staged (7za.exe + license)'

# The compiled executables.
#
# TabularrShell.exe, the desktop app's window, built with cargo as a Tauri app, and
# TabularrRun.exe, the scheduled task's action, are built here rather than committed,
# because they are build products and a checked-in binary is one nobody can review. See
# build-shell.ps1 for the two toolchains and what each expects to find.
#
# A build that cannot produce them is fatal. The installer ships the desktop app on every
# run, so an installer built without the shell lets a user pick a mode whose Start menu
# shortcut points at a file that is not there, which is a broken install produced by a build
# that reported success. Stopping here, on the build host, with a message saying what to
# fetch is better. TabularrRun.exe is less visibly fatal and not optional either, because
# install-logon-task.ps1 falls back to powershell.exe without it, which works and puts the
# console flash back on every launch of a packaged install.
#
# The staged copy of deploy\windows\shell\ is replaced rather than added to, because the tree
# carries the C# source, the manifest and the build script, which are the build-time material
# the installer-directory allowlist above keeps out of the payload. Replacing it also keeps
# `desktop\` out of the payload, because the Rust source is never staged and only its output
# is.
$shellStage = Join-Path $stageDir 'deploy\windows\shell'
$shellBuilder = Join-Path $appRoot 'deploy\windows\shell\build-shell.ps1'
$shellDist = Join-Path $workRoot 'shell'

Write-Log 'building TabularrShell.exe (the app window), TabularrRun.exe (task launcher), and TabularrTray.exe (tray icon)'
& $shellBuilder -OutputDir $shellDist -Version $version

$shellExe = Join-Path $shellDist 'TabularrShell.exe'
if (-not (Test-Path $shellExe)) {
    throw "TabularrShell.exe was not produced. The desktop app cannot be installed without it."
}

# Tabularr's own three programs are signed where they were built, before the stage copies them, so
# every copy that ships carries the signature.
if ($signing) {
    foreach ($program in @($shellExe, (Join-Path $shellDist 'TabularrRun.exe'), (Join-Path $shellDist 'TabularrTray.exe'))) {
        Invoke-SignScript $signScript $WindowsSigning @('-Path', $program)
    }
}

if (Test-Path $shellStage) { Remove-Item -LiteralPath $shellStage -Recurse -Force }
New-Item -ItemType Directory -Path $shellStage -Force | Out-Null
Copy-Item -Path (Join-Path $shellDist '*') -Destination $shellStage -Force

# Assert what shipped. TabularrRun.exe and TabularrTray.exe fail quietly, because the install
# works and a console flashes at every launch or no icon shows, which is why they are asserted
# here rather than left to be noticed.
foreach ($shipped in @('TabularrShell.exe', 'TabularrRun.exe', 'TabularrTray.exe')) {
    if (-not (Test-Path (Join-Path $shellStage $shipped))) {
        throw "$shipped is missing from the staged shell."
    }
}

# Assert what must not ship. The Tauri shell links its webview binding statically, so the
# three Microsoft.Web.WebView2 SDK DLLs a C# window needs are dead weight. They are checked
# for because a stale dist folder is invisible: build-shell.ps1 wipes its output directory,
# and a hand-run of an older build-shell into a shared -OutputDir, or a half-reverted branch,
# would put them back with nothing else to complain. verify-install.ps1 makes the same
# assertion against the installed tree.
foreach ($banned in @('Microsoft.Web.WebView2.Core.dll',
        'Microsoft.Web.WebView2.WinForms.dll', 'WebView2Loader.dll')) {
    if (Test-Path (Join-Path $shellStage $banned)) {
        throw ("$banned is in the staged shell. The Tauri window does not use the WebView2 " +
            "SDK, so this is a stale build product and must not ship.")
    }
}
Write-Log 'app window, task launcher, and tray icon staged'

# The PowerShell scripts are signed last, once the stage holds everything Setup installs, because a
# script staged after the signing would ship unsigned. Setup and Tabularr run each with
# -ExecutionPolicy Bypass, so nothing refuses an unsigned script, but an antivirus program judges an
# unsigned script by its contents alone, as it judged the programs before they were signed.
$stagedScripts = @(Get-StagedScripts $stageDir)
$signedScripts = @()
if ($signing) {
    $signedScripts = @(Invoke-SignStagedScripts $stageDir $signScript $WindowsSigning)
    Write-Log "signed $($signedScripts.Count) PowerShell scripts"
}

# The list of every file this version ships, which retired-program-files.ps1 compares with what
# earlier versions installed. It is written last, once the stage holds the whole payload, and names
# itself. Its first line is how many paths follow.
$programFilesRoot = (Get-Item -LiteralPath $stageDir).FullName.TrimEnd('\')
$programFilesList = 'deploy\windows\program-files.txt'
$programFiles = @(@(Get-ChildItem -LiteralPath $programFilesRoot -Recurse -File -Force |
            ForEach-Object { $_.FullName.Substring($programFilesRoot.Length + 1) }) + $programFilesList | Sort-Object -Unique)
[System.IO.File]::WriteAllLines((Join-Path $programFilesRoot $programFilesList), [string[]](@([string]$programFiles.Count) + $programFiles))
Write-Log "listed $($programFiles.Count) program files"

# Compile. The whole stage is measured again, because vendor\ and runtime\ were not in the
# checkout when its own files were measured.
Assert-FitsUnderMaxPath (Measure-CopiedPaths $stageDir $stageDir)
Assert-StagedRuntime $stagedRuntime $bundleFiles $addedFiles
Assert-FileHash (Join-Path $runtimeDir 'winsw\winsw.exe') $winSwShipped 'winsw.exe, from WinSW 2.12.0,'
Assert-FileHash (Join-Path $sevenZipDir '7za.exe') $sevenZaShipped '7za.exe'
Assert-FileHash (Join-Path $sevenZipDir 'License.txt') $sevenLicenseSha256 'The 7-Zip License.txt'
if (-not (Test-Path $OutputDir)) { New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null }
Write-Log 'compiling'
$isccArguments = @("/DAppVersion=$version", "/DDbSchemaVersion=$databaseSchemaVersion", "/DDbMinimumSchemaVersion=$databaseMinimumSchemaVersion", "/DConfigSchemaVersion=$configSchemaVersion", "/DStageDir=$stageDir", "/DOutputDir=$OutputDir")
# ISCC runs the sign tool on the uninstaller and then on Setup, and fails the compile when it exits
# with anything but 0. In the command, $q stands for a quotation mark and $f for the quoted file, and
# a dollar sign of a path is written twice.
if ($signing) {
    $quoted = { param([string] $path) '$q' + $path.Replace('$', '$$') + '$q' }
    $isccArguments += @('/DSignSetup', ('/Stabularr=powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' +
            (& $quoted $signScript) + ' -Config ' + (& $quoted $WindowsSigning) + ' -Path $f'))
}
& $Iscc @isccArguments (Join-Path $installerDir 'tabularr.iss')
if ($LASTEXITCODE -ne 0) { throw "ISCC failed (exit $LASTEXITCODE)" }

$setup = Get-ChildItem -Path $OutputDir -Filter '*.exe' | Sort-Object LastWriteTime | Select-Object -Last 1
# The release's digest of Setup is taken from this file after the build ends, so it is the digest of
# the signed file.
if ($signing) {
    $signature = Get-AuthenticodeSignature -LiteralPath $setup.FullName
    if ("$($signature.Status)" -ne 'Valid' -or $null -eq $signature.TimeStamperCertificate) {
        throw "$($setup.FullName) is not validly signed with a timestamp after ISCC signed it ($($signature.Status))."
    }
    Write-Log "Setup is signed by $($signature.SignerCertificate.Subject), with a timestamp"
}
Write-ScriptRecord $setup.FullName $stagedScripts $signedScripts
Write-Log ("built {0} ({1:N1} MB)" -f $setup.FullName, ($setup.Length / 1MB))
if (-not $signing) {
    Write-Log 'This Setup is unsigned, because TABULARR_WINDOWS_SIGNING is not set. A release refuses it.'
}
Write-CaListAge $caPin ([datetime]::UtcNow)

$buildLock.Dispose()
