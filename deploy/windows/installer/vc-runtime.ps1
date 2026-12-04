# The Microsoft C++ runtime the Windows installer ships, found and judged the same way by the build
# and by `deploy\build.ps1 -CheckOnly`, which dot-source this file.
#
# deploy\windows\frankenphp-files.json names `vc_toolset`, the newest Microsoft toolset that linked a
# program or library of the pinned FrankenPHP zip, which pin-frankenphp-files.py reads from the zip.
# Microsoft supports a C++ runtime only at the version of the newest toolset that built a program
# or a later one, so the runtime the build would take must be at least that version. The build
# also reads the staged files themselves, so a pin that names too old a toolset still stops it.

# The version a file's resource names, such as 14.52.37029.0, or 0.0.0.0 for a file that names none.
function Get-FileVersion([string] $path) {
    $info = (Get-Item -LiteralPath $path).VersionInfo
    return [version]::new($info.FileMajorPart, $info.FileMinorPart, $info.FileBuildPart, $info.FilePrivatePart)
}

# The two folders Visual Studio installs into, where the build looks for a redistributable.
function Get-VcRedistRoots {
    return @(
        "$env:ProgramFiles\Microsoft Visual Studio",
        "${env:ProgramFiles(x86)}\Microsoft Visual Studio"
    )
}

# Answers the x64 redistributable folder under $roots whose vcruntime140.dll is the newest, or
# nothing. The version decides rather than the path, because Visual Studio 2026 installs into a
# folder named 18, which sorts before the 2022 folder of the older runtime.
function Find-VcRedistDir([string[]] $roots) {
    return $roots |
        Where-Object { $_ -and (Test-Path -LiteralPath $_) } |
        ForEach-Object { Get-ChildItem -LiteralPath $_ -Recurse -Directory -Filter 'Microsoft.VC*.CRT' -ErrorAction SilentlyContinue } |
        Where-Object { $_.FullName -match '\\x64\\' -and $_.FullName -notmatch '\\onecore\\' -and (Test-Path -LiteralPath (Join-Path $_.FullName 'vcruntime140.dll')) } |
        Sort-Object { Get-FileVersion (Join-Path $_.FullName 'vcruntime140.dll') }, FullName |
        Select-Object -Last 1 -ExpandProperty FullName
}

# What stops the build from shipping the C++ runtime in $redistDir, in one sentence, or nothing
# when that runtime is at least $toolset, the version the pinned bundle needs.
function Get-VcRuntimeProblem([string] $redistDir, [version] $toolset) {
    $install = "Install the Visual Studio Build Tools with the C++ workload of toolset $toolset or a later one."
    if ([string]::IsNullOrWhiteSpace($redistDir) -or -not (Test-Path -LiteralPath (Join-Path $redistDir 'vcruntime140.dll'))) {
        return "No Microsoft C++ redistributable was found under Program Files\Microsoft Visual Studio, and the installer ships one beside FrankenPHP. $install"
    }
    $found = Get-FileVersion (Join-Path $redistDir 'vcruntime140.dll')
    $runtime = [version]::new($found.Major, $found.Minor)
    if ($runtime -lt $toolset) {
        return "The C++ runtime $runtime in $redistDir is older than the toolset $toolset that linked the pinned FrankenPHP bundle, so the installer build would refuse it. $install"
    }
}
