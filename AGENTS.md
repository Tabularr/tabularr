# AGENTS.md

This file is the guidance every coding agent reads in this repository, and it covers the
big-picture architecture and the day-to-day commands. Claude Code loads it through
`CLAUDE.md`, which imports it, and another agent reads it as its project instructions. It is
loaded into every session, so each rule here says what to do, and
[docs/DEVELOPER_GUIDE.md](docs/DEVELOPER_GUIDE.md) holds the reasons, the mechanics and the
edge cases in matching sections.

The engineering standards (architecture, Result pattern, SQL, Mercure, DI, testing) live in
[docs/CODING_STANDARDS.md](docs/CODING_STANDARDS.md), are binding, and are enforced by
89 custom PHPStan rules. `PhpstanRuleInventoryTest` keeps that count, the registrations and
the doc's rules index in step, and this sentence with them.

Before writing code, read that document's opening rules. Its table
names the sections each kind of change reads, so a settings change reads the settings
sections and a task change the task sections, and nobody reads the whole file for one edit.

[docs/README.md](docs/README.md) indexes every topic doc, and `docs/` holds nothing else.
Plans, audits and other design records live in the private notes' `plans/` folder, and a new
plan is written there, never under `docs/`. Read the topic docs and the code first, and a plan
for the reasoning.

## Behavioral rules

- Judge every change for every user, never by the maintainer's own library, because, in the
  maintainer's words, "The app is used by other people. Do not use my library as a reference for
  what is acceptable or unacceptable." A case is never called rare, or left, because that library,
  its database copy, or the lab does not hold it.
- Nothing that is published refers to the maintainer's library or server, or gives the size of
  either, exact or rounded, or a count of what they hold. Published means the app, the changelog, the
  docs, the websites, a release post, a code comment, a test, and a commit message. Write "a large
  library", and where a measured time needs a number to be true, say that the library holds more than
  a round one.
- A request that Tabularr sends another app on its own touches only the titles Tabularr changed.
  A library scan and a metadata refresh are two different requests: a library scan reads the disk
  for files that were added, moved, or removed, and is light, while a metadata refresh asks the
  agents and providers again, downloads images, and matches again, and is heavy. Tabularr never
  asks Plex for a forced request (`force=1`), an analysis, or a metadata refresh of a whole
  library or section, whoever starts it, a person's button included, because Plex turns `force=1`
  into a metadata refresh of every item in the section. A metadata refresh it sends is of a
  single item by its own ID, as Confirm on Metadata Matches sends for the one title a person
  confirmed. Its library scans are of a changed title's folder, one per title per run in each
  library that holds it, while a library whose own folder is the title's folder or lies in it is
  sent that folder at the run's end, though not to Jellyfin or Emby for a folder that is gone and
  that another library holds, one more of the folder a title left whole, for Plex alone and
  only while Plex lists each file it lists there at the title's new folder too, one of the
  library's own folders holds both, and the old folder is gone from the disk, and one library scan
  of a whole library per run only where no folder scan reaches the change: past 25 folders in a
  run, for a file directly in a library's own folder, for a deleted folder whose copy stays under
  another folder of the same Plex library, or where the server reads its whole library for any
  folder it is asked about, as Jellyfin and Emby do for a title folder that is new, renamed, or
  gone, Jellyfin for a movie's folder, and Emby for a title folder that is another library's own
  folder. A call made outside a run is a run of its own. Lidarr is asked to rescan a root folder once per run, however many
  tracks loose in it the run changed. Name which of the two requests you mean in every sentence,
  comment, and test. A lab check of a request to another app uses a library of many titles and
  counts what else the app did, because with one title a request for a folder and a request for
  the whole library look the same. `MediaServerRequestMustStayOnOneTitleRule` and
  `ServerScanRequestsPassTheGuardTest` hold this, and docs/MEDIA_SERVERS.md "Library scans and
  metadata refreshes" lists every request with which of the two it is.
- Tabularr makes a move or a rename come out right in Plex only when Tabularr made it or asked
  Sonarr or Radarr for it. Then it sets the modified time of the title folder and the folders
  inside it, because Plex reads the subtitle files beside the videos again only in a folder whose
  modified time changed, and sends a library scan of the title folder. The Plex connection's Allow
  Setting Folder Times turns the first off, and where the time is not set, Plex gets a metadata
  refresh of that one title by its rating key at the end of the run, once it lists the title away
  from the folder it left. A folder that Sonarr or Radarr renamed on their own is
  not Tabularr's to mend, so Tabularr sends at most a library scan of it, never a metadata refresh
  and never a changed folder time.
- Correct a fault at its cause, not at its symptom. Where the cause is in a shared structure, such
  as a table, a repository, a read path, or a pattern many callers copy, change that structure,
  with the schema steps, tests, and docs it needs, rather than add a special case beside it.
  Measure what the change costs before it lands, in time, in memory, and in what a page shows, and
  bring a cost to the maintainer with its measured number. Make such a change as soon as the cause
  is found, because every released version adds an update path the change must carry later. The
  guide's "Correct the cause, not the symptom" gives the reasons and examples.
- LF line endings, which `.gitattributes` holds.
- Every comment, docblock and doc you write follows CODING_STANDARDS "Prose — comments,
  docblocks and docs", whose first rule is to be understandable: a developer who has not seen
  the code yet understands it on first reading. Write whole sentences, and let a sentence
  join a fact and its reason, or a rule and its exception, with "because", "so", "which",
  "when", or "but", rather than leave short sentences for the reader to put back together.
  Lead with the fact, use no dashes, bold or emoji, write in the present tense, and leave
  history to the changelog. Read that section before writing any prose.
- Every text a person reads follows CODING_STANDARDS "Prose — text the user reads", whose
  first rule is to be understandable: a person who has never seen Tabularr understands it on
  first reading. Write whole sentences with their articles and prepositions, say whether a
  thing to find is a page, a section, a tab, a menu, or a button, and never cut words to make
  a text shorter. Options are names, labels are noun phrases, and descriptions lead with the
  effect. Say only what the person needs where the text stands: never restate what the screen
  shows, give a callout one fact, let a warning hold only the problem with an action or a short
  instruction for the fix, and put the reason in a tooltip or a help topic. A file, a folder,
  an episode, a series, or a movie is called by its file name, folder name, episode title,
  series title, or movie title, never a bare "name". Read that section before rewriting UI copy.
- Every guide or manual page follows site/README.md "Explain for a newcomer": it works for a
  reader new to Linux, with the basics in a `<!-- fold -->` an experienced reader passes by.
- A change to the logo, an app icon or a brand guide page runs `python brand/logo/build.py` and
  commits all it writes. See brand/README.md.
- Temp files, scratch data roots, database copies, and benchmark snapshots go under the system
  temp directory, never into the checkout. See the guide's "Temp files stay out of the checkout".
- Every change a person can see in the web UI is checked in the browser before it lands, by
  reading the page's text and structure. Take a screenshot only where a change may render badly
  and the person reviewing it must look, such as a new or rebuilt layout, a fit that depends on
  the window's width or on wrapping, text that may be cut off or overlap, or a look the page's
  text and measurements cannot prove. Take it in the light theme only, one picture for each such
  change at the size where it is most at risk, and put a README.txt beside the pictures that says
  in one line each what to look at, because most changes need none. A session that cannot open
  the browser stops and says so. The guide's "Running the app and querying the database" has the
  states to cover.

## Commands

PHP is the primary runtime; a small Vitest/JS suite covers the front-end modules.

| Task | Command |
|---|---|
| All PHP tests | `composer test` (or `vendor/bin/phpunit`) |
| What my change can break | `php tools/gate.php check` (the guards, the tests that name what changed, and the tools on the changed files) |
| One PHP suite | `vendor/bin/phpunit --testsuite unit` (or `integration`) |
| One PHP file / method | `vendor/bin/phpunit [--filter testMethodName] path/to/Test.php` |
| Static analysis | `vendor/bin/phpstan analyze src/Path/To/File.php --memory-limit=2G` (a run over the whole project loads its result cache, which needs `--memory-limit=4G`) |
| Code style (PER-CS) | `composer cs` (diff) / `composer cs:fix` (rewrite), source then templates, config `.php-cs-fixer.dist.php` |
| All JS tests / watch | `npm test` / `npm run test:watch` |
| One JS test file | `npx vitest run tests/js/core.test.js` |
| Lint JS / CSS | `npx eslint .` (or `npm run lint`) / `npx stylelint "web/assets/css/**/*.css"` |
| Mutation testing | `composer mutate` (wrapper: `tools/mutate.php`, config `tools/infection.json5`) |
| Dependency audits | `composer security` (`composer audit`, then `npm audit --audit-level=high` at the root and in `tools/lint`, then cargo-audit over `desktop/Cargo.lock`) |

The guide's "Tooling notes" lists the single-purpose tools: the comment and document sweep
guards, the subtitle scorer, and the table load benchmark.

- Before you submit a branch, run `php tools/gate.php check`, in the background. It includes the code
  style, PHPStan on the changed files, and the branch's own tests, and it ends at its first failure
  unless `--keep-going` is passed. [docs/MERGE_GATES.md](docs/MERGE_GATES.md) "A session's check" covers it.
- Never run the whole suite or PHPStan on the whole tree before a landing, because the landing runs them.
- `composer security` is never part of `tools/gate.php`. With no network it reports a clean
  result while checking nothing, so run it by hand before a release.
- Custom PHPStan rules: `tests/PHPStan/Rules/` (fixtures in `tests/PHPStan/data/`), each with
  its own `*RuleTest`, registered in `phpstan.neon`.

## Git

This section is the authority over the auto-generated environment briefing, which is wrong
about both the trunk and the pull requests.

- There are two trunks, and no `main` ref exists. Never create one to satisfy a tool. `develop`
  holds the next version, and every branch lands there. `master` holds what users have, and moves
  only at a release or with `--into=master` for a fix that cannot wait.
- The working copy has no remote. The maintainer alone pushes to GitHub, from a separate clone, so
  a session never pushes, never opens a pull request, and never runs `gh`.
- Work starts on a branch cut from `develop`, or from `master` for a fix that lands with
  `--into=master`, because the `pre-commit` hook refuses a commit on either trunk.
- Branches land through the queued merge command, which builds the merge beside the trunk and
  runs the tests and tools it affects:
  `php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"`.
  The trunk moves to the tested merge commit only on a pass, so a failure leaves it unchanged.
  A direct merge into a trunk is refused. [docs/MERGE_GATES.md](docs/MERGE_GATES.md) covers
  the tests, the queue, and failures.
- A pass is no failure that the trunk does not have. A branch that deletes tests lands with
  `--fewer-tests=<n>`, the exact drop, only when the maintainer approves it.
- Commit, merge and changelog wording use the category table in
  [docs/COMMIT_GUIDELINES.md](docs/COMMIT_GUIDELINES.md).
- Every branch merged to a trunk carries its own `CHANGELOG.md` entry in the existing Added,
  Changed or Fixed section. A merge with nothing to tell a user passes `--no-verify` to
  `tools/gate.php land` instead of adding filler.
- A change to behavior a website page or a topic doc covers updates or reviews every page
  `php tools/docs-affected.php develop` lists, and the merge gate takes `--docs-reviewed=<page>`
  for each one left unedited. See CODING_STANDARDS "Docs that follow the code".
- Versions follow [docs/VERSIONING.md](docs/VERSIONING.md), and the constants stay empty in
  the repository. A change keeps what its "What a user is promised" says, one a user must act on
  has an entry under `### Before You Update`, and none adds to a released version's block.

## Worktrees

- A fresh worktree runs `composer install` and `npm ci`. An existing one that fast-forwards
  to `develop` runs `composer install` again, because only its post-install script applies the
  vendor patches in `tools/patches/`, which keep mutation verdicts valid on Windows. Read the
  guide's "Vendor patches" before touching Infection.
- Never point a worktree at another checkout's `vendor/` by junction, symlink or
  `COMPOSER_VENDOR_DIR`. PHPUnit then runs green against the other checkout's source.

## Running the app and querying the database

The app runs and its database can be queried on a development machine.
[docs/RUNNING_LOCALLY.md](docs/RUNNING_LOCALLY.md) is the full guide.

- In Claude Code, start the app with its browser preview tools: `preview_start` with a name from
  `.claude/launch.json`, `tabularr` or `tabularr-verify`. Another agent uses its own, and each
  configuration there is a plain `php -S` command any agent can run from the checkout.
- Query `tabularr.db` and its sibling `runtime.db` with Python's `sqlite3`. Data the app
  produces about itself and can lose goes in `runtime.db`. User data and configuration go in
  the main database.
- All user data resolves under `TABULARR_DATA_DIR` if set, else `<app>/data`
  ([docs/DATA_DIRECTORY.md](docs/DATA_DIRECTORY.md)).
- `db_dir` is per machine, and on a server it is empty on purpose. Never fill it in there, and
  never upload a development `config.json` to a server.
- A preview sends no request to a connection and runs no job, because its data root names the
  maintainer's real services. Test a runner, a job, or a connection on `tabularr-private`, and
  never pass `--with-services` or `--with-jobs` on the shared data root unasked.
- A worktree preview server gets the main checkout's data root from `tools/preview-server.php`,
  which every app configuration in `.claude/launch.json` starts through.
- A worktree's code on that shared root, in a preview or in a `bin/` script run with
  `TABULARR_DATA_DIR` there, updates its database copy only with the schema steps develop has,
  because the `shared-copy.json` in the root and in the copy's folder names the main checkout, and
  a root whose `db_dir` names that folder is held the same way, imports nothing of its own
  data root into the copy, and starts no background runner. A worktree that holds a step
  develop lacks, or meets a copy newer than its code, does not start: the preview tool refuses, a
  running server shows a page, and a script exits with code 1. Try such a worktree on a private
  data root with its own copy, as [docs/RUNNING_LOCALLY.md](docs/RUNNING_LOCALLY.md) "A worktree
  on the shared copy" says, and never update, restore, or prune the shared copy or its backups by
  hand.
- Assert a row count before you believe any local browser check. A blank `db_dir`, a missing
  `TABULARR_DATA_DIR` and a fresh data root all render every page with empty lists.
- Verify a user-visible change end to end in the browser, and use a clean virtual machine for
  installers, systemd, first boot, upgrades and clean-install claims.

## Machine-specific values live outside this repository

A maintainer's server, database copy, lab and private notes are named in that person's own
user-level instructions, `~/.claude/CLAUDE.md` for Claude Code, which give each rule here its
value on that machine. The app,
its tests and its docs need none of them.

## Architecture

Tabularr is a library management app. It indexes files, enriches them with mediainfo, Servarr
(Sonarr and Radarr) and Plex metadata, and runs batch processing tasks such as subtitle
fixing, track editing and conversions. There is no full-stack framework: it is plain PHP
with an explicit hand-wired DI container. SQLite is the only datastore.

### Runtime shape

- Web: `web/index.php` boots a single long-lived `App\Web\WebKernel` that owns the DI
  container. Production runs FrankenPHP worker mode (`Caddyfile`), where the process never
  dies, so instance state persists across requests. That is why `VersionedCache` exists for
  config and cache invalidation, and why request-scoped state is never memoized on a
  long-lived object. Dev uses PHP's built-in server via `web/router.php`.
- CLI and workers all live in `bin/` and each boots via `bin/_cli_bootstrap.php` and
  `cli_boot()`: `run.php` is the task runner, with `--list` and `--run <slug>`;
  `task-worker.php` drains the queue; `background-runner.php` is the one always-on process,
  which fires due schedules and turns filesystem events into targeted scans, where both
  enqueue and neither executes; and `library-scan.php` and `mediainfo-sync.php` do the rest.
- `App\Kernel\Bootstrap` is the composition root, merging per-domain DI providers from
  `App\Kernel\Definitions`. Only entry-point scripts and `WebKernel` may touch it, and
  anywhere else it is a forbidden service-locator pattern, which PHPStan enforces.

### Code layout

Code is domain-first under `src/`. Put new code in the domain it belongs to, not a generic
bucket. The `App\` namespace maps to `src/`, and the namespace, the folder and the DI provider
line up. Each namespace names only its own layer and those below, which CODING_STANDARDS
"Layers" tabulates and `LayerDependencyMustPointDownRule` enforces. The guide's "Code layout"
lists what each namespace holds.

- `App\Kernel` holds `Bootstrap` and the DI `Definitions`. `App\Core` holds the shared
  infrastructure and imports no domain namespace except `App\Config`.
- `App\Web` holds the kernel, routing, controllers, the `/api/v1/*` API, presenters,
  repositories and views. `App\Tasks` is the task engine
  ([docs/TASK_ENGINE.md](docs/TASK_ENGINE.md)).
- `App\Library`, `App\MediaProcessing`, `App\MediaTable`, `App\MediaManager`,
  `App\MediaServer`, `App\MetadataProvider` and `App\MediaInfo` hold the media domains.
- `App\Connections` holds one adapter folder per external service, reached only through role
  ports ([docs/CONNECTIONS.md](docs/CONNECTIONS.md)).
- `App\Realtime\Mercure` is the single home for real-time push, and `App\Notifications` for
  the events the app sends to webhooks and scripts. `App\Auth`, `App\Backup`,
  `App\Streaming`, `App\ImageCache`, `App\Updates`, `App\Config`, `App\Scheduling` and
  `App\Tools` hold the rest.

### Load-bearing invariants

Each has a full doc and a PHPStan rule or, where the rule is about what a page shows at run
time, a test that guards it. The guide's "Load-bearing invariants" states each in full.

- Errors are values, not exceptions. Return `Result<T>` and `->log()` every `Result`.
  Catch third-party exceptions only at the adapter boundary. (`docs/RESULT_FLOW.md`)
- Media identity is durable. A scan or a missing file never deletes the
  `media_titles → media_volumes → media_entries → media_items` chain. Only a user-confirmed
  purge does, and a person's Split Apart takes back the empty rows its own merge made.
  (`docs/MEDIA_IDENTITY.md`)
- Schema changes go through `SchemaMigrator` and bump `SCHEMA_VERSION`. A repository never
  runs ad-hoc `ALTER TABLE`.
- All SQL uses prepared and bound statements, and `prepare() === false` is a loud
  `Result::databaseFailure`. Connections come from `SqliteConnectionFactory`.
- The frontend is HTMX and Mercure, so nothing polls. JS is native ES modules under
  `web/assets/js/app/` with no build step, and only `main.js` touches `window`.
- A CSS class belongs to one stylesheet in `tools/css-ownership.json`, and a pattern with a
  component is used through it.
  ([docs/STYLE_GUIDELINES.md](docs/STYLE_GUIDELINES.md#class-ownership-and-naming))
- Every media byte moves through `App\Core\Files\FileTransfer`. `rename()` and `copy()` are
  not callable in `App\` outside a reasoned allowlist.
  ([docs/FILE_TRANSFER.md](docs/FILE_TRANSFER.md))
- Every read of a subtitle track inside a video goes through `EmbeddedSubtitleReader`, which reads an
  MKV's track by its index where the index holds every block.
  ([docs/CODING_STANDARDS.md](docs/CODING_STANDARDS.md#reading-a-subtitle-track-inside-a-video--embeddedsubtitlereader-owns-every-read))
- Single authorities own the data root, paths, dates, real-time, connections, media kinds,
  video resolutions, title artwork addresses, versions and settings. `AppDataRoot`,
  `PathNormalizer`, `DateFormatter`, `MercureTopics`, `ConnectionRegistry`, `MediaKind`,
  `VideoResolution`, `TitleArtworkUrls` and `AppVersion` are never hand-rolled, and nothing
  re-reads `getenv('MERCURE_*')` or its siblings. Every setting is
  declared in `App\Config\SettingsRegistry` with one store, and is read through
  `Config::setting*()` without an inline default. See CODING_STANDARDS "Settings storage —
  one owner per key".
- Access control is deny-by-default in the kernel, and `PublicRouteRegistry` is the only
  allowlist. Never trust `X-Forwarded-For` without `security_trusted_proxies`.
  (`docs/SECURITY.md`)
- A library scan fills in everything a newly found item needs and refreshes nothing an earlier
  scan filled. Later plain scans ask again only about what no source has answered yet.
  Refreshing is "Scan & Update"'s job, and a new item that waits for it is a defect.
  Read MediaInfo in Library Scans is one exception: while that advanced setting is off,
  every library scan, Scan & Update and the scans the folder watcher starts included, fills in
  everything else a new file needs and leaves its MediaInfo for Read Missing MediaInfo, or for
  the next scan once the setting is on again, which reads the files still waiting in its folders.
  Detailed MediaInfo is the other exception: while the Detailed MediaInfo setting is Automatic, a
  library scan that finds up to 100 new files reads the Detailed MediaInfo of each one itself, and
  a scan that finds more reads each file's MediaInfo with a fast read, so it fills in everything a
  new file needs except the few MediaInfo fields a fast read can leave empty or read differently,
  and Read Detailed MediaInfo reads those afterwards in the background, newest files first, as many
  files at once as a scan's MediaInfo reads use and never while a library scan runs. The scans the
  folder watcher starts follow the same rule. Fast Scan Only reads every file fast and leaves the
  rest to a person, and During the Scan reads every file in detail.
  Read [docs/LIBRARY_SCAN_CONTRACT.md](docs/LIBRARY_SCAN_CONTRACT.md) before adding work to
  the scan path.
- The page stays where the person left it, because Tabularr behaves as a desktop app. An
  action draws again only what it changed, a dialog closes back to the same place with the
  focus on what opened it, a live update patches the page in place, and only a control whose
  name says it goes somewhere leaves the page. A reload or a redirect happens only where the
  whole app changed under the page, from one reasoned allowlist, which `PageStaysInPlaceTest`
  enforces. See CODING_STANDARDS "The page stays where the person left it".
- A queued run that waits for a start time set on it, its `not_before` still ahead, is not
  supposed to run yet, so nothing that shows what is running or about to run shows or counts it
  until that time, while a run that waits behind a concurrency limit or another run keeps its
  card. `StartTimeWait` decides it, `ActiveNowCardsTest` and `TaskPartialsControllerTest` guard
  it, and `docs/TASK_ENGINE.md` "A run that waits for its start time" holds it in full.
- The Episode Matching card keeps its law, which no change reopens. An order changes on a card in
  two steps and no other way: a click on the order's name, then an action in a panel below the
  season table. Every panel below the table is about the clicked order alone, so it never names
  another order, never offers a button that sets or writes another order, never repeats what the
  table or a warning above it shows, counts included, and offers no button for an order a server
  already shows, where it says that order is set. Set Episode Order changes an order and does
  nothing else, so nothing opens it to show what is wrong. What is wrong on a server is shown by the
  table's wrong, missing, not matched, and not known cells and by the server's line in the warning,
  and each opens a dialog of what is wrong, which changes no order. A click on an order changes only
  that order's row and the panels below the table, so the label, the title and its line, the
  warning, and Compare Episodes and Choose Episodes, which open on no order, stay the same whichever
  order is clicked. METADATA_PROVIDERS.md "The rules of an Episode Matching card" holds the law in
  full. `EpisodeOrderCardRulesTest`, `EpisodeOrderCardDrawnTest`,
  `EpisodeMatchingCardWordsTest`, `tests/js/review-matches-seasons.test.js`, and
  `tests/js/review-matches-card-order-click.test.js` guard it in place of a PHPStan rule, because
  the law is about the card a view draws and what its buttons send, which only a test that draws
  the card reads.
- Developer-facing surfaces are gated on `development_mode`, read with
  `Config::fileSettingBool()`. A new developer-only surface gets the same gate.
- A task's knobs are declared options that resolve through one precedence chain, and a tier
  may only override the tiers below it. See CODING_STANDARDS "Task options — three tiers,
  one owner" and `docs/TASK_ENGINE.md`.

## Known gaps between code and standards

Some code does not follow `docs/CODING_STANDARDS.md` yet. When you touch such code,
migrate it toward the documented rule rather than away from it.
