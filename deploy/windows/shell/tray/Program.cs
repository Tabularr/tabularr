// TabularrTray.exe, the icon in the notification area that shows whether Tabularr is running, with a
// way to open it, start it, and stop it.
//
// The app cannot own an icon. It runs as a Windows service or under a scheduled task, and a service
// lives in session 0, which has had no interactive desktop since Windows Vista and so no
// notification area. The icon is therefore a program in the user's own session, and its job is to
// report on the server rather than to host, supervise, or own it.
//
// It is a program of its own because Windows names a program by its file. An icon inside
// powershell.exe is Windows PowerShell in Startup apps, in Task Manager, in the taskbar's list of
// icons, and on every notification.
//
// What it trusts:
//
// - Its own folder, which only an administrator may change, as lock-program-folder.ps1 sees to. It
//   starts TabularrShell.exe and start-app.ps1 from there, and its icons are compiled in. Libraries
//   come from System32 and the framework's own folders.
// - The data root for reading, up to a limit, and on the thread that draws nothing, because another
//   account may hold the startup report open.
// - The data root for one write, the power intent, and only a data root that is already there.
// - An answer on the port for its first 64 KB and two seconds, and only from a page that says it is
//   Tabularr.
// - Nobody who sets the exit event with more than closing the icon, and no event that was there
//   before this process made its own.
//
// It is C# 5, built with the in-box compiler. See build-shell.ps1. No string interpolation, no ?., no
// nameof, no expression-bodied members, and no out var.

using System;
using System.Diagnostics;
using System.IO;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;
using System.Windows.Forms;

namespace Tabularr.Tray
{
    internal static class Program
    {
        /// <summary>
        /// The window's app id, which the Start menu's Tabularr shortcut declares, so Windows shows the
        /// icon's questions and notifications as Tabularr's. tabularr.iss says what the id has to equal.
        /// </summary>
        internal const string AppId = "com.tabularr.tabularr.shell";

        /// <summary>
        /// One icon in a session. A Startup shortcut beside a start by hand, or two windows that each
        /// make sure of an icon, would otherwise leave two, and neither is obviously the stale one.
        /// "Local\" is the session's own, so another signed-in user gets an icon too.
        /// </summary>
        internal const string MutexName = @"Local\TabularrTrayIcon";

        /// <summary>
        /// stop-tray.ps1 sets the event of this name, with the process id behind it, to ask the icon to
        /// close. "Global\" reaches every session, because Setup runs the script in one session for the
        /// icons of all of them. The id makes the event this process's alone.
        /// </summary>
        internal const string ExitEventPrefix = @"Global\TabularrTrayIconExit-";

        [STAThread]
        private static int Main(string[] args)
        {
            Native.LoadFromSystem32Alone();
            LeaveTheProgramFolder();

            Options options;
            if (!Options.TryParse(args, out options))
            {
                return 2;
            }
            if (options.Log)
            {
                Log.Open();
            }

            using (Mutex mutex = TakeMutex())
            {
                if (mutex == null)
                {
                    Log.Write("another icon is in this session");
                    return 0;
                }
                Run(options);
                mutex.ReleaseMutex();
            }
            return 0;
        }

        private static void Run(Options options)
        {
            Native.SetAppId(AppId);
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            // The icon outlives a failure of one click or one look at the machine. Without this the
            // framework draws a dialog that offers to end the program.
            Application.SetUnhandledExceptionMode(UnhandledExceptionMode.CatchException);
            Application.ThreadException += delegate(object sender, ThreadExceptionEventArgs e)
            {
                Log.Write("failed: " + e.Exception);
            };
            using (EventWaitHandle exit = CreateExitEvent())
            using (TrayIcon icon = new TrayIcon(options, exit))
            {
                icon.Start();
                Application.Run();
            }
        }

        /// <summary>
        /// Moves this process, and everything it starts, out of the folder its shortcut started it in.
        /// Windows cannot remove a folder that a process has as its working folder, so an icon left in
        /// the program folder kept that folder, empty, after an uninstall.
        /// </summary>
        private static void LeaveTheProgramFolder()
        {
            string folder = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
            if (string.IsNullOrEmpty(folder) || !Directory.Exists(folder))
            {
                folder = Environment.SystemDirectory;
            }
            try
            {
                Environment.CurrentDirectory = folder;
            }
            catch (Exception)
            {
                // The folder it was started in still works.
            }
        }

        /// <summary>The session's mutex, taken, or null when another icon has it.</summary>
        private static Mutex TakeMutex()
        {
            Mutex mutex = null;
            try
            {
                mutex = new Mutex(false, MutexName);
                if (mutex.WaitOne(0, false))
                {
                    return mutex;
                }
            }
            catch (AbandonedMutexException)
            {
                // The icon that had it was ended, and this process has it now.
                return mutex;
            }
            catch (Exception)
            {
                // Another account in this session holds one this account may not open.
            }
            if (mutex != null)
            {
                mutex.Dispose();
            }
            return null;
        }

        /// <summary>
        /// The event that closes this icon, or null without one. Administrators may set it as well as
        /// this user, because Setup runs stop-tray.ps1 elevated, sometimes under another account. An
        /// event that was there already is somebody else's and is left alone, and stop-tray.ps1 then
        /// ends the process.
        /// </summary>
        private static EventWaitHandle CreateExitEvent()
        {
            try
            {
                EventWaitHandleSecurity security = new EventWaitHandleSecurity();
                EventWaitHandleRights rights = EventWaitHandleRights.Modify | EventWaitHandleRights.Synchronize;
                SecurityIdentifier user;
                using (WindowsIdentity identity = WindowsIdentity.GetCurrent())
                {
                    user = identity.User;
                }
                security.AddAccessRule(new EventWaitHandleAccessRule(user, rights, AccessControlType.Allow));
                security.AddAccessRule(new EventWaitHandleAccessRule(
                    new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null), rights,
                    AccessControlType.Allow));

                bool created;
                EventWaitHandle exit = new EventWaitHandle(false, EventResetMode.ManualReset,
                    ExitEventPrefix + Process.GetCurrentProcess().Id, out created, security);
                if (created)
                {
                    return exit;
                }
                exit.Dispose();
            }
            catch (Exception)
            {
                // An icon without the event still runs.
            }
            return null;
        }
    }
}
