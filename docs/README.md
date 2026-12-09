# Engineering documentation

This index lists every topic doc under `docs/`. A topic doc describes how a part of the app
works now, and the change that alters that part updates it in the same branch. Each one
declares the paths and IDs it describes in a `covers` header, which `tools/docs-affected.php`
reads. No other file lives under `docs/`.

Guides and standards are binding on new code. Contracts and architecture describe how a
subsystem behaves and are the reference when changing it.

## Guides and standards

| Document | What it is |
|---|---|
| [CODING_STANDARDS.md](CODING_STANDARDS.md) | The coding standards: architecture, the `Result` pattern, SQL, DI, testing, and prose, most of them enforced by custom PHPStan rules. |
| [COMMIT_GUIDELINES.md](COMMIT_GUIDELINES.md) | The one category vocabulary used by commit subjects, merge subjects, and changelog bullets. |
| [DEVELOPER_GUIDE.md](DEVELOPER_GUIDE.md) | The workflow and architecture detail behind `AGENTS.md`: tooling, vendor patches, Git, worktrees, the local app and database, the repository and code layout, and the load-bearing invariants. |
| [MERGE_GATES.md](MERGE_GATES.md) | The queued merge command, which tests a landing runs, a session's own check, and recovery after a killed landing. |
| [TESTING.md](TESTING.md) | The test suites, what a test must prove, the stray data root guard, the visual suite, and the mutation testing traps. |
| [STYLE_GUIDELINES.md](STYLE_GUIDELINES.md) | Front-end conventions: CSS module contract, class ownership and naming, the component catalog, responsive breakpoints. |
| [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md) | Launching the app on a development machine, which database it opened, and what the dev server cannot show. |
| [TABLE_BENCHMARK.md](TABLE_BENCHMARK.md) | Measuring media table loads on a frozen library snapshot, reading a run and comparing it with a baseline, and measuring how smoothly the table scrolls. |
| [VERSIONING.md](VERSIONING.md) | How a version string is built, where the build number comes from, and why the constants stay empty in the repository. |
| [DATA_DIRECTORY.md](DATA_DIRECTORY.md) | The data root: `TABULARR_DATA_DIR` or `<app>/data`, and the fixed layout inside it. |
| [NETWORK_STORAGE.md](NETWORK_STORAGE.md) | Putting a library on a NAS or a share, and what breaks when you do. |
| [DATABASE_RESTORE.md](DATABASE_RESTORE.md) | How a backup becomes the live installation, step by step. |
| [FILE_RESTORE.md](FILE_RESTORE.md) | Recovering the file a task replaced. |
| [FILE_RESTORATION.md](FILE_RESTORATION.md) | Automatic restoration of a soft-deleted file when a scan rediscovers it. |
| [LIBRARY_EXCLUSIONS.md](LIBRARY_EXCLUSIONS.md) | Library filters: two decisions, one pattern dialect. |
| [SEARCH_MODE.md](SEARCH_MODE.md) | Where a run finds its files: the File List Source option, the search modes, and the task SQL pattern behind them. |
| [SCAN_AND_REFRESH.md](SCAN_AND_REFRESH.md) | The Scan and Refresh context-menu action. |
| [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md) | Who decides what the browser can play in the preview modal. |
| [BITMAP_SUBTITLE_RENDERERS.md](BITMAP_SUBTITLE_RENDERERS.md) | The three PGS and VobSub handling modes in the preview modal. |
| [OS_TESTING_MATRIX.md](OS_TESTING_MATRIX.md) | One vocabulary for "does the app work on this operating system". |

## Contracts and architecture

| Document | What it is |
|---|---|
| [TASK_ENGINE.md](TASK_ENGINE.md) | The unified task engine: lifecycle, handlers, batch processing, every registered slug. |
| [TASK_OUTCOMES.md](TASK_OUTCOMES.md) | What a run reports about each file and about itself: resolution, accounting, result words, terminal status, and progress. |
| [TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md) | The sentence every per-file result carries, and the file list a run keeps. |
| [TASK_CATALOG.md](TASK_CATALOG.md) | Which tasks the Run Task modal offers, and the behavior of individual tasks. |
| [SCRIPT_TASKS.md](SCRIPT_TASKS.md) | Tasks the user adds as PHP files: the folder, a file's shape, the check and what it does not stop, the states, keys, and the public set. |
| [SCHEDULING.md](SCHEDULING.md) | Schedules, their cadence, and the background runner that fires them. |
| [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md) | Edit Subtitles: source keys, the inventory, the preview contract, the plans and tasks an Apply launches, and its routes. |
| [BROWSER_UPLOAD.md](BROWSER_UPLOAD.md) | Uploading files from a browser into a library folder: the chunk checks, the staging files, and who deletes them. |
| [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) | Whether the app may change the files in a library: the two settings, the decision order, and the three layers that enforce it. |
| [FILE_TRANSFER.md](FILE_TRANSFER.md) | `FileTransfer` and `FileInstaller`: how every media byte moves, where output temp files live and the output identity contract. |
| [FILE_USE.md](FILE_USE.md) | Skip Files in Use: the probes that tell a file another program is writing, encoding, or playing. |
| [NAME_AND_PATH_LIMITS.md](NAME_AND_PATH_LIMITS.md) | The Long Name Handling policy every written file name passes through: the limits, the shortener, the scope, and the guards. |
| [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) | The durable identity chain from titles to files, and why a scan never deletes it. |
| [PATHS.md](PATHS.md) | The one stored path form, connection path mappings, the client mount map, and [Change Media Location](../site/content/manual/system-tasks/change-media-location.md). |
| [APP_COMPONENTS.md](APP_COMPONENTS.md) | The scanner, MediaInfo, Servarr, and system task component map. |
| [MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md) | What a fast and a detailed MediaInfo read each store, how much faster the fast read is, which fast values can hide another value, and which tasks wait for the Detailed MediaInfo of a file. |
| [MEDIAINFO_READS.md](MEDIAINFO_READS.md) | How a scan runs mediainfo: one process per file started by the scan, the deadline, the hold, the output on each platform, and what it costs. |
| [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) | What a scan may and may not do. Read before adding any work to the scan path. |
| [FILESYSTEM_WATCHING.md](FILESYSTEM_WATCHING.md) | Monitoring library paths for changes on Linux and Windows: the line vocabulary both backends write, the rules that turn a change into a scan, and what each filesystem reports. |
| [CONNECTIONS.md](CONNECTIONS.md) | Connection types: the module, the descriptor, the catalog, the ports each role implements, and the steps that add a type. |
| [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md) | Sonarr, Radarr, and Lidarr: the satellite tables, API versions, how a Lidarr album finds its artist, and rescan and rename. |
| [SUBTITLE_MANAGER_CONNECTIONS.md](SUBTITLE_MANAGER_CONNECTIONS.md) | Bazarr: the Sonarr and the Radarr a connection follows, what Tabularr keeps of each subtitle Bazarr downloaded and when it reads it, and the webhook Setup and Settings → Triggers write. |
| [MEDIA_SERVERS.md](MEDIA_SERVERS.md) | Plex, Jellyfin, and Emby: the satellite tables, which servers serve a path, how the app reads a server and scan requests. |
| [METADATA_SOURCES.md](METADATA_SOURCES.md) | The sources of a title's metadata, the merge rule that picks one value per field, and music tags. |
| [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) | The metadata provider role's contract: how TMDB and TheTVDB find a title's ID, fetch it, match it by name, end a pass, keep data, order episodes, and supply artwork. |
| [NFO_FILES.md](NFO_FILES.md) | NFO files: which are read and when, the tables that hold what they say, the bounds that keep one file safe to read, and the rules of its values. |
| [MEDIA_KINDS.md](MEDIA_KINDS.md) | Movies, series, and music: what `MediaKind` owns, where a per-kind rule lives, the kind-spelling rule, and the steps that add a kind. |
| [CAST_PHOTOS.md](CAST_PHOTOS.md) | Stored Plex cast credits, the photo proxy, billing order, and actor filters in the detail panel. |
| [TITLE_TAG_SYNC.md](TITLE_TAG_SYNC.md) | How each Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby tag is linked, skipped, reviewed, imported, and reconciled, and edited on one title. |
| [MEDIA_MANAGER_TITLE_EDIT.md](MEDIA_MANAGER_TITLE_EDIT.md) | Edit Title: one title's own Sonarr or Radarr settings from the detail panel, what Save checks and sends, and what it reports and updates here. |
| [TRACK_PRESETS.md](TRACK_PRESETS.md) | The stored shape of a track preset, the order its settings run in, which one wins, and what Skip the File does. |
| [LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md) | Why an unattended pass may not soft-delete most of the library, and the three shapes a library root fails in. |
| [RESULT_FLOW.md](RESULT_FLOW.md) | `Result` and `ResultHandler`: when to handle, propagate, or translate, and why every one is logged. |
| [LOGGING.md](LOGGING.md) | The log a developer reads and the event history a user reads: the logger, its files, and the Events page. |
| [HEALTH.md](HEALTH.md) | Startup checks, the migration gate, notices, owed refreshes, and tool availability. |
| [DATABASE.md](DATABASE.md) | The two SQLite files, the connection stack, schema and migrations, and maintenance. |
| [CACHING.md](CACHING.md) | The four kinds of cache, each with one owner, and how each goes stale. |
| [SETTINGS.md](SETTINGS.md) | The settings registry, the two stores, reading and writing a setting, and the settings bundle. |
| [SECURITY.md](SECURITY.md) | Deny-by-default access control in the kernel, the public route allowlist, auth policy, and its storage. |
| [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md) | Restart and shutdown across the service, the workers, and the desktop shell. |
| [HELP_PAGES.md](HELP_PAGES.md) | The help pages the app ships: the build each package runs, the four renderer ports, the `help/` folder and its addresses, the `help` topics a page claims, and the help panel. |
| [PACKAGING.md](PACKAGING.md) | One payload, one supervisor contract, and one provisioning step behind every install, and the Windows installer. |
| [DESKTOP.md](DESKTOP.md) | The Desktop app: windows, file drag and drop, install shapes, starting and closing, and Linux. |
| [MERCURE_HTMX.md](MERCURE_HTMX.md) | The real-time architecture: server-rendered partials, HTMX swaps, Mercure pushes. |
| [API.md](API.md) | The public API's contract: its prefixes, scopes, conventions, path translation, the `/hooks` webhooks, and the notifications the app sends. `api/openapi.yaml` describes each endpoint. |
| [NOTIFICATIONS.md](NOTIFICATIONS.md) | The events the app sends to webhooks, scripts, Discord, ntfy, and Apprise: the outbox and its flush, the target catalog, the sender, retries, limits, and health. |
| [LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) | How the media table's rows follow a scan or a task over Mercure. |
| [VIRTUAL_SCROLL.md](VIRTUAL_SCROLL.md) | The canvas grid that draws the media table: its blocks, its rows, and its height cap. |
| [FILTERS.md](FILTERS.md) | Filter rules, how they compile to SQL, field comparisons, Also Show and the temporary filter. |
| [KEYBOARD_SHORTCUTS.md](KEYBOARD_SHORTCUTS.md) | The command catalog, chords, rebinding, and the keys the media table answers. |
| [MEDIA_CONTROL_REGISTRY.md](MEDIA_CONTROL_REGISTRY.md) | The one declarative registry for every Media Table control's identity, scope, and persistence. |
| [FILENAME_TEMPLATE_TOKENS.md](FILENAME_TEMPLATE_TOKENS.md) | Sonarr and Radarr file tokens the filename template engine fills, plus `{group.field}` and skip rules. |
| [PRESET_MERGE.md](PRESET_MERGE.md) | What a merge of column or style presets holds, when its order matters, and the Merge Presets view. |
| [PRESET_TEMPLATES.md](PRESET_TEMPLATES.md) | JSON template metadata, search, and categories in the filter, column, and style builders. |
| [TRASH_FILES_TRACKING.md](TRASH_FILES_TRACKING.md) | The trash and soft-delete ledger. |
| [SETTINGS_UI.md](SETTINGS_UI.md) | The settings shell contract: the vocabulary, the numbers, the guards, and where each page stands. |
| [PLANNER_STATISTICS.md](PLANNER_STATISTICS.md) | Why `sqlite_stat1` is refreshed table by table, and how an already-open connection is made to reload it. |
| [MUTATION_TESTING.md](MUTATION_TESTING.md) | How to prove a test with `composer mutate`: scoping a run, capturing and comparing, and reading the result. |

## Private

A maintainer keeps design records, and the material that is specific to one machine or one
deployment, in a separate repository beside this one, the private notes. Nothing in them is
packaged, archived, or pushed with the app, and no document here needs them to be understood.
