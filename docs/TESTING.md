---
covers:
  - .github/workflows
  - .github/ci
  - phpunit.xml.dist
  - tests/phpunit-plan-gate.xml.dist
  - tests/bootstrap.php
  - tests/Support/DataRoot
  - tests/Support/Environment
  - tests/Support/Process/LeakedProcessGuardExtension.php
  - tests/Support/Process/LeakedProcessSweep.php
  - tests/Support/Process/WindowsProcessJob.php
  - vitest.config.js
  - playwright.config.mjs
  - tests/Visual/fixture-paths.mjs
  - tests/Visual/fixture-port.mjs
  - tests/Visual/fixture-server.mjs
  - tests/Visual/fixtures.js
  - tests/Visual/global-setup.mjs
  - tests/Visual/global-teardown.mjs
  - tests/Visual/release-fixture-processes.php
  - tools/infection.json5
  - tools/patches
---

# Testing

A test in this repository is evidence only once it has been watched to fail. The suites below
run in the merge gate or by hand, and each section after the table states a rule that a green
suite cannot check on its own. CODING_STANDARDS "Testing" holds the binding rules: the mirror
layout, stubs and mocks, the Result outcome, and the machine that must not decide what a
test covers. [MUTATION_TESTING.md](MUTATION_TESTING.md) is the guide to proving a test
with Infection.

## The suites

| Suite | Command | What it holds |
|---|---|---|
| PHPUnit unit | `vendor/bin/phpunit --testsuite unit` | `tests/Unit/`, mirroring `src/`, one class per file. |
| PHPUnit integration | `vendor/bin/phpunit --testsuite integration` | `tests/Integration/`: real SQLite, real clients over recorded contracts, the DI container. |
| Query-plan gate | `composer test:plan-gate` | The integration suite with `QueryPlanGateExtension` armed. It fails a statement whose plan uses only a part of a hot table's key or builds an index as it runs, and counts the statements that read a hot table whole without failing them. Each test file can run in a process of its own, side by side. It is a step of a release and never of a landing, see "What the query-plan gate does not see". |
| Vitest | `npm test` | `tests/js/`, mirroring `web/assets/js/app/` on jsdom, plus the ESLint rule fixtures. |
| Visual | `npm run test:visual` | Playwright screenshots and structural checks of the app's surfaces, described under "The visual suite". |
| Mutation | `composer mutate` | Infection over the files a branch changed, described in [MUTATION_TESTING.md](MUTATION_TESTING.md). |

A landing runs the PHPUnit unit and integration tests and the Vitest tests, all of them, and nothing
else in this table. `php tools/gate.php check` runs the guards and the tests that name what a session
changed. [MERGE_GATES.md](MERGE_GATES.md) "Which tests a landing runs" and "A session's check" give
the rules.
`phpunit.xml.dist` fails a run on a PHPUnit notice or deprecation, so a `createMock()` that
should be a `createStub()` fails the build. It also fails a run on any PHP warning or notice,
one a test file raises included, so a fixture write that does not land fails at the write.

## What the query-plan gate does not see

`composer test:plan-gate` judges the statements the integration suite runs. A statement that only a
unit test runs, or that no test runs, is never judged there, and a unit test that opens a plain SQLite
connection has no `QueryPlanAuditor` at all. The app audits its own statements as it runs, so a server
with a real library logs what the gate missed: between 2026-12-17 and 2026-12-22 one logged a blocking
notice 201 times for a statement that only unit tests ran. Before each release its logs are therefore
read beside the gate, as [VERSIONING.md "Release procedure"](VERSIONING.md#release-procedure) says.

## The checks on a pull request

`.github/workflows/checks.yml` runs the sign-off check, PHPUnit through ParaTest, PHPStan, the code
style, Vitest, ESLint, and Stylelint on a pull request and on a push of `develop` or `master`.
`window.yml` runs the desktop window's Rust tests when `desktop/` changed, or a file outside it that
the tests compile in, which `GithubChecksTest` keeps listed in the workflow. They decide nothing. A
landing does, and it also runs the tests that need Windows, which are skipped on Linux.

- A pull request is a stranger's code. Each check workflow runs on `pull_request`, with a token that
  reads, no secret, and every action pinned by commit hash. `GithubChecksTest` fails on a workflow that
  does anything else, and on an event such as `pull_request_target`, which would run that code with the
  repository's own token.
- `runtimes.yml` is the one workflow that builds rather than checks, and PACKAGING.md "The macOS and
  arm64 runtimes" describes it beside the build on the project's Mac. It starts only by its Run workflow button or a pushed
  release tag, so it runs only the maintainer's commits, and it may write nothing but the attestation of
  what it built, which its `attest` job alone writes, running no code of the build. `GithubChecksTest`
  holds it to that, to an attestation of every file a build job uploads once that job passed, and to an
  upload kept 7 days at most.
- The commands run in the container of `.github/ci/Dockerfile`, through `.github/ci/run.sh`. No hosted
  runner has SQLite 3.50, so the image builds the release that `deploy/linux/frankenphp-build.json`
  gives the app's runtime. A move of that pin moves the Dockerfile with it.
- The container runs as the account that owns the checkout, because a test of a refused read passes
  nothing as root. The window's tests in `window.yml` do too, because the window trusts what root
  runs. `GithubChecksTest` holds both.
- `run.sh` takes away the file by which Tabularr knows that it runs in a container, because the tests
  expect what it says on a computer. A test about a container says so itself.
- `window.yml` reads the Rust version from `desktop/rust-toolchain.toml` and hands it to the image,
  which has none of its own. `ImageBuildsPassTheirArgumentsTest` fails on Windows too when a workflow, a
  script, or a doc builds an image without an argument its recipe demands.
- The PHP tests run in four jobs, because a runner has four processors and the whole suite takes one
  longer than a pull request should wait. `.github/ci/php-tests.php` runs one part, and
  `Tests\Support\Ci\PhpTestParts` divides the files by the seconds each one took, which
  `.github/ci/php-test-seconds.json` keeps. A file it does not name counts as a fast one, so a new
  test needs no entry, and `PhpTestPartsTest` holds that every test file is in exactly one part. When
  the parts end far apart, run the whole suite in the container with ParaTest's `--log-junit`, and give the log to
  `php .github/ci/php-tests.php --seconds <log>`, which writes the file again.
- ParaTest names a failed test only once every test has ended. `FailuresAsTheyHappenExtension` writes
  each failure to a file when it happens, and `php-tests.php` prints it, so a job that GitHub ends at
  its limit has named the tests that had failed by then.
- `.github/ci/check-signoff.sh` wants a `Signed-off-by` line with the address of the commit's author.

## A test that runs on Windows and on Linux

A landing runs the tests on Windows and GitHub runs them on Linux, so a test expects what each system
does. These differ, and each has failed a test on Linux that passed on Windows.

| What differs | What the test does |
|---|---|
| A backslash separates folders on Windows and is part of a name on Linux and macOS | It writes a Windows path with its drive, such as `D:\media\tv`, which every system reads the same way, or gives the answer of each system |
| Linux finds a file only by its exact capitals | It spells the file as `git ls-files` does. `RepositoryPathsUseTheCapitalsOnDiskTest` fails on Windows too |
| Linux lists a folder in no order | It sorts, or reads the order from the disk |
| Linux runs a script by its name only when it is marked as a program | It calls `chmod()` on the script it wrote |
| `escapeshellarg()` and the name limit are the system's own | It asks for the system's own form |
| A test beside it, or before it, shares the machine | It uses no process number another program can have, but `NoSuchProcess::PID`, no clock from the machine's start, and no memory limit below what the process already uses |

A test is left out on Linux only when what it checks exists on Windows alone, with
`#[RequiresOperatingSystemFamily('Windows')]`, whose message says so.

## What a test must prove

A test asserts the behavior its name claims, and a mutation of the line it covers fails it.
Each shape below passes against broken code.

| Shape | Why it proves nothing | What replaces it |
|---|---|---|
| `assertTrue(true)`, `addToAssertionCount(1)` or "does not throw" | Absence of an exception is not a contract. | An assertion on the state or value the call produces. |
| `expectNotToPerformAssertions()` beside a setter call | The setter's value never reaches the code that reads it. | Drive the method that uses the value and assert its effect. |
| A bare `isSuccess()` or `isFailure()` | A fresh success with the wrong payload passes. | The subtype, the message, or the payload, and the side effect where one exists. |
| `isSuccess() \|\| isFailure()` | It accepts every outcome, a crash included. | Assert the one outcome the test is about. |
| Reflection into a private method | The test calls the method under inputs production never computes. | The public entry point, observed where the result lands. |
| `usleep()` and a time bound | The bound passes on a slow machine and on a wrong accumulator. | An injected clock and exact values. |
| A pause before the test acts, or a limit near what the work takes | A landing runs a program 20 times slower than a quiet machine, so the pause ends too soon and the limit meets a right answer. | The event itself: a line the child writes once it is ready, a lock it holds while it lives, or a record that only the right path leaves. |
| A test in a legacy folder | It is not found beside its subject, and duplicates grow beside it. | The mirrored path, with any unique case folded into the mirror. |

`Result` is final, so PHPUnit cannot generate a return value for a mocked method that returns
one. An unstubbed `Result`-returning method throws inside the production code under test,
which surfaces as an ordinary `Result::failure`. Stub every such method the test reaches.

A test that seeds a precondition asserts it. A schema test stamped below the supported floor
passes on the floor check alone and leaves the check it names unpinned. A helper that builds a
fixture asserts the property the test depends on, such as an empty database being empty.

When the code acts before it asks, assert the question. A path probe that appends a separator
and a filter that compiles a pattern both reach an answer the host cannot tell apart. Assert
what the probe was asked, what the pattern compiled to and what was logged.

## Flagged shapes that are correct

A static sweep flags these shapes, and each is correct where it appears.

| Shape | Why it is correct |
|---|---|
| A PHPStan `*RuleTest` with no assertions | `RuleTestCase::analyze()` asserts internally. |
| Only `isSuccess()` asserts beside mock expectations | The `expects(once())` and `expects(never())` calls carry the contract. |
| A real object graph in `setUp()` | Much of `src/` is `final` and cannot be doubled. |
| Reflection that invokes a protected hook | The test then asserts real database or filesystem state. |
| Reflection into `SchemaMigrator::MIN_SUPPORTED_VERSION` | The constant is private by design, so nothing outside the migrator branches on the floor. |
| `expectNotToPerformAssertions()` on a Null Object | Doing nothing is its whole contract. |
| `markTestSkipped()` behind `SUBFIXER_GOLDEN_REGEN=1` | It is an explicit regeneration flag that ordinary runs leave off. |
| One environment-gated test in a file that pins both answers from literals | `KeyframeProberTest` pins both ffprobe reply shapes and probes the real binary once. |
| `ContainerDefinitionsResolveTest` reading promoted properties | The container is the only place a missing optional collaborator shows. |

## The stray data root guard

A test run that creates `<checkout>/data` fails. A preview server started in that checkout
would open the empty database inside it and render every list empty.

- `StrayDataRootGuardExtension` arms the watch when `phpunit.xml.dist` boots, and only when the
  checkout has no data root yet.
- `ObserveAfterEachTestSubscriber` notes which test finished when the directory appeared.
- `FailOnStrayDataRootSubscriber` exits 1 after the last test and writes its report to
  standard output, where Infection reads it.
- A test that can reach a spawned `bin/` script uses `PinsATemporaryDataRoot`, which sets
  `TABULARR_DATA_DIR` with `putenv()`. A child process inherits the environment block, not `$_ENV`.

A child process creates the directory after the test that spawned it has finished, so the
report can name the next test to finish rather than the one that spawned it.

## No request leaves a test run

No test and no child process a test starts sends a request off this machine, because the harness
keeps `APP_DISABLE_OUTBOUND_REQUESTS` set in the environment of the test process, which every
child inherits. A scan's parallel lanes, a worker, and a `bin/` script that a test starts each boot
their own HTTP client, which no stand-in transport inside the test reaches, and that client
refuses every request while the switch is set.

- `tests/bootstrap.php` sets the switch, and `NoOutboundRequestsExtension` sets it again and empties
  `APP_STAND_IN_SERVICES` before every test class and every test, so what one test changes ends
  with it.
- A test whose child process delivers to a receiver the test runs, as the notification worker
  tests do, lists the receiver with `OutboundRequestsOff::allowStandIn()`.
- A test of the HTTP client itself, which sends only to listeners it opens on this machine, uses
  the trait `SendsRequestsOnlyToItsOwnListeners`, which takes the switch out for each of its tests.
  `FakeCurlHttpClient` takes it out when it is built, because its transfers never leave the
  process.
- `ChildProcessesSendNoRequestTest` proves it: a child started with the test's environment
  refuses its request, and the same child without the switch connects.

## The environment guard

`EnvironmentGuardExtension` puts the environment back after every test and every test class. A landing
runs more than a hundred classes in one PHP process, and what one of them sets with `putenv()`
would otherwise reach each class after it, and every program those classes start.
`CliTaskRunner` sets `TASK_ID` for the task it runs, which is right in a process that runs one task.
Left in a test process, it made a later test's Accept take itself for that task and skip its file.

- What `setUpBeforeClass()` sets stays until its class has finished.
- A test that needs a variable sets it itself, and has no need to put it back.
- `EnvironmentGuardExtensionTest` proves it: one of its tests leaves variables behind, and the next
  finds none of them.

## The leaked process guard

On Windows a test run ends every process a test leaves running. Symfony Process ends a
timed-out child with `taskkill /F /T`, which walks parent pids, and Git for Windows' bash
starts each script in a new Windows process whose parent exits. A fake that loops in the
background then outlives its test and loads the rest of the run.

- `LeakedProcessGuardExtension` puts each runner, a ParaTest worker or a direct
  `vendor/bin/phpunit`, in a job object. Every process the runner starts joins it and stays in
  it after its parent exits, and the job ends what is left when the runner exits.
- `LeakedProcessSweep` ends every member a test started and left running. It runs when a test
  fails or errors, before `tearDown()` removes the folders a stray process would hold, and
  again when the test finishes. What `setUpBeforeClass()` starts lives until its class's suite
  finishes.
- `TABULARR_LEAKED_PROCESS_LOG=<file>` appends one line per ended process, with the test and
  the executable. A child that starts after its test finished is named against the next test.
- The guard needs the FFI extension. `WindowsProcessJobTest` fails on a Windows runner with FFI
  whose guard is not armed. Off Windows nothing is swept.

A landing also holds its whole run in a job object, which ends a stray only when the run ends.

## The visual suite

`npm run test:visual` photographs the app at five widths and both themes and checks overflow,
focus, sticky chrome, and modal containment. [tests/README.md](../tests/README.md) covers
running it and updating baselines. A baseline is updated only for an intended change, after
reading every changed image.

| Part | What it does |
|---|---|
| Workers | 12 by default, `VISUAL_WORKERS` sets 1 to 16. Each worker gets its own `php -S` server and data root, `tabularr-visual-fixture/tree-<port>/slot-<n>` under the system temp directory, which `playwright.config.mjs` hands to the server through the environment. Each server seeds its own data root before it starts, so a run started with `npx playwright test` still photographs the fixture, and `tests/Visual/prepare.mjs` only builds the help pages and stops what an earlier run left on the ports. Global setup removes the folders of trees that have not run for a day. |
| Priority | `tools/playwright-run.php` starts Playwright below normal CPU priority, which also holds Chrome, about eight processes per worker. An idle machine runs the suite at full speed, and the desktop stays responsive on a busy one. `npx playwright test` skips it. |
| Port | `tests/Visual/fixture-port.mjs` derives slot 0's port from the checkout path, FNV-1a over the lowercased path, `8900 + hash % 5000`. Later slots take the next unbound ports. `VISUAL_PORT` overrides it. |
| Reaper | `tests/Visual/release-fixture-processes.php` runs before a run and after it. It frees the fixture database's lease holder and a server whose command line names this checkout's document root. |
| Server settings | `tests/Visual/fixture-server.mjs` starts each server with the arguments `tests/Visual/fixture-php.mjs` gives: FFI on, because under `php -S` PHP's default keeps it off and on Windows each page then asked PowerShell for the machine's memory, and `memory_limit=1G` and the opcode cache on, because a development php.ini gives the built-in server 128 MB and no opcode cache, and a page that needed a little more failed in a worktree. |
| Background runner | `webServer.env` sets `APP_DISABLE_BACKGROUND_RUNNER=1`, which `BackgroundSupervisor::ensureRunning()` honors before it reads the lease, and `APP_DISABLE_OUTBOUND_REQUESTS=1`, because Setup's step that looks for services would otherwise ask the Sonarr, Plex, or Jellyfin of the machine that runs the suite. |
| Server output | `tests/Visual/fixture-server.mjs` writes each slot's access log to `server.log` in the slot's data root, and forwards boot lines, failed binds, warnings, and 4xx and 5xx lines to the reporter. |
| Browser temp | `tests/Visual/fixture-paths.mjs` points `TEMP` and `TMP` at `tabularr-visual-chrome/tree-<port>` under the system temp directory, and hands PHP the host's temp back. No profile lands in a checkout, because the host refuses to release some profiles, and a refused one under a checkout is a folder the maintainer cannot delete. Global setup empties the tree's own folder and removes the folders of trees that have not run for a day, and a folder the host refuses stays for a later run without failing this one. |
| Specs | Every spec imports `test` and `expect` from `tests/Visual/fixtures.js`, which points the worker at its own server. |

The caps in `playwright.config.mjs` turn a stall into a fast failure. `PlaywrightConfigTest`
holds each one, because a run without any of them stays green.

| Cap | Value | What it bounds |
|---|---|---|
| `navigationTimeout`, `actionTimeout` | 15 s | One navigation or click. A healthy page serves in about 0.6 s. |
| `timeout` | 30 s | One test. |
| `PWTEST_CHILD_PROCESS_TIMEOUT` | 30 s | The wait before a worker that will not exit is killed. Playwright's default is 5 minutes. |
| `globalTimeout` | 20 min | The whole run. |
| `capBrowserProfileRemoval()` | 3 s, no retries | Deleting a Chrome profile inside `browser.close()`. The host refuses some profile files with no process holding them, and Node's per-entry retries took 744 s for one 170-entry profile. |
| The `global-setup.mjs` sweep | 2 s | Pruning abandoned profiles from the host's temp. |

One `php -S` per worker exists because a busy server truncates a large document. A 1.83 MB
`/media` page arrived 102,400 bytes short in 3 of 30 navigations, `net::ERR_INVALID_CHUNKED_ENCODING`,
and `domcontentloaded` never fired. The retry absorbs a truncation that still happens.

The reaper's two checks fail safe together. Two worktrees rarely share a port, and when they do,
the document-root check refuses to kill the other tree's server and Playwright reports the port
as in use.

## Mutation testing traps

Each trap below makes Infection report a result the code did not earn. `tools/mutate.php`
handles the ones a wrapper can, and the rest change how a run is read. The numbers are stable,
because `tools/mutate-resolve.php` and the code comments cite them.

1. A timed-out mutant counts as killed. A contended run timed out 1,829 of 2,784 mutants and
   scored 100%. `tools/infection.json5` sets a 60 s timeout, and the wrapper prints the
   timeout ratio first and warns past 1%.
2. `--git-diff-filter=AM` selects changed lines, not changed files. The wrapper resolves changed
   files itself and passes `--filter`.
3. A diff against `master` includes every file `master` changed since the branch point. The
   wrapper diffs against the merge base.
4. Infection runs out of memory at 128M inside the parser's printer. The wrapper passes
   `memory_limit=4G`.
5. `--threads=max` resolves to one thread on Windows. The wrapper computes the count and
   refuses `max`.
6. Infection injects `failOnWarning` and `stopOnDefect` into its PHPUnit configuration.
   `phpunit.xml.dist` sets `failOnWarning` as well, so a test that raises a warning fails the
   gate before it can fail a mutation run's initial run.
7. A second `--configuration` in `testFrameworkOptions` fails PHPUnit. `tools/infection.json5`
   passes `--order-by=default` to override `executionOrder`.
8. A subject that writes to standard error fails Infection's initial run above an `OK` line.
   `BootError` takes a replaceable sink, so its tests record the lines and assert on them.
9. A subject that shells out without redirecting standard error fails the initial run the same
   way. `tasklist` given an out-of-range PID is one case.
10. `--only-covering-test-cases` never selects a test whose double overrides the mutated method.
    A `ProtectedVisibility` mutant on a seam method escapes by construction.
11. `escaped.log` holds three sections, Escaped, Timed Out, and Skipped. Read the first, or take
    the count from `summary.log`. The wrapper also writes `escaped-named.log` with escapes alone.
12. Infection drops every mutant in a plain global function, because its coverage reader has no
    function branch. The same logic written as class methods is graded.
13. A new test reveals mutants on lines no test reached before, so the escape count can rise on
    a correct change. Compare named mutants with `--capture` and `--compare`, never totals.
14. `source.directories` does not narrow the initial coverage run on PHPUnit 12 and later.
    Infection excludes source from the XML report, so the cost stays under a second.
15. Every spelling of the thread flag is accepted: `-j 8`, `-j8`, `--threads 8`, and
    `--threads=8`.
16. `mutatedSourceCode` in the JSON report is the whole mutated file. `--capture` keys a mutant on
    the `+` lines of its diff, so a comment edit does not re-key every mutant in the file.
17. A directory target's `--filter` also matches sibling files that share its prefix, while the
    initial test scope covers the directory alone. An escape outside the named directory is an
    artifact. Pass `--tests=` for the sibling.
18. A mutant of a writer can rewrite a tracked fixture in place. Every later mutant in the run
    then reads the changed bytes. Tests process copies, and `git status tests/Fixtures/` after a
    run shows a leak.
19. Adding test files to a target can flip mutants in both directions between two runs. Trap 20
    is the cause: the covering-test count moves each mutant's filter in or out of the void band.
20. A kill where PHPUnit never ran a test. On Windows a filter past about 7,600 characters
    either starts no process or arrives without its value, and Infection scores the non-zero
    exit as a kill. `tools/patches/infection-windows-filter-limit.patch` caps the filter and the
    whole rendered command at 7,000 bytes. The wrapper labels any remaining such kill VOID,
    subtracts it, refuses to store it in a snapshot unless `--allow-void` is passed, and treats
    it as unknown in `--compare`. Linux uses PCRE's 30,000 limit and is unaffected.
21. A file that repeats a statement has two mutants with the same line-less key. `--compare`
    drops a key it holds more than once, so read a "NEWLY ESCAPED at line N" against the after
    snapshot's line N.
22. A string assertion over a large haystack writes the haystack into every killed mutant's
    report entry. A 32 MB log made a 299 MB report that ran Infection out of memory after the
    run. Assert on a bounded slice or use `str_contains()`.
23. A memoized catalog runs its body once per PHPUnit process, so its coverage belongs to the
    first test that reaches it. A second test's kills then go unseen. The test calls the private
    dispatch through reflection to put the lines in its own coverage.
24. A run whose output stops at `N / N (100%)` with no summary is scored a kill. The stray data
    root guard caused it by exiting after the last test. Its report goes to standard output, and
    `MutateResolve::isTruncatedPassingRun()` and `carriesStrayDataRootReport()` label both shapes
    VOID.
25. Infection generates no mutants for a template, because every statement is at top level.
    `src/Web/Views` is graded by hand and by `HxTargetMustNameAnElementThatExistsTest`,
    `HxSwapModesArePinnedTest`, and `ViewEchoesAreEscapedOrDocumentedTest`.
26. A mutant of a path builder can write outside the repository, where `git status` sees
    nothing. `ManagedToolPathsTest` pins each builder as a literal string so such mutants die
    first. After mutating a file that builds paths, look at the drive root and the composed
    directories.
27. Infection's include interceptor turns every `flock()` into a shared lock.
    `tools/patches/infection-include-interceptor-lock.patch` passes the requested operation
    through, and the wrapper refuses an unpatched run.

A mutant the suite cannot kill is recorded in a comment beside the code as equivalent. A test
never asserts log text to kill a mutant of a log message.
