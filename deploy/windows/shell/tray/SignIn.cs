using System;
using System.IO;
using Microsoft.Win32;

namespace Tabularr.Tray
{
    /// <summary>
    /// Whether this user's sign-in starts Tabularr, the last switch in Settings, Desktop.
    ///
    /// The shortcut in this user's Startup folder is the setting, with Windows' own Startup apps switch on
    /// it, and there is no stored copy to go stale. TabularrShell.exe writes the shortcut, and
    /// desktop\src\settings.rs reads both the same way.
    /// </summary>
    internal static class SignIn
    {
        /// <summary>
        /// Where Task Manager and Settings record a shortcut they switched off, as a value under its file
        /// name whose first byte is odd. Windows keeps the file and skips it at sign-in.
        /// </summary>
        private const string StartupApproved =
            @"Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder";

        /// <summary>
        /// The shortcut that is the setting in a shape, or '' with no server. The Desktop shape's starts
        /// the server. The Service shape's opens the window and the icon, because the service starts with
        /// Windows.
        /// </summary>
        internal static string ShortcutName(string shape)
        {
            switch (shape)
            {
                case "desktop":
                    return "Tabularr Server.lnk";
                case "service":
                    return "Tabularr.lnk";
                default:
                    return "";
            }
        }

        /// <summary>The words Settings, Desktop has for the switch.</summary>
        internal static string Label(string shape)
        {
            return shape == "service"
                ? "Open the Window and Tray Icon When I Sign In"
                : "Start the Server When I Sign In";
        }

        internal static bool IsOn(string shape)
        {
            string name = ShortcutName(shape);
            string startup = Environment.GetFolderPath(Environment.SpecialFolder.Startup);
            if (name == "" || string.IsNullOrEmpty(startup))
            {
                return false;
            }
            return File.Exists(Path.Combine(startup, name)) && !SwitchedOff(StartupApproved, name);
        }

        internal static bool SwitchedOff(string approvedKey, string name)
        {
            try
            {
                using (RegistryKey key = Registry.CurrentUser.OpenSubKey(approvedKey))
                {
                    byte[] approved = key == null ? null : key.GetValue(name) as byte[];
                    return approved != null && approved.Length > 0 && (approved[0] & 1) == 1;
                }
            }
            catch (Exception)
            {
                return false;
            }
        }
    }
}
