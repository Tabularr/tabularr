---
covers:
  - .claude/launch.json
  - tools/preview-server.php
  - tools/preview-server-core.php
  - tools/stand-in-service.php
  - web/router.php
  - tools/dev-server.php
  - bin/render-caddyfile.php
  - Caddyfile.template
  - src/Core/Database/MainDatabase.php
  - src/Core/DevDatabaseOverride.php
  - src/Core/Diagnostics/FrankenPhpRuntime.php
  - src/Core/Diagnostics/AppProcessTableCache.php
  - src/Core/Process/ProcessEnvironment.php
  - src/Core/Process/ProcessSwitch.php
  - src/Core/Http/StandInServices.php
---

# Running the app locally

The app launches on a development machine, queries a realistic database copy, and verifies
changes in a browser. `tabularr` runs against whatever database the data root resolves to,
which on a development machine is normally a copy of a real library. Real data makes
verification meaningful, and writes land in it. Before testing a migration or anything else
that rewrites rows, switch to a disposable copy with `TABULARR_DB_PATH`, which "Isolated local
database" below covers.

The database copy's directory and the ports already taken differ per machine, so nothing in this
repository names them.

## TL;DR

| What | How |
|---|---|
| Run the web app | `.claude/launch.json` configuration `tabularr`, port 8811 |
| Second instance | `tabularr-verify`, port 8321, because some ports fall in a Windows excluded range |
| The main checkout from any worktree | `tabularr-master`, port 8481, serving the main checkout's `web/` |
| The Desktop shape's UI | `tabularr-desktop`, port 8331, described below |
| Production's execution model | `tabularr-worker`, port 8351, FrankenPHP worker mode with its own Mercure hub, described under "Testing both modes locally" |
| A runner, a job, or a connection | `tabularr-private`, port 8371, on a data root of its own, described under "Private data root" |
| A service to connect it to | `stand-in-service`, port 8372, which answers as Sonarr and prints what it receives, and as TMDB under `/3/` and TheTVDB under `/v4/` |
| The website | `site-web`, port 8861, through `site/bin/dev-router.php` |
| The preset website | `presets-web`, port 8862, through `presets/bin/dev-router.php`, which serves the tree that [presets/README.md](../presets/README.md#running-it) builds |
| The feedback website | `feedback-web`, port 8871, through `feedback/bin/dev-router.php`, which serves the tree that [feedback/README.md](../feedback/README.md#running-it) builds and writes each mail to a folder |
| Build or upload a website | `deploy\website.cmd`, double-clicked, which asks which website and what to do and prints the command it runs, as `deploy\build.cmd` does for the packages. [site/README.md](../site/README.md#uploading-the-websites) describes it |
| Open a `php -S` entry | at `http://127.0.0.1:<port>/`, not `localhost`, as "Known limitations" explains |
| Raw command | `php tools/preview-server.php -- php -S 127.0.0.1:8811 -t web web/router.php` |
| Query the database copy | Python and `sqlite3`, opened read-only as under "Which database the app opened" |
| App data root | `<main checkout>/data`, holding config, logs, and runtime state |
| App logs | `<main checkout>/data/logs` |
| Database directory | whatever `db_dir` names, a per-machine value described below |
| Development `php.ini` | loads `pdo_sqlite` as well as `sqlite3`, because the database connection runs on `Pdo\Sqlite`, and `php -m` lists both |

A Claude Code agent starts the server with the browser preview tools, using `preview_start`
with name `tabularr`, then drives and inspects it with the browser pane. A blocking shell
command does not run a persistent development server.

Every app configuration starts through [`tools/preview-server.php`](../tools/preview-server.php).
It sets `TABULARR_DATA_DIR` to the main checkout's data root unless the environment already names one,
and it finds the main checkout from git, so `launch.json` names no path on any machine. A
worktree whose main checkout has no `config.json` yet is refused rather than given an empty
root, and a worktree whose schema steps are not all develop's is refused there, as "A worktree
on the shared copy" below describes.

## Preview isolation

A preview shares the main checkout's data root, whose connections are the maintainer's real
services. So a preview shows pages and does nothing else:

- It sends no request to a connection, a metadata provider, or the update server.
- It runs no job, and it adds none to the queue. A launch answers "This server runs no jobs".
- It leaves the work a new version owes to the next server that runs jobs.
- It starts no background runner, so no schedule, connection check, or folder watch runs.
- It sends no notification and checks no script task.
- It publishes live updates to no hub but its own. `php -S` has none.

Two things look different because of that. A poster that is not in the image cache yet shows as
missing, and the connection dialog's Test button fails with "This server sends no requests".
Icons still come from the two public icon catalogs, because a refused icon would be cached as
missing. Pages still read the disk, and Status and Media Tools still ask each installed media
tool for its version.

`tools/preview-server.php` does this with environment variables that every process it starts
inherits. `App\Core\Process\ProcessSwitch` names the switches and says what each stops. No
package sets one, so an installed app is unaffected.

| Variable | Stops |
|---|---|
| `APP_DISABLE_OUTBOUND_REQUESTS=1` | Every request `HttpClient` sends, except to the icon catalogs and to the addresses `APP_STAND_IN_SERVICES` lists |
| `APP_DISABLE_JOBS=1` | Job launches, the queue drain, notifications, and script task checks |
| `APP_DISABLE_BACKGROUND_RUNNER=1` | The background runner |
| `MERCURE_PUBLISH_ENABLED=0` | Publishing. `tools/dev-server.php` turns it back on for the hub it starts |

Three options, placed before the `--` of a launch configuration, allow more. A request to a real
service needs the maintainer's yes first.

| Option | Allows |
|---|---|
| `--with-services` | Pages send requests. No job runs. |
| `--with-jobs` | Jobs, the queue drain, the background runner, notifications, and requests, as on an installed app. Every job in the shared queue runs, not only the one launched. |
| `--stand-in=<address:port>` | Requests to that address and to no other, even with the options above. It may be repeated. |

The tool also puts `-d ffi.enable=1` after the PHP of every command it starts, because PHP's
default `ffi.enable=preload` keeps FFI off under `php -S`. Without FFI, a preview on Windows asks
PowerShell for the machine's memory on every request, which took 0.8 seconds on an idle Windows
guest and 5 to 16 seconds on a loaded one, and asks `tasklist` whether a process runs. With FFI,
both answers come from kernel32, as they do under FrankenPHP. A `-d ffi.enable` that a launch
configuration gives itself comes later on the command line and wins.

A temporary launch configuration keeps `tools/preview-server.php` as its first argument. A bare
`php -S` or `tools/dev-server.php` on a data root starts the background runner and reaches every
connection of that root, as an installed app does.

## Private data root

A runner, a job, or a connection is tested on `tabularr-private`. It serves this worktree on a data
root of its own, `tabularr-preview-data/<worktree folder>` under the system temp directory, with
jobs allowed and requests held to the stand-in on port 8372. Setup and the Detect button ask this
computer's default Sonarr, Radarr, and Plex ports, so an unlimited private root would still reach
real services. The folder is outside the checkout, and the first start creates it as a new install.
Its `config.json` names the preview's own port, so the runner never calls an installed app on the
default one.

1. Start `tabularr-private` and open `http://127.0.0.1:8371/`.
2. Start `stand-in-service`. It answers a connection test on port 8372 and replies with an empty
   list to everything else.
3. In Settings → Connections, add a Sonarr connection at `127.0.0.1`, port 8372, with any key.
4. Read what the app sent in the stand-in's output, which lists every request. A second stand-in
   on another port needs its own `--stand-in` option.
5. Stop both servers. Delete the worktree's folder under `tabularr-preview-data` to start over
   as a new install. A new root's `config.json` names the preview's port and starts read only, as
   a new install does, and it turns on `development_mode` and `skip_update_backup`, because the
   root holds throwaway data, so an update on it makes no backup first.

The stand-in also answers a path under `/3/` as TMDB and one under `/v4/` as TheTVDB: a title,
its seasons and episodes, an ID search, a name search, TheTVDB's login, and the connection test
of each, TMDB's `/authentication` and TheTVDB's `/genders`, so a save on the Connections page
passes its test against the stand-in as it does against the real service. A provider client
reaches it only when a measurement points the client's base address at it. Three variables
shape its answers. `STAND_IN_RECORDS` names an SQLite file of the records to serve, which
`tools/stand-in-service.php` describes, and with none every ID is a record named after itself.
`STAND_IN_DELAY_MS` holds each answer for the service's answer time, and
`STAND_IN_LIMIT_PER_SECOND` answers 429 past the service's own limit.

Never copy the main checkout's `config.json` or database into that folder, because they name the
real services and `tabularr-private` runs jobs. A copy of the database belongs on a root of its own
that runs none, as "A worktree on the shared copy" below describes. To test on seeded rows, run `tests/Visual/prepare-fixture.php` with
`VISUAL_FIXTURE_DIR` set to a scratch folder and `VISUAL_PORT` to the preview's port. Then pass the
folder with `--data-root=<folder>` and set `TABULARR_DB_PATH` to its `tabularr.db`.

A data root a tool makes for itself names port 1, which no Tabularr serves on. Tabularr publishes
its events to the Mercure hub at the port its `config.json` names, and a `config.json` that names
none takes the default, 7676, which is the port of the Tabularr installed on the same computer, so
a script that boots Tabularr on a copied root would send its task events to that install's hub.
`App\Config\ScratchDataRoot::config()` sets the port, and a benchmark snapshot of
`tools/table-bench.php` and the root a test boots Tabularr on are written through it. It also turns
on `development_mode` and `skip_update_backup`, so an update on such a root makes no backup first,
as [Skipping the backup before an update](#skipping-the-backup-before-an-update) says. A script of
your own that copies a `config.json` onto a scratch root runs it through that method too.

The runner's schedules run on a private root too, and so do the media tools' version checks. A
preview on `php -S` publishes nothing even with `--with-jobs`, so use `tabularr-worker` with
`--data-root` to test live updates.

## A worktree on the shared copy

The main checkout's data root names a database copy that every checkout on the machine shares,
and the maintainer replaces that copy with a fresh copy of a real library from time to time,
usually at an older schema than develop. A worktree's code there, in a preview or in a script that
a session runs with `TABULARR_DATA_DIR` at that root, may bring the copy up to its own schema only
with the schema steps develop has, as the main checkout would, because a step develop does not
have leaves the copy at a schema no other checkout reads. Two branches can each hold a different
step with one number, so each main and runtime step's file is compared with develop's file at the
same path, not the numbers, and with master when develop does not exist.

The data root and the copy say so themselves. `tools/preview-server.php` writes `shared-copy.json`
into the main checkout's data root and into the folder of its database copy, the folder its
`db_dir` names, whenever it starts a preview there, from the main checkout or from a worktree, and
the file names the main checkout as the checkout whose code owns the copy. Every start, web or
command line, reads the file in the folder of the database it opens and, when that folder has
none, the one in its data root, so another data root whose `config.json` names the copy's folder in
`db_dir` is held as the main checkout's root is. A start that meets the file asks
`App\Core\Database\Migration\SharedCopyGuard` before anything opens the database, and the guard
holds code from any other git checkout to the rule above. A data root and a database folder
without the file, which are every install's, are never held, and neither is an installed app's
program folder, which is not a git checkout. A main checkout whose data root has never served a
preview gets both files by hand, with the main checkout's folder in place of `<main>` and the
folder its `db_dir` names in place of `<db dir>`:

```bash
echo '{"reference_checkout": "<main>"}' > "<main>/data/shared-copy.json"
echo '{"reference_checkout": "<main>"}' > "<db dir>/shared-copy.json"
```

The copy is the one store of its libraries and connections, as on every install, so a held start
that may open it, because the copy is at its schema or every step is develop's, reads them from the
copy and imports nothing of its own data root into it. A data root that names the copy and holds no
`shared-copy.json` of its own, which `OtherRootsCopy` tells, imports neither its `config.json` nor
its `libraries-and-connections.json` into the copy, and starts no background runner, so the main
checkout's data root alone runs schedules and the folder watcher on the copy. Libraries and
connections a person saves on a preview's settings pages are written into the copy's tables, as a
save on any root writes its database.

| A worktree's code on the shared root | What happens |
|---|---|
| Every step is develop's, and the copy is at the code's schema | It starts, and nothing changes the copy. |
| Every step is develop's, and the copy is older | It starts, and it brings the copy up, with the backup before the update, as the main checkout would. |
| A step develop does not have, or has in another form | It does not start, and it names each such step and both schemas. |
| A copy newer than the worktree's code | It does not start, and it names both schemas. Merging develop is the fix. |
| `TABULARR_DB_PATH` names another database at another schema | It does not start, because updating that database would write its backup into the shared root and remove backups there by the rows it holds. |
| Another data root's `config.json` names the copy's folder in `db_dir`, or its `TABULARR_DB_PATH` names the copy | It is held as on the shared root, by the file in the copy's folder, it imports nothing of that root's files into the copy, and it starts no background runner. |
| The main checkout brings the copy past the code of a preview that is running | The next request answers 503 with the page that says why. |
| An older copy is swapped in while a worker preview runs | The next request starts the worker again, which brings the copy up as its own start would, when every step is develop's. |
| A merge changes the worktree's steps while its preview runs | The next start compares them again. A `php -S` preview starts again at every request, and a worker preview restarts when a file changes. |

"It does not start" looks different at each entry point. The preview tool refuses before it starts
the server, a server that is already running answers every request with 503 and the page "This
preview leaves the shared database copy alone", with `/api/health` status `shared_copy_held`, and a
script such as `bin/migrate.php` or `bin/run.php` exits with code 1 and writes the reason to its
log. None of them opens the database, starts `bin/migrate.php`, makes a backup, or runs backup
retention. A worker preview, `tabularr-worker`, reads the copy's two schema versions at every
request and compares the steps again only when those or the step files' modification times change,
so it costs one read-only open of each database file per request. The main checkout's own previews
and scripts, and `tabularr-master`, which serves the main checkout's code, are not held, because
the copy is theirs. Their worker reads the two versions at every request too, so when a person
swaps in an older copy while it runs, the next request starts the worker again and brings the copy
up with every step, with the backup before the update, rather than serve it at an older schema
until a restart. Never update, restore, or prune the shared copy or its backups by hand from a
worktree.

A worktree with a step develop does not have runs on a private data root that holds its own copy:

1. Pick a folder under the system temp directory, and copy the database pair into its
   `databases` folder with SQLite's backup, which reads a copy another preview has open in full.
   With `<db dir>` the directory the main checkout's `db_dir` names, and `<folder>` the new one:

   ```bash
   python -c "import sqlite3,os;os.makedirs('<folder>/databases',exist_ok=True);[sqlite3.connect('file:<db dir>/'+f+'?mode=ro',uri=True).backup(sqlite3.connect('<folder>/databases/'+f)) for f in ('tabularr.db','runtime.db')]"
   ```

2. Add a launch configuration for the session, which is never committed: the `tabularr` entry
   with `--data-root=<folder>` before the `--` and a free port in place of 8811.
3. Start it. The first start writes the folder's `config.json`, which names the preview's port,
   starts read only, and turns on `development_mode` and `skip_update_backup`, so bringing the
   copy up makes no backup. Its `db_dir` stays blank, so the folder's own `databases` copy opens.
   A `config.json` copied from the main checkout names the shared copy's folder instead, and the
   start is then held as on the shared root. No option before the `--` allows requests or jobs, which matters here,
   because the copy holds the real connections, schedules, queued jobs, and notification targets.
   A script runs on the same folder with `TABULARR_DATA_DIR` set to it.
4. Stop the preview and delete the folder when the check is done.

## The Desktop shape

Two surfaces are worded differently under the Desktop shape: the Settings → Schedules note
about nothing firing while the Server is stopped, and the topbar power menu saying Quit rather
than Shut down. Both key off `APP_INSTALL_SHAPE`, which only a packaged install normally sets.
The `tabularr-desktop` configuration sets it, plus `APP_LIFECYCLE_SUPERVISED=1`, without which
the power menu renders as unavailable. It is the only way to see those surfaces without building
an installer.

Settings → Desktop is not one of them. That page is gated on finding a shell to talk to rather
than on the shape, because the server renders the same HTML either way. A browser tab pointed at
this configuration shows the "these settings live on that computer" note instead. To drive the
real controls, run `TabularrShell.exe --port=8331`. The window reads and writes its own
throwaway settings file under `%TEMP%`, refuses to touch the installed app's, and always
resolves the port to `127.0.0.1`.

Nothing watches the intent file under that configuration, so pressing Quit or Shut down writes
`<data root>\runtime\power-intent` and stops nothing. `run-app.ps1` clears a stale intent before
every launch, but delete it before starting a real supervisor against the same data root. See
[DESKTOP.md "Closing"](DESKTOP.md#closing).

## Which database the app opened

Nothing in `launch.json` names a database or a path. `tools/preview-server.php` sets only
`TABULARR_DATA_DIR`, and the database path resolves from there: `db_dir` from `config.json` if non-empty, else the data-root default
`<data root>/databases`, through `Config::getDbDir()`.

`db_dir` is a per-machine value. `config.json` lives inside the data root, so it is not in the
repository and not part of a deploy. The production server keeps its own, where the key is `""`
and the databases sit at the data-root default. A development machine holding a copy of a real
library sets the key to that copy's directory:

```json
"global_config": { "db_dir": "<absolute path to the database directory>" }
```

A development machine's `config.json` is never uploaded to the server, because it plants a
Windows path in the server's config.

The failure says nothing, so assert a row count. With a blank `db_dir`, or a worktree server
that lacks `TABULARR_DATA_DIR`, the app creates and opens its own empty `tabularr.db` under the data root.
Every page then renders correctly and every list is empty, which looks like a filter that matched
nothing. Settings → Database shows the resolved directory read-only as "Database directory".
Confirm it holds real data before believing any browser verification:

```bash
python -c "import sqlite3;c=sqlite3.connect('file:<db dir>/tabularr.db?mode=ro',uri=True);print(c.execute('select count(*) from media_files').fetchone()[0])"
```

Six figures is a real library, and single digits or zero is a development database.

Booting locally against a real library migrates it. `SchemaMigrator` runs on boot and upgrades
the file in place whenever `PRAGMA user_version` trails `SCHEMA_VERSION`, which is a write to a
multi-gigabyte file with no prompt. A worktree's preview on the main checkout's data root does it
only with develop's schema steps, and so does a script run there from a worktree, as "A worktree
on the shared copy" above says. Anywhere
else, check the gap before the first boot after a schema change, and back up, or switch to a
disposable copy as below:

```bash
python -c "import sqlite3;c=sqlite3.connect('file:<db dir>/tabularr.db?mode=ro',uri=True);print(c.execute('pragma user_version').fetchone()[0])"
```

## Isolated local database

`TABULARR_DB_PATH` overrides the database path for one process, whatever the data root says.
`MainDatabase::PATH_ENVIRONMENT_VARIABLE` names it. `tabularr` does not set it and reaches the
real database through the data root's `db_dir`. It is the right tool for a migration test from the
main checkout, where the real file must not be touched. A worktree's preview on the main
checkout's data root refuses a `TABULARR_DB_PATH` at another schema than its code's, because the
update would write its backup into that root and remove backups there by the rows the copy holds,
so a worktree runs a migration test on a private data root, as "A worktree preview on the shared
copy" says. Point it at `var/local/tabularr.db`, and the attached
`runtime.db` opens from that same directory. Both files and all SQLite sidecars are ignored by
Git. `SCRIPTS_DEV_DB_PATH` sets `TABULARR_DB_PATH` for a process that has none, when the file it
names exists.

Copy the pair under test into `var/local` first, so each worktree migrates its own disposable
copy. A database below `SchemaMigrator::MIN_SUPPORTED_VERSION` is too old to migrate, so the
copy comes from a supported version. With a missing file the app builds a new empty
database, or stops when the data root has libraries and has opened a database before. Nothing
falls back to the real one.

```powershell
New-Item -ItemType Directory -Force .\var\local | Out-Null
Copy-Item <source dir>\tabularr.db .\var\local\tabularr.db -Force
Copy-Item <source dir>\runtime.db .\var\local\runtime.db -Force
Set-ItemProperty .\var\local\tabularr.db -Name IsReadOnly -Value $false
Set-ItemProperty .\var\local\runtime.db -Name IsReadOnly -Value $false
```

Never launch the application against a protected original.

For a raw command, set the override in the same PowerShell session first:

```powershell
$env:TABULARR_DB_PATH = (Resolve-Path .\var\local\tabularr.db).Path
php tools/preview-server.php -- php -S 127.0.0.1:8811 -t web web/router.php
```

`Resolve-Path` fails when the expected copy is missing, so the server never starts against
another file.

## Verifying a fresh install

Some behavior exists only before the first library is added: the Media Table's "No libraries
configured yet." overlay, Settings → Connections' empty state, and whatever `config.json` is
seeded with from `src/Config/.config.json.template`. A populated library hides every one of
them, so the live-copy setup above cannot verify this class of change.

Point `TABULARR_DATA_DIR` at a directory that does not exist yet, and the app builds a new data root on
the first request. It writes a `config.json` from the template minus the pinned directories, and
because the template's `db_dir` is `""`, a new empty `tabularr.db` under `<root>/databases`.
Nothing touches the live copy.

```powershell
$env:TABULARR_DATA_DIR = "C:\Windows\Temp\media-freshinstall"
php tools/preview-server.php -- php -d memory_limit=1G -S 127.0.0.1:8365 -t (Resolve-Path .\web).Path (Resolve-Path .\web\router.php).Path
```

The same thing as a launch configuration is one entry with `"env": {"TABULARR_DATA_DIR": "<throwaway>"}`.
The document root is absolute, because a relative one serves the main checkout from a worktree.

Delete the directory between runs, because a second boot against it is no longer a fresh
install. Assert the emptiness, because every other data-root mistake also renders every page
with empty lists:

```bash
python -c "import sqlite3;c=sqlite3.connect('file:C:/Windows/Temp/media-freshinstall/databases/tabularr.db?mode=ro',uri=True);print(c.execute('select count(*) from media_files').fetchone()[0])"
```

Zero here is the point. Six figures means `TABULARR_DATA_DIR` did not take and the page shows the live
library.

## How it works

- Production runs FrankenPHP worker mode, and so does `tabularr-worker`. The other
  configurations use PHP's built-in server with [`web/router.php`](../web/router.php) as a
  development-only router. It serves static files directly and routes everything else through
  `web/index.php`.
- All user data resolves under the data root, which defaults to `data/` in the checkout, as
  [DATA_DIRECTORY.md](DATA_DIRECTORY.md) describes. `config.json` is not in the repository, so
  the first start of a fresh checkout creates the root and a config from
  `src/Config/.config.json.template`, an empty install. A worktree's preview server gets the main
  checkout's `data/` from `tools/preview-server.php`, or it would come up on its own empty database. The startup
  banner's `Data Root:` line prints the active path.
- `RuntimeDatabase` derives its directory from the active `MainDatabase`, so a main-database
  override also isolates the attached `runtime.db`.

## Known limitations of the local dev server

- There is no Mercure hub. `router.php` answers `/.well-known/mercure` with a 204, so task
  progress and scan-state updates rely on the sanctioned fallback poll or a manual refresh.
- Every dynamic request costs about 570 ms on Windows, and that is the floor. The built-in
  server builds a fresh DI container for every request, and the cost is uniform across every
  route, a 404 included. `AppMemoryProbe` reads the process table through kernel32 over FFI,
  which the preview server's `-d ffi.enable=1` allows and which takes tens of milliseconds. A
  server started without that switch asks `Get-CimInstance Win32_Process` through PowerShell,
  which costs about 1.2 s. Either answer is kept in `runtime/process-table.json` through
  `App\Core\Diagnostics\AppProcessTableCache` for
  `SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS`. When a Windows page is slow here,
  count PowerShell spawns first. Opcache measured no change.
- It is single-threaded, so a slow request blocks every other request. A queue of parallel
  requests is the server, not an application concurrency problem.
- Opened as `localhost` or `<name>.localhost`, every connection waits about 300 ms. The browser
  tries IPv6 `::1` first, the server listens on `127.0.0.1` alone, and the browser falls back to
  IPv4 after its 300 ms timer. The built-in server closes the connection after each response, so
  all of a page's roughly 250 requests pay it, six at a time. The Media Table measured 17 s at
  `localhost`, 24 s at `<name>.localhost`, and 4.2 s at `127.0.0.1` on the same server. On Windows
  `php -S [::]:<port>` listens on IPv6 alone, so no single address serves both. Open the page at
  `127.0.0.1`, or use `tabularr-worker`, which listens on both and keeps connections open.
- The library-statistics launch delay works here too. A stale library stats panel waits
  `SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS` before POSTing its compute request.
  The wait is an htmx `load delay:…` timer in the browser, so it applies identically under
  `php -S` and worker mode, and no PHP process sleeps for it. The panel's stale re-fetch runs at
  `SettingsRegistry::LIBRARY_STATS_STALE_POLL_SECONDS`, which is above the delay on purpose. The
  swap replaces the delayed element and restarts its timer, so a faster poll would keep the
  statistics from ever launching. `LibraryStatsPanelStaleComputeTest` holds that ordering.
- The Media Tools Install button cannot complete under a development PHP. Settings → Media Tools
  renders the card, the button queues `install-external-tools`, and the worker runs the real
  installer. The download fails on `unable to get local issuer certificate (20)` whenever the CLI
  `php.ini` sets neither `curl.cainfo` nor `openssl.cafile`. The shipped Windows runtime stages
  `cacert.pem` and points both at it. Extraction also needs `7za.exe`, through `TABULARR_7ZA` or
  the copy under `runtime/7zip/` that only a real install has. The failure path is verifiable
  locally end to end, and the success path belongs to a VM install. Turning off certificate
  verification is not a fix.
- The Mercure subscriber cookie is not exercised by `php -S`, for the same reason the hub is
  short-circuited. The cookie is still issued and can be inspected, but nothing consumes it. The
  next section covers running a real hub. See [SECURITY.md](SECURITY.md).

## Running a real Caddy / Mercure hub locally

A development machine needs no separate Caddy. FrankenPHP embeds Caddy, so a local FrankenPHP
build reports its Caddy version alongside its own, and hub behavior is testable here rather
than deferred to a deploy.

Two things matter before it works:

- Antivirus deletes `frankenphp.exe` and `libwatcher-c.dll` as a heuristic false positive,
  since they are a Go binary and an unsigned native DLL, and leaves the rest of the bundle. A
  missing exe is the sign. Restore it from quarantine and add a folder exclusion for the
  FrankenPHP directory. `libwatcher-c.dll` is a load-time import, so the exe does not start
  without it even when the Caddyfile has no `watch` directive.
- The production `Caddyfile` cannot run on a development machine as it stands, because `root`
  points at the production install path. `validate` still checks the syntax and reports only
  that missing root:

```bash
<frankenphp path>/frankenphp.exe validate --config Caddyfile --adapter caddyfile
```

For hub questions, run the `mercure` block standalone, with no PHP and no database, so it
isolates hub authorization from the app. Copy the block verbatim from the real `Caddyfile`, with
the same keys, the same `subscriptions`, and `anonymous` still absent, into a scratch file on a
spare port with `auto_https off`, then:

```bash
<frankenphp path>/frankenphp.exe run --config Caddyfile.hubtest --adapter caddyfile
```

Mint tokens with the app's real `MercureJwtSigner` rather than reimplementing JWT signing,
because a hand-rolled token proves only that the test agrees with itself. Then check all four
directions.

| Request | Answer |
|---|---|
| No cookie | 401 |
| A valid cookie | 200 `text/event-stream` |
| A token signed with a key the hub does not hold | 401 |
| A publisher JWT publish | 200 |

The wrong-key case gives the others their meaning, because without it a 200 cannot tell a
validated token from a hub that accepts everything.

Set `export MSYS_NO_PATHCONV=1` when driving this from Git Bash, or a URL path in a curl argument
is rewritten into a Windows path.

This does not cover TLS, which flips the cookie's `secure` flag, a reverse proxy, or a
cross-origin `mercure_subscribe_url`. Those remain deployment checks.

## Server knobs, and running with worker mode off

The Caddyfile is generated. Edit the `server.*` keys in the data root's `config.json`, whose
meanings and bounds `App\Config\SettingsRegistry` declares, or edit `Caddyfile.template` for
anything structural, then:

```bash
php bin/render-caddyfile.php --write
```

`--check` exits non-zero when the Caddyfile on disk and `config.json` disagree, and
`CaddyfileConvergenceTest` enforces the same in the suite. The Caddyfile is not committed,
because it inlines the Mercure publisher and subscriber JWT keys. `Caddyfile.template` is the
tracked source and every install renders its own, so a fresh checkout has no Caddyfile until the
command above runs, and the convergence test skips until then. The hub is served by the same
site, and the app publishes to it on `server.port`, so the port is the one setting to change.
`TABULARR_WEB_WORKERS` and
`TABULARR_PHP_THREADS` win over `server.worker_count` and `server.php_threads`, through
`WebServerSize`.

Setting `server.worker_mode` to `false` drops the `worker` block. Both modes serve correctly,
and classic mode costs about 5 times the per-request latency, about 250 ms against about 46 ms on
the folder view, because nothing persists between requests.

That figure is the idle case and understates the cost under load. Classic mode on a live server
during a library scan leaves the app unresponsive, for two structural reasons:

- Every request pays a full `Bootstrap::initialize()`, which runs the schema migrator and
  several guarded backfills, all of which touch the database. During a scan SQLite is under
  sustained write load, so that boot work queues behind it.
- Every request opens a cold SQLite connection, and its page cache, `library_cache_size_mb`
  at 16 MB on Automatic, starts empty and dies with the process. A worker keeps one warm.

Worker mode off is a debugging tool rather than a supported production mode. It isolates a
suspected cross-request state bug on an otherwise idle instance.

### How the mode is detected, and why it is not a check

`web/index.php` tests nothing to decide. If the FrankenPHP extension is loaded it enters the
worker loop. If the process is not a worker, the first `frankenphp_handle_request()` call throws
before serving anything, and the request is served directly instead.
`App\Core\Diagnostics\FrankenPhpRuntime::confirmWorkerMode()` records what happened, so
`/partials/mem-widget-panel` reports observed fact rather than a guess.

Two detectors do not work.

| Detector | Why it fails |
|---|---|
| `function_exists('frankenphp_handle_request')` | The extension registers it, so it is true in classic mode too, and calling it there throws on every request. |
| `getenv('FRANKENPHP_WORKER')` | FrankenPHP 1.12.6 sets it and the deployed build does not. A real worker then never reaches the loop, FrankenPHP kills it, and the server refuses to start. |

The failure directions are not symmetric, which is the reason for the current shape. Guessing
classic while running as a worker takes the site down, and guessing worker while running classic
costs one catchable exception. So the detector never stands between the server and its request
loop.

The generated `worker` block sets `env APP_FRANKENPHP_WORKER 1` as a hint, which lets the
scheduler and watcher start at worker boot instead of on the first request. A deployment whose
Caddyfile lacks that line serves normally and starts background work on first traffic.

### `getenv()` in a worker is case-sensitive, and Windows names are not

Windows folds case on environment variable names but stores whatever spelling put them there, and
the two ways a process gets an environment disagree. An interactive shell hands its children
`PATH`, and the Service Control Manager builds a service's block from
`HKLM\SYSTEM\…\Session Manager\Environment`, where the value is registered as `Path`.

The CLI runtime resolves either spelling, and the worker runtime does not. Measured against the
bundled FrankenPHP, same binary, same script, only the spelling in the block differing:

| Block spells it | `cli` | `frankenphp` worker |
|---|---|---|
| `PATH` | both spellings resolve | `getenv('PATH')` resolves, `getenv('Path')` returns false |
| `Path` | both spellings resolve | `getenv('PATH')` returns false |

On a Windows service install, `getenv('PATH')` therefore returns `false` in the web process on a
machine that has a PATH, and nothing errors. The web process then reports every external tool
missing while the CLI task workers run them.

Read OS-named variables through `App\Core\Process\ProcessEnvironment::get()`, which folds case on
Windows and only there, since on POSIX `path` and `PATH` are two variables.
`ProcessEnvironmentTest` fails the build on a raw `getenv('PATH'|'PATHEXT'|'NUMBER_OF_PROCESSORS')`
anywhere in `src/`. The app's own variables, `TABULARR_DATA_DIR`, `APP_LAUNCH_ID`, and `MERCURE_*`, are
spelled by this project's own installers and supervisors, so they keep using plain `getenv()`.

A development machine shows none of this. An interactive shell spells it `PATH`, and PHPUnit runs
on the CLI SAPI, which resolves either. Only a service install in a browser shows it.

### Testing both modes locally

`tabularr-worker` runs the checkout under FrankenPHP worker mode through
[`tools/dev-server.php`](../tools/dev-server.php):

```bash
php tools/preview-server.php -- php tools/dev-server.php --frankenphp=<frankenphp.exe> --port=8351 --watch
```

Without `--frankenphp` it runs `%USERPROFILE%\.frankenphp\frankenphp.exe`, the folder
`deploy/build.ps1` takes the bundle from.

It renders `Caddyfile.template` with the data root's `server.*` and Mercure keys, so the server
is production's except where it listens and how it stops.

- It listens on port 8351 on loopback alone, over IPv4 and IPv6, with Caddy's admin endpoint
  off, because a stop ends the process.
- Worker mode is on even where the data root's `server.worker_mode` turns it off, and a stop
  waits one second for open connections.
- The Mercure hub is on the same port, and the app reaches it through `MERCURE_HUB_URL`, which
  wins over the address the app builds from the data root's `server.port`. The hub keeps its history in
  `caddy-data/mercure-history.db` of the checkout's own folder under the system temp directory,
  `tabularr-dev-server/<checkout folder>-<hash>`, because worktree previews share one data root
  and two hubs cannot hold one history file.
- `--watch` restarts the workers when a PHP file changes. Edited CSS and JavaScript reach the
  browser without a restart, because every asset URL carries a hash of its file's contents, which
  the server reads again when the file's modification time or size moves.
- The rendered Caddyfile and `php.ini` land in that same folder, because the data root's own
  copies belong to the installed app, and a start renders them again.
- A server an earlier start left running is stopped first. A second start of the same checkout
  replaces the first one even on another port, because both write the one Caddyfile in
  the checkout's folder, so one checkout runs one dev server at a time.
- The server ends with every process it started, the background runner among them, once the tool
  or the program that started it ends, because `tools/dev-server-watch.ps1` watches both. A
  preview stopped by ending its own process alone otherwise left the server answering the next
  preview on its port from the old code. A program that is already gone when the watch begins,
  such as a script that ends with `Start-Process`, is left out, so the watch keeps to the tool.

The same Media Table loads in 1.7 s warm, against 4.2 s for `php -S` at `127.0.0.1`. The worker
boots the app once, the hub serves live updates, and one connection carries the whole page.

A bundled FrankenPHP ships no `php.ini` and loads no extensions. The app needs sqlite3,
pdo_sqlite, curl, mbstring, intl, and ffi at minimum, and without them every request answers 500
with `Class "SQLite3" not found`. The tool renders `deploy/php.windows.ini` for the bundle through
`deploy/render-php-ini.ps1` and points PHPRC at it. A bundle without `cacert.pem` beside it fails
every outbound HTTPS request, and the render says so.

`/partials/mem-widget-panel` reports "Worker mode: enabled" or "disabled" from the same single
authority the entry point uses, and the startup banner in the server log says the same.

## Authentication while developing

Authentication ships off, as `security_authentication_method: "none"`. To work on it:

- Turn it on under Settings → Security → Forms (Login Page), set a username and password, and
  Save. The save signs the current session in, so the browser is not sent to `/login`.
- Turn it off again on the same page, or set `security_authentication_method` to `"none"` in the
  data root's `config.json`. A worker-mode server needs a restart to read that edit.
- That `config.json` edit is the escape hatch after a lockout. See
  [SECURITY.md](SECURITY.md#lockout-recovery).
- To skip the prompt on a development machine without disabling auth, set Authentication
  Required to Disabled for Local Addresses. Requests from `127.0.0.1` then pass through.

When curl-testing the login flow from Git Bash, export `MSYS_NO_PATHCONV=1` first. MSYS rewrites a
path-shaped argument such as `returnUrl=/settings/security` into a Windows path,
`C:/Program Files/Git/settings/security`, before curl sees it, and the result looks like the app
ignoring `returnUrl`. Query-string parameters survive and request bodies do not, and that
asymmetry is the tell.

## Development mode — the developer-facing surfaces

The app hides its developer surfaces unless the install says it is a development install. The
switch is one `config.json` key, off by default, because a shipped install is not a development
install:

```json
"global_config": { "development_mode": true }
```

Edit the data root's `config.json`, which [DATA_DIRECTORY.md](DATA_DIRECTORY.md) locates, and
reload. No restart is needed, because `ConfigSettingsHydrator` refreshes the `CONFIG_GLOBAL`
overlay on every request, so a long-lived worker picks it up on its next hit.

It gates these surfaces:

| Surface | Off | On |
|---|---|---|
| `/settings/developer`, the raw `app_settings` dump | 404 | the page |
| `/ui/settings`, its JSON twin with the same handler | 404 `{"ok":false}` | the rows |
| Settings sidebar, Developer | absent | present |
| Topbar memory panel | total, per-process sizes, breakdown numbers, the release button | adds PIDs, the `memory_limit` and PHP arena section, the metric caveat, the PHP, SQLite, and worker-mode table, and the per-component explanations |
| PHP's own warnings and notices, `display_errors` | logged only | logged and written into the response |

The memory panel's trim applies in both states of Settings → General → Memory Breakdown in the
widget. With the breakdown on, the component table keeps its labels, sizes, and shares and drops
the per-row commentary. Measured on a Windows 10 host: 398 characters of panel text with the flag
off, and 1729 with it on.

The `display_errors` row is why the flag reaches PHP's ini, through `ErrorVisibility`, applied per
request beside the `$developmentMode` global. Left on unconditionally, a shipped install renders
`Warning: proc_open(): CreateProcess failed … on line 257` into the middle of a mediainfo panel.
Off loses nothing, because `log_errors` stays on with no `error_log` destination, so PHP hands the
message to the SAPI's logger. Under FrankenPHP that is the service stderr the packaged install
captures to `tabularr.server.err.log`, which the log viewer lists. The CLI is exempt, because a
`bin/` script's stderr is read by the operator who ran it, and a worker's output is redirected
into that task's log.

The flag lives in `config.json` rather than `app_settings` because `config.json` is per machine.
It is not in the repository and not part of a deploy, and both the settings import and a database
restore skip file-backed keys. Restoring a development machine's database onto another install
therefore cannot turn it into a development install, which a database-backed key would. It also
keeps the flag out of the raw settings dump that the flag gates.

Read it in code with `Config::fileSettingBool('development_mode')` rather than `settingBool()`,
which resolves through `app_settings` and returns the registry default of off whatever
`config.json` says. Views read the `$developmentMode` template global, set once per request in
`WebRuntimeBootstrapper::beginRequest()`, and never latch it on a long-lived object.

The route gate is not access control. `AuthGuard` has already rejected a request with no session
before the router runs, and this decides only whether the feature exists here. The route stays
registered either way, so `RouteAuthCoverageTest` keeps seeing it and it stays gated like every
other route.

## Skipping the backup before an update

An update that changes the database copies it and checks the copy before its first schema step,
which takes minutes for a large database, and on throwaway data that time buys nothing. A data
root whose `config.json` turns on both keys skips the backup:

```json
"global_config": { "development_mode": true, "skip_update_backup": true }
```

`skip_update_backup` alone does nothing, so an install whose owner turned on development mode by
hand still backs up, and no file Tabularr ships sets it, which `ShippedFilesSkipNoUpdateBackupTest`
holds. Like `development_mode`, only a person editing `config.json` changes it, and a settings
import or a database restore never carries it. `App\Backup\PreUpdateBackup::skippedBecause()`
reads both, and an update that skips writes one line to the log at Info that says why, and the
Updating the Database page says that no backup was made, while the update runs and if it fails.

These roots set it, because each holds throwaway data:

| Root | Set by |
|---|---|
| A preview's private root, `--data-root` on a new folder | `PreviewServer::privateConfig()` in `tools/preview-server-core.php` |
| A benchmark snapshot and the root a test boots Tabularr on | `App\Config\ScratchDataRoot::config()` |

The main checkout's data root is left out, because its database is the maintainer's working copy
of real data, and a preview on it backs up before an update as an install does.

## Sending TMDB's requests to a stand-in

A lab guest holds no provider key and reaches no TMDB, so a fetch from TMDB fails there and a
title's text never changes. A development root can send TMDB's v3 requests to a stand-in that
answers them instead, which shows on a guest that a fetch that changes a title's text reaches
Plex:

```json
"global_config": { "development_mode": true, "development.tmdb_base_url": "http://127.0.0.1:8099/3" }
```

The address counts only while `development_mode` is on too, and only an `http` or `https`
address with a host counts, so anything else leaves TMDB's own. Every request carries the TMDB
key of the connection or of the build to that address, so only a person editing `config.json`
sets it, and a settings import or a database restore never carries it. The connection's Test
button and every fetch read it on each request, through
`App\Connections\Tmdb\TmdbAddress::baseUrl()`. A build without provider keys sends no request
until the TMDB connection has a key, so give the connection any key the stand-in accepts.
Pictures still come from TMDB's image host, which the stand-in does not answer.

## Startup banner — what the app logs when it boots

Starting the server writes an identity block to `app.log`, `index.log`, and stderr, like the
header Plex Media Server and Kometa print at boot. A container's stderr gets one line that names
the build in its place, as PACKAGING.md "A container's log" says:

```
|==================================================================================================|
|                                       Tabularr v0.1.0-beta                                       |
|==================================================================================================|
|     Runtime: PHP built-in development server — one request per execution                         |
|     PHP: 8.5.7 (SAPI: cli-server, memory_limit: 1G), SQLite 3.51.3                               |
|     Database: C:\…\var\local\tabularr.db                                                         |
|     Background Services: background=[BackgroundLauncher] Background runner launched (pid=549688).|
```

Paths print as the filesystem resolves them. A configured `/srv/tabularr/logs` shows as
`C:\srv\tabularr\logs` on Windows, and a worktree serving the main checkout shows at a glance.

A value too wide for the box wraps rather than running past the right edge, indented under the
value column. Nothing is truncated, and a path, which has no spaces, breaks only after a `/` or a
`\`, so the pieces concatenate back into the original.

- Under FrankenPHP it is written at boot, before any request, so a deployment dates its own boot
  correctly however long it waits for traffic. Boot cannot know whether it runs as a worker or in
  classic mode, because the two are indistinguishable until `frankenphp_handle_request()` is
  attempted and the attempt blocks until traffic arrives. Where the worker marker is not visible
  at boot, the `Runtime:` line reads "FrankenPHP — worker or classic mode; the first request
  confirms which", and the first request logs one `[web] Runtime confirmed: …` line. The built-in
  development server and PHP-FPM have no boot pass, so there the banner appears on the first
  request.
- It is written once per operating-system process rather than once per request.
  `ProcessBootLatch` keeps a PID marker in `runtime/boot-banner.pid`. A restart prints the banner
  again, and a reload does not. A FrankenPHP worker pool prints it once, because its threads share
  a process but not a PHP static.
- Task runs never print it. The banner is logged from `web/index.php` alone, so `bin/run.php`,
  the task worker, and the scheduler are unaffected.
- It ignores the configured log level. It is written through `BootError`, like the boot lines
  around it, so lowering the threshold cannot hide the record of what started. Delete
  `runtime/boot-banner.pid` to print it again without a restart.

## Verifying a change end to end

1. Copy a disposable database into `var/local/` when a clean schema or an untouched original is
   required, as "Isolated local database" describes.
2. Start `tabularr` on port 8811.
3. Open `http://127.0.0.1:8811` and exercise the changed flow.
4. Confirm the startup banner's `Database:` line names the database you meant.
5. Query that database to confirm the persisted state.
