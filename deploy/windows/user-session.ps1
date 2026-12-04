<#
.SYNOPSIS
    What start-app.ps1 sets up for itself in a user's session: drawing at the display's scale, and a
    working folder outside the program folder.

.DESCRIPTION
    Dot-sourced by start-app.ps1. Nothing here throws, because no message is worth losing over
    either of the two.
#>

# Has Windows draw this process's windows at the display's scale. Without it Windows draws them at
# 100% and stretches the picture, so a dialog is blurred at 150%. It must run before the process
# creates a window.
function Enable-TabularrSharpDrawing {
    try {
        Add-Type -TypeDefinition @'
        using System.Runtime.InteropServices;
        public static class TabularrUserSession {
            [DllImport("user32.dll")] public static extern bool SetProcessDPIAware();
        }
'@
        [TabularrUserSession]::SetProcessDPIAware() | Out-Null
    } catch {
        # Blurred is still readable.
    }
}

# Moves this process, and everything it starts, out of the folder its shortcut started it in. Windows
# cannot remove a folder that a process has as its working folder, so a message left in the program
# folder kept that folder, empty, after an uninstall.
function Set-TabularrWorkingFolder {
    $folder = [System.Environment]::GetFolderPath('UserProfile')
    if ([string]::IsNullOrWhiteSpace($folder) -or -not (Test-Path -LiteralPath $folder)) {
        $folder = [System.Environment]::SystemDirectory
    }
    try {
        Set-Location -LiteralPath $folder -ErrorAction Stop
        [System.Environment]::CurrentDirectory = $folder
    } catch {
        # The folder it was started in still works.
    }
}
