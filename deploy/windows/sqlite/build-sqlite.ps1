<#
.SYNOPSIS
    Build the libsqlite3.dll that the Windows installer ships in place of the bundle's.

.DESCRIPTION
    Compiles the SQLite amalgamation pinned in libsqlite3.json with the winlibs release flags
    minus /Qspectre. The FrankenPHP bundle's DLL is the same source built with /Qspectre, and
    its lfence instructions make every SQLite operation cost about 1.45 times as much. See
    deploy/windows/README.md, "The bundled SQLite library".

    The DLL is refused when its disassembly holds any lfence, when it reports a version or
    source id other than the pin, or when PRAGMA compile_options lacks ENABLE_COLUMN_METADATA
    or ENABLE_FTS5. The bundle's own php.exe then loads it through php_sqlite3.dll and
    php_pdo_sqlite.dll, and that process's module list must name the built file.

    The build also refuses when the bundle's own libsqlite3.dll reports a version other than the
    pin. The swap changes build flags alone, so a bundle that moves to another SQLite waits for
    the pin to move with it.

    The built DLL's PRAGMA compile_options, read through each extension, must equal the bundle
    DLL's list, which the bundle's php.exe reads before the download. The error names every
    missing and every extra option. COMPILER= is left out of the comparison, because the
    compiler is whichever Visual Studio release vswhere finds. libsqlite3.build.json records
    both lists.

    Nothing reaches -OutputDir until every check has passed.

.PARAMETER FrankenPhpDir
    The extracted FrankenPHP Windows bundle, the folder holding php.exe and ext\.

.PARAMETER OutputDir
    Receives libsqlite3.dll, libsqlite3.pdb and libsqlite3.build.json. Defaults to dist\
    under the cache directory.

.PARAMETER CacheDir
    Holds the downloaded amalgamation. Defaults to build-cache\ beside this script, which is
    gitignored.

.PARAMETER WorkDir
    Holds the extracted source and the intermediate build, and is emptied first. Defaults to
    tabularr-sqlite-build under the system temp directory. build-installer.ps1 passes a
    folder of its checkout's own, so two checkouts build at the same time.

.PARAMETER WindowsSigning
    The signing file of Tabularr's Artifact Signing account, which build-installer.ps1 passes when
    it signs. The DLL is then signed before the probe loads it and before libsqlite3.build.json
    records its SHA-256. Left out, the DLL stays unsigned.

.PARAMETER CheckOnly
    Writes one line per missing build tool to the pipeline and builds nothing.
    deploy\build.ps1 runs this among its Windows prerequisites.

.EXAMPLE
    deploy\windows\sqlite\build-sqlite.ps1 -FrankenPhpDir $env:USERPROFILE\.frankenphp
#>
[CmdletBinding()]
param(
    [string] $FrankenPhpDir,
    [string] $OutputDir,
    [string] $CacheDir,
    [string] $WorkDir,
    [string] $WindowsSigning,
    [switch] $CheckOnly
)

$ErrorActionPreference = 'Stop'

function Write-Log([string] $message) {
    Write-Host "[build-sqlite] $message"
}

# vcvars64.bat of the newest Visual Studio instance that has the x64 C++ tools, or $null.
function Find-VcVars {
    $vswhere = Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer\vswhere.exe'
    if (-not (Test-Path -LiteralPath $vswhere)) { return $null }
    $installation = & $vswhere -latest -products '*' `
        -requires 'Microsoft.VisualStudio.Component.VC.Tools.x86.x64' -property installationPath |
        Select-Object -First 1
    if ([string]::IsNullOrWhiteSpace($installation)) { return $null }
    $vcvars = Join-Path $installation 'VC\Auxiliary\Build\vcvars64.bat'
    if (-not (Test-Path -LiteralPath $vcvars)) { return $null }

    return $vcvars
}

$vcvars = Find-VcVars
if ($CheckOnly) {
    if ($null -eq $vcvars) {
        'The Visual Studio C++ build tools were not found. The installer compiles libsqlite3.dll with them. Install Visual Studio 2022 Build Tools with the "Desktop development with C++" workload: winget install Microsoft.VisualStudio.2022.BuildTools --override "--add Microsoft.VisualStudio.Workload.VCTools --includeRecommended --passive"'
    }
    return
}
if ($null -eq $vcvars) {
    throw 'vcvars64.bat was not found through vswhere. Install Visual Studio 2022 Build Tools with the "Desktop development with C++" workload.'
}

if ([string]::IsNullOrWhiteSpace($FrankenPhpDir)) { throw '-FrankenPhpDir is required.' }
$bundlePhp = Join-Path $FrankenPhpDir 'php.exe'
$bundleDll = Join-Path $FrankenPhpDir 'libsqlite3.dll'
foreach ($required in @($bundlePhp, $bundleDll, (Join-Path $FrankenPhpDir 'php8ts.dll'),
        (Join-Path $FrankenPhpDir 'ext\php_sqlite3.dll'), (Join-Path $FrankenPhpDir 'ext\php_pdo_sqlite.dll'))) {
    if (-not (Test-Path -LiteralPath $required)) { throw "$required is missing from the FrankenPHP bundle." }
}

if ([string]::IsNullOrWhiteSpace($CacheDir)) { $CacheDir = Join-Path $PSScriptRoot 'build-cache' }
if ([string]::IsNullOrWhiteSpace($OutputDir)) { $OutputDir = Join-Path $CacheDir 'dist' }
New-Item -ItemType Directory -Path $CacheDir -Force | Out-Null
$CacheDir = (Resolve-Path -LiteralPath $CacheDir).Path

# A previous run's DLL is removed first, so a failed build leaves nothing for the installer to ship.
foreach ($stale in @('libsqlite3.dll', 'libsqlite3.pdb', 'libsqlite3.build.json')) {
    $path = Join-Path $OutputDir $stale
    if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force }
}

$manifest = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'libsqlite3.json') -Raw | ConvertFrom-Json
foreach ($field in @('version', 'source_id', 'url', 'sha3_256', 'compile_flags', 'link_flags', 'defines')) {
    if ($null -eq $manifest.$field) { throw "libsqlite3.json has no '$field'." }
}
$versionPattern = '^(\d+)\.(\d+)\.(\d+)$'
if ($manifest.version -notmatch $versionPattern) { throw "libsqlite3.json version '$($manifest.version)' is not major.minor.patch." }
if (@($manifest.compile_flags) -contains '/Qspectre') { throw 'libsqlite3.json compiles with /Qspectre, which is the flag this build exists to drop.' }
Write-Log "SQLite $($manifest.version) from $($manifest.url)"

# The bundle's php.exe runs from the bundle, so the loader gives php_sqlite3.dll the bundle's
# own libsqlite3.dll. This runs before the download, so a stale pin fails in seconds.
$previous = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
try {
    $bundleOutput = "$(& $bundlePhp -n -d "extension_dir=$(Join-Path $FrankenPhpDir 'ext')" -d extension=sqlite3 (Join-Path $PSScriptRoot 'probe-sqlite.php') bundle)".Trim()
    $bundleExit = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $previous
}
$bundleReport = $null
if ($bundleExit -eq 0 -and $bundleOutput.StartsWith('{')) { $bundleReport = $bundleOutput | ConvertFrom-Json }
if ($null -eq $bundleReport -or "$($bundleReport.version)" -notmatch $versionPattern) {
    throw "Could not read the bundle's SQLite version with $bundlePhp (exit $bundleExit): $bundleOutput"
}
$bundleVersion = "$($bundleReport.version)"
$bundleOptions = @($bundleReport.compile_options | ForEach-Object { "$_" })
if ($bundleOptions.Count -eq 0) {
    throw "The bundle's libsqlite3.dll reports no PRAGMA compile_options, so the built DLL has nothing to be compared with."
}
if ($bundleVersion -ne $manifest.version) {
    throw ("The FrankenPHP bundle ships SQLite $bundleVersion and libsqlite3.json pins $($manifest.version)." + [Environment]::NewLine +
        "Move the pin to $bundleVersion : set version, source_id, url and sha3_256 in libsqlite3.json from the sqlite.org amalgamation of that release, then build again.")
}
Write-Log "the bundle's own libsqlite3.dll is SQLite $bundleVersion, the pinned version, with $($bundleOptions.Count) compile options"

# COMPILER= names the Visual Studio release, which the build leaves to vswhere rather than pinning.
function Get-ComparedOptions([string[]] $options) {
    return @($options | Where-Object { -not $_.StartsWith('COMPILER=', [StringComparison]::Ordinal) })
}

# Every option one list holds and the other lacks, compared ordinally.
function Get-MissingOptions([string[]] $from, [string[]] $in) {
    $present = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::Ordinal)
    foreach ($option in $in) { [void] $present.Add($option) }

    return @($from | Where-Object { -not $present.Contains($_) })
}

# PHP runs the SHA3-256, because the .NET Framework under Windows PowerShell 5.1 has none.
function Get-Sha3([string] $path) {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $output = "$(& $bundlePhp -n (Join-Path $PSScriptRoot 'probe-sqlite.php') hash $path)".Trim()
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0 -or $output -notmatch '^[0-9a-f]{64}$') { throw "Could not hash $path with $bundlePhp (exit $exit): $output" }

    return $output
}

$zip = Join-Path $CacheDir ([System.IO.Path]::GetFileName(([uri] $manifest.url).AbsolutePath))
if (-not (Test-Path -LiteralPath $zip)) {
    Write-Log "downloading $($manifest.url)"
    $partial = "$zip.part"
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $ProgressPreference = 'SilentlyContinue'
        [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
        Invoke-WebRequest -Uri $manifest.url -OutFile $partial -UseBasicParsing -TimeoutSec 180
    } finally {
        $ErrorActionPreference = $previous
    }
    if (-not (Test-Path -LiteralPath $partial)) { throw "The amalgamation could not be downloaded. Fetch $($manifest.url) by hand into $CacheDir and re-run." }
    Move-Item -LiteralPath $partial -Destination $zip -Force
}

# Verified on every run, because the cache is a directory anything can write to.
$sha3 = Get-Sha3 $zip
if ($sha3 -ne $manifest.sha3_256) {
    throw ("$zip does not match the SHA3-256 pinned in libsqlite3.json." + [Environment]::NewLine +
        "  expected $($manifest.sha3_256)" + [Environment]::NewLine +
        "  actual   $sha3" + [Environment]::NewLine +
        'Delete it and re-run. If the hash still differs, verify the new bytes by hand before changing the pin.')
}
Write-Log 'amalgamation hash verified'

# The source is re-extracted from the verified archive on every run. The intermediate build,
# about 94 MB with the two disassembly listings, lives outside the checkout, because
# build-installer.ps1 copies deploy\ into its stage before trimming it.
if ([string]::IsNullOrWhiteSpace($WorkDir)) {
    $WorkDir = Join-Path ([System.IO.Path]::GetTempPath()) 'tabularr-sqlite-build'
}
$work = $WorkDir
if (Test-Path -LiteralPath $work) { Remove-Item -LiteralPath $work -Recurse -Force }
New-Item -ItemType Directory -Path $work -Force | Out-Null
Expand-Archive -LiteralPath $zip -DestinationPath (Join-Path $work 'src') -Force
$source = Get-ChildItem -LiteralPath (Join-Path $work 'src') -Recurse -Filter 'sqlite3.c' | Select-Object -First 1
if ($null -eq $source) { throw "$zip holds no sqlite3.c." }

# The compiler runs inside one cmd.exe that called vcvars64.bat, so this PowerShell keeps its own environment.
$obj = Join-Path $work 'sqlite3.obj'
$dll = Join-Path $work 'libsqlite3.dll'
$pdb = Join-Path $work 'libsqlite3.pdb'
$disasm = Join-Path $work 'libsqlite3.disasm.txt'
$bundleDisasm = Join-Path $work 'bundle.disasm.txt'
$clArgs = @('/nologo', '/c') + @($manifest.compile_flags) +
    @($manifest.defines | ForEach-Object { "`"/D$_`"" }) +
    @("`"/Fo$obj`"", "`"/Fd$(Join-Path $work 'sqlite3-cl.pdb')`"", "`"$($source.FullName)`"")
$linkArgs = @('/nologo', '/DLL', '/DEBUG') + @($manifest.link_flags) + @("`"/OUT:$dll`"", "`"/PDB:$pdb`"", "`"$obj`"")
$script = @(
    '@echo off',
    "call `"$vcvars`" >nul",
    'if errorlevel 1 exit /b 10',
    "cl $($clArgs -join ' ')",
    'if errorlevel 1 exit /b 11',
    "link $($linkArgs -join ' ')",
    'if errorlevel 1 exit /b 12',
    "dumpbin /nologo /disasm `"/out:$disasm`" `"$dll`"",
    'if errorlevel 1 exit /b 13'
)
if (Test-Path -LiteralPath $bundleDll) {
    $script += "dumpbin /nologo /disasm `"/out:$bundleDisasm`" `"$bundleDll`""
}
$buildCmd = Join-Path $work 'build.cmd'
[System.IO.File]::WriteAllText($buildCmd, ($script -join "`r`n") + "`r`n", (New-Object System.Text.ASCIIEncoding))

Write-Log "compiling with $vcvars"
$previousPath = $env:PATH
$previous = $ErrorActionPreference
$ErrorActionPreference = 'Continue'
try {
    # vcvars64.bat calls vswhere.exe by name and prints an error when it is not on PATH.
    $env:PATH = (Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer') + ';' + $env:PATH
    & cmd.exe /d /c $buildCmd | ForEach-Object { Write-Log "  $_" }
    $buildExit = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $previous
    $env:PATH = $previousPath
}
if ($buildExit -ne 0) { throw "The SQLite build failed (exit $buildExit). $buildCmd holds the commands." }

# The disassembly has to be a real one before a zero lfence count means anything.
function Measure-Disassembly([string] $path) {
    $text = [System.IO.File]::ReadAllText($path)

    return [pscustomobject]@{
        Calls   = [regex]::Matches($text, '\bcall\b').Count
        Lfences = [regex]::Matches($text, '\blfence\b').Count
    }
}
$built = Measure-Disassembly $disasm
if ($built.Calls -lt 1000) { throw "The disassembly of $dll holds only $($built.Calls) calls, so it is not a disassembly of SQLite." }
if ($built.Lfences -ne 0) { throw "$dll holds $($built.Lfences) lfence instructions. It was compiled with /Qspectre or a flag that implies it." }
$bundleNote = ''
if (Test-Path -LiteralPath $bundleDisasm) { $bundleNote = ", the bundle's DLL $((Measure-Disassembly $bundleDisasm).Lfences)" }
Write-Log "lfence count: the built DLL 0$bundleNote"

# A signed build signs the DLL here, so the probe below loads the signed file and the record takes the
# signed file's SHA-256, which verify-install.ps1 compares the installed DLL with. sign-file.ps1 runs
# in a PowerShell of its own, as build-installer.ps1 runs it, so this build never holds the signing
# file's values.
if (-not [string]::IsNullOrWhiteSpace($WindowsSigning)) {
    $signScript = Join-Path (Split-Path -Parent $PSScriptRoot) 'installer\sign-file.ps1'
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $signScript -Config $WindowsSigning -Path $dll | ForEach-Object { Write-Log "  $_" }
        $signExit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($signExit -ne 0) { throw "Signing $dll failed (exit $signExit), and sign-file.ps1 said why above." }
}

# php.exe runs from a directory whose only libsqlite3.dll is the built one, which the loader searches first.
$probeDir = Join-Path $work 'probe'
New-Item -ItemType Directory -Path (Join-Path $probeDir 'ext') -Force | Out-Null
Copy-Item -LiteralPath $bundlePhp -Destination $probeDir
Copy-Item -LiteralPath (Join-Path $FrankenPhpDir 'php8ts.dll') -Destination $probeDir
Copy-Item -LiteralPath (Join-Path $FrankenPhpDir 'ext\php_sqlite3.dll') -Destination (Join-Path $probeDir 'ext')
Copy-Item -LiteralPath (Join-Path $FrankenPhpDir 'ext\php_pdo_sqlite.dll') -Destination (Join-Path $probeDir 'ext')
Copy-Item -LiteralPath $dll -Destination $probeDir
$probeDll = Join-Path $probeDir 'libsqlite3.dll'

$start = New-Object System.Diagnostics.ProcessStartInfo
$start.FileName = Join-Path $probeDir 'php.exe'
$start.Arguments = ('-n -d "extension_dir={0}" -d extension=sqlite3 -d extension=pdo_sqlite "{1}" check' -f
    (Join-Path $probeDir 'ext'), (Join-Path $PSScriptRoot 'probe-sqlite.php'))
$start.WorkingDirectory = $probeDir
$start.UseShellExecute = $false
$start.RedirectStandardInput = $true
$start.RedirectStandardOutput = $true
$start.RedirectStandardError = $true
$probe = [System.Diagnostics.Process]::Start($start)
$errors = $probe.StandardError.ReadToEndAsync()
try {
    $line = $probe.StandardOutput.ReadLine()
    $probe.Refresh()
    $loaded = @($probe.Modules | Where-Object { $_.ModuleName -ieq 'libsqlite3.dll' } | ForEach-Object { $_.FileName })
} finally {
    $probe.StandardInput.Close()
    $rest = $probe.StandardOutput.ReadToEnd()
    $probe.WaitForExit()
}
if ($probe.ExitCode -ne 0 -or $null -eq $line -or -not $line.StartsWith('{')) {
    $said = (@($line, $rest, $errors.Result) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) -join ' '
    throw "The bundle's php.exe could not use the built DLL (exit $($probe.ExitCode)): $said"
}
if ($loaded.Count -ne 1 -or -not [string]::Equals($loaded[0], $probeDll, [StringComparison]::OrdinalIgnoreCase)) {
    throw "php.exe loaded libsqlite3.dll from '$($loaded -join "', '")' rather than $probeDll."
}
$report = $line | ConvertFrom-Json

foreach ($engine in @('sqlite3', 'pdo')) {
    $version = $report."${engine}_version"
    $sourceId = $report."${engine}_source_id"
    $options = @($report."${engine}_compile_options")
    if ($version -ne $manifest.version -or $sourceId -ne $manifest.source_id) {
        throw "Through $engine the built DLL reports $version ($sourceId), not the pinned $($manifest.version) ($($manifest.source_id))."
    }
    foreach ($option in @('ENABLE_COLUMN_METADATA', 'ENABLE_FTS5')) {
        if ($options -notcontains $option) { throw "Through $engine the built DLL's compile_options lack $option." }
    }
    $missing = @(Get-MissingOptions (Get-ComparedOptions $bundleOptions) (Get-ComparedOptions $options))
    $extra = @(Get-MissingOptions (Get-ComparedOptions $options) (Get-ComparedOptions $bundleOptions))
    if ($missing.Count -gt 0 -or $extra.Count -gt 0) {
        $lines = @("Through $engine the built DLL's compile_options differ from the bundle's libsqlite3.dll.")
        if ($missing.Count -gt 0) { $lines += "  missing, which the bundle has: $($missing -join ', ')" }
        if ($extra.Count -gt 0) { $lines += "  extra, which the bundle lacks: $($extra -join ', ')" }
        $lines += 'Change the defines in libsqlite3.json until the two lists match, then build again.'
        throw ($lines -join [Environment]::NewLine)
    }
}
$compiler = @($report.sqlite3_compile_options) | Where-Object { $_ -like 'COMPILER=*' } | Select-Object -First 1
$bundleCompiler = $bundleOptions | Where-Object { $_ -like 'COMPILER=*' } | Select-Object -First 1
Write-Log "php.exe loaded $probeDll through php_sqlite3 and php_pdo_sqlite: SQLite $($report.sqlite3_version), FTS5 and column metadata present"
Write-Log "compile_options match the bundle's $($bundleOptions.Count) apart from the compiler: built $compiler, bundle $bundleCompiler"

# The record verify-install.ps1 checks the installed DLL against. The two option lists serve an audit.
New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null
Copy-Item -LiteralPath $dll -Destination $OutputDir -Force
Copy-Item -LiteralPath $pdb -Destination $OutputDir -Force
$record = [ordered]@{
    version                = $manifest.version
    source_id              = $manifest.source_id
    source_url             = $manifest.url
    source_sha3            = $manifest.sha3_256
    sha256                 = (Get-FileHash -LiteralPath $dll -Algorithm SHA256).Hash.ToLowerInvariant()
    compile_flags          = @($manifest.compile_flags)
    link_flags             = @($manifest.link_flags)
    defines                = @($manifest.defines)
    compile_options        = @($report.sqlite3_compile_options)
    bundle_compile_options = $bundleOptions
}
[System.IO.File]::WriteAllText((Join-Path $OutputDir 'libsqlite3.build.json'),
    ($record | ConvertTo-Json -Depth 3), (New-Object System.Text.UTF8Encoding($false)))
Write-Log "built $(Join-Path $OutputDir 'libsqlite3.dll') (sha256 $($record.sha256))"
