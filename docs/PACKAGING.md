---
covers:
  - deploy/docker/healthcheck.php
  - src/Core/Lifecycle/ContainerData.php
  - deploy/build.ps1
  - deploy/build.cmd
  - deploy/frankenphp.json
  - deploy/macos/fetch-runtime.sh
  - deploy/macos/build-frankenphp.sh
  - deploy/macos/frankenphp-build.json
  - deploy/macos/check-runtime.php
  - deploy/macos/pin-runtime.py
  - deploy/macos/assemble-app.sh
  - deploy/macos/macho-minimum.py
  - .github/workflows/runtimes.yml
  - .github/ci/runtime-build.sh
  - .github/ci/runtime-checks.sh
  - tools/runtime-reach.php
  - deploy/notices/runtime-sources.json
  - deploy/notices/runtime-sources.py
  - deploy/check-frankenphp-pin.php
  - deploy/check-update-keys.php
  - deploy/stamp-provider-keys.php
  - src/Connections/Registry/ProviderProjectKeys.php
  - deploy/check-runtime-extensions.php
  - deploy/run-app.sh
  - deploy/run-app.ps1
  - deploy/php.windows.ini
  - deploy/render-php-ini.ps1
  - deploy/debian
  - deploy/rpm
  - deploy/repository
  - deploy/release-signing
  - deploy/arch
  - deploy/docker
  - deploy/podman
  - deploy/linux/stage-payload.sh
  - deploy/linux/prune-export-ignore.php
  - deploy/linux/check-php-cli-argv.php
  - deploy/linux/check-php-cli-signals.php
  - deploy/linux/php-pcntl-signal-thread.patch
  - deploy/linux/check-ffi.php
  - deploy/linux/build-frankenphp.sh
  - deploy/linux/frankenphp-build.php
  - deploy/linux/frankenphp-build.json
  - deploy/linux/tabularr.service
  - deploy/linux/install-desktop-metadata.sh
  - deploy/linux/com.tabularr.tabularr.desktop
  - deploy/linux/com.tabularr.tabularr.metainfo.xml
  - deploy/windows
  - bin/provision.php
  - bin/render-caddyfile.php
  - bin/check-port.php
  - bin/install-summary.php
  - src/Core/Diagnostics/HostFirewall.php
  - bin/install-tool.php
  - bin/tool-report.php
  - bin/check-downgrade.php
  - Caddyfile.template
  - src/Config/Deployment
  - src/Core/Lifecycle/InstallShape.php
  - src/Core/Process/ToolLocator.php
  - src/Tools/Provisioning
  - src/Updates
  - setting:updates.channel
  - task:34c8eda0
  - task:67c2f357
  - task:a41edb3f
---

# Packaging

One payload, one supervisor contract, and one provisioning step become every install. Each
package wraps the same app tree, runs the same `bin/provision.php` and
`bin/render-caddyfile.php` on the target machine, and starts FrankenPHP under a supervisor
that honors the app's Restart and Shut down buttons. The shapes differ only in the runtime
source, the service manager, and the data root.

[DESKTOP.md](DESKTOP.md) covers the window, [VERSIONING.md](VERSIONING.md) the version string
every package carries, [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md) the power intent the
supervisors act on, and [DATA_DIRECTORY.md](DATA_DIRECTORY.md) the data root.
`deploy/windows/README.md` holds the Windows mechanics in full.

## Install shapes

| Shape | Built by | Runtime | Supervisor | Service manager | Data root |
|---|---|---|---|---|---|
| Windows `setup.exe`, Service shape | `deploy/windows/installer/build-installer.ps1` | FrankenPHP Windows zip | `deploy/run-app.ps1` | WinSW service `tabularr` | `%ProgramData%\Tabularr` |
| Windows `setup.exe`, Desktop shape | the same `setup.exe` | the same | `deploy/run-app.ps1` | a per-user scheduled task with no trigger | `%ProgramData%\Tabularr` |
| `.deb` | `deploy/debian/build-deb.sh` | static FrankenPHP built by `deploy/linux/build-frankenphp.sh`, glibc | `deploy/run-app.sh` | systemd, `tabularr.service` | `/var/lib/tabularr` |
| `.rpm` | `deploy/rpm/build-rpm.sh` | the same binary | `deploy/run-app.sh` | systemd, the same unit | `/var/lib/tabularr` |
| Arch `.pkg.tar.zst` | `deploy/arch/build-arch.sh` | the same binary | `deploy/run-app.sh` | systemd, the same unit | `/var/lib/tabularr` |
| Docker image | `deploy/docker/Dockerfile` | the trimmed runtime for its architecture on Debian 13 slim, the base pinned by digest. amd64 runs the `.deb`'s runtime | `deploy/run-app.sh` under tini | the container runtime | `/data` |
| Podman quadlet | `deploy/podman/tabularr.container` | the same image | the same | systemd through the quadlet | `/data` |
| macOS tarball | `deploy/macos/stage-payload.sh` | the runtime of "The macOS build", `frankenphp-mac-arm64`, pinned by hash | `deploy/run-app.sh` | a per-user launch agent, `com.tabularr.tabularr.server`, written by `brew services` or `deploy/macos/tabularr-agent.sh` | `~/Library/Application Support/Tabularr` |
| macOS `Tabularr.app` in a `.dmg` | `deploy/macos/assemble-app.sh` on the build rig, from the window a Mac with Apple silicon builds, or `deploy/macos/build-app.sh` on a Mac | the macOS tarball, in `Contents/Resources/server` | `deploy/run-app.sh` | a per-user launchd agent, `com.tabularr.tabularr.server` | `~/Library/Application Support/Tabularr` |
| Manual | a copy of a checkout | the operator's FrankenPHP | `deploy/run-app.sh` | the operator's unit | `TABULARR_DATA_DIR`, else `<app>/data` |

`deploy/build.ps1 -Target windows|deb|rpm|arch|all|docker|macos|release` is the one entry point.
It checks every prerequisite before it builds anything, and the Linux packages, the image, and
the macOS tarball build in the WSL distribution. `-CheckOnly` runs the check, says what the run
would build, and builds nothing. The check of a Windows installer judges the C++ runtime the build
would take as the build does, through `deploy/windows/installer/vc-runtime.ps1`, against
`vc_toolset` in `deploy/windows/frankenphp-files.json`, the newest Microsoft toolset that linked a
file of the pinned zip, which `deploy/windows/pin-frankenphp-files.py` reads from the zip. `build.cmd` runs the script from Explorer, and without `-Target`
the script asks with this menu:

| Choice | Builds | The same from a terminal |
|---|---|---|
| 1 | Windows installer (setup.exe) | `-Target windows` |
| 2 | Debian package (.deb) | `-Target deb` |
| 3 | RPM package (.rpm) for Fedora, AlmaLinux, and Rocky Linux | `-Target rpm` |
| 4 | Arch package (.pkg.tar.zst) | `-Target arch` |
| 5 | All four of the above | `-Target all` |
| 6 | Container image for amd64 | `-Target docker -Arch amd64` |
| 7 | Container image for arm64 | `-Target docker -Arch arm64` |
| 8 | Both container images, for amd64 and arm64 | `-Target docker -Arch both` |
| 9 | macOS server tarball (.tar.gz) for Macs with Apple silicon | `-Target macos` |
| 10 | Everything a release needs | `-Target release` |

- After every choice but the last, the menu asks whether to build a test package, which carries
  neither provider key, as "The provider keys" below describes. Enter answers no, and yes is the
  same as `-WithoutProviderKeys`.
- `all` leaves out the image and the macOS tarball, because each is a distribution shape of its
  own and the image is a much longer build.
- An arm64 image runs `deploy/linux/dist/frankenphp-linux-aarch64`, which
  `deploy/linux/build-frankenphp.sh` builds only on an arm64 machine, so choices 7 and 8 stop at
  the check until that runtime and its sources tar are copied in.
- `release` builds, in one run, every file `tools/prepare-release.php` requires that a Windows PC
  can build: the four packages, the macOS server tarball, the image for both architectures, and
  the sources archive of the Windows runtime, which `deploy/notices/runtime-sources.py`
  writes with Python 3.9 or later. It carries the provider keys and builds from the pinned
  runtimes and a fresh `vendor/`, so it refuses `-WithoutProviderKeys`, `-SkipComposer`, `-Arch`,
  the options that name a runtime, and a checkout with uncommitted changes, whose files
  `tools/prepare-release.php` would refuse.
- Before it builds anything, the release's check says in one sentence each what this PC cannot
  build. Without the arm64 runtime, that is the arm64 image and its runtime's sources, and the run
  builds the amd64 image alone rather than nothing. The Mac app and its disk image are made
  afterwards, from the window a Mac with Apple silicon builds, as "The macOS app" says.
- The release run ends with what the release still needs and where each is made: the signed and
  notarized disk image from `deploy/macos/assemble-app.sh`, the arm64 image when the run left it out,
  the `.rpm`'s signature from `deploy\repository\repository.ps1 sign`, and the release tag when
  the commit does not carry it. It then gives the `tools/prepare-release.php` command, which
  [VERSIONING.md "Publish a release"](VERSIONING.md#publish-a-release) describes.

The two Windows shapes are one `setup.exe` and one payload. The wizard's shape page chooses
which supervisor `post-install.ps1` registers, and an upgrade keeps the shape it finds. The
Desktop shape exists because a drive letter belongs to the logon session that created it, so
no service can see a user's `Z:`. [NETWORK_STORAGE.md](NETWORK_STORAGE.md) is the user's guide
to that choice. `App\Core\Lifecycle\InstallShape` is how the app learns the shape:
`run-app.ps1 -InstallShape` exports `APP_INSTALL_SHAPE` before the server starts.

## The payload

The payload is an allowlist. Each builder copies named top-level entries and nothing else,
because the tree also carries `.git`, `tests/`, `node_modules/`, worktrees, and a `data/` with
a real database.

| Builder | Copies |
|---|---|
| `deploy/linux/stage-payload.sh`, shared by the `.deb` and the `.rpm` | `src bin deploy web api Caddyfile.template composer.json composer.lock README.md CHANGELOG.md LICENSE NOTICE THIRD-PARTY-NOTICES.txt` |
| `build-installer.ps1` | the same list without `CHANGELOG.md` |
| `Dockerfile` | the same list as the Linux stager |

- `vendor/` is a fresh `composer install --no-dev --no-scripts`. The Linux packages use
  `--optimize-autoloader`, because syncing a checkout over `/opt/tabularr` must still find a
  new class. The installer uses `--classmap-authoritative`, because its program folder changes
  only through `setup.exe`. `ShippedClassMapTest` pins each choice. The stage leaves out a
  library's `test` and `tests` folders, which no build runs.
- `deploy/` is trimmed by name to what the shape runs. A Linux install carries `run-app.sh`,
  `php.posix.ini`, `check-runtime-extensions.php`, and `notify-status.php`, which `run-app.sh`
  runs to set the unit's status line on a systemd older than 246, under `deploy/` and nothing
  else, and `DebianPayloadTest` reads the trim list to hold that. The Docker image carries the
  same four and `deploy/docker/`, and `DockerPayloadTest` and `InstallerPayloadTest` hold the
  image and Windows Setup to their own lists. Each of the three tests also reads the scripts
  that run on an installed machine and fails when one names a file under `deploy/` that its
  build removes, because such a file is missed only where nothing reports it.
- `prune-export-ignore.php` removes what `.gitattributes` marks `export-ignore`, because a copy
  of a working tree does not honor that list the way `git archive` does.
- `help/` is built from the website's pages after the vendor install, and no file of `site/`, `presets/`, or `feedback/`
  ships. See [HELP_PAGES.md "The build"](HELP_PAGES.md#the-build).
- `THIRD-PARTY-NOTICES.txt` carries the license text of every project a package bundles, and
  `deploy/notices/build.py` writes it. The `.rpm` and the Arch package also install it under
  `/usr/share/licenses/tabularr/`, and the macOS tarball takes it from the Linux stager.
  `deploy/notices/README.md` says when to rebuild it, and `ThirdPartyNoticesTest` fails when an
  input moved without a rebuild. `deploy/debian/copyright` gives each such file outside
  `vendor/` its own stanza with its own license, because its `Files: *` stanza names the AGPL.
  `LicenseDeclarationTest` fails when a file the notices list as data the app reads has none.
- The `.rpm`'s `License:` tag names every license of the files it ships, Tabularr's first and
  the rest sorted, as Fedora's guidelines ask. `deploy/notices/build.py` writes the tag from the
  notice sections marked `rpm`, and `LicenseDeclarationTest` fails when the tag and the notices
  differ. A Go module counts only when the x86_64 Linux runtime links it, because that runtime is
  the one the `.rpm` carries. `deploy/notices/frankenphp-go-modules-linux.txt` lists them.
  PHP counts with every license of the code it bundles for the extensions that runtime builds,
  such as GD for libgd and TCL for scanf. `LicenseDeclarationTest` fails when an extension joins
  or leaves that runtime before its code was read for licenses, when the tag lacks a license
  read there, and when the notices lack a part. SPDX has no ID for crypt_blowfish's
  public domain dedication, so the tag names it `LicenseRef-Fedora-Public-Domain`, as Fedora
  names public-domain code, and the notices print the notice that ID stands for.
- `config.json` and the `Caddyfile` never ship. Both are per machine and carry secrets.
  The `.deb` therefore has no conffiles.

### The provider keys

Every released package carries the TMDB and TheTVDB project keys, so a metadata provider
connection works without a key of the user's own. `App\Connections\Registry\ProviderProjectKeys` holds both
constants empty in the repository, as `AppVersion::BUILD` is, and each builder stamps its staged
copy through `deploy/stamp-provider-keys.php`. The keys come from a JSON file outside every
repository, with a `themoviedb` key, TMDB's read access token, and a `thetvdb` key, TheTVDB's
project key. The user variable `TABULARR_PROVIDER_KEYS` names it.

Anyone can build a package without the keys. Such a build reads no key file and stamps nothing.

| Builder | How the key file arrives | The option for a package without the keys |
|---|---|---|
| `build-deb.sh`, `build-rpm.sh`, `build-arch.sh`, and the macOS `stage-payload.sh`, through `deploy/linux/stage-payload.sh` | `TABULARR_PROVIDER_KEYS`, which `build.ps1` sets inside the distro to the file's path there | `--without-provider-keys` |
| `build-installer.ps1` | `-ProviderKeys`, which defaults to `TABULARR_PROVIDER_KEYS` | `-WithoutProviderKeys` |
| `Dockerfile` | The build secret `provider_keys`, mounted for the check and the stamp alone, because a build argument stays in the image's history | `--build-arg WITHOUT_PROVIDER_KEYS=1` |
| `build.ps1` | `TABULARR_PROVIDER_KEYS`, handed to each builder above | `-WithoutProviderKeys` |

- Without the option, every builder checks the file before it stages anything, through
  `stamp-provider-keys.php --check`. A missing or malformed file stops the build, and the message
  says what is missing, names the option, and says what such a package lacks. `build.ps1`
  also reads the variable from the user's own variables, which a process started before
  `setx` does not see.
- No release carries a package without the keys. `build.ps1` writes `provider_keys` into each
  build record, the image says it in its `com.tabularr.without-provider-keys` label, and
  `tools/prepare-release.php` refuses a package whose record, or an image whose label, says it
  lacks them. `build.ps1 -Target release`, which builds a release's files, refuses the option.
- A package without the keys starts, sets up, and scans as any other. Its TMDB and TheTVDB
  connections require the user's own key, no scan asks a provider through a connection without
  one, and Settings → Status says the keys are missing.
- The stamper refuses a missing or malformed key and a constant that is not empty, writes only
  to stderr, and never prints a key. No shape ships it, because the keys are stamped by then.
- A key that ships can be read out of any installed package. Both keys are revocable, and the
  next release carries the replacement.
- A checkout carries no key, so its connections require the user's own as well. A key the user
  enters wins over the stamped one in a released build too.
- `ProviderKeyStampTest` fails on a stamped constant, on a TMDB read access token in any tracked
  file, and, where the key file exists, on either key's value in any tracked file.

## The runtime

Every package bundles FrankenPHP, pinned in `deploy/frankenphp.json` by version and SHA-256.
`deploy/windows/frankenphp-files.json` lists every file of the Windows zip with its SHA-256,
PHP's own library and the extensions among them. The installer build compares all of them before
one runs, copies those files and no others, and compares the copies. Its checks run such a copy, so
no file beside the bundle is loaded. The C++ runtime's libraries must carry Microsoft's signature.
Before it compiles, the build compares the whole staged runtime once more, and a file that changed or
that neither the list nor the build put there stops it.
`deploy/check-frankenphp-pin.php` refuses a binary whose checksum differs, and the Linux
stager, `build-installer.ps1`, and the image build run it. The pin names each platform, so the
two Linux runtimes are `linux-x86_64` and `linux-aarch64`. An aarch64 or macOS entry carries
`pending` in place of `sha256` while no Mac has built the recipe yet, and the check then
refuses every binary with that reason, so the arm64 image and the Mac app cannot ship an older
runtime. The Docker base is pinned by digest
in the default of `ARG DEBIAN_IMAGE`, and `DockerPayloadTest` fails an outside image named
without one.

Bundling is deliberate. A package dependency would let an unattended upgrade change the
runtime under the app, and FrankenPHP minor releases have changed the Mercure version, the
`num_threads` meaning, and the `php-cli` argument order. A security release is a pin change, a
build, and an install. "Runtime updates" below says when a new release is taken.

| Platform | Runtime |
|---|---|
| Linux packages and the amd64 image | built here from FrankenPHP's source for x86_64, with only the extensions `composer.json` declares. See "The Linux build" below. |
| arm64 image | the same recipe built for aarch64 in an arm64 Linux virtual machine on a Mac with Apple silicon. See "The macOS and arm64 runtimes" below. |
| Windows installer | FrankenPHP's Windows release, with only the extension DLLs `deploy/php.windows.ini` loads |
| macOS | the same recipe built on a Mac with Apple silicon. See "The macOS build" below. |

`composer.json` names every extension the code uses, in `require` or in `suggest`. A suggestion
is an extension the app runs without, and its description says what is lost.
`DeclaredExtensionsTest` fails when code in `src`, `bin`, `web`, `deploy`, or a `--no-dev`
package uses a function, class, or constant of an extension `composer.json` does not declare,
or when a declared extension has no use. It reads each extension's symbols from
`tests/Fixtures/ExtensionSymbols/linux-upstream.json`, which `tools/extension-symbols.php`
writes from a runtime that carries every extension.

Upstream replaces a release's assets under the same tag, and the pin check then refuses the new
file by name. The Windows and macOS builds then take the pinned file from the copy tabularr.com keeps
or from this project's own release, as "The Windows and macOS runtime files" below describes. "Re-pinning a replaced asset" says when
upstream replaces one and what a re-pin checks.

Each build runs six gates against the runtime it is about to ship.

| Gate | Fails when |
|---|---|
| `deploy/check-runtime-extensions.php` | the runtime lacks an `ext-*` that `composer.json` requires, or a suggested one the shape carries. The Linux shapes pass `--with-suggested=all` and the installer `--with-suggested=ffi,gd`. The list is read from `composer.json` rather than copied. |
| `deploy/check-update-keys.php` | the package lacks one of the two [release keys](#the-release-signing-key), or the runtime cannot tell a good signature from an altered one. `build-app.sh` runs it on the Mac, the one place the Mac's runtime can run |
| `deploy/linux/check-php-cli-argv.php` | `frankenphp php-cli` shifts a script's arguments, which FrankenPHP 1.13.0 did |
| `deploy/linux/check-php-cli-signals.php` | a `frankenphp php-cli` script with a PHP handler of SIGINT or SIGTERM does not run it when its process gets the signal, which the runtime without the pcntl patch below did |
| `bin/render-caddyfile.php` against a scratch data root | `App\Config\Deployment\MercureModule` refuses the binary's Mercure, which must be 1.x |
| `deploy/linux/check-ffi.php`, Linux packages only | the runtime has no FFI, or FFI cannot bind `malloc_trim` from glibc |

The image sets `LANG=C.UTF-8`, which Debian's image leaves unset, so the server and every command
run with `docker exec` read and write file names as UTF-8. The tools the server starts get the
same locale from `CommandRunner::inheritedEnvironment()` on every Linux and macOS shape, so a
service manager or launch agent that sets no locale does not leave them under the POSIX locale,
in which mediainfo reads nothing from a path that holds a character outside ASCII.

The Linux and macOS shapes read one php.ini, `deploy/php.posix.ini`, which turns off PHP's URL
reads and sets `opcache.save_comments = 0`, so OPcache keeps no docblocks, because nothing
shipped reads one and the web server's OPcache segment is about 8 MB smaller without them.
`ShippedIniKeepsNoDocCommentsTest` fails when the app or a shipped package calls
`getDocComment()`. `deploy/run-app.sh` names it in `PHPRC` for the server and every CLI child, and the image
names it in its environment. The systemd unit names it for `ExecReload`'s render, the `.deb`,
`.rpm`, and Arch install scripts export it before their first `php-cli` run, and `tabularr-ui`
passes it to its one PHP run. The runtime reads a php.ini that `PHPRC` names and ignores
`PHP_INI_SCAN_DIR`. `ShippedIniRefusesUrlReadsTest` reads each of these.

FFI is how `LibcMallocTrimmer` reaches `malloc_trim`, and the Linux runtime is built with it.
`bin/render-caddyfile.php` reads `App\Config\Deployment\FfiSupply` and writes
`php_ini ffi.enable 1` where the runtime has FFI. A runtime without it gets no such line, and a
memory release there names why it cannot trim. No FFI user runs on macOS, because
`LibcMallocTrimmer` is Linux only and the other FFI users are Windows only.

### The Linux build

`deploy/linux/build-frankenphp.sh` builds the runtime every Linux package and the image bundle,
as root with Podman, in about 20 minutes on 32 cores. It builds for the machine it runs on and
writes `deploy/linux/dist/frankenphp-linux-x86_64` or `frankenphp-linux-aarch64`, named by
`uname -m`, and keeps it while the recipe, `composer.json`, the two build scripts, and the PHP
patch are unchanged. `deploy/build.ps1` runs it before a Linux package or the amd64 image. The
rig is x86_64, so a Mac with Apple silicon builds the aarch64 runtime in an arm64 Linux virtual
machine, and the runtime and its sources tar are copied into `deploy/linux/dist` once they are
checked, before an arm64 image builds. "The macOS and arm64 runtimes" below says how.

| Input | Pinned in `deploy/linux/frankenphp-build.json` by |
|---|---|
| FrankenPHP's source | the commit of its release tag |
| static-php-cli, FrankenPHP's own static build tool | commit |
| The builder image, `packages-builder-rhel-8` with GCC on AlmaLinux 8 | digest |
| composer.phar for static-php-cli | SHA-256 |
| PHP, Caddy, and the three Caddy modules | version |
| Every library source | its version and SHA-256, or a commit for a git source, under `sources` |
| The Go toolchain | its version, and a URL and SHA-256 for each platform under its `platforms` |
| xcaddy, which builds Caddy with FrankenPHP and the modules | its version and Go module sum, under `xcaddy` |

`deploy/linux/frankenphp-build.php` runs inside the image. It fetches each input by its pin and
refuses one that differs, runs static-php-cli's `craft` offline, and refuses a binary of another
PHP or FrankenPHP version or with an extension the list does not name. The host script then
refuses a binary that links any library outside glibc or needs a glibc newer than 2.28, the
floor upstream's release has. The extension list is `composer.json`'s `require` and `suggest`,
plus the recipe's `build_only_extensions`, today only phar, which runs composer.phar when a
package stages its `vendor/`.

The builder image carries its own Go and xcaddy where static-php-cli puts the recipe's Go, and
static-php-cli keeps them when the Go archive's checksum matches. static-php-cli also installs
xcaddy from its master branch. The build removes the image's copy and patches master to the
recipe's xcaddy, so the runtime builds with the recipe's Go archive and xcaddy whatever the
image holds. It refuses the build when the xcaddy it ran reports another version or module sum,
or when the binary reports another Go.

PHP's `proc_open()` starts a child with `posix_spawn()` only where its configure finds
`posix_spawn_file_actions_addchdir_np()`, which glibc has from 2.29. Against the image's glibc
2.28 it would otherwise fork instead, so every child copies the runtime's page tables first. On
the arm64 server a start took 3.6 ms against 1.2 ms, and the first scan of 113 files took
0.2 s longer. `deploy/linux/php-proc-open-posix-spawn.patch` takes `posix_spawn()` on every
glibc and looks the chdir action up with `dlsym()` when the process runs, rather than at build
time. Two callers ask for a working directory: a scan's parallel lanes and a notification
script, each in the app's own folder (`LaneSupervisor`, `ScriptProcess`). Where the lookup finds nothing, which is glibc 2.28,
that one spawn falls back to `fork()` and runs in the directory it asked for, instead of
failing; every other spawn keeps `posix_spawn()`. static-php-cli applies the patch before
buildconf, and the build refuses a binary whose `proc_open()` forks for every spawn.

`frankenphp php-cli` runs PHP on a thread of its own beside Go's threads, and Go unblocks SIGINT
and SIGTERM on its threads, so a signal sent to the process, such as Ctrl+C on `bin/run.php` or a
stop of the service, lands on a Go thread. PHP's pcntl handler read the PHP thread's globals there,
where the thread has none, so the process ended with a segmentation fault on Linux and spun in the
handler on macOS, and a run never ran its cancel. `deploy/linux/php-pcntl-signal-thread.patch` has
the handler pass a signal that lands on a thread with no PHP to the thread that set the handler,
with `pthread_kill()`. static-php-cli applies it on Linux and macOS before buildconf, and the
payload's gate above refuses a runtime whose `php-cli` does not run a handler of either signal.

The libraries are the recipe's `libraries` and what the extensions depend on. static-php-cli's
suggested libraries stay out, because they give curl international domain names and LDAP, and
with them libidn2, libunistring, gettext's libintl, OpenLDAP, GMP, and libsodium. The recipe's
`refused_libraries` names each with its reason. The build refuses one before it fetches a
source, and refuses a binary whose curl reports IDN or an LDAP protocol. The app needs
neither. Every URL it hands curl is http or https, and `App\Core\Net\AsciiHostUrl` writes a
host typed with accents in its ASCII form, through ICU, before curl sees it.

Every runtime's curl is libcurl 7.80 or later, because the app's outbound destination check runs
in `CURLOPT_PREREQFUNCTION`. A PHP built against an older libcurl sends no request at all, and
`OutboundDestinationPolicyTest` fails the suite on one. SECURITY.md "Outbound requests" has the
check.

SQLite is 3.54.1, the release `deploy/windows/sqlite/build-sqlite.ps1` builds the Windows
installer's `libsqlite3.dll` from, so the query plans the suite pins are the plans both runtimes
run. `FrankenPhpBuildRecipeTest` fails when the two pins part. static-php-cli's own SQLite is
3.45.2, so the build hands static-php-cli the recipe's archive, in a lock run as well. SQLite's
configure is autosetup since 3.48. It refuses static-php-cli's `--with-pic` and `--enable-pic`,
and builds FTS4, FTS5, R*Tree, and Geopoly only on request, so the build patches the library's
build step to drop the two flags and ask for the four features. The search index needs FTS5, and
the index of the file names its trigram tokenizer, which FTS5 always builds since SQLite 3.34 and
which no compile option names.
The step builds and installs only the library, because SQLite's `sqlite3` shell does not link
with the libraries static-php-cli passes, and the runtime does not carry it.
The build refuses a binary whose `SQLite3` or PDO reports another SQLite, or whose SQLite lacks
one of those features. Its probe makes a trigram FTS5 table through `SQLite3` and through PDO, as
the Windows library's probe does, and refuses a binary where either fails, so a runtime without the
tokenizer stops the build rather than the first start of the schema step that makes the index.

Both architectures' runtimes carry this SQLite, and so does the macOS one built here, which the Mac
app and the Homebrew formula ship, so every runtime Tabularr ships runs SQLite 3.54.1. FrankenPHP's
own macOS release carries SQLite 3.45.2, and Tabularr ships none of its releases. A checkout
started with another PHP runs that PHP's SQLite, which can be older, as Ubuntu 24.04's 3.45 is, so
a query that plans worse before 3.53 keeps a form that holds there too, as the task monitor's files
page and the orphan sweep do.

Two builds of one recipe give the same bytes. The build sets `SOURCE_DATE_EPOCH` to the
FrankenPHP commit's time, `PHP_UNAME` to `Linux`, Go's `-trimpath`, and the FrankenPHP module's
version for xcaddy, which otherwise labels it with the newest release on the Go proxy. ICU and
the C++ runtime link statically, as in upstream's release.

#### The sources a release publishes

The runtime links two LGPL libraries into one static file: GNU libiconv with libcharset, which
PHP's iconv extension, libxml2, and XZ Utils link, and PHP's own libmbfl inside mbstring. The
iconv extension keeps GNU libiconv rather than glibc's iconv, because `TitleNormalizer`'s
`ASCII//TRANSLIT` gives GNU libiconv's transliteration on Linux and Windows alike. The LGPL
lets whoever receives the binary build it again with a changed library, so every build also
writes `deploy/linux/dist/frankenphp-linux-<arch>-sources.tar`, about 248 MB, and keeps the
binary only while that tar is there. Each architecture's tar holds the same library archives and
its own Go toolchain. It holds:

- every library archive exactly as fetched, the Go toolchain for that architecture among them;
- libaom, static-php-cli, and FrankenPHP as `git archive` tarballs of their pinned commits;
- the recipe, `composer.json`, `build-frankenphp.sh`, `frankenphp-build.php`, and the PHP patch;
- `SOURCES.json`, naming each source's version, URL, SHA-256, or commit, and the builder image.

The tar is sorted, owned by root, and dated by `SOURCE_DATE_EPOCH`, so two builds give the same
bytes and its checksum belongs in the release notes beside the binary's. A release uploads the
x86_64 tar next to the `.deb`, the `.rpm`, and the Arch package, and the aarch64 tar next to the
arm64 image, and `THIRD-PARTY-NOTICES.txt` says where they are.
`tools/prepare-release.php` refuses a release without both, and a tar of another recipe. To build with a changed library, unpack the tar, point that library's `url` in the
recipe at the changed archive with a `file://` URL and its `sha256`, and run
`build-frankenphp.sh`. The Go modules come from the Go proxy by `go.sum`, and static-php-cli's
own PHP packages from its `composer.lock`, so a rebuild needs the network for those.

`--lock` lets static-php-cli resolve the sources, builds with them, and writes
`sources.lock.json` for a reviewed recipe change. Each archive is named by a URL proved to serve
the same bytes, and GNU sources carry a mirror. The Go toolchain is written for the lock
machine's platform only, so a change of Go runs `--lock` on both architectures and joins the two
`platforms` entries. static-php-cli always takes the newest Go, and
`FrankenPhpBuildRecipeTest` fails when the two entries name different versions. `--test` adds
the recipe's `test_extensions`, which PHPUnit needs, and writes `frankenphp-linux-<arch>-test`
for running the suite on the runtime. No package takes it.

Measured against upstream's `frankenphp-linux-x86_64-gnu` on one machine, 2026-11-12:

| Measure | Upstream | Trimmed |
|---|---|---|
| Runtime file | 181.8 MB, plus 0.2 MB of `ffi.so` | 142.6 MB |
| `.deb` | 65.7 MB | 56.1 MB |
| `.deb` installed | 262.4 MB | 222.9 MB |
| amd64 image, saved | 1,366 MB | 952 MB |
| Bare `php-cli` start, median of 40 | 53 to 59 ms | 37 ms |
| Its RssAnon and RssFile | 27.9 MB and 64.0 MB | 23.3 MB and 55.5 MB |
| 48 busy `php-cli` processes, RssAnon summed | 1,356 MB | 1,139 MB |
| The same 48, PSS summed | 1,427 MB | 1,201 MB |
| Bare start beside them, median | 206 to 209 ms | 157 to 184 ms |
| Web server after a scan, PSS | 158.9 MB | 149.4 MB |
| Background runner after a scan, PSS | 96.4 MB | 90.3 MB |

The start and busy rows ran in WSL on a 16-core Ryzen. The scan rows ran on a Debian 13 guest
that scanned 531 files, installed `master`'s package between two runs of this one, which
agreed within 0.5 MB.

A move to a newer FrankenPHP or PHP changes the versions and commits in the recipe, runs
`--lock`, and moves both Linux pins in `deploy/frankenphp.json` to the new binaries' checksums.

`ext-gd` is a `suggest`. `ChatPoster` uses it to shrink a poster that passes a chat service's
size limit, and without it such a poster is left off the message.

The Windows zip builds 31 extensions into `php8ts.dll` and keeps the rest as `ext\php_*.dll`
files that a php.ini loads, and the installer adds four things the zip lacks.

| File | Why |
|---|---|
| `php.ini` rendered from `deploy/php.windows.ini` by `deploy/render-php-ini.ps1` | It loads the extensions from `extension_dir = "ext"`, which PHP finds beside the running exe, because PHP opens an absolute extension folder in the ANSI code page and finds none in a program folder named with letters outside it. It turns off PHP's URL reads and OPcache's docblocks, and points `curl.cainfo` and `openssl.cafile` at the CA bundle. `PHPRC` names it for the server and for every CLI child. Every server start renders it again with a new `opcache.cache_id`, so no two servers share an OPcache segment, and the supervisor log names it as `OPcache segment: <id>`. Before it writes the file, the renderer checks that every extension file the template loads is in the bundle's `ext` folder, and when one is missing the supervisor refuses the start and Setup stops, each with a sentence that names the missing file and says how to put it back. |
| `cacert.pem` | The runtime ships no CA store, so without it every outbound HTTPS request fails certificate validation. [The certificate list](#the-certificate-list) says which list it is. |
| The `Microsoft.VC14x.CRT\x64` folder | `frankenphp.exe` imports the Visual C++ runtime, which a clean Windows lacks. A missing DLL kills the process with `0xC0000135` before any app code runs. The build takes the folder whose `vcruntime140.dll` is newest, and refuses one older than the toolset that linked any file of the bundle, which it reads from each file's PE header, because Microsoft supports a C++ runtime only at that toolset's version or a later one. PHP 8.6 in FrankenPHP 1.14's zip is linked by the 14.52 toolset of Visual Studio 2026, so the build host needs the Visual Studio 2026 Build Tools with the C++ workload, or `-VcRedistDir` naming the folder of a newer redistributable. |
| `libsqlite3.dll` rebuilt by `deploy/windows/sqlite/build-sqlite.ps1` | The bundle's DLL is built with `/Qspectre`, and every query runs about 1.45 times slower on it. |

`libwatcher-c.dll` ships whether or not `server.worker_watch` is on, because it is a load-time
import of `frankenphp.exe`. Antivirus heuristics flag it and `frankenphp.exe`, and the build
refuses to proceed without it.

The installer ships only the `php_*.dll` files `deploy/php.windows.ini` loads, and removes the
rest with the seven libraries only they import: `libpq.dll`, `libenchant2.dll`, the three GLib
DLLs, `libsasl.dll`, and `libsodium.dll`. It then renders the ini for the staged runtime and runs
`check-runtime-extensions.php --with-suggested=ffi,gd` on it, which fails the build when a kept
extension does not load. The trim takes 18.7 MB off the install folder, 28 extension files of
15.5 MB and seven libraries of 3.2 MB, and the installer shrinks from 59.8 MB to 57.0 MB.

### The macOS build

`deploy/macos/build-frankenphp.sh` builds the macOS runtime from the Linux recipe, on a Mac with Apple
silicon, as "The macOS and arm64 runtimes" below says. FrankenPHP's macOS release links JBIG-KIT, which is GPL, beside PHP, whose license the GPL
does not go with, and ImageMagick brought it in. This runtime has neither, and no package ships
FrankenPHP's macOS release.

| Part | What it is |
|---|---|
| `deploy/macos/frankenphp-build.json` | What differs from `deploy/linux/frankenphp-build.json`: the libraries it builds and refuses, the darwin-arm64 Go of the same release, macOS 15.0, and the lists the check reads |
| `deploy/linux/frankenphp-build.php` | The driver of all three runtimes. `plan --platform=macos-aarch64` prepares the build on Linux and stops before it |
| `deploy/macos/check-runtime.php` | Refuses any other file. It reads the Mach-O file, so it runs on every system |
| `deploy/macos/pin-runtime.py` | Puts the built file into the pin |

| The same as on Linux | Other than on Linux |
|---|---|
| FrankenPHP, PHP, SQLite, Caddy, Mercure, xcaddy, Go's release, the build tags, the extensions, and each library and its version | Apple's clang and linker in place of the builder image, so the compiler is the Mac's |
| The three patches of static-php-cli: the FrankenPHP module's version, SQLite's configure, and xcaddy's version | No patch of `proc_open()`. macOS has `posix_spawn_file_actions_addchdir_np()` since 10.15, and PHP picks it by the deployment target |
| `SOURCE_DATE_EPOCH`, `-trimpath`, and a fixed `PHP_UNAME` | No link to Apple's Kerberos framework, because curl is built without Kerberos on both, which keeps krb5 out of the Linux runtime too |

The stated minimum is the deployment target of every file. A newer SDK also links functions that macOS
lacks, so the driver compiles with `-Werror=unguarded-availability-new`, which also answers CMake's
questions, and turns `strchrnul`, `secure_getenv`, `memset_explicit`, and
`posix_spawn_file_actions_addchdir` off in every configure. `PKG_CONFIG_LIBDIR` and static-php-cli's CMake settings keep Homebrew's libraries out, and the
check refuses any library outside macOS's own.

The check refuses a runtime with a GPL library or an LGPL one the recipe does not name, without an
extension `composer.json` asks for or with another, of another macOS, with another FrankenPHP, PHP, build
tag, or Mercure, or with a Go module the notices do not list. The driver also stops when static-php-cli
made a library `archives` does not name, which is how a new GPL library is caught before its symbols are
known. `stage-payload.sh` runs the check again before it packs the tarball. FrankenPHP's release does not
pass it, for JBIG-KIT among other reasons.

A build needs Apple's command line tools or Xcode, Homebrew with the packages the script names, and 20 GB
of free disk. The script names what is missing, and static-php-cli takes Homebrew's pkgconf as its
pkg-config. The pinned runtime was built on macOS 27.3 with Xcode's tools, Apple clang 21.0.0, on a
10-core M2 Pro, in about 7 minutes. With the static-php-cli commit the 1.13 runtime pinned, those tools failed to link curl,
because their `ranlib` emptied an archive that held another archive and still succeeded. With the commit
the recipe pins now, the same tools build the runtime and the check passes. Built with the SDK of
macOS 27, curl calls `pipe2` only on a macOS that has it, which is why `weak_imports` names it.

`--twice` builds a second time from nothing and compares the bytes. The work folder's path is fixed,
because it is compiled in, Go derives the file's UUID from its build ID, and `ar` stamps no time. The
compiler is not pinned, so another Mac can give other bytes: two builds on macOS 15.6, with the command
line tools and SDK 15.5, give the same bytes as each other and other bytes than the pin, measured on
2026-12-04. The `.toolchain.txt` beside the runtime names the Mac, its tools, and the version of the
macOS SDK, which `xcrun` gives when it is asked for the macOS SDK by name, and the SDK's
`SDKSettings.json` gives when it does not. Were two builds on one Mac to differ in their UUID and
signature alone, the pin would rest on the one built file: its SHA-256, the recipe's, the
`.toolchain.txt` beside it, and the comparison, which shows every section to be the same. Were they to
differ anywhere else, the script stops, and nothing is pinned.

`python deploy/macos/pin-runtime.py deploy/macos/dist/frankenphp-mac-arm64` makes the pin, and the rest
follows it.

| What reads the pin | What it does with it |
|---|---|
| `fetch-runtime.sh` | takes `deploy/macos/dist`, then the release, and never upstream |
| `THIRD-PARTY-NOTICES.txt` | has a section of the macOS runtime, and `deploy/notices/build.py` refuses a pin that names FrankenPHP's own macOS release, which no package ships |
| The sources archives | `frankenphp-mac-arm64-sources.tar` is the macOS runtime's, as the build writes it. `frankenphp-<version>-windows-sources.tar` is the Windows one's |
| `tools/prepare-release.php` | wants all three files, and publishes the runtime as `frankenphp-<version>-tabularr-mac-arm64` |

The Windows runtime's archive holds 9 sources: FrankenPHP, PHP, and the seven of `winlibs`. The macOS
build's own archive holds its 26 sources, libiconv and PHP among them, with FrankenPHP, StaticPHP, the
recipe, and the scripts.

A changed runtime gives an ad-hoc server bundle a new signature, so macOS asks again for the folders
allowed to a Tabularr that carries no Developer ID, such as a Mac app built without it. `MacosPayloadTest`
holds the SHA-256 for that reason, and `pin-runtime.py` moves it.

### The macOS and arm64 runtimes

The macOS runtime needs a Mac with Apple silicon, and the aarch64 runtime an arm64 Linux, which such
a Mac runs in a virtual machine. The project's own Mac builds both, or GitHub's runners build them
from the public repository with `.github/workflows/runtimes.yml`. Either way, a file is checked
before anything uses it.

| Where it is built | What is checked before a file is used |
|---|---|
| The project's Mac | two builds of each runtime from nothing gave the same bytes, and the SHA-256 of every file, read on the Mac and again on the build rig after the copy, is the same |
| GitHub's runners | the file's build attestation, which the build rig checks with Sigstore |

On the project's Mac, with Apple's command line tools and Homebrew:

| Step | Command | Makes |
|---|---|---|
| The macOS runtime | `deploy/macos/build-frankenphp.sh --twice`, then `.github/ci/runtime-checks.sh deploy/macos/dist/frankenphp-mac-arm64 <log>` | `frankenphp-mac-arm64` and the files "The macOS build" names |
| An arm64 Linux | `limactl create --name=tabularr-arm64 --mount-none template:debian-13` and `limactl start tabularr-arm64`, with Lima from Homebrew, then `apt-get install podman binutils` in it as root | a Debian 13 virtual machine with a disk of its own and no folder shared from macOS |
| The aarch64 runtime | the checkout copied onto that disk, then `deploy/linux/build-frankenphp.sh --output <out> --work <work>` as root twice, each with a work folder of its own, `cmp` of the two runtimes and of the two sources tars, and `.github/ci/runtime-checks.sh` on the runtime | `frankenphp-linux-aarch64` and its sources tar |
| The window and the launcher | `.github/ci/runtime-build.sh macos-window <out>`, with rustup's cargo | `TabularrShell` and `launcher/Tabularr`, and the window's test log |

The work folders stay on the virtual machine's own disk, because a work folder shared from macOS
loses part of what `configure` appends to its test files, and xz's `configure` then stops with
"CFLAGS contains something that makes -Werror complain". On an M2 Pro with 10 cores, the two macOS
builds took 14 minutes and the two aarch64 builds 14 minutes as well. The files then come to the build rig, where
their SHA-256 is compared with the Mac's, `deploy/macos/check-runtime.php` reads the macOS runtime
again, and `python deploy/macos/pin-runtime.py deploy/macos/dist/frankenphp-mac-arm64` pins it. The
aarch64 runtime's SHA-256 goes into `linux-aarch64` in `deploy/frankenphp.json`, and the runtime
and its sources tar into `deploy/linux/dist`.

GitHub's runners build the same files. The Linux job of `runtimes.yml` runs
`deploy/linux/build-frankenphp.sh` on `ubuntu-24.04-arm`, and its macOS job runs on `macos-26`, an
Apple silicon runner, and builds the window and the launcher, then the macOS runtime. GitHub's
standard runners are free for a public repository, as GitHub's "GitHub-hosted runners reference"
says, and the macOS one has 3 cores and 7 GB, so a build there takes longer than on the project's
Mac.

| What | How |
|---|---|
| The commit it builds | the one the run starts on: the branch picked under Run workflow, or a pushed release tag `v*`. A release's commit is on GitHub before its build there |
| What it may write | `id-token` and `attestations`, for the attestation, in its `attest` job alone, which runs no command and no code of the build, only `actions/download-artifact` and `actions/attest-build-provenance`. The two build jobs only read, so no build step, third-party build script, or source it downloads can ask for the run's token. It holds no secret: the provider keys and the signing identity never reach it |
| The checks on the runner | `deploy/macos/check-runtime.php`, which the build runs, then `.github/ci/runtime-checks.sh` on each runtime: the six build gates a runtime runs alone, the Mercure hub that `bin/render-caddyfile.php` renders and `frankenphp validate` reads, and `tools/runtime-reach.php`. The window's own `cargo test` runs too, and each file's lowest macOS is read |
| What it uploads | two artifacts, `linux-aarch64` and `macos`, each with its check logs, kept 5 days |
| The attestation | the `attest` job downloads the artifact of each build job that passed, and `actions/attest-build-provenance` signs every runtime, sources tar, window, and launcher in it with the run's identity through Sigstore. A build job that failed still uploads its logs, and nothing it made is attested |

Nothing a run made is used before its attestation is checked on the build rig, as a re-pin checks
upstream's asset: fetch the bundle from
`https://api.github.com/repos/tabularr/tabularr/attestations/sha256:<digest>`, save its
`attestations[0].bundle`, and run `sigstore verify github --bundle <bundle> --repository tabularr/tabularr
--cert-identity https://github.com/tabularr/tabularr/.github/workflows/runtimes.yml@<ref> <file>`, where
`<ref>` is `refs/heads/<branch>` for a run started by the button and `refs/tags/<tag>` for one a tag started.

A change of the recipe, `composer.json`, a build script, or a PHP patch changes each runtime's
`.inputs`, so all three runtimes are built again from it. It lands with the aarch64 and macOS pins
built from it, or with them at `pending` until a Mac builds them.

### The Windows and macOS runtime files

A release publishes the two runtimes a build cannot make on every system, so anyone can build its tag.
Upstream replaces its own files. They are for people who build the packages, so the download page and the
update feed name none of them.

| File of the release | Holds |
|---|---|
| `frankenphp-<version>-windows-x86_64.zip` | The zip the Windows installer is built from |
| `frankenphp-<version>-tabularr-mac-arm64` | The macOS runtime this project builds, which the macOS tarball is built from |
| `frankenphp-<version>-windows-sources.tar` | The sources the Windows zip's licenses ask for, about 92 MB |
| `frankenphp-mac-arm64-sources.tar` | Every source of the macOS runtime, with its recipe, about 232 MB |
| `THIRD-PARTY-NOTICES.txt` | The license texts, as the tagged commit has them |

The names are `published_as` and `sources` in `deploy/frankenphp.json` and the one under `archive` in
`deploy/notices/runtime-sources.json`, beside each file's SHA-256. `SHA256SUMS` lists all of them, and
its signature covers them.

The website keeps the same two files for every pin, so every commit can be built whether or not a
release was cut, and after upstream replaced its file under the same tag. Each one is at
`https://tabularr.com/runtime/<sha256>/<file>`, under its `published_as` name in a folder named for its
SHA-256, so a rebuilt file that keeps the name of an older pin's file is kept beside it, and an older
commit still builds. `php tools/upload-website.php site` carries them, as site/README.md "Uploading the
websites" describes. The download page, the update feed, and the sitemap name none of them.

A build that is given no runtime asks four places, and takes the first file with the pinned SHA-256.

| Order | Windows | macOS |
|---|---|---|
| The kept file | `deploy\windows\installer\build-cache` | `deploy/macos/build-cache`, then `deploy/macos/dist` |
| FrankenPHP's release | the address `release` and `asset` name | not asked, because this project builds the macOS runtime |
| The website's copy | `https://tabularr.com/runtime/<sha256>/<published_as>` | the same |
| This project's release | the tag of the checkout's `AppVersion`, such as `v0.1.0-beta` | the same |

`build-installer.ps1` does this without `-FrankenPhpDir`, and `deploy/macos/fetch-runtime.sh` for
`stage-payload.sh` without `--macos-frankenphp`. `TABULARR_RUNTIME_URL` names another folder of the
website's copies for both, such as `file:///C:/runtime-copy` for a copy on the build machine. When no
place has the pinned file, the build stops and names what each address answered: another file by its
SHA-256, or the reason the download failed, such as a 404, as curl or PowerShell gave it. A build that is given
a runtime asks no address, and refuses one that is not the pinned one. Between two releases the last
address names a release that can hold an older pin, or that is not out yet, so a pin that moved since
the last release builds from the website's copy until the next one.

`tools/prepare-release.php` takes the files from the build caches and the archive from
`deploy/notices/dist` under `--from=deploy`, and refuses a release without one of them or with
another file of its name. When upstream replaced a file that the caches no longer hold, download it
from the last release that carries it and pass its folder as another `--from`.

#### What their licenses ask

| Part | License | What it asks | Where that is |
|---|---|---|---|
| FrankenPHP, Caddy, Go modules, and most C libraries | MIT, BSD, Apache-2.0, and the like | The license text and the notices | `THIRD-PARTY-NOTICES.txt`, and `readme-redist-bins.txt` inside the Windows zip |
| PHP, from 8.6 on | BSD-3-Clause | The license text and the copyright notice | `THIRD-PARTY-NOTICES.txt`, and `license.txt` inside the zip |
| cairo's arc code in PHP's GD, in every runtime | MPL-1.1, which Tabularr chooses from LGPL-2.1-only OR MPL-1.1 | The source of that file, which PHP's source holds | Each runtime's sources archive |
| PHP's libmbfl, in both runtimes | LGPL-2.1-only | The sources from the place the binary comes from | Each runtime's sources archive |
| PHP's libbcmath, in the Windows zip | LGPL-2.1-or-later | The same | The Windows runtime's sources archive |
| GNU libiconv, libintl, and QDBM in the Windows zip, libheif in its `php_gd.dll`, which the installer ships, and GLib, Enchant, and MPIR in the zip | LGPL, 2.1 or 3 or later | The same | The Windows runtime's sources archive |
| GNU libiconv in the macOS runtime | LGPL-2.1-or-later | The same | `frankenphp-mac-arm64-sources.tar` |

An address of another project meets the LGPL from version 3 on, and libmbfl has no "or later". So the
Windows runtime's archive holds the sources themselves, and no one has to answer a written offer. It
also holds PHP and FrankenPHP, which a rebuild with a changed library starts from. The libraries whose
licenses ask for no sources are not in it.

`deploy/notices/runtime-sources.json` pins each source of the Windows runtime by address and SHA-256,
and the archive by its own. `python deploy/notices/runtime-sources.py` builds the same bytes on every
machine, and refuses any others. A move of FrankenPHP or PHP, or a change of a GPL or LGPL library of
the Windows zip, lists the new sources and runs it with `--pin`. `FrankenPhpPinTest` fails until then.
The versions come from the zip's `extras/sbom/php.cdx.json`, whose libraries are the tags of
github.com/winlibs.

### Runtime updates

No release ships on a FrankenPHP or PHP version with a published fix it lacks. The pins take
upstream releases on this rule.

| Upstream release | The pins take it |
|---|---|
| A FrankenPHP patch release | promptly |
| A PHP security release of the pinned minor version | promptly, on every platform |
| A new FrankenPHP or PHP minor version | once its first patch release is out, or two weeks after its release, whichever comes first |

The Linux and macOS runtimes are built from the recipe, so they take a PHP release from php.net's
source the day it is published, the aarch64 and macOS ones on a Mac with Apple silicon. The Windows pin
takes upstream's zip, which carries the PHP for Windows that FrankenPHP's `windows.yaml` downloads
when it builds, so Windows takes a PHP security release in the first FrankenPHP release that
embeds it, or in the nightly rebuild of the newest release's zip, which upstream runs at 08:00 UTC
and which the three checks of "Re-pinning a replaced asset" admit. A FrankenPHP minor version that
also moves its assets to a new PHP minor version, as 1.14.0 moved them from 8.5 to 8.6, waits for
both.

Every production package starts with a check of the pins against upstream.

| Source | What the check reads |
|---|---|
| `https://api.github.com/repos/php/frankenphp/releases` | the newest release, its publish date, and each asset's digest, which shows whether a pinned asset was replaced |
| `https://www.php.net/releases/index.php?json&version=<minor>` | the newest PHP patch of the pinned minor version, and whether a new minor version is out |
| `https://api.github.com/repos/php/php-src/security-advisories` and the same path for `php/frankenphp` | every advisory published since the pinned versions, with the versions that fix it |

The check's record lists each advisory's reach into the app.

Every update passes two lab checks before its pins land.

| Check | How |
|---|---|
| Old against new | A lab guest installs the package on the old runtime, upgrades to the new one, and runs `verify-install` for that shape. `frankenphp version`, `build-info`, `list-modules`, the loaded PHP extensions, and the database's schema version are compared before and after. |
| The Mercure hub | `frankenphp build-info` reports Mercure 1.x, `bin/render-caddyfile.php` renders the hub block, and a signed-in page on the guest receives an update the app publishes. |

### Re-pinning a replaced asset

A pin on FrankenPHP's newest release can change any night until a newer release exists.
Upstream's `static.yaml` and `windows.yaml` workflows run on a nightly schedule, check out the
newest release tag, and upload their build over that release's assets. The pin check then
refuses the new file by name, and a fresh build host gets the pinned runtime from the website's copy,
or from a release that carries it. So the website carries a pin's files as soon as the pin lands:
`php tools/upload-website.php site runtimes` sends the Windows zip and the macOS runtime of the
checkout's pins from the build caches on the maintainer's PC, without an upload of the website, and
every upload of the website does the same. A re-pin keeps the file it replaces on the website, because
an older commit still asks for it. On
2026-10-23 the nightly runs rebuilt v1.13.2, two days after its pins were taken, and v1.13.3
came out later that day, so v1.13.2's assets no longer move.

A re-pin passes three checks before any checksum changes. A Windows one then runs
`python deploy/windows/pin-frankenphp-files.py <the zip>`, which writes the file list from the
pinned zip and refuses any other.

| Check | How |
|---|---|
| The asset carries a GitHub build attestation from repository `php/frankenphp` and its release workflow, `static.yaml` for Linux and macOS or `windows.yaml` for Windows | Fetch the Sigstore bundle from `https://api.github.com/repos/php/frankenphp/attestations/sha256:<digest>`, save its `attestations[0].bundle`, and run `sigstore verify github --bundle <bundle> --repository php/frankenphp --cert-identity https://github.com/php/frankenphp/.github/workflows/<workflow>@<ref> <file>` from sigstore-python. It checks the signature, the asset's digest, and the signer. |
| The tag is the source | A run started by the tag or by hand attests `<ref>` as `refs/tags/v<version>`. A nightly run attests `refs/heads/main` and builds the newest release, so the run's start time must fall before the next release was published. The Windows and macOS binaries also carry `vcs.revision=<commit>` in `frankenphp build-info`, which must be the tag's commit. |
| The new binary is the old one rebuilt | `frankenphp version`, `build-info`, `list-modules`, PHP's `Configure Command`, and the loaded extensions match on a lab guest. `windows.yaml` downloads the newest PHP for Windows and the newest watcher release at build time, so every file of the Windows zip is compared as well. The 2026-10-23 rebuild changed only `frankenphp.exe` and the four vcpkg DLLs, in their timestamps, debug records, and Go build ID. |

The Linux and Windows pins moved to the rebuilt v1.13.2 assets on 2026-11-12, and both pass all
three checks.

### The certificate list

The Windows package carries Mozilla's root certificates, as curl publishes them. The other packages
use their system's list, and the Mac app the one macOS keeps at `/etc/ssl/cert.pem`.

On Windows every outgoing request also trusts the authorities in the Windows certificate store,
because every cURL handle sets `CURLOPT_SSL_OPTIONS` to `CURLSSLOPT_NATIVE_CA`, which
`App\Core\Http\SystemCertificateStore` answers. An antivirus program or a company network that
inspects encrypted connections puts its own authority into that store and signs each site's
certificate with it, so without the store every feed and provider request failed on such a computer.
libcurl reads the store beside `cacert.pem`, so both lists are trusted and every certificate is still
checked. `SystemCertificateStoreTest` fails when a file in `src/` makes a cURL handle without it.

The same option carries `CURLSSLOPT_NO_PARTIALCHAIN`, because libcurl reads the store's intermediate
authorities as well as its roots and, by default, trusts a chain that ends at any certificate it was
given. Without it, a certificate that an intermediate in the store issued passed even when no store
held that intermediate's root, which Windows itself refuses as a partial chain. With it, every chain
has to end at a root, and an intermediate from the store still fills the gap in a chain a server
sends without it, as Windows uses one.

libcurl's own read of the store also takes the CA stores, where any program of the same account
can put a self-signed certificate without a question, and OpenSSL trusts such a certificate as a
root while Windows calls it UntrustedRoot. So an installed Tabularr does not let libcurl read the
store. `Write-TabularrTrustedRoots` in `deploy/render-php-ini.ps1` writes `runtime\php\trusted-roots.pem`
at every start, from the shipped `cacert.pem` and the certificates of `LocalMachine\Root`,
`LocalMachine\AuthRoot`, and `CurrentUser\Root` that Windows itself accepts as a root for server
authentication, and the ini names that file as `curl.cainfo` and `openssl.cafile`. Windows judges
each certificate with a chain check for server authentication, because that check leaves out an
expired root, a root in a Disallowed store, a root Windows distrusts through its own list of
distrusted roots, and a root whose purposes a person turned off in its properties, and the last of
these reads as an empty extended key usage list, the same as a root valid for every purpose.
When Windows' lists of trusted and distrusted roots are out of date, such a check makes Windows fetch
new ones from Windows Update, so `New-TabularrRootChain` lets each fetch take one second at most. On a
Windows 11 lab guest whose firewall dropped the request, 2026-12-19, the fetch held 2 of 8 starts for
12.3 s and failed at once with the network link down, and online it took 0.64 s and Windows then
kept the new lists, which no start fetched again.
`SystemCertificateStore` then leaves out `CURLSSLOPT_NATIVE_CA`, so the file is all a request trusts.
A start that cannot write the file names `cacert.pem` and keeps libcurl's read of the store, as a
checkout does. While the server runs, `run-app.ps1` renders the file again every 60 seconds with
`-OnlyWhenChanged`, which writes it only when its text differs, so a root added to Windows or removed
from it reaches the next request within a minute without a restart. A store that cannot be read is
left out of the file with a warning in the supervisor's log that names the store, rather than ending
the start, because the other stores and `cacert.pem` still hold the roots most requests need.
Measured on a Windows 11 lab guest with Tabularr's PHP, 2026-12-03: a certificate added to the
account's CA store was trusted before and refused after, an authority added to the machine's root
store was trusted both times, the same authority with its purposes turned off was refused both
times, and the writer took 12 to 14 ms of each start. Measured on the same guest, 2026-12-04: a
refresh with nothing changed wrote nothing, a root added to `LocalMachine\Root` was in the file after
the next refresh and a server certificate it issued passed PHP's check, and once the root was
removed the next refresh left it out and the same check failed.

A cURL handle that serves many requests, as the Mercure publisher's and the presence client's do
through `curl_reset()`, keeps the roots libcurl read for it for 24 hours by default, so each such
handle sets `CURLOPT_CA_CACHE_TIMEOUT` to `SystemCertificateStore::CA_CACHE_SECONDS`, which is the
supervisor's 60 seconds, and reads the file again as often as the supervisor writes it.
`SystemCertificateStoreTest` holds every file that calls `curl_reset()` to it. Measured on this
computer with the shipped PHP 8.6.0, libcurl 8.23.0 and OpenSSL 4.0.3, 2026-12-04, against a local
HTTPS server whose root was added to the file or removed from it: with libcurl's default, the reused
handle refused the added root while a new handle trusted it, and with 60 seconds the reused handle
trusted it 61 seconds later. A server the reused handle had already checked stayed trusted after its
root left the file for as long as libcurl could resume that TLS session, and with the session cache
turned off the handle refused it 61 seconds later.

So the Mercure publisher and the presence client also replace their handle with a new one once it
is `CA_CACHE_SECONDS` old, and a new handle makes the full handshake against the file as it is
then. A root removed from Windows therefore stops a hub within the supervisor's 60 seconds plus the
handle's 60 seconds, at the cost of one full handshake a minute, where turning the session cache
off would cost one on every publish. Measured on a Windows 11 guest with the shipped PHP 8.6.0,
libcurl 8.23.0 and OpenSSL 4.0.3, 2026-12-04, against a Mercure hub at `https://localhost:8443`
whose root was added to `LocalMachine\Root` and then removed while one publish a second went out:
the publisher before this change kept its one keep-alive TLS connection and published through it
for the whole 205 seconds that followed the removal, three times out of three, and with the change
the publisher was refused 11, 31 and 92 seconds after the removal, the last with its renewal placed
just before the supervisor's write. The hub logged every new connection as a full TLS 1.3
handshake.

That left up to about two minutes, the supervisor's interval plus the handle's, so each client also
replaces its handle before the first request after the supervisor wrote the file again, which
`SystemCertificateStore::trustedRootsStamp()` tells from the file's size and its modified and created
times, read with a `stat()` before each request. A root removed from Windows therefore stops a hub
within the supervisor's 60 seconds. Measured on a Windows 11 guest the same way on 2026-12-04, with the
removal placed just after a supervisor check that found nothing to write and the handles renewed 5
seconds before the next one, the worst case for both: the supervisor wrote the file 57.6 seconds after
the removal, the publisher with the age alone was refused 112.4 seconds after it, and the publisher
that also reads the stamp was refused 58.4 seconds after it, on its first publish after the write.

`deploy/windows/installer/cacert.json` pins the list by its date and SHA-256, and the build makes the
address `https://curl.se/ca/cacert-<date>.pem` from the date. curl.se keeps the file of every date,
back to 2016, so an old version still finds its list. The build compares the file after the download,
on every cache hit, and once more before it compiles, and a file that differs stops it. The number of
certificates is a second check.

| Who | What happens with a list older than 90 days |
|---|---|
| A build | Warns, and makes the package |
| `tools/prepare-release.php` | Asks curl.se for the dates of its lists, and refuses the release when one is newer, with how to pin it, or when curl.se does not answer |
| The installed app | Nothing. It never looks at the list's age |

curl.se publishes a list when Mozilla changes its own, and two lists have been up to 107 days apart, so
the newest list can be older than 90 days.

To pin a newer list, take the newest date of the table at https://curl.se/docs/caextract.html and
run this from the repository root. The hash it prints is the `sha256` beside that date in the table.

```bash
python deploy/windows/installer/pin-cacert.py <date>
```

It compares the list with the hash curl.se publishes for it, and writes the pin and the date in the
third-party notices. `CaListPinTest` fails when one of them moved alone. No build has to clear its
cache, because the cache names the list by its date.

## Provisioning

`bin/provision.php` is the one implementation of the install-time sequence. It seeds
`config.json` from `src/Config/.config.json.template` through `ConfigDocumentLoader`, and it
fills the two Mercure JWT keys when they are empty. `App\Config\Deployment\SecretProvisioner`
is the pure part: a document goes in, the minted key names come out, and a non-empty key is
never touched. Each key is 48 random bytes in base64.

Every shape runs the same two steps in the same order, provision and then
`render-caddyfile.php --write`.

| Shape | Where the two steps run |
|---|---|
| `.deb` | `postinst`, and again in `run-app.sh` at every start |
| `.rpm` | `%post`, and again in `run-app.sh` |
| Image | `entrypoint.sh`, before it execs the supervisor |
| Windows | `post-install.ps1` before the service or task starts, and again in `run-app.ps1` |

- Provision also deletes the live updates hub's history, `runtime/mercure-history.db`, so
  every start's hub begins with an empty one. It deletes the `caddy/mercure.db` an earlier
  version kept in Caddy's data folder too: inside the data root always, and in the server
  account's own folder outside it on the proofs docs/MERCURE_HTMX.md §8 lists.
  `App\Config\Deployment\MercureHistoryReset` does both, and docs/MERCURE_HTMX.md §8 says why
  a large history stalls the hub. A file the running server holds stays: Windows refuses
  the delete, and Linux keeps the file for that server until it stops.

- Provisioning writes `config.json` directly rather than through `ConfigJsonStore`. That
  store's obligations reach live workers, and provisioning runs only where no worker exists
  yet. It is never run against a live server, and `SecretProvisioner` fills empty secrets and
  nothing else.
- A per-install secret added later goes into `SecretProvisioner`, not into an installer.
- The keys are unique per install because the subscriber key is the hub's access gate.
  `Caddyfile.template` leaves out `anonymous`, so a shared key would let one compromised
  install read every other install's live events.
- The `Caddyfile` is rendered on the target and never committed, at
  `App\Config\AppDataRoot::caddyfilePath()`, which is `<data root>/runtime/Caddyfile` on every
  shape. The program directory is read-only at run time.
- `config.json` and the `Caddyfile` are `0640` and owned by the service account, and the data
  root is `0750`. On Windows the data root is restricted to SYSTEM and Administrators by SID,
  with the Desktop shape's user granted access on top, and an OWNER RIGHTS entry lets an owner
  only read the entries. Local users may read `runtime\startup`, which holds the startup
  problem and the `served` marker alone. Setup closes a program folder outside Program Files
  the same way before it runs anything from it. SECURITY.md "Only administrators change a
  Windows install's programs and data" covers both.
- Provisioning prints key names and never values. `TrackedFilesCarryNoSecretsTest` fails a
  tracked file that carries a key.
- When there is no `config.json` yet and the claim code was turned on, provisioning first mints
  the claim code into `<data root>/claim-code.txt`, and every run prints it until it is entered, with the command
  that prints it again. The install output and the service log carry it, the container's
  entrypoint prints it in its last lines, and the Windows installer's last page shows it. Every
  one of them says that Tabularr asks for the code when it is first opened, and the command is
  `App\Config\Deployment\ClaimCodeCommand`'s, which the claim page names too. An upgrade has a `config.json`, so it never gets one. The
  claim code is off by default, and `App\Config\Deployment\ClaimCodeSwitch` reads the variable
  `TABULARR_CLAIM_CODE` that turns it on. The `.deb`'s postinst, the `.rpm`'s scriptlet, and the
  Arch package's install script read that line from `/etc/default/tabularr` and
  `/etc/sysconfig/tabularr`, the files the unit reads its environment from, and hand it to their
  provisioning, and Windows Setup's `/CLAIMCODE` passes `-ClaimCode` to post-install.ps1, which sets
  it. Provisioning stores the switch as on whenever a code waits to be entered, so a start without the
  variable keeps the code. A value of the variable that is not empty and is none of the words 0,
  false, no, and off turns the claim code on, and provisioning names that value in its output. With it off, provisioning removes a code nobody entered. See SECURITY.md "The optional claim
  code".
- Changing the port is one edit of `server.port`. The hub is served by the same Caddy site, and
  the app publishes to it on that port, so no other key names it. Provisioning moves Tabularr
  Address and the Plex provider's address to the new port when they reached this server directly,
  which means their host names this computer and their port is the one the previous
  `runtime/Caddyfile` served, and it prints each one it moved. A reverse proxy, another computer,
  and a container keep their address, because the port there is not the server's.
  `App\Config\Deployment\OwnAddressPortProvisioner` decides it. Outside a container provisioning
  also writes `runtime/port-changed.json` with every port served before, and Settings, Status
  offers to move the webhooks Setup's Automation step added in other apps to the new port, through
  `App\Web\Setup\SetupWebhookPortMove`, which clears the record once every app answered. A
  supervisor that waits for a held port reads `server.port` again while it waits, every second in
  `run-app.ps1` and twice a second in `run-app.sh`, and starts on a new port within a second. On
  Windows, each run of Setup reads `server.port` and moves its firewall rule, named Tabularr, to
  it, in `deploy/windows/firewall-rule.ps1`, and moves the rule named Tabularr Server, which allows
  `frankenphp.exe` on that port, with it. The Tabularr Server rule is there because Windows
  Firewall asks about a program that listens with no rule naming it, and while it asks it adds
  rules that block the program on Public networks, which win over the port's rule. A rule that
  names the program on another port is enough to keep Windows from asking, measured on a Windows 11
  lab guest, so moving only the Tabularr rule by hand, as the held port's message says, keeps
  Tabularr reachable. A third rule, Tabularr PHP, blocks connections from the network to
  `php.exe`, because PHP on Windows builds a `['socket']` descriptor of `proc_open` from a socket
  that listens on every address for a moment, so Windows asked about `php.exe` during the first
  scan. `php.exe` takes no connection from the network, and the socket pair connects over
  loopback, which Windows Firewall does not filter, so a Block rule keeps Windows from asking and
  stops nothing, measured on the same guest. Before it adds or moves them, Setup removes every
  other inbound rule whose program is the `frankenphp.exe` it installs, whatever the rule's name
  or action, so the Block rules Windows added while it asked about an earlier install no longer
  win. It removes every other inbound rule for the `php.exe` it installs as well, except Tabularr
  PHP, because Windows added rules named CLI for it during the first scan of an install from
  before that rule, and they would stay. The uninstaller, through
  `deploy/windows/remove-firewall-rules.ps1`, removes Setup's three rules by name and every inbound
  rule for that `frankenphp.exe` or that `php.exe`. A rule is matched by its program and never by
  its name, so no rule of another program and no rule that names no program goes.
- On a Desktop Server, the Windows Desktop shape or the Mac app, a new install answers this
  computer alone, because the config.json template carries `server.listen` at `this_computer`,
  and the render then binds the loopback addresses. Provisioning never writes the key. See
  SECURITY.md "Who can connect".

## Supervision

A supervisor sits between the service manager and FrankenPHP, because PHP runs inside the
server process and cannot stop it. The app writes `<data root>/runtime/power-intent`, and
`run-app.sh` or `run-app.ps1` reads it, drains the server, and then restarts it or exits.

| Rule | Why |
|---|---|
| The supervisor exports `APP_LIFECYCLE_SUPERVISED`, and no unit sets it | A unit that sets it advertises supervision that may not exist. |
| No unit sets `MERCURE_*` | `config.json` owns the keys, and an environment value is a second owner that drifts from the render. |
| systemd uses `Type=exec` | A FrankenPHP that holds the notification socket sends `STOPPING=1` when an in-app restart stops it, and systemd reads that as the unit stopping and kills the cgroup at `TimeoutStopSec`. `Type=notify` would also hold `systemctl start` and the boot until a held port is free. |
| systemd uses `NotifyAccess=all`, and `run-app.sh` unsets `NOTIFY_SOCKET` | A child of `run-app.sh` sends the unit's `Status:` line, and nothing else it starts gets the socket. See [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md). |
| systemd makes `/run/tabularr`, at 0755 and preserved | `run-app.sh` leaves the reason a start is not done there for the window, whose account cannot open the data root. [DESKTOP.md](DESKTOP.md) "Linux" says what may go in it. |
| systemd and the quadlet use `Restart=on-failure` | A crash is a non-zero exit and comes back. A shutdown intent exits 0 and stays down. |
| systemd uses `OOMPolicy=continue`, from the drop-in `tabularr.service.d/oom-policy.conf` | systemd's default stops the whole service when the kernel ends one of its processes for memory, such as a media tool a task runs. The line is a drop-in, because systemd 239 on Rocky 8 does not know it and warns on every reload, so the .rpm's `%post` writes it only where systemd is 243 or newer, and the .deb and the Arch package install it as a file. |
| `RestartPreventExitStatus=69 78` | 69 is the supervisor giving up after repeated failed starts, and 78 is a refused start. Both stay down. |
| The macOS agent sets `APP_LIFECYCLE_STAY_DOWN_EXIT=0` | launchd has no `RestartPreventExitStatus=`, so `run-app.sh` ends a give-up and a refusal with 0, which `KeepAlive` with `SuccessfulExit` false leaves down. |
| `run-app.sh` unloads the macOS agent before it stays down | launchd keeps a stopped job loaded, and `launchctl bootstrap`, which `brew services start` runs, fails with status 5 while it does. The unload frees the label at once. |
| The macOS agent uses `ExitTimeOut` 45 | The same patience as `TimeoutStopSec=45s`, for the same drain. |
| On a Mac, `run-app.sh` runs `frankenphp` from a bundle it builds at `runtime/frankenphp/<key>.noindex/Tabularr.app` in the data root | macOS names a bare binary by its file name in every privacy prompt and ties a folder answer to its path, which carries the version in the Cellar and the build in the Mac app's copy. The bundle's `Info.plist`, from `deploy/macos/server-bundle`, names Tabularr with the app's icon under `com.tabularr.tabularr.server`, and carries no version. A release ships the bundle signed with the Developer ID, in the Mac app and in the Homebrew tarball, and `run-app.sh` copies it as it is under a `signed-` key, which keys every answer to the Team ID. A program folder without one gets a bundle signed ad hoc, which gives the same code hash for the same inputs, and `<key>` is a checksum of them, so an upgrade with the same FrankenPHP keeps every answer. A bundle is never changed once built: it is assembled under a name of its own and renamed to its key, because macOS kills a process whose code file changes under it. A start removes every other key except one a running process uses, and rebuilds its own key's folder when it holds no executable. A failed build logs why and runs the bundled `frankenphp`. The executable keeps the name `frankenphp`, which `PhpCliCommand`, `lsof`, and `pgrep` recognize. Each start registers the bundle with LaunchServices and forgets the ones it removes, because `tccutil reset`, the removal guides' step that forgets the folder answers, answers `No such bundle identifier` for a bundle nothing registered, measured on macOS 27. The folder's name ends in `.noindex`, which Spotlight skips, so its answer to "Tabularr" is the app rather than a bundle that shows nothing when opened. A new FrankenPHP, any change to the bundle's `Info.plist`, and a new `desktop/icons/icon.icns` each give an ad-hoc bundle a new signature, and macOS asks again for each protected place, so `MacosPayloadTest` pins all three. |
| `run-app.sh` hands over to the new version when the opt link moves | `brew upgrade` repoints the link and deletes the old folder without restarting the agent, and the old server then answers 404. The supervisor stops the server, then every other process in its process group, which on a Mac holds the background runner and the watchers, and every task worker that runs a script from its program folder, each with its own process group. Then it runs the new `run-app.sh` in the same process, so launchd keeps the job. A launchd stop ends the job's group, but the handover does not, and launchd never reaches a task worker's group, so `run-app.sh` also stops the task workers at a launchd stop and a shutdown. A link that stays missing for 30 s is an uninstall: the server stays down and the supervisor removes the agents that name the folder, because `brew uninstall` leaves the plist and launchd retried the missing program every 10 s from the next sign-in. |
| The macOS agent starts through `deploy/macos/Tabularr` | macOS names a launch agent by its first program's file name in Login Items and its background activity notice. The launcher runs `run-app.sh` under the path it was started by. In the Mac app it is `deploy/macos/launcher.c`, compiled, because macOS honors the agent's `AssociatedBundleIdentifiers` only for a Mach-O program with the app's Team ID, and then shows the app's name and icon. For a script it logs that the key is ignored, and for a team-signed program without the key it shows the developer's name. The compiled launcher starts `run-app.sh` as a child that disclaims the launcher's responsibility and leads its own process group, passes every stop signal on, and ends as the child ended. A SIGKILL ends the launcher alone, so `run-app.sh` notes the launcher as launchd's pid for the agent when it starts and stops as on a stop signal once that process is gone, because launchd starts the agent again and two servers otherwise ran, measured on macOS 27. It watches the launcher while the server runs, while it waits for a held port, and while it waits before a new start, each in naps of half a second, because a supervisor left waiting beside the new one took the port from it once the port was free. macOS asks for a protected folder on behalf of a process's responsible program, so a launcher that ran `run-app.sh` in its own process, as the script does, sent every answer to the launcher's path, which changes with every build, measured on macOS 27. The Homebrew formula keeps the shell launcher and leaves the key out. |
| A Mac app's server copy stays down once its app is in the Trash or deleted | The agent starts at every sign-in whether or not the app is installed. `tabularr-agent.sh` records the app's folder and inode in the copy's `app-location`. `run-app.sh` follows a renamed or moved app through `/.vol`, and a deleted one to another copy of the same build that Spotlight knows outside `/Volumes`, a translocated copy, and any Trash. An app in the Trash is never followed, because the drag is the removal and another copy may be installed. It starts whenever it cannot tell, and otherwise removes the agents that name the copy or the app, then the copy itself, which the app makes again when it opens. |
| `TimeoutStopSec=45s`, `stop_grace_period: 45s` | The supervisor waits `APP_LIFECYCLE_STOP_TIMEOUT`, 30 s by default, for a polite drain, and the manager's patience has to exceed it. Docker's default of 10 s kills a draining container. |
| The image runs tini as PID 1 | It forwards signals and reaps the detached workers the app spawns. |

The compose file uses `restart: unless-stopped`, which brings an exited container back. A
deliberate shutdown therefore has to outlive the process that obeyed it. `run-app.sh` writes
`<data root>/runtime/shutdown-intent`, and with `TABULARR_STAY_DOWN` set the entrypoint
consumes it once and parks with the port closed.

Windows has no polite stop for a service child, so `run-app.ps1` drains through Caddy's admin
endpoint, `POST 127.0.0.1:<admin port>/stop`, and falls back to `taskkill /T /F`. A service stop from
the Service Control Manager is a hard stop. The in-app buttons are the graceful path. The
supervisor also clears an orphaned server and the app's detached children on start, because
Windows has no cgroup to take them down with the service.

## Install-time reports

`bin/check-port.php` is the one place that decides whether a port is held. It enumerates
listeners rather than binding, because PHP sets `SO_REUSEADDR` and on Windows a bind succeeds
against a live listener. Windows reads `GetExtendedTcpTable` over FFI, and `netstat -q -ano`
where FFI is not loaded, such as a bare bundle before its php.ini exists. A port iphlpapi
finds free costs two `netstat -q` reads as well, one for IPv4 and one for IPv6, because only
`netstat` lists a socket bound to the port and not listening, which blocks the bind too. Linux reads
`ss -Hltnp`. Exit 3 means held, exit 0 means clear, and exit 2 means the table could not be
read, which it reports without calling the port free. A table that cannot be read is asked
again until `--wait-seconds` runs out, because `netstat` misreads a table that changes while
it reads it. Each caller decides what a held port means, and every one logs exit 2 as a check
that could not complete and carries on.

| Caller | On exit 3 | Why |
|---|---|---|
| `post-install.ps1` | The install finishes, writes `startup-issue.txt`, and exits 3 | The installer has already removed the old supervisor, so stopping leaves nothing to start the app. The scripts that register the service and the task check no port, because the supervisor waits for it. The wizard shows a dialog that names the program holding the port and offers to move Tabularr to a free port, and a silent setup exits 12. `deploy/windows/README.md` "Port conflicts" describes the dialog. |
| The `.deb`'s `postinst` and the `.rpm`'s `%post`, cold start only | The service is started, and the package stays configured | `run-app.sh` waits for the port and starts the server within a second of it being free. A service left stopped would need a person after the port was free. A failed `postinst` blocks every later apt operation on the host. On an upgrade the holder is the app itself. |
| The Arch package's `post_install` | The report is printed and nothing else changes | The package starts no service. |
| `run-app.ps1` | No server is launched until the port is free, and no failure is counted | Another account can hold the port for as long as it likes, as for `run-app.sh` below. Nothing is launched to fail either, because Windows lets the server bind every address beside another account's 127.0.0.1 or `[::1]` listener. It runs the check only when the listener table shows the web port taken, or after a launch that failed to start, because the `netstat -q` read lists every socket on the machine and takes seconds a port on a busy one. While it waits it reads the listener table every half second and runs the whole check every 30 s. PROCESS_LIFECYCLE.md "`deploy/run-app.ps1`" has the rest. |
| `run-app.sh`, after a start that failed | No server is launched until the port is free, and the failure is not counted | Another account can hold the port for as long as it likes, so giving up would leave the Server stopped once it let go. The report goes to the journal and `app.log` once and to `startup-issue.txt`, and the check looks again for 30 s at a time, which ends within a second of the port freeing. PROCESS_LIFECYCLE.md "A server that keeps failing to start" has the rest. |
| The image | Not checked | The container's port is namespaced, and Docker refuses a published-port clash itself. |

`bin/install-summary.php` is the closing report. It reads `server.port`, and prints where the
app opens, the data folder, and last the claim code of an install nobody has claimed with the
command that prints it again, which only an install whose claim code was turned on has. A database or log folder that the settings moved gets a row of its
own. The claim rows are last because what a package manager prints after the report, such as
needrestart's summary, pushes the report's top off the screen first.

The notes in parentheses, after the first network address, the data folder, the address to try,
and the claim code, line up in one column three spaces after the longest value that has one, when
every noted line then stays within 76 characters. When one would not, each note stays three spaces
after its own value, because a longer line wraps behind dnf 5's four characters and reads as a line
of its own. `App\Config\Deployment\InstallReportNotes` places them. The data folder's note says
"(settings, data, and logs)" and the claim code's "(the first page asks for it)", which are short
enough to line up beside an address as long as 192.168.1.254, the longest that most home networks
give, because the column then falls at character 48 and both notes end within 76. An address such as
192.168.100.123 is longer, so its report keeps each note three spaces after its own value.

The package's script says with `--state` what it knows about the service.

| `--state` | The report says |
|---|---|
| `running`, the default | The app answers, or it waits for a held port, or it has not answered yet |
| `failed` | It could not start, with the journal command to read why and the one that starts it |
| `turned-off` | It was left stopped because its service is turned off |
| `stopped` | It was left stopped, as it was before. The `.deb`'s `preinst` notes in `/run/tabularr-was-stopped` that the service was stopped and still turned on, because its `postinst` starts a service that does not run |
| `no-systemd` | It was not started, because the system does not run systemd |
| `not-set-up` | A step of the setup failed, for the reason printed above |
| `new` | The command that starts it, which an Arch install leaves to the user |

Only `running` asks the server. It wants `/api/health` to name Tabularr, because another program
can hold the port and answer HTTP. `--startup-issue` names the file in which `run-app.sh` says that
it waits for a held port. Exit 4 is a server that has not answered, and the callers print what the
report says and ignore its status. The answer's `status` is "running" while the server updates its
database, which the start of an update begins by itself, and the report then adds to its opening
sentence that the database is being updated and that the address shows the progress until it is done.

Every line fits 80 columns behind the four characters dnf 5 puts before each, so the report is 74
columns wide. The opening sentence, such as "Tabularr ... is installed and running.", starts two
spaces in, and the rows below it start four spaces in. A sentence that belongs to the rows, which
is the firewall note below, starts in the rows' column and wraps so that it ends within the 74
columns of the rules, and the commands it introduces start two spaces further in than it.
`App\Config\Deployment\InstallReportLayout` holds these columns.

When firewalld or ufw is running and turns that port away, it says other computers cannot reach the
app yet and prints the commands that open the configured port, which
`App\Core\Diagnostics\HostFirewall` reads from `firewall-cmd` or `ufw status verbose`. It says so
of other computers only when no rule lets one in on any interface. A server often denies its own
network and lets a VPN's computers in, so where a rule or another interface's zone may let someone
in, the note names the networks that are turned away, as in "Computers of the network
192.168.1.0/24 cannot reach it", and says that computers of other networks may reach it. A wrong
note costs more than a missing one, so the check says nothing about a firewall, zone, service, or
ufw profile it cannot read, or a firewalld zone bound to source addresses. When the report prints
an address the rules let computers in at, such as a VPN's, beside one they do not, the note names
the network of the other alone. A printed command never lets in a computer that a rule turns away.
The ufw command, `sudo ufw allow`, appends its rule after every other, so a ban of one address or
network, such as fail2ban's `ufw prepend reject from <ip>`, stays in force. A ufw deny whose source
holds the whole network of the printed address, `Anywhere` or the local network, is named in the
note with no command, because only overriding it would open the port. It also says nothing where
rules it does not read share the firewall's chain: firewalld's iptables backend, and a ufw host
whose iptables INPUT chain, or a chain it reaches outside ufw's own, may accept the port.
firewalld's nftables backend keeps its rules in its own table, and an accept elsewhere, in a direct
rule or a user's own nftables table, never overrides its reject, so those leave the note standing.
A firewalld rule that rejects or forwards the port also keeps it quiet, because the port the
commands add comes after that rule. It runs within a 20-second budget, so a firewalld that never
answers adds at most 21 seconds to an install. The firewalld commands add the port at runtime and
with `--permanent`, because `--reload` drops every runtime-only rule and zone binding. No package
opens the port, and none ships a firewalld service file, because the port is a setting and a
service file would open 7676 alone. Its journal lines carry `sudo`, because `journalctl -u` shows
nothing to an account outside `wheel`, `adm`, and `systemd-journal`, which is every account on
openSUSE. `bin/tool-report.php` adds the media tools that did not arrive, with `bzip2`, which the
speech language model needs, and Tesseract, which reads image-based subtitles as text. Its lines
are `PackageToolReport`'s, which Settings → Media Tools shares. Where its commands add a repository
whose key `dnf` asks about, the report gives each key's fingerprint from
`HostPackageManager::keyFingerprints()`, which pins those of EPEL, RPM Fusion, and MKVToolNix for
each version, so a person accepts a key only when it is the pinned one. The `.deb` books both
through a `triggered` call on the `tabularr-installed` trigger, declared `interest-noawait`,
because `configure` runs mid-transaction and apt's later `Setting up` lines scroll the report away.
dpkg processes pending triggers in the order they were activated, so a package configured after
this one can print 16 to 50 lines after that call. When `dpkg-query` shows another package with
triggers pending, the call therefore prints nothing and activates a second trigger,
`tabularr-report-last`, which puts the package at the end of dpkg's queue again, and the call that
names it prints the report after the others. The second trigger has its own name because dpkg takes
a package that comes round with the same trigger pending for a loop, and the call that names it
always prints, so there is no third. It works the same under `apt` and a plain `dpkg -i`, measured
on Debian 13 and Ubuntu 24.04. What a package manager runs after dpkg, such as needrestart's
summary, still follows the report. A file in `/etc/apt/apt.conf.d` cannot do this, because apt
reads its settings before it installs the package that brings the file. The `.rpm` prints from
`%posttrans` for the same reason. The Arch package prints from `post_install` and `post_upgrade`,
which pacman shows as they run and logs to `/var/log/pacman.log`.

A `%post` step that fails leaves the marker `/var/lib/rpm-state/tabularr/not-set-up`, so `%posttrans`
says that the install is not set up. rpm reports the failed scriptlet and keeps the package. The step
names both ways to install it again, because a package from the repository has no file, and one from
a file is not in the repository. Every package says that the app will not start only on a first
install, because after an upgrade the old server may still run.

## The Linux packages

- The version maps SemVer's `-beta` to `~beta`, so `0.1.0~beta` sorts before `0.1.0`.
- `Depends` holds `passwd`, `ca-certificates`, and `init-system-helpers`. The media tools,
  `inotify-tools`, `bzip2`, `tesseract-ocr`, the window's WebKitGTK, its tray library
  `libayatana-appindicator3-1`, and `pkexec` are `Recommends`, because the app runs without them.
  `bzip2` unpacks the speech language model's `.tar.bz2`, which the system's `tar` hands to it, and
  a minimal image may lack it. `apt install ./tabularr.deb` installs them and `dpkg -i` does not, and the closing
  report names what is missing. The `.rpm` leaves `ffmpeg` out of its weak dependencies,
  because Fedora and EL carry a full build only in RPM Fusion and openSUSE only in Packman,
  and the report names that repository instead. Fedora's line is `dnf install --allowerasing`,
  because WebKitGTK brings Fedora's `libavcodec-free` family through `libheif-ffmpeg` and RPM
  Fusion's `ffmpeg-libs` conflicts with it.
- The `.rpm` names the window's WebKitGTK and its tray library by soname,
  `libwebkit2gtk-4.1.so.0()(64bit)` and `libayatana-appindicator3.so.1()(64bit)`, because
  Fedora and openSUSE package each under another name. The media tools carry one name on both.
- openSUSE installs a released `.rpm` with `zypper install` once `rpm --import` has the key that
  signs it. zypper refuses a file whose key it does not know, with `--allow-unsigned-rpm` as well.
  A build's own file is unsigned until `repository.ps1 sign`, and a lab installs it with that flag.
  zypper's post-transaction runner prints the shell trace of a command substitution, so `%posttrans` runs none.
  openSUSE's cloud images set `solver.onlyRequires`, which leaves out every weak dependency.
- Enablement goes through `deb-systemd-helper`. Its `was-enabled` state is what remembers an
  administrator's `disable` across a remove and reinstall, and `systemctl is-active` tells a
  live upgrade, which gets `try-restart`, from a cold start. An upgrade of a service a person stopped
  leaves it stopped, which `preinst` notes as "Install-time reports" says.
- Every `systemctl` call is guarded by `[ -d /run/systemd/system ]`, so a chroot or an image
  build installs cleanly.
- The `.deb` starts, restarts, and stops the service only through `deb-systemd-invoke`, which
  asks `/usr/sbin/policy-rc.d` first and does nothing when it refuses, so an image build or a
  container that forbids starting services installs and upgrades without starting Tabularr. The
  closing report then says that policy-rc.d allowed no start and gives the command that starts it,
  unless an administrator turned the service off, which the report names instead. An upgrade under
  such a policy leaves the earlier version's server running from the replaced files, so when the
  running server started before the runtime was unpacked the report says that the earlier version
  still runs, that the tasks it starts fail, and gives the restart command, and a removal under it says that the server still runs
  from the removed files and gives the stop command.
  The package depends on `init-system-helpers`, which brings `deb-systemd-invoke`, so the scripts
  keep no `systemctl` fallback.
- The data root survives remove and purge, and `postrm` prints where the data is kept on both, because
  `apt remove` is the command a person runs first.
- A removal copies `deploy/delete-data-root.sh` to `/var/lib/tabularr-removed` before the
  program files go, in the `.deb`'s `prerm` on `remove`, the `.rpm`'s `%preun` on an erase, and the
  Arch package's `pre_remove`, and the message it ends with names `sudo bash
  /var/lib/tabularr-removed/delete-data-root.sh`. The script deletes only the names of the list of the
  data root's names, as the Windows uninstaller does, then the data root once nothing else is left in
  it, so a file a person put there stays and is listed. It runs its deletions as the tabularr account,
  or as the user and group that own the data root when the account is gone, follows no link, names
  each folder the settings place outside the data root without deleting anything in it, and deletes
  its own copy once the data root is gone, so the printed command runs again while anything is left,
  as after a person moved their own files out. It runs with bash 3.2 too, because the Mac and Homebrew guides run it from
  the app or from Homebrew's server with the bash a Mac ships. An install deletes a copy an earlier removal
  left, and the message names the command only when the copy is there.
- Root writes nothing below the data root in any of the three install scripts. The account
  owns everything there and can replace any entry with a link, and a root write or chown
  through that link would reach a file anywhere on the host. Root creates the data root
  itself, and `runuser -u tabularr` runs the rest: the folders inside it, provisioning, the
  render, and the mode of `config.json`. The renderer replaces the `Caddyfile` by rename and
  sets its `0640` itself. The port check runs as root with `--no-log`, because only root can
  name another account's process, so its report stays on the console.
- `install-desktop-metadata.sh` installs the desktop entry, the AppStream metainfo, the icon,
  and `/usr/bin/tabularr-ui` for every format. The icon is every hicolor size in
  `desktop/icons/hicolor/` and a scalable SVG, which `brand/logo/icons.py` writes from the
  logo kit. A size under 48 px is the kit's small mark. The component ID, the `<launchable>`, and the
  desktop file name are the same reverse-DNS ID, because AppStream resolves the launcher by
  file name. `LinuxDesktopMetadataTest` holds the `.deb` and `.spec` lists together.
- The same script installs the window's Start Server and Stop Server: the root helper
  `/opt/tabularr/desktop/tabularr-service`, which takes `start` or `stop`, and the polkit action
  `com.tabularr.tabularr.manage-service` in `/usr/share/polkit-1/actions/`, which names it. Enter
  the Claim Code has a helper and an action of its own, `tabularr-claim` and
  `com.tabularr.tabularr.claim`, because pkexec finds an action by the helper's path.
  The `.rpm` recommends the tray library by its soname and `polkit` for them.
  [DESKTOP.md](DESKTOP.md#linux) covers them.
- It also installs `/opt/tabularr/desktop/refresh-icons`, which the `.deb`'s `postinst`, the
  `.rpm`'s `%posttrans`, and the Arch `post_install` and `post_upgrade` run. KDE Plasma 5 keeps
  every icon it has drawn while `plasmashell` runs, so a new logo under the same icon name
  reached the panel only at the next sign-in. The script sends KIconLoader's `iconChanged`
  signal on each user's session bus, as that user, which empties KDE's icon caches. The
  package's changed desktop entry then makes the panel ask for the icon again. GNOME Shell
  rereads the theme by itself.

### A last script that fails

The new files are in place when `postinst`, `%post`, or `post_upgrade` runs. When a step of it fails,
such as provisioning, the old server would run on with its own program file replaced: its pages open,
and every run ends with "exec: php: not found" or stays at starting. So each script then runs
`deploy/restart-after-failed-setup.sh`, before it ends with its error, which restarts a running
service and waits up to 20 seconds for its answer. It says one of three things:

| What came of the restart | What the package manager's output says |
|---|---|
| The new version answers | That the service was restarted and runs the new version |
| The service does not answer | The last sentence `run-app.sh` wrote into the service's log, the command that shows the log, and the command that starts the service once the cause is fixed. What the server itself printed is left out, because it can quote a setting and a package manager's log can be open to every account |
| The restart did not happen, as under a refusing `policy-rc.d` | That the earlier version still runs, why, and the command that restarts it |

Each script has printed by then what failed and the command that finishes the setup. An upgrade whose
script passes and whose restart is refused, as `systemctl` refuses it for a masked unit, ends with a
closing report that says the same as the third row.

### While a package replaces the program

A package manager writes the new files while the old server still runs, and a process that starts in
those seconds loads half of each version and fails. pacman even removes the old files before it writes
the new ones. So the script each package runs before any file changes writes
`/run/tabularr-replacing`, when the service runs, and waits two seconds for the runs that just
started, and the script it runs last removes it through an `EXIT` trap, after the restart and however
it ends:

| Package | Writes it | Removes it |
|---|---|---|
| `.deb` | `preinst` | `postinst`, for `configure` and `abort-upgrade`, and `preinst abort-upgrade` |
| `.rpm` | `%pre` | `%post` |
| Arch | `pre_upgrade` | `post_upgrade` |

While it stands, `App\Core\Process\ProgramReplacement` keeps the old server from starting a run or a
script of `bin/`. A run waits in the queue with the line "Waiting for the update of Tabularr to
finish.", the background runner runs no duty, a trigger's call is [kept](API.md#calls-that-arrive-while-tabularr-can-take-none),
and the new server starts all of it. pacman removes the old files about two seconds before it writes
the new ones, and every page is answered 404 then, because the web server finds no `web/index.php`.
A trigger's call is still kept, because the Caddyfile's `match` line hands it to the web worker, which
is in memory, without a look for the file, and because each worker loads the classes it takes at its
start, `App\Web\Api\HeldCalls\HeldCallClasses`. With worker mode off there is no such worker, and a
call of those seconds is lost. Runs at work go on, and so do pages, with the two scripts that
ask the disk for a page, `disk-answer.php` and `trash-survey.php`.

Nothing holds the queue for good. The file is about no server that started after it was written,
because `run-app.sh` hands its processes what it found there in `TABULARR_REPLACEMENT_SEEN`. It ends
once the package manager's process it names has ended, which the `.rpm` and the Arch package name, unless
the program's `web/index.php` is missing then, as after a pacman that was killed between removing the old
files and writing the new ones, because that server can run nothing until the package is installed again.
apt runs dpkg twice, so the `.deb` names none. It ends 15 minutes after it was written,
`PROGRAM_REPLACEMENT_LIMIT_SECONDS`, and `/run` is empty after a restart of the machine. `/run` is
root's, so the service account can neither write the file nor put a link in its place.

An update from a version before this one passes as it did, because the server that runs during an
update is the old one. The Windows installer stops the server before it copies a file, the Mac app's
server runs from a copy of its own, which an update leaves in place, and a new container brings its
own program, so none of the three needs the file.

`brew upgrade` writes no such file. It points its link at the new version's folder and deletes the old
one under the running server, and `run-app.sh` stops that server once it sees the link moved, which it
looks for twice a second. So that script hands the server the link and the folder it named, in
`TABULARR_PROGRAM_LINK` and `TABULARR_PROGRAM_FOLDER`, and `ProgramReplacement` starts no run once the
two differ. What waits starts on the new server.

### Going back to an older package

An older version stops in its package script at a `config.json` whose settings schema is newer
than it reads, so a package being replaced by an older one puts back the copy of `config.json`
that the update to it kept beside its backup, `pre_update_…config.json` in the backup folder,
before the older version reads the file. `deploy/put-back-settings.php` does it as the service
account: it reads the schema the program now in `/opt/tabularr` reads from its `ConfigSchema.php`,
and when `config.json` is newer, it renames it to the dated `config.json.set-aside-` name that the
Set-Aside Files section of Settings, Backups lists and copies the newest kept copy that the older
version reads in its place. It changes nothing when the older version reads `config.json` or when
no such copy is kept, and says so in the second case.

Each package manager runs the scripts of the two packages in its own order, so each kind runs it
where it can:

| Package | Order on going back | Where the script runs |
|---|---|---|
| `.deb` | The newer `prerm`, the older `preinst`, the older files, the newer `postrm`, then the older `postinst`, which reads `config.json` | The newer `prerm` copies it to `/run/tabularr-put-back`, because the older files replace the program folder, and the newer `postrm` runs it before the older `postinst`. |
| `.rpm` | The older `%pre`, the older files, the older `%post`, which reads `config.json` and stops, then the newer `%preun` and `%postun` | The newer `%preun`, after the older `%post`. When it put the copy back, it starts the service, whose start provisions as the older `%post` would have, says that the error above no longer applies, and `%posttrans` reports the install as it is. dnf has shown the older `%post`'s error by then and ends with exit status 1, so the manual keeps the hand step for `.rpm` and this is what happens when it was skipped. |
| Arch | Only the older package's `pre_upgrade` and `post_upgrade` | Nowhere, because pacman runs no script of the package it replaces, so the manual's command puts the copy back by hand before the older package is installed. |

### The Arch package

- The version joins the channel to the build number, `0.1.0.1850beta`, because pacman sorts
  a letter run joined to a number before the bare number and sorts `~beta` after it. The
  stager reports it as `PKG_VERSION`.
- makepkg runs in the dated `archlinux:base-devel` image `arch-build.Containerfile` names,
  under the build rig's Podman, as an unprivileged account. `options` turns off everything
  makepkg would do to the payload, and the builder's `makepkg.conf` sets the zstd level Arch's
  own packages use.
- `depends` holds `glibc`, `libgcc`, `bash`, `systemd`, `ca-certificates`, and `util-linux`.
  The media tools, `inotify-tools`, `bzip2`, `tesseract`, `webkit2gtk-4.1`, `libayatana-appindicator`, and
  `polkit` are `optdepends`, which pacman lists
  and never installs, so a fresh install has none of them and the closing report gives the
  `pacman` line.
- The account and the data root are a `sysusers.d` and a `tmpfiles.d` file. systemd's pacman
  hooks apply them at the end of the transaction, after the install script, so
  `post_install` applies both itself before provisioning.
- `systemd-tmpfiles-setup.service` applies the `tmpfiles.d` lines at every boot, so the data
  root, `logs/`, and `runtime/` go back to `0750 tabularr:tabularr` then. A group or a mode an
  administrator gives them lasts until the next boot on Arch, where the `.deb` and the
  `.rpm` set them only at install and upgrade. `/etc/tmpfiles.d/tabularr.conf` replaces the
  packaged file by name and keeps the administrator's choice. tmpfiles refuses to follow a
  link it finds at one of those paths, measured on an arch-tpl clone.
- A fresh install leaves the service disabled and stopped, as an Arch package does, and
  prints `sudo systemctl enable --now tabularr`. A port another program holds is named
  before that line, from the same `check-port.php` the other packages run before their
  start. An upgrade restarts a running service, because a server left running would serve
  the old code while its task workers read the new files. `pre_remove` stops and disables
  the service.
- Every step of the install script is checked. pacman keeps a package whose `post_install`
  failed and exits 0, so a failed step prints that a same-version `sudo pacman -U` runs the
  steps again once the cause is fixed.
- `pacman -R` and `pacman -Rns` both keep the data root and the account, because pacman
  never owned either.
- `tabularr-ui` resolves the port as `TABULARR_URL`, then `TABULARR_PORT`, then `server.port`
  when `config.json` is readable, then 7676. On a desktop session `config.json` is usually not
  readable, because it is `0640 tabularr:tabularr`.

## The package repository

`https://packages.tabularr.com` is a signed apt repository and a signed rpm repository in one
static folder, apart from the website. Until the host serves it, `repository` in
`site/content/releases.yaml` stays empty and every guide leaves it out. A user adds it with two
commands, which the Linux guides give, and no package adds it. Each command saves its file under
another name and moves it into place once it is complete, because wget empties the file it saves to
before it asks the host. A repeated download that fails leaves the working file.

`deploy/repository/repository.ps1 sign -Version <version>` signs the `.rpm` in `deploy/rpm/dist` once,
after the packages are built and before `tools/prepare-release.php` reads them. It writes the signed
file's hash into its build record, so GitHub, the update feed, and the repository hold one file with
one SHA-256. A second run changes nothing, because a second signature is another file. The key has to
be the one whose public files are committed.

`repository.ps1 build -Version <version> -Release <folder>` runs `build_repository.py` in the build
rig. It takes the `.deb` and the signed `.rpm` of one version from `deploy/debian/dist` and
`deploy/rpm/dist`, and writes two folders into `-Output`, which is
`%USERPROFILE%\TabularrRepository` when it is not given.

| Folder | Holds |
|---|---|
| `public/` | What the host serves, with `published.json`, the record of every version |
| `upload/1-packages`, `2-indexes`, `3-switch` | The same files as links, in the order to upload them |

- The indexes name the newest three versions that are not withdrawn. A version that fell out of
  the three is marked dropped and never comes back.
- A published version's bytes never change. The builder refuses the same version with other
  bytes, a version older than one that is out, a withdrawn version, and a version that lacks one
  of the two families. It refuses an `.rpm` that is not signed, and a
  package that is not a file of the release in `-Release`, the folder `prepare-release.php` wrote. Running it again with the same files changes nothing.
- The folder is built beside `public/`, every index, package, and signature in it is checked, and
  two renames put it in place. A run that is killed leaves the old folder or the new one, and the
  next run puts the old one back when the switch was half done. A lock stops a second run.
- `-Output` has to stay. Without `published.json` the builder refuses to start over, and the
  folder is restored from the host.
- The apt repository has one suite, `stable`, and one component, `main`. Its `Release` file turns
  `Acquire-By-Hash` on, so a client that read the last `Release` still finds the index it names.
  The files the last indexes named stay for one more build, except a withdrawn package.
- The rpm repository is one folder for each `$basearch`. createrepo_c's indexes and the store's data
  are written without compression and named by their hash, because the host limits `.gz` and `.xz`
  and dnf 4.7 on EL 8 reads no zstd. They are about 1.5 MB for three versions.
- Both name arm64 today, with an empty index, so an arm64 computer that adds the repository finds
  packages on the day they are built and changes nothing.
- The store's data comes from the newest amd64 `.deb`: its AppStream file, its 512 px icon scaled
  to three sizes, and three website screenshots. apt reads it as DEP-11, Fedora and EL as
  `appstream`, and openSUSE as `appdata`. KDE's Discover paints an icon black when its pixels hold
  few shades, which the 64 px and 128 px theme icons do, so `store_icons.py` scales the 512 px one.
- The names inside are dpkg's and rpm's own, `tabularr_<version>_amd64.deb` and
  `tabularr-<version>-1.x86_64.rpm`. A download on the website has the name `App\Core\ReleaseFile` gives it, and it is the same
file in both places.

`withdraw -Version <version>` takes a version out of both repositories and deletes its packages
from the folder, and the last version cannot be withdrawn. `upload.sh --remove-old` deletes them on
the host, or a person does, and `check` fails while one is still served. A computer that has it keeps it, because no package
manager downgrades by itself, so a newer version follows. `refresh` rebuilds the indexes after a
key change.

### Uploading

The three folders are uploaded whole and in the order of their numbers. Packages come first, then
the indexes under names nothing reads yet, then the few files that name them. A client therefore
never reads an index that names a missing file. Each was tried with the clients after each step,
and the opposite order fails with a 404.

A file manager or SFTP does this by hand. `upload.sh --output <folder> --to user@host:folder --port
<port>` does it over SSH with rsync, which writes each file beside its place and renames it.
`--remove-old` deletes what the indexes no longer name, keeps what the host's own last indexes
named, and refuses a folder without `published.json`. It refuses an `upload/` that is older than
`public/`.

The output folder is on a Windows drive, and Windows moves no folder that a program has open, such as
one a File Explorer window shows. A build that meets one names the folder, leaves the layout from
before as it was, and is run again once the window is closed.

`repository.ps1 check` reads every file from the host as apt, dnf, and zypper would and compares it
with `public/`. `-Full` compares every byte of the packages too.

### A cache in front of the host

An index served older than the packages beside it names files that are gone, and the client
reports an error. The folder's `.htaccess` sends `no-store` with every file, except packages and
files named by their own hash, which never change. It also turns compression off.

A CDN is off for this site. With Hostinger's in front, 204 reads of replaced `no-store` files were
all current. Files without a header were old at once, and some still were after five minutes, because
each edge machine holds its own copy. A package the header lets it keep could also outlive a
withdrawal there. The CDN may answer a network with a poor reputation with a page that needs
JavaScript, which no package manager runs. Hostinger turns its CDN on for shared
plans by itself, so `check` names a cache that answers. When the host refuses the clients
altogether, GitHub Pages takes the same folder and the same address through a `CNAME`, within its
1 GB limit.

Hostinger answers 429 for `.gz` and `.xz` files to an address that reads about 60 of them in a
minute, with and without its CDN, and went on for more than 24 minutes. Whether it counts each
visitor alone is not known. Every other ending that was tried is not limited. So no client is sent
to one: apt reads its indexes by hash, under names with no ending, and the rpm metadata carries
neither ending, which the builder checks. Each client and GNOME Software works with a server that
answers 429 for both. `check` reads apt's unused `.gz` and `.xz` names slowly and waits when it meets
the limit.

### Serving or redirecting

The repository serves its own packages. Three versions are about 350 MB, a withdrawal takes effect
at once, and nothing depends on a name GitHub chose. GitHub renames `~` in a release file to `.`.
Redirecting them to GitHub Releases works on apt 2.6 and dnf 4.7 through two 302 answers, and the
hash and the signature are checked all the same. If bandwidth becomes a problem,
one rewrite rule for each family in `.htaccess` does it, and it changes nothing for users.

### The signing key

`make-key.sh`, through `repository.ps1 key-new`, makes the key `Tabularr Packages
<contact@tabularr.com>`. The maintainer runs it in a terminal, because it asks for a passphrase. It
is RSA 4096 with no subkeys, which the gpg and rpm of EL 8 read, and it expires after three years.
The home, `/root/.tabularr-signing` in the rig, and the backup must both be outside every
repository, and the script and the builder refuse one that is not.

| File | Holds |
|---|---|
| `gnupg/` | The secret half, locked by the passphrase |
| `sign-with` | The fingerprints that sign, the oldest first |
| `verify-with` | Retired fingerprints, which still verify an older package |
| `public/` | `tabularr.gpg`, `tabularr.asc`, and `superseded.txt`, which are committed to `deploy/repository/keys` |
| `dropped` | Fingerprints nobody is asked to trust any more |
| The backup | Every key that signs or is retired, its revocation certificate, the lists, and `public/` |

apt reads the key from `/etc/apt/keyrings/tabularr.gpg`, which `signed-by` limits to this
repository. dnf reads it from `/etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr`, and openSUSE keeps it in the
rpm database. `gpgcheck` and `repo_gpgcheck` are both on. openSUSE's file also turns on
`pkg_gpgcheck`, because zypper checks a package's own signature only when the list of versions has
none, so without it a package signed by another key installs from a correctly signed list, which dnf
refuses with `gpgcheck` alone. `auto_import_local_keys` lets dnf5 take
the key from that file without a question. Fedora 44 as released carries dnf5 5.4.1, which asks, and
its updates bring 5.4.8, which does not. GNOME Software on Fedora 44 reads the repository through
`dnf5daemon-server`, which keeps keys of its own and answers no to every question, so without the
option it leaves the repository out. dnf 4 does not know the option, ignores it, and asks. `gpgkey` names that file alone, because dnf
asks again for a key it already took when a second address follows. `skip_if_unavailable` keeps a
host that is down, or a key a computer lacks, from stopping the system's other updates.
`metadata_expire=2h` makes dnf fetch the list of versions again after two hours, because without it
dnf keeps a list for 48 hours and `dnf upgrade` misses a release for up to two days. It is shorter
than the six hours the distributions' own update repositories use because of the system's own
timer. Fedora's dnf5 timer runs `dnf5 makecache` every three hours plus up to an hour, and that
command fetches only a list that has expired, so with six hours the timer passes over a release for
up to ten hours. With two hours every run fetches the list, so the timer finds a release within four hours. dnf 4's timer on Rocky fetches the list every
three hours whatever its age, so it finds a release within five hours either way. The guide's
command adds `--refresh`, which fetches the list at once.

Every step takes `-Backup`, the folder on a USB stick that holds `tabularr-signing-key`. It names the
drive's label, says when the drive is a fixed one of the PC, and asks before it goes on. It opens a
stick WSL has not mounted, and one put back after it was pulled out.

A step that changes a key writes the whole backup again. It imports that backup into an empty keyring
and signs with it before the home changes, so a step that stops part way changed nothing and is run
again. `key-check` opens every key of a backup, such as a second copy of it, and refuses one that is
older than this computer's keys. `key-restore` puts a backup into an empty home as it was.

A key is replaced months before it expires, in three steps with releases between them.

| Step | What changes |
|---|---|
| `key-replace` | A second key. The public files hold both, and apt's index carries both signatures. The older key alone signs the rpm index and each `.rpm`, because Fedora 44's dnf refuses two signatures. |
| `key-retire`, after the next few releases | The new key signs everything. The public files still hold both, for the packages the old key signed. |
| `key-drop`, after three more releases | The public files hold the new key alone. The next build refuses while an offered package needs the old key, and `key-keep` takes the step back. |

After `key-replace` and `key-drop`, `key-publish` copies the public files to
`deploy/repository/keys`, which are committed before the next package build, and `refresh` follows
each step. The builder refuses a package that does not carry the current public files. A package's
install script replaces the user's key file when its hash is in `superseded.txt`, so an upgrade
brings the new key, and on Fedora an unattended one does too. It never creates the file and leaves
one it does not know alone.

After `key-retire`, dnf 4 and zypper ask once whether to trust the new key, so an unattended dnf 4
waits for a person. A computer that was off from `key-replace` to `key-retire` reports a missing
key, and the first setup command repairs it.

### Arch and the AUR

Neither is built. An Arch repository is one more static folder, which `repo-add --sign` writes from
the packages. It needs a detached `.sig` beside each package, and each user adds a section to
`pacman.conf` and trusts the key with `pacman-key --recv-keys` and `--lsign-key`. The AUR holds a
`PKGBUILD` rather than a package, which names a public download and its checksum, so it needs the
source repository and GitHub Releases to be public first, and an AUR account whose SSH key pushes
the file at each release.

## The container image

- The entrypoint runs `export TABULARR_DATA_DIR=/data`, provision, the render, and then execs the
  supervisor, under `set -e`, so a failed render stops the container. It exports
  `APP_LIFECYCLE_PROVISIONED`, so `run-app.sh` does not repeat the two before the first launch.
  A restart from the power menu runs both again in the supervisor before the server starts, so
  it applies config.json in a container as it does on every other shape.
- The image declares no `USER`. It starts as root only so the entrypoint can adopt `PUID` and
  `PGID`, remap the `tabularr` account, take ownership of the data root, and re-exec itself
  under `setpriv`. Everything below that prologue, the app and every worker run unprivileged.
  `PUID=0` is refused.
- `user:` or `--user` is the other supported answer. The container then never has the
  privilege to change ownership, so `/data` must arrive owned by that uid. Either way the
  entrypoint checks that `/data` is writable and names the uid and the fixes when it is not.
- Every start restores `config.json` to `0600`, before a shutdown park and before provision. A
  file bind-mounted at `/data/config.json` is the operator's and keeps its mode, and a mode others
  can read earns a log line. A `chmod` that fails warns and the start goes on.
  [DATA_DIRECTORY.md](DATA_DIRECTORY.md) "Permissions" has the rule.
- Every start exports `APP_CONTAINER_RUNTIME` as `docker-desktop` under Docker Desktop,
  `podman-slirp4netns` on Podman's slirp4netns network and `podman` on any other Podman network,
  and clears it otherwise. [SECURITY.md](SECURITY.md) "The address a container sees" has the
  detection, and this is the one path that sets it, so no package or installer sees it.
- The ownership walk must never reach a library. A library mounted inside the data root is
  pruned by path from `/proc/self/mounts`, because two bind mounts from one host filesystem
  share a device number and `-xdev` does not stop at them. A library that is a plain
  subdirectory is covered by the allowlist: the walk descends only into the directories the app
  creates, and an unrecognized directory is taken over only under 1,000 entries.
  `ContainerUidRemapTest` holds the allowlist against the app's sources.
- The image installs `ffmpeg`, `mediainfo`, `mkvtoolnix`, `inotify-tools`, and `tesseract-ocr` from
  Debian, so it carries the media tools and the program that reads image-based subtitles, and `THIRD-PARTY-NOTICES.txt` has a section for them.
- The program under `/app` is read-only to the app. Every `COPY` from the build context sets
  mode 755, because a context on a Windows folder reads as 0777 in WSL, and the build fails
  when a file under `/app` is writable by group or others.
  `ProgramDirectoryIsReadOnlyAtRuntimeTest` holds both.
- The image builds for amd64 and arm64 from one Dockerfile. Each architecture's stage starts
  from Debian 13 slim and copies its trimmed runtime, `frankenphp-linux-x86_64` or
  `frankenphp-linux-aarch64`, from the `runtime` build context, which `deploy/build.ps1` passes
  as `deploy/linux/dist`. The pinned base digest is an index, and both architectures run the
  same extension and render gates. `deploy/build.ps1` checks either runtime against its pin
  before the build, with the x86_64 runtime as the checker, because QEMU on the rig has no
  aarch64 glibc outside a container to start the aarch64 one. BuildKit sets
  `TARGETARCH`, which picks the stage, and the Dockerfile leaves it undeclared, because Docker
  26.1 empties a declared one. `deploy/build.ps1 -Target docker -Arch amd64|arm64|both` writes
  one archive per architecture, `tabularr-<version>-<arch>-image.tar`, and each names its image
  `tabularr:dev`. The image's OCI labels hold its version and commit, which
  `tools/prepare-release.php` compares with the release's, and whether it carries the provider keys. An arm64 build on the amd64 rig runs under QEMU and needs `qemu-user-static`
  and `binfmt-support` in the distribution.
- `ContainerShapeConsistencyTest` holds the unit, the quadlet, and the compose file to the same
  drain budget, the two systemd shapes to `Restart=on-failure`, and the compose file's
  `unless-stopped` to the stay-down flag it needs.

### The compose file

`deploy/docker/compose.yaml` is the file a user copies. It names the published image and says in a
line what each setting does. These are the reasons.

- `ports` is bound to `0.0.0.0`. On a host with a global IPv6 address, Docker relays an IPv6 client
  to a network without IPv6 from the network's gateway, an address the app counts as local, so
  Network Access would serve every IPv6 client on the internet. [SECURITY.md](SECURITY.md) "The
  address a container sees" has the measurement and the way to serve IPv6.
- `user:` and `PUID` with `PGID` do the same job. With `PUID` the container starts as root, remaps
  its account, takes ownership of the data root, and drops its privileges. With `user:` it never
  holds a privilege, so `/data` must arrive owned by that uid. Setting both means that `user:` wins,
  and the first log line says so. Unraid's own IDs are 99 and 100, and TrueNAS SCALE's are 568 and
  568. `verify-install.sh`'s T21 runs the second.
- `PGID` decides whether the app can write beside the media. Read access can also come from a
  supplementary group, `--group-add`, which the privilege drop keeps. A scan that indexed everything
  and can write nothing is the shape a wrong `PGID` gives.
- The named volume inherits the image's uid 1000.
- `stop_grace_period` is 45 s because `run-app.sh` waits up to `APP_LIFECYCLE_STOP_TIMEOUT`, 30 s,
  for a drain. Docker's default of 10 s kills the container in the middle of one, and Docker
  Desktop's of about 3 s for a container started without compose is why the server gives an open
  page only 1 s in a container, as PROCESS_LIFECYCLE.md "An open browser tab and the stop budget"
  measures.
- `restart: unless-stopped` and `TABULARR_STAY_DOWN` are one decision. `on-failure` does not
  start a container when the Docker daemon starts, measured on OpenMediaVault and TrueNAS SCALE: the
  container's `StartedAt` predated `uptime -s`, `RestartCount` was 0, and 450 s of polling never
  brought it up. `unless-stopped` starts it at boot, and the flag keeps Shut Down down: the
  entrypoint consumes the recorded shutdown once and parks with the port closed. A refused start
  parks the same way, because this policy restarts an exited container whatever its status. Without
  the flag a refusal exits 78.
- A policy that does not bring an exited container back drops the flag with it. Otherwise the first
  start after a shutdown is spent on a park nobody asked for.
- `init` is off because the image starts tini itself.
- A container whose root is read-only needs a writable `/tmp` of its own, such as `--tmpfs /tmp`,
  because the entrypoint lists the files under `/data` that the app's user does not own into a
  temporary file. When it cannot make that file, it prints a FATAL line that names the folder and
  the `tmpfs` fix and refuses the start as every other refusal does, rather than stopping with
  no line and the status 1 of `set -e`.

### Where a container keeps its data

A container whose data root nothing outside it keeps runs as any other, and loses everything
when it is removed. The entrypoint reads the mount table on every start, says which it is in
its last lines, and exports `APP_CONTAINER_DATA`. `App\Core\Lifecycle\ContainerData` reads that
for the claim page and for `ContainerDataHealthCheck`. No start is refused for it, because an
install that ran this way before holds data.

The mount the data root is on is the longest one its path starts with in
`/proc/self/mountinfo`, and the last of two at one path. A mount below the data root keeps only
what is below it.

| Mount of the data root | `APP_CONTAINER_DATA` | How it is told |
|---|---|---|
| A folder of the host | `kept` | Any mount the rows below do not name |
| A named volume | `kept` | The mount's root ends in `/volumes/<name>/_data` |
| A folder above the data root | `kept` | The mount is a parent of `TABULARR_DATA_DIR` |
| A volume nobody named, which the image's `VOLUME` makes | `anonymous` | The mount's root ends in 64 hex digits and `/_data` |
| None | `unmounted` | The mount is `/` |
| A tmpfs | `memory` | The filesystem type |
| A tmpfs that Tabularr's account may not write | None, the start is refused with the volume line of its shape | The filesystem type, and the folder is not writable |
| A read-only folder | None, the start is refused | `ro` among the mount's or the filesystem's options |
| The table cannot be read | `unknown`, and nothing is said | |

- Kubernetes' `emptyDir` and Podman's `:O` mounts read as `kept`, although neither keeps the data.
- A quadlet runs its container with `--rm`, which deletes a volume nobody named at every stop,
  so its texts say that a restart loses the data and its data is copied out of a paused
  container. The shipped `tabularr.container` sets `TABULARR_QUADLET=1`, which is how the
  entrypoint tells a quadlet from a plain `podman run`, because both leave the same marks in the
  container. A quadlet file written before that line was shipped is read as a plain
  `podman run` when its host name is the container's ID, so the update note says to add it, and
  the steps such a container gets give the `podman run` steps and also the two lines to put in a
  `tabularr.container` file and the commands that apply them.
- An install counts as holding data, for the texts below, only when `libraries-and-connections.json`,
  the copy Tabularr writes beside `config.json` after every change, or a `config.json` from a version
  that kept them there, names a library or a connection, which `App\Core\Lifecycle\InstallContents`
  reads through `deploy/docker/holds-data.php`. A container restarted before anyone set it up has a settings
  file and nothing else, so it is still given the line to add. A settings file that cannot be
  read counts as data, because the steps that copy data out lose nothing.
- The log and `ContainerData` give the same lines and commands, which `ContainerDataTest` holds.
- Under Docker Desktop the line to add names a volume, because a folder of the host is slow there.
- A volume nobody named is called that, with the engine that made it, rather than nothing
  mounted, and its warning says that a new container does not get it back, because an update
  replaces the container. Docker Desktop's Run button makes one whenever its Host path field is
  left empty, so under Docker Desktop a new install is also told what to type in that dialog's
  Optional settings, as its person has no `compose.yaml`.
- A container from the Run button that holds data has no compose project and a name Docker made
  up, so `docker compose stop` and `docker cp tabularr:` do not reach it. The entrypoint tells it
  apart by its `/etc/resolv.conf`: compose puts a container on a network of its own, whose name
  server is Docker's own at `127.0.0.11`, and the Run button and a plain `docker run` leave it on
  the default bridge, whose file names the host's server. Docker gives a container its 12-digit
  ID as its host name, which Docker Desktop's Containers page shows as its Container ID. Under
  Docker Desktop, with a volume nobody named, such a container gets `APP_CONTAINER_ID`, which
  `App\Core\Lifecycle\StartedContainer` reads, and its steps stop it by that ID and copy its
  volume into `tabularr-data` through a container of the same image,
  `docker run --volumes-from <ID> -v tabularr-data:/copy --entrypoint cp <its image> -a /data/. /copy`,
  which keeps every file's owner and mode. The steps name no volume, because deleting the old
  container on Docker Desktop's Containers page deletes its volume without a name too. A
  container whose host name is not an ID, or whose `/etc/resolv.conf` cannot be read, keeps the
  steps for `compose.yaml`. On Docker Desktop 4.101 the copy held every entry of a set-up install
  with the same owners, modes, and checksums, the new container opened with the same libraries,
  settings, sign-in, task history, task logs, and events, and Docker Desktop's own Clone and Import
  of a volume asked for a Docker account first.
- A container that a plain `docker run` on Docker Engine or a plain `podman run` started holds
  data on a volume nobody named, and it has neither a compose project nor a quadlet, so it gets
  `APP_CONTAINER_ID` too, with the volume's name in `APP_CONTAINER_VOLUME`. Its steps are in its
  engine's own words: pause it, copy its volume into `tabularr-data` as above, remove it with
  `rm -f`, start it again with the `run` command it was started with and
  `-v tabularr-data:/data` added, and then delete the old volume with `volume rm`. It is paused
  rather than stopped, because a container started with `--rm` removes its volume when it stops,
  and `--volumes-from` reaches a paused container's volumes. Before anyone set it up, it is told
  to remove itself and its volume with `rm -f -v` and start again with the volume line.
- A tmpfs that Tabularr's account may not write, as Podman mounts a quadlet's `Tmpfs=` for root
  while `UserNS=keep-id` runs Tabularr as 1000, refuses the start, and the refusal names the
  volume line of its shape, `Volume=tabularr-data:/data` in the quadlet, `-v tabularr-data:/data`
  for `podman run`, or `- ./data:/data` in `compose.yaml`, rather than `chown` and `PUID`, which
  do not reach a tmpfs that loses everything at a stop anyway.
- A tmpfs goes with the container, so its data is copied while Tabularr runs: into the container's
  own disk with `docker exec tabularr cp -a /data/. /tmp/tabularr-data`, because `docker cp` does
  not read a tmpfs, and out from there with `docker cp`. A backup made first gives the copy a
  database that a restore puts back whole if the live copy of the database is torn.

### A container's log

A start ends with the address, the claim code of an install nobody claimed with the command
that prints it again, `docker exec tabularr cat /data/claim-code.txt` or Podman's, when
`TABULARR_CLAIM_CODE` turned the claim code on before the first start, and where the data is, printed together once the server answers. The entrypoint waits for that beside the
supervisor, through the healthcheck, and stops waiting after ten rounds of it, about 12 minutes.

- Nothing inside a container says which of its ports were published, and Docker Desktop's Run
  button publishes none unless a host port is typed, so the address is an example,
  `http://localhost:7676` for `-p 7676:<port>`, with the port Tabularr listens on inside, which
  `healthcheck.php --port` reads from `config.json` as the check does. Beside `-p` it names the
  ports line of `compose.yaml`, or under Podman the line `PublishPort=7676:<port>` of
  `tabularr.container`, because a quadlet has no ports line. The next line names where
  the engine lists the published ports: `docker ps`, `podman ps`, or the Port(s) column of
  Docker Desktop's Containers page.
- Provision's and the render's reports are printed only when they fail. Their warnings always are.
- A server that does not answer in about 12 minutes leaves the claim code and the place without the
  address.
- The Caddyfile logs at `WARN` in a container and at `INFO` elsewhere.
- The startup banner goes to the log files in full, and to the container's log as the one line
  that names the build.

### What a container's files allow

The entrypoint sets umask `0027` once it runs as the container's account, so a file Tabularr
creates in the data root is `0640` and a folder `0750`, as `UMask=0027` makes them under the
Linux packages. A container's own umask is `0022`, under which every account of a host whose
folder is mounted at `/data` could read the logs. Every start also takes the access of other
accounts away from the files and folders already in `/data/logs`, which an earlier version
left `0644`. The account's group still reads them. A library is governed by its folders
instead, as SECURITY.md "UMask=0027 and library folders" says.

## Running it on a NAS

The website's [Install with Docker](../site/content/guides/getting-started/install-with-docker.md)
guide gives a NAS owner the steps, and this section keeps the reasons and the measurements
behind them. Everything below was measured on real installs of TrueNAS SCALE, OpenMediaVault, CasaOS,
and a Proxmox LXC container. The five things here are the ones a NAS app UI will not do for
you, and each of them was found by something breaking.

### 1. Run the container as whoever owns the data

The image runs as uid 1000 by default, and there are two ways to make that a different uid.
Use one of them, because they answer the same question, and if you set both then `user:`
wins and the container tells you `PUID` was ignored.

The first is `PUID` and `PGID`, the linuxserver.io convention and the fields an Unraid or
Synology template already has. Set them to the account that owns your files:

```yaml
    environment:
      PUID: "3000"      # stat -c '%u %g' /srv/media  prints the two numbers
      PGID: "3000"
```

The container starts as root, remaps its own account to those IDs, takes ownership of
`/data`, then drops privileges and runs Tabularr as that user. It takes its own folders
in full, plus loose files and any small folder it does not recognize. A mount is never
touched, and a large unrecognized folder is left alone and named in the log. Nothing but
the first twenty lines of the entrypoint is ever privileged, and `PUID: "0"` is refused.

The second is `user:`, which a NAS form may call Run As. The container starts as that uid
and never has the privilege to change anything, so whatever you mounted at `/data` has to
be owned by it already:

| Where | What to set |
|---|---|
| TrueNAS SCALE | the TrueNAS app's *Run As* user and group, whose own convention is 568:568 |
| OpenMediaVault | `user: "1000:100"`, because OMV shares arrive `root:users` mode 2775, so the `users` group makes them writable and no `chown` is needed |
| Docker Compose | `user: "<uid>:<gid>"` on the service, as in `deploy/docker/compose.yaml` |
| `docker run` | `--user <uid>:<gid>` |
| Unraid or Synology | the container's user field, set to the share's owner |

Nothing in the image needs uid 1000 specifically, because the program folder is
read-only at runtime and everything generated goes to `/data`.

Under the second way, a host path you bind-mount at `/data` has to be owned by whichever uid
you chose. A freshly created TrueNAS host path arrives owned by `root`, and the container
will not start on it. It says so on the first line of its log and names all three fixes.
With `TABULARR_STAY_DOWN` set the container then stays up and unhealthy, and without it
the restart policy brings it straight back, so what you see is a container restarting. Read
`docker logs`, or the Apps UI log viewer, before assuming it crashed. Under the first way
this case fixes itself: the container chowns that folder at startup and logs how many
entries it took over.

`PGID` is the half that decides whether Tabularr can write beside your media, meaning a
subtitle sidecar, a renamed file, or a converted track. Measured on TrueNAS with media owned
by a share user (uid 3000, mode 0750) and `/data` by 568, running as 568 indexes nothing.
The scan names the ownership and permissions of the folder it could not look into, and
which account Tabularr runs as. `PUID: "3000"` and `PGID: "3000"` make both the reads and the
writes work. If you cannot run as the media's own account, the read-only half can be bought
with a supplementary group instead (`--group-add 3000`, or the equivalent in your NAS's app form, which
the container carries across its privilege drop), and writes then need group write on the
share (mode 0770).

Media kept inside the data root (`/data/media`, which a NAS form with a single volume field
invites) is not taken over, and it is worth knowing which guard covers you:

- Mounted there (`-v /srv/media:/data/media`), it is never touched. Every mount under the
  data root is read from the kernel's mount table and skipped, and `verify-install.sh` T25
  mounts a library there and checks the files afterwards.
- As a plain folder there rather than a mount, nothing in a mount table can see it, so the
  rule is the allowlist. The startup fix enters only the folders Tabularr itself creates
  (`databases`, `logs`, `runtime`, `backups`, …), and any other folder is counted first and
  left alone once it holds 1,000 entries or more, with its path in the log.

The same log tells you what it skipped and why, so the answer to "why can Tabularr still not
write here" is one `docker logs` away.

### 2. Two lines of YAML no NAS UI writes for you

Every NAS app UI that takes a compose file or a "custom app" form generates only what its
own form covers. Two lines it never generates decide whether Tabularr behaves, and both are
in [`deploy/docker/compose.yaml`](../deploy/docker/compose.yaml). Copy them into whatever your
NAS asked you to paste:

```yaml
    restart: unless-stopped
    environment:
      TABULARR_STAY_DOWN: "1"
    stop_grace_period: 45s
```

- `stop_grace_period: 45s`. Tabularr takes up to 30 seconds to finish requests and jobs that
  are already running. Docker's default budget is 10, so without this line every stop kills
  it a third of the way through a drain, which looks like a clean stop until a half-finished
  job turns up later. Measured on TrueNAS SCALE, OpenMediaVault, and CasaOS: none of them
  generates it, and none of them strips it if you supply it.
- `restart: unless-stopped`, with `TABULARR_STAY_DOWN`. The restart policy is what
  starts Tabularr again after the machine reboots, and nothing else does on either NAS. A
  policy that brings a stopped container back would also undo Tabularr's own Shut down
  button, so the flag tells the container to honor a shutdown you asked for: it comes back,
  sees what you did, and parks without serving until you start it again. Set one without the
  other and you lose one of the two behaviors.

If you would rather systemd owned the container's boot, the project also ships
[`deploy/docker/tabularr-docker.service`](../deploy/docker/tabularr-docker.service);
with the policy above it is no longer needed for that, and remains an option for a container
created with no restart policy at all.

### 3. Keep the databases on local storage

Tabularr's data root holds its SQLite databases, and SQLite cannot run over SMB. Tabularr
refuses to start on an SMB or CIFS database folder and says why on its first line of
output. NFS boots with a warning and a Settings → Status row, because a correctly
configured NFS export is a setup SQLite supports. Without that refusal, a data root on a
Windows file share provisions the whole folder tree, creates an empty database, and then
hangs with an empty log folder and no error anywhere.

Put `/data` on the NAS's own disks and use the share for the media. If you want the data
root somewhere specific, keep `db_dir` local and move only what you need. Mounting the share
as a library path is the supported arrangement and is what a NAS is for.

### 4. Give it at least 1 GB

Set a memory limit in your NAS's app UI and Tabularr honors it. Task memory ceilings, the
automatic mediainfo worker count, and the memory panel all size themselves against the
container's limit rather than the machine's RAM.

1 GB is the floor, and it is measured rather than guessed, on Debian 13 with 2 cores and no swap.
With nothing running, the web server holds about 213 MB and the background runner 131 MB. With 512 MB
of memory, a first library scan of 2,000 videos fails, because Linux ends a Tabularr process, and it
ends one in most of the steps after it too. With 1 GB, a first scan, a move, and the Undo of 55,000
files finish, with 66 MB left at the least, and 42 MB under a service limited to 1 GB. With 2 GB, the
same steps leave 807 MB at the least, so 2 GB is comfortable.

Below 1 GB, Tabularr puts a row on Settings → Status saying so, because nothing else will. A container
or service limit warns below exactly 1 GB, and a machine's own memory below 900 MB, because a machine of
1 GB reads a little less, 960 MB on the guest above. A container runtime reports an out-of-memory kill
only for its own main process, so a worker killed inside the container shows as `OOMKilled=false` on a
container the platform still calls healthy, which the row's help says.

### 5. Two things that will surprise you

- Never roll back a snapshot while Tabularr is running. A ZFS rollback while Tabularr runs
  corrupts the database: a fresh connection's `integrity_check` reports real structural
  damage, Tabularr keeps answering HTTP 200 and calling itself healthy while every write
  fails, and restarting does not fix it. With Tabularr stopped, a rollback is safe for the
  database, but the container then crash-loops on Caddy's certificate store, which also
  lives in the data root. To recover, stop Tabularr, run
  `rm -rf <data root>/.local <data root>/.config`, and start it again.
- Fixing a media mount is not enough, because a host remount does not propagate into a
  running container. Restart or recreate the container after the mount is back, and the next
  scan re-matches everything with `new=0`. Nothing is lost while the mount is away: a
  vanished mount names the missing paths and deletes nothing.

## The Windows installer

Inno Setup builds `setup.exe` from `tabularr.iss`. The Tauri bundler and updater are not
used. `deploy/windows/README.md` holds the service, the task, the tray, port conflicts, and
repair.

- Configuration runs from `[Code]`'s `CurStepChanged`, which checks `post-install.ps1`'s exit
  code. `[Run]` entries ignore exit codes, and an install that reports success over a
  non-working app is the worst outcome.
- Every path derived from the app root is quoted in `Caddyfile.template`, because the default
  install folder contains a space.
- The data root's ACL is set on the root alone with inheritable entries, and then
  `lock-data-root.ps1` resets what each folder holds with `icacls <folder>\* /reset`, folder by
  folder, so the children inherit. `/inheritance:r` with `/T` gives every file an empty DACL
  while `icacls` exits 0, and `/T` follows a junction into the folder it names. A root an
  earlier close finished is left as it is. SECURITY.md "Only administrators change a Windows
  install's programs and data" says what counts.
  `verify-install.ps1` asserts that the right principal can read `install.log` and
  `config.json`, not only that others cannot.
- `setup.exe` carries `desktop/icons/icon.ico`, which `brand/logo/icons.py` writes from the
  logo kit at 16 to 256 px and Tauri builds into `TabularrShell.exe`. The uninstall entry and
  every shortcut take their icon from that exe, the PowerShell ones included.
- A `longpaths` task writes `LongPathsEnabled` on a machine that lacks it. PHP cannot open a
  path past `MAX_PATH` without it, and the uninstaller never reverts it.
- The `tabularr-shell` URI scheme is registered to `TabularrShell.exe` in both shapes, for the
  still-running notification's Don't Show Again button, and the uninstaller removes it.
  DESKTOP.md "Closing" says why the button is a protocol activation.
- Executable lines of every `.ps1` are ASCII, and no `.ps1` that sets
  `ErrorActionPreference = 'Stop'` redirects a native command's stderr.
  `PowerShellScriptsAreAsciiOutsideCommentsTest` gates both over a fixed list of folders, so a
  new folder under `deploy/` has to join that list.
- A silent install applies the default tasks, and a silent uninstall always keeps the data
  root.
- Setup asks Tabularr for its first page while its own progress shows, because Microsoft Defender
  reads each new file the first time a program opens it, which on a computer with two cores made a
  person's first page wait. For the service, post-install.ps1 runs `open-first-page.ps1` once the
  service answers. For the Desktop shape, which starts no Server in Setup, post-install.ps1 runs
  `open-desktop-first-page.ps1` on every Setup that Tabularr did not start itself: it starts the
  Server's task, which runs as its person, asks for the page, and stops the Server again through its
  power intent, so nothing is left running, and a Server that was running before is left running. An
  update Tabularr started starts the Desktop Server again in `StartDesktopAgainAfterInAppUpdate()`
  and asks for the page there. Both steps wait until `/api/health` says `idle`, because it answers
  200 while the app updates its database, with `running` as its status, which
  `Test-TabularrHealthServesPages` in `app-port.ps1` reads for both, and a Desktop Server still
  updating its database when the step ends is left running, because a stop would end the update
  halfway. No protection changes.

### Signing the Windows programs

A release's Setup and the programs in it carry an Authenticode signature from the maintainer's
certificate profile in Microsoft Artifact Signing, so Windows names the publisher in Setup's
prompt and in each file's Digital Signatures tab, and antivirus programs judge the files by a
known publisher rather than by their bytes alone. When `TABULARR_WINDOWS_SIGNING` names the
signing file, the build signs every program, library, and PowerShell script Setup installs, except
the C++ runtime libraries, which Microsoft signed:

| File | When the build signs it |
|---|---|
| `TabularrShell.exe`, `TabularrRun.exe`, `TabularrTray.exe` | Where `build-shell.ps1` builds them, before the stage copies them |
| The programs and libraries of the FrankenPHP bundle under `runtime\frankenphp`, `frankenphp.exe`, `php.exe`, `php8ts.dll`, the extensions, and the libraries they load | In the stage, after the pin checked the unsigned copies, and before the checks that run them |
| `runtime\frankenphp\libsqlite3.dll` | Where `build-sqlite.ps1` builds it, before its probe loads it and before `libsqlite3.build.json` records its SHA-256 |
| `runtime\winsw\winsw.exe`, `runtime\7zip\7za.exe` | In the stage, after each pin checked the unsigned copy |
| Every PowerShell script, such as `deploy\run-app.ps1`, `deploy\windows\start-app.ps1`, and `deploy\windows\installer\post-install.ps1` | In the stage, last, once it holds everything Setup installs |
| The uninstaller | When ISCC compiles Setup, which embeds it |
| Setup | When ISCC compiles it, after which the build checks the signature |

- The FrankenPHP bundle also holds programs Tabularr never runs, and the build leaves them out
  rather than install or sign them: `php-cgi.exe`, `php-win.exe`, and `phpdbg.exe`, which start
  the same PHP in ways nothing in Tabularr uses, because the Server runs `frankenphp.exe` and the
  background scripts run the `php.exe` beside it; `deplister.exe`, which lists a program's
  libraries for PHP's own build; `php8apache2_4.dll`, the module the Apache web server loads;
  `php8phpdbg.dll`, the library of `phpdbg.exe`; `phar.phar.bat`, a batch file that cannot carry a
  signature, and `pharcommand.phar`, which it runs to make phar archives; and
  `lib\enchant\libenchant2_hunspell.dll`, a
  plugin that only `libenchant2.dll` loads, which the build leaves out with the enchant
  extension. `Get-UnusedBundleFiles` in `build-installer.ps1` lists them, the build stops when
  a bundle pinned again lacks one, so the list is read again, and `verify-install.ps1` checks
  that none is installed.
- `deploy/windows/installer/sign-file.ps1` signs each file with the 64-bit `signtool.exe` of
  the Windows SDK, 10.0.22621.755 or later, through the 64-bit `Azure.CodeSigning.Dlib.dll`
  that Microsoft's Artifact Signing Client Tools install under `%LOCALAPPDATA%`, which needs
  the .NET 8 runtime. It uses SHA-256 and the timestamp server
  `http://timestamp.acs.microsoft.com`, because an Artifact Signing certificate is valid for
  three days and only the timestamp keeps a signature valid after that. Each file must then
  pass `signtool verify /pa` and read Valid and timestamped in Windows, or the build stops.
  A build signs about 60 files, far inside the 5,000 signatures a month of the Basic plan.
- A PowerShell script is signed by a signature block that signtool appends at its end as
  comment lines, so the script still runs as it did, and an edit after the signing makes Windows
  call it not signed. Setup and Tabularr run every script with `-ExecutionPolicy Bypass`, so no
  policy refuses an unsigned one, but an antivirus program judges an unsigned script by its
  contents alone. `Invoke-SignStagedScripts` signs every `.ps1`, `.psm1`, and `.psd1` file of the
  stage, wherever it is, and the build stops when one does not end with a signature block.
  `Write-ScriptRecord` writes `<Setup>.scripts.json` beside Setup, with Setup's SHA-256, every
  script the stage holds, and those the build signed, and `build.ps1` copies the two lists into
  Setup's build record as `scripts` and `signed_scripts`.
- The signing file is a JSON file outside every repository, readable only by the maintainer's
  account, with `endpoint`, `account`, `profile`, `tenant_id`, `client_id`, and
  `client_secret`. The last three belong to the App Registration that holds the Certificate
  Profile Signer role, and its secret signs in the maintainer's name. `sign-file.ps1` hands
  the three to signtool's own process alone, as `AZURE_TENANT_ID`, `AZURE_CLIENT_ID`, and
  `AZURE_CLIENT_SECRET`, and runs in a PowerShell of its own, so the build never holds them.
  They are never on a command line, and every line signtool writes is printed with them
  hidden, because an Azure error message can name the tenant and the client.
- The metadata file the library reads holds the endpoint, the account, and the profile, and
  excludes every Azure credential but the environment's, so signing never uses an Azure
  sign-in or a managed identity that happens to be on the computer.
- Every file the build signs but Tabularr's own is pinned by its SHA-256: the bundle's files by
  `deploy/windows/frankenphp-files.json`, `winsw.exe` and `7za.exe` by the hashes in
  `build-installer.ps1`. Each pin checks the unsigned file as before, and after signing,
  `Assert-SignedCopyOfPinned` puts the unsigned bytes back at the header's checksum and at the
  certificate table's entry, cuts the file where the alignment before the table begins, and
  compares the SHA-256 with the pin, so each signed copy is proved to be every byte upstream
  wrote with a signature added and nothing else. The staged runtime's last check, and the last
  checks of `winsw.exe` and `7za.exe`, then take the signed files' own SHA-256. The copies the
  build keeps in its cache stay unsigned, so their pins hold for the next build.
  `libsqlite3.dll` has no upstream pin, because the build compiles it, and
  `libsqlite3.build.json` records the signed file's SHA-256, which `verify-install.ps1`
  compares the installed DLL with.
- Without `TABULARR_WINDOWS_SIGNING`, the build makes an unsigned Setup and says so twice, so
  tests and other computers still build. A named file that cannot sign, because a field is
  empty, signtool or the library is missing, or the service refuses, stops the build before
  anything is staged.
- `verify-install.ps1` checks, when the Setup it installs is signed, that every `.exe`, `.dll`,
  `.ps1`, `.psm1`, and `.psd1` file in the program folder reads Valid.
- `tools/prepare-release.php` refuses a Setup without a timestamped Authenticode signature, as
  it refuses an unsigned `.rpm`, and refuses one whose signature does not chain to Microsoft ID
  Verified Code Signing PCA 2021, the certificate authority that issues every Artifact Signing
  intermediate and names no publisher. `deploy/windows/installer/code-signing-issuer.crt` pins
  that authority's certificate, and the release reads it at the tagged commit. The release
  checks the chain with keys, not names, because anyone can make a certificate with that name:
  the signer's certificate has to have made the signature over the signed attributes, and each
  certificate the signature carries, from the signer's up, has to be signed by the next one's
  key, until one is signed by the pinned authority's key. The release also computes the Setup's
  Authenticode digest, which leaves out the checksum, the certificate table, and the table's entry
  in the header, and refuses the Setup when that digest is not the one the signature carries or the
  signed attributes do not carry the digest of that content, so a Setup with one byte changed in
  the part its signature covers is refused. The timestamp has to be the RFC 3161 timestamp that
  signtool's `/tr` puts into the signer's unsigned attributes, made for that signature, and the
  time it names has to fall inside the signer's certificate's dates, because Windows takes it as
  the moment of signing. The timestamp is signed data of its own, and the release checks it the
  same way: the timestamping authority's certificate has to have signed the timestamp's signed
  attributes, those have to carry the digest of the timestamp's information, which holds the time,
  the certificate has to be one for timestamping, and its chain has to lead to Microsoft Public RSA
  Timestamping CA 2020, which `deploy/windows/installer/timestamp-issuer.crt` pins and the release
  reads at the tagged commit. So a time changed after the timestamp was made is refused. The pin is
  that authority, valid until 2035, rather than Microsoft's root above it, because the same root
  also issues the code signing authority. When Microsoft timestamps under another authority, the
  release refuses the next Setup with a sentence that names the pinned one; then read the new
  authority's certificate from that signed Setup's timestamp, check that it is Microsoft's and for
  timestamping alone, and put it in the file in a commit of its own. Whether Windows trusts the
  chain today is what the build checked with `signtool verify /pa`.
- The pinned authority issues the certificates of every Artifact Signing customer, so the release
  also pins the publisher. Artifact Signing writes an object identifier under
  `1.3.6.1.4.1.311.97` into the extended key usage of every certificate it issues for one identity
  validation, and into no other customer's, and `deploy/windows/installer/code-signing-identity.txt`
  pins it, so the repository names the publisher without a name. The release reads the file at
  the tagged commit and refuses a Setup whose signer's certificate does not carry that identifier,
  and refuses every Setup when the file pins none. The certificates themselves change every three
  days and keep the identifier. When the identity validation changes, as a renewal of it can, the
  certificates carry a new identifier and the release refuses the next Setup with a sentence that
  names the pinned one. Then read the new identifier from that signed Setup, which is public, with
  `(Get-AuthenticodeSignature <the Setup>).SignerCertificate.EnhancedKeyUsageList` in PowerShell,
  check that the certificate's subject still names the publisher, put the identifier in the file in
  a commit of its own, and tag the release on a commit that has it. The build record and the release's SHA-256 are taken from the
  finished, signed Setup, so the update feed's digest is the signed file's.
- `tools/prepare-release.php` also refuses a Setup whose build record does not list every
  PowerShell script it holds among the signed ones, and names each unsigned script. A record with
  no list of scripts comes from a build that did not look at them, and is refused too.

### Maintenance, upgrade, and removal

Running `setup.exe` over an existing install opens a maintenance page. Repair, upgrade, or
downgrade is preselected, and removal is a second choice with an unchecked child that also
deletes the data root.

- Removal runs the existing install's own uninstaller from its `UninstallString`, then polls
  for its registry key to vanish for 60 s, because the uninstaller copies itself to `%TEMP%`
  and returns at once. The data root is deleted only after that, only after a second
  confirmation whose default is No, and never on a timeout. SECURITY.md "Deleting all data on
  Windows" says what is deleted and what is named as left.
- Uninstalling from Apps and features asks the same question as a checkbox on a page, and acts
  on it after `[UninstallRun]` has stopped the service.
- Setup stops a registered service before either supervisor's removal runs, and the
  uninstaller removes the service before the task. An upgrade runs the old version's scripts,
  so the ordering lives in `setup.exe`.
- Every run removes the program files an earlier version installed and this one does not ship, and
  each folder that leaves empty. Setup's own uninstall log names every file a Setup run put in the
  program folder, and `deploy\windows\program-files.txt`, which the build writes from the finished
  stage, names every file of this version. A file in the first and not in the second goes, through
  `retired-program-files.ps1` from `post-install.ps1`. A file Setup did not install stays, and so
  does everything when either list cannot be read. No `[InstallDelete]` line names a program file.
- An upgrade passes `-KeepStartupShortcut` unless it switches to the Service shape, so the
  user's sign-in setting survives.
- The Service shape's sign-in shortcut, `Tabularr.lnk`, survives an upgrade that stays a
  service, because Setup then runs no service removal. `install-service.ps1 -Uninstall` removes
  it from every profile at uninstall and on a move to the Desktop shape. `install-logon-task.ps1
  -Uninstall` removes `Tabularr Server.lnk` from every profile the same way. Both clear Windows'
  own switch for the shortcut, as DESKTOP.md says.

The wizard names the action from `deploy/windows/installer/version-compare.iss`, the only
Pascal copy of `AppVersion::compare()`. `version-compare-check.iss` compiles a checker that
runs the PHP suite's fixture table through it, and `VersionCompareParityTest` fails when
either table changes alone or the installer declares its own comparator.

The shape page is preselected by `ChooseInstallShape` in
`deploy/windows/installer/install-shape.iss`: an explicit `/SHAPE=` or `/MODE=`, then the
registered supervisor, then the Desktop shape for a fresh install. `install-shape-check.iss`
compiles a checker that runs its cases, and `InstallShapeDefaultTest` fails when a row that
pins the default or the upgrade goes missing.

Leaving the shape page for the service runs `list-library-paths.ps1` from setup.exe, which
writes each library path in `libraries-and-connections.json`, or in `config.json` while there is
no copy yet, to a report, and asks before going on when the
service cannot see one of them. `PathOutOfServiceReach` in
`deploy/windows/installer/service-reach.iss` decides that from the drive letters
`QueryDosDeviceW` finds under `Global\`. `service-reach-check.iss` compiles a checker that runs
its cases and asks this machine for its system drive, and `ServiceLibraryReachTest` fails when
a row goes missing or the wizard stops asking. The lister is the third script the build keeps
in the staged installer folder. NETWORK_STORAGE.md "Setup names the libraries the service
would miss" covers what the user sees.

A new service always gets NetworkService from `post-install.ps1`, and a service an update keeps
stays on its account. NETWORK_STORAGE.md "The account a new service runs as" covers what the account reaches.

A downgrade first runs `bin/check-downgrade.php` against the data root. It compares the
database and config schema versions on disk with the target build's, which `build-installer.ps1`
reads from `SchemaMigrator` and `ConfigSchema` with the target's `MIN_SUPPORTED_VERSION`. On newer
data its report names the backup the older build will offer to restore, picked by the offer's own
rules, from a schema the target opens and brings up to date, in the backup folder or still
waiting in the `.backup-working` folder beside the database, by when it was made, by which update, and
by its folder, and leaves its file name to the offer page, or says there is none, and what is lost, and the
wizard shows the report's lines as lines and asks whether to install anyway, with No as the default. A check that cannot finish
asks too. A silent install stops in both cases unless `/FORCEDOWNGRADE` is present.
DATABASE_RESTORE.md "Going back to an older version" has what the older build then does.

## The macOS app

A release's `Tabularr.app` and `Tabularr-<version>.dmg` are put together on the Linux build rig
from the window a Mac with Apple silicon builds, because the signing identity stays on the rig. The
window links against the macOS SDK, whose license ties it to Apple hardware, so it is compiled on a
Mac, the project's own or GitHub's macOS runner, with the Rust version
`desktop/rust-toolchain.toml` pins and no warning allowed in Tabularr's own crate, as DESKTOP.md
"The Rust toolchain" says. The rig lays the files out, signs them, and packs them.

| Where | Command | Makes |
|---|---|---|
| Mac | `.github/ci/runtime-build.sh macos-window <out>` in a checkout of the release commit, or the Runtimes workflow, `.github/workflows/runtimes.yml`, on that commit once it is on GitHub | the window `TabularrShell` and the agent's launcher `launcher/Tabularr` |
| Rig | the SHA-256 of each file compared with the Mac's, or `sigstore verify github` on each file the runner built, as "The macOS and arm64 runtimes" says | nothing, and a file that fails is not used |
| Rig | `deploy/build.ps1 -Target release`, which runs `stage-payload.sh` and `sign-app.sh --server` | `tabularr-<version>-macos-arm64.tar.gz`, signed |
| Rig | `deploy/macos/assemble-app.sh --payload <tarball> --window TabularrShell --launcher Tabularr` | `Tabularr-<version>.app.tar.gz`, not signed |
| Rig | `deploy/macos/sign-app.sh --app Tabularr-<version>.app.tar.gz` | `Tabularr-<version>.signed.tar.gz` |
| Rig | `deploy/macos/assemble-app.sh --signed-app Tabularr-<version>.signed.tar.gz` | `Tabularr-<version>.dmg` |
| Rig | `deploy/macos/sign-app.sh --image Tabularr-<version>.dmg` | the same image, signed, notarized, and stapled |

`deploy/macos/build-app.sh --payload <tarball>` builds the same app and image on a Mac, and builds
the window with cargo unless `--window` names one. `assemble-app.sh` writes the `Info.plist` that
`build-app.sh` writes, read from that script, and checks every Mach-O file against its
`MINIMUM_MACOS` with `deploy/macos/macho-minimum.py`, because no `otool` runs on Linux. The runtime
cannot run on the rig, so `.github/ci/runtime-checks.sh` runs `check-update-keys.php` on it on the
Mac, against the checkout, in place of the run `build-app.sh` makes there.

- The bundle is `Contents/MacOS/Tabularr`, the window, `Contents/Resources/server`, the
  tarball's `tabularr/` folder, and `Contents/Resources/Tabularr.icns`, the tarball's server
  bundle icon. `brand/logo/icons.py` writes it as `desktop/icons/icon.icns`, so the window and
  the server bundle show one drawing and a logo change reaches both.
- `Info.plist` names the bundle `com.tabularr.tabularr`. `CFBundleShortVersionString` is the
  version's first three numbers and `CFBundleVersion` its build number.
- The app starts on macOS 15 and later, the oldest release Apple still patches. The script's
  `MINIMUM_MACOS` is passed to cargo as `MACOSX_DEPLOYMENT_TARGET` and written as
  `LSMinimumSystemVersion`, and the build stops on any Mach-O file in the bundle, executable or
  not, with a slice whose `LC_BUILD_VERSION` names a newer macOS. The Homebrew formula's
  `depends_on macos: :sequoia` states the same release, and `MacosPayloadTest` holds the two
  together.
- On a Mac, every Mach-O file in the server, executable or not, is signed ad hoc, then the bundle,
  because Apple silicon runs nothing unsigned. That build is not notarized. `assemble-app.sh` signs
  nothing, because `sign-app.sh --app` signs every file with the Developer ID, which "Developer ID
  signing" below describes.
- The `.dmg` holds the app and a link to `/Applications`, compressed with `hdiutil`, and
  `deploy/macos/dmg-window.DS_Store` as the folder's `.DS_Store`, which lays out Finder's
  window: 600 by 360 points with no toolbar or sidebar, and 128-point icons with Tabularr on the
  left and Applications on the right, so a person drags from left to right. Without it Finder
  sorts the two icons by name and puts Applications first. `deploy/macos/dmg-window.py` writes
  the file with Python's standard library alone, so the layout changes in that script and the
  build needs neither Python nor Finder. `MacosDiskImageWindowTest` reads the file's records as
  Finder does and holds them to the names in the image's folder.
- On the rig, where `hdiutil` does not run, `assemble-app.sh --signed-app` makes the same folder in
  a Fedora 43 container pinned by digest: `mkfs.hfsplus` makes an HFS+ volume named Tabularr,
  Mozilla's libdmg-hfsplus, pinned by commit and SHA-256, adds the folder to it keeping each file's
  mode and adds the link to `/Applications`, and its `dmg build` writes the compressed UDIF image, as
  Mozilla makes Firefox's disk image on Linux. The script asks it for zlib, which `hdiutil` packs
  with too, because `tools/prepare-release.php` reads the app's build, commit, and server tarball
  out of the image, and the PHP that runs it unpacks zlib without a further extension. Left to
  itself, `dmg build` packs with bzip2, and the tool then refuses the image as "holds an app of no
  known build". The image of 0.3.0-beta's app was 210.9 MB with zlib and 197.8 MB with bzip2, and
  the one `hdiutil` made was 225.0 MB.

A `.dmg` downloaded in a browser carries the quarantine flag. A released image is notarized, so
its first open asks only whether to open an app downloaded from the internet, with an Open button.
A build that is not notarized, such as this ad-hoc one, is refused on its first open and again for
every new version, and the person opens System Settings → Privacy & Security and chooses Open
Anyway, which asks for an administrator's password. The window's first start copies
`Contents/Resources/server` out of the bundle and registers the agent from the copy, so macOS
shows its background notice once, and it asks whether Tabularr may send notifications while the
first window is in front, because macOS 27 turns away that question from an app in the
background without showing it. DESKTOP.md "macOS" covers the window.

### Developer ID signing

A Developer ID build signs every Mach-O file with the hardened runtime and notarizes the
`.dmg`, so a downloaded image opens with no Open Anyway. Every released image is one. The private
key stays on the Linux build rig, where `rcodesign` signs. On the route of "The macOS app" above
everything after the window's build runs on the rig. A build on a Mac crosses between the Mac and the
rig twice, in the four steps below, which take about 12 minutes, of which Apple's notary service
takes about 4.

| Where | Command | Makes |
|---|---|---|
| Mac | `deploy/macos/build-app.sh --payload <tarball> --app-only` | `Tabularr-<version>.app.tar.gz`, signed ad hoc |
| Rig | `deploy/macos/sign-app.sh --app Tabularr-<version>.app.tar.gz` | `Tabularr-<version>.signed.tar.gz` |
| Mac | `deploy/macos/build-app.sh --signed-app Tabularr-<version>.signed.tar.gz` | `Tabularr-<version>.dmg` |
| Rig | `deploy/macos/sign-app.sh --image Tabularr-<version>.dmg` | The same image, signed, notarized, and stapled |

- `sign-app.sh` reads the identity from a file outside the repository, named by
  `TABULARR_SIGNING_IDENTITY`: the PEM key, the certificate, its common name, the Team ID, and
  the App Store Connect API key. It checks that the four agree and prints none of them, because
  an individual's certificate carries their legal name.
- It runs only on Linux. `rcodesign` on Windows matches a scoped setting against a path spelled
  with backslashes, so the nested code loses its hardened runtime and entitlements with no
  error.
- It adds the server bundle `deploy/run-app.sh` would build, as
  `deploy/macos/server-bundle/Tabularr.app` in the app's server, with the app's version in its
  `Info.plist`. `run-app.sh` copies that bundle byte for byte into the data root, checks it
  with `codesign`, and never signs it again. When the copy does not verify, it runs the bundle
  where it is once `codesign` accepts it there, and only a program folder with no signed bundle,
  or one that `codesign` refuses, gets a bundle built and signed ad hoc, which the Mac window
  does not open.
- The window and the agent's launcher take the hardened runtime with no entitlement. Both
  copies of `frankenphp` take `deploy/macos/entitlements/server.plist`. Any other Mach-O file
  stops the build until its entitlements are decided.
- The server's one entitlement is `com.apple.security.cs.allow-jit`, for PCRE's JIT. Without it
  the hardened runtime refuses the JIT's memory, PHP warns on the first `preg_*` call and runs
  every pattern interpreted, measured at 16 times slower on macOS 27. The macOS runtime
  loads only system libraries and sets no `DYLD_` variable, so it takes no other entitlement.
  FrankenPHP's release has no FFI. The runtime built here carries it, and no code uses it on macOS.
- Each `rcodesign` run writes to a log that reaches the console only on a failure, with every
  line naming the identity removed.
- The image goes to Apple's notary service, and `sign-app.sh` waits for the verdict, asking
  again when a wait ends without one. It staples the ticket only on Accepted, because
  `rcodesign`'s wait exits 0 whatever the verdict.
- `--for-notarization` makes `rcodesign` refuse a certificate Apple did not issue and any
  setting notarization rejects, before anything is signed.
- `build-app.sh --signed-app` checks that every Mach-O file carries the hardened runtime and
  one Team ID before it makes the image, and signs nothing.

A Developer ID changes what macOS keys a privacy answer to. An ad-hoc signature has no Team
ID, so macOS ties a Files and Folders or Network Volumes answer to the code itself, and a new
build asks again. A Developer ID ties it to the identifier and the Team ID, which every build
keeps.

The Homebrew tarball is signed on the rig as well, because the Mac window opens only a Server that
carries the Developer ID, and the Mac app above is built from the signed tarball.
`deploy/macos/sign-app.sh --server tabularr-<version>-macos-arm64.tar.gz` signs the tarball's
`frankenphp` and adds the server bundle with the tarball's version, both with the hardened runtime
and the server's entitlements, and puts the signed tarball in place of the one given.
`deploy/build.ps1` runs it right after `stage-payload.sh` when `TABULARR_SIGNING_IDENTITY` names
the signing file, before the build record describes the tarball, and with `-Target release` it
refuses to start without that file or without `rcodesign` in the rig, which `-Rcodesign` names.

- `tools/prepare-release.php` reads the tarball as a stream and refuses it unless its `frankenphp`
  and the bundle's executable carry a Developer ID Application certificate, the hardened runtime,
  and one Team ID, and the bundle carries its seal, `_CodeSignature/CodeResources`. It reads the
  team from the signer's certificate in the signature, which must be a Developer ID Application
  certificate issued by the Developer ID Certification Authority, and refuses a code directory that
  names another team than that certificate. It also refuses a tarball signed by another team than
  the Mac app's disk image, because the Mac window trusts only a Server of its own team.
- Homebrew installs the tarball's files as they are, so the signatures reach the Cellar byte for
  byte, and the formula's test asks `codesign` about both.
- `build-app.sh` removes the tarball's bundle from the app before it signs ad hoc, because an
  ad-hoc signature of its `frankenphp` would break the bundle's seal. `sign-app.sh --app` adds the
  app's own.
- A Developer ID keys every privacy answer to the Team ID and the identifier, so the first signed
  release asks a Homebrew user once more for each protected place, and later releases keep the
  answers.

An upgrade is Quit, then a new app dragged over the old one, because Finder refuses to replace
an open app. The Server keeps running meanwhile from its copy, which is outside the bundle so
that Finder can replace it. The new app's first open copies the new Server and registers the
agent again, which restarts it on the new version.

## Media tools

No package bundles FFmpeg, MediaInfo, or MKVToolNix, except the image. Linux installs them
from the distribution. Windows downloads official upstream builds on demand, which keeps the
patch cadence upstream and creates no redistribution obligation.

dovi_tool, which Convert Dolby Vision Profile 7 to 8.1 runs, is in no distribution and not in
Homebrew's core, so the catalog pins its release build for Windows x64, for Linux on x86_64
and on arm64, whose builds are linked statically against musl and run on every distribution,
and for macOS, whose build is universal. The Install button on Settings → Media Tools installs
it on all four, through `tar` on Linux and macOS, and the image takes the build of its
architecture in a stage of its own, checked against the same SHA-256 with `ADD --checksum`.
Install Everything Missing, the installer's checkboxes, and the health checks leave it out,
because only that task needs it, and the task names it when it refuses to start without it.

The speech language model, which Set Languages of Undetermined Audio Tracks listens with, is
sherpa-onnx's `sherpa-onnx-vad` and `sherpa-onnx-offline-language-identification` with Silero VAD
and the int8 Whisper base model, and no package and no image carries it: the Install button on
Settings → Media Tools installs it on the same four systems, only when a person presses it. The
catalog pins each system's sherpa-onnx `.tar.bz2` by its GitHub digest, keeps the two programs and
the libraries they load (`ToolDownload::$keep`), and downloads the three models beside them as
pinned files (`ToolDownload::$files`), each checked by size and SHA-256 before the package is
activated. GNU tar runs `bzip2` for the archive, which the image installs for it, and 7-Zip on
Windows unpacks it in two passes. The Windows archive is the MT build, linked with the C++ runtime,
so it needs no Visual C++ Redistributable, and it holds onnxruntime beside the programs, where
Windows looks before the older copy some Windows versions keep in System32.

`bin/install-tool.php` is the one implementation. The installer's three checkboxes run it from
`post-install.ps1`, before the service starts and with `PHPRC` set. The buttons on
Settings → Media Tools queue the [Install External Tools](../site/content/manual/system-tasks/install-external-tools.md) task, which wraps the same
`ToolInstaller`, and Install Everything Missing posts an empty package, meaning all three.

- `App\Tools\Provisioning\ToolDownloadCatalog` pins each package's version, versioned URL,
  SHA-256, archive format, and executable layout. A "latest" alias is never pinned.
  `ExternalToolDeploymentVocabularyTest` holds `tabularr.iss` and `verify-install.ps1` to it.
- Every file of a package is downloaded into `<data root>/tools/.downloads/`, named by its package
  and its pinned SHA-256, and stays there when the connection drops, the run is stopped, or the
  process ends. The next install asks the server for the rest with a range, and downloads no file
  again that is whole. The size and the SHA-256 are checked over the whole file, and a file that was
  continued and fails is downloaded once more from its start before the install fails. A server that
  knows no ranges, or that offers a file of another size, gives the whole file instead.
  `UnfinishedDownloads` owns the folder and lets one install use it at a time, and
  `UnfinishedDownloadsDuty` deletes what nobody goes on with.
- A download has no time limit, because the largest package is over 200 MB and the limit would
  depend on the connection. `CurlToolDownloader` gives up once less than 1 KB arrives in each second
  of a whole minute.
- The download is verified before extraction, extracted under
  `<data root>/tools/.staging/`, normalized to the catalog's layout, and renamed into
  `<data root>/tools/<package>/`. `.installed.json` records what was installed, so a repeat run
  exits without network while that version's programs are all in the package folder. A copy
  whose program is gone, as an antivirus that quarantines a fresh `ffmpeg.exe` leaves it, is
  installed again, because the marker alone does not say the program is there.
- `7za.exe` extracts `.7z`, `.zip`, and, in two passes, `.tar.bz2`. The build fetches it from two pinned downloads. Its
  `License.txt` ships beside it. Both are pinned too, and the build checks them on cache hits.
- The install bumps `CacheNamespace::CONFIG_GLOBAL`, because `ToolAvailability` caches every
  location there. The cached locations are also keyed to the size and modification time of each
  program Tabularr installed, and a location read from the cache is used only while its program
  is still there, so a copy an antivirus empties or deletes stops reading as ready at once, and
  Settings, Media Tools offers to install it again. A copy Tabularr installed that holds 0 bytes
  is never one that runs.
- Installing all three skips a package the system already provides, because a managed copy
  would shadow it. A named package installs regardless.
- The script asks `ToolDownloadCatalog::downloadOnThisHost()`, which answers a download only where
  the catalog offers the package on this system, as the Install External Tools task asks
  `offersOnThisHost()`. On Linux and macOS it downloads no FFmpeg, MediaInfo, MKVToolNix, or
  Tesseract program, and says "install-tool: Tabularr downloads no MediaInfo; install it with this
  system's own packages" and exits 0, because the catalog pins only their Windows builds.

`App\Core\Process\ToolLocator` resolves a blank `tools.*_path` by looking in the managed
directory, then on `PATH`, then in the well-known Windows folders. A managed copy whose program
file is empty, as an antivirus leaves one, is passed by, so the search goes on to `PATH` rather
than name a program that cannot run, and when nothing else is found Settings, Status and
Settings, Media Tools name the empty file. A tool found on `PATH` keeps
its bare name, and any other is named by absolute path, because the OS would not find it. A
configured path is used as given when `ToolPathTrust` allows it, and otherwise nothing runs.
[SECURITY.md](SECURITY.md#a-tool-path-names-a-program-an-administrator-chose) has the rule.

### Why only the image carries them

Leaving the tools out of every other package is a choice rather than a licensing obstacle.
Shipping copies would make this project the redistributor of three upstreams, inheriting
their CVE re-releases, their source-offer obligations, and a much larger antivirus surface,
to save a download the Windows installer does with one checkbox. The Windows installer and
the button on Settings → Media Tools instead fetch each project's own official build, check
it against a recorded SHA-256 before unpacking anything, and keep it in the data root, so a
Tabularr upgrade does not download it again.

### A Debian host that turns Recommends off

The `.deb` names the three tools and `inotify-tools` as `Recommends:`, so `apt install` pulls
them in, but not on OpenMediaVault or on any other Debian host that turns Recommends off. OMV ships `/etc/apt/apt.conf.d/99openmediavault-norecommends`, which
sets `APT::Install-Recommends "false"` for the whole machine. The documented command is
still the right one, but on such a host it lands with no ffmpeg, no mediainfo, no mkvmerge,
and no inotify-tools, which is the result `dpkg -i` gives, from a command that looks
correct. The install does not hide it: the closing report names every tool that did not
arrive and ends with one line you can paste, listing only the packages you are missing:

```sh
sudo apt-get install ffmpeg mediainfo mkvtoolnix inotify-tools
```

Tabularr says the same thing later, in case that report has scrolled away: each missing tool
is a warning on Settings → Status and in the topbar badge. Settings → Media Tools gives the
commands that install them on this distribution, `apt` on Debian and Ubuntu and `dnf` on
Fedora, Rocky, AlmaLinux, and RHEL 8 and 9, the same ones the `.rpm` install report prints. It is
not fatal, because the library still indexes and browses, and only enrichment, processing,
and per-path filesystem monitoring wait for the packages. The tools stay `Recommends:` on
purpose: a host that switches Recommends off is stating a preference, and this package does
not override it, only refuses to be quiet about the consequences.

## Updates

A packaged build follows `https://tabularr.com/updates.json`, `AppVersion::UPDATE_FEED_URL`, a
signed static file in the website's `public/` folder. Install Update installs what it finds by the
route `UpdateInstaller::route()` names for the installation:

| Route | Installation | What Install Update does |
|---|---|---|
| `WindowsSetup` | The Windows Service shape on an administrator's or Windows' own account | Downloads and checks `setup.exe` and runs it silently. |
| `WindowsPrompt` | The Windows Desktop shape | Downloads and checks `setup.exe` and starts it through Windows' administrator prompt, with `deploy/windows/start-update.ps1`. |
| `WindowsTray` | A Windows service on an account that is not an administrator | Downloads and checks `setup.exe` and asks the Tabularr tray icon of a signed-in person to check it and start it through Windows' administrator prompt, or names the file for the person to run when nobody does. |
| `LinuxPackage` | The .deb, the .rpm, and the Arch package | Asks the root updater, `deploy/tabularr-update.php`, which downloads, checks, and installs the package itself. |
| `MacApp` | The Mac app | Downloads and checks the disk image and starts `deploy/macos/update-app.sh`, which checks the app's signature and notarization and swaps the app. |
| `None` | A container, the Homebrew server, and a Linux package without the root updater's watch | Shows this host's commands. |

The Updates card says in one sentence what Install Update does on the installation before anyone
chooses it. `tools/prepare-release.php` writes the release list from the built packages, so no
hash or size is typed by hand, and the maintainer signs it.
[VERSIONING.md "Publish a release"](VERSIONING.md#publish-a-release) has the steps.

The document is `{"payload": "<base64>", "signatures": ["<base64>"]}`. The signatures are
OpenSSH's, over the payload's bytes, in the namespace `tabularr-update-feed`. They are in the same
file as the list, so no cache can hold one without the other. `App\Updates\UpdateFeedVerifier`
refuses a feed that:

- carries no signature of a key in `src/Updates/release-signing-keys.txt`, or one that does not match;
- is signed only by a key older than the newest one this install accepted a feed from;
- says in `issued` that it is older than the newest feed accepted from the same key.

A refused feed is never parsed. Nothing is offered, what an earlier feed offered included, and
nothing is downloaded. The card and the health issue `updates.feed_refused` give the reason until a
feed passes. `updates.state.accepted_feeds` in the main database holds the newest `issued` of each
key. It is replaced only while it is the record the feed was judged by, so two checks at once never
bring back an older feed, and a feed is not used while it cannot be read or written. The time is kept per key, so a list
with a date far ahead, from a wrong clock or a stolen key, binds only the key that signed it. A
settings import never writes the record. A restored backup brings its own.

The payload is one JSON document with a `schema` number, the time it was `issued`, and one block per
channel. A block holds the version, the date, the notes URL, and the files, keyed by
`App\Core\ReleaseFile` value. `before_you_update` lists, for each version, the titles of its
CHANGELOG `### Before You Update` entries, which `tools/prepare-release.php` reads, and the card
shows those of every version it skips above the install button. A release with no file for a platform is still announced there. A
channel that is not listed has no release, which is how a withdrawn one stops being offered.
`App\Updates\UpdateManifestParser` still checks every field: a file needs an HTTPS URL of plain
characters, a 64-hex SHA-256, and a plausible size, or it is dropped while the release is still
announced.

No failure to read the feed is louder than a notice, and a scheduled check that fails still
completes, because a feed that stays broken is met every day. The card shows the reason, and a
check someone pressed for ends red.

| Piece | Behavior |
|---|---|
| `updates.feed_url` | Empty follows the website's feed in a packaged build and no feed in any other tree, so a checkout and a test run ask nothing. `off` stops every check. A URL is followed, and it has to serve the signed feed. |
| `updates.channel`, Update Channel | Empty means the build's own channel, `AppVersion::channelKey()`. It is chosen in the This Install section of Settings → General, which shows it only while a feed is configured. |
| [Check for Updates](../site/content/manual/system-tasks/check-for-updates.md) | A daily system schedule at 06:00 and a button. It reads the feed and records `updates.state.*` rows. Disabling the schedule row is how an operator turns checking off. |
| [Install Update](../site/content/manual/system-tasks/install-update.md) | Never scheduled. It re-reads the feed and its signature and refuses while another task runs. On Windows and the Mac app it downloads to `<data root>/runtime/updates/`, verifies the SHA-256, and starts Setup or `update-app.sh`. Setup gets `/VERYSILENT` from a service, which runs it where nobody could see a window, and `/SILENT /NOCANCEL` from `start-update.ps1` and the tray icon, so it shows its progress to the person who allowed it. On a Linux package it asks the root updater and downloads nothing itself. |
| Settings → Status | One line, one dot beside the version in the settings sidebar, and a dismissable reminder in the top bar's health badge on every page, which `UpdateAvailableHealthCheck` gives with a link to the release's notes, or to the website's changelog when the feed names none. Its fingerprint is the new version, so a dismissal holds until a check finds a newer release, and an installed update clears it. Where the app cannot install the release, `HostPackageManager::appUpdate()` gives this host's commands. An install of the package whose own apt, dnf, or zypper configuration has the package repository turned on, which `AppPackageRepository` reads at each call, gets its package manager's. Any other gets commands that start with `cd "$(mktemp -d)"`, so the download lands in a folder only the person's account can write to and the file that is checked stays the file that is installed, then the exact file the feed names, and a command that compares the download with the SHA-256 the feed names before it installs it, joined to the install by `&&`, so a host that serves another file installs nothing. The last check keeps that SHA-256 in `updates.state.file_sha256`, and a record without one names the download page in place of commands. |

- Both requests pass `secure_transport` to `HttpClient`, which verifies the certificate
  whatever the TLS setting says and pins every redirect to HTTPS.
  `HttpClientSecureTransportTest` holds it.
- The download of an update has no time limit as a whole, because the Mac's disk image is about
  200 MB and a slow connection makes it long while it still moves, and Install Update has none
  either. It is given up once less than 1 KB arrives in each second of a whole minute, which
  `SettingsRegistry::DOWNLOAD_STALL_SECONDS` holds for the tool downloads too, and the card then
  says that the download stood still for a minute. It starts over from the first byte, because
  bytes nothing checked are not trusted. The root updater does the same for a Linux package, says
  `started` with the time every 15 seconds while it downloads, and `LinuxRootUpdate` waits for it
  as long as it does, giving it up only after 10 minutes without a word. `tabularr-update.service`
  has no start time limit for the same reason.
- The running-task census exists because the task worker is a detached process. A worker
  still executing from the program folder makes Windows defer the file replacement to a reboot
  that `/NORESTART` never asks for. A census that fails also refuses.
- A job that starts between the census and the service stop is not covered, and the window is
  a few seconds.
- `setup.exe` checks the machine before it stops anything and writes the answer to
  `<data root>/runtime/updates/setup-outcome-<version>.txt`, which `/UPDATEOUTCOME=` names. The apply
  task waits for it. A refusal is the task's failure, with Setup's reason, and the update card
  shows it until another version runs or another update starts. `setup.log` beside it is Setup's
  own log.
- `setup.exe` started with `/UPDATEOUTCOME=` refuses a file that holds an older version than the
  installed one, build number included, whatever the data would allow, because the feed promised a
  newer one. Only the updater names that parameter, so a person who runs Setup by hand can still
  go back a version. `UpdateNeverDowngradesTest` holds it.
- `setup.exe` is started with none of the app's handles. The service's output pipe among them
  keeps WinSW alive after the service stops, with its program and its log open, so Setup could
  not register the service again.
- The apply task writes its terminal state immediately after that, because `setup.exe`
  stops the service seconds later. `SystemTaskOutcome::$goesOnAs` then titles the notification and the
  Events row "Tabularr is updating" rather than "finished". An open window comes back by itself, a page in
  a browser does not, and Last Update on the Status page of the new version says how the update went.
- The Desktop shape's task runs unelevated, and Windows refuses to start an elevation-manifested
  executable from it with error 740, so `deploy/windows/start-update.ps1` starts the checked
  `setup.exe` with the `runas` verb, which shows Windows' administrator prompt in the person's
  session. It does that from a one-time task of the signed-in person, `Tabularr Update`, which
  removes itself first, because the server runs in `TabularrRun.exe`'s job object, Setup ends
  `TabularrRun.exe` when it removes the Desktop task, and an elevated Setup started inside the job
  would end with it, halfway and with the task already removed, as a Windows 11 lab guest showed.
  The server's copy waits until Setup or the task has written the outcome file, because the app
  reads that copy's end as Setup's. An answer of No is error 1223, which `Process.Start` reports
  and Windows PowerShell 5.1's `Start-Process` does not, and the script writes it to the outcome
  file as a refusal, so the card says nothing was installed. After post-install.ps1 has registered
  the Desktop task again, `StartDesktopAgainAfterInAppUpdate()` starts it and the tray, because
  Inno Setup runs `[Run]` entries before `ssPostInstall`.
- A service on an account that is not an administrator holds no elevated token and runs in no
  person's session, so it has no prompt to show. `WindowsTrayUpdate` writes a request into the
  update folder's `tray` folder, and the tray icon of each signed-in person, `TrayUpdate.cs`,
  checks the file with `deploy/windows/check-update-file.php` and starts it through the prompt, one person at
  a time, and only a person at a screen. post-install.ps1 lets INTERACTIVE read the update folder and add its own files to the
  `tray` folder, for the Service shape only. When nobody starts Setup, the task names the checked
  file by path, with each person's answer. SECURITY.md "Updates from a service that is not an
  administrator" has the rest.
- Every Setup closes the tray icon of every signed-in person before it replaces the files, and its
  sweep writes the session and the account of each icon to `closed-tray-icons.txt` in Setup's
  temporary folder. Once post-install.ps1 finished, `StartTrayAgainInOtherSessions()` runs
  `deploy/windows/start-tray-again.ps1`, which registers a one-time task `Tabularr Tray Icon <SID>`
  for each account through `deploy/windows/person-task.ps1`, Interactive and Limited, whose action opens the tray's Startup shortcut through
  `explorer.exe`, starts it, waits until it ran, and removes it. A task left behind by a Setup ended
  halfway runs two minutes later and Windows deletes it, because its one run time has passed. A Setup
  in session 0 starts no program in a person's session itself, so without the task the service's own
  update on Local System leaves every icon closed until the next sign-in. Setup's own session is left out
  when the finish page or an update Tabularr started there starts the icon itself. The same sweep
  writes each open window to `open-windows.txt`, and `OpenWindowsAgain()` opens them again at Setup's
  end, as DESKTOP.md "The window after an update on Windows" says.
- A Linux package installs `tabularr-update.path` and `tabularr-update.service` with the root
  updater, `deploy/tabularr-update.php`, run by the package's own FrankenPHP. The path unit
  watches for `/run/tabularr/update-request`, which only the service account and root may write,
  in the runtime folder `tabularr.service` owns, and starts the one-shot service as root. The
  request holds the channel and a random token, and nothing else of it is read. The updater
  reads `updates.feed_url` from the data root's `config.json` and refuses to run while it is
  `off` or not HTTPS, reads the signed feed with the package's `release-signing-keys.txt`, refuses
  it as `UpdateFeedVerifier` does, with its own record of accepted feeds in
  `/var/lib/tabularr-update/accepted.json`, and takes the channel's release only when it is newer
  than the installed package. It installs that version from the package repository where apt or
  dnf offers it, and otherwise downloads the file the feed names into `/var/cache/tabularr-update`,
  a folder only root can open, checks its SHA-256, and installs it with apt, dnf, zypper, or
  pacman. It writes `started`, `checked`, `refused`, `failed`, or `installed` with the token to
  `/run/tabularr-update/outcome-<installed version>.txt`, which `LinuxRootUpdate` reads. It costs
  nothing at rest, because only the path unit's inotify watch exists between updates, and
  [SECURITY.md "The root updater"](SECURITY.md#the-root-updater) holds its trust boundary.
- The Mac app's server finds the app it came from in its copy's `app-location` file. Install
  Update downloads the disk image the feed names, checks its SHA-256, and starts
  `deploy/macos/update-app.sh` from the copy in a session of its own. The script refuses an image
  whose app is not signed by the installed app's Developer ID team, fails
  `codesign --verify --deep --strict` against that team, is not accepted by `spctl` as notarized,
  or carries another version than the feed named. Then it copies the new app beside the old one,
  checks the copy's signature too, because `ditto` can leave out the files a nearly full disk has no
  room for and still answer 0, quits the window, swaps the two folders in one step, and starts the
  new app, whose first start copies its server and registers the agent again.
- The app comes back as it was. `desktop/src/on_screen.rs` writes whether the running app has a
  window or only its menu bar icon, the script reads it just before it quits the app, and it starts
  the new one with `--after-update=window`, `menu-bar`, or `nothing`. With `nothing` the app sets its
  server up and ends without a window or a menu bar icon. Whichever it was, an app whose new server
  does not come up opens its window and says why, because nobody would learn of it otherwise. The old
  app, opened again when the swap fails, comes back the same way.
- The script names a full disk, with the space the copy needs and the space that is free, and a
  folder this account may not write to, because it finds out both before it copies. A copy that fails
  for another reason gets a sentence that names none.
- An app that another account of the Mac installed is replaced, but its old version cannot be
  deleted by this account, so it stays beside the new one as `.Tabularr.app.old-<pid>` or
  `.Tabularr.app.update-<pid>`. `OldMacAppSearch` looks for it on the disk each time the Status page
  is drawn, so *Last Update* says where it is and how to delete it for as long as it is there.
- An app that was moved or renamed since it opened is found by the inode `app-location` holds. An
  app with no Developer ID signature, such as a local build, is refused, because there is nothing to
  compare with.
- The `updates.state.*` rows are on the settings bundle's non-portable list.

### The release signing key

`deploy/release-signing/signing.ps1 key-new` makes two OpenSSH Ed25519 keys under the name
`releases@tabularr.com`, the active one and a spare. The maintainer runs it in a terminal, because
it asks for a passphrase for each, and the two must differ. `ssh-keygen` makes the keys and signs
with them in the rig. Each step with `-Backup` names the drive's label, says when the drive is a
fixed one of the PC, and asks before it goes on. The app and everyone else check with their own tools: the app with
OpenSSL, the only Ed25519 every bundled runtime has, and a person with `ssh-keygen -Y verify`.

| File | Holds |
|---|---|
| `/root/.tabularr-release-signing/keys` | The secret halves that sign, each locked by its passphrase, and every public half |
| `state.json` beside it | Which keys sign, which is the spare, and the time of the last list each signed |
| `public/`, copied by `key-publish` | `src/Updates/release-signing-keys.txt`, the two keys a build trusts, and `site/public/release-keys.txt`, which a person checks a download with |
| The backup | Every key that signs, and the spare, whose secret half is nowhere else |

Every step that makes a key takes `-Backup`, a folder on a USB stick or another disk and never the
root of a drive. It writes the whole backup, and opens and signs with every key in it, before the
home changes. A step that stops part way is run again, and goes on from the backup it wrote. The
home and a backup carry the step they are at, and their keys are compared, so an older backup or
another home's is refused. The spare is made in memory and never reaches this PC's disk. A
guard below every check refuses a write outside the home, the named backup or release, and the run's
own temporary folder, and refuses any program but `ssh-keygen`. A link is refused as the home, the
release, the backup, a folder above the backup, or a file the step reads in it. A file that is no key
of the step the home is at stops it, because it may be a key no backup has. Closing the terminal
removes the temporary folder. `key-check` opens a second copy of the backup, and
`key-restore` puts a backup on a computer that lost its home.

`UpdateSigningKeysTest` holds the repository to two keys, and every build runs
`deploy/check-update-keys.php` first, so no package ships a feed it cannot check. Nothing overrides
the list. A lab build commits throwaway keys on a branch that never lands, and
`tools/prepare-release.php` refuses a tag whose keys are not the release keys.

`key-replace` makes the spare the active key and makes a new spare. `key-publish`, a commit, and a
release follow it, and the next build trusts the new pair.

| The old key | What signs | What an install does |
|---|---|---|
| Is safe | Both keys sign the feed until the next replacement. The newer one alone signs the downloads | An install with the older pair already trusts the spare. Once it reads a feed the spare signed, it refuses one the old key alone signed |
| May be in someone else's hands, with `-Stolen` | The spare alone | The same, so the old key is shut out at each install's next check. `release-keys.txt` no longer lists any key that signed on this PC, because a theft takes them all |

An install two replacements behind knows neither key. Its card says so, and that version is updated
by hand from the releases page, which the website's host does not serve.

`signing.ps1 sign` signs a release that `tools/prepare-release.php` wrote. It refuses when:

- this PC's clock is more than two minutes from the time `https` hosts give, or none answers;
- the time is not later than the last list one of its keys signed, here or in the served feed;
- the repository's key list is not this home's;
- a file of the upload folder is not the one `SHA256SUMS` lists, or is missing from it;
- the release list does not offer this release, or names another file than the upload folder holds;
- the folder is a dry run and the key is the real one.

It writes `SHA256SUMS.sig`, `IMAGE-DIGEST`, `IMAGE-DIGEST.sig`, and the signed
`site/public/updates.json`. The files beside the downloads are signed in the namespace
`tabularr-release`, so their signature opens no feed.

A signed `SHA256SUMS` cannot pass for another release's, because the name of every package in it
carries the full version, build number included. A list of 0.1.0 names no file of 0.2.0, and a 0.1.0
package renamed to a 0.2.0 name has no line in it. The two source archives have one name in every
release, and stand beside the versioned names in the same list. `IMAGE-DIGEST` names the image, the
release, and the version as well as the digest, and `tools/prepare-release.php verify` compares all
four with the release it checks. The feed's own payload names each file's version, hash, and size.

Not covered: a host that goes on serving the newest feed it has, or none, hides a newer release. A
feed that expired would close that, and somebody would have to sign it again on a schedule.

## Building the packages

Every package builds from a full clone. A released package also carries a TMDB and a TheTVDB key
that belong to the project, and they are not in this repository. `--without-provider-keys` builds
without them. Such a package works, and a TMDB or TheTVDB connection in it asks for a key of your
own, which both providers give out free.

A package you build asks the website's update feed and offers the official release, which replaces
your build if you accept it. Set `updates.feed_url` to `off` in `config.json` to stop the check.

The Windows and macOS builds download the runtime that `deploy/frankenphp.json` pins. FrankenPHP can
replace a file of its release under the same tag, and then the build takes the pinned file from
[this project's release](https://github.com/tabularr/tabularr/releases) of the version you build. It
takes no file with another SHA-256. The same release holds the sources and the license texts of both.

On Debian 13 or Ubuntu 24.04, these commands build the `.deb` into `deploy/debian/dist`:

```bash
sudo apt-get install -y git curl ca-certificates unzip podman binutils dpkg-dev
git clone https://github.com/tabularr/tabularr.git
cd tabularr
sudo deploy/linux/build-frankenphp.sh
sudo deploy/linux/build-desktop.sh
curl -fsSLo composer.phar https://getcomposer.org/download/2.11.2/composer.phar
echo "dd158c0afd41d15fac89e1b4e47b5d42911fe316c3687cd5edac98319b25d028  composer.phar" | sha256sum -c
deploy/debian/build-deb.sh --frankenphp deploy/linux/dist/frankenphp-linux-x86_64 --desktop-binary deploy/linux/dist/tabularr-desktop --composer ./composer.phar --without-provider-keys
```

`build-frankenphp.sh` builds the Linux runtime from `deploy/linux/frankenphp-build.json` in a
pinned container, with only the PHP extensions `composer.json` declares, and `build-desktop.sh`
the desktop window. Each needs Podman and root. The runtime takes about 20 minutes on 32 cores
the first time. The other packages take the same clone:

| Package | Command | Needs |
|---|---|---|
| `.rpm` | `deploy/rpm/build-rpm.sh` with the options above | `sudo apt-get install -y rpm` |
| Arch | `sudo deploy/arch/build-arch.sh` with the options above | nothing more |
| Windows | `deploy\build.ps1 -Target windows -WithoutProviderKeys`, on Windows | the tools it names when one is missing |
| macOS tarball | `deploy/macos/stage-payload.sh` with the options above, and without `--desktop-binary` | nothing more |
| macOS runtime | `deploy/macos/build-frankenphp.sh`, on a Mac with Apple silicon, to change what the tarball carries | Apple's command line tools, and the Homebrew packages it names |

The container image runs the same runtime as the `.deb`, read from `deploy/linux/dist` through the
`runtime` build context, so `build-frankenphp.sh` runs before it. On Debian 13 and Ubuntu 24.04 it
also needs `sudo apt-get install -y docker.io docker-buildx`:

```bash
sudo docker build -f deploy/docker/Dockerfile -t tabularr:dev --build-context runtime=deploy/linux/dist --build-arg BUILD_NUMBER="$(( $(git --no-replace-objects rev-list --count HEAD) + $(cat deploy/build-number-base) ))" --build-arg COMMIT_HASH="$(git rev-parse --short HEAD)" --build-arg WITHOUT_PROVIDER_KEYS=1 .
```

`BUILD_NUMBER` and `COMMIT_HASH` are required. The image stamps them into its own `AppVersion` so a
running container can name the commit it was built from, and it cannot work them out for itself
because `.git/` sits outside the build context. The count carries the offset in
`deploy/build-number-base`, which is what the packaging scripts add too.
`deploy/build.ps1 -Target docker` passes them for you.

To run that build, copy [`deploy/docker/compose.yaml`](../deploy/docker/compose.yaml) and put
`tabularr:dev` in its `image:` line.

Every build runs the same gate, `deploy/check-runtime-extensions.php`, which fails the
build and names the extension if the runtime cannot satisfy `composer.json`. The runtime links
glibc, because the unit's `MALLOC_*` tuning is glibc-specific.

### A Linux package updated from a checkout

An installed `.deb` or `.rpm` can run a newer checkout without a new package. Copy the
checkout over `/opt/tabularr` and restart the service. The packages ship a Composer
class map that falls back to the source folders, so a class added after the build loads.

```sh
sudo systemctl stop tabularr
rsync -a --delete --exclude=/vendor/ --exclude=/runtime/ --exclude=/data/ --exclude=/.git/ ~/tabularr/ /opt/tabularr/
sudo systemctl start tabularr
```

Stop the service before the sync, because a running worker loads each class it has not used
yet from whatever files are on disk. Leaving out `.git/` and the other development folders
only saves space.

| Leave alone | Why |
|---|---|
| `vendor/` | The package's Composer tree, built for the bundled runtime. A checkout's `vendor/` holds development packages. When `composer.lock` changes, install a newer package instead. |
| `runtime/` | Holds the bundled FrankenPHP the service starts. A checkout has its own `runtime/` folder, and a mirror sync would delete the binary. |
| The data root | `/var/lib/tabularr` is outside the program folder. A checkout's `data/` holds that machine's `config.json` and databases, and copying it creates `/opt/tabularr/data`. |

Carry everything else, `deploy/` included, because the unit starts `deploy/run-app.sh` from
the program folder. Carry `.commit-stamp` too. The package stamps its build into
`src/Core/AppVersion.php`, the checkout's copy of that file is unstamped, and the settings
pages then show the version in `.commit-stamp`.

dpkg and rpm install `/opt/tabularr` owned by root. Give it to the account that syncs
with `sudo chown -R <account>: /opt/tabularr`. Never give it to `tabularr`, which
only reads the program folder.

A later package replaces every file it ships and shows its own version again. It leaves the
files only the sync brought, such as `tests/` and `.commit-stamp`, which do nothing there.
The files and folders it writes belong to root again, and a sync fails with
"Permission denied" until the `chown` above runs again, so run it after every package
install.

The unit allows five starts in five minutes, and a manual restart counts as one. If a restart
says "Start request repeated too quickly", run `sudo systemctl reset-failed tabularr`
and start it again.

## Install checks

`deploy/linux/verify-install.sh --shape deb|rpm|arch|docker|podman` and
`deploy/windows/installer/verify-install.ps1` run the install checks on a clean guest.
[OS_TESTING_MATRIX.md](OS_TESTING_MATRIX.md) maps their rows to the matrix every OS answers.

- A row the harness cannot decide prints MANUAL with the instruction, and a run's summary
  counts MANUAL and SKIP apart from passes.
- A row asserts what the manager did, such as systemd's `NRestarts` or the payload's inode,
  rather than what is true afterwards, because a kill that missed leaves the app answering.
- A key is compared by length and equality and never printed.
- A row that waits for the app to answer waits through a database update, while the app answers
  503 and `/migration-status` says the update is running, for up to ten minutes on every shape, so an
  upgrade whose schema steps take longer than a start fails only past that.
- T2 holds a package's `deploy/` to the files `deploy/linux/stage-payload.sh` keeps, and the image's
  to the files the Dockerfile keeps. `DebianPayloadTest` and `DockerPayloadTest` fail when a file starts
  to ship and the row's list lacks it.
- T9 of the image starts the container again after the shutdown intent, and waits up to 60 seconds
  for the app to answer, as T3 waits for a first start.
- The checks run on a clean guest, because a development machine lends the installed app what
  the payload lacks. The Visual C++ runtime is the measured case.
