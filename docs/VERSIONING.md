---
covers:
  - src/Core/AppVersion.php
  - src/Core/Lifecycle/CommitStamp.php
  - deploy/build-number-base
  - deploy/git-hooks/write-commit-stamp.sh
  - deploy/git-hooks/changelog-guard.sh
  - deploy/git-hooks/push-guard.sh
  - deploy/windows/installer/version-compare.iss
  - deploy/windows/installer/version-compare-check.iss
  - tools/released-schemas.php
  - tools/released-schemas.json
  - tools/published-headings.php
  - tools/published-headings-core.php
---

# Versioning standard

The app follows [Semantic Versioning 2.0.0](https://semver.org/) with a release channel
carried as the pre-release identifier, the shape Sonarr and Radarr use of a version plus a
branch. This document is the reference for that value, for the build number beside it and
for the changelog the two are recorded in.

`App\Core\AppVersion` is the single authority. Everything that displays or records a
version reads it from there: backup filenames, the startup banner, `/api/v1/system/status`,
the settings sidebar footer, and `bin/run.php --version`. The version literal is not restated
anywhere else.

The same class owns the app's name and its website's address, `AppVersion::WEBSITE`, with
`CHANGELOG_URL` and `FEEDBACK_URL` built from it. The Help page, the system menu, and the update card link
through those constants, and `WebsiteAddressHasOneOwnerTest` fails on a second copy of the
address in `src/`, `bin/`, `web/assets/js/`, or `desktop/src/`. The update card links the
release feed's `notes_url` and falls back to `CHANGELOG_URL` when the feed gives none.

```
0.1.0.1845-beta
│ │ │ │    └── channel, the pre-release identifier: beta until 1.0, then dropped
│ │ │ └─────── BUILD, the commit count behind this build, never compared
│ │ └───────── PATCH, bug fixes with no schema change
│ └─────────── MINOR, a new feature or a schema change, and before 1.0 also breaking changes
└───────────── MAJOR, 0 for the whole beta phase, 1.0.0 the first stable release
```

A tree that can name its commit count reports the four-part form: a packaged build, or any
checkout or copy of one that carries `.commit-stamp`. A tree with neither the packaged
constants nor a stamp file reports the three-part form, `0.1.0-beta`. Both are the same
release.

## The build number

The fourth segment says which tree is running, which a release number cannot. It is the
same digit Sonarr's `4.0.10.2544` and Radarr's `5.14.0.9383` carry, and the reason their
versions look longer than SemVer allows.

It is the commit count plus the base below, and git is the only counter, through
`git --no-replace-objects rev-list --count HEAD`.
There is no stored value, nothing to increment, and nothing to forget on release day. The
number rises on every commit and every merge, never goes backwards, is identical for two
builds of the same commit, and stays recoverable for any commit that ever existed:

```bash
git --no-replace-objects rev-list --count v0.1.0-beta
```

It is written two ways, from the same counter.

- `AppVersion::BUILD` is `''` in the repository. `build-installer.ps1` and the Linux stager
  write the number, and the short commit hash as `AppVersion::COMMIT`, into their staged copy
  of `src/Core/AppVersion.php`.
- The git hooks write the same count onto line 2 of `.commit-stamp` whenever HEAD moves.

`AppVersion::build()` and `full()` resolve the packaged constant first, else the stamp file.
A packaged build never reads the file, and a copied checkout of the same commit reports the
same number, because both routes counted the same history. Once either is present, the full
version appears everywhere the app shows one, and the installer filename carries it too.

Both packaging scripts fail the build rather than fall back to an unstamped version.
`Tests\Unit\Deployment\VersionStampTest` fails if a stamped value is committed, if the
constant is reshaped so the stamp stops matching, or if a script writes to the source tree
instead of the stage.

### Build-number base

The count is offset by the integer in `deploy/build-number-base`, and the sum is the build
number. The file holds `0`.

git counts the history of the repository it is asked about. A repository published with a
fresh history counts from 1, so a build cut from it would carry a number lower than one
already released, in a segment nothing compares and nothing validates. The base covers the
history that precedes the published one.

The file is set once, on publish day, to the commit count of the pre-publication trunk, and
it is never edited after that. Raising it later would make two different trees claim the same
number, which is the one thing the segment exists to prevent.

It holds one integer and nothing else. Every reader adds it with shell arithmetic or a
PowerShell cast, and neither strips comments.

Four counters read it, and each adds it to what git returns. Each counts with
`--no-replace-objects`. A working copy can attach the history before the published root with a
replace ref, and a plain `rev-list` counts the commits of that history, which the base already
covers. Without replacements, one commit has one number in every copy.

| Counter | Adds the base |
|---|---|
| `deploy/git-hooks/write-commit-stamp.sh` | Before writing line 2 of `.commit-stamp` |
| `deploy/linux/stage-payload.sh` | Only when it counts for itself, never to a `--build-number` the caller passed |
| `deploy/build.ps1` | In `Get-BuildFacts`, which hands the number to the Linux stager |
| `deploy/windows/installer/build-installer.ps1` | After the count, before the version is composed |

The packaging scripts treat an unreadable base as fatal, the same way they treat an
uncountable history. The git hook writes a commit-only stamp instead, because it never fails
the git operation that triggered it.

The PHP side adds nothing. `AppVersion::build()` and `CommitStamp` consume a number the
writer already offset, so the constant and the stamp file agree without either knowing the
base exists.

`Tests\Unit\Deployment\BuildNumberBaseTest` sweeps the tree for `rev-list --count` and fails
on a counter that does not read the base, including one in a kind of file the test has not
seen before, and on a counter that follows replace refs.

### History before the published root

The published repository starts from one commit, and the history before it is private. A working
copy can attach that history locally, so that `git log` and `git blame` reach the older commits:

```bash
git replace --graft <published root> <last commit before it>
```

A replace ref changes what git shows and never what it sends, so a push of a published branch
carries the published commits alone. Four pushes would send the older commits: an older branch, an
older tag, the replace ref, and a branch that merged any of them.

`deploy/git-hooks/push-guard.sh`, run by the `pre-push` hook, refuses each of the four. Every root
commit a push reaches must hold a positive integer in `deploy/build-number-base`, which only the
published root does. `PushGuardHookTest` runs each case with real git.

### When the build number decides

`AppVersion::compare()` reads the three release numbers first and the build number only when
they are equal, so `0.1.0.2000` is newer than `0.1.0.1845`, and `0.1.1.5` is newer than both.
A release built again with the same version, such as one rebuilt to add a signature, has a
higher build number because it is built from a later commit, so the update check offers it to
installs of the earlier build. The feed still lists only published releases, so a rebuild
reaches installs only when it is published, and the feed never offers every commit. A missing
build number counts as 0, and a fifth segment is never read.

The Windows installer applies the same rule when it replaces an installed build, so it calls a
higher build an upgrade and a lower one a downgrade. `CompareVersions` in `version-compare.iss`
is the installer's copy of the rule, and `AppVersion::compare()`'s docblock has the whole
arrangement across the two languages.

Tags never carry it. A tag names a release, `v0.2.0-beta`, and the build number belongs to an
artifact inside that release. The release URL names the tag, and the file's own name carries the
whole version, as in `Tabularr.0.2.0.1892-beta.amd64.deb`. `App\Core\ReleaseFile` owns the names
and `tools/prepare-release.php` builds the URLs.

## Version counters

Four counters move independently, and none stands in for another.

| Counter | Authority | Moves when |
|---|---|---|
| App version, `0.1.0-beta` | `App\Core\AppVersion` | A release is cut, by the procedure below |
| Build number, `1845` | git, through `rev-list --count` | Every commit and merge. It is stamped into a packaged build and into `.commit-stamp`, and never committed as a constant. |
| Database schema version, `PRAGMA user_version` | `SchemaMigrator::SCHEMA_VERSION` | A schema migration lands, independent of releases |
| Config schema version | `ConfigJsonStore::SCHEMA_VERSION` | The shape of the `config.json` document changes |

The app version is a label for people and diagnostics, and the two schema versions are
machine gates. A backup records the app version in its filename and both schema versions in
its metadata, so any backup file can be matched to the code that produced it. The Windows
installer reads the two schema versions to refuse a downgrade onto newer data.

## What decides a version number

What a release holds decides its number, and no one judges its size.

| Number | Moves when | Example |
|---|---|---|
| PATCH | The release holds bug fixes, of any size and any number, and changes no schema of `tabularr.db`, `runtime.db`, or `config.json`. | 0.2.0 to 0.2.1 |
| MINOR | The release holds a new feature or any change to the schema of `tabularr.db`, `runtime.db`, or `config.json`, and before 1.0 also a change a user must act on. | 0.2.1 to 0.3.0 |
| MAJOR | 1.0.0 once, then a change that breaks a promise below. | 0.9.0 to 1.0.0 |

- A PATCH changes no schema of `tabularr.db`, `runtime.db`, or `config.json`, so the package of any
  PATCH of one MINOR opens what another wrote, and going back from a PATCH is installing the one
  before it. `tools/released-schemas.json` records the three for every release, and
  `ReleasedSchemasTest` fails on a PATCH that differs from its MINOR.
- A fix that needs a schema change waits for the next MINOR, or is the reason for one.
- A version is `0.MINOR.PATCH-beta` until 1.0.0, and its tag is `v` and the version.
- 1.0.0 is cut when settings, `/api/v1`, script tasks, backups, and the update itself have held
  through several versions. It has no date.

## Release channels

Until 1.0 there is one channel, beta, and every install is on it. From 1.0.0 there are two, stable
and beta. There is no nightly channel.

- The feed lists 1.0.0 under both channels. An install that follows its own build's channel is on
  beta then, and moves to stable when it installs 1.0.0. A feed without the beta key would leave
  that install with no update and no error.
- Every later stable release is listed under both, so a beta install is never left behind.
- `AppVersion::compare()` ignores the channel, so 1.1.0-beta and 1.1.0 read as one release. The
  comparison gains the channel in PHP and in `version-compare.iss` before the first beta after 1.0.
  It ships in 1.0.0 itself, because the installed app does the comparing.

## What a user is promised

Each row holds from 0.1.0-beta on.
[Updates and versions](../site/content/manual/reference/updates-and-versions.md) says the same to
the user.

| Thing | Promise | Held by |
|---|---|---|
| Settings | An update keeps every value the user set. A changed default moves only a value nobody set, and the release post says so. A setting that goes away is converted, or named under Before You Update. | `SettingsRegistry` and the migration steps |
| Stored values: presets, schedules, filters, tags, styles | Converted by the update and never dropped without a word. | `SchemaMigrationChainTest`, `SchemaConvergenceTest` |
| Backups and settings files | One from any public version is read by every later version. One from a newer version is refused and changes nothing. | The restore's migration, `ConfigSchema::VERSION`, `SettingsBundleService::BUNDLE_VERSION` |
| Script tasks | [SCRIPT_TASKS.md](SCRIPT_TASKS.md#the-public-set) "The public set" | `ScriptTaskApiInventoryTest` |
| `/api/v1`, `/hooks/`, `/api/health` | [API.md](API.md#versioning) "Versioning" | `OpenApiRouteInventoryTest`, `OpenApiDocumentTest` |
| An update across several versions | Any public version updates directly to any later one until 2.0, with no stop between. | `ReleasedSchemasTest` holds both `MIN_SUPPORTED_VERSION` constants at or below the first public release's schema |
| Going back | From a PATCH, by installing the version before it. Across a schema change, an older version that finds a newer `tabularr.db` or `config.json` changes nothing by itself and offers to restore the newest backup the update made before it changed the database, from 0.2.0-beta on. Everything recorded since that backup is lost. | The refusals in `SchemaMigrator` and `ConfigSchemaGate`, the restore offer, [DATABASE_RESTORE.md](DATABASE_RESTORE.md#going-back-to-an-older-version), and Setup's downgrade warning on Windows |
| Fixes | The newest version only, as [SECURITY.md](../SECURITY.md#supported-versions) says. | |
| Platforms | A platform is dropped only in a MINOR release. The release post before it says so when that is possible. | [CONTRIBUTING.md](../CONTRIBUTING.md#platforms) lists them |
| Time | No release date and no support term. | The license's no warranty terms |

CODING_STANDARDS
[Public contracts and their deprecation period](CODING_STANDARDS.md#public-contracts-and-their-deprecation-period)
says what these ask of code.

## Urgent fixes

An urgent fix goes out by itself from `master`, as a PATCH like any other, rather than waiting for
the next release from `develop`. A bug is urgent when one of these is true, and any other bug waits
for the next release, which is a PATCH or a MINOR by the rule above:

- files or data are lost or damaged;
- it is a security hole;
- the app does not start;
- an update does not install;
- a main feature that worked in the version before does not work.

The fix carries a test that fails without it. It changes no schema, and it carries nothing else.

### Security fixes

A report arrives as [SECURITY.md](../SECURITY.md) says, and stays private until a version fixes it.

- No public branch, issue, commit, or test names the method before the release.
- The entry goes under `### Security` and says what is now true, and not how the hole worked.
- The packages are built and tested first. The code, the packages, the release post, the feed, and
  the advisory then go out within the same hour, because the code shows the fix to whoever reads it.
- The advisory names the affected versions, the fixed version, and the reporter, unless they asked
  not to be named.
- If someone else publishes the hole first, a post with what to do until the fix goes out at once.

## A published version is final

A published number is never used again, and a file under a published tag is never replaced, because
a person who has the first file would hold another one than its tag and its checksums name.

- A release tag never moves and is never deleted.
- One release may be published again under its number: one that was taken back within hours, before
  the website or the update feed ever named it. Its GitHub release and its tag are deleted, its block
  of `CHANGELOG.md` is open again, and the new build has a higher build number.
  [When the build number decides](#when-the-build-number-decides) says how an install of the first
  build is offered the new one. The first tag's object ID, commit, and message are kept. The release
  notes say what a person who installed the first build has to do, in an entry of the block's other
  sections and in a paragraph of the release post. It does not stand under Before You Update, because
  the Updates card would list it to everyone who updates from the release before.
- A withdrawn release keeps its page, and the first line of the page says that it is withdrawn and
  why. The feed goes back first, so no more installs are offered it.
- The feed never offers an older version, so an install that has the withdrawn one stays on it.
- The repair starts from the withdrawn version and takes the next number, because an install that
  updated may already be at its schema.
- If the version damaged data, the page says how to go back: the older package and a backup from
  before the update.

## Release procedure

A release is a commit and an annotated tag on `develop`, and `master` then moves to it. `master`
holds what users have, and between releases it takes only a fix that cannot wait, which lands with
`--into=master` and is merged into `develop` the same day. The tag is what a build number would be
elsewhere.

1. Pause landings. Until the tag, only a fix to this release lands. Work goes on on branches.
2. Move the `## [Unreleased]` items in `CHANGELOG.md` under a new
   `## [0.2.0-beta] - YYYY-MM-DD` heading, and write its summary and its
   [Before You Update](#before-you-update) section. Rename `site/content/changelog/next.md` to
   `0.2.0-beta.md` and set its version, summary, and highlights. The next entry a user sees can start
   a new `next.md`.
3. Set `AppVersion::VERSION`, and `CHANNEL` if it changes.
4. Run `php tools/released-schemas.php --write`, which records the release's schemas and its
   migration steps. A dated heading with no record fails the build.
5. Commit on a branch as `Release v0.2.0-beta`, and land it through
   `php tools/gate.php land`, which tests the merge.
6. Build the packages from the merge and test them. A fix lands as any branch does, with its entry
   in the release's own block, and the packages are built again from the new merge. A fix that
   moves a schema, or edits or adds a migration step, runs step 4 again.
7. Time the packages against the release before with `tools/speed-run.php` on a lab guest that
   holds the large-library stand-in, as [TABLE_BENCHMARK.md](TABLE_BENCHMARK.md#the-timed-speed-run)
   says. It times the requests a person waits on and a plain library scan, saves the figures beside
   the earlier runs, and names each that got more than a fifth slower. A request it names is fixed,
   or the maintainer accepts it, before the tag.
8. Update a copy of the large-library stand-in from the last release's schema on a lab guest, under
   the package's own PHP and its memory limit of 128 MB, once as it is and once grown to five times
   its file rows, file events, and deleted rows, and keep each step's time and the peak heap the
   update log gives beside the limit. A step whose peak passes half the limit, which the log also
   gives as a warning, is made to read a batch of rows at a time before the tag, because an update
   that runs out of memory stops and leaves the app unable to open.
   [DATABASE.md "Schema and migrations"](DATABASE.md#schema-and-migrations) says how a step holds
   its memory.
9. Run `composer test:plan-gate`, and read the logs of a server with a real library for the notices
   that `QueryPlanAuditor` logged since the last release, because the check sees only the statements
   that integration tests run ([TESTING.md](TESTING.md#what-the-query-plan-gate-does-not-see)). Read
   every log of the server's log folder, its archives included, which the server compresses to
   `.log.<stamp>.gz`. The notices that count are the two blocking kinds, whose lines hold
   `QueryPlanAuditor` and begin with `seek-incomplete:` or `automatic-index:`. Each ends with its
   statement, which is traced to the code that runs it and corrected before the tag. A notice of a
   statement that the release already corrected needs nothing more once no later line repeats it.
10. Run `php tools/released-schemas.php --check`, then tag the tested merge with
   `git tag -a v0.2.0-beta -m "Release v0.2.0-beta"`. The tag closes the release's block of
   `CHANGELOG.md`. `git describe --tags` then places any working tree relative to a release.
11. Move `master` forward to the tag. The first command refuses when `master` holds a fix that
    `develop` does not, which is merged into `develop` and landed first.

    ```bash
    git merge-base --is-ancestor master v0.2.0-beta
    git update-ref refs/heads/master "v0.2.0-beta^{commit}" master
    ```

12. Open landings again.

The build number needs no step, because it is whatever git counts when a package is built.
The same command recovers it for a release afterwards, which matches a `0.2.0.1892-beta` in a
bug report to a tag and back:

```bash
git --no-replace-objects rev-list --count v0.2.0-beta
```

It is not written into the changelog headings. The mapping is one command, a copied number is
one more thing that can be wrong, and the headings stay pure Keep a Changelog. A per-merge
ledger is `git log --merges --oneline`.

## Publish a release

`tools/prepare-release.php` prepares everything a release publishes and uploads nothing. It reads
the tag, so the procedure above comes first. Then everything is built from the tagged commit with
`deploy/build.ps1 -Target release`, which is Everything a release needs in the menu of
`deploy\build.cmd`, on a computer where `TABULARR_WINDOWS_SIGNING` names the signing file, so
the Windows Setup and every program and library it installs are signed. It writes `<file>.build.json` beside each package and image with its version,
commit, and SHA-256, and it writes the sources archive of the Windows runtime with
`deploy/notices/runtime-sources.py`, which stays the same until a pin moves. It ends by naming what
the release still needs, which [PACKAGING.md](PACKAGING.md#install-shapes) lists, such as the Mac
disk image. A Mac with Apple silicon builds the Mac window from the release commit with
`.github/ci/runtime-build.sh macos-window`, and `deploy/macos/assemble-app.sh` then makes the image
on the build rig, as PACKAGING.md "The macOS app" says.
`deploy\repository\repository.ps1 sign -Version <version>` then signs the `.rpm` once, with the
version as the package spells it.

```bash
php tools/prepare-release.php --release=0.2.0-beta --from=deploy --from=<the Mac image's folder> --out=<an empty folder>
```

It refuses the release and names every reason when:

- a platform, an image architecture, or a runtime's sources archive is missing;
- a package is of another version or another commit, or was built from uncommitted changes;
- a package was built without the TMDB and TheTVDB project keys;
- a file is not the one its build record describes;
- the `.rpm` is not signed;
- the Windows Setup has no Authenticode signature, or one without a timestamp, because it was
  built without `TABULARR_WINDOWS_SIGNING`, as
  [PACKAGING.md](PACKAGING.md#signing-the-windows-programs) describes;
- the Windows Setup's signature does not chain to Microsoft ID Verified Code Signing PCA 2021,
  the Artifact Signing authority that `deploy/windows/installer/code-signing-issuer.crt` pins at
  the tagged commit, or was not made with the certificate it names, because it was signed with
  another certificate than the one the Artifact Signing account issues;
- the Windows Setup's digest is not the one its signature carries, because the file was changed
  after it was signed, or its timestamp is not in the signer's unsigned attributes or was made for
  another signature;
- the Windows Setup's timestamp does not hold the signature of a timestamping authority that
  chains to Microsoft Public RSA Timestamping CA 2020, which
  `deploy/windows/installer/timestamp-issuer.crt` pins at the tagged commit, because its time was
  changed after it was made or another authority made it;
- `releases.yaml` names no package repository, whose key openSUSE's steps import;
- an image's labels or architecture disagree;
- the Mac image has no Developer ID signature or no notarization ticket, holds another build, or was
  made from another server tarball than the release's;
- a runtime is not pinned yet, or a sources archive is of another recipe, cut off, or damaged;
- a [pinned Windows or macOS runtime](PACKAGING.md#the-windows-and-macos-runtime-files), or their
  sources archive, is missing or is another file;
- the tagged commit does not carry the two release signing keys;
- the tagged commit pins a [certificate list](PACKAGING.md#the-certificate-list) older than 90 days, and
  curl.se has a newer one or does not answer;
- the tagged `CHANGELOG.md` has no dated block and summary for the release, or the tag holds no
  highlights file for it.

A build folder keeps older builds, and a package whose version and commit both differ is passed
over.

| It writes | Holds |
|---|---|
| `upload/` | Exactly the files of the GitHub release, under their public names, with the runtimes' license texts and `SHA256SUMS` |
| `sign/` | The release list, with the other channels kept, and what `IMAGE-DIGEST` names. A stable release also takes the place of an older pre-release, so a beta install reaches 1.0.0 |
| `site/content/releases.yaml` | The download page's version, files, sizes, checksums, and image, and the preset website's address |
| `tap/tabularr.rb` | The Homebrew formula |
| `POST.md` | The text of the GitHub release, as [The release post](#the-release-post) describes |
| `STEPS.md` | The steps below, with the release's own commands |

`App\Core\ReleaseFile` owns the public names. Each download carries its full version, build number
included, and starts with `Tabularr.`, as in `Tabularr.0.2.0.12600-beta.amd64.deb`. The packages'
own names stay as the build gives them, and the release command copies each one. The website's
links and commands read the name from `releases.yaml`, and the app's from the feed. Nothing links
GitHub's `releases/latest/download/`, whose names would have to leave the version out. The two
source archives keep the names `THIRD-PARTY-NOTICES.txt` promises. `deploy/frankenphp.json` and
`deploy/notices/runtime-sources.json` own the names of the files for people who build the packages.

Publishing goes in this order, so no link is live before its file:

1. The image under its own version tag, such as `:0.2.0-beta`, for both architectures, and made
   public on the first release. The registry then shows its digest.
2. The signature, which the maintainer makes with `deploy/release-signing/signing.ps1 sign`. It
   writes the signed `site/public/updates.json` and the `.sig` files, as
   [PACKAGING.md](PACKAGING.md#the-release-signing-key) describes.
3. The GitHub release, from a draft, with the text of `POST.md` and every file of `upload/`. A
   normal release, not a pre-release. The image's `:latest` tag then moves to this release, as
   [The image's tags](#the-images-tags) says.
4. The apt and rpm repositories, as [PACKAGING.md](PACKAGING.md#the-package-repository) describes.
5. The Homebrew formula.
6. `site/` copied over the repository's, `php tools/published-headings.php` run, which records the
   headings this website publishes in `tools/published-headings.json`, as
   [site/README.md](../site/README.md#the-headings-addresses) describes, and both landed. Then
   `php tools/prepare-release.php verify` checks every signature, downloads every file the website
   or `SHA256SUMS` names, and compares it. Its first line says which file of certificate authorities
   its requests trust: the one `--ca=FILE` names, else the one PHP's `curl.cainfo` names, else a bundle
   it finds on the computer, such as Git for Windows' own, so a PHP that names none needs no option.
7. The preset website and the feedback website, each to its own account, with
   `php tools/upload-website.php presets` and `php tools/upload-website.php feedback`, so both answer
   before the website links to them. [site/README.md](../site/README.md#uploading-the-websites) has the
   steps of every upload.
8. The website, which carries `updates.json`, with `php tools/upload-website.php site`. Uploading it
   offers the release to every install. Then
   `php tools/prepare-release.php verify --hosts` holds the three websites to each other: one header
   and footer, the same shell files, and previews drawn by this release. It also reads every https
   address that the download page's install steps name, such as the package repository's key once
   `repository` is set, and names each one that does not answer with the platforms whose steps send a
   person there.
9. One install on each platform by the website's steps, and Check Now on an older install.

The website, the preset website, and the feedback website go live at the same time, so `presets` and
`feedback` in `releases.yaml` always hold their addresses, and every release uploads all three. The
Presets link of both menus and the Feedback link of the footer then lead to websites that answer.

To withdraw a release, take it out of the feed first. The daily check of each install forgets it,
and pressing its button reads the feed again and installs nothing.

1. Sign a new list with the releases before it, because an install refuses an older feed itself.
   Name the commit that landed the release before. For the first release, name the commit before
   the one that landed it. Then copy the folder's `site/` over the repository's.

   ```bash
   php tools/prepare-release.php withdraw --to=<commit> --out=<an empty folder>
   ```

   ```powershell
   deploy\release-signing\signing.ps1 sign -Release <that folder>
   ```

2. Land the change and upload the website at once with `php tools/upload-website.php site`. A file
   changed by hand on the host would no longer match the upload's list of its files.
3. Point the image's `latest` at the release before it, and take the version out of the apt and rpm
   repositories. For the first release, delete `latest`.
4. Say so in the first line of the GitHub release, and move its "latest" mark back. The release,
   its files, and its tag stay, and its version number is never used again, except as
   [A published version is final](#a-published-version-is-final) says.

The feed and the download page come from one commit, and `SiteUpdateFeedTest` fails when they name
different files.

A dry run takes `--dry-run` and one `--stand-in=<kind>` for each kind that has no real file yet,
such as `macos` or `docker-arm64`. Its upload folder is named so that nobody uploads it.

### The image's tags

The published image, `ghcr.io/tabularr/tabularr`, carries two kinds of tags, and a release
moves one and adds the other.

- `:latest` always names the newest release, which is a beta until 1.0. The compose file and
  the Podman unit the guides give name `:latest`, so an install that pulls again gets the newest
  release.
- Each release also gets a tag of its own version, such as `:0.2.0-beta`, which never moves, so
  a person who wants to stay on one version names that tag.
- There is no `:beta` tag before 1.0, because every release until then is a beta and `:latest`
  already names the newest one. After 1.0, a `:beta` tag may name the newer of the newest beta
  and the newest stable release, so an install that follows it is never left on an older
  version than `:latest` holds.

`tabularr:dev` is the name `deploy/build.ps1` gives every image archive it builds, and it is
never published.

## Where the version appears

- `App\Core\AppVersion` holds the value. `full()` answers `0.1.0.1845-beta` when a build
  number is known, else `0.1.0-beta`.
- Database backups embed it in their generated filenames, such as
  `backup_v0.1.0.1845-beta_20260726_153000.db`, and `metadata_json` records `app_version` and
  `schema_version` for every backup, custom-named ones included.
- `GET /api/v1/system/status` requires a token and carries `version`, `build`, and `commit` as
  their own fields. It is the endpoint a monitoring check or a support request reads without a
  browser. The anonymous `/api/health` probe carries none of the three, because version
  details do not go to unauthenticated callers, and `MigrationGateTest` fails if one appears.
- The startup banner's `Version` line reads
  `v0.1.0.1845-beta (commit: a0bfb83, channel: beta)`, because the release number alone
  cannot tell apart two installs of one release that behave differently. `BackgroundRunner`'s
  "Leader acquired" line carries the same pair, because that process can outlive the
  deployment that started it and keep serving the code it booted with.
- Settings → Status shows the app, database schema, and config schema versions, the runtime
  facts, the database size, and the backup facts. The settings sidebar footer shows
  `v0.1.0-beta` and links there. Build and Commit have their own rows, which say which tree the
  release was built from. A source-tree install reads both from the stamp file, and shows
  `dev` only when that file is missing.
- `php bin/run.php --version` prints the commit beside the version, because it is the command
  someone runs on a machine that misbehaves.

### The commit and build number without packaging

`AppVersion::COMMIT` is written by the packaging scripts, so it is set in everything they ship
and empty everywhere else: a development checkout, a worktree, an unpacked source tree, and a
server whose program folder is a copy of a checkout. A surface that reads the constant there
prints:

```
Version: v0.1.0-beta (commit: dev, channel: beta)
```

`dev` says the tree was not packaged, and it is the same word for every tree on every machine
at every commit. Two logs from code weeks apart cannot be told apart, and a bug report from a
source install cannot be tied to a commit.

#### The stamp is a file

The commit and its count are read from a file, never from `git` at run time. A deployed copy
has no `.git`, so a runtime `git rev-parse` answers only on a developer's machine, where nobody
needs to ask.

`deploy/git-hooks/write-commit-stamp.sh` writes the short hash and the commit count into
`.commit-stamp` as two lines at the top of the working tree. `post-commit`, `post-merge`,
`post-checkout`, and `post-rewrite` run it, which is every hook where HEAD can move. Anything
that copies a tree, such as a sync, rsync, a tarball, or the packaging scripts, then carries the
identity with the code and needs no git and no subprocess on the target.

The file is gitignored. A stamp written after commit N would otherwise land inside commit N+1,
always one behind, and dirty the tree after every commit. It is per-tree state, which is what
it describes. Registering the hooks is one step per clone, `git config core.hooksPath
deploy/git-hooks`. A tree cloned before that carries no stamp and reports `dev` until its next
commit, checkout, or merge.

Every surface calls `AppVersion::commit()` and `AppVersion::build()` rather than the
constants, and each resolves in three steps: the packaged constant, else the stamp file
through `App\Core\Lifecycle\CommitStamp`, else `dev`.

The stamp names the commit the tree was last checked out or committed at. Uncommitted edits on
top of it are invisible, because detecting them needs git, so read it as "at least this
commit".

`AppVersionTest::testNoSurfaceReadsTheRawStampConstants()` fails if application code reads
`AppVersion::COMMIT` or `AppVersion::BUILD` directly. That change works, prints a plausible
word, and is wrong only on installs nobody tests on.

The build number takes the same fallback from line 2 of the stamp file. `AppVersion::full()`
composes the raw number or nothing, so `dev` never appears as a version segment, and
`testTheUnstampedLabelNeverAppearsInTheVersionString` holds that. Comparison reads the fourth
segment after the three release numbers, and the `-beta` suffix is unchanged. The packaged constant wins when both are
present, and both come from `rev-list --count`, so one commit is one number by either route.

## Changelog

`CHANGELOG.md` follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Notable
changes accumulate under `## [Unreleased]` as they merge to `develop`, in the sections Added,
Changed, Fixed, Removed, and Security, and the release procedure renames that block. A routine
internal refactor needs no entry. Anything a user or an upgrade would notice does, and a
schema migration always gets a line.

The entry is written in the branch and merged with it, because afterwards the change is one of
several on a trunk and the person who knew what it did has moved on. It goes in the existing
section for its kind. Two `### Changed` blocks hundreds of lines apart leave a reader who found
the first one stopping there.

[COMMIT_GUIDELINES.md](COMMIT_GUIDELINES.md) is how an entry is worded, covering the
`**Category — short title.**` lead and the matching commit and merge subjects. That lead is
what makes a long `[Unreleased]` block scannable by its left edge.

Three checks hold this up, and each covers what the others cannot.

- `Tests\Unit\Meta\ChangelogFormatTest` checks the structure: one `[Unreleased]` block at the
  top, versioned headings with a real ISO date, releases newest first, section names used at most
  once per release and never empty, Before You Update first in its block, and the newest release
  heading agreeing with `AppVersion::VERSION`. Half a release, a version change with no notes or
  notes with no version change, fails the build.
- `php tools/gate.php land` checks that a branch said anything at all. It refuses a merge into
  `develop` or `master` whose result does not change `CHANGELOG.md`.
  `deploy/git-hooks/changelog-guard.sh` refuses the same of a merge into either one that is
  finished by hand.
- `Tests\Unit\Meta\ReleaseTagTest` compares each released version's block with the one its tag
  holds, and a landing that changes one is rejected. It holds the release's row of
  `tools/released-schemas.json` the same way.

`CHANGELOG.md` merges with `union`, which keeps the lines both sides added. A branch cut before a
release commit and landed after it would add its entry to the released block, because that is where
its section then stands. The last check names the block, and the branch moves the entry to
`## [Unreleased]`. A block stays open until its release is tagged. A correction on purpose adds the
line the failure prints to the test's `CORRECTED`.

The hook is enabled once per clone, and the setting covers every worktree:

```bash
git config core.hooksPath deploy/git-hooks
```

The gate builds its merge with `git merge-tree` and runs no hook, so the hooks see only merges made
by hand. `pre-merge-commit` runs for a merge git completes on its own and refuses it on `develop`
and `master`. `pre-commit` runs for a conflicted merge finished by hand and calls
`changelog-guard.sh`, which compares the staged merge result against `HEAD`.

A merge that has nothing to tell a user, such as a pure refactor, a test-only branch, or an
internal document, says so rather than adding a filler entry:

```bash
php tools/gate.php land <branch> --message="Merge branch '<branch>'" --no-verify
```

Whether an entry is good stays a review question. A check can see only that one exists, and a
check that claimed more would teach everyone to write a line that satisfies it.

### Before You Update

`### Before You Update` tells a user what to do or know before they install a version, and it comes
first in its block. It is this project's addition to Keep a Changelog's sections, and a version with
nothing to say leaves it out. An entry keeps the category lead every other entry has. These go in it:

- a change a user must act on, such as a setting that went away;
- a break in `/api/v1` or the script tasks' public set before 1.0;
- a changed default that a user will notice;
- a platform that the next MINOR release drops;
- an update that takes long, with how long.

## The release post

The GitHub release's text is the release's own block of `CHANGELOG.md` and three fixed parts, so
nothing is written a second time. `tools/prepare-release.php` writes it to `POST.md` from the tagged
commit, with each paragraph and bullet on one line, because GitHub shows a line end as a break. The
release is published as a normal release and not a pre-release, and its title is Tabularr and the
version as the release is named, such as `Tabularr 0.2.0-beta`, so it carries the word beta until
1.0.

| Part | Source |
|---|---|
| Summary | The sentences between the version's heading and its first section |
| Before You Update | The section of that name, left out when there is none. The backup sentence stands either way |
| Highlights | The titles in `site/content/changelog/<version>.md` |
| Fixes | The titles of Fixed and Security, left out when the post would pass the 125,000 characters GitHub takes. The link to the changelog stands either way |
| Thanks | One line by hand, with the names `git shortlog -sn <last tag>..<this tag>` lists beside the maintainer's. Left out when there are none |
| Downloads and checksums | The published files, with `SHA256SUMS`, and a row for the container image after Arch Linux when the release pushes it. The row names the image with the release's tag and links the Install with Docker guide, and the checksums say that `SHA256SUMS` does not list the image |
| License and no warranty | The text below, which README and the download page carry too. `LicenseDeclarationTest` holds the three together |
| Full Changelog | GitHub's comparison of this release's tag with the tag of the release before it, the newest dated block below this one in `CHANGELOG.md`, as the last line, the way GitHub's own release notes end. The first release has none |

```markdown
<summary>

## Before You Update

Make a backup on Settings → Backups first. You cannot go back to an earlier version without one.

<the entries of Before You Update>

## Highlights

- <title>

## Fixes

- <title>

[Every change in this version](https://tabularr.com/changelog/<version>)

## Downloads

| System | File |
|---|---|
| <system> | <file> |

The [install guides](https://tabularr.com/guides) have the steps for each.

## Checksums

Each file's SHA-256 is in `SHA256SUMS`. The container image is not a file, so `SHA256SUMS` does not list it.

## License and no warranty

Tabularr is free and open source software, licensed under the GNU Affero General Public License,
version 3 or later, with the additional terms in NOTICE. It comes with no warranty, to the extent
the law allows.

Tabularr can rename, change, and delete files. Keep backups of anything you cannot replace.

**Full Changelog**: https://github.com/tabularr/tabularr/compare/v<previous version>...v<version>
```
