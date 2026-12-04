using System;
using System.Diagnostics;
using System.IO;
using System.Net;
using System.Net.NetworkInformation;
using System.Text;

namespace Tabularr.Tray
{
    /// <summary>
    /// Asks the app on this machine about itself, on 127.0.0.1 and past any proxy. app-port.ps1 asks the
    /// same for start-app.ps1.
    /// </summary>
    public sealed class AppProbe
    {
        private const int TimeoutMilliseconds = 1000;
        private const int BodyMilliseconds = 2000;
        private const int BodyLimit = 64 * 1024;

        private readonly int port;

        public AppProbe(int port)
        {
            this.port = port;
        }

        /// <summary>The port this probe asks.</summary>
        public int Port
        {
            get { return port; }
        }

        /// <summary>
        /// The probe of the port config.json names now, when that is another port than current's and
        /// Tabularr answers on it, else current.
        ///
        /// A person who reads that another program holds the port sets server.port to a free one while
        /// the icon runs, and the Server starts there. The port moves only once Tabularr answers on it,
        /// because a setting saved before a restart names a port nothing serves yet, and the Server
        /// keeps answering on the old one until then.
        /// </summary>
        public static AppProbe Follow(AppProbe current, string dataDir)
        {
            bool known;
            int setting = AppFiles.ReadPort(dataDir, out known);
            if (!known || setting == current.port)
            {
                return current;
            }
            AppProbe moved = new AppProbe(setting);
            return moved.Answers() ? moved : current;
        }

        /// <summary>
        /// Whether Tabularr answers on the port.
        ///
        /// It connects rather than binds, because on Windows PHP binds a port that is demonstrably held.
        /// The page has to say it is Tabularr, so another server on the port does not read as the app. It
        /// is a 200 while the app serves and a 503 while it waits for a person, and either one opens.
        ///
        /// A port with no listener is answered from the listener table in a few milliseconds. Windows
        /// refuses a connect to it only after about two seconds of retries.
        /// </summary>
        public bool Answers()
        {
            return Listens() && Says("/api/health", true, "service", "tabularr");
        }

        /// <summary>
        /// Whether one of the app's tasks runs. The app answers this only to a request from this machine.
        /// A server that cannot say sends a redirect to its sign-in page, which counts as no.
        /// </summary>
        public bool IsBusy()
        {
            return Says("/ui/system/tray-activity", false, "task_running", "true");
        }

        /// <summary>Whether anything listens on the port. True when the table cannot be read.</summary>
        private bool Listens()
        {
            try
            {
                foreach (IPEndPoint listener in IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners())
                {
                    if (listener.Port == port)
                    {
                        return true;
                    }
                }
                return false;
            }
            catch (Exception)
            {
                return true;
            }
        }

        private bool Says(string path, bool unavailableToo, string property, string value)
        {
            try
            {
                HttpWebRequest request = (HttpWebRequest)WebRequest.Create("http://127.0.0.1:" + port + path);
                request.Proxy = null;
                request.AllowAutoRedirect = false;
                request.KeepAlive = false;
                request.Timeout = TimeoutMilliseconds;
                request.ReadWriteTimeout = TimeoutMilliseconds;
                using (HttpWebResponse response = Response(request))
                {
                    bool answered = response.StatusCode == HttpStatusCode.OK
                        || (unavailableToo && response.StatusCode == HttpStatusCode.ServiceUnavailable);
                    return answered && AppFiles.JsonValue(Body(request, response), property) == value;
                }
            }
            catch (Exception)
            {
                // No answer, or one that is not this app's.
                return false;
            }
        }

        /// <summary>The answer, also where its status makes the framework throw.</summary>
        private static HttpWebResponse Response(HttpWebRequest request)
        {
            try
            {
                return (HttpWebResponse)request.GetResponse();
            }
            catch (WebException failure)
            {
                HttpWebResponse response = failure.Response as HttpWebResponse;
                if (response == null)
                {
                    throw;
                }
                return response;
            }
        }

        /// <summary>The body. One that is too long or comes too slowly is an error.</summary>
        private static string Body(HttpWebRequest request, HttpWebResponse response)
        {
            Stopwatch clock = Stopwatch.StartNew();
            byte[] bytes = new byte[BodyLimit];
            int length = 0;
            using (Stream stream = response.GetResponseStream())
            {
                int count;
                while ((count = stream.Read(bytes, length, bytes.Length - length)) > 0)
                {
                    length += count;
                    if (length == bytes.Length || clock.ElapsedMilliseconds > BodyMilliseconds)
                    {
                        // Closing the stream would otherwise read the rest of it.
                        request.Abort();
                        throw new InvalidDataException("the answer is too long");
                    }
                }
            }
            return Encoding.UTF8.GetString(bytes, 0, length);
        }
    }
}
