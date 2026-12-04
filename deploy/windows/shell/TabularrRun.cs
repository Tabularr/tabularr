// TabularrRun.exe, the scheduled task's action, so that starting the app paints nothing.
//
// It runs deploy\run-app.ps1 through powershell.exe and waits for it.
//
// `-WindowStyle Hidden` cannot win this race. powershell.exe is a console application, and
// Windows allocates and shows its console the moment the process starts, before a line of
// PowerShell has been parsed, so the flag and run-app.ps1's own -HideConsole, which calls
// ShowWindow on GetConsoleWindow, both arrive after the window is on screen. They shorten the
// flash to a frame or two and cannot remove it. The user double-clicks Tabularr and a
// console blinks at them before the window appears.
//
// The fix is a GUI-subsystem process as the task's action. Windows allocates no console for
// one, so there is nothing to hide and no frame in which to see it. This exe starts
// powershell with CREATE_NO_WINDOW, so the child gets no visible console either.
//
// The wait is what makes the task's state true. If this process started PowerShell and
// exited, the task would read as finished the instant it began, and
// `Get-ScheduledTask ... .State` would say `Ready` about an app that is running, which the
// tray shows, the installer checks and verify-install.ps1 asserts. Waiting also means the
// task returns to `Ready` by itself once the supervisor honors a shutdown intent.
//
// The wait is not what stops the app. Stopping the app is a power-intent file the supervisor
// reads, in deploy\run-app.ps1, which drains the server, sweeps its workers and exits, and this
// process then exits with it. The uninstaller sweeps by full image path as well.
//
// The supervisor runs in a job object of this process's own, which ends every process in it
// when this process ends without clearing it first: Task Manager's End task, a crash, or the
// task ended from Task Scheduler. Without it, ending this process left the server and its
// background runner serving on the port with no supervisor, so a crash of that server was
// never restarted, measured on Windows 11. The supervisor is created suspended and put in the
// job before it runs a line, so the server and every worker it starts are created in the job
// too, whatever job Task Scheduler put this process in. When the supervisor exits by itself,
// it has already stopped the server and its workers, and this process takes the rule off the
// job before it closes it, so a program a person opened through Tabularr, such as a player
// chosen in Open With, stays open. A job that cannot be made is not a reason to stay down, so
// the supervisor then runs outside one, as before.
//
// powershell.exe is hardcoded rather than taken from the command line. This process is a
// GUI-subsystem exe that launches whatever it is told to, and the narrower that is the
// better, both for a reader and for the AV heuristics that take an interest in small unsigned
// launchers. Hardcoding it also settles the quoting question: there is one program, and
// everything after this exe's own name is its argument string.
//
// It is C# 5, built with the in-box compiler. See build-shell.ps1. No string interpolation,
// no ?., no nameof, no expression-bodied members and no out var.

using System;
using System.IO;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Text;

// What Windows calls this program in Settings, Startup apps, and Task Manager. build-shell.ps1 writes
// the version and the company beside these.
[assembly: AssemblyTitle("Tabularr Server")]
[assembly: AssemblyProduct("Tabularr")]

namespace Tabularr.Shell
{
    internal static class Launcher
    {
        /// <summary>
        /// Exit code when powershell.exe could not be started.
        ///
        /// There is nowhere to print a message. This exe has no console, which is its point,
        /// and no window, and a message box would hang a scheduled task waiting for a click
        /// nobody is there to give. The exit code is the report: Task Scheduler records it as
        /// LastTaskResult, which is where anyone diagnosing a task that ran and stopped
        /// instantly is looking. 9009 is Windows' conventional program-not-found code, which
        /// is the likely cause.
        /// </summary>
        private const int PowerShellNotStarted = 9009;

        private static int Main()
        {
            string arguments = TrailingArguments(Environment.CommandLine);

            // Environment.SystemDirectory rather than a literal C:\Windows\System32,
            // because the system drive is not always C: and this resolves the real directory
            // on the machine it runs on. This exe is built for any processor without a 32-bit
            // preference, so it runs as a 64-bit process on a 64-bit Windows and the folder
            // is not redirected to the 32-bit one. build-shell.ps1 says why it is not x64.
            string powerShell = Path.Combine(
                Environment.SystemDirectory, "WindowsPowerShell\\v1.0\\powershell.exe");

            // CREATE_NO_WINDOW makes Windows create the console without a window rather than put
            // one on the desktop. The child gets this process's standard handles and inherits its
            // handles, as Process.Start without a redirect gives them, and its working directory
            // and environment, so it starts in the folder Task Scheduler set from <WorkingDirectory>.
            Native.StartupInfo startup = new Native.StartupInfo();
            startup.cb = Marshal.SizeOf(typeof(Native.StartupInfo));
            startup.dwFlags = Native.UseStdHandles;
            startup.hStdInput = Native.GetStdHandle(Native.StdInput);
            startup.hStdOutput = Native.GetStdHandle(Native.StdOutput);
            startup.hStdError = Native.GetStdHandle(Native.StdError);
            Native.ProcessInformation child;
            StringBuilder commandLine = new StringBuilder("\"" + powerShell + "\" " + arguments);
            if (!Native.CreateProcessW(powerShell, commandLine, IntPtr.Zero, IntPtr.Zero, true,
                Native.CreateNoWindow | Native.CreateSuspended, IntPtr.Zero, null, ref startup, out child))
            {
                return PowerShellNotStarted;
            }

            IntPtr job = JobThatEndsWithThisProcess(child.hProcess);
            Native.ResumeThread(child.hThread);
            Native.CloseHandle(child.hThread);
            Native.WaitForSingleObject(child.hProcess, Native.Infinite);
            uint exitCode;
            if (!Native.GetExitCodeProcess(child.hProcess, out exitCode))
            {
                exitCode = PowerShellNotStarted;
            }
            Native.CloseHandle(child.hProcess);

            if (job != IntPtr.Zero)
            {
                SetKillOnClose(job, false);
                Native.CloseHandle(job);
            }

            return unchecked((int)exitCode);
        }

        /// <summary>
        /// A job holding the process, which ends every process in it once this process ends and
        /// the job's last handle closes, or zero when Windows refused one.
        /// </summary>
        private static IntPtr JobThatEndsWithThisProcess(IntPtr process)
        {
            IntPtr job = Native.CreateJobObjectW(IntPtr.Zero, null);
            if (job == IntPtr.Zero)
            {
                return IntPtr.Zero;
            }
            if (SetKillOnClose(job, true) && Native.AssignProcessToJobObject(job, process))
            {
                return job;
            }

            Native.CloseHandle(job);
            return IntPtr.Zero;
        }

        /// <summary>
        /// Sets or clears JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE, the job's only limit.
        /// </summary>
        private static bool SetKillOnClose(IntPtr job, bool kill)
        {
            Native.ExtendedLimitInformation limits = new Native.ExtendedLimitInformation();
            limits.BasicLimitInformation.LimitFlags = kill ? Native.KillOnJobClose : 0;
            int size = Marshal.SizeOf(typeof(Native.ExtendedLimitInformation));
            IntPtr buffer = Marshal.AllocHGlobal(size);
            try
            {
                Marshal.StructureToPtr(limits, buffer, false);
                return Native.SetInformationJobObject(job, Native.JobObjectExtendedLimitInformation, buffer, (uint)size);
            }
            finally
            {
                Marshal.FreeHGlobal(buffer);
            }
        }

        /// <summary>
        /// Everything on the command line after this executable's own name, verbatim.
        ///
        /// It is taken from the raw command line rather than rebuilt from string[] args.
        /// Rebuilding means re-quoting, and the arguments here are a PowerShell command line
        /// full of quoted paths, including
        /// "C:\Program Files\Tabularr\deploy\run-app.ps1". Every re-quoting scheme has
        /// a case it gets wrong, and this one's would be the default install directory.
        /// Passing the tail through untouched has no such case, because what the task manifest
        /// wrote is what powershell.exe reads.
        ///
        /// The first token is skipped by the rule Windows uses for argv[0], which is not the
        /// rule for the rest of the line: no backslash escapes and no doubled quotes, so a
        /// leading quote runs to the next quote and an unquoted name to the next space.
        /// </summary>
        internal static string TrailingArguments(string commandLine)
        {
            if (string.IsNullOrEmpty(commandLine))
            {
                return string.Empty;
            }

            int index = 0;
            while (index < commandLine.Length
                && (commandLine[index] == ' ' || commandLine[index] == '\t'))
            {
                index++;
            }

            if (index < commandLine.Length && commandLine[index] == '"')
            {
                index++;
                while (index < commandLine.Length && commandLine[index] != '"')
                {
                    index++;
                }
                if (index < commandLine.Length)
                {
                    index++;
                }
            }
            else
            {
                while (index < commandLine.Length
                    && commandLine[index] != ' ' && commandLine[index] != '\t')
                {
                    index++;
                }
            }

            return commandLine.Substring(index).Trim();
        }
    }

    /// <summary>
    /// The kernel32 calls the launcher makes, with the structures they take.
    /// </summary>
    internal static class Native
    {
        internal const uint CreateSuspended = 0x00000004;
        internal const uint CreateNoWindow = 0x08000000;
        internal const uint Infinite = 0xFFFFFFFF;
        internal const int JobObjectExtendedLimitInformation = 9;
        internal const uint KillOnJobClose = 0x00002000;
        internal const int UseStdHandles = 0x00000100;
        internal const int StdInput = -10;
        internal const int StdOutput = -11;
        internal const int StdError = -12;

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        internal struct StartupInfo
        {
            public int cb;
            public string lpReserved;
            public string lpDesktop;
            public string lpTitle;
            public int dwX;
            public int dwY;
            public int dwXSize;
            public int dwYSize;
            public int dwXCountChars;
            public int dwYCountChars;
            public int dwFillAttribute;
            public int dwFlags;
            public short wShowWindow;
            public short cbReserved2;
            public IntPtr lpReserved2;
            public IntPtr hStdInput;
            public IntPtr hStdOutput;
            public IntPtr hStdError;
        }

        [StructLayout(LayoutKind.Sequential)]
        internal struct ProcessInformation
        {
            public IntPtr hProcess;
            public IntPtr hThread;
            public int dwProcessId;
            public int dwThreadId;
        }

        [StructLayout(LayoutKind.Sequential)]
        internal struct BasicLimitInformation
        {
            public long PerProcessUserTimeLimit;
            public long PerJobUserTimeLimit;
            public uint LimitFlags;
            public UIntPtr MinimumWorkingSetSize;
            public UIntPtr MaximumWorkingSetSize;
            public uint ActiveProcessLimit;
            public UIntPtr Affinity;
            public uint PriorityClass;
            public uint SchedulingClass;
        }

        [StructLayout(LayoutKind.Sequential)]
        internal struct IoCounters
        {
            public ulong ReadOperationCount;
            public ulong WriteOperationCount;
            public ulong OtherOperationCount;
            public ulong ReadTransferCount;
            public ulong WriteTransferCount;
            public ulong OtherTransferCount;
        }

        [StructLayout(LayoutKind.Sequential)]
        internal struct ExtendedLimitInformation
        {
            public BasicLimitInformation BasicLimitInformation;
            public IoCounters IoInfo;
            public UIntPtr ProcessMemoryLimit;
            public UIntPtr JobMemoryLimit;
            public UIntPtr PeakProcessMemoryUsed;
            public UIntPtr PeakJobMemoryUsed;
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        internal static extern bool CreateProcessW(string applicationName, StringBuilder commandLine,
            IntPtr processAttributes, IntPtr threadAttributes, bool inheritHandles, uint creationFlags,
            IntPtr environment, string currentDirectory, ref StartupInfo startupInfo,
            out ProcessInformation processInformation);

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        internal static extern IntPtr CreateJobObjectW(IntPtr jobAttributes, string name);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern bool SetInformationJobObject(IntPtr job, int infoClass, IntPtr info, uint length);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern bool AssignProcessToJobObject(IntPtr job, IntPtr process);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern uint ResumeThread(IntPtr thread);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern uint WaitForSingleObject(IntPtr handle, uint milliseconds);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern bool GetExitCodeProcess(IntPtr process, out uint exitCode);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern bool CloseHandle(IntPtr handle);

        [DllImport("kernel32.dll", SetLastError = true)]
        internal static extern IntPtr GetStdHandle(int which);
    }
}
