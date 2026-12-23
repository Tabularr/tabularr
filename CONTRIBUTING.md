# Contributing

This page is for a contributor opening a first pull request. It covers the license, the
sign-off every commit needs, how to get a working checkout, the checks a change passes, and what
happens to a pull request.

Everyone who takes part follows the [code of conduct](CODE_OF_CONDUCT.md).

## Where to ask and report

| You have | Where it goes |
|---|---|
| A question | The Question form on the issues page |
| A bug | The Bug report form |
| An idea | The Feature request form |
| A message that is not for everyone | [The feedback form](https://tabularr.com/feedback), which only the maintainer reads |
| A security problem | [SECURITY.md](SECURITY.md), never an issue |

One person reads all of it. There is no promised time for an answer, and a reply can take weeks. An
issue that waits 30 days for its reporter is closed, and opens again with the answer. A bug that was
confirmed stays open until it is fixed. An issue closes when its fix reaches `develop`, with the label
`fixed in next version`, and users get the fix with that version.

A report tells what you saw on a real install. One that an AI tool wrote without that is closed.

## Before you start

A small fix goes straight to a pull request, and anything larger starts as an issue the
maintainer agrees to. Read this section before you write the code, because it decides
whether a pull request can be reviewed at all.

### Changes that go straight to a pull request

- A bug fix with a test that fails without it.
- A docs correction.
- A small change to one feature.

### Changes that need an issue first

Open an issue for any of these, and wait for a yes before you send the pull request:

- A new feature, task, connection or setting.
- A schema change.
- A new dependency.
- Any change over about 300 lines, not counting tests.

A large pull request without that agreement is closed, whatever its quality. The reason is
review time, not the work.

### Platforms

The maintainer adds platforms. These are supported today:

| Platform | Install shape |
|---|---|
| Debian, Ubuntu, OpenMediaVault, and Debian in a Proxmox LXC container | the `.deb` package |
| Fedora, RHEL, AlmaLinux and Rocky Linux | the `.rpm` package |
| Arch Linux | the Arch package |
| Windows | `setup.exe` |
| Docker and rootless Podman hosts | the container image |
| TrueNAS SCALE, OpenMediaVault and CasaOS | the container image |
| macOS 15 or later on Apple silicon | the Mac app in a `.dmg`, or the Homebrew formula |

A Mac with an Intel processor or an older macOS runs the container image. FreeBSD, TrueNAS CORE
included, has no install shape.

A platform is dropped only in a release that raises the middle number of the version, and the
release before it says so when that is possible.

A port to a new operating system, architecture, NAS or package format is led by the
maintainer. A platform is supported only once it is tested on real hardware. If you need
one, open an issue that says what you need. A port sent as a pull request is closed. A fix
to a platform in the table is welcome as a normal pull request.

### Ownership of the change

You own your change, however it was written. You ran it yourself, you ran
[the checks](#the-checks), and you can explain any line of it when asked. A pull request
whose author cannot do that is closed.

AI tools are welcome, and the pull request says what they wrote. A person opens it, answers the
questions about it, and signs it off. A pull request or an issue that a program opens by itself is closed.

Someone without write access can have three pull requests open at once, drafts among them.

### One change per pull request

A pull request carries one change. Unrequested reformatting, renames and sweeping
refactors stay out of it, because they hide the change from review.

### What a change keeps working

People update from earlier versions, so a change keeps what
[docs/VERSIONING.md](docs/VERSIONING.md#what-a-user-is-promised) promises them. These three come up
most in a first pull request:

- A setting, a preset, or any other stored value that changes its shape is converted by a migration
  step. A step that shipped in a release is never edited.
- `/api/v1`, `/hooks/`, and the classes a script task may use are written against by other people.
  Adding to them is an ordinary change. Taking away from them is agreed in an issue first.
- A change a user must act on is written under `### Before You Update` in `CHANGELOG.md`.

A fix for a serious bug in the released version goes out by itself, and changes no schema.
[Urgent fixes](docs/VERSIONING.md#urgent-fixes) says which bugs those are.

## License and the sign-off

The project is licensed under the GNU Affero General Public License, version 3 or later,
with the additional terms in [NOTICE](NOTICE). The full text is in [LICENSE](LICENSE).
Contributions are accepted under that same license and those same terms.

There is no CLA and no copyright assignment. Instead every commit carries a
`Signed-off-by:` line, which git adds for you:

```bash
git commit -s -m "UI: Keep the filter panel open across a sort"
```

That line is the Developer Certificate of Origin. By adding it you certify that you wrote
the change, or that you have the right to submit it under this license, and that you are
happy for it and your name to be recorded in the public history. The full text is at
[developercertificate.org](https://developercertificate.org/). A commit without the line
can be amended with `git commit --amend -s`, and `git rebase --signoff develop` adds the line to
every commit of a branch.

The name and the address come from your Git settings, and the address is the one the commit is
authored with. The address GitHub gives you, which ends in `users.noreply.github.com`, works. A
commit made on GitHub's own pages is signed off by GitHub.

## Getting a checkout that runs

A pull request aims at `develop`, which is the next version and the branch GitHub shows first.
`master` is what users have, and only the maintainer moves it. Fork the repository on GitHub, and
then clone your fork and start a branch:

```bash
git clone https://github.com/<your name>/tabularr.git
cd tabularr
git switch -c my-change develop
```

Install the PHP dependencies once per checkout:

```bash
composer install
```

Run it again in every new git worktree. A worktree starts with no `vendor/`, and
`composer install` is also what applies the patches listed under `extra.patches` in
`composer.json`. Never point one checkout at another checkout's `vendor/`. Composer's
autoloader resolves its own directory to a real path, so the tests would run against the
wrong source tree and still pass.

The PHP suite needs more than Composer asks for:

| Needed | Without it |
|---|---|
| PHP 8.5 with `gd`, beside the extensions `composer.json` requires | The tests that make an image fail |
| `ffmpeg` with `ffprobe`, `mediainfo`, and MKVToolNix on `PATH` | The tests that run them fail or are skipped |
| A clone, or any Git repository | The tests that read the tracked files fail |
| SQLite 3.50 or later in PHP, built without `SQLITE_ENABLE_STAT4` | The tests that pin a query plan fail |
| PCRE2 10.43 or later in PHP | A test of the rename rules fails |

Tabularr runs on an older SQLite and PCRE2. `php --ri sqlite3` and `php --ri pcre` print the versions.
Ubuntu 24.04 has SQLite 3.45 and PCRE2 10.42, so a few of those tests fail there. [The
container](#the-container) has everything in the table.

The front-end dependencies come from npm:

```bash
npm install
```

[docs/RUNNING_LOCALLY.md](docs/RUNNING_LOCALLY.md) says how to start Tabularr from the checkout and
how to give it a database of its own, so it never reads your real library.

## The checks

Run these before opening a pull request. They are all quick apart from the full PHP suite, which
GitHub runs for you. Run the test files of what you changed yourself.

| Check | Command |
|---|---|
| All PHP tests | `composer test` |
| One PHP suite | `vendor/bin/phpunit --testsuite unit` (or `integration`) |
| One PHP file | `vendor/bin/phpunit path/to/Test.php` |
| Static analysis | `vendor/bin/phpstan analyze --memory-limit=2G` |
| PHP code style | `composer cs`, and `composer cs:fix` to apply it |
| JavaScript tests | `npm test` |
| JavaScript lint | `npx eslint .`, after `npm ci`, which also installs `tools/lint/` |
| CSS lint | `npx stylelint "web/assets/css/**/*.css"` |

PHPStan needs `--memory-limit=2G`. A run over the whole project first loads the result cache of the run
before it, which takes just over 1 GB, and PHP's default is 128 MB. `composer test` sets its own limit.
Pass a path to analyze one file:
`vendor/bin/phpstan analyze src/Core/AppVersion.php --memory-limit=2G`.

A PowerShell or JavaScript change still needs the PHP suite. Several tests read the
packaging scripts and the front-end sources as data.

### On GitHub

A pull request shows the sign-off, the PHP tests, PHPStan with the code style, and the JavaScript
and CSS checks. One that touches `desktop/` also shows the window's Rust tests. They start once the
maintainer allows them, so a new pull request shows nothing at first, and one that conflicts with
`develop` shows nothing until the conflict is gone. They run on Linux alone, where the tests that
need Windows are skipped. The maintainer's own run covers those.

The PHP tests run as four parts side by side, because the whole suite takes one of GitHub's machines
too long. Each part runs a share of the test files, and every file is in exactly one part. A test
that fails is named in the log of its part when it fails, among the dots, and again with its whole
message at the end.

### The container

The checks on GitHub run in a container that Docker builds from `.github/ci/Dockerfile`. It runs on
your machine too, on Linux, on a Mac, and in WSL, and the first build takes a few minutes:

```bash
bash .github/ci/run.sh php composer install
bash .github/ci/run.sh php vendor/bin/phpunit path/to/Test.php
bash .github/ci/run.sh php php .github/ci/php-tests.php 2 4
```

The last command runs what the second of GitHub's four parts runs. Tests of the front end that PHP
runs need the npm packages too, which `bash .github/ci/run.sh php npm ci` installs.
[docs/TESTING.md](docs/TESTING.md#the-checks-on-a-pull-request) says how the files are divided.

[Building the packages](docs/PACKAGING.md#building-the-packages) in docs/PACKAGING.md has the commands. The Windows
and macOS builds download their pinned runtime from FrankenPHP, or from this project's release when
FrankenPHP replaced it. A change that moves a pin in `deploy/frankenphp.json` also lists the runtime's
sources, and one of the Linux recipe changes the macOS runtime too, as [docs/PACKAGING.md](docs/PACKAGING.md#the-windows-and-macos-runtime-files) describes.

## Coding standards

[docs/CODING_STANDARDS.md](docs/CODING_STANDARDS.md) holds the coding standards, and most of
them are enforced by custom PHPStan rules rather than by review. Read its opening rules and the
sections your change touches. The architecture summary is in
[AGENTS.md](AGENTS.md), which is written for a contributor and for a contributor's
LLM alike.

A guide or manual page follows the writing rules in
[site/README.md](site/README.md#prose-on-the-site), which assume a reader new to Linux. A
comment, a docblock, or a topic doc follows
[Prose — comments, docblocks and docs](docs/CODING_STANDARDS.md#prose--comments-docblocks-and-docs),
whose first rule is that a developer who has not seen the code yet understands it on first
reading.

Three rules catch most first pull requests:

- Errors are return values. Functions return `Result<T>` instead of throwing, and every
  `Result` is logged before it goes out of scope. See
  [docs/RESULT_FLOW.md](docs/RESULT_FLOW.md).
- SQL uses prepared and bound statements, and schema changes go through `SchemaMigrator`.
- The front end is HTMX and Mercure. The server renders HTML partials and there is no
  bundler and no build step.

PHP code follows PER Coding Style 3.0. Run `composer cs:fix` before committing, or set PHP
CS Fixer as PhpStorm's external formatter so Reformat Code applies the same rules. PhpStorm's
own presets stop at PER Coding Style 2.0.

## The changelog entry

Every branch that merges carries its own entry in `CHANGELOG.md`, written in the branch
rather than filed afterwards. Add it to the section that already exists for its kind under
`## [Unreleased]`, which is one of Added, Changed, Fixed, Removed or Security. Do not open
a second section of the same name, and never add to a released version's block. What a user must
do or know before the update goes under `### Before You Update`, which comes first.

An entry opens with a category, and so do the commit subject and the merge subject:

```
- **UI — Filter panel keeps its state.** Sorting a table no longer closes the panel.
```

The categories are a table in
[docs/COMMIT_GUIDELINES.md](docs/COMMIT_GUIDELINES.md), which is the authority.
`Tests\Unit\Meta\ChangelogFormatTest` parses that table, so a new category is added there
and nowhere else. A change with nothing to tell a user, such as a pure refactor or a
test-only branch, says so rather than writing a filler entry.

## What happens to a pull request

1. The maintainer reads it, and then allows the checks to run.
2. A question or a requested change is a comment. Add commits to the branch rather than replacing the
   ones that were read, and merge `develop` into it when it conflicts.
3. It lands through the maintainer's merge gate, which runs every test on its merge with `develop`.
   Your commits are kept as they are, with your name and your sign-off.
4. GitHub shows it as merged once `develop` is pushed, which can be a day later. GitHub's merge
   button is not used, because it would skip the gate.
5. It reaches users with the next version, and the release post thanks you by the name on your commits.

A pull request that is declined is closed with the reason.

## Reporting a security issue

Do not open a public issue. [SECURITY.md](SECURITY.md) says where to send it.
