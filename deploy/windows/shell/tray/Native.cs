using System.ComponentModel;
using System.Runtime.InteropServices;

namespace Tabularr.Tray
{
    /// <summary>The Windows calls the framework has no method for.</summary>
    internal static class Native
    {
        private const uint LoadLibrarySearchSystem32 = 0x800;
        private const int AttachParentProcess = -1;
        private const int MoveFileReplaceExisting = 1;

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetDefaultDllDirectories(uint directories);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AttachConsole(int processId);

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool MoveFileExW(string from, string to, int flags);

        [DllImport("shell32.dll", CharSet = CharSet.Unicode)]
        private static extern int SetCurrentProcessExplicitAppUserModelID(string id);

        /// <summary>
        /// Has every library this process loads by name come from System32. Without it Windows also
        /// looks in the program's own folder, in the working folder, and along PATH.
        /// </summary>
        internal static void LoadFromSystem32Alone()
        {
            SetDefaultDllDirectories(LoadLibrarySearchSystem32);
        }

        internal static void SetAppId(string id)
        {
            SetCurrentProcessExplicitAppUserModelID(id);
        }

        /// <summary>Whether this process now writes to the console it was started from.</summary>
        internal static bool AttachToParentConsole()
        {
            return AttachConsole(AttachParentProcess);
        }

        /// <summary>
        /// Puts a file in another's place in one step, so a reader sees either of the two. The
        /// framework's File.Move refuses a name that is taken.
        /// </summary>
        internal static void ReplaceFile(string from, string to)
        {
            if (!MoveFileExW(from, to, MoveFileReplaceExisting))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }
        }
    }
}
