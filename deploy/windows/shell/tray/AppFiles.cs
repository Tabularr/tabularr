using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Runtime.Serialization.Json;
using System.Text;
using System.Xml;

namespace Tabularr.Tray
{
    /// <summary>
    /// What the icon reads and writes in the app's data root. app-port.ps1 and startup-issue.ps1 read the
    /// same files for start-app.ps1.
    /// </summary>
    public static class AppFiles
    {
        /// <summary>The port where nothing names another.</summary>
        public const int DefaultPort = 7676;

        private const int ConfigLimit = 4 * 1024 * 1024;

        /// <summary>Several times a port report, which is the longest text the supervisor writes.</summary>
        private const int IssueLimit = 8 * 1024;

        /// <summary>
        /// server.port, or 7676 when this account may not read it or it names no port. It is known when
        /// the file could be read.
        /// </summary>
        public static int ReadPort(string dataDir, out bool known)
        {
            known = false;
            try
            {
                int port;
                string text = ReadText(Path.Combine(dataDir, "config.json"), ConfigLimit);
                bool configured = TryParsePort(JsonValue(text, "global_config", "server.port"), out port);
                known = true;
                if (configured)
                {
                    return port;
                }
            }
            catch (Exception)
            {
                // Unreadable or malformed. The default is the right answer.
            }
            return DefaultPort;
        }

        public static bool TryParsePort(string text, out int port)
        {
            return int.TryParse(text, NumberStyles.None, CultureInfo.InvariantCulture, out port)
                && port >= 1 && port <= 65535;
        }

        /// <summary>
        /// Why the server did not start, or ''. A report older than the served marker beside it is one
        /// the server has outgrown, which another account may be holding open so that it cannot be removed.
        /// </summary>
        public static string ReadIssue(string dataDir)
        {
            try
            {
                string folder = Path.Combine(dataDir, "runtime", "startup");
                FileInfo report = new FileInfo(Path.Combine(folder, "startup-issue.txt"));
                FileInfo served = new FileInfo(Path.Combine(folder, "served"));
                if (!report.Exists || (served.Exists && served.LastWriteTimeUtc > report.LastWriteTimeUtc))
                {
                    return "";
                }
                return ReadText(report.FullName, IssueLimit).Trim();
            }
            catch (Exception)
            {
                return "";
            }
        }

        /// <summary>
        /// Asks the supervisor for a shutdown or a restart, in the file it polls twice a second.
        ///
        /// Ending the scheduled task would not stop the app. The task returns to Ready, and run-app.ps1
        /// is a detached powershell.exe the task no longer owns, so it survives with the server it
        /// supervises and starts a new one five seconds after anything ends that. The supervisor knows
        /// how to stop: it drains the server, sweeps the workers, and exits, and this file is the whole of
        /// asking it to. A restart is the other word, with nothing to wait for in between.
        ///
        /// The first line is the action and the second a time for a person. It is written beside its
        /// name and renamed, so the supervisor never reads half of it. Nothing is written through a file
        /// that is already there, and a data root that is not there is not made, because this account
        /// would then own it.
        /// </summary>
        public static void WritePowerIntent(string dataDir, string action)
        {
            if (!Directory.Exists(dataDir))
            {
                throw new DirectoryNotFoundException("there is no data root");
            }
            string folder = Path.Combine(dataDir, "runtime");
            Directory.CreateDirectory(folder);
            string path = Path.Combine(folder, "power-intent");
            string temporary = path + ".tray-" + Process.GetCurrentProcess().Id + ".tmp";
            byte[] bytes = Encoding.UTF8.GetBytes(
                action + "\n" + DateTime.UtcNow.ToString("o", CultureInfo.InvariantCulture) + "\n");
            try
            {
                File.Delete(temporary);
                using (FileStream stream = new FileStream(temporary, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                {
                    stream.Write(bytes, 0, bytes.Length);
                }
                Native.ReplaceFile(temporary, path);
            }
            catch (Exception)
            {
                try
                {
                    File.Delete(temporary);
                }
                catch (Exception)
                {
                    // The failure above is the one to report.
                }
                throw;
            }
        }

        /// <summary>
        /// The value at a path of property names in a JSON object, as its text, or null where there is none
        /// or it holds values of its own.
        /// </summary>
        public static string JsonValue(string json, params string[] path)
        {
            byte[] bytes = Encoding.UTF8.GetBytes(json);
            using (XmlDictionaryReader reader = JsonReaderWriterFactory.CreateJsonReader(bytes, XmlDictionaryReaderQuotas.Max))
            {
                XmlDocument document = new XmlDocument();
                document.XmlResolver = null;
                document.Load(reader);
                XmlElement value = document.DocumentElement;
                foreach (string name in path)
                {
                    value = Property(value, name);
                    if (value == null)
                    {
                        return null;
                    }
                }
                string type = value.GetAttribute("type");
                return type == "object" || type == "array" ? null : value.InnerText;
            }
        }

        /// <summary>
        /// A JSON object's property. A name XML allows is an element's own, and any other is its item
        /// attribute.
        /// </summary>
        private static XmlElement Property(XmlElement parent, string name)
        {
            foreach (XmlNode child in parent.ChildNodes)
            {
                XmlElement element = child as XmlElement;
                if (element != null
                    && (element.HasAttribute("item") ? element.GetAttribute("item") : element.LocalName) == name)
                {
                    return element;
                }
            }
            return null;
        }

        /// <summary>
        /// A file's text. One longer than the limit is an error. It keeps nobody from replacing or
        /// removing the file meanwhile.
        /// </summary>
        private static string ReadText(string path, int limit)
        {
            using (FileStream stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
            {
                byte[] bytes = new byte[Math.Min(stream.Length, limit) + 1];
                int length = 0;
                int count;
                while (length < bytes.Length && (count = stream.Read(bytes, length, bytes.Length - length)) > 0)
                {
                    length += count;
                }
                if (length > limit)
                {
                    throw new InvalidDataException("the file is too long");
                }
                using (StreamReader reader = new StreamReader(new MemoryStream(bytes, 0, length), Encoding.UTF8, true))
                {
                    return reader.ReadToEnd();
                }
            }
        }
    }
}
