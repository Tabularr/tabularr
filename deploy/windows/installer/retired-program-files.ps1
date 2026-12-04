<#
.SYNOPSIS
    Remove the program files an earlier version installed and this one does not ship.

.DESCRIPTION
    Dot-source this file to get Remove-TabularrRetiredFiles, which post-install.ps1 calls on
    every Setup run, before anything of the new version starts.

    Setup writes over the files a newer version ships and leaves the others, so a script or a
    class a version dropped stays beside the new ones. Two lists decide what goes.

    Setup's own uninstall log names every file any Setup installed here, because each run
    appends to it. A file it does not name was put there by somebody else, and stays.
    program-files.txt, which build-installer.ps1 writes into the payload, names every file this
    version ships. A file in the first list and not in the second is removed, and so is a folder
    the removal leaves empty.

    Either list unreadable removes nothing. A file that cannot be removed is reported and left,
    and the install goes on.
#>

# The uninstall log's header, up to its first block, and the offset of the length of the whole log.
$TabularrUninstallLogHeader = 448
$TabularrUninstallLogEnd = 328

# The record that names a file to delete at an uninstall. An entry of [Files] writes one.
$TabularrUninstallLogFile = 0x82

# Every path the uninstall log says Setup installed as a file, or null when the log cannot be read.
#
# The log is a header and blocks of at most 4096 bytes, each after its size, the size inverted, and
# a checksum. The blocks together are the records: a type, a number, a size, and the fields. A
# field is a byte 0xFE, its length, and its text, whose length is negative for UTF-16.
function Get-TabularrLoggedFiles([string] $LogPath) {
    $bytes = $null
    try {
        $stream = [System.IO.File]::Open($LogPath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::ReadWrite)
        try {
            $bytes = New-Object byte[] $stream.Length
            $read = 0
            while ($read -lt $bytes.Length) {
                $count = $stream.Read($bytes, $read, $bytes.Length - $read)
                if ($count -le 0) { return $null }
                $read += $count
            }
        } finally {
            $stream.Dispose()
        }
    } catch {
        return $null
    }
    if ($bytes.Length -lt $TabularrUninstallLogHeader) { return $null }
    if (-not [System.Text.Encoding]::ASCII.GetString($bytes, 0, 64).StartsWith('Inno Setup Uninstall Log (b)')) { return $null }

    $end = [long][System.BitConverter]::ToUInt32($bytes, $TabularrUninstallLogEnd)
    if ($end -gt $bytes.Length) { return $null }
    $records = New-Object System.IO.MemoryStream
    $at = [long]$TabularrUninstallLogHeader
    while ($at -lt $end) {
        if ($at + 12 -gt $end) { return $null }
        $size = [long][System.BitConverter]::ToUInt32($bytes, $at)
        $inverted = [long][System.BitConverter]::ToUInt32($bytes, $at + 4)
        if ($size + $inverted -ne 4294967295 -or $at + 12 + $size -gt $end) { return $null }
        $records.Write($bytes, $at + 12, $size)
        $at += 12 + $size
    }

    $data = $records.ToArray()
    $files = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::OrdinalIgnoreCase)
    $at = [long]0
    while ($at -lt $data.Length) {
        if ($at + 10 -gt $data.Length) { return $null }
        $type = [System.BitConverter]::ToUInt16($data, $at)
        $size = [long][System.BitConverter]::ToUInt32($data, $at + 6)
        $field = $at + 10
        if ($field + $size -gt $data.Length) { return $null }
        if ($type -eq $TabularrUninstallLogFile -and $size -ge 5 -and $data[$field] -eq 0xFE) {
            $length = [System.BitConverter]::ToInt32($data, $field + 1)
            if ($length -lt 0) {
                if (5 - $length -gt $size) { return $null }
                $files.Add([System.Text.Encoding]::Unicode.GetString($data, $field + 5, - $length)) | Out-Null
            }
        }
        $at = $field + $size
    }

    return , $files
}

# The paths below the program folder this version ships, or null when the list cannot be read. Its
# first line is how many paths follow, so a list cut short is not taken for a shorter version.
function Get-TabularrShippedFiles([string] $ListPath) {
    try {
        $lines = [System.IO.File]::ReadAllLines($ListPath)
    } catch {
        return $null
    }
    $count = 0
    if ($lines.Length -lt 2 -or -not [int]::TryParse($lines[0], [ref]$count) -or $count -ne $lines.Length - 1) { return $null }

    $files = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::OrdinalIgnoreCase)
    for ($i = 1; $i -lt $lines.Length; $i++) { $files.Add($lines[$i]) | Out-Null }

    return , $files
}

# Removes each retired file below $AppDir and each folder that leaves empty, and returns the lines
# to log.
function Remove-TabularrRetiredFiles([string] $AppDir) {
    $root = [System.IO.Path]::GetFullPath($AppDir).TrimEnd('\')
    $shipped = Get-TabularrShippedFiles (Join-Path $root 'deploy\windows\program-files.txt')
    if ($null -eq $shipped) {
        return @('warning: the list of this version''s program files cannot be read, so no retired file was removed')
    }

    $notes = New-Object System.Collections.Generic.List[string]
    $logged = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($log in @(Get-ChildItem -LiteralPath $root -Filter 'unins???.dat' -File -ErrorAction SilentlyContinue)) {
        $files = Get-TabularrLoggedFiles $log.FullName
        if ($null -eq $files) {
            $notes.Add("warning: $($log.Name) cannot be read, so the files it names were left")
            continue
        }
        $logged.UnionWith($files)
    }

    # A folder below the program folder that is a link leads somewhere else, so nothing is removed
    # through it.
    $linked = @{}
    $leadsElsewhere = {
        param([string] $folder)
        $found = $false
        $at = $folder
        while ($at.Length -gt $root.Length) {
            if (-not $linked.ContainsKey($at)) {
                $linked[$at] = ([System.IO.File]::GetAttributes($at) -band [System.IO.FileAttributes]::ReparsePoint) -ne 0
            }
            if ($linked[$at]) { $found = $true }
            $at = [System.IO.Path]::GetDirectoryName($at)
        }
        return $found
    }

    $removed = 0
    foreach ($path in $logged) {
        if (-not $path.StartsWith($root + '\', [System.StringComparison]::OrdinalIgnoreCase)) { continue }
        $relative = $path.Substring($root.Length + 1)
        if ($shipped.Contains($relative) -or $relative -match '(^|\\)\.\.?(\\|$)' -or $relative -match '^unins\d{3}\.') { continue }
        if (-not [System.IO.File]::Exists($path)) { continue }
        $folder = [System.IO.Path]::GetDirectoryName($path)
        try {
            if (& $leadsElsewhere $folder) { continue }
            $attributes = [System.IO.File]::GetAttributes($path)
            [System.IO.File]::SetAttributes($path, [System.IO.FileAttributes]::Normal)
            try {
                [System.IO.File]::Delete($path)
            } catch {
                [System.IO.File]::SetAttributes($path, $attributes)
                throw
            }
            $removed++
        } catch {
            $notes.Add("warning: $relative is not part of this version and could not be removed: $($_.Exception.Message)")
            continue
        }
        # A folder another program holds open stays, and is empty.
        try {
            while ($folder.Length -gt $root.Length -and [System.IO.Directory]::GetFileSystemEntries($folder).Length -eq 0) {
                [System.IO.Directory]::Delete($folder)
                $folder = [System.IO.Path]::GetDirectoryName($folder)
            }
        } catch {
            $notes.Add("warning: the empty folder $folder could not be removed: $($_.Exception.Message)")
        }
    }
    $notes.Add("removed $removed program files this version does not ship")

    return $notes.ToArray()
}
