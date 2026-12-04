using System;
using System.IO;

namespace Tabularr.Tray
{
    /// <summary>
    /// The command line. Every shortcut starts the icon without one.
    ///
    ///   --port=N         the port the app answers on
    ///   --data-dir=PATH  the app's data root
    ///   --log            lines on the console it was started from
    ///
    /// The port is server.port from config.json where this account may read the file, and 7676
    /// otherwise. It usually may not in the Service shape, because Setup closes the data root to SYSTEM
    /// and Administrators, and 7676 is then the port Setup opens in the firewall. The data root is
    /// Tabularr in ProgramData.
    /// </summary>
    internal sealed class Options
    {
        private const string PortOption = "--port=";
        private const string DataDirOption = "--data-dir=";
        private const string LogOption = "--log";

        internal string DataDir;
        internal int Port;

        /// <summary>Whether Port is the app's, rather than 7676 for want of it.</summary>
        internal bool PortIsKnown = true;

        /// <summary>Whether Port is config.json's server.port, which a person may change while the icon runs.</summary>
        internal bool PortFollowsConfig;
        internal bool Log;

        /// <summary>False for an argument this program does not have, which starts no icon.</summary>
        internal static bool TryParse(string[] args, out Options options)
        {
            options = new Options();
            options.DataDir = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "Tabularr");
            foreach (string arg in args)
            {
                if (arg == LogOption)
                {
                    options.Log = true;
                }
                else if (arg.StartsWith(DataDirOption, StringComparison.Ordinal) && arg.Length > DataDirOption.Length)
                {
                    options.DataDir = arg.Substring(DataDirOption.Length);
                }
                else if (!arg.StartsWith(PortOption, StringComparison.Ordinal)
                    || !AppFiles.TryParsePort(arg.Substring(PortOption.Length), out options.Port))
                {
                    return false;
                }
            }
            if (options.Port == 0)
            {
                options.PortFollowsConfig = true;
                options.Port = AppFiles.ReadPort(options.DataDir, out options.PortIsKnown);
            }
            return true;
        }
    }
}
