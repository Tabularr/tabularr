<#
.SYNOPSIS
    Build the three executables this deployment ships, the app's window in Tauri and Rust, and
    the scheduled task's launcher and the notification area icon in C#, into one output folder.

.DESCRIPTION
    Called by deploy\windows\installer\build-installer.ps1, and runnable by hand while
    working on either one.

    Three executables, two toolchains:

        TabularrShell.exe   The app's window. A Tauri 2 app with its source in desktop\,
                                built with cargo and shipped as one self-contained exe.
        TabularrRun.exe     The scheduled task's action. It runs deploy\run-app.ps1
                                through powershell.exe and waits, so that Windows never
                                paints a console for it. It references nothing but the
                                framework.
        TabularrTray.exe        The icon in the notification area, from tray\*.cs. It
                                references nothing but the framework, and its icons are
                                compiled in.

    They are built together because they are staged together and the installer treats them as
    one payload. A build that produced only some would install a desktop app that cannot open a
    window, a scheduled task that flashes a console, or a server with no icon.

    The Tauri shell links its webview binding statically and talks to the Edge WebView2
    Evergreen runtime already on the user's machine, so it needs none of the three
    Microsoft.Web.WebView2 SDK DLLs a C# WebView2 host ships beside itself. This script takes
    no -WebView2Dir, the installer ships none of those DLLs, and verify-install.ps1 asserts
    their absence so a stale build cannot reintroduce them.

    TabularrShell.exe is cargo's output, and MediaBrowserShell.cs is deleted. Do not add
    a compile step for it back: a second implementation of the close paths is how the first
    one drifted into carrying a start cycle nobody was fixing.

    TabularrRun.exe and TabularrTray.exe are C# 5 through the in-box compiler. They reference
    nothing but the framework, need no SDK, and add no toolchain to a build host, which is why
    -SkipWindow can build both on a machine with no Rust.

    Rust is an expected input rather than a download, as FrankenPHP, WinSW and the VC++
    redistributable are in build-installer.ps1. The build expects to find rustup's cargo and
    names how to get it when it is absent, and rustup installs the version that
    desktop\rust-toolchain.toml pins on the first build:

        winget install Rustlang.Rustup

    The MSVC linker comes from Visual Studio Build Tools, under "Desktop development with
    C++". The first build needs crates.io, Cargo.lock is committed so the versions are pinned,
    and `cargo vendor` is the recourse when a build box has to go offline.

.PARAMETER OutputDir
    Where the executables land. Defaults to a gitignored `dist` folder beside this script.

.PARAMETER Csc
    Path to csc.exe, for the two C# executables. Found automatically.

.PARAMETER Cargo
    Path to cargo.exe. Found on PATH by default.

.PARAMETER Version
    The version the two C# executables carry, such as 0.1.0.13087-beta. build-installer.ps1 passes
    the one it is building.

.PARAMETER SkipWindow
    Build the two C# executables and leave the window out, for working on them.

.EXAMPLE
    deploy\windows\shell\build-shell.ps1
#>
[CmdletBinding()]
param(
    [string] $OutputDir,
    [string] $Csc,
    [string] $Cargo,
    [string] $Version = '0.0.0',
    [switch] $SkipWindow
)

$ErrorActionPreference = 'Stop'

$shellDir = $PSScriptRoot

function Write-Log([string] $message) {
    Write-Host "[build-shell] $message"
}

# The compiler.
if ([string]::IsNullOrWhiteSpace($Csc)) {
    $Csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
}
if (-not (Test-Path $Csc)) {
    throw ("csc.exe not found at $Csc. It ships with the .NET Framework and is present on " +
        "every supported Windows install; if it is genuinely missing, pass -Csc.")
}

# The Rust toolchain.
if ([string]::IsNullOrWhiteSpace($Cargo)) {
    $cargoCommand = Get-Command cargo -ErrorAction SilentlyContinue
    if ($cargoCommand) { $Cargo = $cargoCommand.Source }
}

if (-not $SkipWindow -and (-not $Cargo -or -not (Test-Path $Cargo))) {
    throw ("cargo was not found. The app's window cannot be built without the Rust toolchain." +
        [Environment]::NewLine + "Get it with:" + [Environment]::NewLine +
        "    winget install Rustlang.Rustup" + [Environment]::NewLine +
        "rustup installs the version desktop\rust-toolchain.toml pins on the first build." + [Environment]::NewLine +
        "The MSVC linker comes from Visual Studio Build Tools (Desktop development with C++)." +
        [Environment]::NewLine + "Then re-run, or pass -Cargo.")
}

# Output.
if ([string]::IsNullOrWhiteSpace($OutputDir)) {
    $OutputDir = Join-Path $shellDir 'dist'
}
if (Test-Path $OutputDir) {
    Remove-Item -LiteralPath $OutputDir -Recurse -Force
}
New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null

# Compiling.
#
# ErrorActionPreference drops to Continue across the compile and $LASTEXITCODE decides. Under
# 'Stop', PowerShell 5.1 turns anything a native command writes to stderr into a terminating
# error, so a csc warning would kill this script before the exit-code check below could
# produce a message naming the file and line. The composer call in build-installer.ps1 has the
# same trap and the same fix.
function Invoke-Csc {
    param(
        [string] $ExeName,
        [string[]] $Arguments
    )

    Write-Log "compiling $ExeName (C# 5, $Csc)"

    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $compilerOutput = & $Csc @Arguments
        $compileExit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousPreference
    }

    if ($compileExit -ne 0) {
        throw ("Compiling $ExeName failed (csc exit $compileExit):" + [Environment]::NewLine +
            (($compilerOutput | Out-String).Trim()) + [Environment]::NewLine +
            "Remember this is the C# 5 compiler - string interpolation, ?., nameof and " +
            "expression-bodied members are all errors here.")
    }
}

# TabularrShell.exe, the app's window, built with Tauri.
#
# It has the stderr trap Invoke-Csc has, and cargo hits it harder, because cargo writes all of
# its progress to stderr, so under ErrorActionPreference='Stop' a successful build becomes a
# terminating error on its first "Compiling" line. The exit code is the verdict.
#
# The stderr is not captured with `2>&1`. Redirecting a native command's stderr wraps every
# line in an ErrorRecord, which is what makes it fatal under 'Stop', so capturing the
# diagnostics would reintroduce the trap. Cargo's errors go to the console, where they are
# readable.
#
# A warning in Tabularr's own crate stops the build, as it does in deploy/linux/build-desktop.sh.
# `cargo rustc` hands `-D warnings` to the crate itself and not to its dependencies, whose lints
# Cargo caps. The refusal is safe because desktop\rust-toolchain.toml pins the compiler, and the
# rustup proxy that `cargo` on the PATH is reads that file in desktop\, so a new Rust release
# cannot add a warning between two builds.
$appRoot = (Resolve-Path (Join-Path $shellDir '..\..\..')).Path
if (-not $SkipWindow) {
    $desktopDir = Join-Path $appRoot 'desktop'
    $exePath = Join-Path $OutputDir 'TabularrShell.exe'

    if (-not (Test-Path (Join-Path $desktopDir 'Cargo.toml'))) {
        throw "No Cargo.toml under $desktopDir. The app's window is a Tauri app and its source is missing."
    }

    Write-Log "building TabularrShell.exe (cargo --release, $desktopDir)"

    # Only rustup's cargo reads desktop\rust-toolchain.toml. A cargo installed another way compiles
    # with its own version and says nothing, so the version it answers in desktop\ is compared with
    # the pin before anything compiles.
    $pinned = [regex]::Match((Get-Content -Raw -LiteralPath (Join-Path $desktopDir 'rust-toolchain.toml')), '(?m)^channel\s*=\s*"([0-9][0-9.]*)"').Groups[1].Value

    $previousPreference = $ErrorActionPreference
    $previousLocation = Get-Location
    $ErrorActionPreference = 'Continue'
    try {
        Set-Location -LiteralPath $desktopDir
        $cargoVersion = (& $Cargo --version) -join ' '
        if ($cargoVersion -notmatch ("^cargo " + [regex]::Escape($pinned) + " ")) {
            throw ("The cargo at $Cargo answers '$cargoVersion' in $desktopDir, and desktop\rust-toolchain.toml " +
                "pins Rust $pinned. Only rustup's cargo follows the pin, so put rustup's cargo first on the PATH, or pass it as -Cargo.")
        }
        & $Cargo rustc --release --locked -- -D warnings
        $cargoExit = $LASTEXITCODE
    } finally {
        Set-Location -LiteralPath $previousLocation
        $ErrorActionPreference = $previousPreference
    }

    if ($cargoExit -ne 0) {
        throw ("Building TabularrShell.exe failed (cargo exit $cargoExit), because the crate did not " +
            "compile or it warned. Cargo's diagnostics are above this message.")
    }

    # Cargo names the binary from Cargo.toml's [[bin]], and a rename there leaves this copy
    # pointing at a file that no longer exists while the build itself succeeds.
    $cargoExe = Join-Path $desktopDir 'target\release\TabularrShell.exe'
    if (-not (Test-Path $cargoExe)) {
        throw ("cargo reported success but produced no $cargoExe. " +
            "Check the [[bin]] name in desktop\Cargo.toml still matches TabularrShell.")
    }

    Copy-Item -LiteralPath $cargoExe -Destination $exePath -Force

    Write-Log ("built {0} ({1:N0} bytes)" -f $exePath, (Get-Item $exePath).Length)
    Write-Log "  no WebView2 SDK DLLs: the Tauri shell links its webview binding statically"
}

# The version and the company are a file of their own beside the sources, because csc takes neither on
# its command line. The company is AppVersion::AUTHOR, which every package names.
# Windows reads a file version of four numbers, so the channel behind it is in the product version
# alone.
$versionSource = Join-Path $OutputDir 'version.cs'
if ($Version -notmatch '^(\d+(?:\.\d+){2,3})(?:-[0-9A-Za-z.]+)?$') {
    throw "TabularrRun.exe and TabularrTray.exe cannot carry the version '$Version'."
}
$numericVersion = $Matches[1]
$appVersionSource = Get-Content -LiteralPath (Join-Path $appRoot 'src\Core\AppVersion.php') -Raw -Encoding utf8
if ($appVersionSource -notmatch "const string AUTHOR = '([\w .-]+)';") {
    throw 'AppVersion.php names no AUTHOR for TabularrRun.exe and TabularrTray.exe.'
}
Set-Content -LiteralPath $versionSource -Encoding utf8 -Value @(
    'using System.Reflection;',
    "[assembly: AssemblyVersion(`"1.0.0.0`")]",
    "[assembly: AssemblyCompany(`"$($Matches[1])`")]",
    "[assembly: AssemblyFileVersion(`"$numericVersion`")]",
    "[assembly: AssemblyInformationalVersion(`"$Version`")]"
)
$appIcon = Join-Path $appRoot 'desktop\icons\icon.ico'

# TabularrRun.exe, the scheduled task's action.
#
# /target:winexe is the point of this executable. A GUI-subsystem process gets no console,
# which is the only way to stop Windows painting one when Task Scheduler starts the app. See
# the header of TabularrRun.cs.
#
# /platform:anycpu is what keeps ESET from removing it. ESET's real-time protection removed
# every fresh x64 build of this launcher from its detection update of 2026-12-02, as soon as
# the file was written, and removed none of the builds for any processor, which are the same
# program in every other byte. The tray stays x64, because ESET has never removed it.
#
# A program built for any processor, without /prefer32bit, runs as a 64-bit process on a 64-bit
# Windows, so Environment.SystemDirectory is the real System32 rather than the 32-bit folder
# Windows redirects a 32-bit process to, and that is where it looks for powershell.exe.
#
# There are no WebView2 references, because this one is framework-only, which is why it builds
# on a machine with no SDK, although nothing calls it that way, since the shell needs one.
$runExePath = Join-Path $OutputDir 'TabularrRun.exe'
$runSource = Join-Path $shellDir 'TabularrRun.cs'
$runManifest = Join-Path $shellDir 'TabularrRun.manifest'

Invoke-Csc -ExeName 'TabularrRun.exe' -Arguments @(
    '/nologo',
    '/target:winexe',
    '/platform:anycpu',
    '/optimize+',
    '/warnaserror+',
    ('/out:"' + $runExePath + '"'),
    ('/win32manifest:"' + $runManifest + '"'),
    ('/win32icon:"' + $appIcon + '"'),
    '/reference:System.dll',
    ('"' + $versionSource + '"'),
    ('"' + $runSource + '"')
)

if (-not (Test-Path $runExePath)) {
    throw "csc reported success but produced no $runExePath."
}

Write-Log ("built {0} ({1:N0} bytes)" -f $runExePath, (Get-Item $runExePath).Length)

# TabularrTray.exe, the icon in the notification area.
#
# /target:winexe, because it lives on screen as an icon and has nothing to say to a console.
#
# /subsystemversion:6.02, because Windows draws the windows of a program from before Windows 8 with
# an older frame, whose title sits against the edge.
$trayExePath = Join-Path $OutputDir 'TabularrTray.exe'
$traySource = Join-Path $shellDir 'tray'

# The icons are compiled in, so the program draws what it was built with and reads no file for it.
$trayIcons = @(Get-ChildItem -LiteralPath (Join-Path $shellDir '..\tray-icons') -Filter '*.ico' | Sort-Object Name)
if ($trayIcons.Count -ne 26) {
    throw "deploy\windows\tray-icons holds $($trayIcons.Count) icons, and the tray has 26. Run python brand/logo/build.py."
}

try {
    Invoke-Csc -ExeName 'TabularrTray.exe' -Arguments (@(
        '/nologo',
        '/target:winexe',
        '/platform:x64',
        '/subsystemversion:6.02',
        '/optimize+',
        '/warnaserror+',
        ('/out:"' + $trayExePath + '"'),
        ('/win32manifest:"' + (Join-Path $traySource 'TabularrTray.manifest') + '"'),
        ('/win32icon:"' + $appIcon + '"'),
        '/reference:System.dll',
        '/reference:System.Drawing.dll',
        '/reference:System.Runtime.Serialization.dll',
        '/reference:System.ServiceProcess.dll',
        '/reference:System.Windows.Forms.dll',
        '/reference:System.Xml.dll',
        ('"' + $versionSource + '"'),
        ('"' + (Join-Path $traySource '*.cs') + '"')
    ) + @($trayIcons | ForEach-Object { '/resource:"' + $_.FullName + '",' + $_.Name }))
} finally {
    Remove-Item -LiteralPath $versionSource -Force -ErrorAction SilentlyContinue
}

if (-not (Test-Path $trayExePath)) {
    throw "csc reported success but produced no $trayExePath."
}

Write-Log ("built {0} ({1:N0} bytes)" -f $trayExePath, (Get-Item $trayExePath).Length)
