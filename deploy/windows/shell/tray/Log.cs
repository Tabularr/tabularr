using System;
using System.Globalization;

namespace Tabularr.Tray
{
    /// <summary>
    /// The lines that say why the icon shows what it shows. They go to the console the program was
    /// started from when --log asks for them, and nowhere otherwise.
    /// </summary>
    internal static class Log
    {
        private static bool writes;

        internal static void Open()
        {
            writes = Native.AttachToParentConsole();
        }

        internal static void Write(string line)
        {
            if (!writes)
            {
                return;
            }
            try
            {
                Console.WriteLine("[tray] "
                    + DateTime.Now.ToString("HH:mm:ss", CultureInfo.InvariantCulture) + " " + line);
            }
            catch (Exception)
            {
                // The console closed.
                writes = false;
            }
        }
    }
}
