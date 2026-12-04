using System;
using System.ComponentModel;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security;
using System.ServiceProcess;
using Microsoft.Win32;

namespace Tabularr.Tray
{
    /// <summary>How a request to the service manager ended.</summary>
    internal enum ControlOutcome
    {
        Requested,

        /// <summary>This account holds no grant on the service.</summary>
        Denied,

        Failed
    }

    /// <summary>
    /// The two things that run the server on a machine: a Windows service, or a scheduled task of one
    /// user. service-control.ps1 and app-port.ps1 ask and drive the same two for start-app.ps1, and both
    /// answer by looking at the machine, because an install, an uninstall, or a change of shape can happen
    /// underneath an icon started hours earlier.
    /// </summary>
    internal static class Supervisor
    {
        internal const string ServiceName = "tabularr";
        internal const string TaskName = "Tabularr";

        private const string ServiceKey = @"SYSTEM\CurrentControlSet\Services\" + ServiceName;
        private const int ServiceAutoStart = 2;

        /// <summary>The registration of the scheduled task, whichever account it belongs to.</summary>
        private const string TaskKey =
            @"SOFTWARE\Microsoft\Windows NT\CurrentVersion\Schedule\TaskCache\Tree\" + TaskName;

        private const int ErrorAccessDenied = 5;
        private const int ErrorServiceAlreadyRunning = 1056;
        private const int ErrorServiceCannotAcceptControl = 1061;
        private const int ErrorServiceNotActive = 1062;

        /// <summary>
        /// How long a request may hold up the thread that draws. The service manager answers at once while
        /// the service does, and one that does not answer keeps the caller for a minute.
        /// </summary>
        private const int ControlMilliseconds = 2000;

        /// <summary>TASK_STATE_RUNNING.</summary>
        private const int TaskStateRunning = 4;

        /// <summary>The Task Scheduler's own class, by its id, so nothing is looked up by a name.</summary>
        private static readonly Guid TaskSchedulerClass = new Guid("0F87369F-A4E5-4CFC-BD3E-73E6154572DD");

        /// <summary>
        /// Fills in what runs the server. The service is asked about first, because a machine should
        /// never have both and the service is the one that starts at boot.
        ///
        /// The service manager refuses an account that may not read the service with access denied, and
        /// it refuses an account that may ask it nothing the same way. The registration's key tells the
        /// two apart, because every local account may read it.
        /// </summary>
        internal static void Look(Observation seen)
        {
            Exception failure;
            seen.Service = ServiceStatus(out failure);
            if (seen.Service != "")
            {
                seen.Shape = "service";
                seen.ServiceStartsItself = ServiceStartType() == ServiceAutoStart;
                return;
            }
            if (HasError(failure, ErrorAccessDenied) && ServiceStartType() >= 0)
            {
                seen.Shape = "service";
                seen.ServiceStartsItself = ServiceStartType() == ServiceAutoStart;
            }

            WithTask(delegate(object task)
            {
                seen.HasTask = true;
                seen.TaskRuns = Convert.ToInt32(Get(task, "State")) == TaskStateRunning;
                if (seen.Shape == "none")
                {
                    seen.Shape = "desktop";
                }
            });
            if (seen.Shape == "none" && KeyIsRefused(TaskKey))
            {
                seen.Shape = "other";
            }
        }

        /// <summary>
        /// Whether a key of the machine's registry is there and refused to this account. Windows shows a
        /// scheduled task to the account it runs as and to administrators, and answers any other account
        /// as if there were none. Its registration is refused to such an account where there is one.
        /// </summary>
        internal static bool KeyIsRefused(string path)
        {
            try
            {
                using (Registry.LocalMachine.OpenSubKey(path))
                {
                    return false;
                }
            }
            catch (SecurityException)
            {
                return true;
            }
            catch (Exception)
            {
                return false;
            }
        }

        /// <summary>The service's status by its .NET name, or '' with the reason there is none.</summary>
        internal static string ServiceStatus(out Exception failure)
        {
            failure = null;
            try
            {
                using (ServiceController controller = new ServiceController(ServiceName))
                {
                    return controller.Status.ToString();
                }
            }
            catch (Exception refused)
            {
                failure = refused;
                return "";
            }
        }

        /// <summary>
        /// Asks the service to start or stop, and returns without waiting for it to get there. A request
        /// the service manager has not answered soon counts as requested, and goes on without the caller.
        ///
        /// Setup grants the user who installs Tabularr the right to start, stop, and query the service,
        /// so for that user this succeeds with no prompt. docs/DESKTOP.md "Service control" says who holds
        /// the grant. A service already in the state asked for counts as requested.
        /// </summary>
        internal static ControlOutcome Control(bool start, out string message)
        {
            Exception failure = Patience.Within<Exception>(ControlMilliseconds, null, delegate
            {
                try
                {
                    using (ServiceController controller = new ServiceController(ServiceName))
                    {
                        if (start)
                        {
                            controller.Start();
                        }
                        else
                        {
                            controller.Stop();
                        }
                    }
                    return null;
                }
                catch (Exception refused)
                {
                    return refused;
                }
            });
            message = failure == null ? "" : failure.Message;
            if (failure == null)
            {
                return ControlOutcome.Requested;
            }
            Exception unread;
            return Outcome(start, failure, ServiceStatus(out unread));
        }

        /// <summary>
        /// What a refused request comes to. One for where the service is already, or is on its way to, is
        /// as good as made. A service that is stopping refuses another stop with error 1061.
        /// </summary>
        internal static ControlOutcome Outcome(bool start, Exception failure, string status)
        {
            if (HasError(failure, ErrorAccessDenied))
            {
                return ControlOutcome.Denied;
            }
            if (HasError(failure, start ? ErrorServiceAlreadyRunning : ErrorServiceNotActive)
                || (!start && status == "StopPending" && HasError(failure, ErrorServiceCannotAcceptControl)))
            {
                return ControlOutcome.Requested;
            }
            return ControlOutcome.Failed;
        }

        /// <summary>Starts the scheduled task, which is this user's own, so nothing prompts.</summary>
        internal static void StartTask()
        {
            bool found = WithTask(delegate(object task)
            {
                Release(Call(task, "Run", new object[] { null }));
            });
            if (!found)
            {
                throw new InvalidOperationException("there is no scheduled task");
            }
        }

        /// <summary>
        /// The Start value of the service's registration, or -1 with none. The right to query the service
        /// does not cover its configuration, and every local account may read the key.
        /// </summary>
        private static int ServiceStartType()
        {
            try
            {
                using (RegistryKey key = Registry.LocalMachine.OpenSubKey(ServiceKey))
                {
                    return key == null ? -1 : Convert.ToInt32(key.GetValue("Start", 0));
                }
            }
            catch (Exception)
            {
                return -1;
            }
        }

        private static bool HasError(Exception failure, int code)
        {
            for (Exception current = failure; current != null; current = current.InnerException)
            {
                Win32Exception native = current as Win32Exception;
                if (native != null && native.NativeErrorCode == code)
                {
                    return true;
                }
            }
            return false;
        }

        /// <summary>
        /// Runs an action on the registered task, and says whether there is one. A task this account may
        /// not read is none, as Get-ScheduledTask answers.
        /// </summary>
        private static bool WithTask(Action<object> action)
        {
            object service = null;
            object folder = null;
            object task = null;
            try
            {
                try
                {
                    service = Activator.CreateInstance(Type.GetTypeFromCLSID(TaskSchedulerClass, true));
                    Call(service, "Connect", new object[0]);
                    folder = Call(service, "GetFolder", new object[] { @"\" });
                    task = Call(folder, "GetTask", new object[] { TaskName });
                }
                catch (Exception)
                {
                    return false;
                }
                action(task);
                return true;
            }
            finally
            {
                Release(task);
                Release(folder);
                Release(service);
            }
        }

        private static object Call(object target, string name, object[] arguments)
        {
            try
            {
                return target.GetType().InvokeMember(name, BindingFlags.InvokeMethod, null, target, arguments);
            }
            catch (TargetInvocationException failure)
            {
                throw failure.InnerException ?? failure;
            }
        }

        private static object Get(object target, string name)
        {
            return target.GetType().InvokeMember(name, BindingFlags.GetProperty, null, target, null);
        }

        private static void Release(object reference)
        {
            if (reference != null)
            {
                Marshal.ReleaseComObject(reference);
            }
        }
    }
}
