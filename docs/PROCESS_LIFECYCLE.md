---
covers:
  - src/Core/Lifecycle
  - src/Core/Diagnostics/AppMemorySnapshot.php
  - src/Core/Diagnostics/FreedHeap.php
  - src/Core/Diagnostics/LibcMallocTrimmer.php
  - src/Core/Diagnostics/MemoryReclaimer.php
  - src/Core/Diagnostics/MemoryReclaimResult.php
  - src/Core/Diagnostics/WorkerActivity.php
  - src/Core/Diagnostics/PortListenerTable.php
  - src/Core/Process/DetachedProcess.php
  - src/Core/Process/NonInheritingSpawn.php
  - src/Core/Process/ServerProcess.php
  - src/Core/Background/RunnerLaunchRecord.php
  - src/Scheduling/IdleMemoryReleaser.php
  - src/Tasks/Execution/WorkerMemoryLimit.php
  - deploy/run-app.sh
  - deploy/run-app.ps1
  - deploy/docker/entrypoint.sh
  - deploy/windows/stop-service.ps1
  - deploy/windows/app-processes.ps1
  - setting:memory.auto_release_enabled
  - setting:memory.auto_release_idle_minutes
---

# Process lifecycle

The app never stops or restarts itself. It writes what it wants into a file, and the
supervisor that launched it carries it out. This document is the contract between the two,
the memory behavior of the long-lived processes, and the reference for anyone writing or
changing a supervisor.

The contract is small, because four launchers implement it: the systemd unit, the container
entrypoint, the Windows service and logon task, and the development wrapper.

## The contract

1. The app writes a one-line intent file:

   ```
   <data root>/runtime/power-intent
   ```

   Line 1 is `restart` or `shutdown`. Line 2 is an ISO-8601 timestamp for a person reading
   the file after something went wrong, and consumers ignore it.

   Three programs write this file and one reads it. The writers are
   `App\Core\Lifecycle\PowerIntentFile` in PHP, when the page asks, the desktop shell's
   `Endpoint::request_shutdown` in Rust, when the page cannot be asked, and the Windows
   tray's `AppFiles.WritePowerIntent` in C#, from its Stop and Restart items. All three
   write a temporary file in the same directory and rename it into place, because the
   supervisor polls every 500 ms and must not see a half-written file. The supervisor is the
   only reader and the file's only owner. On Windows a rename holds the file open
   with delete access for a moment after the new name is there, so `run-app.ps1` shares
   deletion when it reads one. A file it still cannot read stays for the next poll.

2. A supervisor launches the server and owns that file's lifecycle. It:
   - provisions the data root and renders the Caddyfile from `config.json` before each launch,
     so a restart starts the server on the web server's settings as they are saved now,
   - deletes any leftover intent file before each launch,
   - starts the server,
   - polls for the intent file, and watches for the server exiting on its own,
   - on seeing one, reads line 1, deletes the file, and stops the server,
   - then relaunches on `restart` or exits on `shutdown`.

   Before a relaunch it also checks whether a shutdown arrived while nothing was running.
   The poll watches only while the server is alive, so a request landing between launches
   would otherwise be deleted unread by the pre-launch cleanup. That gap is widest during the
   backoff after a server died on its own, which is when a user is most likely to reach for
   a hard stop. The check is skipped on the first launch, because something just started the
   supervisor deliberately and that outranks a file written before it existed. It accepts
   intents written in the last 120 seconds, measured by the file's modification time rather
   than by line 2, so no writer needs a shared timestamp parser.

3. The supervisor advertises itself by exporting `APP_LIFECYCLE_SUPERVISED=1` into the
   server's environment before launching it. Without it the app renders the power items as
   unavailable and both endpoints answer `409`.

4. On a shutdown, and only on a shutdown, the supervisor writes
   `<data root>/runtime/shutdown-intent`, one line holding an ISO-8601 UTC timestamp,
   immediately before exiting 0.

   The intent file is consumed the moment it is read, which is right for an instruction. A
   container platform can bring the process back afterwards, and then the instruction has
   been obeyed and its effect undone. The record survives that. Only the container
   entrypoint reads it. On systemd it is written, never read, and cleared on the next start.

5. Before it stops the server for a stop signal or a power intent, the supervisor writes
   `<data root>/runtime/stop-requested`, one line holding an ISO-8601 UTC timestamp, which bash
   4.2 and newer write from their own clock, because systemd's control-group kill also ends a
   process the supervisor starts while systemd sends the signal, and a `date` ended that way left
   the file empty, so the runs a package update stopped read as crashed. The
   app's orphan sweep reads it through `App\Core\Lifecycle\StopRecord`. A task whose worker
   is gone and that started at or before that time ends `canceled`, with "The task stopped
   when the app was stopped. Run it again to finish it.", rather than failing as a crash.
   A Windows service stop ends the supervisor from outside, so WinSW's stop hook,
   `deploy/windows/stop-service.ps1`, writes the record first, asks the task workers to write what
   they hold, and then ends the supervisor's tree. "Stopping the Windows service" below has the
   rest of it.

Everything platform-specific, such as signals, service managers, and container PID 1, lives
in the supervisor.

### Stopping on Windows

Ending the scheduled task is not a stop. `run-app.ps1` is launched detached, so
`Stop-ScheduledTask` and `schtasks /End` return the task to `Ready` while the supervisor and
FrankenPHP keep serving. The surviving supervisor reads the death of its server as a crash
and starts a new one about five seconds later. Anything that means to stop the app writes
`shutdown` to the intent file, and the task returns to `Ready` on its own once the
supervisor exits.

The uninstaller is the exception. `stop-install-processes.ps1` sweeps by full image path,
because it must reach what a graceful stop would not. It ends the supervisor first, matched
on the `run-app.ps1` path inside a `powershell.exe` command line, because the supervisor has
no image of its own. Ending the server first lets the supervisor relaunch it, and the new
server then holds the DLLs the installer is replacing, which stopped an upgrade with
`DeleteFile failed; code 5`. The sweep re-reads the process list after each round, because a
process it ends can start another before it dies.

#### Stopping the Windows service

WinSW runs `stop-service.ps1` for a stop, kills nothing itself, and reports the service as
stopped once both the supervisor and the script have ended. The script:

1. Writes the stop record.
2. Asks each task worker of this install to write the results its run holds and end, as SIGTERM
   asks one on Linux, with a Ctrl+Break of the hidden console the worker runs in, which
   `bin/windows/console-stop.php` sends, run by the worker's own program with the install's
   `php.ini`. It waits up to 5 s for the workers it asked, and a worker that was not asked or did
   not end is ended in the next steps. TASK_ENGINE.md "Job states" says how the worker takes it.
3. Ends the processes the wrapper started, the whole tree, each after its children, and reads the
   tree again until nothing in it is left. A process is ended through a handle, and only while it
   is the one that was listed. With WMI stopped, or with no answer from it in 10 s, the list comes
   from the process API, and WMI is not asked again for a minute. With no list at all, the
   supervisor `supervisor.lock` names ends, and every process that runs a program in this
   install's `runtime` folder.
4. Ends this install's detached processes, which have no parent left, by the script path on their
   command line.
5. Removes `startup-issue.txt`, as `run-app.sh` does at a stop. A report another account holds
   open cannot be removed, so the `served` marker tells every reader to ignore it. A supervisor
   that refused to start writes `runtime/refused-start` before it asks for its own stop, and that
   report stays, because it is why the service is down.
6. Waits up to 10 s until `tabularr.out.log` and `tabularr.err.log` are closed. WinSW closes them
   once no process holds the supervisor's output. A WinSW that starts while its predecessor still
   has one open crashes after it has started its supervisor.

#### One supervisor per install

`run-app.ps1` holds `runtime/supervisor.lock` for as long as an installed app's supervisor runs.
WinSW can end and leave its supervisor running, and Task Scheduler ends a task and leaves one too.
A second supervisor gives the first 10 s to leave and then ends it, before any sweep, so the two
never clear each other's server and task workers. Several that wait at once end each other one by
one, each 10 s after it took the lock, until the last one holds it. The lock names the holder's process ID and start
time, and a process that is not that one is left alone. A development run takes no lock, because
several share one data root.

## Runtime files

The supervisor and the app exchange process state through files under the data root.

| File | Owner | Purpose |
|---|---|---|
| `runtime/power-intent` | The app, the desktop shell, and the Windows tray | Requests `restart` or `shutdown`. The supervisor consumes it. |
| `runtime/shutdown-intent` | The supervisor | Records a completed shutdown for a container restart policy. |
| `runtime/stop-requested` | The supervisor, and the Windows service's stop hook | Records when the server was last stopped on request, so the orphan sweep tells a stopped task from a crashed one. |
| `runtime/refused-start` | The Windows supervisor | Written when it refuses a start, so the service's stop hook keeps the reason in `startup-issue.txt`. The hook and the next start remove it. |
| `runtime/supervisor.lock` | The Windows supervisor | Held open for as long as it runs, with its process ID and start time, so an install has one supervisor. |
| `runtime/admin.sock` | The server | Caddy's admin endpoint. The socket has mode 0600 and takes the runtime folder's access, so only the server's account and administrators can stop the server or load a configuration into it. The supervisor stops the server through it with `frankenphp stop --config`. A data root whose socket path would pass 103 bytes renders `admin off`, and a stop then ends the process. |
| `runtime/startup/startup-issue.txt` | The Windows installer and supervisor | Carries the current startup diagnosis. Setup lets the local Users group read the `startup` folder and what it holds, while the rest of the data root stays private, so the report needs no entry of its own. Launchers accept it only when its modification time follows their start request. |
| `/run/tabularr/startup-issue.txt` | `run-app.sh` under systemd | The same for the Linux window, outside the data root, where every account may read it. It holds the port report and the supervisor's own sentences alone. It is removed once the server listens, so its presence says the server is not up. |
| `runtime/startup/served` | The Windows supervisor | Marks when the server last bound its port alone. Every reader ignores a startup report older than it, because any local account may hold the report open, and a report held open can be neither replaced nor removed. A marker held open too gets its time through a handle that changes attributes alone, which no sharing mode refuses. |
| `runtime/database-compaction.lock` | Optimize Databases | Locked while it compacts a database, so every other process waits. See [DATABASE.md](DATABASE.md#while-a-database-is-compacted). |
| `runtime/in-place-edit.lock` | A run that edits a person's own MKV where it stands | Locked while the edit runs and while a failed one is put back, so Cancel and the Windows service's stop hook give the worker up to a minute rather than end it in the middle. |
| `runtime/held-calls/` | The server and the background runner | The webhooks that arrived while Tabularr could take none, until they are taken up, and `room`, which keeps 2 MB of the disk for those that arrive while it is full. See [API.md](API.md#calls-that-arrive-while-tabularr-can-take-none). |

## Stored processes

A pid that is stored and read later is kept with its start mark, as `ProcessIdentity`. Pids
repeat after a reboot, after a container restart, where every start begins a fresh pid
namespace, on another machine after a restore, and within minutes on Windows. A pid alone
would let the app wait on, or signal, a program that took the number since.

`ProcessUtils::startMarkOf()` reads the mark without starting a program: the start in clock
ticks from `/proc` with the boot's ID on Linux, and the creation time from kernel32 on Windows.
`ProcessUtils::startMarkBySpawning()` reads it where that cannot, with `ps` on macOS and
PowerShell on Windows without kernel32, as `php -S` under `ffi.enable=preload`. PowerShell
prints the same FILETIME kernel32 gives, so both readers agree.

`ProcessIdentity::presence()` gives one of three answers.

| Answer | When | What the app may do |
|---|---|---|
| Running | The pid runs with the stored mark | Signal it, and let its work hold files and paths |
| Gone | No process has the pid, or one with another mark has it | End its work at once, and take over what it held |
| Unconfirmed | The pid runs, and its mark is unreadable now or was never stored | Neither. A caller bounds it by time |

A signal goes only to a process read as Running with every probe. An unconfirmed one is never
signaled, because it may be another account's or another program's.

| Stored where | Read by | Rule |
|---|---|---|
| `jobs.worker_pid` and `jobs.worker_start_mark` | The stale-run sweep, the bulk status override, Cancel, `JobDeadlineDuty`, file claims, path locks, the task log panel | A gone worker's run ends at once. An unconfirmed one keeps its run while the run writes to its row, for `UNCONFIRMED_WORKER_QUIET_SECONDS`, an hour by default. TASK_ENGINE.md "A worker another process has the pid of" |
| `job_path_locks.worker_pid` | Nothing decides on it | A lock is judged by its job's worker, through the join |
| `process_leases.server_pid` and `server_start_mark` | The background runner and its supervisor | "A runner belongs to one server" below |
| `runtime/runner-launch.json` | The background runner's supervisor | [A runner that ends while it starts](#a-runner-that-ends-while-it-starts) |
| A session's `.hls.lock`, `pid:` and `start:` lines | Playback, the HLS duty, the session sweep, Stop | A lock whose ffmpeg is gone reads as no pid. A lock without a mark still names its pid, and is never signaled |
| `runtime/supervisor.lock` | The Windows supervisor and its stop hook | Pid and start time, compared by `stop-service.ps1` |
| `runtime.temp_files.pid`, scratch folder names | The temp sweeps | A live pid keeps a file. A reused pid keeps it longer, and deletes nothing |
| `runtime.notification_deliveries.claimed_pid` | Nothing decides on it | A claim expires by its time |

The stale-run sweep on a web request reads marks without starting a program, and asks again
with `ps` on macOS before an unconfirmed quiet run ends. The runner's sweep reads with every
probe. Over 1,000 running jobs on Windows with FFI the sweep took 12 ms against 3 to 6 ms
before, measured on 2026-11-25.

## Why the app cannot restart itself

| Approach | Why it fails |
|---|---|
| Calling `exit()` or choosing an exit code | PHP is embedded in the server process, so a request handler does not own the process's exit. Under `php -S` on PHP 8.5.7, `exit(0)` in a request ended the request and the same pid served the next one. |
| Calling `systemctl restart` from PHP | It needs sudo, is systemd-specific, and means nothing in a container or beside a bare executable. |

The intent file is what every launcher can implement, which is why it is the contract.

## `APP_LIFECYCLE_SUPERVISED` is a process environment variable

It is never declared with a Caddyfile `env` directive. Caddy's `env` populates the request
environment, so `getenv()` returns nothing until a request has arrived, and a boot-time gate
on such a variable stays shut. `App\Core\Diagnostics\FrankenPhpRuntime` has the full account.

Set it the way the supervisor's own shell sets it: `export`, systemd `Environment=`, Docker
`ENV`, or the launcher's process environment. The supervisor is the only authority, because
it is the process that carries the intent out.

## Nothing in the app deletes the intent file

The supervisor clears the intent file before launch and consumes it after the stop. The app
only writes it.

An app-side cleanup at boot would race a live request. FrankenPHP worker mode is one process
running several PHP threads, and those threads reach their first request lazily, so a thread
booting after someone clicked Restart would delete the intent already written. The
supervisor would then stop the server, find no instruction, and treat that as a shutdown. The
pre-launch cleanup covers the only stale case, a power cut between the write and the read,
with no race.

## Staying down in a container

A container is the one shape where a supervisor exiting 0 is not the end, because the
platform decides what happens next. On a NAS it has to start the container at boot, or the
app never returns from a reboot. On OpenMediaVault and TrueNAS SCALE with
`restart: on-failure`, a container that had exited stayed down through a host reboot, and
neither appliance has an autostart of its own.

The reference deployment therefore uses `restart: unless-stopped`, and the promise to stay
down moves into the entrypoint.

| Step | What happens |
|---|---|
| The app | Writes `shutdown` to `runtime/power-intent` |
| The supervisor | Stops the server, writes `runtime/shutdown-intent`, and exits 0 |
| The platform | Starts the container again, as its policy says |
| The entrypoint | Finds the record, deletes it, and parks with one log line and the port closed |
| The next start | Finds no record and boots normally |

- The record is consumed once. It is deleted before the park, so whatever starts the
  container next boots the app, whether a UI start, a redeploy, or a host reboot.
- The entrypoint parks rather than exits, because an exit hands the container back to the
  restart policy and turns a shutdown into a restart loop. The park is `entrypoint.sh parked
  shutdown`, and the healthcheck reads those arguments.

The entrypoint parks only when `TABULARR_STAY_DOWN` is set, which
`deploy/docker/compose.yaml` sets beside the `restart:` policy that needs it. The Podman
quadlet does not set it, because `Restart=on-failure` already leaves an exited container
down and systemd `enable` starts it at boot. `ContainerShapeConsistencyTest` enforces the
pair, because a policy without the flag breaks Shut Down and a flag without the policy
leaves the app down after a reboot.

### The container's health

The health says whether the app serves, so a container that is up and serves nothing is
unhealthy, whether its start was refused, it was shut down from its menu, or it waits for a
person.

| State | Health | From |
|---|---|---|
| The app answers, or runs a migration | `healthy` | The first check, 1 s after the start on Docker 25 and later |
| A slow start | `starting`, then `healthy` once it answers | The first check, which waits for it |
| A refused start, parked | `unhealthy` | The first check, 1 s after the start |
| Shut down from its menu, parked | `unhealthy` | The next check, within 30 s |
| Waiting for a person | `unhealthy` | The next check, within 30 s |
| No answer | `unhealthy` | 75 s after the check that began to ask |

- A refused start reads the same whatever it was refused for, because the park is a process and
  needs no writable folder. Containers that share a PID namespace, as with `pid: host`, see each
  other's parks.
- `--retries=1`, and the check itself asks for 75 s before silence counts. Three failures 30 s
  apart could not tell a refused start from a slow one, and left both at `starting` for 80 s.
- `--start-period=1s`, because Docker does not count a failure of a check that began inside the
  start period. With 10 s the first check did, and a held port read `starting` for 155 s.
- Before Docker 25 and in Podman, the first check is 30 s after the start.
- A restart policy looks only at containers that stop, so an unhealthy one is left alone, and
  Compose and Portainer only show it. Swarm replaces an unhealthy task and autoheal restarts an
  unhealthy container, so under either one a shutdown from the menu lasts until it acts, and
  the next start boots normally.

## What the browser sees

The endpoint's `200` means the intent is recorded, not that the app has stopped. The overlay
shown after a restart therefore polls `/api/health` and reloads only on proof that the app
was replaced, because reloading on the first success would reload into the old process. A
503 whose body names the app counts as an answer, because that is the app waiting for a
person at its gate, and the reload shows the page that says why. After about 2 minutes with
no proof, the overlay asks the user to check the server log.

It accepts two proofs, and neither covers the other.

- The launch ID changed. Each supervisor mints a value per launch and exports it as
  `APP_LAUNCH_ID` immediately before starting the server, inside its supervise loop.
  `/api/health` reports it as `launch`, and `<body data-launch-id>` carries the ID of the
  launch that served the page. `App\Core\Lifecycle\LaunchId` is the single reader, and a
  missing ID is `''`. Only the supervisor can mint it, because the app's own pid or start
  time differs per FrankenPHP thread and would read as a restart between two polls.
- The app went down and came back. This is the only proof when nothing supervises, because
  `php -S` exports no ID. It is a sampling race, since a poll once a second cannot see a
  restart faster than that, which is why the ID exists. A missing ID is not a changed ID, so
  both sides must be non-empty to count.

## Satellite processes

The background runner and the task workers are detached processes rather than children of
the web server. The mediainfo processes a scan reads files with are children of the scan.

- On a restart under `run-app.sh` the task workers keep running, so a task in flight is not
  interrupted. Under `run-app.ps1` the restart ends them, and the Restart dialog says so. The
  background runner belongs to the server that launched it and ends
  with it, as [A runner belongs to one server](#a-runner-belongs-to-one-server) describes, and
  the relaunched server starts its own.
- On a shutdown under systemd the unit going down ends the whole cgroup. Only a manual launch
  leaves them running.
- In a container a stop signal first reaches `run-app.sh`, which stops the background runner, its
  folder watcher, and the task workers with their groups, waits up to `APP_LIFECYCLE_STOP_TIMEOUT`
  for them, and only then stops the server, because everything left when the server exits is
  killed with the container and leaves a WAL file beside each database it held open. The image
  has no `ps`, so `run-app.sh` reads each process's group and command line from `/proc`.
- A `systemctl restart`, an apt upgrade, and an applied update also end the cgroup, and the
  relaunched server boots within seconds, while the dead runner's heartbeat is still inside
  `BACKGROUND_STALE_SECONDS`. `BackgroundSupervisor` therefore treats a lease whose holder
  pid is not running on this host as stale, and takes it with
  `ProcessLeaseRepository::takeOver()`, a compare-and-swap on the row it read.
- On a Mac the runner shares the launchd job's process group, which
  `run-app.sh` leads, and a launchd stop ends the group. A task worker leads a group of its
  own, so a cancel reaches its children, and launchd never signals it. `run-app.sh` therefore
  stops every task worker whose script is in its program folder, with its whole group, at a
  launchd stop, a shutdown, and an unrecognized intent, and keeps it through a restart.
- A `brew upgrade` keeps the job, because `run-app.sh` hands over to the new version in the
  same process. It stops the rest of its group and the task workers first, or the old runner
  keeps its lease and a task runs the removed version's code until a class it had not loaded
  fails it.

- A background runner that stops on its own, at its memory limit or killed, is started again
  by the server it belongs to, which `BackgroundSupervisor` asks when the server boots and on
  each request. So that this needs no open page, `run-app.sh` and `run-app.ps1` ask the server
  for `/api/health` once a minute while it serves, and a dead runner is back within about two
  minutes on every shape: a Linux service, macOS, a container, the Windows service, and the
  Desktop shape. A container's own health check asks every 30 seconds as well.

### A runner that ends while it starts

The supervisor claims the lease before it starts a runner, and the runner takes the lease over
only after it has booted, so until then the lease names the server's own pid, which runs. So that
a runner that ends before it takes the lease over is noticed, `RunnerLaunchRecord` keeps the last
launch in `runtime/runner-launch.json`: the lease token, the pid and the start mark of the process
that was started, when it started, and how many starts in a row failed before it. Only the process
that won the claim writes the file, and a reader that finds another token in the lease ignores it.

| The launched runner | What the next check does |
|---|---|
| Still runs and has not taken the lease over | Nothing for up to `BACKGROUND_UNRESPONSIVE_SECONDS`, 30 minutes, because it is only slow to start: a large database, a slow disk, or Optimize Databases holding the database. The log says once that it is still starting |
| Ended before it took the lease over, or within `BACKGROUND_START_SECONDS`, 60 seconds, of its launch | Starts another 60 seconds after that launch. Each such start in a row doubles the wait, up to 30 minutes |
| Could not be started at all | The same, and the failure to start it is the error in the log |
| Ended after it had run for longer | Starts another at once |
| Cannot be told apart, as when the file could not be written | Judges the lease by its holder and its heartbeat alone |

The second start in a row that fails logs one warning, which is the one Events row about it. It
quotes the line PHP wrote to `runtime/background/background-runner.log` during that start, such as
a parse error or the memory limit, because a runner that ends before it has booted writes nothing
to Tabularr's own log. A server that starts finds that the server the lease names has ended and
starts its own runner at once, whatever the file says.

On Windows the pid is the runner's own, except under `php -S`, where it is that of the `cmd.exe`
that runs it and ends with it. A host whose probe needs a program, `tasklist`, asks it only about a
launch that is a minute old.

No runner starts while [a database is compacted](DATABASE.md#while-a-database-is-compacted), which
keeps the running one from renewing its lease, nor while
[a package replaces the program](PACKAGING.md#while-a-package-replaces-the-program).

### Liveness of the lease holder

The probe is `ProcessUtils::isAliveWithoutSpawning()`, because the supervisor also runs on
the per-request backstop.

| Host | Probe | Cost | Unknown when |
|---|---|---|---|
| Linux, macOS | `posix_kill($pid, 0)`, with EPERM counted as alive | Microseconds | Never |
| Windows with FFI | kernel32 `OpenProcess` and `GetExitCodeProcess` | About 2 µs | `OpenProcess` fails for a reason other than error 87 |
| Windows without FFI, including `php -S` under `ffi.enable=preload` | None | None | Always |

An unknown answer leaves the heartbeat as the only evidence. `tasklist`, which
`ProcessUtils::isAlive()` falls back to through `ProcessUtils::isAliveByListing()`, costs about
700 ms a call and is never used on this path. Where another caller asks it, it is stopped after
`SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS`, 5 seconds, and a question that gets no
answer, which includes a `tasklist` that ends without printing anything, reads as a process that is alive, because every caller that acts on a process being gone
deletes or takes over something, such as a temporary file or a session, while alive only makes
it wait for a later check, and a caller that signals a process confirms its start mark first. A holder on another host is never probed, and a reused pid reads as alive, which also
falls back to the heartbeat.

### A runner belongs to one server

A background runner ends when the web server that launched it has ended, and a starting
server takes over a lease whose runner belongs to a server that has ended. Exactly one runner
then holds the lease, and it runs the code of a server that is running.

- `BackgroundSupervisor` names its server, `App\Core\Process\ServerProcess`, in the lease's
  `server_pid` and `server_start_mark` and in the runner's environment as
  `BACKGROUND_SERVER_PID` and `BACKGROUND_SERVER_START`.
- The server is the process whose SAPI is `frankenphp` or `cli-server`. Any other process
  belongs to the server its environment names, so a recycled successor and the task workers
  a runner starts keep it. A runner started by hand belongs to no server and never ends on
  its own.
- `ServerProcess::launchKey()` names the server's launch the same way in the server and in its
  runner: the inherited `APP_LAUNCH_ID`, or `pid:` and the server's pid when nothing supervises.
  A file the server's threads write for the runner to read, such as the sightings behind the
  security health rows, is keyed by it. The pid alone repeats after a container restart, where
  the server gets the pid it had before, as measured with Docker 29.1.3.
- The runner checks its server before each pass's duties. When the server has ended it
  releases the lease and exits, so it fires nothing after its server is gone.
- A starting server that reads a fresh lease of a live holder whose server has ended takes
  the lease with `ProcessLeaseRepository::takeOver()`, logs it at info, and launches its own
  runner. The runner it replaced exits at its next pass.
- A live holder that names no server, one started by hand or by a build from before servers
  were recorded, gives way to the same takeover when a server checks. It finds the lease
  lost at its next renewal, within 30 s. A check from a process with no server, such as a
  task worker started from a shell, leaves it in place.
- On Windows the runner a takeover launches writes its output to `NUL` rather than
  `background-runner.log`, because the replaced runner may still hold the log, and Windows
  refuses a second writer while a `cmd.exe` holds a file. Under `php -S` each child writes a
  file of its own, which its `cmd.exe` appends to the log when the child ends, so `NUL` there
  is a precaution. A launch that cannot open the log does the same. Its lines still reach
  `app.log`.

A server has ended when its pid runs no process, or runs one whose start mark differs from
the recorded one. The mark is `ProcessUtils::startMarkOf()`, and on macOS
`ProcessUtils::startMarkBySpawning()`, which no other host needs.

| Host | Start mark | Pid probe in the runner |
|---|---|---|
| Linux | The start in clock ticks from `/proc/<pid>/stat` and the boot's ID | `posix_kill` |
| Windows with FFI | The creation time from kernel32 | `OpenProcess` |
| Windows without FFI, as `php -S` under `ffi.enable=preload` | None from the server, so the runner reads it at its start | `tasklist`, at most once per 30 s |
| macOS | The start `ps -o lstart=` prints, to the second, in UTC and the C locale. A server reads its own once | `posix_kill`, and `ps` for the start at most once per 30 s |

The web side probes the pid without starting a program, so an unknown answer there keeps the
lease. On macOS it starts `ps` to read the start of a holder's live server, and a server in
worker mode reads its own start once per process.

While a migration is pending the server's boot check reads no lease and launches no runner.
`bin/migrate.php` launches it once the migration succeeds, and the server's identity reaches
it through `MigrationRunnerLauncher`, so that runner belongs to the server too. HEALTH.md "Who
migrates" covers the hand-off.

| Shape | What ends the runner when the server dies |
|---|---|
| A systemd unit that stops or restarts | The unit's control group, before this check runs |
| A container that stops | The entrypoint exiting as PID 1 |
| `run-app.ps1`: the Windows service and the Desktop task | `Stop-DetachedChildren`, on a restart, a shutdown, and a crash |
| A `run-app.sh` restart under systemd, launchd, or a container | This check, at the runner's next pass, while the new server's boot takes over the lease |
| Bare `frankenphp run`, `php -S`, and every worktree preview | This check alone |

## The system menu and its endpoints

The topbar's system menu holds Sign Out when sign-in is on, the links Website and Send Feedback,
then Restart and Shut Down. The
desktop shape names the last one Quit. Sign Out is a real form that posts to `/logout` with
its CSRF field, so it works without JavaScript. Without a supervisor, Restart and Shut Down
render disabled and carry no request attributes, so nothing can fire them.

| Route | Method | Notes |
|---|---|---|
| `/ui/system/power/restart` | POST | CSRF-checked, signed in |
| `/ui/system/power/shutdown` | POST | CSRF-checked, signed in |
| `/ui/system/power/quit` | POST | The same, plus a running-task guard, for the desktop shape |

They are POST for the reason `/logout` is. Cookies on this host are not scoped by port, as
SECURITY.md covers, so a GET would be reachable from an `<img>` on any page sharing the jar.
None of them is in `PublicRouteRegistry`, so `AuthGuard` gates them before the router runs.

The responses are `200 {ok:true, action:…}`, `403` for a bad CSRF token, `409` when there is
no supervisor, and `500` when the intent could not be written. The last is a failure,
because a lost restart intent reads to the supervisor as a shutdown.

### `/quit`

`TabularrShell.exe` posts this when the user closes the last window with Keep Running When I
Close the Window turned off. It writes the same `shutdown` intent, because that is the only
word the supervisors know. It refuses first if anything is running, and answers
`409 {ok:false, busy:true, tasks:"Library Scan is"}` so the shell can name the work in a
dialog offering "Quit Anyway", which passes `force=1`, "Keep Running" or
Cancel.

The guard is on this route and not on `/shutdown`, because closing a window is a reflex and
pressing Shut Down behind a confirmation is not. The topbar's Quit in the desktop shape still
posts to `/shutdown`.

It fails closed. A database error answers `409 busy` too, because not knowing whether
anything runs is not knowing that nothing runs. The census is
`App\Tasks\Execution\RunningTaskInspector`, shared with the update-apply task so the two
cannot answer differently. A job that starts between the check and the drain is not covered,
because closing that gap needs a queue-wide pause the engine does not have.

## Supervisors

### `deploy/run-app.sh`

```bash
deploy/run-app.sh <server command...>
```

The POSIX supervisor stops the server with `SIGTERM`, which lets FrankenPHP and Caddy finish
the requests in flight, the one that asked for the restart included. It escalates to
`SIGKILL` after `APP_LIFECYCLE_STOP_TIMEOUT` seconds, 30 by default.

#### An open browser tab and the stop budget

A page open on the app holds a Mercure subscription, which never ends on its own, so Caddy's
graceful shutdown would wait for it. The rendered Caddyfile therefore gives the hub a
`drain_timeout` of `SettingsRegistry::LIVE_UPDATES_DRAIN_MILLISECONDS`, 200 ms: when the server
stops, the hub ends each subscription at a moment of its own within that time, and the browser's
EventSource reconnects to the next server. A reload of the Caddyfile drains none.

A download or a video that is being sent gets longer. FrankenPHP first lets the PHP requests in
flight finish, then Caddy closes its listeners, waits up to the global `grace_period` of
`SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS`, 5 s, and ends the connections still open. It then
writes two lines at error level about the grace period, which say that a connection was cut.

| `systemctl stop` on a Debian 13 guest, FrankenPHP 1.14.2 with Mercure 1.1.9 | Without the drain | With it |
|---|---|---|
| One page open | 5.2 s, 4 error lines | 0.4 s, none |
| One page open and a video playing | 5.1 s, 4 error lines | 5.2 s, the 2 about the grace period |

On Windows 10 with FrankenPHP 1.13.6, whose supervisor stops the server through its admin socket, a stop
with one page open took 5.2 s and wrote 4 error lines without the drain, and 0.4 s and none with it.

| State, FrankenPHP 1.12.6 with Mercure 0.24.2 on Windows | Admin `/stop` to exit |
|---|---|
| No grace period and no drain, one subscriber | Never, killed after 20 s |
| `grace_period 3s`, no drain, three subscribers, and an 8 s PHP request | 10 s, and the request answered |
| `grace_period 3s`, no subscriber | 0.08 s |

In a container the grace period is `SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS_IN_CONTAINER`,
1 s. Docker Desktop 4.101 kills a container that gave `docker stop` no timeout of its own, such as
one from its Run button, about 3 s after the stop signal, and a connection that lasts the whole 5 s
grace, as an open page's did before the hub drained them, made every such stop end with exit code 137
before `run-app.sh` had stopped the rest. Docker Engine
waits 10 s, and `docker stop -t 30` gave the same Docker Desktop container the 30 s it names.

| `docker stop` with a page open, image 18944 | Exit code | Seconds | WAL file left |
|---|---|---|---|
| Docker Desktop 4.101, Run-button container, no task | 0 | 2.4 | No |
| Docker Desktop 4.101, Run-button container, a scan running | 0 | 2.3 | No |
| Docker Engine 29, compose, no task | 0 | 1.5 | No |
| Docker Engine 29, compose, a scan running | 0 | 1.5 | No |

Each stop window fits inside the next one, and `ServerStopBudgetTest` keeps them in order.

| Window | Seconds |
|---|---|
| The Caddyfile's `grace_period` | 5 |
| `run-app.ps1 -GracefulStopMilliseconds` | 10 |
| `run-app.sh`'s `APP_LIFECYCLE_STOP_TIMEOUT` | 30 |
| The unit's `TimeoutStopSec` and compose's `stop_grace_period` | 45 |

A PHP request still running when `run-app.sh` runs out of patience is killed with the server,
so `sending SIGKILL` in the supervisor log means a request outlived 30 s. Before believing a
red shutdown in the install harness, check for established connections with
`ss -tn state established '( sport = :7676 )'`.

#### A server that keeps failing to start

A server that dies before it has listened on its port for `APP_LIFECYCLE_STARTED_SECONDS`, 60 s,
failed to start, however long that took. The supervisor starts it again after `APP_LIFECYCLE_FAILED_START_WAIT`, 5 s, doubling
each time, and after `APP_LIFECYCLE_FAILED_START_LIMIT`, 6, such failures in a row it exits
69, `EX_UNAVAILABLE`. That is 155 s of retrying. A provisioning failure other than a refusal
counts the same way.

The 60 s count from the first time the port is seen listening, and the supervisor looks for it
until then. On Linux and in the container it looks in `/proc/net/tcp` and `tcp6` at each poll.
Those tables name no process, so a listener that is still there once the server has ended was
another program's, and the server had not served. A host without those tables, such as a Mac,
connects to the port at each poll, which reads no file, and the start waited until no program
accepted connections there, so a connection the port accepts is the server's. It does not ask
`lsof`, because `lsof` reads every open file of the account, and a file on a share whose server
has gone silent holds it in the kernel until macOS unmounts the share, ten minutes later. Where
nothing can say, as with a Caddyfile that names no port, the 60 s count from the launch. A schema migration runs beside a server that listens, so it counts as serving.

A port another program holds is waited out and counts toward nothing. Before each launch the
supervisor looks for a listener on the Caddyfile's port in `/proc/net/tcp` and `tcp6`, which costs
one process, and runs `bin/check-port.php` only when there is one. So the port report is the
first thing the journal says, and FrankenPHP's own bind error, a line of JSON, is never printed
above it. A host without those tables, such as a Mac, connects to the port on `127.0.0.1` and
`::1` instead, which `APP_LIFECYCLE_PROBE_ADDRESSES` can change. A Mac lets the server bind the IPv6
wildcard beside a program that holds only the IPv4 one, such as `python3 -m http.server --bind
0.0.0.0`, so without that connection the server started and requests to `127.0.0.1` reached the
other program, measured on macOS 27. It also runs the check after each failed start, which covers a
port taken in between. While the check reports the port held, no server is
launched. The report goes to the journal and to `app.log` once, and to
`runtime/startup/startup-issue.txt`, which the window shows, and under systemd to
`/run/tabularr/startup-issue.txt` for a window whose account cannot open the data root. The check then looks again for
`APP_LIFECYCLE_PORT_CHECK_SECONDS`, 30 s, at a time, answering within a second of the port
freeing, and each look that finds it still held rewrites the startup issue and logs nothing.
While the server's port is config.json's `server.port`, through the Caddyfile the supervisor
renders, it reads that setting twice a second during each look with bash's builtins alone. When it
names another port than the one served and the one it named when the wait began, the look ends,
provisioning and the render run again, and the server starts on the new port within a second of the
edit, as `run-app.ps1` does on Windows. A setting that already differed when the wait began is one
the last start could not use, so it does not end the wait.
A stop signal ends the look, waits for it, and removes the report file it was writing. One
that lands between the start of the look, or of the server, and the line that records its pid
takes the pid from bash's own job list.
The journal names the port again once an hour. Once the port is free the startup issue is
removed and the server starts, with the failure count back at zero. So another account that
holds the port through a restart keeps the Server down only while it holds the port, and the
unit stays `active` meanwhile, with `Waiting for port 7676` on its `Status:` line. A port the check cannot read counts as any other failure.

The retries live here because systemd counts an operator's `systemctl restart` toward a
unit's start limit, and systemd 252 has no `RestartSteps=`. The unit therefore sets
`StartLimitIntervalSec=0` and names 69 in `RestartPreventExitStatus=`, so a restart is never
refused and giving up leaves the unit `failed` with the reason as the journal's last line.

Under systemd the supervisor says what it is doing on the unit's `Status:` line, through
`systemd-notify`, which any account reads with `systemctl status`. On a systemd older than 246,
such as systemd 239 on Rocky 8, `deploy/notify-status.php` sends the line on the bundled PHP
instead. That systemd drops a line whose sender has already ended, and its `systemd-notify` ends as
soon as it has sent the line, while the PHP script stays until systemd has read it. The supervisor
tells the two apart by whether `systemd-notify --help` names `--no-block`, which came with the
wait in systemd 246.

| The line | When |
|---|---|
| `Starting` | From the first moment, and after each wait |
| `Running on port 7676` | Something listens on the port after the launch |
| `Waiting for port 7676, which another program is using` | The port is held |
| `Start 2 of 6 failed; trying again in 10s` | Between failed starts |
| `Not started: 6 starts in a row failed` | It gave up, and the unit is `failed` |
| `Not started: refused for a reason trying again cannot fix` | A refusal, exit 78, and the unit is `failed` |
| `Stopped: the server ended by itself with status 1` | A crash after it had started, which systemd restarts |
| `Stopping`, `Stopped` | A stop signal or an in-app shutdown |

The unit's own state stays `active` through a wait and a retry. The one systemd state that would
tell them apart is `activating`, under which `systemctl start`, a package install, and the boot
wait until the server is up. A held port can stay held for days.

A server that listened for longer and then died exits the supervisor with the server's status.
Restart on a crash is then the service manager's job, and `Restart=on-failure` starts the
unit again 10 s later.

#### A failed Caddyfile render

The supervisor renders the Caddyfile before every launch: the first, each restart from the power
menu, each start after one that failed, and each start after a wait for a held port. A setting
whose text says it takes effect when Tabularr restarts, such as Web Workers or PHP Threads, is a
line of that file, so the restart is what applies it. In a container the entrypoint has just
provisioned and rendered before the first launch, and says so with `APP_LIFECYCLE_PROVISIONED`, so
the supervisor skips that launch's pass and makes every later one. When the render fails, it
starts on the previous rendered Caddyfile only if every `root` in that file is this install's
`web/` folder. A `root` that is a placeholder, as the file hand-off's
`{resp.header.X-Tabularr-File-Root}` is, names no folder and is passed over. Otherwise it exits 78 with a message naming both folders and the render's
error. A data root copied from another install carries that install's Caddyfile, and starting
on it would serve the other install's code against this data root. `run-app.ps1` follows the
same rule and shows the message as the startup issue.

#### A refused start

A start the app refuses stays stopped on every shape, with the reason logged once. A refusal
is something a restart cannot fix: a data root `provision.php` refuses, a render with no
Caddyfile of this install to fall back on, a container's data root it cannot use, or on Windows a
bundled runtime that is missing, that Windows cannot load, or that lacks an extension file its
php.ini loads. A start
that fails for another reason, such as a port still held, is retried.

| Shape | A refusal | Why it stays down |
|---|---|---|
| systemd unit | `run-app.sh` exits 78 | The unit names 69 and 78 in `RestartPreventExitStatus=` |
| Podman quadlet | The entrypoint exits 78 | The quadlet names 69 and 78 in `RestartPreventExitStatus=` |
| Docker with `TABULARR_STAY_DOWN` | The entrypoint parks after its FATAL lines | `unless-stopped` restarts an exited container whatever its status, so it does not exit |
| Docker without it | The entrypoint exits 78 | A policy that restarts on any failure retries it, so set the flag with such a policy |
| Windows service | `run-app.ps1` asks the service manager to stop the service | WinSW 2 restarts every exit other than 0, has no `RestartPreventExitStatus=`, and reports a 0 exit as a stop only with full access to the service manager |
| Windows desktop shape | `run-app.ps1` exits 78 | Task Scheduler does not restart the action |
| macOS launch agent | `run-app.sh` unloads the agent and exits 0, because the agent sets `APP_LIFECYCLE_STAY_DOWN_EXIT=0` | launchd's `KeepAlive` with `SuccessfulExit` false restarts every exit but 0 and has no list of statuses to spare. A loaded, stopped job makes `launchctl bootstrap` fail with status 5, so the unload lets a start load it again |

The entrypoint refuses every failure before it starts the supervisor, provisioning and the
render included, because each reads only the image, the volume, and the environment. On
Windows the reason is also the startup issue the tray and the installer show.

A Windows service on an account that is not an administrator lacks the access WinSW 2 asks
for when it reports a 0 exit, so an in-app Shut Down would leave the service Running with
nothing in it. `install-service.ps1` therefore grants the service's own account the right to
stop the service.

### `deploy/run-app.ps1`

```powershell
deploy\run-app.ps1 -Port 8899 -DataDir <main checkout>\data
```

In a worktree, `-DataDir` points at the main checkout's data root. Otherwise the app
resolves `<worktree>/data`, creates its own empty database on first boot, and a UI check runs
against zero rows while looking like the real library.

The script defaults to the built-in development server and follows the same file protocol.
Before a launch it runs `bin/check-port.php`, so a port already taken is reported with the
port, the pid, the process, and what to do. It runs when the listener table shows something on
the web or admin port, and before the launch that follows a failed start, because a socket that
is bound and not listening shows only in the checker's `netstat -q` read. That read lists every
socket on the machine and takes seconds a port on a busy one, so a clean start skips it. It
enumerates listeners rather than probing a bind, because on Windows PHP binds a port that is
demonstrably held. A listener table that cannot be read is logged as a check that could not
complete, never as a free port, and the launch goes ahead. See
`App\Core\Diagnostics\PortListenerTable`.

A held port is waited out, as `run-app.sh` waits it out, and is not counted toward the five
starts below. No server is launched while it is held. The report goes to the log and `app.log`
once and to `runtime/startup/startup-issue.txt`, with a last line that says the Server starts by
itself, and the tray and the window show it. The supervisor reads the listener table every half
second, so it starts the server within a few seconds of a listener letting go. It writes the
report again every 5 s, because a window reads only a report newer than its own start, and runs
the whole check every 30 s, which names a new holder. It reads `server.port` in `config.json`
every second, and when a person changes it during the wait, as the report tells them to, the wait
ends at once and the loop renders and starts on the new port. A `server.port` that already
differed when the wait began is one the last start could not use, so it does not end the wait,
which would only repeat that start. A socket that is bound and not listening shows only in the whole check, which then
runs every 5 s. Such a socket does not refuse every bind, so the script binds the server's own
addresses as the server does, without listening, every half second. Where Windows allows that
bind, the socket holds nothing: no wait begins, a wait in progress ends, and a crash counts as
any other. Where Windows refuses it, the server is started beside the socket after 5 minutes all
the same, uncounted, and waits again if it could not bind. The log names the port again once an
hour. A shutdown asked for during the wait ends the supervisor within a second, and a service stop
removes the report.
Once the port is free, the failure count is back at zero and the loop starts over, so the
Caddyfile is rendered again before the launch. The wait asks nothing of WMI.

The server does not share its port. Windows lets another account listen on 127.0.0.1 or `[::1]`
on the port while the server is down, and then lets the server bind every address beside it,
and a request to 127.0.0.1 reaches the more specific listener. So once the port listens, the
script reads its listeners, and a listener of any other process stops the server, with the
other program named in the tray, and the port is then waited out as any held port. Linux refuses
such a bind itself, so `run-app.sh` needs no check of its own.

The listeners are read through `Get-NetTCPConnection`, which asks WMI. When WMI cannot
answer, or lists nothing while the port listens, the script reads `netstat -ano` instead,
which needs no WMI. When neither lists the listeners, nothing shows whether another program
shares the port, so the script stops the server, the startup issue says that Windows did not
list them, and the stop counts as a failed start.

Two things start this script on a packaged Windows install, and the protocol is the same
under both. One is the `tabularr` service under WinSW. The other is a per-user logon task,
registered when the install is set to run at logon so the app can see that session's mapped
drives, which NETWORK_STORAGE.md explains. The task adds `-LogFile` and `-HideConsole`,
because nothing captures the script's output in that mode, and `-InstallShape`, which the app
reads back through `App\Core\Lifecycle\InstallShape`.

Restart on a crash on Windows lives in this script. The logon task's `<RestartOnFailure>` does
not fire when the action exits non-zero: a probe task whose action was `cmd /c exit 1`, at
Interval `PT1M` and Count 3, produced zero restarts in eight minutes. The supervisor relaunches
a server that died on its own, up to five consecutive failures to start with 5 s between
attempts, and then exits with the server's status, so WinSW's `<onfailure>` or a person reading
`tabularr.out.log` takes over. A server that dies before it has listened on its port for 60 s failed
to start, however long that took, because on a busy PC a start can take more than a minute to fail.
After each such failure the script runs the port check, and a port it finds held is waited out
instead of counted. A server that listened for longer has shown it can start, so its death resets
the count, and so does a restart it was asked for, as in `run-app.sh`.

The sweeps of the detached children and of a server left from an earlier run read the
processes' command lines through WMI. With WMI stopped, or with no answer from it in 10 s, they
read them through the process API instead, which needs no WMI, so a restart still ends the old
background runner. `app-processes.ps1` ends a process tree itself, because `taskkill` needs WMI too
and goes by the process ID alone.

#### Listening sockets and detached workers

`php -S` has no graceful stop, so the Windows supervisor force-kills it. On Windows a child of
`php -S` inherits the listening socket, because `proc_open()` calls `CreateProcessW` with
`bInheritHandles = TRUE`. It must, because that flag delivers the handles that become the
child's stdout and stderr, and the flag is all or nothing. A detached worker spawned by the
server therefore kept its port after the server was killed. PHP sets `SO_REUSEADDR`, so a
replacement server bound the port and then received nothing, which reads as started and
serving nothing rather than as an address in use. `ListenSocketInheritanceTest` probes
whether a replacement server receives a connection, not whether it can bind.

`App\Core\Process\DetachedProcess` therefore picks its spawn by SAPI. `cli-server` is the
only SAPI that both owns a listening socket and creates it inheritable. FrankenPHP's sockets
come from Go, which sets `WSA_FLAG_NO_HANDLE_INHERIT`, and plain `cli` listens for nothing.
The development server routes through `App\Core\Process\NonInheritingSpawn`, at about 235 ms
per spawn, and so do the update installer and every task worker under any SAPI. `setup.exe`
outlives the service, and the service's output pipe in its hands would keep the stopped service's
supervisor alive. A task worker needs a process tree of its own, because Stop ends a run's worker
with its whole tree, and a worker that another worker started with `proc_open()` stays in its
starter's tree, which TASK_ENGINE.md describes. Every other spawn keeps the direct 13 ms path.

That hop starts the child with `Start-Process` and no redirection, which passes no handles,
and a `cmd.exe` on the far side does the stdout redirect the daemons' logs depend on. The
child writes to a `.part` file of its own beside the log, and that `cmd.exe` appends the file
to the log when the child ends, because a `cmd.exe` refuses every other writer of a file it
has open, and a `cmd.exe` that held a shared log for its child's whole run left the second of
two Setup webhook jobs started together never running.
PowerShell's `-RedirectStandardOutput` brings the inheritance back, and WMI
`Win32_Process.Create` drops the environment the child needs to find its data root. The
`NonInheritingSpawn` docblock holds the measurements.

A task worker's program and log lie under the install folder and the data root, whose names a
person chooses, so the hop carries a folder name in any script and with any character Windows
allows. The spawn script is UTF-8 with a byte order mark, because PowerShell 5.1 reads a script
without one in the system's own code page, PowerShell itself starts without a shell, and the
`cmd.exe` on the far side takes the program, its arguments, and the log path from three
variables that it expands only after it has read its line, because `cmd.exe` expands a `%NAME%`
and drops a `^` in the line it is started with.

`run-app.ps1` still waits for the `Listen` socket to disappear before relaunching, and logs
this diagnosis when it does not. A worker started by an older build still holds a port. If a
development restart reports the port as held, stop the leftover `php.exe` workers or use
another `-Port`.

## Memory in a long-lived process

Under FrankenPHP worker mode a web worker never exits, so whatever it holds it holds for the
life of the deployment. The task workers and the background runner are long-lived processes
too. Memory stays bounded by three rules.

- Nothing per request or per run is kept on a container-lifetime object, which
  CODING_STANDARDS "Caching & cross-worker invalidation" enforces.
- A cache keyed by what a walk visits is an `LruMemoryCache`, and a library-sized response is
  streamed, which CACHING.md covers.
- Every SQLite result is finalized before the runner returns, so no statement handle outlives
  its read.

SQLite keeps every page a connection read until the connection's page cache reaches its ceiling,
and it gives none back by itself, so a long-lived process holds the most it ever read. The
background runner never draws the folder view that `library_cache_size_mb` is sized for, so
`bin/background-runner.php` holds its connection to `SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB`
through `PageCacheCeiling` before its start-up work reads the library, and a reopen after a
restore keeps that ceiling.

The web kernel keeps one `Router` for the worker's lifetime, discards the request's task-log
buffer after each request, and runs `gc_collect_cycles()` every
`WebKernel::GC_EVERY_N_REQUESTS` requests to break reference cycles.

### Measuring

`GET /ui/system/memory` returns the app's memory across every one of its processes, the web
server and each live process started from `bin/`, with a per-process breakdown. The topbar
memory widget shows the same snapshot, built by `App\Core\Diagnostics\AppMemorySnapshot`.
Its `metric` says how far to trust the total.

| `metric` | Means |
|---|---|
| `pss` | Proportional set size, with shared pages counted once, so the total is sound |
| `footprint` | Physical footprint on macOS, the figure Activity Monitor shows, read through `proc_pid_rusage`. It leaves out the program files that processes share, so the total is sound |
| `rss` | A process was readable only through `VmRSS`, or the host has no `/proc` and its process table gave resident sizes, CIM's on Windows and `ps`'s for a process of a Mac whose footprint cannot be read, so the total is slightly high |
| `php_arena` | Neither `/proc` nor the host's process table could be read, so the figure is one process's PHP arena and not the app's |

`memory_get_usage()` is one PHP thread's arena. It excludes OPcache, extension allocations
such as SQLite's page cache and the host process, never shrinks, and reports whichever thread
served the request, so the app never reports it as the app's memory. External tools such as
ffmpeg are not counted, because a transcode's working set would bury the PHP growth the
figure exists to show.

A task's memory ceiling is the task's `memory_limit_mb` option, which `WorkerMemoryLimit`
applies to the worker before the task runs, to `bin/run.php` before a batch task it runs, and
to `bin/library-scan.php` before the scan it starts, which takes the limit of the scan task it
runs as, because no install's php.ini sets a limit for a command line run.
A task that declares none gets `SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB`, not
the CLI php.ini's limit, which is often 128 MB. A worker takes that default before it reads its
job, because the plan of a move of 50,000 files does not fit in 128 MB, and again after each run, so
a lower limit a person set for one run never holds for the next one. The Caddyfile's `memory_limit`
reaches only the web workers. A scan logs its memory at each phase boundary on the
`ScanMemory` channel at info, so an out-of-memory failure names the phase that held the heap.

### Giving memory back

`POST /ui/system/memory/release` runs `PRAGMA shrink_memory` on the serving worker's
connection, `gc_collect_cycles()`, `gc_mem_caches()`, and then `malloc_trim(0)` through FFI in
`LibcMallocTrimmer`, and answers with the resident set before and after. The widget's
Release Cached Memory button posts to it in worker mode only, because without workers the
process ends with each request. A metadata provider's scan lane runs the same release each
time it starts to wait for its next round, as docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane"
says.

`gc_mem_caches()` matters because PHP's own allocator keeps each 2 MB block it emptied for its
next allocation, so the C allocator never sees those blocks free. Measured on PHP 8.5, 64 MB of
freed strings left 48 MB held until it ran and 4 MB after it, but when one string in 50 stayed
alive it gave back nothing, because a live string anywhere in a block keeps the whole block.

A web worker also gives those blocks back by itself, with `FreedHeap` after each request that leaves at
least 32 MB of them, because PHP does so only when a script ends and a worker's script never does.
The Undo of a move of 50,000 files left 142 MB of heap held for 29 MB in use, the call took 15 ms, and
the web server went from 245 to 157 MB. Without it the run's own task worker started beside the larger
web server, and a server with 1 GB of memory and no swap ran out of it. The page cache is left
alone, so the next page is as fast as before.

The trim is what returns the memory. `shrink_memory` hands pages to the C allocator, and in a
live worker the cache pages interleave with long-lived allocations, so no glibc arena ever
becomes wholly free and nothing reaches the operating system. Measured under
`frankenphp php-cli`, an interleaved fill held 196 MB through `shrink_memory` and dropped to
86 MB on the trim. `MALLOC_TRIM_THRESHOLD_` does not help, because it affects only the top of
the heap. The trim needs FFI. The Linux runtime the packages bundle is built with it, and the
generated Caddyfile sets `ffi.enable = 1`, as docs/PACKAGING.md "The runtime" says. Where no trim can
run, `MemoryReclaimResult::note()` names the `AllocatorTrimGap`.

A release reaches one worker. Each worker is its own interpreter with its own connection, and
the request lands on whichever is free, which right after it answers is the one that just
answered. Calling again does not reach a second worker. The before and after figures are the
whole web server's, because every worker is a thread of the one process, so the widget says "The
web server gave back" the difference, and a worker's own figure is its PHP memory,
`memory_get_usage(true)`, which the answer carries as `own_php_bytes_before` and
`own_php_bytes_after`. A small `freed_bytes` with a working trim means little was cached. Cold folder reads fill the page cache toward
`library_cache_size_mb` per worker connection, and the first folder query after a release
runs cold.

### Releasing when the app is idle

With `memory.auto_release_enabled` on, which is the default, the app releases by itself
after the idle window in `memory.auto_release_idle_minutes`, 30 minutes by default. Nothing inside a worker runs on a
timer, because a worker runs PHP only while serving a request, so an idle rule there could
fire only on the request that ends the idle stretch.

`IdleMemoryReleaser` runs on the background runner's tick, and the decision is split between
two processes.

1. The releaser reads `WebTierActivityStamp`, one file's modification time that every worker
   stamps on a request that counts as activity. Inside the idle window it returns without
   touching the network.
2. Outside it, the releaser sends one probe per configured worker at once through
   `HttpClient::postConcurrent()`. Each probe asks its worker to stay busy for
   `SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MS`, so its siblings cannot land on the same
   worker.
3. Each worker checks the window against its own clock in `WorkerActivity` and refuses when
   it served something recently. That check is the protection for a cache in use.
4. A released worker refuses further attempts until it serves a real request. Once every
   worker has answered that it is drained, the releaser goes quiet and probes again only
   after `SettingsRegistry::IDLE_RELEASE_REPROBE_SECONDS` or new activity.
5. A worker that released on an idle probe then restarts, because a release in a live worker
   gives back only the part the trim reaches. `SystemMemoryApiController` calls
   `WorkerActivity::askRestart()`, `web/index.php` reads `WebKernel::workerRestartAsked()`
   after the probe has been answered and ends the worker's loop, and FrankenPHP starts the
   worker script again on the same thread, so the interpreter's heap, its connection, and its
   caches go back. A request that arrives meanwhile waits for a free worker and is answered,
   and nothing a page needs lives only in a worker: the Mercure hub runs in Caddy, a session is
   a file in the session folder `WebKernel` sets, and the settings are read again from
   `VersionedCache`. The restarted worker boots again inside the same launch, so the
   "Tabularr started" row on the Events page is written once for each launch, by the first
   worker that claims it through `LaunchLatch`, and a restart writes none. The launch work of
   `WebRuntimeBootstrapper`, which seeds the presets, lets saved copies follow their templates,
   and syncs the task catalog, the built-in task presets, and the names made from task labels,
   runs once for each launch through `LaunchLatch::once()` too, because every part of it writes
   to the database while the other workers serve pages. The latch stays locked while the work
   runs, so a worker that boots meanwhile waits for it to end, and it records the launch only
   when every part finished, so a part that failed runs again at the next boot. A start of the
   service, an update, and a restore each begin a new launch, which runs the work again. A worker that
   has served nothing since it started counts as released, so the restarted worker refuses the
   next probes and is not restarted again until it serves a page. A person's own Release
   Cached Memory restarts nothing. Measured on a Debian 13 guest with 2,148 files and four
   workers, the load added 73 MB of anonymous memory, the release alone had given back 10 MB of a
   like load, and the restart gave back 56 MB in the package and 57 MB in the Docker image, which
   stayed down while no page was asked for, and 11,000 health requests sent through the restart
   were all answered within 0.3 s. On a Windows 11 guest with the same library and four workers
   in the Desktop install, the load added 75 MB of private memory and the restart gave back 76
   MB, back to what the server held after it started, and 9,698 health requests sent through the
   restart were all answered within 0.61 s. The release's line is at info when a worker released
   or restarts and at debug when none did, so a person reads it in the log at the default level.
   It gives the web server's memory, read of the whole process by `WebServerMemory` before the
   first probe and again once every worker that restarts answers a request again, as "Idle
   release: 2 of 2 workers released their caches, and 2 workers restart to give the rest
   back to the system, in 2 probes. The web server held 261.20 MB before the release and
   225.87 MB after the restarts." A restarted worker answers with an ID the release has not met,
   and the release asks in rounds, a pause of `SettingsRegistry::IDLE_RELEASE_RESTART_POLL_MS`
   apart, for at most `SettingsRegistry::IDLE_RELEASE_RESTART_WAIT_SECONDS`. A reading taken a
   fixed 5 s after the release wrote 229.11 MB on a Debian 13 guest whose workers were made to
   take 9 s to start, while the server held 249.1 MB once they were back, so a worker that has
   not come back within the wait leaves the second reading unknown, and the line says the memory
   could not be read. Every worker
   is a thread of that one process and they release at the same moment, so a worker's own
   answer cannot say what the release gave back, and adding the answers up counted the same
   drop once for each worker. Each worker's own line, at debug, gives its own PHP memory and
   names the process's figures as the whole web server's.

What counts as use is a person using the app: opening or reloading a page, a click, typing, a
dialog that opens, a scroll that loads rows, an action, and a video or audio that plays in a
page. A request an open page sends by
itself does not count, such as a live update's refresh of the task activity or the status cards,
the library figures' timer, and the requests a page sends again when its live updates reconnect,
so a tab left open with nobody at it no longer keeps the workers from their release while a task
runs. `web/assets/js/app/page-sent-requests.js` sets `WorkerActivity::SENT_BY_PAGE_HEADER` on
every request HTMX sends and every `fetch()` the page makes, unless a pointer press or release, a
key, the mouse wheel, a touch, a drag or its drop, text the browser put in a field without a key
press, the page's own opening, or the page coming to the front happened in the
`PERSON_GRACE_MS` before it, three seconds, which a search field's
debounce and a dialog's own parts fit in. Text put in a field without a key press comes from
dictation, an on-screen keyboard, or an autofill pick, and its `input` event counts only when the
browser made it, because the page fires `input` events of its own when a picker writes its choice
into a field. A video or audio that plays counts as the person's input
for as long as it plays, through the `timeupdate` event it fires several times a second, so the
segments and the HLS keep-alive its player asks for count as use, while a paused player's
keep-alive, which goes out once a minute through `fetch()`, does not. It tells a person's request
from the page's own by what the person did rather than by a list of requests, so a refresh added
later is marked without anyone listing it, and `tests/js/page-sent-requests.test.js` fails when a
request leaves the page another way, or when a module other than the listed ones sends a beacon,
which cannot carry the header and is kept for a page or a dialog that goes away. A request without
the header counts, which keeps a browser that sends none, a beacon, and a video the browser plays
from Tabularr's address counted as use. A person can use a page for minutes without the page
sending anything, such as while typing a long text into a dialog's form or watching a video the
browser has already loaded, so after the person acts the page sends a presence note to
`WorkerActivity::PRESENCE_PATH` once nothing of the person's has reached the server for
`PRESENCE_NOTE_MS`, one minute, and the note counts as use. It goes out three seconds after the
input, so a click whose own request counted sends none, and at most once a minute for a tab, which
keeps the shortest idle window of five minutes from passing while a person is at the page. A picture a page loads does not count, such as a title's fanart in a row a live
update drew again, because it cannot carry the header and the page it belongs to counted when a
person opened it: every browser asks for an image with an Accept header that begins with
`image/`, over plain HTTP too, while the same address opened in a tab of its own asks for HTML.
On a Debian 13 guest the fanart a refreshed Media Table asked for had moved the activity stamp
with nobody at the tab. `WorkerActivity::countsAsActivity()` decides it from the path and the header, and
both the activity stamp and the worker's own idle clock follow it, so a worker that served only
refreshes is released too. It also excludes `/api/v1/`, `/hooks/`, `/api/health`, the Plex
metadata provider's address, the tray's poll, an open page's live-update token renewal, and the
release probe itself, because machine polling would keep every worker active for ever. A
pass where no worker answered stands the fanout down for
`SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS`, because the tick is shared with
the scheduler and a tier that is down holds no cache. The first pass of a background runner logs
that at debug, because the runner starts beside the web server and asks it before it listens. A
server that is still silent at the next pass is down, and that pass writes a warning.

The probe authenticates with a token the app mints for itself through
`SystemApiTokenProvider`, scoped to `system:memory` alone. The scope is internal, so it never
appears in Settings → Security and no user token can carry it. A deployment without workers is
skipped before any network call, and so is an install that waits for its claim code, whose web
tier answers the probe with a redirect to the claim page. The probes go to the port the data
root's rendered Caddyfile names, which `ServedPort::rendered()` reads, and a data root without one,
such as a development data root, is skipped too, because its `server.port` holds only the default,
7676, the port of a Tabularr installed on the same computer, whose workers are not its own.

#### What an idle release gives back

Measured on a Debian 13 guest with 167,267 files and 8 cores, with the packaged build, as the web
server's PSS in MB: after a start, after six tabs had loaded the Media Table, the detail panel, and
the path bar's subfolder check for 60 seconds, and once the idle release had run and the workers
were back. The last column is a second like load followed by FrankenPHP's own reboot of every
thread through its admin endpoint, which the release does not use.

| Web workers | After the start | After the pages | After the idle release | Given back | FrankenPHP's reboot instead |
|---|---|---|---|---|---|
| 2 | 218 | 291 | 252 | 39 | 269 to 268 |
| 4 | 259 | 389 | 307 | 82 | 354 to 339 |
| 8 | 340 | 512 | 377 | 135 | 485 to 463 |

The restart gives back most of what the pages added, more as more workers served pages: 53% of it
with 2 workers, 63% with 4, and 78% with 8, where 2 of the 8 had served nothing and had nothing to
give. The rest is what a worker holds for any page. OPcache's compiled scripts grew from 80 MB to
92 MB, shared by every worker and kept until the server restarts, because the next page uses
them. The C allocator kept 37 MB of 54 MB with 2 workers, the SQLite pages and other memory that
other threads' allocations keep from going back, and each restarted worker holds the PHP heap its
boot fills, about 18 MB. The program itself is 73 MB of file pages that the background runner and
the task workers share, so the web server's PSS counts 44 MB of it. FrankenPHP's reboot gave back
less than the restart at every count, because it starts every thread again at once, OPcache
included, and the first pages after it compile the scripts again, 387 ms to 727 ms for the Media
Table where a warm one takes about 140 ms to 180 ms. Every health request sent during it was
answered, 820, 1,428, and 1,593 of them at 2, 4, and 8 workers, the slowest in 1.6 s. So the release keeps restarting the worker script, and the log
line gives the web server's memory before and after it.

### The background runner's own release

The background runner is a process of its own, which neither the idle probes nor a worker's
release reach, and it keeps the SQLite pages its duties read and the PHP heap they grew until it
recycles. `RunnerMemoryReleaseDuty`, the last duty of each pass, gives the pages back through
`MemoryReclaimer`, the same release a worker runs, with `PRAGMA shrink_memory` on the runner's
connection, which covers the attached `runtime.db`, and gives the heap back by restarting the
runner when it holds noticeably more than when it started, as a web worker restarts after its
idle release.

- It releases once nobody has used the app for `memory.auto_release_idle_minutes`, which it reads
  from `WebTierActivityStamp`, the last page or action the web workers' own idle release reads,
  or from the runner's start while no page or action has been served, at the first look at which
  the runner is idle itself. The runner's own tasks do not hold the window, because Get Recent
  Changes from Managers and Servers runs every 15 minutes on every server with a connection, and
  a window that each task started again never reached 30 minutes. It releases once for each
  stretch in which nobody uses the app, whatever tasks run in it, and again only after a page or
  an action and another window, or after the runner worked and then had nothing to do for a whole
  window. A runner that has not worked since it started neither releases nor restarts, because
  its first look already released. The runner is idle while no job runs or waits in the queue, which covers every library scan, no job came and went since
  its last look, which the newest job ID shows, because most scheduled system tasks end in under
  a second and the ten-second look would miss them, and no duty that works inside the runner has
  work in hand, which each such duty answers through `DutyWithBacklog`. A job count the database
  does not answer counts as busy. `memory.auto_release_enabled` turns the release and the
  restart off with the web tier's release.
- After the release it reads the runner's own memory, and the runner restarts when that is at
  least `RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES`, 24 MB, more than it read at its first
  look, once every duty had run once, and the runner has been busy at least once since it
  started. The services the duties make once they first have work count as growth, about 10 MB
  when every one is made. The first look lets go of the cache too before it reads, so both figures are read
  after a release, because a fresh runner whose cache its first passes filled read about 15 MB
  more than right after a release. Its own memory is its anonymous memory from `/proc/self/smaps`, through
  `ProcessMemoryReader::selfMappingTotals()`, which holds PHP's heap, SQLite's pages, and the
  allocator's free space without the program text it shares with the server, whose share moves a
  few MB whenever a task worker starts or ends. On Windows it is the private memory the process
  has committed, read through `Kernel32ProcessTable::ownPrivateBytes()`, which holds the same
  allocations, and on macOS it is the physical footprint, through
  `ProcessMemoryReader::readSelf()`. Only where none of these can be read, as on a system that
  refuses FFI, it is the PHP heap, `memory_get_usage(true)`, which misses what SQLite and the
  other libraries allocate outside PHP. The runner's memory cap, `BackgroundRunner::recycleAtBytes()`,
  is another limit and keeps counting PHP's heap on every system, because it stands for PHP's own
  memory limit. The duty names its reason through
  `DutyThatRecyclesTheRunner`, and `BackgroundRunner` ends the pass in the recycle its memory
  and uptime caps use: every duty shuts down, which ends the folder watcher's child, the
  successor is launched for the same server, and the lease is released for it, which it takes
  within its acquire retries. So the runner restarts at most once for each idle stretch, and its
  successor, which starts idle, never restarts before it has worked.
- Release Cached Memory asks it too. The worker that serves the button counts its request in
  `RunnerReleaseRequest`'s file under the runtime directory, so two presses within one second are
  two requests, and the runner releases at its next look, within ten seconds, whatever it is doing, and restarts by the same rules when it is idle
  at that look, without waiting for the idle window. The button's figures are the worker's
  alone.

The release runs between passes and never inside a duty, and a job runs in a task worker of its
own, so a release costs only the next reads of the dropped pages, which the operating system's
file cache still holds, and a restart touches no run. A job that waits in the queue stays there
for the successor, and a schedule that falls due during the restart is fired by the successor's
first pass, because the schedules live in the database. Each release is one line on the
`RunnerMemoryReleaseDuty` channel, at info when the runner restarts, gave memory back, or answers
Release Cached Memory, and at debug when an idle release found nothing to give back, that says what it gave back, the memory of its own, how much
that grew since the runner started, and whether the runner restarts, as "Idle release: the
background runner restarts to give its memory back to the system. It holds 130.00 MB of memory
of its own, 30.00 MB more than when it started, which only a restart gives back."

Measured on a Debian 13 guest with a copy of a large library, each release gave back about 10
MB, the runner's page cache and what the trim reached, and its next passes read most of it back
within a minute. Each run of Get Recent Changes from Managers and Servers that followed a
release took as long as the runs without one, within two seconds. On the same guest, 55 minutes
of work the runner dispatched itself, a Library Scan of every library every four minutes, a
burst of 300 new files under a watched folder with each scan, and Get Recent Changes from
Managers and Servers against servers that answered, grew its anonymous memory from 99.5 MB to
105.3 MB, most of it the cache its first passes filled, and on Windows 30 minutes of tasks grew
its private memory by nothing. The live server's runner read 105.8 and 106.4 MB of PSS an hour
apart. The margin of 24 MB is therefore more than the runner's own work leaves, the services its duties
make once they first have work included, about 10 MB, so a restart comes only when something grew
the runner well beyond its work, such as a leak, and gives that back. A production runner once read about 60 MB of anonymous memory above a fresh one, but that
was its SQLite page cache of 64 MB before the cache was held to 8 MB, which the release now
gives back without a restart. With the margin at nothing, so that each idle release restarted
the runner, the successor took the lease 0.22 s after the recycle line and read 130.1 to 131.3
MB of PSS, as the runner before it did.

The releaser runs in `bin/background-runner.php`, which keeps the code it started with until it
recycles. After a file-copy deploy, end the runner and the supervisor relaunches it from a web
worker. SCHEDULING.md "Deploying runner code" covers it. The tick logs at debug except for a
release, at info, and a failure, at warning, so read the release lines to judge whether it
works.

## Invariants

| Invariant | Failure it prevents |
|---|---|
| Only the supervisor deletes the intent file | A lazily booting thread deletes a restart, and the app never comes back. |
| `APP_LIFECYCLE_SUPERVISED` and `APP_LAUNCH_ID` come from the process environment | The power items stay disabled, or every poll reads as a restart. |
| A refusal exits 78 or parks | A configuration error restarts in a loop and rewrites the log. |
| The worker decides whether it is idle | A release drops the cache someone is browsing with. |
| The idle probes go out concurrently | Every probe lands on one worker, and the others are never released. |
