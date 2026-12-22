---
covers:
  - tools/cpu-priority.php
  - tools/phpstan-bootstrap.php
  - tools/patches
  - patches.lock.json
  - tools/lint
  - tools/comment-only-diff.php
  - tools/doc-prose-diff.php
  - deploy/git-hooks/trunk-guard.sh
  - deploy/git-hooks/write-commit-stamp.sh
---

# Developer guide

This guide holds the workflow and architecture detail behind the summary in `AGENTS.md`.
`AGENTS.md` is loaded into every agent session, so it states what each rule asks. The
reasons, the mechanics, and the edge cases are here.

## Tooling notes

These tools serve one area each. The everyday commands are the table in `AGENTS.md`.

| Task | Command |
|---|---|
| Comment-sweep guard | `php tools/comment-only-diff.php develop [path ...]`. Exit 1 means a code change inside a comment rewrite. |
| Document-sweep guard | `php tools/doc-prose-diff.php develop [path ...]`. Exit 1 means a heading, fence, table, or link changed in a prose rewrite. |
| Subtitle ad scorer | `php tools/subcleaner-score.php "<cue>"`, `--file=<subtitle>`, or `--dir=<folder> [--edges=N]`. Exit 1 means a cue would be deleted. |
| Logo kit, icons, and brand guide | `python brand/logo/build.py`, with `LOGO_PYLIB` naming its Python libraries. Run it after every change to the logo, an icon, or a guide page. [brand/README.md](../brand/README.md) is the guide. |
| Table load benchmark | `TABULARR_DATA_DIR=<data root> php -dxdebug.mode=off -dopcache.enable_cli=1 tools/table-bench.php run`. Exit 1 means a regression. [TABLE_BENCHMARK.md](TABLE_BENCHMARK.md) is the guide. |
| All-columns column presets | `php tools/export-column-presets.php <folder>` writes one column preset per column builder source, holding every column it offers, in the format the builder's Import takes. |
| Table scroll benchmark | `node tools/scroll-bench.mjs --url=<base url> --query=<view>`. Exit 1 means a sweep over its budget. [TABLE_BENCHMARK.md](TABLE_BENCHMARK.md#scroll-benchmark) is the guide. |
| Library shelf peek figures | `node tools/peek-intent-sim.mjs [--grid] [--json=<paths>] [--fixture=tests/js/peek-paths-fixture.js]` replays pointer paths through `app/peek-intent` and prints how many passes open a card, how soon a rest shows one, and whether a slide opens at its first crossing, beside the 280 ms rule it replaced. |

- ESLint's plugins, and the TypeScript 6 their type-aware rules read, live in `tools/lint/`, a
  package with its own lockfile. typescript-eslint's peer range stops below the root's
  TypeScript 7, which `tsc` and `tools/js-tokens.mjs` use. The root's `postinstall` runs
  `npm ci` there, and the root pins the `eslint` that `npx eslint .` runs at the same release.
  `tests/js/eslint-toolchain.test.js` checks both pins and lints a planted floating promise.
  Bump the toolchain in `tools/lint/package.json` with `npm install --prefix tools/lint`.
- `node tools/browser-floor.mjs` finds a CSS, JavaScript, or HTML feature that a browser at the
  floor lacks, and `--list` shows the newest features in use. It reads MDN's browser data, which
  `tools/lint/` installs, and `tests/js/browser-floor.test.js` runs it. A newer release of the data
  can report a feature the last one did not, so a bump runs that test.
  CODING_STANDARDS "The browser floor" states the rule.
- Every PHPUnit, PHPStan, and Playwright run runs below normal CPU priority through
  `lower_cpu_priority()` in `tools/cpu-priority.php`, and every landing through
  `GateJob`. `tests/bootstrap.php` calls it, as do `tools/playwright-run.php`, which the npm
  scripts for the browser suites start, and `tools/phpstan-bootstrap.php`, which `phpstan.neon` loads in every PHPStan process. On
  Windows the limit is a job object, because `proc_open()` starts each child at normal priority
  whatever its parent's class, and because Chrome raises its own priority unless a job holds it.
  Elsewhere it raises nice to 10, and a process that already inherits more keeps what it has.
  A PHPUnit or PHPStan run that the gate did not start goes to idle instead, nice 19 elsewhere, so
  it takes only the cores a landing leaves free. The gate sets `TABULARR_QUEUED_RUN` for the
  processes it starts, and `lower_cpu_priority(true)` in the two bootstraps reads it.
  `CpuPriorityTest` reads the priority of a process the lowered process starts.
- A session submits its branch after `php tools/gate.php check`, which runs the guards, the tests that
  name what changed, and the tools on the changed files, in 4 processes at idle priority. Two checks run
  at once. The landing runs the whole suite and PHPStan on the whole tree, so a session never does.
  [MERGE_GATES.md](MERGE_GATES.md) "A session's check" lists what it runs.
- `phpstan.neon` lets PHPStan start 8 processes. The gate reads the number and counts a PHPStan run
  as half as many, where PHPStan's own default starts up to 20 beside whatever else runs.
- Always pass PHPStan a memory limit, because PHP's default of 128 MB ends most runs. `--memory-limit=2G`
  holds a run over some files, which reads none of the whole project's result cache and took 128 MB on
  2026-11-30. A run over the whole project loads that cache first, which took 2,174 MB that day and
  grows with the project, so it needs `--memory-limit=4G`, the limit the merge gate gives it.
  [MERGE_GATES.md](MERGE_GATES.md) "The tools" says why the cache takes that much.
- A PHPStan run over some files reads the others without their function bodies, and caches what it
  read. `tools/phpstan-bootstrap.php` keeps those entries apart, because a later run would otherwise
  report types as missing that the doc comments of an anonymous class name.
  `composer test` sets its own limit through `phpunit.xml.dist`.
- The logo build writes the kit, every app icon, and the brand guidelines PDF from three
  sources, `build.py`, `guide.py`, and `icons.py`. A change to any of them, or to what a guide
  page should say, reruns the build and commits every file it writes, the PDF included.
  `LogoBuildTest` compares the hashes the build stamps in `brand/logo/built-from.txt` with the
  sources, so a source changed without a rebuild fails the gate.
- `composer security` is never part of `tools/gate.php`. The PHP and JS audits
  fetch an advisory database, so on a machine with no network they report nothing found, which
  reads like a clean result. The crate audit fails there, and on a machine without cargo-audit. Run
  it by hand before a release. Composer stops a script list at the first non-zero exit, so a failing
  PHP audit hides the others until it is fixed.
- Custom PHPStan rules live in `tests/PHPStan/Rules/`, with fixtures in `tests/PHPStan/data/`,
  each with its own `*RuleTest` and registered in `phpstan.neon`.

## Vendor patches — `tools/patches/`, applied by `composer install`

`cweagans/composer-patches` 2.x, a dev dependency, applies every patch in `patches.lock.json` as
each package is unpacked. A fresh worktree therefore gets them without another step. The plugin
fails the install when a patch no longer applies. It uses Git and creates a temporary repository
around a dist-installed package, so GNU `patch` is not required. Git must be on `PATH`.

Patch definitions live under `extra.patches` in `composer.json`. Run `composer patches-relock`
and commit `patches.lock.json` after changing a definition or a patch file. The lock records the
resolved depth and SHA-256.

The plugin patches only a package it installs. On a checkout that already has `vendor/`,
`composer install` says "Nothing to install" and applies nothing. `tools/patches/apply-patches.php`
runs from `post-install-cmd` and `post-update-cmd` and brings an existing tree to the same state.
It reads the same `patches.lock.json` as the plugin and is idempotent, because a patch whose
reverse applies is already applied. When neither direction applies, it reinstalls that package
through the running Composer binary with scripts and plugins disabled, then retries the whole
locked patch set once against pristine files. A failed reinstall or a patch that still does not
apply fails the install with its command output.

Two patches keep mutation verdicts valid, and the third lets every ParaTest worker get its tests.

| Patch | What it does |
|---|---|
| `tools/patches/infection-windows-filter-limit.patch` | Lowers Infection's `FilterBuilder::WINDOWS_FILTER_LIMIT` from 10,000 to 7,000 and bounds the whole rendered Windows PHPUnit command to 7,000 bytes. Past about 7,600 characters a per-mutant `--filter` either starts no process or arrives with no value, and Infection scores the non-zero exit as a kill. Those false kills were 1,234 of 3,471 on one target. |
| `tools/patches/infection-include-interceptor-lock.patch` | Passes the requested operation to `flock()`. Exclusive locks, unlocks, and nonblocking flags keep their native behavior while Infection intercepts `file://`. |
| `tools/patches/paratest-wrapper-worker-stdin.patch` | Makes ParaTest's `WrapperWorker` write each test line straight to its worker's stdin pipe. Symfony Process writes stdin only once `stream_select` reports the pipe writable, and PHP's Windows `select()` leaves about one fresh pipe in 3,000 unwritable. Without the patch that worker waits forever for its first test. [MERGE_GATES.md](MERGE_GATES.md#a-stalled-worker) has the measurements. |

The command budget covers the executable paths, the configuration path, the test paths, the
options, and the escaped filter. The mutant process factory applies Infection's own filter
optimizations until the command fits, and a command still too long without a filter aborts
before launch. The initial coverage command has the same budget.

| Test | What it holds |
|---|---|
| `InfectionFilterLimitPatchTest` | The loaded constant, the command budgeting, the Composer wiring, the lock checksum, and the helper wiring. |
| `InfectionIncludeInterceptorLockPatchTest` | Exclusive locks, unlocks, nonblocking contention, and the Composer definition and checksum. |
| `ParaTestWorkerStdinPatchTest` | That a test line reaches a worker while the parent never runs Symfony's pipe loop, the upstream versions the header names, and the Composer definition and checksum. |
| `ApplyPatchesTest` | That `composer install` upgrades an earlier patch, reapplies the others, stays idempotent, and reports a recovery failure. |

`tools/mutate.php` refuses a run when the installed vendor copy lacks either patch. It also
labels any remaining false kill VOID, subtracts it from the kill count, and refuses to store it
as a baseline. [TESTING.md](TESTING.md) "Mutation testing traps", traps 20 and 27, has the
account.

## Git — two trunks, and no remote in the working copy

- `develop` holds the next version, and every branch lands there. `master` holds what users have.
  It moves forward to a release's tag, and between releases it takes only a fix that lands with
  `--into=master`, which is merged into `develop` the same day. No `main` ref exists. Never create
  one to satisfy a tool. [MERGE_GATES.md](MERGE_GATES.md#the-two-trunks) has the table.
- The working copy has no remote, and `git remote -v` is empty. The maintainer pushes `develop`,
  `master`, and release tags to GitHub from a separate clone that never held the history before
  the public root, so a session never pushes, never opens a pull request, and never runs `gh`.
- Branches land through the queued local merge command, which keeps the merge commit:
  `php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"`.
  Invoke it from any worktree. Landings take turns. Each one builds its merge commit in memory,
  tests it in the gate's own worktree, and moves the trunk to it when the merge has no failure that
  the trunk does not have. [MERGE_GATES.md](MERGE_GATES.md) covers the tests, the queue,
  failures, recovery, and the hooks.
- The `pre-merge-commit` hook refuses a merge into `develop` or `master` made by hand, and
  `git merge --no-verify` bypasses every merge hook. The `pre-commit` hook refuses a
  commit made directly on either one, so work starts on a branch. `git switch -c <branch>` carries
  uncommitted edits to one, and `git commit --no-verify` bypasses it.
- Commit, merge, and changelog wording follow one category vocabulary:
  `MediaInfo: Make a style on a JSON column see the whole document` for a commit, and
  `- **MediaInfo — …**` for a changelog bullet. The categories are a table in
  [COMMIT_GUIDELINES.md](COMMIT_GUIDELINES.md), which is the authority, and `ChangelogFormatTest`
  parses that table.
- Every branch merged to a trunk carries its own `CHANGELOG.md` entry, written in the branch and
  added to the existing Added, Changed, or Fixed section. A hook enforces the touch once
  `git config core.hooksPath deploy/git-hooks` has run in the clone, and `ChangelogFormatTest`
  enforces the shape. A merge with nothing to tell a user passes `--no-verify` to
  `tools/gate.php land` rather than adding filler.
- The version's fourth segment, as in `0.1.0.1845-beta`, is the commit count. Packaging scripts
  stamp it into the constants, and an unpackaged install reads it from `.commit-stamp`, which the
  git hooks write at every commit. The constants stay empty in the repository, and
  [VERSIONING.md](VERSIONING.md) states both rules.
- A landing tests the merge commit alone. A failure runs again alone, and one that repeats runs on
  the trunk's commit. A pass is no failure that the trunk does not have, rather than zero failures.
- PHPStan's `tmpDir` is one directory shared by every worktree on the machine, so a plain
  `vendor/bin/phpstan` run can answer from an entry another checkout wrote. The gate gives each tree
  a cache of its own, so a landing is the run to quote for an absolute "0 errors".
- The gate is an invoked command rather than a commit hook, because a landing takes minutes.

## Worktrees — run `composer install`, never share `vendor/`

A fresh worktree has no `vendor/`, which is gitignored, so run `composer install`. The local
Composer cache is warm, so that is a file copy rather than a network fetch. An existing worktree
that fast-forwards to `develop` runs it again, because the vendor patches above are applied by the
post-install script and by nothing else.

A full PHPUnit run also needs `npm ci`. The comment-diff tests tokenize JavaScript through
`tools/js-tokens.mjs`, which loads TypeScript from `node_modules/`, and without it the
`CommentOnlyDiffTest` cases that read JavaScript error. `npm ci` also installs `tools/lint/`, so
`npx eslint .` and `npm test` resolve every package inside the worktree, wherever it sits on
disk. Nothing is read from a `node_modules/` above the checkout, and `npm ci --ignore-scripts`
skips the lint install.

Never point a worktree at another checkout's `vendor/`, as a junction, as a symlink or through
`COMPOSER_VENDOR_DIR`. Composer's generated autoloader resolves `__DIR__` through the link to its
real path, so `App\` and `Tests\` bind to the checkout that holds `vendor/` and PHPUnit runs
green against the wrong source tree. No flag changes this. `vendor/` stays out of the repository,
because it is 37M, 26M of it the opaque `phpstan.phar`, and `composer.lock` already pins
reproducibility. A worktree preview server also needs `TABULARR_DATA_DIR`, which the next section covers.

## Temp files stay out of the checkout

Temp files, scratch data roots, database copies, and benchmark snapshots go under the system temp
directory, which is `%TEMP%` on Windows and `/tmp` or `TMPDIR` elsewhere, never into the
checkout. A file a run makes and nothing reads afterward is temp. A checkout holds only what a later
run reads back, a cache or a record, and each of those stays small or replaces itself. Temp files in
a checkout pile up unseen, because git ignores them, and a browser profile the host refuses to
release becomes a folder the maintainer cannot delete in the Documents folder.

A tool keeps one tree's scratch in a folder named for the tree, `tabularr-<tool>/<tree>-<hash>`,
because several worktrees run the same tool at once. `PreviewServer::treeTempFolder()` names it.

| Where | What writes it |
|---|---|
| `tabularr-visual-chrome/tree-<port>` | The visual suite's browser profiles. Global setup empties the tree's folder and removes those of trees idle for a day. |
| `tabularr-visual-fixture/tree-<port>/slot-<n>` | The visual suite's fixture data root and server log of each worker slot, which each run seeds again. Global setup removes the folders of trees idle for a day. |
| `tabularr-bench-snapshots/<name>` | `tools/table-bench.php` snapshots, removed once nothing has used one for 30 days. |
| `tabularr-preview-data/<tree>` | The `tabularr-private` preview's data root, through `--data-root={temp}/...`. |
| `tabularr-dev-server/<tree>-<hash>` | `tools/dev-server.php`'s rendered Caddyfile, php.ini, and Caddy state. |
| `tabularr-gate-check/<tree>-<hash>` | The output of `php tools/gate.php check`, which the next check replaces. |
| `tabularr-mutate/<tree>-<hash>` | Infection's coverage and mutated copies, removed when `tools/mutate.php` ends. |
| `tabularr-vitest-coverage` | A Vitest coverage report, when `--coverage` asks for one. |

What stays in the checkout is read back by a later run: the merge gate's PHPStan caches, compiled
PHP, ESLint cache, and dependency records under `var/local/`, the mutation captures in
`var/local/gate/` and the last mutation run's reports in `var/local/infection/`, and PHP CS Fixer's
cache in `var/cache/`. The compiled PHP in `var/local/opcache` gains a file for each source file a
test process compiles and loses none, so the gate empties it at the start of a landing or a check
when it was last emptied over a week ago or holds more than 300 MB. `NoThrowawayFolderInTheCheckoutTest`
fails when a tool, a script, the visual suite, or a launch entry names a new folder under `var/`,
and its list of kept folders says why each one stays.

## Correct the cause, not the symptom

A fault is corrected where it starts, not where it shows. A special case beside the code that
shows the fault leaves the cause in place, so the next caller that reads the same table, copies the
same pattern, or takes the same read path meets the same fault and needs a special case of its own.
In the maintainer's words, "Do it for long term not quick fixes".

Where the cause is in a shared structure, the structure changes. A column that holds the wrong
value is corrected in the table, with a schema step for the rows already written, rather than
read around in each query that shows it. A repository that answers wrongly for one kind of row is
corrected in the repository, rather than in the page that happened to show the wrong answer first.
A pattern that many callers copy is corrected once, in a helper they all use, and the callers
follow it, rather than one caller getting a variant of its own. The change carries the schema
steps, the tests, and the docs it needs, because a structure that changes without them is a new
cause of the next fault.

A change to a shared structure is measured before it lands, because it reaches every caller. Time
it on a library of realistic size, read the memory it takes, and look at what each page that reads
the structure now shows. When the change costs something a person would notice, such as a slower
page or a longer update, bring it to the maintainer with the measured number, so the decision is
made on the number and not on a guess.

Such a change is made as soon as its cause is found, because the cost of making it grows with
every release. Each released version is a schema and a set of saved forms that a later update must
still carry forward, so a structural change made after a release must also handle every form that
release left behind. The template steps of 0.1.0-beta, for example, stay in the migrator for as
long as Tabularr updates a database from schema 81, which is the oldest schema it still accepts,
so a change that could have replaced them before that release now has to keep them working. In the
maintainer's words, "I hate avoiding work only for that work to be needed doing later on anyway".

## Running the app and querying the database

- Run the app with the `.claude/launch.json` configurations, which [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md)
  lists. The dev router short-circuits the Mercure hub and the cover-image proxy, which
  both hang on an offline machine.
- Query the database with Python's `sqlite3`. `tabularr.db` sits in the directory `db_dir`
  resolves to, beside `runtime.db`. The main connection attaches `runtime.db` as schema
  `runtime`, holding `job_logs`, `job_files`, `job_data_groups`, and `events`, and the `jobs`
  table lives in `tabularr.db`. Data the app produces about itself and can lose goes in
  `runtime.db`, which is prunable, machine-local, and never needed in a backup. User data and
  configuration go in the main database.

A development machine holding a copy of a real library verifies user-visible changes end to end
in the browser, instead of stopping at tests and static analysis.

Every change a person can see in the web UI is checked in the browser before it lands, with no
exception, because a passing suite says nothing about wrapping, spacing, or contrast. Open it with
the browser preview and check each changed page and state, such as an open menu or dialog, Show
Advanced on and off, and the other theme where a color changed, by reading the page's text and
structure and measuring its layout. A screenshot is taken only where a change may render badly
and the person reviewing it must look: a new or rebuilt layout, a fit that depends on the
window's width or on wrapping, text that may be cut off or overlap, or a look the page's text and
measurements cannot prove. It is taken in the light theme only, one picture for each such change
at the size where it is most at risk, and kept with the change's evidence beside a README.txt
that says in one line each what to look at, because most changes need none and every picture
costs the reviewer time. A session whose browser does not open, or shows nothing, stops there and
says so, and the change does not land until someone has looked at it. A clean machine verifies what
a development machine would borrow: installers, systemd, SELinux, first boot, reboot, upgrade,
uninstall, and any claim about a clean install.

All user data, meaning `config.json`, the databases, and the logs, resolves under `TABULARR_DATA_DIR` if
set, else `<app>/data` ([DATA_DIRECTORY.md](DATA_DIRECTORY.md)). The development root is
`<main checkout>/data` and is gitignored. `config.json` is not in the repository, so a
never-booted checkout has none until the first boot creates one from
`src/Config/.config.json.template`.

`db_dir` is per machine, and empty on the server on purpose. There the key is `""`, which
resolves to the default `<data root>/databases`, and a development machine's `config.json` is
never uploaded to it. A development machine holding a copy of a real library names that copy's
directory, because logs and runtime state belong under the development root and the database
does not:

```json
"global_config": { "db_dir": "<absolute path to the database directory>" }
```

Left blank there, nothing fails. The app opens a near-empty database under the data root,
with single-digit `jobs` and zero `media_files`, instead of the real one.

A worktree preview server gets `TABULARR_DATA_DIR` from `tools/preview-server.php`, which every app
configuration in `.claude/launch.json` starts through. The same tool keeps a preview from sending
requests, running jobs, and publishing to another install's hub, as
[RUNNING_LOCALLY.md "Preview isolation"](RUNNING_LOCALLY.md#preview-isolation) says. `TABULARR_DATA_DIR`
names the main checkout's data root, found from the shared git directory. Without it, the first
boot creates an empty database under `<worktree>/data`, and the UI is verified against zero rows.

That root's database copy is shared by every checkout on the machine, and the maintainer replaces
it with a fresh copy of a real library from time to time, usually at an older schema than develop.
So a worktree's code there, in a preview or in a script run with `TABULARR_DATA_DIR` at that root,
updates the copy only with the schema steps develop has, as the main checkout would, and the app
enforces it rather than a rule in a brief, because a worktree that applied its own step 311 while
develop held another step 311 left the copy at a schema no other checkout could read, a backup
nobody had asked for, and backups pruned by retention. The root and the copy say so themselves:
the `shared-copy.json` that `tools/preview-server.php` writes into the root and into the folder of
its copy names the main checkout as the checkout whose code owns the copy, so the rule does not
depend on how a process was started. A start reads the file in the folder of the database it
opens, and the root's when that folder has none, because a private root whose `config.json` was
copied from the main one names the copy's folder in `db_dir` and opens the same copy.
`App\Core\Database\Migration\SharedCopyGuard` asks at every start that meets the
file, web or command line, before anything opens the database, and holds code from any other git
checkout. It compares
the file of each of the worktree's main and runtime schema steps with develop's file at the same
path, and holds the start when one differs or develop lacks it, when the copy is newer than the
worktree's code, and when `TABULARR_DB_PATH` names another database at another schema, whose update
would write its backup into the shared root and prune backups there by the rows that database holds.
The preview tool asks the same before it starts a server, a started worker asks again at every
request, because the main checkout may bring the copy past the worker's code while it runs, and a
script exits with code 1. The copy is the one store of its libraries and connections, as every
database is, so a start that opens it imports nothing of its own data root into it. A data root
that names the copy and holds no file of its own, which `OtherRootsCopy` tells, also starts no
background runner, so only the main root runs schedules and the folder watcher on the copy. A data
root and a database folder without the file, which are every install's, are never held. The
main checkout's own previews and scripts, and `tabularr-master`, which serves the main checkout's
code, are not held. Every started worker on a root with the file reads the copy's schemas at each
request through `SharedCopyWatch`, and one that finds the copy older than its code, as a copy the
owner swaps in leaves it, starts again through `Bootstrap::sharedCopyFellBehind()` and brings the
copy up as its own start would. A worktree with a step develop does not have runs on a private data root with
its own copy, as
[RUNNING_LOCALLY.md "A worktree on the shared copy"](RUNNING_LOCALLY.md#a-worktree-on-the-shared-copy)
describes.

Assert a row count before believing any local browser check. A blank `db_dir`, a missing
`TABULARR_DATA_DIR`, and a fresh data root all look the same: every page renders and every list is empty.
The app shows the directory it opened under Settings → Database, "Database directory". Count
rows there first:

```bash
python -c "import sqlite3;c=sqlite3.connect('file:<db dir>/tabularr.db?mode=ro',uri=True);print(c.execute('select count(*) from media_files').fetchone()[0])"
```

A count in the thousands or more is a copy of a real library. A handful, or zero, is a
development database.

## Repository layout

Every top-level folder has one job, and nothing else sits at the root except tool
configuration and the project documents.

| Folder | Holds |
|---|---|
| `src/` | The application, namespace `App\`. "Code layout" below lists the domains. |
| `bin/` | The CLI entry points, each booting through `bin/_cli_bootstrap.php`. `bin/run.php` runs every user and system task by slug. |
| `web/` | The web root: `index.php`, the development router `router.php`, and the static assets. |
| `tests/` | PHPUnit, Vitest, and Playwright suites, which [TESTING.md](TESTING.md) describes. |
| `tools/` | Developer tools: the gates, the guards, the generators, and the benchmarks. |
| `deploy/` | Packaging, the installers, service units, the bundled runtime's configuration, and the git hooks. |
| `desktop/` | The Tauri desktop shell. |
| `site/` | The website and its content. |
| `presets/` | The preset website, presets.tabularr.com, and the invented library its previews are drawn over. |
| `feedback/` | The feedback website, feedback.tabularr.com, and the receiver of its form. |
| `brand/` | The logo kit, the brand guidelines, and the build that writes them and the app's icons. |
| `api/` | The public API description, `openapi.json` and `openapi.yaml`. |
| `docs/` | The topic docs, indexed by [README.md](README.md). |

Four folders are created at run time and ignored by Git: `vendor/` and `node_modules/` by the
installs, `data/` by the first boot without `TABULARR_DATA_DIR`, and `var/` by the tools and the test
suites.

## Code layout — domain-first (`src/`)

Put new code in the domain it belongs to, not a generic bucket. The `App\` namespace maps to
`src/`, so `App\Web\Foo` lives in `src/Web/Foo.php`. The namespace, the folder, and the DI
provider all line up. Each namespace sits in one layer and names only its own layer and those
below, which CODING_STANDARDS "Layers" tabulates and `LayerDependencyMustPointDownRule`
enforces.

- `App\Kernel` holds `Bootstrap` and the per-domain DI `Definitions`.
- `App\Core` holds `Result` and `ResultHandler`, `Cache` with `VersionedCache`, `Database` with
  `SqliteConnectionFactory`, the statement runner and its retry, `Process` with `CommandRunner`,
  `Http` with `HttpClient`, `Diagnostics` with the memory, process, and port probes, `Logging`
  with `Logger`, and `Utils` with `PathNormalizer`, `Cast`, `RowCast`, and `DateFormatter`.
  `App\Core` imports no domain namespace except `App\Config`. A Core class that needs an answer
  from a domain declares a port that the domain implements, as `WritePolicy`,
  `ManagedToolLocations`, and `FlushedEventsAnnouncer` do.
- `App\Web` holds `WebKernel`, `Routing`, `Controllers`, `Api` for the bearer-token
  `/api/v1/*`, `Presenters`, `Query` with `MediaTableQueryBuilder`, `Repositories`,
  `Templating`, and `Views`, the server-rendered PHP partials.
- `App\MediaTable` holds the media table's field catalog in `Fields` and its saved presets and
  control state in `Presets`. Web, the task engine, and the backup bundle read them there.
- `App\Tasks` is the unified task engine: `Execution` with `TaskLifecycleService` and
  `TaskHandler`, `Batch` with the batch processor and per-path locking, `Cli`, `Plans`, and the
  `System` and `User` tasks. See [TASK_ENGINE.md](TASK_ENGINE.md).
- `App\Library` holds `Scanner`, `Cleanup`, `Rename`, `Merge`, `Watch`, and the identity models.
- `App\MediaProcessing` holds the `Subtitles`, `Audio`, `Conversion`, and `Metadata` processors.
- `App\MediaManager` and `App\MediaServer` hold the two library roles and their satellite
  tables. `App\MetadataProvider` holds the ports of the metadata provider role, a service on the
  internet such as TMDB. `App\MediaInfo` and the connection adapters are the metadata sources.
- `App\Nfo` holds the NFO file reader, the scan's reading, and its tables. See [NFO_FILES.md](NFO_FILES.md).
- `App\Connections` holds one adapter folder per external service and the connection registry.
  `Servarr` speaks the Sonarr, Radarr, and Lidarr API
  ([MEDIA_MANAGERS.md](MEDIA_MANAGERS.md#the-role-and-the-adapter)). `Plex` and
  `Jellyfin` are the media server adapters, the second serving Jellyfin and Emby. `Tdarr`,
  `Unmanic`, and `FileFlows` read the encoders' queues, and `Tmdb` speaks the TMDB API. Each
  declares its connection types in a module class that `ConnectionsDefinitions::MODULES` lists,
  with the services implementing its role's ports, and domain code reaches an adapter only
  through those ports. `Registry` holds `ConnectionRegistry`, `ConnectionRole`, the
  `ConnectionTypes` catalog, the probe ports, and the connection health checks. A new type is a
  folder, a line in `MODULES`, and the few steps outside both that [CONNECTIONS.md](CONNECTIONS.md)
  lists.
- `App\Updates` checks for and installs app updates.
- `App\Auth` is the credential store for users, API tokens, and login attempts.
  `App\Web\Security` holds the guards that read it.
- `App\Streaming` holds the HLS transcode behind in-browser playback, and `App\ImageCache` the
  on-disk artwork and icon caches.
- `App\Backup` holds backup and restore, with the settings bundle in `SettingsBundle` and the
  support exports in `SupportExport`.
- `App\Realtime\Mercure` is the single home for all real-time push.
- `App\Notifications` holds the event catalog, the outbox that holds raised events, the
  flush that writes them as deliveries to the notification targets, and the runner duty that
  raises health alerts. Each other event is raised where its work commits, by
  `TaskEndNotifier`, `TaskFileChangeNotifier`, `ScanNotifier`, and `UpdateService`. Each
  target type is a module beside the others, `Webhook`, `Discord`, `Ntfy`, `Apprise`, and
  `Script`, and the chat types read their words from `ChatNotification` and their link from
  `App\Core\AppAddress`. [NOTIFICATIONS.md](NOTIFICATIONS.md) covers the whole path.
- `App\Config`, `App\Scheduling`, and `App\Tools` hold the rest.

## Load-bearing invariants (each has a full doc and a PHPStan rule or a test)

- Errors are values, not exceptions. Return `Result<T>`, and every `Result` is `->log()`'d
  before it dies. Catch third-party exceptions only at the adapter boundary.
  ([RESULT_FLOW.md](RESULT_FLOW.md))
- Media identity is durable. A scan or a missing file never deletes the
  `media_titles → media_volumes → media_entries → media_items` chain, with `media_entry_items`
  beside it. Only an explicit, user-confirmed purge removes it. `IdentityDeleteMustUsePurgerRule`
  enforces it. ([MEDIA_IDENTITY.md](MEDIA_IDENTITY.md))
- Schema changes go through `SchemaMigrator` and bump `SCHEMA_VERSION`, whose current value
  lives there and is not repeated here. DDL is gated by `PRAGMA user_version` per database, and
  a repository runs no ad-hoc `ALTER TABLE`.
- All SQL uses prepared and bound statements. `prepare() === false` is a loud
  `Result::databaseFailure` rather than a silent empty result. Connections come from
  `SqliteConnectionFactory`.
- The front end is HTMX and Mercure first. The server renders HTML partials, HTMX
  swaps them, and Mercure pushes live updates, so nothing polls. JS is native ES modules under
  `web/assets/js/app/` with no bundler and no build step, one concern per module, and only
  `main.js` touches `window`.
- The page stays where the person left it, because Tabularr behaves as a desktop app rather than
  a website. An action never reloads the page or goes elsewhere and draws again only the row, the
  card, or the count it changed. A dialog closes back to the same scroll, folds, filter, page,
  and selection, with the focus on what opened it or its nearest neighbor. A live update patches
  in place through `data-live-morph`, an item that leaves its view leaves where it was, and the
  answer to a click shows beside it. Only a control whose name says it goes somewhere navigates,
  and a reload or a redirect happens only where the whole app changed under the page, such as a
  sign-in, a restore, a migration, or the server back after a restart. `PageStaysInPlaceTest`
  holds the reasoned allowlist of those places and the live regions.
  ([CODING_STANDARDS.md](CODING_STANDARDS.md#the-page-stays-where-the-person-left-it))
- A queued run that waits for a start time set on it, its `not_before` still ahead, is not
  supposed to run yet, so nothing that shows what is running or about to run shows or counts it
  until that time: the Task Dashboard's Active Now and its count, the top bar's task count, the
  sidebar's Task Activity, the Media Table's task chips, the scan buttons, and `tasks.queued` of
  the API's system summary. Each page reads itself
  again when the first such run starts, and a run brought forward shows at once. A run that waits
  behind a concurrency limit or another run is really waiting to run, so it keeps its card.
  `StartTimeWait` is the one authority, shared with the queue's claim, and the history keeps the
  run's row so a person can stop it. No PHPStan rule can see what a page shows at run time, so
  `ActiveNowCardsTest`, `TaskPartialsControllerTest`, and `TopbarCountsTest` guard each place.
  ([TASK_ENGINE.md](TASK_ENGINE.md#a-run-that-waits-for-its-start-time))
- The Episode Matching card keeps its law, which no change reopens, because each
  time a change let a panel act for another order than the one a person clicked, the card set an
  order nobody chose. A series' order changes on a card in two steps: a click on the order's name
  in the season table, then an action in a panel below it. Every panel is about the clicked order
  alone, Set Episode Order only changes an order, the table's cells and the warning's server lines
  open a dialog of what is wrong that changes nothing, and a click changes only that order's row
  and the panels below the table, so everything above the table stays as it was. The click takes
  the panels of the order drawn before away at once, so no press acts for an order the highlight
  no longer shows while the card is drawn again. `EpisodeOrderCardRulesTest` checks what each panel
  of each order of many series says, `EpisodeOrderCardDrawnTest` draws the card open on each order
  and checks what each of its buttons sends and that a click changes only the clicked row,
  `EpisodeMatchingCardWordsTest` reads the words of the card's code and docs, and
  `tests/js/review-matches-seasons.test.js` and `tests/js/review-matches-card-order-click.test.js`
  check the click. No PHPStan rule can read a drawn card,
  so these tests stand in its place.
  ([METADATA_PROVIDERS.md](METADATA_PROVIDERS.md#the-rules-of-an-episode-matching-card))
- A CSS class belongs to one stylesheet listed in `tools/css-ownership.json`. A feature class is
  used only by its feature, a shared class lives in a component file under a name without a
  feature word, and a UI pattern that has a component is used through that component and its size
  variants. `tools/css-class-ownership.mjs` enforces it in `npm run lint:css` and in the
  `pre-commit` hook. A case allowed on purpose is a manifest exception with its reason.
  ([STYLE_GUIDELINES.md](STYLE_GUIDELINES.md#class-ownership-and-naming))
- Every media byte moves through `App\Core\Files\FileTransfer`. It decides the device before
  anything calls `rename()`, because PHP hides `EXDEV` behind its own unverified copy. It then
  renames or streams into the destination's hidden `.tmp/`, fsyncs, verifies, renames into place,
  and unlinks the source last. `rename()` and `copy()` are not callable in `App\` outside a
  reasoned allowlist, `FileTransferMustBeUsedRule`, and `FileInstaller` owns the identity
  transition on top of it. A task writes its output beside the file it replaces, as
  `<source dir>/.tmp/.<stem>.<8 hex>.<ext>.tabularr-part` under the default `temp_placement=beside`, which makes
  the install a rename rather than a cross-device copy. `TempPathProvider` keeps the app's own
  scratch under the data root and nothing else. `.tmp/` is invisible to the walk, the scan
  policy, and the watcher, and the one spelling lives in `TempDirectoryNames`. The folder alone does
  not keep a file out of Plex, so every name given to a file that is not in its place yet comes from
  `TempDirectoryNames::waitingName()`, which starts it with a dot and ends it in `.tabularr-part`, an
  ending no media server, media manager, or player reads, and `WaitingNamesAreUnreadTest` holds it.
  `ToolOutputFormats` tells FFmpeg and mkvmerge the format such a name's own extension names.
  ([FILE_TRANSFER.md](FILE_TRANSFER.md))
- Every read of a subtitle track inside a video goes through `EmbeddedSubtitleReader`. mkvextract
  and ffmpeg read a whole file to keep a few megabytes of subtitle blocks, while an MKV that
  mkvmerge wrote places every block of a subtitle track in its Cues, so the reader reads those
  blocks alone where the Cues place as many as the track's statistics tag counts, and writes what
  mkvextract writes, byte for byte. Every other case is read over the whole file by the tool that
  read it before. `SubtitleTrackReadsGoThroughTheReaderRule` fails a command line that extracts or
  streams a subtitle track anywhere else, outside a reasoned allowlist of remuxes and burns.
  ([CODING_STANDARDS.md](CODING_STANDARDS.md#reading-a-subtitle-track-inside-a-video--embeddedsubtitlereader-owns-every-read))
- Every file name the app writes is fitted by `LongNamePolicy` before it reaches the disk. Only
  the title is cut, a folder is never shortened, and Restore, Undo, and put back keep the exact
  name. `FileTransfer` refuses a component past 255 bytes, and `FileTransferNamePolicyTest`
  classifies every caller. ([NAME_AND_PATH_LIMITS.md](NAME_AND_PATH_LIMITS.md))
- Single authorities own these concerns, and nothing re-reads `getenv('MERCURE_*')`, its
  siblings, or hand-rolls one of them.

  | Concern | Authority |
  |---|---|
  | The data root | `AppDataRoot`, which resolves `TABULARR_DATA_DIR`, else `<app>/data` ([DATA_DIRECTORY.md](DATA_DIRECTORY.md)) |
  | Paths | `PathNormalizer` |
  | Date and time display | `DateFormatter` |
  | Real-time push | `MercureTopics` and `MercureEvents` |
  | Connections | `ConnectionRegistry`, `ConnectionTypes` for what each type declares, `ConnectionRole` for the role it plays |
  | Media kinds | `MediaKind`, every spelling of one and every per-kind rule that is data ([MEDIA_KINDS.md](MEDIA_KINDS.md)) |
  | Video resolutions | `App\MediaInfo\VideoResolution`, which turns a width and height into a resolution label in PHP and in SQL, and `MainVideoStream`, which tells the video from a cover image |
  | Version identity | `AppVersion` ([VERSIONING.md](VERSIONING.md)) |
  | Settings | `App\Config\SettingsRegistry` |
  | Connections in use | `ConnectionInUseSql`, whether a connection is in use and whether Tabularr can ask it |
  | Counted words | `CountFormatter` and `app/count-formatter` |
  | Spans of time | `DurationFormatter` and `app/count-formatter` |
  | Episode codes | `EpisodeCode` and `app/episode-ordinal` |
  | File types a feature takes | `VideoContainers` and the capability methods of `SubtitleFormat` |

  A settings key has one store, `config.json` for deployment configuration and `app_settings`
  for preferences, and is never written or read in both. `SettingsRegistry` declares every
  setting's key, type, default, bounds, and store, and holds developer-curated defaults with no
  UI as a plain `public const` with no store row. Read a registered key through
  `Config::setting*()` and never restate its default inline, which PHPStan enforces. See
  CODING_STANDARDS "Settings storage — one owner per key".
- Access control is deny-by-default in the kernel. `App\Web\Security\AuthGuard` runs in
  `WebKernel::dispatchRequest()` before the router, so a new route is protected the moment it is
  registered. `PublicRouteRegistry` is the only allowlist, holding `/login`, `/api/health`,
  `/migration-status`, and the `/api/v1/*` prefix, which carries its own bearer token. The
  migration gate replaces every page, sign-in included, so its status endpoint is public and
  returns schema version numbers and a step description and nothing else.
  `RouteAuthCoverageTest` walks the real routing table and fails the build on anything wider.
  Auth policy lives in `config.json`, which is the lockout escape hatch, and the credential lives
  in the `users` table. Never trust `X-Forwarded-For` without `security_trusted_proxies`.
  ([SECURITY.md](SECURITY.md))
- A library scan fills in everything a newly found item needs, and refreshing belongs to "Scan
  & Update". The scan that finds a title asks every media manager, media server, and metadata
  provider about it, Lidarr and name matching included. A plain [Library Scan](../site/content/manual/system-tasks/library-scan.md) that finds
  nothing new asks nothing, because its phases are scoped to `ScanState`'s changed-title ledger
  and to records of earlier fills that got no answer, and an answered item is never asked
  again. Only the `force*` gates walk the whole scope. A whole-scope walk on a plain scan turns
  a one-minute scan into a fifty-minute one with correct results, so no test fails, and a new
  item left for Scan & Update has no symptom until a person looks.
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
  Read [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) before adding any work to the scan
  path.
- Developer-facing surfaces are gated on `development_mode`, a `config.json` key with
  `store=file` that is off by default. It hides `/settings/developer` and its `/ui/settings` twin
  behind a 404, the sidebar entry, and the runtime internals in the topbar memory panel. Read it
  with `Config::fileSettingBool()`, because `settingBool()` on a `store=file` key returns the
  registry default. Views read the `$developmentMode` template global, which
  `WebRuntimeBootstrapper::beginRequest()` sets, and never a value latched on a long-lived
  object. A new developer-only surface gets the same gate. It is not access control, which
  `AuthGuard` has already done. It decides whether the feature exists on this install.
  [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md#development-mode--the-developer-facing-surfaces) is the
  guide.
- A task's knobs are declared options rather than constants in a method body, and they resolve
  through one precedence chain: the engine baseline, then `app_settings` `tasks.default_*`, then
  the task's `#[Task]` defaults, then the preset, then the per-run value from the UI, the API, a
  webhook, or the CLI `--option`. A tier may only override the tiers below it, and never invents a
  default for a task that declared none, because that lands at tier 3 and overrides the user's
  setting. Task-specific keys reach a task only through `TaskRunOptions`. See CODING_STANDARDS
  "Task options — three tiers, one owner" and [TASK_ENGINE.md](TASK_ENGINE.md).
