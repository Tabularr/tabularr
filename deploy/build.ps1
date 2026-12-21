<#
.SYNOPSIS
    Build a Tabularr release artifact: the Windows installer, the Debian package, the RPM
    package, the Arch package, the macOS server tarball or the container image, or everything
    a release needs in one run.

.DESCRIPTION
    One entry point for every distribution shape, because the commands underneath are long,
    machine-specific, and have two failure modes that read as something else:

      * The .deb needs `--composer` explicitly. WSL inherits the Windows PATH, so
        `command -v composer` inside the distro finds the Windows composer on /mnt/c, which
        is a shell script needing a `php` Debian does not have. build-deb.sh's own fallback
        then fails with `php: not found`, after staging, which reads as a broken build
        script rather than a PATH accident.
      * The .deb needs the `-gnu` FrankenPHP rather than the default musl one. See
        docs/PACKAGING.md "The runtime". Both binaries sit in the same folder and
        either will produce a package, and only one produces a working one.

    Neither is discoverable from the error it causes.

    Every shape stamps the TMDB and TheTVDB project keys into its staged copy, from the JSON
    file the user variable TABULARR_PROVIDER_KEYS names. The file lives outside every
    repository, and no target builds without it unless -WithoutProviderKeys is given.

    Everything is checked before anything is built, so a missing tool is reported as the one
    sentence that fixes it rather than as a compiler error twenty minutes into a stage.

.PARAMETER Target
    windows, deb, rpm, arch, all, docker, macos or release. Omit it to be asked, and the menu
    then offers each of them, with docker once for each -Arch.

    all builds the four packages, windows, deb, rpm and arch. docker builds the container image
    and macos the macOS server tarball. Both are left out of all, because each is a different
    distribution shape and the image is a much longer build.

    release builds everything a release needs that this PC can build, in one run: the four
    packages, the macOS server tarball, the container image for both architectures, and the
    sources archive of the Windows and macOS runtimes, which deploy/notices/runtime-sources.py
    writes and which needs Python 3.9 or later. It carries the provider keys and builds from the
    pinned runtimes and a fresh vendor/, so it refuses -WithoutProviderKeys, -SkipComposer,
    -Arch and the options that name a runtime, and it refuses a checkout with uncommitted
    changes, which tools/prepare-release.php would refuse. The arm64 image needs the arm64
    runtime, which a Mac with Apple silicon builds in an arm64 Linux virtual machine, so without
    that runtime the check says so and the run builds the amd64 image alone. The run ends by
    naming what a release still needs and where each is made, such as the Mac app and its disk
    image, which deploy/macos/assemble-app.sh makes on the build rig.

    The .rpm builds on the same WSL Debian rig as the .deb, from the same staged payload.
    It needs `apt install rpm rpmlint` in the
    distro, which the prerequisite check names when it is missing.

    The Arch package builds on the same rig too, with makepkg in a pinned Arch container
    under the distro's Podman.

    Every Linux package carries the desktop window, which deploy/linux/build-desktop.sh
    compiles in a debian:12 container before any package is staged. It needs
    `apt install podman` in the distro. See docs/DESKTOP.md "Linux".

    macos builds the macOS server tarball on the same rig, from the same staged payload with
    the pinned macOS runtime in place of the Linux one. It is opt-in, like docker.

.PARAMETER Arch
    The container image's architecture: amd64, arm64 or both, amd64 by default. It applies to
    -Target docker only. Each architecture is its own archive,
    tabularr-<version>-<arch>-image.tar, and every archive names its image tabularr:dev, so
    `docker load` gives the name compose.yaml, the quadlet and verify-install.sh expect.

    arm64 on this amd64 rig runs under QEMU, which needs
    `apt install qemu-user-static binfmt-support` in the distro. The prerequisite check names it
    when it is missing. The arm64 image runs deploy\linux\dist\frankenphp-linux-aarch64, which
    a Mac with Apple silicon builds in an arm64 Linux virtual machine, so it is copied there with
    its sources tar first, once it is checked as docs/PACKAGING.md "The macOS and arm64 runtimes"
    says.

.PARAMETER FrankenPhpDir
    The extracted FrankenPHP Windows bundle. Left out, the installer build downloads the zip
    deploy\frankenphp.json pins and keeps it in deploy\windows\installer\build-cache. It refuses a
    bundle other than the pinned one.

.PARAMETER WinSw
    winsw.exe, for the Windows service wrapper. Found automatically at
    deploy\windows\installer\build-cache\winsw.exe in this checkout, then C:\tools\winsw.exe,
    then %USERPROFILE%\tools\winsw.exe.

.PARAMETER Distro
    The WSL distribution that builds Linux artifacts. Defaults to Debian, because the
    Debian rig is the disposable one.

.PARAMETER LinuxFrankenPhp
    Path inside the distro to the Linux FrankenPHP binary. Left empty, the build makes it with
    deploy/linux/build-frankenphp.sh, which keeps its output while the recipe is unchanged. The
    package build refuses a binary other than the one deploy/frankenphp.json pins.

.PARAMETER MacFrankenPhp
    Path inside the distro to the macOS FrankenPHP binary. Left out, the tarball build downloads
    the one deploy/frankenphp.json pins and keeps it in deploy/macos/build-cache. It refuses a
    binary other than the pinned one.

.PARAMETER Rcodesign
    Path inside the distro to rcodesign, which signs the macOS server tarball with the Developer ID
    that TABULARR_SIGNING_IDENTITY names, as docs/PACKAGING.md "Developer ID signing" says. Without
    that file the tarball is left unsigned, the Mac window opens no Server from it, and
    tools/prepare-release.php refuses it.

.PARAMETER ComposerPhar
    Path inside the distro to composer.phar. It runs on the bundled FrankenPHP, so the
    distro needs no PHP of its own.

.PARAMETER SkipComposer
    Reuse the previous run's staged vendor/. It is for iterating on packaging rather than
    for an artifact anyone will install.

.PARAMETER WithoutProviderKeys
    Build a package that carries neither project key, and read no key file. Its TMDB and
    TheTVDB connections ask for the user's own keys. Its build record says so, and
    tools/prepare-release.php refuses it. -Target release builds a release's files, so it
    refuses this. After every other choice, the menu asks whether to build such a test package,
    and Enter answers no.

.PARAMETER CheckOnly
    Check everything the target needs, say what it would build and, for -Target release, what a
    release still needs, and build nothing. The exit code is 0 when nothing is missing.

.EXAMPLE
    deploy\build.ps1
    Asks which one to build.

.EXAMPLE
    deploy\build.ps1 -Target deb

.EXAMPLE
    deploy\build.ps1 -Target release -CheckOnly
    Says whether this PC can build a release now, and what the release would still need.

.NOTES
    Double-clicking deploy\build.cmd runs this with the menu and keeps the window open.
#>
[CmdletBinding()]
param(
    [ValidateSet('windows', 'deb', 'rpm', 'arch', 'all', 'docker', 'macos', 'release')]
    [string] $Target,
    [ValidateSet('amd64', 'arm64', 'both')]
    [string] $Arch = 'amd64',
    [string] $FrankenPhpDir,
    [string] $WinSw,
    [string] $Distro = 'Debian',
    [string] $LinuxFrankenPhp = '',
    [string] $MacFrankenPhp = '',
    [string] $ComposerPhar = '/opt/build/composer.phar',
    [string] $Rcodesign = '/opt/build/rcodesign/bin/rcodesign',
    [switch] $SkipComposer,
    [switch] $WithoutProviderKeys,
    [switch] $CheckOnly
)

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot

function Write-Step([string] $message) { Write-Host "[build] $message" -ForegroundColor Cyan }
function Write-Good([string] $message) { Write-Host "[build] $message" -ForegroundColor Green }
function Write-Bad([string] $message) { Write-Host "[build] $message" -ForegroundColor Red }

# What is being built.
#
# The version is parsed rather than executed, the way the build scripts read it, so this
# needs no PHP. The build number is git's commit count, as docs/VERSIONING.md says. It is
# stamped into the staged copy at package time and never committed, so a checkout reads
# three parts here and every artifact below reads four.
#
# This also answers the question for the Linux builds. A git worktree's `.git` is a file
# holding an absolute path to the real repository, written in the vocabulary of whoever
# created it, which here is a Windows path with a drive letter. git inside WSL does not
# recognize `C:/...` as absolute, appends it to the current directory, and reports "not a
# git repository" naming a path with a drive letter in the middle, so `git rev-list` fails
# inside WSL for every worktree and no Linux artifact can be built from one without the
# build number passed in. Windows git reads it, so the values are computed once here and
# handed down.
#
# Every build number carries the base offset read from deploy/build-number-base. git counts
# this repository's history and the offset covers the history that precedes it, so the
# number keeps rising across a republished repository. An unreadable offset is fatal for the
# reason an uncountable history is: a build that drops it publishes a version lower than one
# already released and nothing downstream can tell. See docs/VERSIONING.md, "Build-number
# base".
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

function Get-BuildFacts {
    $source = Get-Content -Path (Join-Path $repoRoot 'src\Core\AppVersion.php') -Raw
    $core = [regex]::Match($source, "const\s+string\s+VERSION\s*=\s*'([^']+)'")
    $channel = [regex]::Match($source, "const\s+string\s+CHANNEL\s*=\s*'([^']*)'")
    if (-not $core.Success) { throw 'Could not read VERSION from src\Core\AppVersion.php' }

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $build = "$(& git --no-replace-objects -C $repoRoot rev-list --count HEAD)".Trim()
        $buildExit = $LASTEXITCODE
        $commit = "$(& git -C $repoRoot rev-parse --short HEAD)".Trim()
        $commitExit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($buildExit -ne 0 -or $build -notmatch '^\d+$') {
        throw "git could not count commits in $repoRoot. Every build stamps the commit count into the version and refuses to produce an untraceable artifact, so this is fatal. Build from the git repository, with git on PATH."
    }
    $build = "$([int]$build + (Get-BuildNumberBase -Root $repoRoot))"
    if ($commitExit -ne 0 -or [string]::IsNullOrWhiteSpace($commit)) {
        throw "git could not read the current commit in $repoRoot."
    }
    $fullCommit = "$(& git -C $repoRoot rev-parse HEAD)".Trim()
    $changes = "$(& git -C $repoRoot status --porcelain)".Trim()

    $version = "$($core.Groups[1].Value).$build"
    $release = $core.Groups[1].Value
    if ($channel.Success -and $channel.Groups[1].Value -ne '') {
        $version = "$version-$($channel.Groups[1].Value)"
        $release = "$release-$($channel.Groups[1].Value)"
    }
    return [pscustomobject]@{
        Release    = $release
        Version    = $version
        Build      = $build
        Commit     = $commit
        FullCommit = $fullCommit
        Clean      = ($changes -eq '')
    }
}

# The metadata provider key file every shape stamps from.
#
# TABULARR_PROVIDER_KEYS names a JSON file outside every repository with the TMDB and TheTVDB
# project keys. It is read from this process and then from the user's own variables, because
# a variable set with setx reaches no process that was already running. Each shape's build reads
# the file itself, and this reads only its path.
function Get-ProviderKeysFile {
    $path = $env:TABULARR_PROVIDER_KEYS
    if ([string]::IsNullOrWhiteSpace($path)) {
        $path = [Environment]::GetEnvironmentVariable('TABULARR_PROVIDER_KEYS', 'User')
    }
    if ([string]::IsNullOrWhiteSpace($path)) { return '' }
    return $path.Trim()
}

# The Developer ID signing file deploy/macos/sign-app.sh reads, or an empty string. It is the file
# itself, and this reads only its path.
function Get-SigningIdentityFile {
    $path = $env:TABULARR_SIGNING_IDENTITY
    if ([string]::IsNullOrWhiteSpace($path)) {
        $path = [Environment]::GetEnvironmentVariable('TABULARR_SIGNING_IDENTITY', 'User')
    }
    if ([string]::IsNullOrWhiteSpace($path)) { return '' }
    return $path.Trim()
}

# What keeps the macOS server tarball from being signed, or nothing. A release refuses an unsigned
# tarball, because the Mac window opens only a Server signed with Tabularr's Developer ID.
function Test-MacSigningPrerequisites {
    $identity = Get-SigningIdentityFile
    if ($identity -eq '' -or -not (Test-Path -LiteralPath $identity -PathType Leaf)) {
        return @('TABULARR_SIGNING_IDENTITY names no signing file, so the macOS server tarball cannot be signed, and a release refuses an unsigned one. docs/PACKAGING.md "Developer ID signing" says what the file holds.')
    }
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $missing = (& wsl.exe -d $Distro -e sh -c "test -x '$Rcodesign' || echo NORCODESIGN") -join ' '
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($missing -match 'NORCODESIGN') {
        return @("$Rcodesign is not an executable inside $Distro, and it signs the macOS server tarball. Pass -Rcodesign.")
    }
    return @()
}

# The key file's path inside the distro, for the shapes built there.
function Get-ProviderKeysLinuxPath {
    $linux = "$(& wsl.exe -d $Distro -e wslpath -a "$(Get-ProviderKeysFile)")".Trim()
    if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($linux)) {
        throw "Could not translate the provider key file into a path inside $Distro."
    }
    return $linux
}

# How a shape built in the distro gets the key file, or is told to build without the keys.
function Get-ProviderKeysLinuxArguments {
    if ($WithoutProviderKeys) { return [pscustomobject]@{ Export = ''; Option = ' --without-provider-keys' } }
    return [pscustomobject]@{ Export = "export TABULARR_PROVIDER_KEYS='$(Get-ProviderKeysLinuxPath)' && "; Option = '' }
}

# What is wrong with the key file, or an empty string. deploy/stamp-provider-keys.php holds the
# same rule and is what every shape runs. This asks first, because a Linux shape builds its
# runtime before its stager could. Neither a key nor the JSON reader's own message is shown,
# because that message quotes the file.
function Get-ProviderKeysProblem {
    $path = Get-ProviderKeysFile
    if ($path -eq '') { return 'TABULARR_PROVIDER_KEYS names no provider key file.' }
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
        return "There is no provider key file at $path, which TABULARR_PROVIDER_KEYS names."
    }
    try { $keys = Get-Content -LiteralPath $path -Raw | ConvertFrom-Json } catch { $keys = $null }
    foreach ($field in @('themoviedb', 'thetvdb')) {
        if ($null -eq $keys -or $keys -is [array] -or $keys.$field -isnot [string] -or $keys.$field.Trim() -notmatch '^[A-Za-z0-9._-]{16,4096}$') {
            return "$path holds no well formed ""$field"" key."
        }
    }
    return ''
}

# Prerequisites, all checked before anything is built.
function Test-ProviderKeysPrerequisites {
    if ($WithoutProviderKeys) {
        if ($Target -eq 'release') {
            return @('-Target release builds the files of a release, which carry the TMDB and TheTVDB project keys. Name another target with -WithoutProviderKeys.')
        }
        return @()
    }
    $problem = Get-ProviderKeysProblem
    if ($problem -eq '') { return @() }
    $keyFile = "$problem A package with the project's keys reads them from a JSON file that holds a ""themoviedb"" and a ""thetvdb"" key: setx TABULARR_PROVIDER_KEYS <its path>."
    if ($Target -eq 'release') { return @("$keyFile Everything a release needs carries the keys, so it cannot be built without that file.") }
    return @("$keyFile To build a test package without the keys, pass -WithoutProviderKeys, or answer yes when the menu asks whether to build a test package. Its TMDB and TheTVDB connections need the user's own keys, and it cannot be published as a release.")
}

# The release's own checks: a clean checkout, because tools/prepare-release.php refuses a file built
# from uncommitted changes, and no option that swaps in another runtime or reuses an earlier stage,
# because the release publishes the pinned runtimes and their sources beside the packages.
function Test-ReleasePrerequisites {
    $problems = @()
    $swapped = @('Arch', 'FrankenPhpDir', 'LinuxFrankenPhp', 'MacFrankenPhp', 'SkipComposer') | Where-Object { $script:boundParameters.ContainsKey($_) }
    if (@($swapped).Count -gt 0) {
        $problems += '-Target release builds every file from the pinned runtimes and a fresh vendor folder, and chooses the image architectures itself, so it takes none of -Arch, -FrankenPhpDir, -LinuxFrankenPhp, -MacFrankenPhp, and -SkipComposer.'
    }
    if (-not $script:buildFacts.Clean) {
        $problems += 'The checkout has uncommitted changes, and tools/prepare-release.php takes no file built from them. Commit the changes or set them aside, and build again.'
    }
    $problems += @(Test-MacSigningPrerequisites)
    return $problems
}

# The sources archive of the Windows and macOS runtimes is written by a Python script, which needs
# str.removesuffix from Python 3.9. A bare `python` on Windows can be the Store's stand-in, which
# starts nothing, so the check runs it rather than only finding it.
function Test-SourcesPrerequisites {
    $works = $false
    if (Get-Command python -ErrorAction SilentlyContinue) {
        $previous = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            & python -c 'import sys; sys.exit(0 if sys.version_info >= (3, 9) else 1)' 2>$null | Out-Null
            $works = ($LASTEXITCODE -eq 0)
        } finally {
            $ErrorActionPreference = $previous
        }
    }
    if ($works) { return @() }
    return @('Python 3.9 or later does not run as python. deploy/notices/runtime-sources.py builds the sources archive of the Windows and macOS runtimes with it. Install it: winget install Python.Python.3.12')
}

# Both signing keys of the update feed. Every shape checks them again on the runtime it bundles.
function Test-UpdateKeysPrerequisites {
    $path = Join-Path $repoRoot 'src\Updates\release-signing-keys.txt'
    $keys = @()
    if (Test-Path -LiteralPath $path) { $keys = @(Get-Content -LiteralPath $path | Where-Object { $_ -match '^ssh-ed25519 ' }) }
    if ($keys.Count -ne 2) {
        return @("$path holds $($keys.Count) keys, and a package carries two, the active one and the spare. docs/PACKAGING.md ""The release signing key"" says how they are made.")
    }
    return @()
}

function Test-WindowsPrerequisites {
    $problems = @()

    # The checkout comes first, so a machine can build with nothing outside the project.
    # build-cache\ is gitignored and the stage prunes the installer directory to two files,
    # so a 640 KB third-party binary sits there without shipping inside setup.exe. The two
    # machine-wide paths stay for a rig that already keeps its tools in one place, and a
    # worktree needs its own copy or -WinSw.
    if ([string]::IsNullOrWhiteSpace($script:WinSw)) {
        $candidates = @(
            (Join-Path $repoRoot 'deploy\windows\installer\build-cache\winsw.exe'),
            'C:\tools\winsw.exe',
            (Join-Path $env:USERPROFILE 'tools\winsw.exe')
        )
        $found = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
        if ($found) { $script:WinSw = $found } else { $script:WinSw = $candidates[0] }
    }

    $ownBundle = -not [string]::IsNullOrWhiteSpace($script:FrankenPhpDir)
    if ($ownBundle -and -not (Test-Path (Join-Path $script:FrankenPhpDir 'frankenphp.exe'))) {
        $problems += "frankenphp.exe not found under $($script:FrankenPhpDir). Leave -FrankenPhpDir out to download the pinned bundle, or extract that bundle there."
    }
    # Checked here as well as in build-installer.ps1, because the DLL is a load-time import
    # of frankenphp.exe. An installer built without it produces a service that never starts,
    # with 0xC0000135 and no message naming the file. Some official zips omitted it.
    if ($ownBundle -and -not (Test-Path (Join-Path $script:FrankenPhpDir 'libwatcher-c.dll'))) {
        $problems += "libwatcher-c.dll is missing from $($script:FrankenPhpDir). frankenphp.exe imports it at load time, so the installed app would never start. Extract the FrankenPHP Windows zip that deploy\frankenphp.json pins there again, or restore the file if antivirus quarantined it."
    }
    if (-not (Test-Path $script:WinSw)) {
        $problems += ("winsw.exe not found at $($script:WinSw). Download WinSW.NET461.exe from " +
            "https://github.com/winsw/winsw/releases, save it there as winsw.exe, or pass -WinSw. " +
            "See deploy\windows\README.md.")
    }

    $iscc = @(
        "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe",
        "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
        "$env:ProgramFiles\Inno Setup 6\ISCC.exe"
    ) | Where-Object { Test-Path $_ } | Select-Object -First 1
    if (-not $iscc) {
        $problems += 'Inno Setup 6 (ISCC.exe) not found. Install it: winget install JRSoftware.InnoSetup'
    }

    # The app's window is a Tauri app, so the Windows installer needs the Rust toolchain as
    # much as it needs Inno Setup. It is checked here rather than left to build-shell.ps1,
    # which has its own message, because by the time that script runs composer has staged a
    # --no-dev vendor/ and the runtimes have been copied. A missing tool costs a sentence up
    # front rather than several minutes and a wall of output.
    if (-not (Get-Command cargo -ErrorAction SilentlyContinue)) {
        $problems += ('cargo not found. The app''s window is a Tauri app and cannot be built without Rust. ' +
            'Install it: winget install Rustlang.Rustup, then ' +
            'rustup toolchain install stable-x86_64-pc-windows-msvc. ' +
            'The MSVC linker comes from Visual Studio Build Tools (Desktop development with C++).')
    }

    if (-not (Get-Command composer -ErrorAction SilentlyContinue)) {
        $problems += 'composer not found. The installer build installs the shipped vendor\ with it. Install Composer, with the PHP it needs, from https://getcomposer.org/Composer-Setup.exe.'
    }

    # The installer compiles libsqlite3.dll with the Visual Studio C++ tools. build-sqlite.ps1
    # owns the vswhere lookup, so this asks it rather than repeating the query.
    $problems += @(& (Join-Path $PSScriptRoot 'windows\sqlite\build-sqlite.ps1') -CheckOnly)

    # The installer ships the newest C++ runtime under Program Files\Microsoft Visual Studio, and
    # refuses one older than the toolset that linked the pinned bundle, which the pin names. The
    # runtime is judged here as the build finds it, through the file the build reads, so a check
    # that passes is a build that takes it. A bundle of the builder's own is judged by the build.
    if (-not $ownBundle) {
        . (Join-Path $PSScriptRoot 'windows\installer\vc-runtime.ps1')
        $toolset = [version] (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'windows\frankenphp-files.json') -Raw | ConvertFrom-Json).vc_toolset
        $problems += @(Get-VcRuntimeProblem (Find-VcRedistDir (Get-VcRedistRoots)) $toolset)
    }

    return $problems
}

function Test-WslPrerequisites {
    $problems = @()

    if (-not (Get-Command wsl.exe -ErrorAction SilentlyContinue)) {
        return @('wsl.exe not found. The Linux artifacts are built inside a WSL distribution.')
    }

    # -l -q output is UTF-16LE with stray nulls when captured, so the comparison runs on a
    # cleaned string rather than on the raw encoding.
    $installed = (& wsl.exe -l -q) -join "`n"
    $cleaned = $installed -replace "`0", ''
    if ($cleaned -notmatch [regex]::Escape($Distro)) {
        return @("WSL distribution '$Distro' is not installed. Pass -Distro, or: wsl --install $Distro")
    }

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $frankenTest = 'true'
        if (-not [string]::IsNullOrWhiteSpace($LinuxFrankenPhp)) { $frankenTest = "test -x '$LinuxFrankenPhp' || echo NOFRANKEN" }
        $missing = (& wsl.exe -d $Distro -e sh -c "$frankenTest; test -f '$ComposerPhar' || echo NOCOMPOSER") -join ' '
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($missing -match 'NOFRANKEN') {
        $problems += "$LinuxFrankenPhp is not an executable inside $Distro. Pass the runtime deploy/linux/build-frankenphp.sh builds, or leave -LinuxFrankenPhp out to build it."
    }
    if ($missing -match 'NOCOMPOSER') {
        $problems += "$ComposerPhar not found inside $Distro. Pass -ComposerPhar. It runs on the bundled FrankenPHP, so the distro needs no PHP."
    }

    return $problems
}

# An arm64 image on this amd64 rig runs every RUN step under QEMU. Without a qemu-aarch64
# binfmt entry the build fails at its first RUN with "exec format error", which reads as a
# broken base image rather than a missing package.
function Test-DockerArchPrerequisites {
    if ($Arch -eq 'amd64') { return @() }

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $missing = (& wsl.exe -d $Distro -e sh -c "test -e /proc/sys/fs/binfmt_misc/qemu-aarch64 || echo NOQEMU") -join ' '
    } finally {
        $ErrorActionPreference = $previous
    }
    $problems = @()
    if ($missing -match 'NOQEMU') {
        $problems += "No qemu-aarch64 binfmt entry inside $Distro, so an arm64 image cannot build here: wsl -d $Distro -u root -e apt-get install -y qemu-user-static binfmt-support"
    }
    # One sentence for both files, because one build makes both.
    $missingFiles = @(@('frankenphp-linux-aarch64', 'frankenphp-linux-aarch64-sources.tar') |
        Where-Object { -not (Test-Path (Join-Path $repoRoot "deploy\linux\dist\$_")) } |
        ForEach-Object { "deploy\linux\dist\$_" })
    if ($missingFiles.Count -gt 0) {
        $problems += "An arm64 image cannot be built on this PC without $($missingFiles -join ' and '), which a Mac with Apple silicon builds in an arm64 Linux virtual machine, so build them, check them as docs/PACKAGING.md ""The macOS and arm64 runtimes"" says, and copy them into deploy\linux\dist."
    }

    return $problems
}

# The .rpm builds on the Debian rig the .deb builds on, from the same staged payload.
# Keeping a Fedora machine alive to run rpmbuild would buy nothing, because what building
# off-distro costs is rpm's automatic dependency generator and the spec answers that with
# a measured library floor.
function Test-RpmPrerequisites {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $missing = (& wsl.exe -d $Distro -e sh -c "command -v rpmbuild >/dev/null || echo NORPMBUILD") -join ' '
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($missing -match 'NORPMBUILD') {
        return @("rpmbuild not found inside $Distro. The RPM builds on the Debian rig: wsl -d $Distro -u root -e apt-get install -y rpm rpmlint")
    }

    return @()
}

# The Linux desktop window compiles in a debian:12 container under Podman, so it links the
# glibc Debian 12 has. See deploy/linux/build-desktop.sh.
function Test-DesktopPrerequisites {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $missing = (& wsl.exe -d $Distro -e sh -c "command -v podman >/dev/null || echo NOPODMAN") -join ' '
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($missing -match 'NOPODMAN') {
        return @("podman not found inside $Distro. The Linux desktop window builds in a debian:12 container: wsl -d $Distro -u root -e apt-get install -y podman")
    }

    return @()
}

# The builds.
#
# These record their result into $script:results rather than returning it. In PowerShell
# everything a callee writes to the pipeline becomes its caller's output, so a function that
# both runs a build and returns an object hands back the build log too.
# `$results += Invoke-DebBuild` captured every line the packaging script printed and
# rendered 31 empty summary blocks at the end, while the log itself was never displayed.
# Piping the build to Out-Host fixes the symptom and makes the output unredirectable, so
# `build.ps1 > log.txt` would lose the part worth keeping. Returning nothing leaves the
# build's own output flowing to the console and to any redirection.
$script:results = @()

function Add-Result([string] $shape, [string] $path, [string] $size, [string] $next) {
    $script:results += [pscustomobject]@{ Shape = $shape; Path = $path; Size = $size; Next = $next }
}

# The record beside each finished file, <file>.build.json, which tools/prepare-release.php checks a
# release against: what it is, the version and commit it was built from, whether that checkout was
# clean, whether the provider keys were stamped in, and the file's SHA-256 and size. $extra adds the
# fields of one kind, such as the lists of scripts Setup holds and signs.
function Write-BuildRecord([string] $kind, [string] $path, [System.Collections.IDictionary] $extra = @{}) {
    $file = Get-Item -LiteralPath $path
    $record = [ordered]@{
        kind    = $kind
        version = $script:buildFacts.Version
        commit  = $script:buildFacts.FullCommit
        clean   = $script:buildFacts.Clean
        provider_keys = -not $WithoutProviderKeys
        sha256  = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
        size    = $file.Length
    }
    foreach ($key in $extra.Keys) { $record[$key] = $extra[$key] }
    # Without a byte order mark, which PHP's JSON reader refuses.
    [IO.File]::WriteAllText("$($file.FullName).build.json", ($record | ConvertTo-Json) + "`n")
}

# The lists of PowerShell scripts that build-installer.ps1 wrote beside Setup, as the fields of
# Setup's build record, which tools/prepare-release.php refuses a release without. A list written
# for another Setup stops the build, because Setup was then built again without them, and a Setup
# with no list gets no fields.
function Read-ScriptRecord([string] $setup) {
    $file = "$setup.scripts.json"
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { return @{} }
    $record = Get-Content -LiteralPath $file -Raw | ConvertFrom-Json
    $sha256 = (Get-FileHash -LiteralPath $setup -Algorithm SHA256).Hash.ToLowerInvariant()
    if ("$($record.setup_sha256)" -ne $sha256) {
        throw "$setup is not the Setup the scripts record $file describes, so which of its scripts are signed is not known."
    }

    return [ordered]@{ scripts = @($record.scripts); signed_scripts = @($record.signed_scripts) }
}

function Invoke-WindowsBuild {
    Write-Step 'building the Windows installer'

    $arguments = @{ WinSw = $WinSw }
    if (-not [string]::IsNullOrWhiteSpace($FrankenPhpDir)) { $arguments['FrankenPhpDir'] = $FrankenPhpDir }
    if ($WithoutProviderKeys) {
        $arguments['WithoutProviderKeys'] = $true
    } else {
        $arguments['ProviderKeys'] = Get-ProviderKeysFile
    }
    if ($SkipComposer) { $arguments['SkipComposer'] = $true }

    & (Join-Path $PSScriptRoot 'windows\installer\build-installer.ps1') @arguments

    $dist = Join-Path $PSScriptRoot 'windows\installer\dist'
    $exe = Get-ChildItem -Path $dist -Filter '*.exe' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $exe) { throw "The build reported success but no .exe is in $dist." }
    Write-BuildRecord 'windows' $exe.FullName (Read-ScriptRecord $exe.FullName)

    Add-Result 'Windows installer' $exe.FullName ('{0:N1} MB' -f ($exe.Length / 1MB)) `
        'Test it on a clean VM, never on a development host: a machine that already has PHP and FrankenPHP lets a payload missing one pass by borrowing.'
}

# The desktop window both Linux packages carry. It runs once per invocation, before the first
# package, and as root because the container runs under rootful Podman.
$script:desktopBinaryLinux = $null

function Invoke-DesktopBuild {
    if ($script:desktopBinaryLinux) { return }

    Write-Step "building the Linux desktop window in a debian:12 container inside $Distro"

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $repoLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$repoRoot")".Trim()
        if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($repoLinux)) {
            throw "Could not translate $repoRoot into a path inside $Distro."
        }

        & wsl.exe -d $Distro -u root -e bash -lc "cd '$repoLinux' && deploy/linux/build-desktop.sh"
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0) { throw "build-desktop.sh failed (exit $exit)." }

    $script:desktopBinaryLinux = "$repoLinux/deploy/linux/dist/tabularr-desktop"
}

# The FrankenPHP every Linux package bundles, built with only the extensions composer.json
# declares. It builds in static-php-cli's pinned builder image under rootful Podman, once per
# invocation and once per recipe, as the desktop window does. See
# deploy/linux/build-frankenphp.sh.
function Invoke-RuntimeBuild {
    if (-not [string]::IsNullOrWhiteSpace($script:LinuxFrankenPhp)) { return }

    Write-Step "building the Linux FrankenPHP runtime in the static-php-cli builder image inside $Distro"

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $repoLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$repoRoot")".Trim()
        if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($repoLinux)) {
            throw "Could not translate $repoRoot into a path inside $Distro."
        }

        & wsl.exe -d $Distro -u root -e bash -lc "cd '$repoLinux' && deploy/linux/build-frankenphp.sh"
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0) { throw "build-frankenphp.sh failed (exit $exit)." }

    $script:LinuxFrankenPhp = "$repoLinux/deploy/linux/dist/frankenphp-linux-x86_64"
    # The runtime links LGPL libraries statically, so a release publishes its sources beside
    # the packages. docs/PACKAGING.md "The sources a release publishes" says what the tar holds.
    Write-Good "the runtime's sources, which a release publishes beside the Linux packages: $repoRoot\deploy\linux\dist\frankenphp-linux-x86_64-sources.tar"
}

# The Linux packages take the same route into the distro, differing only in which script
# they run, what they say afterwards, and whether they run as root. The Arch build runs as
# root because its container runs under rootful Podman, as the desktop build's does.
function Invoke-LinuxBuild([string] $script, [string] $label, [switch] $AsRoot) {
    Invoke-DesktopBuild
    Invoke-RuntimeBuild

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $repoLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$repoRoot")".Trim()
        if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($repoLinux)) {
            throw "Could not translate $repoRoot into a path inside $Distro."
        }

        # --composer is mandatory here. See this file's .DESCRIPTION. So are --build-number
        # and --commit when the source is a git worktree, which git inside WSL cannot read.
        # See Get-BuildFacts.
        $keys = Get-ProviderKeysLinuxArguments
        $command = "$($keys.Export)cd '$repoLinux' && $script --frankenphp '$LinuxFrankenPhp' --composer '$ComposerPhar'$($keys.Option)" `
            + " --build-number '$($script:buildFacts.Build)' --commit '$($script:buildFacts.Commit)'" `
            + " --desktop-binary '$($script:desktopBinaryLinux)'"
        if ($SkipComposer) { $command = "$command --skip-composer" }

        if ($AsRoot) {
            & wsl.exe -d $Distro -u root -e bash -lc $command
        } else {
            & wsl.exe -d $Distro -e bash -lc $command
        }
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0) { throw "$label failed (exit $exit)." }
}

function Invoke-DebBuild {
    Write-Step "building the Debian package inside $Distro"

    Invoke-LinuxBuild 'deploy/debian/build-deb.sh' 'build-deb.sh'

    $dist = Join-Path $PSScriptRoot 'debian\dist'
    $deb = Get-ChildItem -Path $dist -Filter '*.deb' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $deb) { throw "The build reported success but no .deb is in $dist." }
    Write-BuildRecord 'deb' $deb.FullName

    $debLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$($deb.FullName)")".Trim()

    Add-Result 'Debian package' $deb.FullName ('{0:N1} MB' -f ($deb.Length / 1MB)) `
        ("Install with apt, not dpkg -i, or the media tools (Recommends:) are skipped:`n           wsl -d $Distro -u root -e apt install -y '$debLinux'`n         Then verify: deploy/linux/verify-install.sh --shape deb --artifact <the .deb>`n         An EMPTY library on a fresh install is the pass condition, not a fault.")
}

function Invoke-RpmBuild {
    Write-Step "building the RPM package inside $Distro"

    Invoke-LinuxBuild 'deploy/rpm/build-rpm.sh' 'build-rpm.sh'

    $dist = Join-Path $PSScriptRoot 'rpm\dist'
    $rpm = Get-ChildItem -Path $dist -Filter '*.rpm' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $rpm) { throw "The build reported success but no .rpm is in $dist." }
    Write-BuildRecord 'rpm' $rpm.FullName

    Add-Result 'RPM package' $rpm.FullName ('{0:N1} MB' -f ($rpm.Length / 1MB)) `
        ("Copy it to a Fedora / AlmaLinux / Rocky VM and install with dnf, which honors the`n         weak dependencies:  sudo dnf install ./$($rpm.Name)`n         Then verify: deploy/linux/verify-install.sh --shape rpm --artifact <the .rpm>`n         NOTE ffmpeg is NOT a dependency on this family - it lives in RPM Fusion, and the`n         install report says so.")
}

function Invoke-ArchBuild {
    Write-Step "building the Arch package inside $Distro"

    Invoke-LinuxBuild 'deploy/arch/build-arch.sh' 'build-arch.sh' -AsRoot

    $dist = Join-Path $PSScriptRoot 'arch\dist'
    $pkg = Get-ChildItem -Path $dist -Filter '*.pkg.tar.zst' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $pkg) { throw "The build reported success but no .pkg.tar.zst is in $dist." }
    Write-BuildRecord 'arch' $pkg.FullName

    Add-Result 'Arch package' $pkg.FullName ('{0:N1} MB' -f ($pkg.Length / 1MB)) `
        ("Copy it to an Arch machine and install it with pacman:  sudo pacman -U ./$($pkg.Name)`n         It does not start the service, as no Arch package does:  sudo systemctl enable --now tabularr`n         Then verify: deploy/linux/verify-install.sh --shape arch --artifact <the package>`n         NOTE pacman installs no optional dependency, so the media tools are missing until`n         the command in the install report adds them.")
}

function Invoke-MacosBuild {
    Invoke-RuntimeBuild
    Write-Step "building the macOS server tarball inside $Distro"

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $repoLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$repoRoot")".Trim()
        if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($repoLinux)) {
            throw "Could not translate $repoRoot into a path inside $Distro."
        }
        $keys = Get-ProviderKeysLinuxArguments
        $command = "$($keys.Export)cd '$repoLinux' && deploy/macos/stage-payload.sh --frankenphp '$LinuxFrankenPhp'$($keys.Option)" `
            + " --composer '$ComposerPhar'" `
            + " --build-number '$($script:buildFacts.Build)' --commit '$($script:buildFacts.Commit)'"
        if (-not [string]::IsNullOrWhiteSpace($MacFrankenPhp)) { $command = "$command --macos-frankenphp '$MacFrankenPhp'" }
        if ($SkipComposer) { $command = "$command --skip-composer" }
        & wsl.exe -d $Distro -e bash -lc $command
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0) { throw "deploy/macos/stage-payload.sh failed (exit $exit)." }

    $dist = Join-Path $PSScriptRoot 'macos\dist'
    $tarball = Get-ChildItem -Path $dist -Filter '*-macos-arm64.tar.gz' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $tarball) { throw "The build reported success but no tarball is in $dist." }

    # The Mac window opens only a Server signed with Tabularr's Developer ID, so the tarball's
    # frankenphp and its server bundle are signed here, on the rig that holds the key, before the
    # build record describes the tarball. Without a signing file the tarball stays unsigned, and a
    # release refuses it.
    $signing = @(Test-MacSigningPrerequisites)
    if ($signing.Count -eq 0) {
        Write-Step "signing the macOS server tarball inside $Distro"
        $previous = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            $identity = "$(& wsl.exe -d $Distro -e wslpath -a "$(Get-SigningIdentityFile)")".Trim()
            $tarballLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$($tarball.FullName)")".Trim()
            & wsl.exe -d $Distro -e bash -lc "cd '$repoLinux' && TABULARR_SIGNING_IDENTITY='$identity' RCODESIGN='$Rcodesign' deploy/macos/sign-app.sh --server '$tarballLinux'"
            $exit = $LASTEXITCODE
        } finally {
            $ErrorActionPreference = $previous
        }
        if ($exit -ne 0) { throw "deploy/macos/sign-app.sh --server failed (exit $exit)." }
        $tarball = Get-Item -LiteralPath $tarball.FullName
    } else {
        foreach ($line in $signing) { Write-Bad $line }
        Write-Bad 'The macOS server tarball is not signed, so the Mac window opens no Server installed from it.'
    }
    Write-BuildRecord 'macos-server' $tarball.FullName

    Add-Result 'macOS server tarball' $tarball.FullName ('{0:N1} MB' -f ($tarball.Length / 1MB)) `
        ("Copy it to the Mac and install it with the formula in deploy/homebrew, or unpack it and run`n         tabularr/deploy/macos/tabularr-agent.sh install`n         Then verify: deploy/linux/verify-install.sh --shape macos")
}

# The sources archive of the Windows and macOS runtimes, which a release publishes beside them because
# they link LGPL libraries. The script downloads each pinned source once into deploy/notices/dist/cache
# and refuses a file other than the pinned one. See docs/PACKAGING.md "The Windows and macOS runtime
# files".
function Invoke-RuntimeSourcesBuild {
    Write-Step 'building the sources archive of the Windows and macOS runtimes'

    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & python (Join-Path $PSScriptRoot 'notices\runtime-sources.py')
        $exit = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($exit -ne 0) { throw "deploy/notices/runtime-sources.py failed (exit $exit)." }

    $dist = Join-Path $PSScriptRoot 'notices\dist'
    $archive = Get-ChildItem -Path $dist -Filter '*.tar' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime | Select-Object -Last 1
    if (-not $archive) { throw "The build reported success but no .tar is in $dist." }

    Add-Result 'Sources of the Windows and macOS runtimes' $archive.FullName ('{0:N1} MB' -f ($archive.Length / 1MB)) `
        'tools/prepare-release.php finds it under --from=deploy. It stays the same until a pin in deploy/frankenphp.json moves.'
}

function Invoke-DockerBuild {
    $architectures = @($Arch)
    if ($Arch -eq 'both') { $architectures = @('amd64', 'arm64') }
    foreach ($architecture in $architectures) { Invoke-DockerBuildFor -Architecture $architecture }
}

# Builds, reads and exports the image for one architecture.
#
# Each architecture is a single-platform build through the daemon's own BuildKit, which builds
# any platform its binfmt entries can run. Every pinned digest in the Dockerfile is an index
# that carries arm64, so the Dockerfile names no architecture beyond its runtime file. A
# multi-arch index needs a registry, which this repository does not publish to yet.
function Invoke-DockerBuildFor {
    param([Parameter(Mandatory = $true)][ValidateSet('amd64', 'arm64')][string] $Architecture)

    Write-Step "building the $Architecture container image inside $Distro"

    # The image is exported as well as built, which is what makes it testable. The VMs have
    # no registry to pull from and this repository has no remote, so an image that exists
    # only in the build rig's daemon cannot be installed anywhere else. `docker save`
    # produces a docker-archive that `podman load` reads natively, so one artifact feeds both
    # the Docker VM and the rootless Podman VM, and what is tested is byte-identical to what
    # was built.
    $archiveName = "tabularr-$($script:buildFacts.Version)-$Architecture-image.tar"
    $platform = "linux/$Architecture"

    # The rig's own tabularr:dev stays the amd64 image, which the local `docker run` hint below
    # starts. An arm64 build takes a tag of its own, and is named tabularr:dev only for the
    # moment `docker save` writes the archive.
    $tag = 'tabularr:dev'
    if ($Architecture -ne 'amd64') { $tag = "tabularr:dev-$Architecture" }

    # `docker build` rather than `docker compose build`. Debian's docker.io ships buildx and
    # no compose plugin, so `docker compose` exits 125 with the CLI's usage text, which reads
    # as a broken build script. The obvious diagnosis is wrong too, because
    # `command -v docker-compose` inside the distro succeeds: WSL inherits the Windows PATH
    # and finds Docker Desktop's Windows binary on /mnt/c, which is the trap this file
    # documents for composer.
    #
    # Nothing here needs compose, because it builds one image from one Dockerfile.
    # deploy/docker/compose.yaml is the reference deployment for someone running the image
    # and is not on the build path.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $repoLinux = "$(& wsl.exe -d $Distro -e wslpath -a "$repoRoot")".Trim()

        # The build number reaches the image the way it reaches the .deb and the .rpm,
        # computed here and handed down. The Dockerfile cannot work it out for itself,
        # because .git/ is excluded from the build context, and it refuses to build without
        # it, because an image that cannot name its commit is the untraceable artifact the
        # other two shapes treat as a fatal error.
        #
        # DEBIAN_IMAGE is never passed. The Dockerfile's default names the base by digest, so
        # the daemon's cache can supply that image and no other, and `--pull` would change
        # nothing.
        $buildArgs = "--build-arg BUILD_NUMBER='$($script:buildFacts.Build)' --build-arg COMMIT_HASH='$($script:buildFacts.Commit)' --build-arg APP_VERSION='$($script:buildFacts.Version)'"

        # The provider keys reach the image as a build secret, which the image's history does
        # not keep, unlike a build arg.
        if ($WithoutProviderKeys) {
            $buildArgs += ' --build-arg WITHOUT_PROVIDER_KEYS=1'
        } else {
            $buildArgs += " --secret id=provider_keys,src='$(Get-ProviderKeysLinuxPath)' --build-arg SECRET_READ='$([guid]::NewGuid())'"
        }

        # Each image runs the trimmed runtime for its architecture, read from deploy/linux/dist
        # through a named build context. The amd64 one is the runtime the Linux packages bundle
        # and builds here. The arm64 one is built on a Mac with Apple silicon and copied in. The check
        # runs here, because the image ships neither the pin nor its checker, and it runs on the
        # x86_64 runtime, because QEMU has no aarch64 glibc to start the aarch64 one.
        $ErrorActionPreference = $previous
        Invoke-RuntimeBuild
        $ErrorActionPreference = 'Continue'
        $checker = $script:LinuxFrankenPhp
        $platformKey = 'linux-x86_64'
        if ($Architecture -eq 'arm64') { $platformKey = 'linux-aarch64' }
        $runtime = "$repoLinux/deploy/linux/dist/frankenphp-$platformKey"
        & wsl.exe -d $Distro -u root -e bash -lc "cd '$repoLinux' && '$checker' php-cli deploy/check-frankenphp-pin.php --platform=$platformKey '--binary=$runtime'"
        if ($LASTEXITCODE -ne 0) { throw "The image's runtime is not the one deploy/frankenphp.json pins (see above)." }
        $buildArgs += " --build-context runtime=deploy/linux/dist"
        $started = Get-Date
        & wsl.exe -d $Distro -u root -e bash -lc "cd '$repoLinux' && mkdir -p deploy/linux/dist && docker build --platform $platform -f deploy/docker/Dockerfile -t $tag $buildArgs ."
        $exit = $LASTEXITCODE
        if ($exit -ne 0) { throw "docker build failed (exit $exit). Is the daemon running in $Distro (systemctl start docker)?" }
        Write-Step ('the {0} build took {1:N0} minutes' -f $Architecture, ((Get-Date) - $started).TotalMinutes)

        # The base, FrankenPHP, PHP and Mercure the image carries, for the record each build
        # keeps of its runtime, and the architecture the image declares. The command holds no
        # double quote, which Windows PowerShell 5.1 would not pass through to wsl.exe intact.
        Write-Step 'the image carries:'
        & wsl.exe -d $Distro -u root -e bash -lc ("docker image inspect $tag --format 'architecture {{.Architecture}}'" `
            + " && docker image inspect $tag --format '{{json .Config.Labels}}' | tr ',{}' '\n\n\n' | grep image.base.name" `
            + " && docker run --rm --platform $platform --entrypoint frankenphp $tag version" `
            + " && docker run --rm --platform $platform --entrypoint frankenphp $tag build-info | grep -E '^dep\s+github.com/dunglas/mercure/caddy\s|^build\s+-tags='")
        if ($LASTEXITCODE -ne 0) { throw "Reading the image's base and build-info failed (exit $LASTEXITCODE)." }

        $declared = "$(& wsl.exe -d $Distro -u root -e docker image inspect $tag --format '{{.Architecture}}')".Trim()
        if ($declared -ne $Architecture) {
            throw "The image built for $platform declares architecture '$declared'. The daemon built for another platform than the one asked for."
        }

        # The archive names its image tabularr:dev whatever the architecture. For a tag other
        # than tabularr:dev, the rig's tabularr:dev is pointed at this image for the save and
        # put back afterwards, or removed when there was none, so the save leaves the rig's
        # images as it found them. An image id holds no space, so the test needs no double quote.
        $save = "docker save tabularr:dev -o 'deploy/docker/dist/$archiveName'"
        if ($tag -ne 'tabularr:dev') {
            $save = "previous=`$(docker image inspect tabularr:dev --format '{{.Id}}' 2>/dev/null); " `
                + "docker tag $tag tabularr:dev && $save; status=`$?; " `
                + "if [ x`$previous != x ]; then docker tag `$previous tabularr:dev; else docker rmi tabularr:dev > /dev/null; fi; " `
                + 'test $status -eq 0'
        }
        & wsl.exe -d $Distro -u root -e bash -lc "cd '$repoLinux' && mkdir -p deploy/docker/dist && { $save; } && chmod 0644 'deploy/docker/dist/$archiveName'"
        $exit = $LASTEXITCODE
        if ($exit -ne 0) { throw "docker save failed (exit $exit)." }
    } finally {
        $ErrorActionPreference = $previous
    }

    $archive = Join-Path $PSScriptRoot "docker\dist\$archiveName"
    $size = ''
    if (Test-Path $archive) { Write-BuildRecord "docker-$Architecture" $archive }
    if (Test-Path $archive) { $size = '{0:N1} MB' -f ((Get-Item $archive).Length / 1MB) }

    # The local hint is `docker run` rather than `docker compose up`, because the build rig
    # has no compose plugin, as the build step above says. compose.yaml is the reference
    # deployment for someone who has compose, which is a different audience from this line.
    #
    # --restart and -e are part of the invocation and are one decision. The supervisor exits
    # with the server's status, so a crashed server ends the container and only a restart
    # policy brings the app back. `unless-stopped` rather than `on-failure`, because
    # on-failure never starts a container when the daemon starts, so a host reboot leaves the
    # app down for good. Measured on OpenMediaVault and TrueNAS SCALE, where StartedAt
    # predated `uptime -s` and 450 s of polling never brought it up.
    #
    # TABULARR_STAY_DOWN is the other half. A policy that resurrects an exited container
    # would otherwise undo the in-app Shut down button, and the flag tells the entrypoint to
    # consume the supervisor's shutdown record once and park rather than serve. One without
    # the other loses one of the two behaviors, which is why this hint carries both, as
    # compose.yaml and ContainerShapeConsistencyTest do. `always` is not used, because it
    # overrules an explicit `docker stop` too.
    # The rig runs only its own architecture at full speed, so an arm64 archive's hint starts
    # on an arm64 machine instead.
    $local = "Locally:  wsl -d $Distro -u root -e docker run -d --name tabularr -p 0.0.0.0:7676:7676 -v tabularr-data:/data --restart unless-stopped -e TABULARR_STAY_DOWN=1 --stop-timeout 45 tabularr:dev"
    if ($Architecture -ne 'amd64') {
        $local = "On an $Architecture machine:  docker load -i $archiveName, then docker run -d --name tabularr -p 0.0.0.0:7676:7676 -v tabularr-data:/data --restart unless-stopped -e TABULARR_STAY_DOWN=1 --stop-timeout 45 tabularr:dev"
    }
    Add-Result "Container image ($Architecture)" $archive $size `
        ("$local`n         On a VM:  docker load -i $archiveName   (or: podman load -i $archiveName)`n         Both flags or neither: unless-stopped is what starts the app after a reboot, and`n                           TABULARR_STAY_DOWN is what stops it undoing the in-app Shut down.`n         Then verify: deploy/linux/verify-install.sh --shape docker   (or --shape podman)")
}

# The parameters given on the command line, which -Target release checks, because the release
# picks its own image architectures and runtimes. Read here, because a function sees only its own.
$script:boundParameters = $PSBoundParameters

# The menu, one choice for each target and image architecture. tests/Unit/Deployment/BuildScriptTest
# reads these lines and holds docs/PACKAGING.md's table of the menu to them, so each stays on one line.
$menu = @(
    @{ Choice = '1'; Target = 'windows'; Arch = ''; Label = 'Windows installer (setup.exe)' }
    @{ Choice = '2'; Target = 'deb'; Arch = ''; Label = 'Debian package (.deb)' }
    @{ Choice = '3'; Target = 'rpm'; Arch = ''; Label = 'RPM package (.rpm) for Fedora, AlmaLinux, and Rocky Linux' }
    @{ Choice = '4'; Target = 'arch'; Arch = ''; Label = 'Arch package (.pkg.tar.zst)' }
    @{ Choice = '5'; Target = 'all'; Arch = ''; Label = 'All four of the above' }
    @{ Choice = '6'; Target = 'docker'; Arch = 'amd64'; Label = 'Container image for amd64' }
    @{ Choice = '7'; Target = 'docker'; Arch = 'arm64'; Label = 'Container image for arm64' }
    @{ Choice = '8'; Target = 'docker'; Arch = 'both'; Label = 'Both container images, for amd64 and arm64' }
    @{ Choice = '9'; Target = 'macos'; Arch = ''; Label = 'macOS server tarball (.tar.gz) for Macs with Apple silicon' }
    @{ Choice = '10'; Target = 'release'; Arch = ''; Label = 'Everything a release needs' }
)

# Whether to build a test package, which the menu asks after every choice but the release. Enter,
# and the end of the input, answer no, because a package with the keys is the one people install.
function Read-TestPackageAnswer {
    Write-Host '  A test package carries neither the TMDB nor the TheTVDB project key, so its TMDB and TheTVDB'
    Write-Host '  connections work only with a key the person enters in Tabularr, and no release can include it.'
    Write-Host ''
    while ($true) {
        Write-Host '  Build a test package without the TMDB and TheTVDB project keys? (yes or no) [no]: ' -NoNewline
        $answer = Read-Host
        if ($null -eq $answer) { return $false }
        $answer = $answer.Trim()
        if (@('', 'n', 'no') -contains $answer) { return $false }
        if (@('y', 'yes') -contains $answer) { return $true }
        Write-Bad "  '$answer' is not yes or no."
    }
}

# Pick a target.
if ([string]::IsNullOrWhiteSpace($Target)) {
    Write-Host ''
    Write-Host '  Tabularr - what would you like to build?'
    Write-Host ''
    foreach ($entry in $menu) { Write-Host ('  {0,3}  {1}' -f $entry.Choice, $entry.Label) }
    Write-Host ''
    Write-Host '  A container image takes longer to build than a package, and an arm64 image needs the arm64'
    Write-Host '  runtime, which a Mac with Apple silicon builds in an arm64 Linux virtual machine. Everything a'
    Write-Host '  release needs builds every package, the container images, the macOS server tarball, and the'
    Write-Host '  sources of the Windows and macOS runtimes, as far as this PC can build them, and then names'
    Write-Host '  what the release still needs and where it is made.'
    Write-Host ''
    $choice = Read-Host '  Choice [1]'
    if ([string]::IsNullOrWhiteSpace($choice)) { $choice = '1' }

    $chosen = $menu | Where-Object { $_.Choice -eq $choice.Trim() } | Select-Object -First 1
    if (-not $chosen) { Write-Bad "  '$($choice.Trim())' is not one of the choices."; exit 2 }
    $Target = $chosen.Target
    if ($chosen.Arch -ne '') { $Arch = $chosen.Arch }
    Write-Host ''
    if (($Target -ne 'release') -and -not $WithoutProviderKeys) {
        $WithoutProviderKeys = [switch](Read-TestPackageAnswer)
        Write-Host ''
    }
}

$targets = @()
switch ($Target) {
    'windows' { $targets = @('windows') }
    'deb' { $targets = @('deb') }
    'rpm' { $targets = @('rpm') }
    'arch' { $targets = @('arch') }
    'docker' { $targets = @('docker') }
    'macos' { $targets = @('macos') }
    'all' { $targets = @('windows', 'deb', 'rpm', 'arch') }
    # The sources archive first, because it downloads and fails quickly when a source moved, and
    # the image last, because it takes longest.
    'release' { $targets = @('sources', 'windows', 'deb', 'rpm', 'arch', 'macos', 'docker') }
}

$script:buildFacts = Get-BuildFacts
$version = $script:buildFacts.Version
Write-Step "version $version (commit $($script:buildFacts.Commit))"

# What a release needs and this PC cannot build, each said in one sentence before anything is built.
# The arm64 image runs the arm64 runtime, which a Mac with Apple silicon builds, so without it the
# release builds the amd64 image alone rather than nothing.
$script:arm64Skipped = $false
$notHere = @()
if ($Target -eq 'release') {
    $arm64Files = @('frankenphp-linux-aarch64', 'frankenphp-linux-aarch64-sources.tar')
    $arm64Missing = @($arm64Files | Where-Object { -not (Test-Path (Join-Path $repoRoot "deploy\linux\dist\$_")) })
    if ($arm64Missing.Count -eq 0) {
        $Arch = 'both'
    } else {
        $Arch = 'amd64'
        $script:arm64Skipped = $true
        $notHere += 'The arm64 container image and the sources of its runtime cannot be built on this PC, because they need deploy\linux\dist\frankenphp-linux-aarch64 and its sources tar, which a Mac with Apple silicon builds in an arm64 Linux virtual machine, so this run builds the amd64 image alone.'
    }
    $notHere += 'The Mac app and its disk image are not built by this run, because deploy/macos/assemble-app.sh makes them on the build rig from the macOS server tarball this run builds and the window a Mac with Apple silicon builds.'
}
if ($notHere.Count -gt 0) {
    Write-Host ''
    Write-Step 'Not built on this PC, though a release needs it:'
    foreach ($line in $notHere) { Write-Host "        - $line" -ForegroundColor Yellow }
    Write-Host ''
}

# What this run builds, in the order it builds them.
$names = @()
foreach ($one in $targets) {
    switch ($one) {
        'sources' { $names += 'the sources of the Windows and macOS runtimes' }
        'windows' { $names += 'the Windows installer' }
        'deb' { $names += 'the Debian package' }
        'rpm' { $names += 'the RPM package' }
        'arch' { $names += 'the Arch package' }
        'macos' { $names += 'the macOS server tarball' }
        'docker' {
            if ($Arch -eq 'both') { $names += 'the amd64 and arm64 container images' } else { $names += "the $Arch container image" }
        }
    }
}
$plan = $names[0]
if ($names.Count -eq 2) { $plan = "$($names[0]) and $($names[1])" }
if ($names.Count -gt 2) { $plan = (($names | Select-Object -First ($names.Count - 1)) -join ', ') + ", and $($names[-1])" }
Write-Step "this run builds $plan."
if ($WithoutProviderKeys) { Write-Step 'a test package, without the TMDB and TheTVDB project keys, which no release takes' }

# What a release still needs once this run is done, and where each is made, in the order the
# release takes them.
function Write-ReleaseRemainder {
    $facts = $script:buildFacts
    $items = @()
    $items += "The Mac app's disk image, Tabularr-$($facts.Version).dmg, signed and notarized: deploy/macos/assemble-app.sh makes it on the build rig from the macOS server tarball and the window a Mac with Apple silicon builds, as docs/PACKAGING.md ""The macOS app"" says."
    if ($script:arm64Skipped) {
        $items += 'The arm64 container image and frankenphp-linux-aarch64-sources.tar: build the arm64 runtime on a Mac with Apple silicon in an arm64 Linux virtual machine, check it and pin its SHA-256 in deploy/frankenphp.json as docs/PACKAGING.md "The macOS and arm64 runtimes" says, copy the runtime and its sources tar into deploy\linux\dist, and choose Everything a release needs again.'
    }
    $items += "The signature of the .rpm: deploy\repository\repository.ps1 sign -Version $($facts.Version -replace '-', '~') signs it once, in place."
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $tagged = "$(& git -C $repoRoot rev-parse --verify --quiet "v$($facts.Release)^{commit}" 2>$null)".Trim()
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($tagged -eq '') {
        $items += "The tag v$($facts.Release) on this commit, which tools/prepare-release.php reads the release from, as docs/VERSIONING.md ""Release procedure"" says."
    } elseif ($tagged -ne $facts.FullCommit) {
        $items += "The tag v$($facts.Release) names commit $($tagged.Substring(0, 9)) and not this one, so tools/prepare-release.php passes over the files this run builds."
    }
    Write-Host ''
    Write-Step 'A release still needs:'
    foreach ($item in $items) { Write-Host "        - $item" -ForegroundColor Yellow }
    Write-Host "        Then prepare it: php tools/prepare-release.php --release=$($facts.Release) --from=deploy --from=<the folder of the Mac disk image> --out=<a new, empty folder>"
    Write-Host ''
}

# Check everything first.
$problems = @()
$problems += Test-ProviderKeysPrerequisites
$problems += Test-UpdateKeysPrerequisites
if ($Target -eq 'release') { $problems += Test-ReleasePrerequisites }
if ($targets -contains 'sources') { $problems += Test-SourcesPrerequisites }
if ($targets -contains 'windows') { $problems += Test-WindowsPrerequisites }
$linuxPackages = @($targets | Where-Object { $_ -in @('deb', 'rpm', 'arch') })
if (($linuxPackages.Count -gt 0) -or ($targets -contains 'docker') -or ($targets -contains 'macos')) {
    $problems += Test-WslPrerequisites
}
if ($targets -contains 'rpm') { $problems += Test-RpmPrerequisites }
if ($targets -contains 'docker') { $problems += Test-DockerArchPrerequisites }
if (($Arch -ne 'amd64') -and ($targets -notcontains 'docker')) {
    $problems += "-Arch $Arch applies to the container image only. Pass -Target docker, or leave -Arch out."
}
# The Arch build needs nothing the desktop build does not, because makepkg runs in a container
# under the same Podman.
if ($linuxPackages.Count -gt 0) { $problems += Test-DesktopPrerequisites }

if ($problems.Count -gt 0) {
    Write-Host ''
    Write-Bad 'Cannot build yet:'
    foreach ($problem in $problems) { Write-Host "        - $problem" -ForegroundColor Yellow }
    Write-Host ''
    if ($CheckOnly -and ($Target -eq 'release')) { Write-ReleaseRemainder }
    exit 1
}

if ($CheckOnly) {
    Write-Good 'everything this needs is here. Leave out -CheckOnly to build it.'
    if ($Target -eq 'release') { Write-ReleaseRemainder }
    exit 0
}

# Build.
foreach ($one in $targets) {
    $started = Get-Date
    switch ($one) {
        'sources' { Invoke-RuntimeSourcesBuild }
        'windows' { Invoke-WindowsBuild }
        'deb' { Invoke-DebBuild }
        'rpm' { Invoke-RpmBuild }
        'arch' { Invoke-ArchBuild }
        'docker' { Invoke-DockerBuild }
        'macos' { Invoke-MacosBuild }
    }
    Write-Step ('{0} took {1:N1} minutes' -f $one, ((Get-Date) - $started).TotalMinutes)
}

Write-Host ''
Write-Good "built $version"
if ($WithoutProviderKeys) { Write-Step 'without the TMDB and TheTVDB project keys, so no release takes it' }
foreach ($result in $script:results) {
    Write-Host ''
    Write-Host "  $($result.Shape)"
    if ([string]::IsNullOrWhiteSpace($result.Size)) {
        Write-Host "    $($result.Path)"
    } else {
        Write-Host "    $($result.Path)  ($($result.Size))"
    }
    Write-Host "    next: $($result.Next)" -ForegroundColor DarkGray
}
Write-Host ''
if ($Target -eq 'release') { Write-ReleaseRemainder }
