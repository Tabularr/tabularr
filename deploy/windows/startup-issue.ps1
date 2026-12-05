<#
.SYNOPSIS
    Shares a startup failure with the installer and the signed-in user's controls.

.DESCRIPTION
    The data root is private because it contains credentials. The report lives in its own
    folder, runtime\startup, which Setup opens to local users for reading after it closes the
    data root. A report written there inherits that read entry, so no writer changes an entry.
    The data root's OWNER RIGHTS entry refuses that change to the Desktop shape's own account.

    Any local account may hold the report open, and a report held open can be neither replaced
    nor removed. So the supervisor also writes a served marker once its server binds, and every
    reader ignores a report older than that marker.
#>

# The paragraph a report ends with while the supervisor waits for a held port, after an empty line.
# deploy/run-app.sh writes the same words on Linux and macOS.
$StartupIssueWaitingLine = 'Tabularr Server is waiting, and starts by itself once the port is free.'

# Why a runtime whose program ended with -Exit could not run at all, or '' when it could. Windows
# ends a program with 0xC0000135, STATUS_DLL_NOT_FOUND, before it runs a line when a DLL it needs is
# missing, and names no file. PowerShell shows the code as a signed number.
function Get-TabularrRuntimeProblem([int] $Exit, [string] $FrankenPhp, [string] $AppDir) {
    if ($Exit -ne -1073741515) {
        return ''
    }
    return ("Tabularr's server could not start, because a file it needs is missing (0xC0000135). " +
        "There are two usual causes:" + [Environment]::NewLine +
        "  1. Antivirus removed frankenphp.exe or libwatcher-c.dll. Restore the file in your " +
        "antivirus program, and exclude " + $AppDir + "." + [Environment]::NewLine +
        "  2. Microsoft's Visual C++ files are missing from " + (Split-Path -Parent $FrankenPhp) +
        " (vcruntime140.dll, vcruntime140_1.dll, and msvcp140.dll). This installs them: " +
        "winget install Microsoft.VCRedist.2015+.x64")
}

function Get-StartupIssueFolder([string] $DataDir) {
    return (Join-Path $DataDir 'runtime\startup')
}

function Get-StartupIssuePath([string] $DataDir) {
    return (Join-Path (Get-StartupIssueFolder $DataDir) 'startup-issue.txt')
}

# The served marker, whose time says when the server last bound its port alone.
function Get-StartupServedPath([string] $DataDir) {
    return (Join-Path (Get-StartupIssueFolder $DataDir) 'served')
}

# Creates runtime\startup and gives local users read on it and on what it holds. Setup runs it
# after closing the data root, whose reset removes the entry. A link there is left alone,
# because the entry would land on the folder it names. Returns the lines for the install log.
function Initialize-StartupIssueFolder([string] $DataDir) {
    $notes = @()
    $folder = Get-StartupIssueFolder $DataDir
    Remove-Item -LiteralPath (Join-Path $DataDir 'runtime\startup-issue.txt') -Force -ErrorAction SilentlyContinue
    if (-not (Test-Path -LiteralPath $folder)) {
        New-Item -ItemType Directory -Path $folder -Force | Out-Null
    }
    if ((Get-Item -LiteralPath $folder -Force).Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
        return @("warning: left $folder as it is, because it is a link; the tray reads a startup problem only from the account that runs Tabularr")
    }
    & icacls.exe $folder /grant '*S-1-5-32-545:(OI)(R)' /L /C /Q | Out-Null
    if ($LASTEXITCODE -eq 0) {
        $notes += "local users may read the startup problem in $folder"
    } else {
        $notes += "warning: could not let local users read $folder (icacls exit $LASTEXITCODE); the tray reads a startup problem only from the account that runs Tabularr"
    }
    return $notes
}

# Returns whether the report now says $Message. Each step stops on its own error, so a report
# another program holds open answers false under any caller's error preference, and the
# temporary file goes.
function Write-StartupIssue([string] $DataDir, [string] $Message) {
    $path = Get-StartupIssuePath $DataDir
    $temporary = "$path.$PID.tmp"
    try {
        $directory = Split-Path -Parent $path
        if (-not (Test-Path -LiteralPath $directory)) {
            New-Item -ItemType Directory -Path $directory -Force -ErrorAction Stop | Out-Null
        }
        Set-Content -LiteralPath $temporary -Value $Message -Encoding utf8 -ErrorAction Stop
        Move-Item -LiteralPath $temporary -Destination $path -Force -ErrorAction Stop
        return $true
    } catch {
        Remove-Item -LiteralPath $temporary -Force -ErrorAction SilentlyContinue
        return $false
    } finally {
        # A problem now ends the served state, also when a clock set back would date the new
        # report before the marker.
        Remove-Item -LiteralPath (Get-StartupServedPath $DataDir) -Force -ErrorAction SilentlyContinue
    }
}

# Loads TabularrStartupServed, which sets a file's write time through a handle that asks only to
# change its attributes. A holder's sharing mode covers reading, writing and deleting, and never
# that, so the time changes while another account holds the file open.
function Initialize-StartupServedTouch {
    if ('TabularrStartupServed' -as [type]) {
        return
    }
    Add-Type -TypeDefinition @'
    using System;
    using System.Runtime.InteropServices;
    using Microsoft.Win32.SafeHandles;
    public static class TabularrStartupServed {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        static extern SafeFileHandle CreateFileW(string path, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", SetLastError = true)]
        static extern bool SetFileTime(SafeFileHandle file, IntPtr created, IntPtr accessed, ref long written);
        // FILE_WRITE_ATTRIBUTES, every sharing mode, OPEN_EXISTING.
        public static bool Touch(string path) {
            using (SafeFileHandle file = CreateFileW(path, 0x100, 7, IntPtr.Zero, 3, 0, IntPtr.Zero)) {
                if (file.IsInvalid) { return false; }
                long now = DateTime.UtcNow.ToFileTimeUtc();
                return SetFileTime(file, IntPtr.Zero, IntPtr.Zero, ref now);
            }
        }
    }
'@
}

# Marks every report written before now as answered, and returns whether the marker says so. The
# supervisor calls it once its server binds the port alone, and a service stop that could not
# remove the report calls it too. A marker another account holds open cannot be replaced, so its
# time is set instead.
function Write-StartupServed([string] $DataDir) {
    $path = Get-StartupServedPath $DataDir
    $temporary = "$path.$PID.tmp"
    try {
        Set-Content -LiteralPath $temporary -Value ([DateTime]::UtcNow.ToString('o')) -Encoding ascii -ErrorAction Stop
        Move-Item -LiteralPath $temporary -Destination $path -Force -ErrorAction Stop
        return $true
    } catch {
        Remove-Item -LiteralPath $temporary -Force -ErrorAction SilentlyContinue
    }
    try {
        Initialize-StartupServedTouch
        return [TabularrStartupServed]::Touch($path)
    } catch {
        return $false
    }
}

# Whether the served marker is newer than a report written at $Written.
function Test-StartupIssueServed([string] $DataDir, [DateTime] $Written) {
    try {
        $served = Get-Item -LiteralPath (Get-StartupServedPath $DataDir) -ErrorAction Stop
        return $served.LastWriteTimeUtc -gt $Written
    } catch {
        return $false
    }
}

# A file's text, for one that another process replaces by a rename. The rename holds the file open
# with delete access for a moment after the new name is there, and refuses every reader that does
# not share deletion, which Get-Content does not. Sharing it also keeps nobody from replacing or
# removing the file meanwhile.
function Read-SharedText([string] $Path) {
    $stream = [System.IO.File]::Open($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare] 'ReadWrite, Delete')
    try {
        return (New-Object System.IO.StreamReader $stream).ReadToEnd()
    } finally {
        $stream.Dispose()
    }
}

function Read-StartupIssue([string] $DataDir) {
    return Read-StartupIssueAfter $DataDir ([DateTime]::MinValue)
}

# The report, when it was written after $After and after the server last served.
function Read-StartupIssueAfter([string] $DataDir, [DateTime] $After) {
    $path = Get-StartupIssuePath $DataDir
    try {
        $file = Get-Item -LiteralPath $path -ErrorAction Stop
        $written = $file.LastWriteTimeUtc
        if ($written -le $After.ToUniversalTime() -or (Test-StartupIssueServed $DataDir $written)) {
            return ''
        }
        return (Read-SharedText $path).Trim()
    } catch {
        return ''
    }
}

# Waits for what a supervisor started at -After says about a port that was held then: 'served' once
# its server bound the port alone, 'issue' once it wrote a report of its own, and '' when neither came
# within -Seconds. A report from before it is not its answer, and neither is another server on the port.
function Wait-StartupAnswer([string] $DataDir, [DateTime] $After, [int] $Seconds) {
    $waited = [System.Diagnostics.Stopwatch]::StartNew()
    do {
        try {
            $served = Get-Item -LiteralPath (Get-StartupServedPath $DataDir) -ErrorAction Stop
            if ($served.LastWriteTimeUtc -gt $After.ToUniversalTime()) {
                return 'served'
            }
        } catch { }
        if ((Read-StartupIssueAfter $DataDir $After) -ne '') {
            return 'issue'
        }
        Start-Sleep -Milliseconds 500
    } while ($waited.Elapsed.TotalSeconds -lt $Seconds)
    return ''
}

function Clear-StartupIssue([string] $DataDir) {
    Remove-Item -LiteralPath (Get-StartupIssuePath $DataDir) -Force -ErrorAction SilentlyContinue
}

# Removes the report when the service stops. One another account holds open cannot be removed, so
# the marker tells every reader to ignore it.
function Clear-StoppedStartupIssue([string] $DataDir) {
    Clear-StartupIssue $DataDir
    if (Test-Path -LiteralPath (Get-StartupIssuePath $DataDir)) {
        Write-StartupServed $DataDir | Out-Null
    }
}
