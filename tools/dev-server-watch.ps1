# Ends the FrankenPHP server that tools/dev-server.php started, with every process it started,
# once the dev server or the program that started the dev server ends.
#
#     powershell -File tools/dev-server-watch.ps1 -DevServer <pid> -Server <pid> [-Parent <pid>]
#
# tools/dev-server.php starts it beside the server. A preview that is stopped by ending only its
# own process left the dev server waiting for a server that kept running, with the old code in its
# worker, and the next preview on that port answered from it. The background runner ends itself
# once its server is gone, and it is a child of the server, so it ends with the server's tree too.
#
# Each process is held by a handle from the start, because Windows gives no new process the ID of
# one whose handle is still open, so the IDs this ends are the ones it was given. Without -Parent
# the parent is the dev server's own, read from Windows. A parent that is already gone when the
# watch begins is left out and the dev server is watched alone, because a launcher that exits at
# once, such as a script that ends with Start-Process, would otherwise end the server before it
# listens.

param(
    [Parameter(Mandatory = $true)][int]$DevServer,
    [Parameter(Mandatory = $true)][int]$Server,
    [int]$Parent = 0
)

$ErrorActionPreference = 'Stop'

function Get-Held([int]$id) {
    try { return [System.Diagnostics.Process]::GetProcessById($id) } catch { return $null }
}

$heldServer = Get-Held $Server
if ($null -eq $heldServer) { exit 0 }
if ($Parent -eq 0) {
    try { $Parent = [int](Get-CimInstance Win32_Process -Filter "ProcessId=$DevServer").ParentProcessId } catch { $Parent = 0 }
}
$watched = @(Get-Held $DevServer)
$heldParent = if ($Parent -gt 0) { Get-Held $Parent } else { $null }
if ($null -ne $heldParent -and -not $heldParent.HasExited) { $watched += $heldParent }

# Says that every process is held, which DevServerWatchTest waits for before it ends one.
Write-Output 'watching'

while (-not $heldServer.HasExited) {
    if (@($watched | Where-Object { $null -eq $_ -or $_.HasExited }).Count -gt 0) {
        & "$env:SystemRoot\System32\taskkill.exe" /T /F /PID $Server | Out-Null
        exit 0
    }
    Start-Sleep -Milliseconds 500
}
exit 0
