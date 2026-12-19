using System;
using System.ComponentModel;
using System.Diagnostics;
using System.Runtime.InteropServices;

namespace Tabularr.Tray
{
    /// <summary>The Windows calls the framework has no method for.</summary>
    internal static class Native
    {
        private const uint LoadLibrarySearchSystem32 = 0x800;
        private const int AttachParentProcess = -1;
        private const int MoveFileReplaceExisting = 1;
        private const int CurrentSession = -1;
        private const int ConnectState = 8;
        private const int Active = 0;

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetDefaultDllDirectories(uint directories);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AttachConsole(int processId);

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool MoveFileExW(string from, string to, int flags);

        [DllImport("shell32.dll", CharSet = CharSet.Unicode)]
        private static extern int SetCurrentProcessExplicitAppUserModelID(string id);

        [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool WTSQuerySessionInformationW(IntPtr server, int session, int what, out IntPtr buffer, out int bytes);

        [DllImport("wtsapi32.dll")]
        private static extern void WTSFreeMemory(IntPtr memory);

        [DllImport("kernel32.dll")]
        private static extern uint WTSGetActiveConsoleSessionId();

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

        /// <summary>
        /// Whether somebody can see this session's screen: Windows reads it as active, which a remote
        /// session that is connected is, or it is the session at the computer's own screen. A session that
        /// is signed in but disconnected is not. When Windows does not say, the answer is yes, so a failed
        /// question never leaves a person unasked.
        /// </summary>
        internal static bool SessionIsOnAScreen()
        {
            IntPtr buffer;
            int bytes;
            int state = -1;
            if (WTSQuerySessionInformationW(IntPtr.Zero, CurrentSession, ConnectState, out buffer, out bytes))
            {
                try
                {
                    if (bytes >= 4)
                    {
                        state = Marshal.ReadInt32(buffer);
                    }
                }
                finally
                {
                    WTSFreeMemory(buffer);
                }
            }
            return IsOnAScreen(state, Process.GetCurrentProcess().SessionId, WTSGetActiveConsoleSessionId());
        }

        /// <summary>
        /// The rule of <see cref="SessionIsOnAScreen"/>: the connect state Windows gave, or -1 when it gave
        /// none, the session's number, and the number of the session at the computer's own screen.
        /// </summary>
        internal static bool IsOnAScreen(int state, int session, uint console)
        {
            return state == Active || state < 0 || (uint)session == console;
        }
    }
}
