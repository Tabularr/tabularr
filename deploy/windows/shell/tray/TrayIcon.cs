using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Tabularr.Tray
{
    /// <summary>
    /// The icon and its menu.
    ///
    /// The icon is the app icon in every state. A running server shows the row's own teal and gold, and a
    /// stopped one a gray middle row. While something is under way, one cell spins around the edge of the
    /// grid: a teal cell while the server starts, a red one while it shuts down, and the gold cell while a
    /// task runs. brand\logo\icons.py draws them.
    ///
    /// It reports on the server in both install shapes and never on the window. In the Desktop shape a
    /// scheduled task runs the server and outlives the window, so this icon is what says the server is
    /// there, and what offers to stop it.
    ///
    /// The machine is looked at on a thread of its own every five seconds and right after a click, because
    /// a server that does not answer takes a second to say nothing. Everything else runs on the thread that
    /// draws.
    /// </summary>
    internal sealed class TrayIcon : IDisposable
    {
        private const int PollMilliseconds = 5000;

        /// <summary>Eight frames of 250 ms go around every two seconds, near the pace of Windows' own progress ring.</summary>
        private const int SpinMilliseconds = 250;
        private const int SpinFrames = 8;

        /// <summary>How soon stop-tray.ps1 gets its answer.</summary>
        private const int ExitMilliseconds = 500;
        private const int StopWatchMilliseconds = 500;

        /// <summary>
        /// How long a stop is watched. The service manager ends a service that does not answer its stop
        /// after about a minute.
        /// </summary>
        private const int StopWatchSeconds = 120;

        private const string ShellProgram = "TabularrShell.exe";
        private const string AppName = "Tabularr";

        /// <summary>What a person reads whose computer runs Tabularr in another account, as in the window.</summary>
        internal const string AnotherAccountText =
            "Tabularr runs in another Windows account on this computer, so that account has to start it.";

        /// <summary>
        /// The same while the server answers. The address is the one that was asked, because `localhost`
        /// may be another program's on [::1].
        /// </summary>
        internal static string AnotherAccountRunsText(int port)
        {
            return "Tabularr runs in another Windows account on this computer. Open http://127.0.0.1:" + port
                + "/ in a browser.";
        }

        /// <summary>What an account reads that cannot tell whether the server runs, as in the window.</summary>
        internal const string HiddenPortText =
            "This Windows account cannot see which port Tabularr uses. Ask the person who installed it.";

        /// <summary>ERROR_CANCELLED, which is a declined prompt, and an answer rather than an error.</summary>
        private const int ErrorCanceled = 1223;

        private readonly Options options;
        private readonly EventWaitHandle exit;
        /// <summary>The probe of the port the icon asks, which a whole look moves to a server.port changed meanwhile.</summary>
        private volatile AppProbe probe;
        private readonly TrayState state;
        private readonly string folder = AppDomain.CurrentDomain.BaseDirectory;
        private readonly bool installedCopy;

        private readonly SynchronizationContext drawing;
        private readonly AutoResetEvent lookNow = new AutoResetEvent(false);
        private volatile bool closed;
        private Observation seen;

        private readonly Icon runningIcon;
        private readonly Icon stoppedIcon;
        private readonly Dictionary<string, Icon[]> spins = new Dictionary<string, Icon[]>();
        private readonly System.Windows.Forms.Timer spinTimer = new System.Windows.Forms.Timer();
        private string spin = "";
        private int spinStep;

        private readonly NotifyIcon icon = new NotifyIcon();
        private readonly ContextMenuStrip menu = new ContextMenuStrip();
        private readonly ToolStripItem statusItem;
        private readonly ToolStripItem issueItem;
        private readonly ToolStripItem startItem;
        private readonly ToolStripItem restartItem;
        private readonly ToolStripItem stopItem;
        private readonly ToolStripMenuItem signInItem = new ToolStripMenuItem();
        private readonly ToolStripItem updateItem;
        private bool updateBalloonShown;
        private readonly ToolStripSeparator signInSeparator = new ToolStripSeparator();

        private readonly System.Windows.Forms.Timer exitTimer = new System.Windows.Forms.Timer();
        private readonly System.Windows.Forms.Timer stopWatch = new System.Windows.Forms.Timer();
        private DateTime stopWatchDeadline;
        private bool startAfterStop;
        private bool closeAfterStart;

        private string shownState = "";
        private string shownIssue = "";
        private bool setupUnfinished;
        private bool ofAnotherAccount;
        private bool runsInAnotherAccount;
        private bool portIsHidden;

        internal TrayIcon(Options options, EventWaitHandle exit)
        {
            this.options = options;
            this.exit = exit;
            probe = new AppProbe(options.Port);
            state = new TrayState(DelayedStartWindow());
            // Inno Setup leaves its uninstaller in the install folder, three levels above this program. With
            // nothing registered, an installed copy is an install that stopped partway, while a checkout is
            // a developer running the app by hand.
            installedCopy = File.Exists(Path.Combine(folder, @"..\..\..\unins000.exe"));

            runningIcon = LoadIcon("running");
            stoppedIcon = LoadIcon("stopped");
            foreach (string name in new string[] { "task", "starting", "stopping" })
            {
                Icon[] frames = new Icon[SpinFrames];
                for (int step = 0; step < SpinFrames; step++)
                {
                    frames[step] = LoadIcon(name + "-" + step);
                }
                spins[name] = frames;
            }
            spinTimer.Interval = SpinMilliseconds;
            spinTimer.Tick += delegate
            {
                spinStep = (spinStep + 1) % SpinFrames;
                icon.Icon = spins[spin][spinStep];
            };

            // A Windows service's checked update waits here for the person's click. See TrayUpdate.
            updateItem = menu.Items.Add("Install Update");
            updateItem.Visible = false;
            updateItem.Click += delegate { InstallOfferedUpdate(); };
            menu.Items.Add("Open Tabularr").Click += delegate { OpenApp(); };
            menu.Items.Add("New Window").Click += delegate { OpenNewWindow(); };
            statusItem = menu.Items.Add("Checking...");
            statusItem.Enabled = false;
            issueItem = menu.Items.Add("Show Startup Problem");
            issueItem.Visible = false;
            issueItem.Click += delegate { ShowIssue(); };
            menu.Items.Add(new ToolStripSeparator());

            // Each is named for the thing it acts on, so that the three read as a set against Exit, which
            // acts on the icon.
            startItem = menu.Items.Add("Start Server");
            startItem.Click += delegate { StartServer(); };
            restartItem = menu.Items.Add("Restart Server");
            restartItem.Click += delegate { RestartServer(); };
            stopItem = menu.Items.Add("Stop Server");
            stopItem.Click += delegate { StopServer(); };
            menu.Items.Add(new ToolStripSeparator());

            signInItem.CheckOnClick = false;
            signInItem.Visible = false;
            signInItem.Click += delegate { ChangeSignIn(); };
            menu.Items.Add(signInItem);
            signInSeparator.Visible = false;
            menu.Items.Add(signInSeparator);
            menu.Opening += delegate { ShowSignIn(); };
            // The menu takes the Windows theme each time it opens, so a theme changed while the icon runs
            // shows at once. See TrayTheme.
            menu.Opening += delegate { TrayTheme.Apply(menu, TrayTheme.SystemIsDark()); };

            ToolStripItem exitItem = menu.Items.Add("Exit");
            exitItem.ToolTipText = "Close this icon, and choose whether to stop Tabularr as well.";
            exitItem.Click += delegate { Exit(); };

            exitTimer.Interval = ExitMilliseconds;
            exitTimer.Tick += delegate
            {
                if (this.exit != null && this.exit.WaitOne(0))
                {
                    exitTimer.Stop();
                    Application.Exit();
                }
            };
            stopWatch.Interval = StopWatchMilliseconds;
            stopWatch.Tick += delegate { WatchStop(); };

            icon.Icon = stoppedIcon;
            icon.Text = AppName;
            icon.ContextMenuStrip = menu;
            // Double-clicking an icon opens the thing, and the thing is the app. It is the same request as
            // the menu's first item.
            icon.DoubleClick += delegate { OpenApp(); };
            icon.BalloonTipClicked += delegate
            {
                if (updateBalloonShown && updateItem.Visible)
                {
                    InstallOfferedUpdate();
                }
            };

            // The menu above made this thread's context.
            drawing = SynchronizationContext.Current;
        }

        internal void Start()
        {
            icon.Visible = true;
            exitTimer.Start();
            Thread looking = new Thread(LookAgainAndAgain);
            looking.IsBackground = true;
            looking.Start();
        }

        public void Dispose()
        {
            closed = true;
            lookNow.Set();
            exitTimer.Dispose();
            spinTimer.Dispose();
            stopWatch.Dispose();
            icon.Visible = false;
            icon.Dispose();
            menu.Dispose();
        }

        private void LookAgainAndAgain()
        {
            while (!closed)
            {
                Observation latest = Look(true);
                OnTheDrawingThread(delegate { Show(latest); });
                // A Windows service that is not an administrator asks this icon to start an update's
                // Setup through Windows' administrator prompt. See TrayUpdate.
                if (latest.Shape == "service")
                {
                    TrayUpdate.Look(options.DataDir, Path.GetFullPath(Path.Combine(folder, @"..\..\..")), Native.SessionIsOnAScreen(), OfferTheUpdate, WithdrawTheUpdate);
                }
                lookNow.WaitOne(PollMilliseconds);
            }
        }

        /// <summary>
        /// Runs an action on the thread that draws, or not at all once the icon is closed. That thread's
        /// queue ends before this process does, and a post to it fails in between.
        /// </summary>
        private void OnTheDrawingThread(Action action)
        {
            try
            {
                drawing.Post(delegate
                {
                    if (!closed)
                    {
                        action();
                    }
                }, null);
            }
            catch (InvalidOperationException)
            {
                // The icon is closing.
            }
        }

        /// <summary>
        /// One look at the machine. It holds no state, so any thread may take one. A click takes its own
        /// without the startup report, because another account may hold the report open, and what a click
        /// needs of it is in the last whole look.
        /// </summary>
        private Observation Look(bool whole)
        {
            Observation latest = new Observation();
            try
            {
                if (whole && options.PortFollowsConfig)
                {
                    FollowThePortSetting();
                }
                latest.PortIsKnown = options.PortIsKnown;
                Supervisor.Look(latest);
                bool portMatters = latest.Service == "" ? !latest.HasTask || latest.TaskRuns : latest.Service == "Running";
                latest.Answers = portMatters && probe.Answers();
                if (whole)
                {
                    latest.Issue = AppFiles.ReadIssue(options.DataDir);
                    latest.Busy = latest.Answers && latest.Issue == "" && probe.IsBusy();
                }
            }
            catch (Exception failure)
            {
                Log.Write("the machine could not be looked at: " + failure);
            }
            return latest;
        }

        /// <summary>
        /// Moves the icon to the port config.json names now once Tabularr answers there, so a port a person
        /// changed while the icon runs is the one it asks, opens, and names. See AppProbe.Follow.
        /// </summary>
        private void FollowThePortSetting()
        {
            AppProbe current = probe;
            AppProbe followed = AppProbe.Follow(current, options.DataDir);
            if (followed == current)
            {
                return;
            }
            probe = followed;
            options.Port = followed.Port;
            options.PortIsKnown = true;
            Log.Write("Tabularr answers on port " + followed.Port + ", which server.port names now");
        }

        /// <summary>Draws the last look again, for a click that changes what it means, and asks for another.</summary>
        private void Refresh()
        {
            lookNow.Set();
            if (seen != null)
            {
                Show(seen);
            }
        }

        private void Show(Observation latest)
        {
            seen = latest;
            string now = state.Show(latest, DateTime.UtcNow, Environment.TickCount);
            if (now != shownState)
            {
                Log.Write("state: " + now);
                shownState = now;
            }

            // Only what the state can act on. A grayed item still says that the capability exists, which a
            // hidden one does not. Everything is off with no supervisor registered, because there is
            // nothing to drive, and nothing is offered while the app is on its way down, because each item
            // would be a second instruction issued into the middle of the first.
            bool haveSupervisor = latest.CanControl;
            ShowSignIn();
            startItem.Enabled = haveSupervisor && now == "stopped";
            restartItem.Enabled = haveSupervisor && now == "running";
            stopItem.Enabled = haveSupervisor && now != "stopped" && now != "stopping";

            // An installed copy with nothing registered is an install that stopped partway. It says so and
            // how to finish, because three grayed items alone leave the user nowhere to go.
            setupUnfinished = latest.SetupIsUnfinished(installedCopy, now);
            if (setupUnfinished)
            {
                Draw(stoppedIcon, "setup did not finish", "Setup did not finish");
                issueItem.Text = "How to Finish Setup";
                issueItem.Visible = true;
                Notify("setup-unfinished", "Tabularr setup did not finish",
                    "Run the Tabularr setup again to finish the install.", ToolTipIcon.Warning);
                return;
            }
            portIsHidden = latest.Issue == "" && latest.PortIsHidden;
            ofAnotherAccount = latest.Shape == "other" && latest.Issue == "" && !portIsHidden;
            runsInAnotherAccount = ofAnotherAccount && now == "running";
            issueItem.Text = portIsHidden ? "Why the Port Is Unknown"
                : runsInAnotherAccount ? "How to Open Tabularr"
                : ofAnotherAccount ? "How to Start the Server" : "Show Startup Problem";
            issueItem.Visible = portIsHidden || ofAnotherAccount || latest.Issue != "";

            if (latest.Issue != "")
            {
                Draw(stoppedIcon, "startup problem", "Startup problem");
                Notify(latest.Issue, "Tabularr could not start",
                    latest.Issue.Split('\r', '\n')[0], ToolTipIcon.Error);
                return;
            }
            shownIssue = "";
            if (portIsHidden)
            {
                Draw(stoppedIcon, "port unknown", "Port unknown");
                return;
            }

            switch (now)
            {
                case "running":
                    // A service can run on a port this account may not read, so the port is named only
                    // once the app answered on it.
                    string where = state.PortAnswered ? " on port " + options.Port : "";
                    if (latest.Busy)
                    {
                        Draw("task", "running a task" + where, "Running a task" + where);
                    }
                    else
                    {
                        Draw(runningIcon, "running" + where, "Running" + where);
                    }
                    break;
                case "stopping":
                    // Which of the two it is, when it is known. Reporting a shutdown for an app that is
                    // coming straight back is its own alarm. Anything not asked for through this menu is
                    // known only to be on its way down.
                    if (state.PendingIntent == "restart")
                    {
                        Draw("stopping", "restarting", "Restarting");
                    }
                    else
                    {
                        Draw("stopping", "shutting down", "Shutting down");
                    }
                    break;
                case "starting":
                    // It says why when the wait is Windows' own, because a starting state that does not
                    // resolve is the next confusing thing.
                    Draw("starting", "starting",
                        state.WaitingOutDelayedStart ? "Starting (delayed start after boot)" : "Starting");
                    break;
                default:
                    Draw(stoppedIcon, "not running", "Not running");
                    break;
            }
        }

        private void Draw(Icon still, string tooltip, string status)
        {
            spin = "";
            spinTimer.Stop();
            icon.Icon = still;
            Say(tooltip, status);
        }

        /// <summary>
        /// Draws a state as a spin. One already turning keeps its place, because every look asks for it
        /// again. Its first frame holds the cell at the end of the middle row, so it starts in place.
        /// </summary>
        private void Draw(string spinning, string tooltip, string status)
        {
            if (spin != spinning)
            {
                spin = spinning;
                spinStep = 0;
                icon.Icon = spins[spinning][0];
                spinTimer.Start();
            }
            Say(tooltip, status);
        }

        /// <summary>Windows caps the tooltip at 63 characters, and these stay inside it.</summary>
        private void Say(string tooltip, string status)
        {
            icon.Text = AppName + " - " + tooltip;
            statusItem.Text = status;
        }

        /// <summary>Offers a checked update's installer with a notification and a menu item, from any thread.</summary>
        private void OfferTheUpdate(string version)
        {
            OnTheDrawingThread(delegate
            {
                updateItem.Text = "Install Update " + version;
                updateItem.Visible = true;
                updateBalloonShown = true;
                icon.ShowBalloonTip(30000, "Tabularr " + version + " is ready to install",
                    "Choose this notification, or Install Update in the menu of this icon, and Windows asks you to allow its installer.",
                    ToolTipIcon.Info);
            });
        }

        /// <summary>Takes the offer away once the service no longer asks or this session left the screen, from any thread.</summary>
        private void WithdrawTheUpdate()
        {
            OnTheDrawingThread(delegate { updateItem.Visible = false; updateBalloonShown = false; });
        }

        /// <summary>Starts the offered installer on this thread, which the person's click made the foreground one.</summary>
        private void InstallOfferedUpdate()
        {
            updateItem.Visible = false;
            updateBalloonShown = false;
            TrayUpdate.StartOffered();
        }

        /// <summary>Raises a notification once for each thing there is to say.</summary>
        private void Notify(string what, string title, string text, ToolTipIcon symbol)
        {
            if (shownIssue != what)
            {
                shownIssue = what;
                updateBalloonShown = false;
                icon.ShowBalloonTip(10000, title, text, symbol);
            }
        }

        /// <summary>
        /// Opens the window rather than a browser tab. Closing it to the tray is the default, so this is
        /// the ordinary way back to it.
        ///
        /// --focus shows the window that is already open rather than another one, and on a machine with
        /// nothing running the first window opens either way. The page in a browser is what there is
        /// without the window's program.
        /// </summary>
        private void OpenApp()
        {
            if (!StartShell("--focus"))
            {
                OpenPage();
            }
        }

        /// <summary>The page in a browser, which is what there is without the window's program.</summary>
        private void OpenPage()
        {
            ProcessStartInfo page = new ProcessStartInfo("http://localhost:" + options.Port + "/");
            page.UseShellExecute = true;
            try
            {
                using (Process.Start(page))
                {
                }
            }
            catch (Exception failure)
            {
                Log.Write("the page could not be opened: " + failure.Message);
            }
        }

        /// <summary>
        /// Opens another window beside any that are open, as the New Window item of the Linux and
        /// macOS trays and of a Windows browser's menus does. It starts the window's program with no
        /// argument, which on Windows opens a new window, as every launch of a program with several
        /// windows does there, and opens the first one when none is running. See desktop\src\main.rs.
        /// Without the window's program there is no window to open, so the page opens in a browser.
        /// </summary>
        private void OpenNewWindow()
        {
            if (!StartShell(""))
            {
                OpenPage();
            }
        }

        private void ShowIssue()
        {
            if (setupUnfinished)
            {
                TrayDialog.Tell(AppName, "Tabularr setup did not finish", UnfinishedSetupText(), SystemIcons.Warning);
                return;
            }
            if (portIsHidden)
            {
                TrayDialog.Tell(AppName, "Tabularr's port is unknown", HiddenPortText, SystemIcons.Information);
                return;
            }
            if (runsInAnotherAccount)
            {
                TrayDialog.Tell(AppName, "Tabularr Server is running", AnotherAccountRunsText(options.Port), SystemIcons.Information);
                return;
            }
            if (ofAnotherAccount)
            {
                TrayDialog.Tell(AppName, "Tabularr Server is not running", AnotherAccountText, SystemIcons.Information);
                return;
            }
            string issue = LastIssue();
            if (issue != "")
            {
                TrayDialog.Tell(AppName, "Tabularr Server could not start", issue, SystemIcons.Error);
            }
        }

        /// <summary>
        /// What an installed copy with nothing registered tells the user. Setup removes the old supervisor
        /// before it registers the new one, and an install that stopped partway leaves neither, with its
        /// reason in the startup report when it left one. The reason is last, because it can be long, as
        /// in the window.
        /// </summary>
        private string UnfinishedSetupText()
        {
            string gap = Environment.NewLine + Environment.NewLine;
            string text = "Tabularr Server is not set up on this computer, so nothing can start it." + gap
                + "Run the Tabularr setup again to finish the install. Your library and settings are kept.";
            string issue = LastIssue();
            if (issue != "")
            {
                text += gap + "The last install stopped before it finished:" + Environment.NewLine + issue;
            }
            return text;
        }

        /// <summary>What the last whole look found in the startup report, which no click reads for itself.</summary>
        private string LastIssue()
        {
            return seen == null ? "" : seen.Issue;
        }

        /// <summary>
        /// Starts the server, and asks nothing, because starting something that is not running destroys
        /// nothing, and the in-app Shut down leaves no other way back.
        ///
        /// start-app.ps1 does the work, because the Start menu runs it too and starting this machine's
        /// app has one answer, with the elevated relaunch for an account that holds no grant. -ServerOnly
        /// starts the server and opens no window, and -Quiet leaves the telling to the icon.
        /// </summary>
        private void StartServer()
        {
            string starter = Path.GetFullPath(Path.Combine(folder, @"..\start-app.ps1"));
            StartPowerShell("-File \"" + starter + "\" -ServerOnly -Quiet", false, "start", "started");
        }

        private void RestartServer()
        {
            const string restart = "Restart Server";
            string answer = TrayDialog.Ask(restart, "Restart Tabularr Server?",
                "Open pages reconnect once it is back." + RunningTaskNote("the restart"),
                SystemIcons.Warning, 0, restart, "Cancel");
            if (answer != restart)
            {
                return;
            }

            Observation latest = Look(false);
            bool asked;
            if (latest.Shape != "desktop")
            {
                asked = StopService(true);
            }
            else if (latest.TaskRuns)
            {
                asked = AskSupervisor("restart", "restarted");
            }
            else
            {
                // A task that does not run has no supervisor to read the intent, so this starts the app the
                // ordinary way.
                asked = Do("restart", "restarted", Supervisor.StartTask);
            }
            if (asked)
            {
                state.Ask("restart", DateTime.UtcNow);
                TellWindows("--server-restarting");
                Refresh();
            }
        }

        private void StopServer()
        {
            const string stop = "Stop Server";
            string answer = TrayDialog.Ask(stop, "Stop Tabularr Server?",
                "It stays stopped until it is started again " + ComingBackText() + "." + RunningTaskNote("stopping the server"),
                SystemIcons.Warning, 0, stop, "Cancel");
            if (answer == stop)
            {
                RequestStop();
            }
        }

        /// <summary>
        /// Asks the machine to stop the server, and says whether the request was made. Stop Server and the
        /// Exit that stops share it, and both need to tell a refusal from a stop on its way.
        /// </summary>
        private bool RequestStop()
        {
            bool asked = Look(false).Shape == "desktop" ? AskSupervisor("shutdown", "stopped") : StopService(false);
            if (asked)
            {
                state.Ask("stop", DateTime.UtcNow);
                TellWindows("--server-stopped");
                Refresh();
            }
            return asked;
        }

        /// <summary>
        /// Closes the icon, and asks whether to stop the server too, because Exit closes the whole program
        /// in some apps and dismisses the indicator in others. There are three answers: stop and close,
        /// close alone, which Enter gives, and neither.
        ///
        /// A stop that was asked for and not made leaves the icon, which is then the only thing on screen
        /// that says the server still runs. Nothing is asked when the server is down, or when this account
        /// has nothing to stop it with. A restart this icon asked for needs it until the server is started
        /// again, so the icon closes then.
        /// </summary>
        private void Exit()
        {
            Observation latest = Look(false);
            if (latest.CanControl
                && (Restarting() || state.Read(latest, DateTime.UtcNow, Environment.TickCount) != "stopped"))
            {
                const string stopAndExit = "Stop Server and Exit";
                const string keepRunning = "Keep Running";
                string answer = TrayDialog.Ask("Exit Tabularr", "Stop Tabularr Server too?",
                    "If you only close this icon, the server keeps running in the background." + RunningTaskNote("stopping the server"),
                    SystemIcons.Question, 1, stopAndExit, keepRunning, "Cancel");
                if (answer != stopAndExit && answer != keepRunning)
                {
                    return;
                }
                if (answer == stopAndExit && !RequestStop())
                {
                    Log.Write("exit canceled: the stop was not made");
                    return;
                }
                if (Restarting())
                {
                    closeAfterStart = true;
                    return;
                }
            }
            Close();
        }

        private void Close()
        {
            icon.Visible = false;
            Application.Exit();
        }

        /// <summary>Whether this icon has stopped the service and has yet to start it again.</summary>
        private bool Restarting()
        {
            return stopWatch.Enabled && startAfterStop;
        }

        /// <summary>
        /// The sentence a stop adds while a task runs. The stop ends the task, and a person who did not
        /// know has lost work they did not choose to.
        /// </summary>
        private string RunningTaskNote(string stoppingWhat)
        {
            return probe.IsBusy() ? " A task is running, and " + stoppingWhat + " ends it." : "";
        }

        private string ComingBackText()
        {
            Observation latest = Look(false);
            return latest.Shape == "desktop"
                ? ComingBackText(SignIn.IsOn("desktop"), "at your next sign-in")
                : ComingBackText(latest.ServiceStartsItself, "at the next reboot");
        }

        /// <summary>
        /// What brings the server back. The menu and the window start it in both shapes. With the
        /// sign-in switch off, or a service that does not start itself, only a person starts it.
        /// </summary>
        internal static string ComingBackText(bool byItself, string when)
        {
            return byItself
                ? "from this menu, by opening Tabularr, or " + when
                : "from this menu, or by opening Tabularr";
        }

        /// <summary>
        /// Asks the Desktop shape's supervisor. There is no prompt, because the task and the data root are
        /// this user's own.
        /// </summary>
        private bool AskSupervisor(string action, string asked)
        {
            return Do(action, asked, delegate { AppFiles.WritePowerIntent(options.DataDir, action); });
        }

        /// <summary>
        /// Stops the service, and starts it again for a restart once it reports Stopped. It returns as soon
        /// as the service manager has the stop, so the menu never waits on the service.
        ///
        /// It is a hard stop. stop-service.ps1 ends the wrapped tree, which is safe, because SQLite's WAL
        /// survives it and an interrupted job is reconciled on the next boot. The graceful drain is the
        /// in-app Restart and Shut down.
        ///
        /// An account without the grant is refused, and Windows asks it for approval. The action it
        /// approves is powershell.exe's, so the prompt names a program Windows can verify.
        /// </summary>
        private bool StopService(bool thenStart)
        {
            string verb = thenStart ? "restart" : "stop";
            string message;
            switch (Supervisor.Control(false, out message))
            {
                case ControlOutcome.Requested:
                    Log.Write("requested: " + verb);
                    startAfterStop = thenStart;
                    stopWatchDeadline = DateTime.UtcNow.AddSeconds(StopWatchSeconds);
                    stopWatch.Start();
                    return true;
                case ControlOutcome.Denied:
                    Log.Write(verb + " refused for this account; asking for elevation");
                    return StartPowerShell("-Command " + (thenStart ? "Restart-Service" : "Stop-Service")
                        + " -Name '" + Supervisor.ServiceName + "' -Force", true, verb, thenStart ? "restarted" : "stopped");
                default:
                    Log.Write(verb + " failed: " + message);
                    SayItFailed(thenStart ? "restarted" : "stopped", message);
                    return false;
            }
        }

        /// <summary>
        /// What follows a service stop: the start of a restart, and a look at once rather than at the next
        /// poll. It gives up once a service that does not answer its stop would have been ended.
        /// </summary>
        private void WatchStop()
        {
            Exception failure;
            string status = Supervisor.ServiceStatus(out failure);
            if (status != "Stopped" && status != "")
            {
                if (DateTime.UtcNow > stopWatchDeadline)
                {
                    Log.Write("stop watch ended: the service did not stop");
                    EndStopWatch();
                }
                return;
            }
            if (status == "")
            {
                Log.Write("stop watch ended: the service is gone");
                EndStopWatch();
                return;
            }
            if (startAfterStop)
            {
                string message;
                ControlOutcome outcome = Supervisor.Control(true, out message);
                Log.Write("restart start: " + outcome + " " + message);
            }
            EndStopWatch();
            lookNow.Set();
        }

        private void EndStopWatch()
        {
            stopWatch.Stop();
            startAfterStop = false;
            if (closeAfterStart)
            {
                Close();
            }
        }

        /// <summary>
        /// Tells this session's Tabularr windows what the menu did to their server, through the
        /// second-launch path the Open item takes, and each covers its page with an overlay that says so.
        /// With none running nothing is started, because a launch would open one. See desktop\src\args.rs.
        /// </summary>
        private void TellWindows(string flag)
        {
            int session = Process.GetCurrentProcess().SessionId;
            bool found = false;
            foreach (Process process in Process.GetProcessesByName(Path.GetFileNameWithoutExtension(ShellProgram)))
            {
                using (process)
                {
                    try
                    {
                        found |= process.SessionId == session;
                    }
                    catch (InvalidOperationException)
                    {
                        // It ended in between.
                    }
                }
            }
            if (found)
            {
                StartShell(flag);
            }
        }

        /// <summary>
        /// Starts the window's program from this program's own folder, and says whether it could. With
        /// no argument it opens a new window.
        /// </summary>
        private bool StartShell(string argument)
        {
            string shell = Path.Combine(folder, ShellProgram);
            return File.Exists(shell) && Try(argument == "" ? "a new window" : argument, delegate
            {
                ProcessStartInfo info = new ProcessStartInfo(shell, argument);
                info.UseShellExecute = false;
                using (Process.Start(info))
                {
                }
            });
        }

        /// <summary>
        /// Starts Windows PowerShell with no window, elevated or not, and says whether it started. It is
        /// System32's own, by its full path. A declined prompt is an answer rather than an error.
        /// </summary>
        private static bool StartPowerShell(string arguments, bool elevated, string verb, string asked)
        {
            return Do(verb, asked, delegate
            {
                ProcessStartInfo info = new ProcessStartInfo(
                    Path.Combine(Environment.SystemDirectory, @"WindowsPowerShell\v1.0\powershell.exe"),
                    "-NoProfile -NonInteractive -ExecutionPolicy Bypass " + arguments);
                info.UseShellExecute = true;
                info.WindowStyle = ProcessWindowStyle.Hidden;
                if (elevated)
                {
                    info.Verb = "runas";
                }
                using (Process.Start(info))
                {
                }
            });
        }

        /// <summary>
        /// The check is read from the Startup folder whenever the menu opens and at every look, so the
        /// settings page and this item cannot disagree. With no window's program or no server it is hidden,
        /// because there is nothing for it to start.
        /// </summary>
        private void ShowSignIn()
        {
            string shape = seen == null ? "none" : seen.Shape;
            bool offered = SignIn.ShortcutName(shape) != "" && File.Exists(Path.Combine(folder, ShellProgram));
            signInItem.Visible = offered;
            signInSeparator.Visible = offered;
            if (offered)
            {
                signInItem.Text = SignIn.Label(shape);
                signInItem.Checked = SignIn.IsOn(shape);
            }
        }

        /// <summary>
        /// Hands the change to TabularrShell.exe, which writes the shortcut the settings page writes, says
        /// in a dialog when it cannot, and tells every open window. The check is read again when it is done.
        /// </summary>
        private void ChangeSignIn()
        {
            string wanted = signInItem.Checked ? "off" : "on";
            Try("start at sign-in " + wanted, delegate
            {
                ProcessStartInfo info = new ProcessStartInfo(Path.Combine(folder, ShellProgram), "--start-at-sign-in=" + wanted);
                info.UseShellExecute = false;
                Process process = new Process();
                process.StartInfo = info;
                process.EnableRaisingEvents = true;
                process.Exited += delegate
                {
                    process.Dispose();
                    OnTheDrawingThread(ShowSignIn);
                };
                process.Start();
            });
        }

        /// <summary>Does what the person asked of the server, and says so when it cannot.</summary>
        private static bool Do(string what, string asked, Action action)
        {
            Exception failure;
            if (Try(what, action, out failure))
            {
                return true;
            }
            Win32Exception refused = failure as Win32Exception;
            if (refused == null || refused.NativeErrorCode != ErrorCanceled)
            {
                SayItFailed(asked, failure.Message);
            }
            return false;
        }

        private static void SayItFailed(string asked, string reason)
        {
            TrayDialog.Tell(AppName, FailureHeading(asked), reason, SystemIcons.Error);
        }

        /// <summary>The heading of a request the server refused, such as "Tabularr Server could not be stopped".</summary>
        internal static string FailureHeading(string asked)
        {
            return "Tabularr Server could not be " + asked;
        }

        /// <summary>Runs an action that may fail in ways the icon can do nothing about.</summary>
        private static bool Try(string what, Action action)
        {
            Exception failure;
            return Try(what, action, out failure);
        }

        private static bool Try(string what, Action action, out Exception failure)
        {
            failure = null;
            try
            {
                action();
                Log.Write("requested: " + what);
                return true;
            }
            catch (Exception refused)
            {
                Log.Write(what + " failed: " + refused.Message);
                failure = refused;
                return false;
            }
        }

        /// <summary>
        /// An icon compiled into this program, at the size Windows asks for. A missing one is Windows' own
        /// rather than none.
        /// </summary>
        private static Icon LoadIcon(string name)
        {
            try
            {
                using (Stream stream = Assembly.GetExecutingAssembly().GetManifestResourceStream("tabularr-tray-" + name + ".ico"))
                {
                    return new Icon(stream, SystemInformation.SmallIconSize);
                }
            }
            catch (Exception)
            {
                return SystemIcons.Application;
            }
        }

        /// <summary>
        /// How long after boot a stopped service that starts itself is still plausibly waiting.
        ///
        /// The service has a delayed start, so Windows holds it back until AutoStartDelay after boot, 120 s
        /// unless the machine overrides it, and then starts it at low priority. The grace covers that start.
        /// Erring long means the icon says starting a little into a real failure, and erring short reports
        /// a delayed start as a failure.
        /// </summary>
        private static int DelayedStartWindow()
        {
            const int graceMs = 90000;
            int delayMs = 120000;
            try
            {
                using (RegistryKey key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control"))
                {
                    object configured = key == null ? null : key.GetValue("AutoStartDelay");
                    if (configured is int && (int)configured > 0 && (int)configured < int.MaxValue - graceMs)
                    {
                        delayMs = (int)configured;
                    }
                }
            }
            catch (Exception)
            {
                // Not set, so Windows' own applies.
            }
            return delayMs + graceMs;
        }
    }
}
