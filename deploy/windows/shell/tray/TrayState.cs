using System;

namespace Tabularr.Tray
{
    /// <summary>What one look at the machine found.</summary>
    public sealed class Observation
    {
        /// <summary>
        /// 'service', 'desktop', or 'none', as Get-TabularrInstallShape in app-port.ps1 answers, and
        /// 'other' for a scheduled task of another account, which that calls none.
        /// </summary>
        public string Shape = "none";

        /// <summary>Whether this account has something to start and stop the server with.</summary>
        public bool CanControl
        {
            get { return Shape == "service" || Shape == "desktop"; }
        }

        /// <summary>
        /// The service's status by its .NET name, or '' where there is none or this account may not read it.
        /// </summary>
        public string Service = "";

        public bool ServiceStartsItself;

        public bool HasTask;

        public bool TaskRuns;

        /// <summary>Whether Tabularr answers on the port.</summary>
        public bool Answers;

        /// <summary>Whether the port is the app's. It is 7676 where this account may not read it.</summary>
        public bool PortIsKnown = true;

        /// <summary>Whether the app says that one of its tasks runs.</summary>
        public bool Busy;

        /// <summary>Why the server did not start, or ''.</summary>
        public string Issue = "";

        /// <summary>
        /// Whether silence says nothing about the server, which may answer on a port this account cannot
        /// see. It can see neither the service nor the task then. A server that answered before may have
        /// moved since.
        /// </summary>
        public bool PortIsHidden
        {
            get
            {
                return !PortIsKnown && !Answers && Service == "" && !HasTask && (Shape == "other" || Shape == "service");
            }
        }

        /// <summary>
        /// Whether an installed copy has nothing registered, which is an install that stopped partway.
        /// </summary>
        public bool SetupIsUnfinished(bool installedCopy, string state)
        {
            return Shape == "none" && installedCopy && state != "running";
        }
    }

    /// <summary>The state an icon shows while a request is pending, and whether the request is settled.</summary>
    public struct Pending
    {
        public string State;
        public bool Settled;
    }

    /// <summary>
    /// Turns what is observed into the state the icon shows: 'running', 'starting', 'stopping', or
    /// 'stopped'. It asks the machine nothing, so a test can walk it through any course of events.
    /// </summary>
    public sealed class TrayState
    {
        /// <summary>
        /// How long a silent port behind a live supervisor still reads as stopping. The supervisor gives
        /// the server ten seconds to drain and then sweeps its children, so a minute covers any restart
        /// or shutdown, and past it the supervisor is retrying a server that will not bind.
        /// </summary>
        public const double StoppingWindowSeconds = 60;

        /// <summary>
        /// How long a request is remembered. A stop that never happened must not leave the icon
        /// claiming a shutdown for the rest of the session.
        /// </summary>
        public const double PendingSeconds = 180;

        /// <summary>How long after boot a stopped service that starts itself may still be waiting.</summary>
        private readonly int delayedStartWindowMs;

        private string pendingIntent = "";
        private DateTime pendingSince = DateTime.MinValue;

        /// <summary>
        /// The last state shown, which is all that tells a server on its way down from one on its way up.
        /// </summary>
        private string lastState = "";

        /// <summary>
        /// Whether this port has ever answered. Until it has, silence proves nothing. An ordinary user
        /// cannot read config.json, so on a machine whose server.port was changed this icon asks 7676 and
        /// hears nothing, and the service manager is the answer to trust there.
        /// </summary>
        private bool portProven;

        /// <summary>
        /// When the port last answered. Silence right after that is a server going down, and silence for
        /// longer than any drain is a supervisor trying to start one.
        /// </summary>
        private DateTime lastAnsweredAt = DateTime.MinValue;

        public TrayState(int delayedStartWindowMs)
        {
            this.delayedStartWindowMs = delayedStartWindowMs;
        }

        /// <summary>
        /// Whether the last answer was starting because the service is waiting out Windows' delayed
        /// start after boot. A start asked for from a menu or a window is starting too, and is not one.
        /// </summary>
        public bool WaitingOutDelayedStart { get; private set; }

        /// <summary>
        /// Whether the app ever answered on the port this icon asks. Until then the port is a guess,
        /// because an ordinary user may not read config.json.
        /// </summary>
        public bool PortAnswered
        {
            get { return portProven; }
        }

        /// <summary>'stop' or 'restart' while this menu's own request is pending, and '' otherwise.</summary>
        public string PendingIntent
        {
            get { return pendingIntent; }
        }

        /// <summary>
        /// Records what the user just asked for, so the icon answers the click rather than the machine,
        /// which has nothing to say about it for some seconds. Clicking Shut down inside the app has the
        /// same gap, and only the port shows that one.
        /// </summary>
        public void Ask(string intent, DateTime now)
        {
            pendingIntent = intent;
            pendingSince = now;
        }

        /// <summary>The state to show for an observation, with a pending request taken into account.</summary>
        public string Show(Observation seen, DateTime now, int uptimeMs)
        {
            string state = Read(seen, now, uptimeMs);
            if (IsPending(now))
            {
                Pending pending = Resolve(state, pendingIntent, (now - pendingSince).TotalSeconds);
                state = pending.State;
                if (pending.Settled)
                {
                    pendingIntent = "";
                }
            }
            lastState = state;
            return state;
        }

        /// <summary>
        /// The state of the machine alone.
        ///
        /// The registered supervisor is the primary answer, because it is what the install is. The port
        /// covers the machines with neither, such as a developer running run-app.ps1 by hand or an
        /// install being repaired, where reporting stopped about an app that serves would make the icon
        /// worse than none.
        /// </summary>
        public string Read(Observation seen, DateTime now, int uptimeMs)
        {
            WaitingOutDelayedStart = false;

            if (seen.Service != "")
            {
                return ReadService(seen, now, uptimeMs);
            }
            if (seen.HasTask && !seen.TaskRuns)
            {
                // Nothing serves, and a task has no delayed start to be generous about.
                return "stopped";
            }
            if (seen.Answers)
            {
                return Answered(now);
            }
            // A task's state is about its action, which is the supervisor. It is alive between a start
            // and the server's first answer, for the whole of an in-app restart, and while it retries a
            // server that will not bind. With no supervisor nothing starts on its own.
            return seen.HasTask ? Transition(now) : "stopped";
        }

        /// <summary>
        /// What a pending request makes of the observed state.
        ///
        /// For fifteen seconds after a stop or a restart it reads stopping, because nothing observable
        /// has changed yet: the Desktop shape's supervisor polls for the intent twice a second and then
        /// gives the server up to ten seconds to drain. After that, observation wins once it settles on
        /// stopped or running.
        ///
        /// A stop that already reads stopped is settled at once. The service manager reports Stopped
        /// within a second of a service stop, and holding stopping past that keeps Start grayed over a
        /// server that is already down. A restart keeps the hold, because it reads stopped on its way
        /// back up.
        /// </summary>
        public static Pending Resolve(string observed, string intent, double ageSeconds)
        {
            Pending pending = new Pending();
            if (intent == "stop" && observed == "stopped")
            {
                pending.State = "stopped";
                pending.Settled = true;
            }
            else if (ageSeconds <= 15)
            {
                pending.State = "stopping";
            }
            else
            {
                pending.State = observed;
                pending.Settled = observed == "stopped" || observed == "running";
            }
            return pending;
        }

        private string ReadService(Observation seen, DateTime now, int uptimeMs)
        {
            switch (seen.Service)
            {
                case "Running":
                    if (seen.Answers)
                    {
                        return Answered(now);
                    }
                    // Only once the port has proved to be this install's. Without this an install whose
                    // server.port is not 7676 sits on stopping for good, and a wrong answer that never
                    // resolves is worse than a coarse one.
                    return portProven ? Transition(now) : "running";
                case "StopPending":
                case "PausePending":
                    // The service manager's own word for it, and the answer whenever it is given, since
                    // a manual Stop-Service passes through here too.
                    return "stopping";
                case "StartPending":
                case "ContinuePending":
                    return "starting";
            }
            // Stopped, set to start itself, and the machine only just booted. Windows holds a delayed
            // service back, and for those two minutes after every reboot, not running is true and reads as
            // a broken install. It does not apply once this icon has seen the app up, or a shutdown inside
            // the window would be reported as a start.
            if (seen.Service == "Stopped" && seen.ServiceStartsItself
                && uptimeMs >= 0 && uptimeMs < delayedStartWindowMs
                && lastState != "running" && lastState != "stopping")
            {
                WaitingOutDelayedStart = true;
                return "starting";
            }
            return "stopped";
        }

        private bool IsPending(DateTime now)
        {
            if (pendingIntent != "" && (now - pendingSince).TotalSeconds > PendingSeconds)
            {
                pendingIntent = "";
            }
            return pendingIntent != "";
        }

        private string Answered(DateTime now)
        {
            portProven = true;
            lastAnsweredAt = now;
            return "running";
        }

        /// <summary>
        /// A live supervisor behind a silent port, on its way down or up.
        ///
        /// Stopping lasts only while the port went quiet recently. Without that bound a server that could
        /// not bind after a restart, such as one whose port another program took, kept the icon on
        /// stopping for good, and stopping disables Start, Restart, and Stop alike.
        /// </summary>
        private string Transition(DateTime now)
        {
            if (IsPending(now))
            {
                return "stopping";
            }
            if ((lastState == "running" || lastState == "stopping")
                && (now - lastAnsweredAt).TotalSeconds < StoppingWindowSeconds)
            {
                return "stopping";
            }
            return "starting";
        }
    }
}
