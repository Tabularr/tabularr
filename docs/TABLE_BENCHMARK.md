---
covers:
  - tools/table-bench.php
  - tools/table-bench-core.php
  - tools/scroll-bench.mjs
  - tools/scroll-bench-core.mjs
---

# Table load benchmark

`tools/table-bench.php` measures how long the media table takes to load on a frozen copy of a
real library, and flags the loads whose query costs far more than an unfiltered one. It is a
tool someone runs by hand or hands to an agent, not a test, and nothing in the gate runs it.
Every run is kept, so a later run is compared case by case with an accepted baseline.
The scroll benchmark at the end measures the other half, what the browser does with the rows.

A slow case usually means a plan that does not use an index for what it filters or sorts on.
The report hands over the rules, the query plans, and the auditor's findings for every flagged
case, so the investigation starts from evidence rather than from a reproduction.

## When a change is timed

A change is timed before it lands whenever it changes a statement the Media Table can read: the
table's own statements, a calculated field, a filter, a sort, an index, or a part they share, such as
`SameIdentitySql`. It is timed twice, against `develop` and against the last release, on the same
snapshot of a large library. The comparison with `develop` shows what the branch does, and the one
with the release shows what a person who updates will notice, which several small changes of one
version can add up to without any of them standing out. For a calculated field, time it as a filter,
as a sort, and as a column, the first time after a change to the library and the second, because a
kept set answers the second in a few milliseconds and hides the read behind it.

## Routine

| When | Command | What to read |
|---|---|---|
| Once, to start | `snapshot`, then `run --profile=standard` overnight on an idle machine, then `accept <run>` | The flagged cases and the field groups, which are the performance debt at the start. |
| Every week or two | `run --profile=quick` | The comparison the run prints against the baseline. |
| Before merging a change to filters, sorting, indexes, or the table query | `run --profile=quick --label=<branch>`, plus `--only` patterns for the sources the change touches with `--profile=standard` | Regressions and row count changes in the comparison. |
| After a schema bump lands on the trunk | `run --profile=quick --migrate`, then a standard run and `accept <run>` | The notes and plan changes the migration caused. |
| Every few months, or after the library grows a lot | a new `snapshot`, then a new baseline | Nothing to compare. A new snapshot starts a new history. |

Every command needs `TABULARR_DATA_DIR` to name an existing data root, and a run needs Xdebug off and
OPcache on, which is how production runs PHP:

```bash
TABULARR_DATA_DIR=/path/to/data php -dxdebug.mode=off -dopcache.enable_cli=1 tools/table-bench.php run --profile=quick
```

The tool never falls back to the default data root, because in a worktree that directory does
not exist yet and booting would create an empty one.

## Commands

| Command | What it does |
|---|---|
| `snapshot [--name=N] [--source=PATH]` | Copies the library database into a new snapshot with the SQLite backup API. The name defaults to today's date. |
| `snapshot --from=S --name=N` | Clones snapshot `S`, keeping its sampled values, so runs of the clone compare with runs of `S`. |
| `run [options]` | Measures every case, measures each regressed case once more, writes the run file, and its report, and compares the run with the accepted baseline. |
| `report <run> [thresholds]` | Renders a run's report again, for example with other budgets. |
| `compare [<baseline>] [<run>]` | Compares two runs. With one argument or none it compares against the accepted baseline. |
| `accept <run>` | Makes a finished run the baseline of its snapshot. |
| `list` | Lists the snapshots and their runs, marking each baseline and each unfinished run. |

A `<run>` is a run ID such as `20260922-201134-quick`, a path to its `.jsonl` file, or `latest`.

| Run option | Effect |
|---|---|
| `--snapshot=S` | The snapshot to run on. It defaults to the newest one. |
| `--profile=quick\|standard\|full` | How much of the filter catalog to sweep. It defaults to `quick`. |
| `--kinds=scenario,preset,combo,context,filter` | Which case kinds to measure. It defaults to all five. |
| `--views=flat,folder` | The views the filter sweep uses. It defaults to the profile's views. |
| `--only=PATTERN,...` | Keeps the cases whose key matches a shell pattern, such as `filter:*:video.*`. |
| `--limit=N` | Keeps the first `N` cases. |
| `--repeats=N` | The number of hot loads per case, whose fastest is the hot time. It defaults to 1. |
| `--label=TEXT` | A suffix for the run ID, such as a branch name. |
| `--column-preset=ID` | The column preset every load uses. It defaults to the one the table resolves with none chosen. A preset that sorts sets the order every case loads in, as a page load does. |
| `--migrate` | Allows the boot to migrate an older snapshot to this code's schema. |
| `--drop-os-cache` | Drops the Linux page cache before every cold load. It needs root. |
| `--refresh-values` | Samples the filter values again instead of reading the snapshot's `values.json`. |

The exit code is 0 when nothing got worse, 1 for a regression, a case that stopped loading, or a
changed row count, 2 when the two runs are incomparable, and 3 when the
tool could not do its job.

## What one case measures

A case is one table load through `MediaTableService::fetchRows()`, the call behind a table
page or a scroll, at the saved page size with no filter preset. It loads in the column preset's
sort when the preset has one and in the saved default sort otherwise, and the report's Settings
table names which as `sort_source`. A `sort:` case names its own order, as a header click does.
HTML rendering is not part of it.

| Sample | How it is taken | What it answers |
|---|---|---|
| Cold | The library connection is closed and reopened first, so SQLite's page cache is empty. | What the first load after a restart or an eviction costs. |
| Hot | The same load again, `--repeats` times, keeping the fastest. | What a repeated load costs with the pages cached. |
| Query | One more hot load through `MediaTableRepository::fetchRows()` alone. | The query part, without the payload the service builds around it. |

Hot minus query is the payload cost, which is roughly the same for every case. The baseline
ratio uses the query times for that reason, since a constant would hide a filter ten times the
baseline's cost.

A filter-sweep case skips the service and times the repository alone, for its cold load and its
hot loads both, so its hot time and its query time are one number. Its rules are resolved the way
the service resolves them. The load matrix measures the payload once, and measuring it again for
each of a thousand filters would double the run.

After the samples, the tool builds the case's queries with `MediaTableQueryBuilder` and
`FolderGroupQueryBuilder`, runs the materializers the load ran, and records
`EXPLAIN QUERY PLAN` for each query. Violations that `QueryPlanAuditor` raised during the
loads are recorded beside the plans. The auditor checks a statement once per connection, so a
finding appears on the first case that ran that statement.

A case names a count cache state, because the folder view's group count and the unfiltered
flat total are cached in `cache_folder_counts`:

| Key part | View | Count cache |
|---|---|---|
| `flat:none` | Flat | Not used. A filter, a search, or a deep page's known total leaves the flat count uncached, so it runs on every first page. |
| `flat:empty` | Flat | Emptied before every load, so the total is computed. |
| `flat:filled` | Flat | Filled by an untimed load first, so the total is a cache hit. |
| `folder:empty` | Folder | Emptied before every load, so the group count is computed. |
| `folder:filled` | Folder | Filled by an untimed load first, so the count is a cache hit. |

A `flat:none` case is measured against `baseline:flat:empty`, the unfiltered flat load that
counts too.

## Case kinds

| Kind | Key shape | What it covers |
|---|---|---|
| Load matrix | `baseline:<view>`, `scope:<view>:library-<id>`, `scope:<view>:path`, `sort:<view>:<sort>`, `deep:<view>:page-50` | The unfiltered table per view and cache state, each library alone, one folder, ten other sort orders, and a deep virtual-scroll page. Five of the orders are keys `MediaTableQueryBuilder` cannot page by ID, one per joined source, because a column preset can make any of them the order a page opens in. |
| Preset | `preset:<view>:<id>` | Every saved filter preset. |
| Combination | `combo:<view>:<name>` | The hand-picked rule combinations in `TableBenchCases::COMBINATIONS`. |
| Additional files | `context:<view>:<name>:<mode>`, `context:<view>:<name>:<mode>:scroll` | The filters in `TableBenchCases::CONTEXT_FILTERS` in each Additional files mode, `matches`, `folder`, and `title`. A first page fills its match set and filter sets every sample. A `scroll` case loads the second virtual-scroll page with the match set, filter sets, and folder count its first page kept. A filter marked `per_library` is also loaded as `<name>-library-<id>` for each library, without a `scroll` case. |
| Filter | `filter:<view>:<field>:<operator>:<value class>` | The filter catalog, one rule at a time. |

A filter rule is measured with each value class its operator takes:

| Value class | Value | Why |
|---|---|---|
| `absent` | A value no row holds, such as `__table_bench_absent__` or a number out of range. | It matches nothing, which is the worst case for a plan that walks the sort index looking for a page of matches. |
| `present` | A value the library holds, sampled once per snapshot into `values.json`. | It matches a real share of the library. |
| `none` | No value, for `is_null`, `is_not_null`, `is_tagged`, and `is_untagged`. | The operator takes none. |
| `true`, `false` | `1` and `0` for a boolean field. | Both halves of the column. |

| Profile | Operators | Value classes | Filter views | Filter cases | Duration |
|---|---|---|---|---:|---|
| `quick` | `is_not_null` and the first value operator of each field | `absent`, one boolean value | Flat | 1,053 | 49 min measured |
| `standard` | Every operator the field offers | All | Flat | 5,304 | about 4 h at the quick rate |
| `full` | Every operator the field offers | All | Flat and folder with an empty cache | 10,608 | more than 8 h |

Every profile also measures the load-matrix, preset, combination, and Additional files cases, which take a few minutes. The durations were
measured on a Windows development machine with a large snapshot, where the slowest filter
cases take 10 to 19 s a load. A standard baseline serves quick runs too, because the comparison
matches the cases both runs selected and says so in a note.

The Rows column of a report is the number of rows the case matched, which tells a narrow
filter from a broad one.

## Snapshots

A snapshot is a frozen copy of a library, and it is a data root of its own. Freezing the data is
what makes two runs months apart comparable, because the library underneath them has not
changed. Its `config.json` names port 1, through `App\Config\ScratchDataRoot`, so a run publishes
no event to the Mercure hub of a Tabularr installed on the same computer.

A snapshot is several gigabytes that the tool can make again, so it lives under the system temp
directory, never in a checkout or a data root. The runs are small files that `compare` and
`accept` read back, so they stay under the data root.

```text
<system temp>/tabularr-bench-snapshots/
  <name>/
    config.json              copied from $TABULARR_DATA_DIR, with every *_dir key blanked and port 1
    databases/tabularr.db
    snapshot.json            the source, row counts, schema, page layout and config changes
    values.json              the sampled filter values, written by the first run
    run.lock                 the run lock, whose time is when a run last used the snapshot
    logs/  runtime/  ...     what the app writes while a run boots on it
$TABULARR_DATA_DIR/bench/
  runs/<name>/
    <run id>.jsonl           the run: a meta line, one line per case, an end line
    <run id>.md              its report
    <run id>.compare.md      its comparison with the baseline
    baseline.txt             the id of the accepted baseline
```

The blanked directory keys make the database, logs, and temporary files of a run resolve inside
the snapshot, and keep a trash directory from another machine from stopping the boot. The
libraries, connections, and settings stay as they are. A run points `TABULARR_DATA_DIR` at the snapshot
and unsets `TABULARR_DB_PATH` and `SCRIPTS_DEV_DB_PATH`, then refuses to measure if the app
opened any other database. Nothing a run writes reaches the database the development servers use.

A 5.6 GB library copies in 20 to 80 s. `runtime.db` is not copied, and the app creates an empty
one inside the snapshot.

Booting migrates a snapshot whose schema is older than the code, and a migrated snapshot cannot
go back. A run therefore refuses an older snapshot unless `--migrate` is passed. On the trunk,
pass it and accept the run as the new baseline. On a branch with a schema bump, clone the
snapshot first and run the clone, so the shared snapshot stays at the trunk's schema:

```bash
TABULARR_DATA_DIR=/path/to/data php tools/table-bench.php snapshot --from=2026-09-22 --name=my-branch
TABULARR_DATA_DIR=/path/to/data php -dxdebug.mode=off -dopcache.enable_cli=1 tools/table-bench.php run --snapshot=my-branch --migrate --profile=standard
```

The clone keeps the original's lineage, so its runs compare with the original's baseline, and
the comparison notes the schema difference.

Each snapshot holds a run lock. A second run on the same snapshot stops at once, because two
runs slow each other down and empty each other's count cache.

The system temp directory is `%TEMP%` on Windows and `/tmp` on Linux and macOS, and `TMPDIR`
names another one, which a Linux machine whose `/tmp` is held in memory needs for a snapshot of
several gigabytes. Snapshot names are shared by every data root on one computer, so a second
data root picks names of its own.

`snapshot`, `run`, and `list` first remove what has expired, and say what they removed:

| What | Removed when |
|---|---|
| A snapshot | Nothing has run on it or cloned it for 30 days. A snapshot another run holds the lock of stays. |
| A snapshot's runs | The snapshot is gone, no clone names it as its lineage, and its newest run is over 180 days old. |

A snapshot in weekly use therefore never expires, and one left from a finished investigation
gives its disk back a month later. `list` still shows the runs of a removed snapshot, so
`report` and `compare` keep working on them.

## Reading a report

| Section | What it holds |
|---|---|
| Summary | Case counts by outcome, the duration, and the thresholds that flagged cases. |
| Settings | Page size, sort, column preset, page cache, OPcache, PHP, and SQLite versions. |
| Load matrix | Every load-matrix case. |
| Flagged cases | Every case with a verdict, slowest first. |
| Flagged by field group | The filter cases per field source, with the median and slowest query, slowest group first. |
| Slowest cases | The 25 slowest cases whatever their verdict. |
| Rejected and failed cases | Cases the app refused as a filter, and cases that failed to load. |
| Plans of flagged cases | The rules, auditor findings, and full query plans of each flagged case. |

| Verdict | Meaning | Default threshold |
|---|---|---|
| `over-budget-hot` | The hot load is slower than the budget. | 1000 ms, `--budget-hot-ms` |
| `over-budget-cold` | The cold load is slower than the budget. | 3000 ms, `--budget-cold-ms` |
| `heavy` | The query costs at least this multiple of its view's baseline query, and at least the floor. | 10 times, `--heavy-ratio`, and 100 ms, `--heavy-floor-ms` |
| `rejected` | The app refused the rule, which is a benchmark case the catalog offers but the filter compiler does not accept. | |
| `error` | The load failed. | |

The budgets are starting points. After the first standard run, set them from its distribution
and pass the same values to every later `report`.

| Plan flag | Meaning |
|---|---|
| `full-scan:<alias>` | A table is scanned without an index. |
| `correlated-subquery` | A subquery runs once per outer row. |
| `temp-b-tree` | Rows are sorted or grouped in a temporary B-tree instead of read in index order. |
| `automatic-index` | SQLite built a temporary index, because none fit. |

A flag is prefixed with the query it is on, such as `count` or `group_count`. The report shows
only the flags beyond the baseline's, because the unfiltered page already sorts its 200 rows in a
temporary B-tree and looks up each row's item in a correlated subquery. A walk of the sort index
raises no flag, since every paged query does it. A plan identical to the baseline's can still be
slow when the filter matches few rows, and then the timing is the only signal.

## Comparing with a baseline

A run compares itself with the accepted baseline of its snapshot when it finishes, prints a
summary, and writes `<run id>.compare.md`. Cases are matched by key.

Before it reports, the run measures every regressed case and every case that stopped loading once
more, and keeps the faster of each sample. Other work on the machine only ever adds time, and on a
development machine shared with other sessions a slow case varied by up to three times between
runs, so a regression counts only when the second measurement repeats it.

| Change | Rule |
|---|---|
| Regression | A hot, cold, or query time grows by more than 1.5 times and by more than 50 ms. Change them with `--tolerance` and `--floor-ms`. |
| Improvement | The same rule in the other direction. |
| Row count change | A case returns a different number of rows on the same snapshot, which means the change altered what the filter matches. |
| Plan change | A plan gained or lost a flag. |
| Stopped loading | A case that loaded now fails or is rejected. |

Runs that selected different cases, such as a quick run and a standard baseline, compare on the
cases both measured, and the comparison notes it instead of listing the rest as missing.

Two runs are incomparable when they measured different libraries, measured cases by different
versions of the method in `TableBenchCases::METHOD_VERSION`, or differ in page size, sort,
column preset, visible columns, page cache, file checks, OPcache, operating system, or host.
Numbers from a Windows development machine and a Linux guest never compare, so each keeps its own
baseline.

## Investigating a flagged case

1. Read the case's entry under "Plans of flagged cases" for its rules, auditor findings, and plans.
2. Compare the plan with the baseline's plan in the same report. A new `full-scan`, a
   `correlated-subquery` on a satellite table or a `temp-b-tree` over the whole scope names the
   missing index.
3. When the plan matches the baseline's and the case matched few rows, the query walks the sort
   index until it finds a page of matches. The fix is a plan that seeks the filtered column first.
4. Reproduce the case alone with `run --only=<key> --kinds=<kind> --label=before`.
5. Make the change, run the same command with `--label=after`, and compare the two runs with
   `compare <before run> <after run>`. The row counts must match.
6. Run the standard profile before merging, so the fix is measured against every other case too.

## Reference runs on a Linux guest

A Linux virtual machine holding a copy of a production library is the reference, because it runs
the bundled FrankenPHP runtime the way production does. It also records `rchar` and `read_bytes`,
and it can drop the page cache for a truly cold load.

1. Install the app from the `.deb` and restore the library copy into its data root.
2. Copy `tools/table-bench.php` and `tools/table-bench-core.php` into the install's `tools/`
   directory, next to its `vendor/`.
3. Stop the service, so its workers do not share the CPU and disk with the run.
4. Create a snapshot and run it as root, with the bundled runtime:

```bash
TABULARR_DATA_DIR=/var/lib/tabularr /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/tools/table-bench.php snapshot
TABULARR_DATA_DIR=/var/lib/tabularr /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/tools/table-bench.php run --profile=standard --drop-os-cache
```

Copy the `bench/` directory off the guest before it is thrown away, since the baseline run lives
there. The snapshot itself is in the guest's temp directory and is made again on the next guest.

## The timed speed run

`tools/speed-run.php` times what a person waits on through a running Tabularr, where the table
load benchmark times the table's repository in one process. It asks the Media Table in Flat and
Folder view, the first blocks of both views and the second block of the Folder view, the top bar's
two parts, the Metadata Matches overview and its menu, the page of the first title the table lists,
a search, and the Flat view filtered by *Files on This Item*, a calculated field that is counted over
the whole library, each six times by default. The first time of each is its cold time and the median of
the rest its warm time. It then runs a plain library scan with the command it is given and times it.
A page is asked for as a browser opens it, with no JSON in its Accept header, and a block, a search,
and a top bar part as the page's scripts ask, because the app takes a request that accepts JSON for
the grid's own and counts a Folder view before it answers, where a page shows its folders first.

It saves the figures as `speed-run-<UTC time>.json` in the folder it is given, compares them with
the newest run already saved there, and names each request whose cold or warm time got more than a
fifth longer, by more than 5 ms. Its exit code is 1 when it names one, 0 when it names none, and 3
when it could not run.

```bash
php tools/speed-run.php run --url=http://127.0.0.1:7676 --runs-dir=/home/lab/speed-runs \
    --restart="sudo systemctl restart tabularr && sync && echo 3 | sudo tee /proc/sys/vm/drop_caches" \
    --scan="sudo -u tabularr TABULARR_DATA_DIR=/var/lib/tabularr /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/bin/library-scan.php --run-all true" \
    --label="0.2.0-beta"
php tools/speed-run.php compare earlier.json later.json
```

It runs before each release, as step 7 of the release procedure in
[VERSIONING.md](VERSIONING.md#release-procedure) says, on a lab guest that holds the large-library
stand-in: a copy of a production database with every key blanked and each live file laid out at
its own path as a sparse file of its recorded size and modified time, so a plain scan finds the
library as the copy recorded it. The guest is sized like a small server, four cores and 6 GB, and
runs nothing else. The figures move with the guest's load, which is why the run is outside the
gate. Keep each release's figures in the same folder, off the guest, so the next release compares
with them. A request with no figure in the earlier run is listed and not compared.

The gate holds what a timing cannot: the query plans, the statement counts, and the kept counts
that docs/CODING_STANDARDS.md "Speed checks" lists.

## Handing a run to an agent

This instruction is enough for an agent that has the repository and this document:

```text
Run the table load benchmark as docs/TABLE_BENCHMARK.md describes: the quick profile on the
newest snapshot, compared with its accepted baseline. Report every regression, row count change
and case that stopped loading, then the ten slowest flagged cases with the plan flag or reason
that explains each one. Do not change code. If there is no snapshot or baseline yet, stop and say
which command is needed.
```

## Limits

- HTML rendering is not measured, so a slow template does not show up.
- A cold load empties SQLite's page cache and not the operating system's, except with
  `--drop-os-cache` on Linux. On Windows a cold load reads from the file cache.
- A new filter field adds cases and a renamed one shows as missing and added, because keys come
  from the catalog.
- The first run on a snapshot samples a value for every filter field, which takes about 25 s.

## Scroll benchmark

`tools/scroll-bench.mjs` loads `/media` in Chromium through Playwright and moves the table's
scroll container a fixed distance every animation frame, then reports how long the frames took.
A fixed distance a frame is a fixed workload, so two runs compare. Scrolling with the wheel
does not compare, because the browser coalesces wheel input when frames run long, and the
same gesture then covers a different distance on a slow build than on a fast one.

```bash
node tools/scroll-bench.mjs --url=http://127.0.0.1:8321 --query="view=folder&sort=filename" --throttles=1,4,6 --out=runs/master.jsonl --label=master
```

It needs a running server that admits this machine without a sign-in, such as a preview
server. It uses nothing of the app but the scroll container and a blank probe, so it measures
any table that scrolls one. The pointer rests over the table during a sweep, as a hand on a mouse does, so the
hovered row changes as rows pass under it. `--no-pointer` leaves it outside.

A run loads the page once, then sweeps at each throttle and speed. Before a sweep the table
returns to the top at full speed and waits until no request has started or finished for 1.5
s. The CPU throttle then applies for the sweep alone. A sweep that reaches either end turns
back, so the same number of frames always moves the table.

| Option | Effect |
|---|---|
| `--url=URL` | The app's base url. Required. |
| `--query=QUERY` | The `/media` query string, which picks the view, presets, sort, and filters. |
| `--throttles=1,4,6` | The CPU throttle rates, one round of sweeps at each. It defaults to 1 and 4. |
| `--speeds=100,400,1500` | Pixels a frame. The defaults are a steady read, a quick skim, and a fling. |
| `--frames=N` | Frames a sweep. The defaults are 150, 120, and 60. |
| `--repeats=N` | Sweeps at each throttle and speed, pooled into one result. |
| `--viewport=WxH`, `--dpr=N` | The window size and device pixel ratio. They default to 1920x1080 at 1. |
| `--executable=PATH` | Another Chromium build, such as Brave, instead of Playwright's. |
| `--selector=CSS` | The scroll container, `#media-table-wrapper .virtual-table-shell` by default. |
| `--blank-probe=EXPR` | How a frame tells an unfilled viewport: a JavaScript expression of `shell` that returns the unfilled share of the viewport, from 0 to 1. The default, `shell.gridUnfilled`, is the share of the grid's last frame drawn as placeholders. `none` turns it off. |
| `--work-probe=EXPR` | A JavaScript expression of `shell` that returns an array the page appends each frame's script time to, in milliseconds. The canvas grid keeps one as `shell.gridFrameWork`. The sweep empties it first. `none`, the default, turns it off. |
| `--out=FILE`, `--label=TEXT` | Appends the run to a JSONL file, every line carrying the label. |
| `--budget-p90-ms=N`, `--budget-long-task-ms=N`, `--budget-work-p90-ms=N` | The budgets that make the exit code 1. |
| `--no-lock` | Starts at once. By default a run waits while another run on this machine holds the lock file `tabularr-scroll-bench.lock` in the temp directory, because two runs at once slow each other. A lock left by a process that has gone is taken over, and an empty one once it is 10 s old. |

The exit code is 0 when every sweep is within the budgets, 1 when one is
over or the page threw an error during the run, and 3 when the tool could not do its job. A
page that throws partway through a frame draws less and measures cheaper, so its numbers
compare with nothing.

| Column | Meaning |
|---|---|
| `p50`, `p90`, `p99`, `max` | Milliseconds between consecutive animation frames. 16.7 is every frame at 60 Hz. |
| `>50` | Frames longer than 50 ms, which a reader sees as a stall. |
| `fps` | Frames a second over the sweep. |
| `long` | The long tasks the sweep saw, their total, and the longest, in milliseconds. |
| `blank` | The average unfilled share of the viewport over the sweep's frames. |
| `req` | Requests the page made during the sweep, which are the pages it fetched. |
| `work` | The page's script time a frame from the work probe: median, 90th percentile, and largest, in milliseconds. |

Read the frame times beside `blank`. A table that shows empty rows while it waits for a page
draws cheap frames, so a fling can look smooth while the reader sees nothing. The probe reads
the frame already drawn before the next move, so it adds a hit test to each frame and never a
layout.

The first line also reports the load: `loaded` is the time until the scroll container can
scroll, and `settled` the time until the network went quiet. A request open for 20 s counts
as long-lived and stops holding the wait, because Playwright never reports the end of the
Mercure shared worker's script. `settled` is therefore about 20 s on every run, and is not a
load time. Playwright's own `networkidle` state never arrives on this page for the same reason,
so a script that waits for it runs to its timeout.

Headless Chromium is not tied to a display, and frames shorter than 16.7 ms appear in its
runs, so `p50` and `fps` can read better than a screen allows. Compare runs on `p90`, `p99`,
`>50`, `long`, and `blank`.

Once frames keep pace with the display, the frame times stop moving: a change that adds 2 ms
of script to a frame still shows 16.7. The work probe measures that cost directly. It times
the page's own scroll handling and drawing for each frame, under the same CPU throttle, so
`work` compares two builds where the frame times read the same.

Headless Chromium also paints without a GPU, so a run on this tool shows script, style, and layout
costs and understates what a real screen pays to composite. CPU throttling slows the main
thread alone. A trace recorded in the real browser on the slow machine, with DevTools'
Performance panel, is the check that a result holds there.

