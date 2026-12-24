---
covers:
  - tools/gate.php
  - tools/gate
  - tools/docs-affected.php
  - deploy/git-hooks
---

# Merge gates

A branch lands on a trunk through one command, `php tools/gate.php land`. It builds the merge
commit beside the trunk, tests that commit, and moves the trunk to it when the merge has no failure
that the trunk does not have. A branch that fails leaves the trunk and its checkout as they were.

There is no baseline to capture. A failure is compared with the trunk when one happens, and only
that failure is run there.

## The two trunks

The repository has two trunks, and neither takes a commit or a merge made by hand.

| Trunk | What it holds | What lands on it |
|---|---|---|
| `develop` | The next version | Every branch, by default |
| `master` | What users have, the last release and its fixes | A release, and with `--into=master` a fix or a website change that cannot wait for the next release |

A branch for `master` starts from `master`, so it carries nothing of `develop` that users do not
have yet. After it lands, merge `master` into a branch of `develop` and land that branch the same
day, so `develop` holds the fix too. [VERSIONING.md](VERSIONING.md#release-procedure) says how a
release moves `master`, and before its tag the release is timed against the release before with
`tools/speed-run.php`, because a landing holds the query plans and statement counts of the requests
a person waits on and no timing, which moves with the machine's load.

## The commands

| Command | What it does |
|---|---|
| `php tools/gate.php land <branch> --message="..." [--into=master]` | Queues the branch, tests its merge, and moves `develop` to it, or `master` with `--into=master`. |
| `php tools/gate.php status` | Shows the landing at work with about how long is left, the branches that wait with about when the turn of each comes, the checks, the last landings, the last failure, each test that failed beside other work and passed alone since 2026-11-24 15:59 UTC, with how often, and how much memory PHPStan used at the last landing. |
| `php tools/gate.php stop [<branch>]` | Ends the landing of the branch this worktree is on. With a branch it ends that branch's landing, or takes the branch out of the line. |
| `php tools/gate.php check [--keep-going] [<test file>]...` | Runs the guards, the tests that name what this worktree changed, or the test files named, and the tools on the changed files, to the first failure. `--keep-going` runs them all. |
| `php tools/gate.php renumber [--into=master]` | Merges `develop` into the branch of this worktree, or `master` with `--into=master`, and gives the branch's new schema steps the numbers after the trunk's, as "Renumbering a schema step" describes. |

Every command runs from any worktree of the repository. It runs the gate's code as the trunk's
commit holds it, unpacked once into `<git dir>/gate/code/`. A branch cut weeks ago therefore lands
with today's gate, and a landing never changes the code that runs it. `<git dir>` is the shared Git
directory, which `git rev-parse --git-common-dir` prints. `--here` runs the code of the checkout
the command was started in, for work on the gate itself. A landing then prints that checkout and its
commit, and `status` shows them.

A landing that waits runs the gate the trunk has on its turn. When a landing ahead of it changed the
gate, the waiting command starts the new code in a process of its own, which lands the branch from
the start. The command keeps the branch's place in the line meanwhile, and ends with the new code's
exit code. So no landing runs parts of two versions. A new gate that takes no waiting landing over
ends the command with exit 3.

## A landing

Commit the branch and its `CHANGELOG.md` entry, and then run:

```bash
php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"
```

| Option | Effect |
|---|---|
| `--message="..."` | The merge subject, in the form [COMMIT_GUIDELINES.md](COMMIT_GUIDELINES.md) gives. It is required. |
| `--no-verify` | Lands a change with no changelog entry to give a user, as [VERSIONING.md](VERSIONING.md) describes. |
| `--docs-reviewed=<page>` | Records that a page the branch covers and did not edit still reads true. It repeats. |
| `--fewer-tests=<n>` | Lands a merge whose PHPUnit test count falls by `n`, for a branch that deletes code and its tests. The maintainer approves each one. |

| Exit | Meaning |
|---|---|
| 0 | The branch landed. |
| 1 | The branch is rejected. The message gives the reason. |
| 2 | The command line is wrong, or the branch does not exist. |
| 3 | The gate could not do its work or finish a test, so nothing is known about the branch. Submit it again. |

Run `php tools/gate.php check` before you submit the branch, and never the whole suite or PHPStan on
the whole tree, because the landing runs those.

When no passing check of the branch has read the commit a landing is given, the command prints one
line that says so and lands the branch all the same:

```
gate: no check that passed has read 1a2b3c4d5 of claude/a-branch. The last one of the branch that passed read 6e7f8a9b0.
gate: no check that passed has read 1a2b3c4d5 of claude/a-branch, and no check of the branch is on record as passed.
```

The gate compares the files and not the commit's name, so a check that read edits before they were
committed has read the commit that holds exactly those files. A check that failed, that was stopped
before its end, that was given test files by name, or whose files were edited while it ran has read
no commit. Each passing check is a line of `<git dir>/gate/checked.jsonl`.

Keep the command's exit code. `php tools/gate.php land ... 2>&1 | tail -60` reports `tail`'s
status, so a rejected branch reads as landed. Read the output without a pipe, or recover the
status the shell keeps for the first command in the pipeline.

The command refuses these before it waits, because each is known at once.

- A page the change covers and the branch did not edit. The command runs the branch's
  `tools/docs-affected.php`, and each page it lists needs an edit or a `--docs-reviewed=<page>`. A
  name the list does not hold is refused as a typo. The merge message gains a
  `Docs-reviewed: <page>` line for each one named. CODING_STANDARDS "Docs that follow the code"
  states the rule.
- A conflict with the trunk. The message lists the files. Merge the trunk into the branch and submit
  it again.
- A merge that does not change `CHANGELOG.md`, unless `--no-verify` is passed.

A landing also warns, and refuses nothing, when a branch already in the line raises the same schema
version, `SCHEMA_VERSION` of `SchemaMigrator` (V) or of `RuntimeSchemaMigrator` (R), and names the
files other than the migrators that a merge with that branch would conflict in. Whichever of the two
lands second has its steps renumbered at its turn, as "Renumbering a schema step" describes, so the
warning names `php tools/gate.php renumber`, which gives the branch its numbers once the other has
landed, and a session's check says the same before its tests start. A branch ahead may still be
rejected, so the branch keeps its place.

A landing then works in this order.

1. It waits for its turn, as "The queue" describes.
2. It builds the merge commit with `git merge-tree` and `git commit-tree`, which write objects
   only. When the merged `CHANGELOG.md` holds a section twice under Unreleased, it joins the two, as
   "The changelog of a merge" describes. No working tree, index, or hook takes part, so nothing in a checkout can refuse it. When the
   trunk already holds a number of the branch's new schema steps, the merge renumbers them first.
3. It checks out that commit in the gate worktree and installs what it needs there.
4. It runs every test and the tools side by side, in 20 processes.
5. It runs each failure again, as "Failures" describes. The first one that is the branch's ends the
   landing.
6. It moves the trunk to the commit it tested.

A merge with fewer tests than the trunk is rejected within seconds of its turn, because a suite that
stops collecting a file reports clean. A branch that deletes code takes its tests with it, so it
ports every test whose behavior still exists and asks the maintainer about the rest. With that
approval, `--fewer-tests=<n>` lands the branch when the count falls by `n`, and by no other number.
The merge message gains a `Fewer-tests: <n>` line.

The summary of a landing, `status`, and the `outcome.json` of a run give how many processors the
landing kept busy, and how many the whole machine did over the same seconds. They are near each other
when nothing else works.

### How long is left

`status` names the landing at work, what it does, how many of its parts are done, and about how long is
left. For each branch that waits it says about when its turn comes.

```
Landing  claude/a-branch, for 7 min 12 s: checks, 6 min 2 s
         about 9 min left
         402 of 846 parts done, 20 running
Waiting  1
  1. claude/another-branch, 3 min 5 s, process 41428, its turn in about 9 min
```

The landing's own command prints the same each time it begins something else, such as
`gate: checks, about 15 min left.`, so its log shows that it moves.

A landing has four steps: it prepares the merge, runs the checks, runs what failed again and asks the
trunk about it, and moves the trunk. Each entry of `<git dir>/gate/history.jsonl` holds the seconds of
every step under `steps`. The time left is what the middle one of the last ten landings took for the
steps that are not over, less what this landing has spent on them, and a branch that waits adds a whole
landing for each one before it. `tools/gate/progress.php` works it out. While no entry holds the steps
yet, the time left is that of a whole landing.

A step that runs a minute longer than it usually does is named with how much longer. One that has run
more than twice as long as it ever did, and at least five minutes longer, says so:

```
         this step has run for 40 min 1 s, and the longest on record took 16 min 20 s, so the landing may be stuck
```

It ends nothing, because a slow machine looks the same. `php tools/gate.php stop <branch>` ends it. While
a landing may be stuck, no turn after it is guessed at.

A branch that moved while it waited exits 3, unless it was submitted again, and so does one that
another landing already brought to the trunk.

A landing and everything it starts run below normal CPU priority, so the desktop stays responsive.
The check of a session runs idle, so it takes only the cores a landing leaves free, and so does
every other PHPUnit and PHPStan run on the machine. The gate sets `TABULARR_QUEUED_RUN` for the
processes it starts, which `tests/bootstrap.php` and `tools/phpstan-bootstrap.php` read.
[DEVELOPER_GUIDE.md](DEVELOPER_GUIDE.md) "Tooling notes" covers how the limit is set.

### The changelog of a merge

`CHANGELOG.md` merges by union, which keeps the lines both sides add. When both sides add the same
section under Unreleased, the union can hold its heading twice, and `ChangelogFormatTest` refuses such
a file. The landing then takes the entries of the later heading to the end of the first one and drops
the later heading, before it checks anything out. No entry is lost, which it verifies line by line. It
says so, and the merge message gains a line such as `Joined-section: Fixed`. The blocks of the
releases stay as they are. `tools/gate/changelog.php` does the work.

### Renumbering a schema step

The chain of schema steps has one step for each number and no gap, which `SchemaMigrationChainTest`
and `RuntimeSchemaMigratorTest` hold, and two branches written at the same time each take the next
number. Branches land in any order, so a number cannot be reserved, and the branch that lands second
has its steps renumbered instead. When the trunk already holds a number that one of the branch's new
steps takes, the landing gives the branch's new steps, in their order, the numbers after the trunk's
last one. It writes that as a commit on the branch's tip, whose message says what each step became,
builds the merge with that commit, and tests the merge as any other, so what lands is what was
tested. The merge message gains a line such as `Renumbered: V292Mine to V293Mine` for each step, and
the landing's summary names each one. The branch itself does not move. `tools/gate/renumber.php` does
the work.

The landing rewrites a number only in the lines the branch added since its merge base with the trunk,
and only in these places.

| Place | Example |
|---|---|
| The names of the step's file, class, and test, and every mention of them | `Steps/V292Mine.php`, `final class V292Mine`, `V292MineTest`, `See V292Mine.` |
| The number the step returns from `targetVersion()` | `return 292;` |
| A version written with its letter, in code, comments, docs, and `CHANGELOG.md` | `V292 adds the table`, `R94`, `v291 to v292` |
| A version after the word version | `schema version 292`, `asOfVersion291()` |
| A bare number on a line that names `targetVersion()`, `SCHEMA_VERSION`, or `user_version` | `assertSame(292, $step->targetVersion())`, `PRAGMA user_version = 291` |

The number before the branch's first step becomes the trunk's last number where it means the version
a step starts from, which is in the step's own file and its test and on a line that sets
`user_version`. Elsewhere it names a step the trunk has, so it stays, and a step that a commit already
holds keeps its name, such as `V291Prior` in the test of `V292Mine`.

Each migrator's list of steps and its `SCHEMA_VERSION` are written rather than merged, because the
trunk's steps and the branch's end the same list. The merge holds the trunk's migrator with the
branch's other edits of it merged in, the lines that name the branch's steps after the trunk's last
such line, and the number of the branch's last step.

A clash that the landing cannot renumber safely is rejected with the reason, and the trunk stays as
it is. These are refused.

- A bare number of a new step that is in none of the places above, in the step's own file or test, in
  a file under `src/Core/Database/` or a `Core/Database` folder of the tests, or on a line about a
  version or a schema. The message names each file and line.
- Step files that are not one for each number from the merge base's version to the branch's.
- A step that `tools/released-schemas.json` names, because a released step keeps its number.
- A merge that also conflicts in a file the landing does not join, as the next paragraphs describe.
  The message names each such file with the reason and names `php tools/gate.php renumber`.

Both branches usually add their table right after the newest one in `CurrentSchema`, `RuntimeSchema`,
`IdSequenceFloor`, and docs/DATABASE.md, so a clash conflicts in those files too, though neither
branch changed a line the other wrote. The landing joins those four files, which `GateSchemaJoin::FILES`
in `tools/gate/renumber.php` lists, and no other. It takes each side's edits as its own diff against
the merge base gives them, and where both sides add lines after the same line of the merge base, it
puts the trunk's whole addition first and then the branch's. Git's conflict cuts the two additions
differently: it shares the lines both start or end with, such as the closing `$main->exec($sql); }` of
a loop or the `/**` of a docblock, and keeping both of its halves loses that line and breaks the PHP.
The merge message gains a line such as `Joined: src/Core/Database/IdSequenceFloor.php` for each joined
file, and the landing's summary names each one. A joined PHP file must pass `php -l` before the
merge's tests start, so a bad join rejects the branch at once rather than after a full run.

The landing does not join these, and rejects the branch as above with the reason.

- A place where one side changes or deletes a line of the merge base and the other adds lines beside it
  or changes it too. The message names the line of the merge base.
- A place where both sides add the same lines after the same line, which a person settles.
- A joined PHP file that `php -l` refuses, such as two constants of the same name. The message gives
  what PHP said.
- A conflict in any other file.

`php tools/gate.php renumber` does the same in a session's worktree, for a branch that wants its final
numbers before it lands. Run it in place of `git merge develop` when `develop` holds a number of the
branch's steps. It writes the renumbering commit on the branch, merges the trunk with the four schema
files joined as a landing joins them, and moves the branch to the merge, so a session has nothing to
settle by hand in those files. When another file conflicts, it moves the branch to the renumbering
commit, starts the merge in the worktree with the migrators and the joined files written and staged,
names each file that is left with the reason, and exits 1, so the session settles only those and runs
`git commit`. It refuses a worktree with changes that are not committed or with a merge in progress,
and it changes nothing when the trunk holds none of the branch's numbers.

A development data root that applied a step under its old number no longer matches `develop` once the
step is renumbered, because its `user_version` names a number that now means another step. Throw it
away and start a new one, as sessions already do with their private data roots.

### What starts first

What says so soonest that a branch fails starts first, then what fails most often, and then the
longest.

1. The quick part: the list of tests, every fast class, the JavaScript tests, ESLint, and Stylelint.
   The fast classes together take less than some single slow ones, and they found half of what
   rejected a branch in December 2026. The guards and the changed ones among them are first. A guard
   walks folders, asks Git for the tree, or rejected one of the last landings.
2. PHPStan, and the slow classes that are new, changed, on the repository-wide list, or rejected one
   of the last landings. With the quick part they are the first phase.
3. Everything else, the longest first.

In each of them, the classes that rejected the most of the last 400 landings start first. A slow class
is not in the first phase only because it walks folders, because hundreds of them do so to clean up
after themselves, and the repository-wide list names the slow ones that read the tree.

What needs the room of several processes waits for it, and what comes after it waits behind it.

### What its programs run in

A landing does not depend on the shell that started it. On Windows its programs get the environment
Windows gives a new logon of the user, with these differences.

- Git's own programs come first on `PATH`, as in Git Bash, so `sh` is Git's: the one folder of
  Git's platform that holds its `git.exe`, `ucrt64` since Git for Windows 2.56, and then its Unix tools.
- `GIT_EDITOR`, `GIT_TERMINAL_PROMPT`, and `XDEBUG_MODE` have fixed values.
- The privileges are those a logon enables. Git Bash also enables the ones to read and write every
  file, and the app never runs with them.
- A program that crashes ends, and opens no dialog.

A variable for the gate, such as `GATE_LONG_PATH_PHP`, is set for the user or the machine, because
one set in a shell is not read. Off Windows the programs get the shell's `PATH`, its locale, its
proxies, and the variables of the gate and the installers. The PHP that runs the command runs the
tests.

## A session's check

A session runs `php tools/gate.php check` before it submits a branch. The check finds what rejects
most branches in a few minutes, and it leaves the rest to the landing. It compares the worktree with
the merge base of the branch and the trunk, and an edit that is not committed counts. A new file that
Git does not ignore counts too. It then runs these.

- The test files the change adds or edits.
- The guards that take less than a second, as "What starts first" describes, every class that
  rejected one of the last landings, however long it takes, and the repository-wide tests.
- The test files that name a changed class by its full name, or a changed file by its file name. When
  more than 200 do, the check runs those that name the change most closely, as the paragraph about
  them below describes.
- The test files that declare a folder holding a changed file, at any depth below it. A test that
  reads a folder of the repository whole declares it with the `ReadsFolders` attribute of
  `tests/Support/ReadsFolders.php`, such as `#[ReadsFolders('src/Web/Views')]` on
  `FormsWithSecretsPostTest`, which reads every view. The check reads the attribute as text, so it
  loads no test. A test that renders one view, makes a temporary folder of the same name, or names a
  path in a message reads no folder of the repository and declares none. These tests run with the
  guards, so the limit below never leaves them out, and `GateDeclaredFoldersTest` checks that every
  declared folder exists. A new test that reads a whole folder declares it, or a check misses it for a
  change in that folder and only the landing runs it.
- The test files that read a constant a changed PHP file declares. A test that reads the constants of
  some names from every class of a folder declares the folder and the names with the `ReadsConstants`
  attribute of `tests/Support/ReadsConstants.php`, such as `#[ReadsConstants('src', 'FILE_NAME')]`.
  The check runs such a test with the guards when a changed PHP file in that folder declares a
  constant of one of those names, because the class need not name the test.
- The test files that list every table of a database, when a changed file is under
  `src/Core/Database/Schema` or `src/Core/Database/Migration`. Such a test queries `sqlite_master`
  for every table rather than one by its name, and checks a rule against the whole schema, as
  `SchemaNamingTest`, `NewDatabaseConfirmTest`, `SupportExportSanitizerTest`, and
  `IdSequenceFloorTest` do, so a new table can fail it however few tests name what changed. About
  20 files, which take about 35 seconds together, run with the guards for such a change.
- The test files that name a script directly under `bin/` or `web/` that requires a changed file by
  hand, or a file such a file requires by hand in turn, or that is itself changed. Such a script runs
  the files it requires with no autoloader, as `bin/disk-answer.php` runs `ShareRootCheck.php` under
  `php -n`, so a change that makes one of them use another class breaks the script though no test
  names the changed file. `DiskQuestionsTest` names only the script, and a branch whose check left
  it out was rejected at its landing. Only a require of a path built from `__DIR__` is followed, and
  these tests run with the guards.
- The code style check, PHPStan, ESLint, and Stylelint on the changed files, and the Vitest files that
  reach a changed script, stylesheet, or JSON file. PHPStan also reads the files that name a
  connection type the change adds, as the paragraph about connection types below describes.
- The long share path tests among those test files.

A class that rejected a landing runs in every check only while that landing is among the last 400
entries of `<git dir>/gate/history.jsonl`, because the check reads no further back. A class that
has rejected nothing for that long drops back out of a check, unless it walks folders, is on the
repository-wide list, or names what the change touched, and the landing still runs it.

When the trunk already holds a number of the branch's new schema steps, the check says so before its
tests start and names `php tools/gate.php renumber`, as "Renumbering a schema step" describes.

With test files named, it runs those in place of the first five. When more than 200 test files name
what changed, the check takes the changed files in the order of how few tests name each one, because a
file that three tests name is what those three are about, while a thousand tests name the settings
registry. It runs their tests for as long as they fit in 240 seconds on a quiet machine, which is a
minute in its 4 processes, and it says how many it left to the landing, which runs every one. It asks PHP
CS Fixer about the changed files itself, so it leaves `CodeStyleTest` out, unless the change edits the
fixer's configuration.

When the change edits `composer.lock`, `composer.json`, or a `phpstan*.neon` file at the root, the
check runs PHPStan on the whole tree, as the landing does, in place of the changed files, because a
dependency or a setting PHPStan types every file against can break a file the change never touched.
Moving nikic/php-parser to 5.9 changed no file under `src/`, and the landing found two rules whose
argument lists the new parser widened.

Otherwise PHPStan on some files sees only those, and each run has a cache of its own. A rule that needs the whole program, such as
`property.constructorOnlyReadonly`, says nothing there, and neither does it find what the change breaks
in a file it did not touch. The landing finds both.

One such break the check does find. PHPStan's `connections.typeNamed` reports a file under `src/`
that names a connection type outside its adapter, so a branch that adds a connection type breaks every
file that already held that type's value, such as a stored source named `bazarr`, though the branch
never touched it. When a change edits a PHP file under `src/`, the check lists the types that the
modules in `ConnectionsDefinitions::MODULES` declare, once for the worktree and once for the merge
base, each in a PHP process of its own that `tools/gate/connection-types.php` runs, and gives PHPStan
every file under `src/` that holds a new type's value as a quoted text along with the changed files.
It says which types it found and how many files it added. When either list cannot be read, such as in
a worktree without `vendor/`, the check says why and gives PHPStan only the changed files.

The check ends at its first failure that fails again alone, as "The first failure" describes, and
says what had not run. `--keep-going` runs everything and lists every failure.

The check exits 0 when everything passes, 1 when something fails again alone, and 3 when all that
is left could not finish. It does not ask the trunk about a failure, and a landing does. It writes no
timing. It needs the worktree's own `vendor/` and `node_modules/`. Its output is in
`tabularr-gate-check/<worktree folder>-<hash>/` under the system temp directory, which the next check
of the same worktree replaces, so nothing of a check lands in the checkout.

### How long a check waits

A check runs 4 processes at idle priority, and a test that runs again counts as one of them. At most
two checks run at once, in the order they were asked for, whatever they have waited. A check waits for
no landing.

The command says how many checks are before it, and after each 30 minutes how long it has waited and
how many are left. `status` shows the checks at work with what they do, and how long each one that
waits has waited. Run the check in the background, because a shell that ends a command after 10
minutes ends its place in the line too.

`composer test` runs the whole PHPUnit suite in one process, and a session has no need to run it.

## Which tests a landing runs

A landing runs every test, whatever the branch changes.

A class that takes less than 1 s is fast. A class with no measured time counts as slow. "How long a
class takes" describes the times.

The fast classes of a landing run in about 40 PHPUnit processes.

Each slow class runs in a process of its own. One that takes more than 40 s is split over several,
unless its tests depend on each other. A class that PHPUnit lists and that ran in no process fails
the landing, so a class cannot go missing from the run.

### How long a class takes

`<git dir>/gate/quiet-times.json` holds the seconds of each class on a quiet machine. Load makes a
class longer and never shorter, so a kept time only falls, to the shortest run there was. Only a branch
that lands changes a time, and only a class that passed and skipped no test lowers its own.

A class that is new, or whose own test file changed, is measured. It takes no more than it took in
that run, and at least that divided by how slow the run was. How slow a run was is what 19 of 20
unchanged classes stayed under, which the times they have show. A class that ran in a process of its
own loaded the source for itself, so 2 s of that come off.

- It is fast when a run took less than 1 s and skipped no test.
- It is slow when it takes at least 1 s by two landings after another, or by one when it was slow
  before its change.
- Between the two it runs with the fast classes, and the next landings measure it until they say
  which. The file holds both figures until then. A changed class that took 3 s or more before stays
  slow instead.

So load alone makes no class slow, unless it slows that class more than 19 of 20 others in two
landings after another. A first landing on a new `<git dir>` has no times to compare with and takes
its own as they are. A class that becomes slower through a change elsewhere stays fast until its own
test file changes.

### The repository-wide list

`tools/gate/repository-wide.txt` names the guards that take a second or longer, one path per line.
Every check runs them, and every landing starts them first. Add a line when a test reads the whole
tree, or most of it, so that a change can fail it that names nothing the test names. A fast guard
needs no line, because a check finds it by what it does.

## The tools

| Tool | What a landing runs it on |
|---|---|
| PHPStan | The whole tree, in as many processes as `maximumNumberOfProcesses` in `phpstan.neon` names. The gate counts it as half as many, so the tests start beside it. |
| Vitest | Every test file. They share processes, and a file that `<git dir>/gate/vitest-own-process.json` lists gets one of its own. |
| ESLint | The whole tree. |
| Stylelint | The stylesheets of the app and the site. |
| Long share path tests | The tests of the group, when `GATE_LONG_PATH_PHP` is set, as "Long share path tests" describes. |
| Package PHP tests | The tests of the `package-php` group again, with their children under the Linux package's PHP, when `GATE_PACKAGE_PHP` is set, as "Package PHP tests" describes. |

A check runs them on the changed files, each in one process but Vitest, which takes two. Of Vitest it
runs the test files whose imports reach a changed file, those that read files and name a changed one,
and those that list folders, start programs, or import by a computed name. A change to
`vitest.config.js`, `package.json`, `package-lock.json`, or `tests/js/setup.js` runs all of them.

Vitest starts jsdom once for each process. All 392 files took 48 s in a process each and 13 s in
shared ones. 16 of them fail when they share, so they run as `npm test` runs them. A file that fails
beside others and passes alone joins the list.

ESLint keeps a cache in `var/local/eslint-cache` of the tree it lints.

The processes of fast classes read one copy of the compiled PHP, in `var/local/opcache/shared` of the
tree. A landing keeps what the last one compiled, because OPcache reads a compiled file as long as its
source has the same time and writes it again when it has another. At the start of a check or a landing
the gate removes the files whose source is gone. It empties the folder when another version of PHP
wrote it, when Composer installed other packages, or when it holds more than 1 GB, which is about four
copies of the tree, and says so.

Each process loads those files into shared memory of its own, because with the file cache alone PHP
keeps a copy of a file for every time a process includes it, about 32 KB for each include of a view
that calls functions, and a class that draws a view thousands of times runs out of memory among the
fast classes while it passes alone. Each segment holds 384 MB and 32 MB of strings, because a group
of 97 classes filled PHP's default 128 MB and 8 MB, and a full segment caches no more files, so each
one after it is kept for every include again.

On Windows one setting, `opcache.cache_id`, names both the memory of a process and the folder of its
compiled files. The gate therefore has 32 fixed IDs for a tree. The folder of each is a junction to
the shared one, and a process holds the lock of its ID while it runs, so no two processes share memory.
`tools/gate/compiled.php` does this, and `GateCompiledTest` shows that the second process of a tree
compiles nothing.

`composer security` is not among them. Its audits fetch advisory databases, so without a
network most of them report a clean result while checking nothing.

PHPStan keeps its result cache in the tree it analyzes, in `var/local/phpstan-tmp`. Without that,
every worktree on the machine would share one cache and rewrite it for the others. PHPStan does not
notice when a rule reads a class of the app that changes, so the gate drops the cache when a member
of an imported class that some rule names differs, or one that such a member names.

Every landing starts from the result cache of the last one that landed, which the gate worktree keeps
in `var/local/phpstan-landed`. So a rejected branch that changed `phpstan.neon` or a rule makes no other
landing analyze the tree from the start.

PHPStan is given 4 GB, which `PHPSTAN_MEMORY` in `tools/gate/tools.php` sets for its main process and
for each of its workers. The main process needs the most while it loads the result cache, because PHP
compiles the whole cache file at once, which takes about six and a half times the file's size. The
cache holds every analyzed file with what each collector gathered of it, so it grows with the tree and
with what a collector keeps: the 333 MB cache of 2026-11-30 took 2,174 MB to load, which the 2 GB of
that day could not hold, and 836 MB of that was the facts `RequestInputFlowCollector` gathers. That
collector now keeps the facts of each node as one line of text, which PHP compiles as a single value,
so the cache of the same tree is 243 MB and took 1,448 MB to load. A collector that keeps much should
do the same. A run that analyzes the tree without a cache uses less, 1,130 MB that day, and a worker
about 750 MB.

So a landing runs PHPStan on the whole tree with `-v`, which makes it say how much memory it used, and
the gate keeps that beside the cache in `<git dir>/gate/phpstan-memory.json`. `status` shows it under
"Memory". When it passes three quarters of the limit, the landing's message and `status` say to raise
the limit or make the cache smaller, because a landing that runs out of memory while it loads the
cache is rejected before PHPStan analyzes a file, and so is every landing after it, since each starts
from that cache.

### Limits

No limit counts how long a process takes as a whole, so a busy machine that is slow everywhere
meets none.

| What | Ended when |
|---|---|
| A process of tests | No test of it has started or ended for 5 minutes. |
| PHPStan, Vitest, and the linters | It has not ended within 10 minutes, because a tool reports once it is done. |
| One Vitest test | It has run for 2 minutes. |

The minutes are those the machine gave the gate. The gate's loop turns every 30 ms when the
processors have room, and a turn counts for 0.1 s at most. A machine that starves or suspends the
gate's processes slows the count with them. A test that hangs on a machine with room is ended in
5 minutes.

A process that is ended has not failed. "Failures" describes what follows. A process that the gate
ends to ask a failure alone, as "The first failure" describes, starts again and counts for nothing.

### What a landing costs

The minutes of a landing say little of what it costs, because it waits for processors that others use.
Each line of `<git dir>/gate/history.jsonl` therefore holds its core-minutes, the minutes of one
processor, with those of each part: the fast tests, the slow classes, each tool, and the rest, which
is the gate's worktree, Git, and what ran again. Windows counts them for each process with everything
it starts, and no other system does.

When a landing costs more than a fifth more than the middle one of the last fifty, its log and
`status` say so in one line, with the part that grew most, and it rejects nobody.

```
gate: This landing cost 270 core-minutes where the last 50 usually cost 200, with what a busy computer adds taken out of both. What grew most is PHPStan, from 20.0 to 75.0.
```

The same work costs more core-minutes on a busy computer, because two programs that share a core each
get less done in a second. By the landings of December 2026 that is nothing while up to five eighths
of the processors work, and from there each further eighth makes a landing a tenth dearer. The gate
takes that out before it compares, so a busy computer alone sets nothing off, which `GateCostTest`
shows with the record of that month.

## Failures

A failure is run again before it counts, and only a test or a tool that fails rejects a branch.

1. What failed runs again with nothing beside it, and once more when it fails again. One that
   passes then is recorded in `<git dir>/gate/flaky.jsonl` with its output, and it rejects nobody but
   the branch that brings it, as "The first failure" describes.
   `status` names it with how often and since when.
2. What still fails runs on the trunk's commit in the same way. It rejects the branch only when
   the trunk passes it or has no such test.
3. A problem of PHPStan, ESLint, or Stylelint is compared with what the same tool says of
   the trunk's commit, without line numbers. A problem the trunk does not have rejects the branch, and
   so does one that occurs more often. What the tool said of that commit when it landed is in
   `<git dir>/gate/findings.json`, so nothing runs again. Without an entry the tool is asked on
   the trunk. A problem that names no file, such as a worker without memory, is asked again alone first.
4. A failure the trunk has too is recorded in `<git dir>/gate/red.jsonl` and rejects nobody. The
   command and `status` name it, with how often a landing met it and since when, until a landing
   passes it.
5. What met a limit has not failed, so it runs again alone whatever else failed. When it meets the
   limit there too, and the trunk finishes it, the landing exits 3 and names it. One that meets the
   limit on the trunk as well is the trunk's.
6. The landing also exits 3 for a test that the trunk could not finish, and for a tool that answers
   on neither commit. When a tool ran out of memory, the message says so and that submitting again does
   not help, because it runs out again.

At the end of a run the gate asks three failures alone, and then the trunk about those three. A
failure the trunk has too decides nothing, so a longer round follows, until three failures are the
branch's, three cannot be finished, or every failure has its answer. The message names the rest,
which did not run again.

### The first failure

A landing does not run to its end when a failure is the branch's own. It reads what its processes
report while they run, and asks a failure as soon as it sees one.

1. A test that fails runs again in a process of its own beside the rest, and once more when it fails
   again. One that passes there decides nothing yet, because load may fail it and may pass it.
2. A test that failed both times ends the rest for a moment. It then runs with nothing beside it, and
   on the trunk when it fails there too. A problem of PHPStan, ESLint, or Stylelint is the same each
   time. It decides at once when the entry for the trunk's commit tells, and nothing is ended for it.
   Else it comes to this step at once.
3. When it fails alone and the trunk passes it, the landing is rejected once its first phase is done,
   as the next paragraphs describe. The message names the failure, every other failure of the first
   phase, what had not run to its end, and what else failed and did not run again.
4. A test that passes alone there also rejects the branch when the branch adds or edits its file and no
   other branch is on record in `flaky.jsonl` with it. It has then failed three times beside the rest, so
   it collides with other work, and it comes with the branch.
5. Else the processes that were ended start again. A failure that passed alone is recorded as one
   that passed alone, and one the trunk has too as the trunk's.

The first phase is the quick part of "What starts first" and what comes second there. A failure in
the quick part waits only for the quick part, which takes a minute or two, and any other waits for the
whole first phase. When a failure is confirmed as the branch's while a part of what it waits for still
waits or runs, the processes of that part that were ended start again, no other failure is run again,
and the landing ends when the part is done. The rest is ended then, as before. The message names each
other failure of the part with its output, under "These also failed in the quick part of the first
phase" or "These also failed in the first phase", and says whether the trunk is on record to fail it,
as step 4 of "Failures" records. None of them ran again alone, so whose each one is stays unknown, but
a branch with two broken guards learns of both in one landing. A session's check does not wait for its
first phase, because `--keep-going` lists every failure.

A run is ended like this three times at most, and then goes on to its end. A failure that the trunk is
on record for ends nothing. Neither does one that met a limit, one that no
test is named for, or one that cannot be asked alone. The end of the run asks those.

A landing that ended early keeps no time, because it did not run every part of a class.

A process that ends before its tests ran is a failure of the test it was in. The tests it had not
come to run in a process of their own. A landing needs every test that PHPUnit lists for the files
it runs to have ended, or to be a failure that has its own answer. With one that no process ran, it
exits 3. So a test that ends its process hides no other one, on the trunk or on the branch.

The message gives the first ten failures with their output. The files of a run are under
`<git dir>/gate/work/`, which keeps the newest 30 runs, and `status` names the folder of the last
failure. `<git dir>/gate/history.jsonl` holds every landing with its result.

## The queue

Landings take their turns in the order they were submitted, one at a time. `status` shows the line.

Each landing holds a `flock` on its own ticket in `<git dir>/gate/queue/` and waits with a blocking
`flock` on the ticket just ahead of it. The kernel wakes it when that landing ends. Nothing polls,
and a waiting landing starts no process. A waiter that is killed loses its lock with its process,
so the next one moves up, and its ticket is removed. The landing at work holds `turn.lock`, and says
each second in `run.json` beside it what it does, which `status` shows. Nothing is written each second
into `<git dir>/gate/` itself, because a program that watches the Git directory would answer each write
with Git commands of its own.

The command that waits is the one that lands its branch, so closing the session that started it
takes the branch out of the line. A newer gate that it started ends with it too, through the job
object the next paragraphs describe. Without one, that gate finishes the landing. It holds `turn.lock`
itself, so no other landing starts meanwhile.

On Windows a landing puts itself and everything it starts in a job object on its turn, so a
landing that is killed leaves no process behind. The job needs the FFI extension. Without it, and
off Windows, a crash can leave what the landing started.

### Submitting a branch again

A branch that waits in the line keeps its place when `land` runs again for it, such as after
`php tools/gate.php renumber`. The second command refuses a conflict and a page left unreviewed as any
landing does, and then gives the waiting place its new tip, message, and options, says `the place of
<branch> in the line now lands <tip>`, and exits 0. The command that took the place lands the new tip
on its turn and says how it went, because it reads the request from the place's file in
`<git dir>/gate/queue/` when its turn comes, and a newer gate that takes the landing over reads the
same file. Both write and read under the queue's `order.lock`, so the landing gets one request or the
other whole.

Once the turn of a place has come, it is marked as taken, and its landing keeps the tip it read. A
command for that branch then takes a new place at the end of the line. A branch that moved and was not
submitted again is refused at its turn, so the gate never lands a tip that nobody submitted. A place
written by an earlier gate holds the same keys, and one without a trunk lands on `develop`.

## The move of the trunk

`git update-ref` moves the trunk from the commit the merge was built on to the commit that was
tested. It refuses when the trunk is on another commit by then, and the landing exits 3.

The checkout that holds the trunk is brought along afterward. It is the one that holds the trunk when
the trunk moves, so a checkout switched to another branch and back while the landing ran is brought
along too. Only the paths that differ between the two commits are touched, and `.commit-stamp` is
written.

- A file that stands in the way is moved to a folder under `<git dir>/gate/stray/`. That is an
  edit, a file Git does not know, or a file where the merge has a folder. The command names each
  one, and `<git dir>/gate/stray.jsonl` lists them.
- A file that cannot be replaced, such as one that another program holds open, stays as it is. The
  command names it, and the branch has landed all the same. The next landing tries again, and
  `git status` in the checkout shows what is left.
- When no worktree holds the trunk, there is no checkout to bring along.

## Recovery

A landing that is killed leaves nothing to clean up by hand. The operating system releases its
place in the line, and the next landing does the rest, as `stop` does.

- It clears `index.lock` and `HEAD.lock` in the gate worktree, and it checks the merge out again
  with every untracked file removed.
- It removes a lock file of the trunk, such as `develop.lock`, or a `packed-refs.lock` that a killed Git left.
- It reads `<git dir>/gate/landing.json`, which names the commits a move was between. When the trunk
  is on the second one, it brings the checkout along. When it is on the first, the landing did not
  happen, and the record is forgotten.
- An install that stopped part way runs again, because its entry is removed before it starts.

Submit the branch again after a landing was killed. When the move had happened, the command says
that the trunk already holds the branch.

## Ending a landing

`php tools/gate.php stop` ends the landing of the branch that its worktree is on, with every process
the landing started. It records the landing as stopped and repairs what it left, unless the next
landing is at work already and has. When the landing at work is another branch's, the command ends
nothing and exits 2. It names that branch with its worktree, and the caller's own branch when that one
waits.

`php tools/gate.php stop <branch>` ends the landing of the branch named, from any worktree, or takes
the branch out of the line when it waits. A landing submitted for a branch that the worktree is not on
needs its name too, and so does every landing when the main checkout's `tools/gate.php` runs the
command. Both forms leave the other landings as they are, and the next one takes its turn.

## The worktrees

| Worktree | Use |
|---|---|
| `<main>-gate` | Every landing tests there. |
| `<main>-full` | Nothing. An earlier gate made it. |

`<main>` is the main checkout, and both stand beside it. `git config gate.worktrees <folder>` puts
them in another folder, for a disk where files open faster. The path is absolute. The gate then
creates its worktrees there, and the ones beside the main checkout stay until you remove them.

The gate creates each one on first use, locks it against `git worktree prune`, and keeps it. They
sit on a detached `HEAD`, never on a branch. Do not edit there, and do not unlock, move, or remove
one the gate uses.

Each has its own `vendor/` from `composer install`, which applies the vendor patches, and its own
`node_modules/` from `npm ci`. Neither borrows another checkout's. An installer runs again only
when the commit changes its inputs.

| Installer | Inputs |
|---|---|
| `composer install` | `composer.json`, `composer.lock`, `tools/patches/` |
| `npm ci` | `package.json`, `package-lock.json`, and their copies under `tools/lint/` |

`var/local/gate-dependencies.json` in the worktree records what each install was made for. A commit
that adds or removes a PHP file regenerates the optimized class map with `composer dump-autoload`.
An installer that fails, or is not on `PATH`, ends the landing with exit 3 before any test runs.

## Git hooks

The hooks live in `deploy/git-hooks/`, and `git config core.hooksPath deploy/git-hooks` enables
them once per clone. The gate builds its merge without `git merge` or `git commit`, so no merge or
commit hook sees a landing.

| Hook | What it refuses or does |
|---|---|
| `pre-merge-commit` | A merge into `develop` or `master` made by hand. `git merge --no-verify` bypasses it. |
| `pre-commit` | A commit made on `develop` or `master`, through `trunk-guard.sh`, except a merge finished by hand after a conflict. It runs the changelog guard on such a merge and the CSS ownership guard on staged styles, scripts, and views. `git commit --no-verify` bypasses it. |
| `pre-push` | A push that reaches a root commit other than the published one, through `push-guard.sh`, and a push of a replace ref. [VERSIONING.md](VERSIONING.md#history-before-the-published-root) says why. `git push --no-verify` bypasses it. |
| `post-commit`, `post-merge`, `post-checkout`, `post-rewrite` | Write `.commit-stamp`, which an unpackaged install reads as its build number. |

Edits made on a trunk are not lost to the `pre-commit` refusal. `git switch -c <branch>` carries
the working tree and the index to a new branch, where the commit succeeds.

## Long share path tests

A test that reaches a Windows share path past `MAX_PATH` carries
`#[Group('long-share-path')]`. Some PHP builds open such a path in no spelling at all, and
they skip the group, so the main run passes whatever the code does there. The non-thread-safe
Windows PHP 8.5.7 is one of them. The thread-safe PHP the Windows app ships opens the paths
through the `//./UNC/` spelling.

When `GATE_LONG_PATH_PHP` names a PHP binary, a landing and a check also run
`vendor/bin/phpunit --group long-share-path` under it, with `-c` and the php.ini that
`GATE_LONG_PATH_PHP_INI` names when that is set. Only the test files that carry the group are
loaded, and the run takes a few seconds. A run that skipped every test is a failure, because its
PHP opened no long path. A binary or ini that does not exist ends the command with exit 3. Without
`GATE_LONG_PATH_PHP` the group does not run.

Both values belong to the machine, so they live in its environment, never in this repository.
`ReachesLongSharePaths` fails a test that reaches a long path without the group, before any
skip, and `LongSharePathTestsAreGroupedTest` fails a test that skips for the long device
spelling without it, so a new test cannot leave the group unnoticed.

## Package PHP tests

The Linux packages run the PHP that `deploy/frankenphp.json` pins for them, 8.6.1, while the gate
runs the PHP of the machine it is on, and what PHP does after a fatal error differs between the two:
PHP 8.6 frees a function's objects before the shutdown functions run, and 8.5 keeps them. A test of
what a process does after a fatal error, such as running out of memory, starts its child through
`Tests\Support\Process\ChildPhp` and carries `#[Group(ChildPhp::GROUP)]`, the `package-php`
group, so the gate can run it a second time with the child under the package's PHP.
`StepWatchInAChildProcessTest` and `CliOutOfMemoryLeavesRoomTest` are its tests, and
`PackagePhpIsThePackagesTest` fails a run whose child runs another PHP than the pinned one. The gate
finds a test of the group by that attribute, whether it names the group by the constant or as
`'package-php'`, and when it comes after another attribute in the same brackets.

When `GATE_PACKAGE_PHP` names the package's runtime binary, which a Linux build leaves at
`deploy/linux/dist/frankenphp-linux-x86_64`, a landing and a check also run
`vendor/bin/phpunit --group package-php` over the files of the group. PHPUnit runs under the gate's
own PHP, because the package's runtime carries none of the extensions PHPUnit needs, and each child
runs as `frankenphp php-cli`. On Windows the binary runs in WSL, so `GATE_PACKAGE_PHP_WSL` names the
WSL distribution, such as `Debian`, and every path the child gets is written as WSL mounts it. A
binary that does not exist, or a Windows machine that names no distribution, ends the command with
exit 3, and a run that skipped every test is a failure. Without `GATE_PACKAGE_PHP` the group runs
only under the gate's PHP, and the check and the landing each end with a line that says the
package's PHP did not run.

Both values belong to the machine, so they are set for the user, as "What its programs run in"
says. To run one test of the group by hand under the package's PHP, set
`TABULARR_TEST_CHILD_PHP` to the binary and, on Windows, `TABULARR_TEST_CHILD_PHP_WSL` to the
distribution, in the shell that runs PHPUnit. On this kind of run the five tests took about 10 s, most of it
in the children's start in WSL.

## A stalled worker

No landing uses ParaTest, and a session needs it for nothing. A run of `vendor/bin/paratest` on
Windows depends on `tools/patches/paratest-wrapper-worker-stdin.patch`, because one worker can
otherwise wait in `fgets(STDIN)` for its first test forever.

ParaTest holds that test line in Symfony Process's input buffer, because Symfony writes to a
worker's stdin only once `stream_select` reports the pipe writable. PHP's Windows `select()`
reports a pipe writable only while its handle is signaled, and in about one run in 190 one fresh
pipe never is. A run with the parent instrumented logged 196 checks of one pipe over 20 s, each
finding it not writable. The patch makes ParaTest's `WrapperWorker` write each line straight to the
pipe. A worker has at most two short lines pending, so the write never blocks. Stress runs stalled
6 times in 1,120 runs without the patch and never in 2,796 runs with it.
