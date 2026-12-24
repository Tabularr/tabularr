---
covers:
  - src/Core/Health
  - src/Core/Notices
  - src/Core/Files/AppDirectories.php
  - src/Core/Files/DirectoryWriteAccess.php
  - src/Core/Files/DirectoryWriteProbe.php
  - src/Core/Files/DirectoryWriteProbeRepository.php
  - src/Core/Files/WriteProbeResult.php
  - src/Core/Files/WriteProbeStatus.php
  - src/Core/Process/ToolAvailability.php
  - src/Core/Database/Migration/MigrationCoordinator.php
  - src/Core/Database/Migration/MigrationLock.php
  - src/Core/Database/Migration/MigrationState.php
  - src/Core/Database/Migration/LeavesRefreshOwed.php
  - src/Core/Database/Migration/OwedRefresh.php
  - src/Tasks/Triggers/RefusedTriggerHealthCheck.php
  - src/Tasks/Triggers/TriggerReceiptRepository.php
  - src/Web/Security/TriggerCallerReader.php
  - src/Web/Services/MigrationGate.php
  - src/Web/Services/HealthResponse.php
  - src/Library/Access/LibraryRootWriteVerifier.php
  - src/Library/OwedRefreshes
  - src/Web/Help/HelpTip.php
  - page:Settings.Status
---

# Health

The app always starts, and it tells the user in the UI what is wrong rather than in a log
file. A problem with a tool or a directory degrades the feature that needs it. A problem
with the database schema holds the whole app behind a page that says why, because a
half-migrated database answers every query wrongly.

| Problem | What the user sees | What stops |
|---|---|---|
| A tool such as ffmpeg is missing | A health row and a refusal that names the tool | The tasks and streams that need it |
| A directory of the app cannot be written | A health row and a refusal that names the directory | The feature that writes there |
| A directory of the app takes new files and refuses their delete | Its own health row, which names the delete permission and says what the refusal stops in that directory | The clean-up that removes old files there, and for the database directory a restore |
| Nothing outside a container keeps its data | The last lines of the log, the claim page, and a health row with the commands that copy it out | Nothing |
| A library cannot be written | A health row, and the library is treated as read only | Tasks that change files in it |
| A library takes new files and refuses their delete | Its own health row naming the delete permission, and the library is treated as read only | Tasks that change files in it |
| A library folder does not exist | A health row naming the path | Scans of that path |
| Windows refuses the app a library folder | A health row and an Events row naming the path, and Setup's repair on the service | Scans of that path |
| A Windows service cannot see a library's drive letter | A health row naming the library and both fixes | Scans of that path |
| A schema migration is running, failed, or cannot run | The migration page instead of the app | Every request but two |
| A trigger refuses the calls of its own app | A health row naming the trigger, since when, why, and the fix | The task the trigger starts |
| A rename that a stopped run left cannot be finished yet | A health row that names the file, the folder it waits in, why, and what to do, until Finish Stopped Renames finishes it | Nothing |
| The library still lists the files a stopped run renamed by their old file names, because their library folder does not answer or is not there | A health row that says why and what to connect, until Finish Stopped Renames has the library follow them | Nothing |
| Sonarr, Radarr, or Lidarr does not have the details of renamed files yet | A health row that names the title, why, and what to do, until Finish Stopped Renames gives them back | Nothing |
| A restore waits for the next start | A health row with a button that cancels it | Nothing |
| An upgrade left data for a later run | A callout on Settings → Libraries | Nothing |

## Health checks

`App\Core\Health\SystemHealthService` asks every `HealthCheck` what is wrong right now and
returns one list, worst first and then by title, so the order is stable between renders.
The topbar badge and Settings → Status → Health render that list.

A check lives in the domain it inspects, beside the code it watches, and the composition
root hands the service the full list. `HealthCheckInventoryTest` fails a check the list does
not hold, a check with no test beside it, and a check whose test never watches it answer a
failed read with its Not checked row through `AssertsNotChecked`, unless the check is named in
the test's list of checks that read nothing that can fail, with the reason.

A check runs on the request path behind the badge, so it is cheap and never throws.

- It may stat files and run a bounded indexed query on an open connection.
- It may not spawn a process, open a socket, walk a table, or probe a share.
- A check whose own read fails returns one muted row, which `HealthIssue::notChecked()`
  builds, and never an empty list. The row says what Tabularr could not read and which fault it
  therefore cannot rule out, and it links to Settings → Events, where the failed read is a row.
  A check that reads several sources and fails on one of them lists what it found in the others
  beside that row, so a fault it did find is never hidden by one it could not look for.
  A check returns no issues only when it read its source and found nothing, or when it has
  nothing to look at, such as the connections check while no connection is set up.

The aggregate is computed on every call and never cached. A boot error can be written by any
process at any time, and a cached all-clear would hide it until an unrelated settings save.
The expensive part of the tool check, a `PATH` walk and one version spawn per tool, is cached
inside `ToolAvailability`, so the badge pays for it once per cache generation, and again when a
program Tabularr installed changes, because the cache key carries each one's size and time. A
cached location whose program is gone or empty since counts as no location, and a version check
is stored under the program's size and time as well as its path, so a program emptied or replaced
where it was found is checked again. What Tabularr reads of the programs' files stands for
`SettingsRegistry::TOOL_FILES_CHECK_SECONDS`, because a page asks about the tools dozens of times.
A program that is there and empty is named as an empty file rather than as not installed, and a
package whose copy Tabularr installed is named as missing the programs that are gone from it. The
field of that program on Settings, Media Tools shows the same sentence, through
`ToolAvailability::emptyProgramSentence()`, so the page that Set Its Location opens agrees with
Status, and where the system provides the tools that page gives the package manager's command that
installs the package again, because the command that installs it does nothing for one installed.

### An issue

A `HealthIssue` is one fault phrased for the person who has to fix it: a stable `key` such
as `tool.ffmpeg`, a `HealthSeverity`, a title, a message saying what
breaks and how to fix it, and an optional link to where the fix is made. A link to another
site, such as a release's notes, opens in a new tab, and the row's title and icon say so. An
issue may carry `help`, sentences that answer what a person may ask about it, such as what fails
until a connection is available again, under a `helpTitle`, which Settings → Status opens from a help
icon after the message, so the message holds only the fault. The unavailable connections row is
one: its title names the connections, the first three and a count of the rest, its message is one
sentence of when each became unavailable, and what each check found stays on Settings →
Connections, which its link opens. Its texts say that a connection is unavailable and not that it
does not answer, because the monitor holds one whose service refuses the API key, or no longer
offers the API version, the same way.

An issue that names several things, each with a fault of its own, carries `HealthIssueParts`: what
tells the occurrence of each, and the issue worded for some of them. The row stays one row under one
key, while a Health Alert names only the things no alert has named. The unavailable connections row
is the one issue that has them, with the start of each connection's outage as the occurrence.

A third severity, reminder, names a choice a person may keep on purpose, such as no password
on a trusted network or an older release while a newer one is out. It is no problem, so the topbar badge counts the problems alone and names
the reminders beside them, and while only reminders are listed the badge counts them in a calm
blue. Settings → Status lists a reminder in a row of that blue, and its header counts the
reminders apart from the items that need attention. The API's `status` names the worst problem,
so a new install without a password reads `ok`, and no Health Alert target is ever sent a
reminder. A reminder is dismissable, because keeping the choice is the person's to make.
`AuthenticationDisabledHealthCheck` and `UpdateAvailableHealthCheck` are the two reminders. The
second stands while the last update check found a newer release, with the new version as its
fingerprint, so a dismissal holds until a check finds a newer one and an installed update clears it.

A fourth severity, not checked, is the row of a check that could not read what it looks at,
which `HealthIssue::notChecked()` builds with the check's own key and `.not_checked` after it. It
says what Tabularr could not read and which fault it cannot rule out, links to Settings → Events,
and goes away once the read works again. It is no problem, so no Health Alert target is sent it,
but nothing was found to be fine either: Settings → Status lists it in a muted gray row and its
header counts it apart, the top bar keeps a gray badge while it is the only row, and the API's
`status` reads `not_checked` while no problem outranks it.

Settings → Status says "No problems detected." only when every check answered, found nothing,
and no current issue is hidden by a dismissal. `SystemHealthService::report()` counts the
dismissed issues, and while any is hidden the header says how many and an empty list says only
"No problems are listed.", because a dismissed issue is still there.

An issue may carry `commands`, the shell commands its fix runs, one per line. Settings →
Status shows them under the message for copying, and the API leaves them out, because the
message already names the fix. `WatchLimitHealthCheck` gives the commands that raise the
inotify watch limit, and `ContainerDataHealthCheck` the ones that copy a container's data out.

An issue may carry a `HealthAction`, a button that posts to a route and swaps in the section the
route answers with, after a confirmation. `WaitingRestoreHealthCheck` gives the button that cancels
a restore. The API leaves it out. An action may name a `workingLabel` and a `workingNote`, which
the Status page shows while its request runs, with the button disabled so a second click sends
nothing. An action whose work is still running when the page draws sets `running`, so a reload
shows the same working state and a disabled button. `SetupWebhookPortHealthCheck` sets it while
`WebhookPortMoveLock` is held, because a move of the webhooks asks each app in turn and can take
over a minute.

An issue is sticky by default and disappears only when its condition does. A dismissable
issue carries a fingerprint, an occurrence cursor, and the service hides it while the stored
fingerprint for its key matches. `FailedTaskHealthCheck` uses the highest failed job ID as
its fingerprint and counts only jobs newer than the stored one. Dismissing "3 tasks failed"
therefore hides those three, and the next failure shows as one new failure. The dismiss
request sends only the key, and the service reads the current fingerprint itself, so a
request cannot dismiss future occurrences. The issue sets `newestNumber`, so a Health Alert
takes a lower ID, which is what is left when the newest runs leave the count, for nothing new.

A run whose only problem is a connection that the monitor holds unavailable is not among them,
because `ConnectionAvailabilityHealthCheck` already names that connection, and the run counted as a
second issue would stay after the connection is back. The run keeps its status, its message, its
Events row, and its notifications. `jobs.failure_cause` holds `unavailable_connection` for it, which
`ConnectionRunWatch` decides at the end of the run: every problem the run had is a connection, and
the monitor holds each of them unavailable. Any other problem beside it, such as a file that failed or
a connection that answered with an error of its own, leaves the cause empty, and the run counts. A
connection that answered every request of the run with such errors is one, as
[CONNECTIONS.md](CONNECTIONS.md) says, so that run ends Completed with errors, waits for no outage, and
counts.

The monitor checks each connection about every 5 minutes and holds one unavailable after two failed
checks, so a run often meets an outage first. Such a run counts, and `runtime.job_awaited_outages`
keeps each connection it could not read with the time it met it, as long as the run had no other
problem. Each outage the monitor finds is a row of `runtime.connection_outages`, from the last check
the connection answered before it to the first one it answered after. Once every connection a run
waits for has an outage that covers the time the run met it, `AwaitedOutages` sets the run's cause,
so the run counts no more, and it does not count again when the connections are back. A connection
that answers a check after the run met it down, and before the monitor found an outage, ends the
wait, and the run stays counted. The outages are kept for 30 days.

A connection that refused the API key counts here as one the run could not read, because the monitor
holds it unavailable as well.

The monitor pushes `health.changed` over Mercure when a check changed what the list shows, so Settings
→ Status and the top bar draw it again without a reload.

## Refused triggers

`RefusedTriggerHealthCheck` raises `triggers.refused` while an enabled trigger refuses the calls
of its own app. A refused call is one a trigger turns away before it reads it: no token, a token
that is unknown, revoked, or expired, a token in the URL, another trigger's token, a token without
`triggers:fire`, or the wrong HTTP method. Nothing about such a call is proved but the last three,
so one refused call never warns, and a stranger's never count.

| Rule | Value |
|---|---|
| A refused call counts when its sender holds one of this install's tokens | Another trigger's token, a token without `triggers:fire`, and the wrong method |
| A refused call counts when its sender is near | An address `NetworkAccessGuard` serves as local, or one of this machine's own |
| A refused call counts when a trigger accepted a call from its sender's address before | The newest accepted address of each trigger, an IPv6 one by its /64 |
| Every other refused call | Counts for nothing |
| A call after a counted one counts again | After an hour, `TRIGGER_REFUSAL_COUNT_INTERVAL_SECONDS`, or when the clock was set back by at least that much since |
| The warning | Three counted calls with none accepted between them, `TRIGGER_REFUSALS_WARN_AT` |
| Cleared by | A call that passes the token and the method, the trigger's switch, its deletion, and an edit that changes its token or source. Bazarr's Test button clears every Bazarr trigger of its token and no other app's |

A Sonarr that calls a few times a day therefore warns on its third call, and a season pack's
hundred calls in ten minutes are one. A trigger that never accepted a call warns the same way.

`TriggerCallerReader` gives a request no address and no place when its address may stand for any
visitor: a forwarded header from a proxy outside `security_trusted_proxies`, a header a trusted
proxy left unreadable, the container runtime's relay, or a relay on this computer that
`LoopbackRelay` spots. A browser's request gets none either, because a web page anywhere can have
a browser on the local network send it. A browser is known by `Sec-Fetch-Site`, `Origin`, or a
`User-Agent` that starts with `Mozilla/` and does not name PowerShell.

What the rule cannot tell apart:

- A program on the local network that calls a trigger's URL without the token, such as a security
  scanner, counts like the trigger's app. Three such calls in three hours raise the warning.
- A stranger who shares an address with an app that called before, such as a rented server's other
  customers behind one address, counts like that app.
- A proxy or a tunnel that adds no forwarded header, and a router that rewrites every visitor's
  address, make an internet visitor read as near. The network gate has the same limit.
- An app outside the network that never got one call accepted since this count exists is no
  different from a stranger, so it raises nothing. Neither does an app behind a proxy nobody
  listed, or on the host of a Docker Desktop install. The Triggers page still shows its newest
  refusal.
- A call the network gate, the host name check, or the token throttle refused never reaches the
  trigger and counts for nothing.

The count lives in the trigger's one row of `runtime.trigger_refusals`, and one statement writes
it with the newest refusal. The row cannot grow, and the check is one query over rows of that
table joined to enabled triggers. The words of the warning come from the trigger's own name and
source and from `TriggerRefusalCause`, so nothing of a request is in them.

The fingerprint is the newest `warned_at` of any trigger. An accepted call keeps that time, and a
deleted trigger leaves it to the others, so a dismissal holds while the same triggers stay refused
and when one of them recovers or is deleted. The row returns when another trigger reaches the
warning, whose time is later than every earlier one whatever the clock says.

Events holds each refused call already, as the token check's own warning line or a
`WebhookRejected` row, so the check adds none.

## Notices

The `notices` table records every message the user can dismiss and every refresh an upgrade
leaves owed. A key carries its kind as a prefix, which `App\Core\Notices\NoticeKind` spells.

| Kind | Prefix | Written by | Removed by |
|---|---|---|---|
| Health dismissal | `health.` | The user, on Settings → Status | Nothing |
| Help tip dismissal | `help.` | The user, with the X of the tip | Show Hidden Tips Again, in the Appearance section of Settings → General |
| Owed refresh | `refresh.` | The migrator during an upgrade, or a connection reporting a new version | A run that covers it |

The table lives in the main database next to `jobs`. `runtime.db` may be deleted without
losing anything the user cares about, and losing this table would bring back every
dismissed message and forget every owed refresh. It holds tens of rows, so every read is
one full-table query.

A help tip is a case of `App\Web\Help\HelpTip` with a version string. Raising the version
shows a rewritten tip again to everyone who dismissed the old one. A tip is any information
callout that teaches how to use a dialog or a page, or explains how something works, such as
when schedules run on the Desktop install, and the view that draws it passes the case to
`Callout`, which draws the X that hides it, and asks `HelpTipCallout::shows()` whether to draw
it at all. A tip a script builds gets its key from `data-tip-id` and `data-tip-key` on the
element it builds into, which the view writes only while the tip shows. The X posts the
stored key to `/notices/dismiss` through the `tip.hide` action of `app/help-tips`, so a hidden
tip stays hidden in every browser. A callout that warns, reports an error, says how something
stands now, such as a connection that is off or a scan that did not finish, or says something
about the title or the file on screen is not a tip, because hiding it would hide a fact that
can change. `HelpTipCallout::tipHtml()` draws the
tips that shorten a help page, and such a tip names the help topic its Learn More link opens,
which draws while some shipped help page claims that topic, as docs/HELP_PAGES.md
"Help topics" says.

### Owed refreshes

An upgrade that adds columns a scan fills says so. A migration step that leaves data for a
later run implements `LeavesRefreshOwed`, and each `OwedRefresh` it declares names the
preset that fills the data, the media kinds it affects, a title, the sentences that say what
the data is for, and whether the run is light or heavy.

- After the step succeeds and before its version is stamped, the migrator writes one row per
  declaration with `INSERT OR IGNORE`, listing the libraries with a path of a declared kind.
  A crash before the stamp re-runs the step, and the second insert does nothing.
- A fresh database runs no steps, so it owes nothing.
- A connection type can declare a refresh a service version owes. When a connection first
  reports a version at or above the minimum, `ServiceVersionRefreshes` raises the row for
  the libraries that connection serves, once per connection.
- `OwedRefreshSettler` removes the libraries a finished run covered, after the scan ends. A
  run covers a library when it walked every path of it, so a run narrowed to one folder
  settles nothing. A row with no library left is deleted.

Settings → Libraries shows a callout grouped by preset, with a Run button per group and a
Dismiss button per row. Settling reads one small table after the scan, so it adds no work to
the scan path, as LIBRARY_SCAN_CONTRACT.md requires.

## Tools

`App\Core\Process\ToolAvailability` answers whether this machine can run each external tool,
cheaply enough to ask before every command. It probes every tool in one pass, in which
`ExecutableSearch` reads each folder of `PATH` once on Windows, where a program's name can end in a
dozen ways and asking the disk for each of them took half a second. It caches
the answer under `CacheNamespace::CONFIG_GLOBAL`, because only a config.json write can change
a tool's path setting. The answer's key also carries the modified times of the folders `ToolLocator`
searches, so a tool that the system's package manager installs is found without a restart.

A found program is then asked for its version once per tool, path, and cache generation, through
`ToolIdentityCheck`. `VersionBannerCheck` runs `ffmpeg -version` or `mkvmerge --version` and
looks for the tool's own banner. `SharedToolIdentityCheck` keeps each pass in
`runtime/tool-identity.json` under the program's path, size, and modification time, so a newly
started process of the app, such as a web worker after a restart, asks no program whose file has
not changed, and a replaced program is asked again. A failure is never kept, so a tool that did
not answer is asked again by the next process. A program that answers as something else, or does not answer
within 10 seconds, counts as unavailable, and the reason quotes the path and the first line it
printed. A configured path `ToolPathTrust` refuses is unavailable before any spawn, and the reason
is the refusal.

- A task declares the binaries no file of its works without in its `#[Task]` attribute's
  `requiredTools`, and `TaskToolPreflight` refuses a run whose tool is missing, with a message
  naming the tool and where to set its path. `TaskHandler` and `bin/run.php` both ask it. A
  file that needs a tool of `toolsFor` that cannot run is blocked under the tool's name: the reason
  is the tool's not installed message, or "mkvmerge cannot run" with what is wrong below it, so
  Retry Blocked offers the file again once the tool runs. A run in which every file needs a tool or
  a model that cannot run stops before its first file with one sentence that names it, whether a
  worker or `bin/run.php` runs it.
- `CommandRunner` names the tool when a command exits 127, for any call site the
  declaration misses.
- `ExternalToolHealthCheck` shows a missing tool as a warning. The tools of one download that are
  not installed are one warning, whose link on Windows opens the page that installs them. A tool whose configured path
  is wrong, or that is there and cannot run, is a warning of its own. Nothing about a tool stops the
  app from starting.
- `OutdatedToolHealthCheck` shows, on Windows, a tool the app installed whose version is older than
  the one this build pins, while a task runs that copy. Its link opens the same page, and nothing is
  downloaded until Update is pressed there. Elsewhere the system's package manager updates the tools.

## Write probes

The app proves it can write somewhere by writing there. `is_writable()` reads mode bits,
which say yes on a root-squashed NFS export, on a Windows folder whose ACL denies the service
account, and on a share mounted read only. On Windows it says no for a folder on an SMB share
whose permissions name the server's accounts, though the share takes the write.

Every check that decides whether the app may write a folder it then writes asks the probe: the
command scratch folder once a spawn is refused, the database folder's warning, an extraction's
destination, a moving import's source folder, and the session folder. The boot error log is
decided by its own write, with the fallback file when neither log takes the line, because a
probe clears the fatal error a worker's shutdown guard reads after it.
`IsWritableMustNotDecideRule` keeps `is_writable()` out of `App\` except where a no is tried again
by a write, which is the database files on Windows and a tool's path, where a yes refuses the tool.

`App\Core\Files\DirectoryWriteProbe` creates `.write-probe-<pid>-<hex>` in the directory,
writes, flushes, syncs, reads it back, compares, and deletes it, inside a `finally` that
deletes it however the probe ends. It never throws and returns a `WriteProbeResult` whose
`WriteProbeStatus` is `Writable`, `NotWritable`, `Missing`, or `Unknown`, with the operating
system's own reason.

A file the probe wrote and cannot delete is `NotWritable` with
`DirectoryWriteProbe::UNDELETABLE_DETAIL`, because every task that replaces a file deletes
one. A share that grants create and not delete does this, and the probe's file stays there.
The delete is tried again over about half a second first, because an indexer or a virus
scanner that holds a new file open for a moment delays a delete on Windows without refusing
it. A folder that already holds an hour-old probe file of this account that refuses its
delete gets the same answer without a new file. The probe knows its own files by the last
eight hex characters of the name, which hash the computer's name and the account, because
Windows names no owner to PHP and a Linux CIFS mount shows every file as the one owner its
mount options name. Another account's file is deleted when it can be and never answers.
`WriteProbeResult::refusesDelete()` names the case. The session folder keeps that answer for
the worker's life. `WriteProbeResult::takesNewFiles()` says whether the folder let the probe
create its file, whatever step failed after, and a tool's folder that did counts as one the
account can change.

PHP on Windows reports a folder whose ACL refuses the process as absent. The probe asks
`PathReachability::refusesAccess()` before it calls a folder missing, and a refused folder
reads `NotWritable` with `DirectoryWriteProbe::REFUSED_DETAIL` as its reason. On the Windows
service every surface that shows such a folder names Setup's repair, which grants the
service's account access.

`DirectoryWriteProbeRepository` keeps the verdicts in `runtime.directory_write_probes`. A
verdict is what the running app found about this machine, so it has no place in a backup. A
start stores the verdicts of the app's own directories waiting at most
`SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS` for `runtime.db`, because a worker that waited
the whole busy timeout for each of them while another process held `runtime.db` took minutes to
answer its first page, and a verdict left out is stored at the next start.

| Target | Probed | Missing verdict means | Unwritable means |
|---|---|---|---|
| The app's own directories, from `AppDirectories` | Every boot, by `DirectoryValidator` | Not applicable | An error for databases and runtime, a warning for the rest, and a refusal by name in the feature |
| A library root | When its path is saved on Settings → Libraries | Writable | A warning, and `LibraryWriteAccess` treats the library as read only |

A library root is never probed at boot, on the request path or by a scan. A share's server
may be off, and the probe's file is a change every watcher on the root sees. A probe during
a scan made the app's watcher enqueue the next scan and a Plex autoscan rescan the section,
every few seconds. `LibraryRootWriteVerifier` probes the configured library path that owns
the saved path, through `UnreachableRootGuard`, and a root marked read only is not probed at
all. `RefusedLibraryRecheckDuty` probes again the roots whose last probe was refused. A root
that refuses writes takes no file, and one that refuses only deletes takes at most an hour of
them, until its first is an hour old.

`LibraryRootPresenceDuty` records each configured root that is not there as Missing, every
minute. It asks each root from a child first and leaves a root whose share does not answer within
3 s, or answered only after an earlier pass stopped waiting, for its next pass, because a stat in
the runner of a root on a share a Linux CIFS client has marked down waits 10.24 s. Its detail is `LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL` when the whole drive
does not open. On a Windows service, `MissingLibraryRootHealthCheck` reads that detail to name
each library on a drive letter the service cannot see, as its own row with the share path and
In My Windows Account as the fixes. Everywhere else the root is a missing folder.
NETWORK_STORAGE.md "The rule: a service has no drive letters" explains why.

A feature reads the recorded verdict through `DirectoryWriteAccess` and never probes on the
request path. Transcoded
playback, the backup task, a task that trashes files, and a custom temp placement each refuse
with a message naming the directory and the setting that points at it. The boot probe runs
once, so a directory fixed while the app runs keeps its row until a restart.
DATA_DIRECTORY.md "The boot probe" covers the runtime directory's ownership check.

## The migration gate

A pending, failed, or impossible migration holds every request behind one page.
`App\Web\Services\MigrationGate` runs first in `WebKernel::dispatchRequest()`, before the
settings hydrator, the supervisors, and `AuthGuard`, because each of those reads the database
and the guard reads `users`. It renders through `layout-gate.php`, whose only inputs are
files on disk.

While the state is `running`, every request the gate holds also asks
`MigrationRunnerLauncher::ensureRunning()` for the runner, the page's own poll included. A
restore of a backup from an older version hands its migration off once, from a process that is
past its start, so nothing else starts a runner that was held back by the record of an earlier
start or that ended before it finished. The launcher reads the migration lock and that record,
and starts nothing while either says a runner is up.

`MigrationState` is `<runtime dir>/migration-state.json`, which records `idle`, `running`,
`failed`, `stopped`, `not_backed_up`, `too_old`, or `too_new` with the versions and the step. It also
records `updateBackup`, the backup `SchemaMigrator` made before the first step through the
`UpdateBackup` port, so a retry of a failed step makes no second backup and the failure page
names the one to go back to, while a run that has changed nothing yet and finds that file gone
makes the backup again, and `backupStep`, which says the update made that backup itself. It
records `backupSkipped` when the update made no backup because `skip_update_backup` and
`development_mode` are both on in `config.json`, so the update page and its failure page say
that no backup was made.
`MigrationSnapshot::stepLine()` then counts the backup as step 1, so the progress line, the
status endpoint's `stepLine`, and the failure page name each step by the same number, and a
retry that reuses the backup keeps the count. `not_backed_up` says that backup could not be made, so no step
ran and the database is as the earlier version left it. It is a file rather than a
row, because it must be readable while the database is mid-migration and by a process that
has not opened it. A write falls back from a temp file and rename to a direct write, because
a torn read is treated as idle and no file at all would never engage the gate.

### Who migrates

Under the web tier a pending migration never runs inline. A worker in FrankenPHP worker mode
boots before it accepts connections, so an inline migration is a hang the user cannot
explain, and `php -S` would hang the first request instead.

1. `Bootstrap` asks `MigrationCoordinator` whether a migration is pending and returns early
   if so, before the backfills and the hydrator, which read tables the migration changes.
2. `handOff()` announces the migration in the state file unless it already says `running`,
   then `MigrationRunnerLauncher` starts a detached `bin/migrate.php`. Announcing first means
   the gate engages before the runner touches anything, and not re-announcing keeps the
   runner's own step count on the page.
3. The next request re-enters the boot and completes it once the runner has finished.
4. The server's boot check starts no background runner while a migration is pending, because
   the lease it reads is a table a migration may reshape. `bin/migrate.php` starts it after a
   successful migration, for the server its launcher named, so a server that receives no
   request still gets one.
5. Before it starts the runner, `bin/migrate.php` queues Compress Update Backups through
   `CompressUpdateBackupsLauncher` when a backup from before the update waits uncompressed and
   `backups.compress` is on. The run waits `SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS`
   on its `jobs` row, so the person back from the update page meets a calm Tabularr, and the
   runner's scheduling duty starts it once that wait ends. The compression runs as a task the
   Tasks page shows, which lists the waiting run with the time it starts, and `bin/migrate.php`
   itself ends once the runner has started.

A CLI process runs `migrate()` itself. `MigrationLock`, a reentrant `flock()` on a file under
the runtime directory, lets one process at a time apply steps. The operating system releases
the lock when its holder dies, which a row in the database being migrated could not do. A CLI
process whose schema needs a person exits 1 with the reason.

A failed step is a page to hold still on. `handOff()` leaves a failure, and an update whose
backup could not be made, alone for `SettingsRegistry::MIGRATION_FAILED_RETRY_HOLD_SECONDS`,
then retries once per hold. A fix
shipped by an upgrade therefore recovers without anyone detecting the restart, and the
failure page does not flap.

A step that fails `SettingsRegistry::MIGRATION_TRIES` times in a row stops the update, because a
step that fails each time, as one that runs out of memory does, otherwise started again for ever
and held every page at the same step. `SchemaMigrator` counts the tries in the state file, counts
a run that ended without recording anything as a try too, and after the last one records
`stopped`, which `handOff()` never retries. The state file keeps the reason the last failed try
gave as `lastTryError`, because each start is announced as `running` before the runner takes it,
so the stop gives that reason rather than the plain error, which the announcement clears. A step
that finishes starts the tries and that reason afresh. The page then says at which step the update stopped
and what went wrong, and the way back: the version the database last opened with, which the
migrator reads from `app.last_seen_version` and records as `previousVersion`, the command or steps
that install it on this kind of install from `App\Tools\Provisioning\GoingBack`, which also builds the table of
the manual's "Go back to an older version", and the backup the older version then offers. Its Try
Again button posts to `/migration-try-again`, which `MigrationState::tryAgain()` turns back into
`running` with no tries counted, for a visitor `MigrationGateVisitor` lets read the details. A step
that fails and the stop each write an error that `bin/migrate.php` lands on the Events page,
though its boot ends with exit code 1 before the rest of the script, through the
`$landsEventsOfAnEarlyEnd` flag of `cli_boot()`. `StepWatch` logs each step's time and peak heap
beside `memory_limit`, warns on a step past half of it, and turns a fatal error PHP ends the
process with, such as running out of memory, into a failure that names the step in words.

`SchemaMigrator::clearStaleBlockingState()` clears a recorded
failure once the database is current, so a problem fixed outside the app does not gate it
for ever.

### What still answers

`/migration-status` serves the state file to the gate page's two-second poll, which is a
poll because the realtime hub cannot be relied on before the app is up. It names the backup by
its file name alone and leaves out the text of a failure, through
`MigrationSnapshot::toPublicArray()`, because the gate answers before anyone has signed in and
that text can name folders on the computer Tabularr runs on.

The gate's page shows the text of a failure, and the reason a backup was not made, only to a
visitor `MigrationGateVisitor` lets read it: one on this computer by
`LoopbackRelay::isOnThisComputer()`, one whom the sign-in policy would let in without
credentials, or one whose session was signed in and none of whose own deadlines has passed.
The gate runs before anything reads the database, so the kernel reads the session file without
writing it and deletes a session it minted, and the `users` table is not asked, which leaves a
session whose password was changed since it began able to read the text. Anyone else reads a
sentence that names no folder and says where the text can be read. The failure page also says
when the backup made before the update is no longer at the path the state file records, because
a database the update has partly changed is not backed up again. `/api/health` serves
`HealthResponse`. While the gate is closed the gate answers both itself, so the poll never
reaches the hydrator, the one-time bootstrap's writes, or the process supervisors.

`/api/health` is public and carries no version. Its body holds `ok`, `service`, `status`,
`storage` once the boot probe has run, `time`, and `launch`, which the restart overlay
compares. It answers 200 while a migration runs and 503 when the state waits for a person or
`storage` is `failed` or `full`. `failed` is the start's verdict on the database and runtime
folders, and `full` is `AppDiskSpace` asking their disk each time: under a mebibyte free, or no
file can be made there because every inode is taken. The second needs a write, so each answer
makes and deletes one small file in each of the two folders. `service` names the app, so a probe can tell the app's 503 from a
proxy's. The token-gated `GET /api/v1/system/status` carries the build identity.

## Invariants

| Invariant | Failure it prevents |
|---|---|
| A health check never spawns, connects, or walks | Every page waits on the topbar badge. |
| The health aggregate is never cached | A fault written by another process stays hidden. |
| A stranger's request never counts as a trigger's refused call | Anyone who finds the port can raise a warning on every page. |
| The gate runs before anything that reads the database | The guard or the hydrator reads a half-migrated schema. |
| The coordinator announces before it spawns | The app serves normally for a moment against a database being rewritten. |
| A library root is probed only on a deliberate save | Each scan's probe triggers the next scan. |
| A missing write verdict reads as writable | A fresh install refuses everything until something probes it. |
