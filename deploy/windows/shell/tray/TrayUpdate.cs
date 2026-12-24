using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace Tabularr.Tray
{
    /// <summary>
    /// The tray's half of an update from a Windows service whose account is not an administrator, which
    /// src\Updates\WindowsTrayUpdate.php describes. The service runs in session 0, where Windows shows no
    /// administrator prompt, so it asks this icon, which runs in the signed-in person's session.
    ///
    /// The service writes runtime\updates\tray\request.txt in the data root: a token, the version, the
    /// channel, the update feed's address, the installer's file name, and the name of the file Setup writes
    /// its outcome to. Setup lets every account read that folder and the update folder and add a file of
    /// its own to the tray folder, and lets only the service's account and administrators change them.
    ///
    /// What it trusts: names alone from the request, each matched to a pattern and joined to the data root
    /// this icon was started with, and nothing else the service wrote. It opens the installer so that no one
    /// can change or remove it, checks it against the signed update feed itself with deploy\windows\check-update-file.php
    /// and the program folder's own php.exe, keys, and certificate list, and only then starts it through
    /// Windows' administrator prompt, still holding it open. So the Setup a person allows is one the feed
    /// lists, from a folder the person cannot write.
    ///
    /// Windows brings an administrator prompt to the front only for a program the person has just used, and
    /// a prompt this icon opened by itself waited behind other windows as a flashing shield on the taskbar.
    /// So a checked installer waits for the person: the icon shows a notification and an Install Update item
    /// in its menu, and the click on either starts Setup, on the thread that drew it.
    ///
    /// The trays of two signed-in people ask one at a time: the one that creates the claim file asks, and
    /// another says it waits, until the claim is gone. Windows deletes the claim when the process that
    /// created it lets go of it or ends, so a person who signs out or closes the icon leaves none behind.
    /// Only a tray whose session is on a screen creates the claim, which is the session at the computer's own
    /// screen or a remote session that is connected, and not while it is locked. A tray in any other session
    /// says it waits, and claims the request once its person is back, because a notification there would pass
    /// unseen while the person at the screen waited for it. For the same reason a tray whose session leaves
    /// the screen or is locked before its person's click takes its offer back and lets the claim go, so the
    /// next tray on a screen asks. Each writes its answer to a
    /// file of its own, which the service reads: asked, waiting, prompted while Windows' prompt is open,
    /// no, failed with the reason, or started.
    /// </summary>
    internal static class TrayUpdate
    {
        private const int RequestLimit = 4096;

        /// <summary>How long the check may take, which is mostly reading the feed.</summary>
        private const int CheckMilliseconds = 180000;

        private static readonly Regex Token = new Regex("^[0-9a-f]{32}$");
        private static readonly Regex Version = new Regex(@"^\d+\.\d+\.\d+(?:\.\d+)?(?:-[A-Za-z0-9.]+)?$");
        private static readonly Regex Channel = new Regex("^[a-z0-9][a-z0-9-]{0,31}$");
        private static readonly Regex Feed = new Regex("^https://[A-Za-z0-9.-]+(?::[0-9]+)?/[A-Za-z0-9._/%+-]*$");
        private static readonly Regex SetupName = new Regex(@"^[A-Za-z0-9._-]+\.exe$");
        private static readonly Regex OutcomeName = new Regex(@"^setup-outcome-[A-Za-z0-9._-]+\.txt$");

        private static readonly List<string> handled = new List<string>();
        private static readonly object gate = new object();
        private static string asking = "";

        /// <summary>A checked installer that waits for the person's click, held open so nobody changes it.</summary>
        private sealed class Ready
        {
            internal string Token;
            internal FileStream Held;
            internal ProcessStartInfo Start;
            internal string Answer;
            internal FileStream Claim;
        }

        private static Ready ready;

        /// <summary>The claim of the request whose Setup this icon started, which it holds until it ends.</summary>
        private static FileStream startedClaim;

        /// <summary>
        /// Looks for a request once, and checks its installer on a thread of its own when there is one and
        /// <paramref name="onAScreen"/> says somebody can see this session. A checked installer is offered
        /// through <paramref name="offer"/> with its version. An offer whose request the service took back, or
        /// whose session is no longer on a screen, is withdrawn through <paramref name="withdrawn"/>, and the
        /// second is made again when the session is back and no other icon asks.
        /// </summary>
        internal static void Look(string dataDir, string appRoot, bool onAScreen, Action<string> offer, Action withdrawn)
        {
            string updates = Path.Combine(dataDir, "runtime", "updates");
            string folder = Path.Combine(updates, "tray");
            string[] request = ReadRequest(Path.Combine(folder, "request.txt"));
            Ready gone = null;
            lock (gate)
            {
                if (ready != null && (!onAScreen || request == null || request[0] != ready.Token))
                {
                    gone = ready;
                    ready = null;
                }
            }
            if (gone != null)
            {
                gone.Held.Dispose();
                gone.Claim.Dispose();
                withdrawn();
            }
            if (request == null)
            {
                return;
            }
            string token = request[0];
            lock (gate)
            {
                if (handled.Contains(token) || asking == token || ready != null)
                {
                    return;
                }
            }
            string answer = Path.Combine(folder, "answer-" + token + "-" + Process.GetCurrentProcess().SessionId + "-" + WindowsIdentity.GetCurrent().User.Value + ".txt");
            if (SomebodyStarted(folder, token))
            {
                return;
            }
            FileStream claim;
            if (!onAScreen)
            {
                // Nobody sees this session's screen, so the icon of a person at a screen asks, and this one
                // asks once its own person is back at a screen.
                Answer(answer, "waiting", "");
                return;
            }
            try
            {
                // Sharing its deletion lets the service take it away with the request.
                claim = new FileStream(Path.Combine(folder, "claim-" + token + ".txt"), FileMode.CreateNew, FileAccess.Write,
                    FileShare.Read | FileShare.Delete, 1, FileOptions.DeleteOnClose);
            }
            catch (IOException)
            {
                // Another person's icon asks now, and this one asks once it is done.
                Answer(answer, "waiting", "");
                return;
            }
            catch (UnauthorizedAccessException failure)
            {
                // A data root Setup has not prepared for this, which Setup does on its next run.
                Log.Write("the update request cannot be answered here: " + failure.Message);
                lock (gate)
                {
                    handled.Add(token);
                }
                return;
            }
            lock (gate)
            {
                asking = token;
            }
            Answer(answer, "asked", "");
            Thread asker = new Thread(delegate () { Ask(request, updates, answer, claim, appRoot, offer); });
            asker.IsBackground = true;
            asker.Start();
        }

        private static void Ask(string[] request, string updates, string answer, FileStream claim, string appRoot, Action<string> offer)
        {
            string token = request[0];
            bool offered = false;
            try
            {
                offered = CheckAndOffer(request, updates, answer, claim, appRoot, offer);
            }
            catch (Exception failure)
            {
                Answer(answer, "failed", "The tray icon stopped on an error it did not expect: " + failure.Message);
            }
            finally
            {
                // An offered installer keeps the claim until the person's click, and a started Setup keeps it
                // after, so no second one starts beside it.
                if (!offered)
                {
                    claim.Dispose();
                }
                lock (gate)
                {
                    // An offer is answered by the click, so one taken back before it can be made again.
                    if (!offered)
                    {
                        handled.Add(token);
                    }
                    asking = "";
                }
            }
        }

        private static bool CheckAndOffer(string[] request, string updates, string answer, FileStream claim, string appRoot, Action<string> offer)
        {
            string version = request[1];
            string setup = Path.Combine(updates, request[4]);
            if (IsLink(updates) || IsLink(setup))
            {
                Answer(answer, "failed", "The installer is not a plain file in the update folder, so it was not started.");
                return false;
            }
            // Held open until Setup started, so nobody changes, replaces, or removes it after the check.
            FileStream held = new FileStream(setup, FileMode.Open, FileAccess.Read, FileShare.Read);
            string reason;
            if (!Check(appRoot, setup, version, request[2], request[3], out reason))
            {
                held.Dispose();
                Answer(answer, "failed", reason);
                return false;
            }

            // /SILENT shows Setup's progress in this person's session and asks nothing, and /NOCANCEL leaves no way to stop it halfway.
            ProcessStartInfo info = new ProcessStartInfo(setup,
                "/SILENT /NOCANCEL /SUPPRESSMSGBOXES /NORESTART /LOG=\"" + Path.Combine(updates, "setup.log") + "\" /UPDATEOUTCOME=\"" + Path.Combine(updates, request[5]) + "\"");
            info.Verb = "runas";
            info.UseShellExecute = true;
            info.WorkingDirectory = updates;
            lock (gate)
            {
                ready = new Ready { Token = request[0], Held = held, Start = info, Answer = answer, Claim = claim };
            }
            offer(version);
            return true;
        }

        /// <summary>
        /// Starts the offered installer through Windows' administrator prompt. It runs on the thread that drew
        /// the notification or the menu the person clicked, so Windows brings the prompt to the front.
        ///
        /// It says that the prompt opens before it looks whether the service still asks. The service takes its
        /// request back before it reads the answers a last time, so a click either starts nothing, or the
        /// service waits for the prompt's answer and never says that nobody answered while Setup starts.
        /// </summary>
        internal static void StartOffered()
        {
            Ready offered;
            lock (gate)
            {
                offered = ready;
                ready = null;
                if (offered != null)
                {
                    handled.Add(offered.Token);
                }
            }
            if (offered == null)
            {
                return;
            }
            bool started = false;
            try
            {
                Answer(offered.Answer, "prompted", "");
                string[] request = ReadRequest(Path.Combine(Path.GetDirectoryName(offered.Answer), "request.txt"));
                if (request == null || request[0] != offered.Token)
                {
                    Log.Write("the service no longer waits for this update, so its installer was not started");
                    TryDelete(offered.Answer);
                    return;
                }
                Process.Start(offered.Start);
                started = true;
                Answer(offered.Answer, "started", "");
            }
            catch (Win32Exception refused)
            {
                // ERROR_CANCELLED, 1223, is the person's No. Anything else is Windows' own reason.
                if (refused.NativeErrorCode == 1223)
                {
                    Answer(offered.Answer, "no", "");
                }
                else
                {
                    Answer(offered.Answer, "failed", "Windows did not start the installer: " + refused.Message);
                }
            }
            finally
            {
                offered.Held.Dispose();
                if (started)
                {
                    startedClaim = offered.Claim;
                }
                else
                {
                    offered.Claim.Dispose();
                }
            }
        }

        /// <summary>
        /// Whether an icon already started Setup for this request. Setup closes that icon, which ends its
        /// claim, so another icon still open at that moment would otherwise start a second one.
        /// </summary>
        private static bool SomebodyStarted(string folder, string token)
        {
            try
            {
                foreach (string path in Directory.GetFiles(folder, "answer-" + token + "-*.txt"))
                {
                    using (StreamReader reader = new StreamReader(path, Encoding.UTF8))
                    {
                        if (reader.ReadLine() == "started")
                        {
                            return true;
                        }
                    }
                }
            }
            catch (Exception)
            {
                // An answer being written now is read at the next look.
            }
            return false;
        }

        /// <summary>Runs deploy\windows\check-update-file.php with the program folder's own php.exe and no php.ini.</summary>
        private static bool Check(string appRoot, string setup, string version, string channel, string feed, out string reason)
        {
            string runtime = Path.Combine(appRoot, @"runtime\frankenphp");
            ProcessStartInfo info = new ProcessStartInfo(Path.Combine(runtime, "php.exe"));
            info.Arguments = "-n -d extension_dir=ext -d extension=php_curl.dll -d extension=php_openssl.dll -d extension=php_mbstring.dll"
                + " " + Quote(Path.Combine(appRoot, @"deploy\windows\check-update-file.php"))
                + " " + Quote(setup) + " " + version + " " + channel + " " + Quote(feed)
                + " " + Quote(Path.Combine(runtime, "cacert.pem"));
            info.WorkingDirectory = runtime;
            info.UseShellExecute = false;
            info.CreateNoWindow = true;
            info.RedirectStandardOutput = true;
            info.StandardOutputEncoding = Encoding.UTF8;
            using (Process check = Process.Start(info))
            {
                string said = check.StandardOutput.ReadToEnd();
                if (!check.WaitForExit(CheckMilliseconds))
                {
                    check.Kill();
                    reason = "The check of the installer against the update feed did not finish within 3 minutes, so it was not started.";
                    return false;
                }
                reason = said.Trim();
                if (check.ExitCode != 0 && reason == "")
                {
                    reason = "The check of the installer against the update feed stopped with code " + check.ExitCode + ", so it was not started.";
                }
                return check.ExitCode == 0;
            }
        }

        /// <summary>The request's six lines when each has the form the service writes, else null.</summary>
        private static string[] ReadRequest(string path)
        {
            try
            {
                FileInfo file = new FileInfo(path);
                if (!file.Exists || file.Length > RequestLimit || (file.Attributes & FileAttributes.ReparsePoint) != 0)
                {
                    return null;
                }
                string[] lines = File.ReadAllText(path, Encoding.UTF8).Replace("\r", "").Split('\n');
                if (lines.Length < 6 || !Token.IsMatch(lines[0]) || !Version.IsMatch(lines[1]) || !Channel.IsMatch(lines[2])
                    || !Feed.IsMatch(lines[3]) || !SetupName.IsMatch(lines[4]) || !OutcomeName.IsMatch(lines[5]))
                {
                    return null;
                }
                return new string[] { lines[0], lines[1], lines[2], lines[3], lines[4], lines[5] };
            }
            catch (Exception)
            {
                return null;
            }
        }

        private static void Answer(string path, string state, string detail)
        {
            try
            {
                File.WriteAllText(path, state + "\n" + WindowsIdentity.GetCurrent().Name + "\n" + detail.Replace("\r", " ").Replace("\n", " ") + "\n", new UTF8Encoding(false));
            }
            catch (Exception failure)
            {
                Log.Write("the answer to the update request could not be written: " + failure.Message);
            }
        }

        private static bool IsLink(string path)
        {
            return (File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0;
        }

        private static void TryDelete(string path)
        {
            try
            {
                File.Delete(path);
            }
            catch (Exception)
            {
                // The service removes it with the request.
            }
        }

        private static string Quote(string text)
        {
            return "\"" + text + "\"";
        }
    }
}
