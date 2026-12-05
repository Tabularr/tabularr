# Tabularr

Tabularr shows every file of your movie, series, and music libraries in one table, with the
tracks inside each file and what Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby know about its
title, and runs tasks on the files you pick.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="site/public/shots/dark/hero.jpg">
  <source media="(prefers-color-scheme: light)" srcset="site/public/shots/light/hero.jpg">
  <img alt="The Media Table in Tabularr, showing the files of one library with columns for their size, their languages, and their audio tracks." src="site/public/shots/light/hero.jpg">
</picture>

Version 0.1.0-beta is the first public release of Tabularr, and it is a beta. Tabularr is free
and open source software, licensed under the GNU Affero General Public License, version 3 or
later, with the additional terms in NOTICE. It comes with no warranty, to the extent the law
allows.

## What it does

- The Media Table shows every file of your libraries with the columns you choose. Flat View
  lists every file, Folder View and Tree View follow your folders, and Posters View shows a card
  with its poster for each movie, series, and album. See
  [Views](https://tabularr.com/manual/media-table/views) and
  [Columns](https://tabularr.com/manual/media-table/columns).
- Filters find files by anything in them, such as the file, its audio, video, and subtitle
  tracks, and what every connected service knows about its title. See
  [Filters](https://tabularr.com/manual/media-table/filters).
- Styles mark a value with a color, an icon, or a bar, so a lossless track or a missing subtitle
  stands out as you scroll. See [Styles](https://tabularr.com/manual/media-table/styles).
- Presets start from templates and from presets.tabularr.com. More than 270 templates come with
  Tabularr for column, filter, style, and track presets, and each preset exports to a file that
  another Tabularr imports. See
  [Share and reuse presets](https://tabularr.com/manual/media-table/columns#share-and-reuse-presets).
- New Subtitles lists every subtitle that nobody has checked against its video, and the Edit
  Subtitles dialog plays the video beside the subtitle. See
  [New subtitles](https://tabularr.com/manual/media-table/new-subtitles).
- Libraries are scanned, watched, and kept in step with the disk. A scan finds what changed and
  fills in everything new, and a title keeps its records when a drive is missing or a folder is
  renamed. See [Scan and update](https://tabularr.com/guides/your-library/scan-and-update).
- Auto Tagging tags your titles by rules. A rule tags each movie, series, or album whose files
  match it, and it can send its tags to Sonarr, Radarr, and Lidarr. See
  [Auto Tagging](https://tabularr.com/manual/settings/title-tags#auto-tagging).
- Tasks fix, edit, and convert files. Subtitles are cleaned, synced, converted, embedded, and
  extracted, tracks are reordered, renamed, and removed, and files are remuxed, renamed, and
  moved. A task lists what it would change before it changes anything, and it runs by hand, on a
  schedule, from a trigger, or from the API. See
  [Run Task](https://tabularr.com/manual/tasks/run-task) and
  [Dry runs](https://tabularr.com/guides/tasks/dry-runs).
- Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby join their data to your files, Bazarr says
  where each of its subtitles came from, and TMDB and TheTVDB add what your own services lack.
  Each connection is optional, and Tabularr browses a library with none of them. See [Connections](https://tabularr.com/manual/settings/connections).

## Getting it

- The [download page](https://tabularr.com/download) has the installer for Windows, the disk
  image for macOS, and the packages for Linux.
- The Docker compose file, [`compose.yaml`](deploy/docker/compose.yaml), runs Tabularr in a
  container, and [Install with Docker](https://tabularr.com/guides/getting-started/install-with-docker)
  explains each step.
- The package repositories for
  [Debian and Ubuntu](https://tabularr.com/guides/getting-started/debian-and-ubuntu#add-the-repository),
  [Fedora, Rocky, and RHEL](https://tabularr.com/guides/getting-started/fedora-rocky-and-rhel#add-the-repository),
  and [openSUSE](https://tabularr.com/guides/getting-started/opensuse#add-the-repository) update
  Tabularr with the rest of your system.

Tabularr then answers on http://localhost:7676/.

It serves devices on its local network only, until a password is set and Network access is
Anywhere in Settings → Security. The shipped compose file and quadlet keep each client's own
address. A container started another way can make a client outside the network look local, so
read [The address a container sees](docs/SECURITY.md#the-address-a-container-sees) first.

## Installing

Every install shape carries one payload. Each bundles or supplies its own PHP, so no PHP
installation is required on the target and none is used. All of them create `config.json`
and mint this installation's Mercure signing keys on first install, and none of them ever
ship those. The full detail is in [docs/PACKAGING.md](docs/PACKAGING.md).

| Shape | Install | Data root |
|---|---|---|
| **Debian / Ubuntu** | the `.deb` from the [download page](https://tabularr.com/download), installed with `sudo apt install ./` and its name | `/var/lib/tabularr` |
| **Fedora / RHEL / Alma / Rocky** | the `.rpm` from the [download page](https://tabularr.com/download), installed with `sudo dnf install ./` and its name | `/var/lib/tabularr` |
| **Arch Linux** | the package from the [download page](https://tabularr.com/download), installed with `sudo pacman -U ./` and its name | `/var/lib/tabularr` |
| **Docker** | copy [`compose.yaml`](deploy/docker/compose.yaml) into a folder of its own, and run `docker compose up -d` there | the `/data` volume |
| **Rootless Podman** | a systemd quadlet, see [deploy/podman/README.md](deploy/podman/README.md) | the `/data` volume |
| **Windows** | run the installer from the [download page](https://tabularr.com/download) | `%ProgramData%\Tabularr` |
| **macOS 15 or later, Apple silicon** | open the disk image from the [download page](https://tabularr.com/download) and drag Tabularr to Applications | `~/Library/Application Support/Tabularr` |
| **Tarball / manual** | see [docs/PROCESS_LIFECYCLE.md](docs/PROCESS_LIFECYCLE.md); run `bin/provision.php` then `bin/render-caddyfile.php --write` before first start | `TABULARR_DATA_DIR`, else `<app>/data` |

Installing on a NAS? Read [Running it on a NAS](#running-it-on-a-nas) below first. It
covers five things a NAS app UI will not do for you, each of them found by something
breaking on a real TrueNAS SCALE, OpenMediaVault, or CasaOS install.

An empty library on a fresh install is correct rather than a fault, because nothing has
been scanned yet. Point it at your media under Settings → Libraries.

Your data survives uninstall. `apt remove`, `apt purge`, `dnf remove`, and the Windows
uninstaller all leave the data root in place, because it holds the library database. Delete
it by hand if you want it gone. On the RPM side this is structural rather than a promise:
the package never claims `/var/lib/tabularr`, so there is nothing for `dnf` to remove.

On Fedora and RHEL, ffmpeg is not a dependency and cannot be, because it is not in those
distributions. It comes from [RPM Fusion](https://rpmfusion.org), and the install report
names the command for your release. Until it is installed, conversions and transcoding are
the only things unavailable, and indexing and browsing work normally. Do not substitute
`ffmpeg-free`, which is built without codecs Tabularr needs.

### Give Tabularr your media

On a `.deb` or `.rpm` Tabularr runs as the `tabularr` account. Add that account to the
group that owns your media and restart it:

```sh
sudo usermod -aG media tabularr
sudo systemctl restart tabularr
```

Use the group your library folders belong to in place of `media`. `ls -ld <folder>` shows it.
systemd starts the service with every group its account belongs to, so nothing else changes.

What Tabularr writes into a library then takes the group of the folder it lands in. A new
folder gets the mode of its parent folder, and a new file gets that mode without the execute
bits, so a `2775` library gets `0664` files that Sonarr, Radarr, Plex, and you can change. A
file Tabularr replaces keeps the mode and group of the file it replaced, and a private `0755`
library gets `0644` files. The data root keeps `0640` files and `0750` folders, because it
holds the database and the credentials.

A library Tabularr cannot write is named under Settings → Status, with the folder's owner and
group and the two commands for it, and the warning clears once Tabularr restarts and can write
there. A library Tabularr should only read is marked read only under Settings → Libraries.

### The three media tools

FFmpeg, MediaInfo, and MKVToolNix do the actual work on files. Tabularr starts, indexes, and
browses without them, and only the features that need a given binary refuse, each saying
which one, so getting them is a step you can take whenever rather than a prerequisite.

| Shape | How they arrive |
|---|---|
| **Debian / Ubuntu** | `Recommends:`, so `apt install ./tabularr_….deb` pulls them in. `dpkg -i` does not, because it resolves nothing. The install report names each one that is missing |
| **Fedora** | MediaInfo and MKVToolNix are weak dependencies, so `dnf install` pulls them in. FFmpeg is in RPM Fusion and does not arrive, and the install report gives the command |
| **Rocky, AlmaLinux, and RHEL 8 and 9** | None of the tools is in the base repositories, so an install on a machine without EPEL arrives with none of them. The install report names each missing tool's repository, EPEL, CRB, RPM Fusion, or the MKVToolNix repository, and gives the commands that install them, in order |
| **Docker / Podman** | Baked into the image; nothing to do |
| **Windows** | Three checkboxes in setup.exe, checked by default (~73 MB), **and** an Install button under Settings → Media Tools that does the same thing later |
| **Any** | Install them yourself and either put them on `PATH` or name the path in Settings → Media Tools |

On OpenMediaVault, and on any Debian host that turns Recommends off, `apt install` does not
pull them in either. OMV ships `/etc/apt/apt.conf.d/99openmediavault-norecommends`, which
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

They are never bundled with Tabularr, which is a choice rather than a licensing obstacle.
Shipping copies would make this project the redistributor of three upstreams, inheriting
their CVE re-releases, their source-offer obligations, and a much larger antivirus surface,
to save a download the installer does with one checkbox. The Windows installer and the in-app
button instead fetch each project's own official build, check it against a recorded SHA-256
before unpacking anything, and keep it in the data root so a Tabularr upgrade does not
re-download it.

### Browsers

Chrome and Edge 123 or later, Firefox 128 or later, and Safari 17 or later. There is no
build step and no transpiler, and the CSS and the ES modules are served as written, so the
floor is whatever the newest feature in them needs. An older browser gets a message that says
so. CODING_STANDARDS
[The browser floor](docs/CODING_STANDARDS.md#the-browser-floor) lists the features that set
it and what a browser without each one shows.

Far below that floor Tabularr arrives unstyled. The stylesheets are
pulled in as `@import url(…) layer(name)` rather than `<link>`, because `<link>` has no
layer attribute in any shipping browser and an unlayered sheet would outrank every layered
one. A browser that does not understand `layer()` treats every one of those imports as an
invalid at-rule and discards the lot, so the failure is total rather than partial and looks
like a broken asset path. Measured on Edge 92: raw HTML, no CSS at all, while a current
browser on the same machine and the same server rendered it correctly. Check the browser
version before investigating the server.

### Building the packages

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

To run that build, copy [`deploy/docker/compose.yaml`](deploy/docker/compose.yaml) and put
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

## Running it on a NAS

Everything below was measured on real installs of TrueNAS SCALE, OpenMediaVault, CasaOS,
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

The container starts as root, remaps its own account to those ids, takes ownership of
`/data`, then drops privileges and runs Tabularr as that user. It takes its own folders
in full, plus loose files and any small folder it does not recognize. A mount is never
touched, and a large unrecognized folder is left alone and named in the log. Nothing but
the first twenty lines of the entrypoint is ever privileged, and `PUID: "0"` is refused.

The second is `user:`, which a NAS form may call Run As. The container starts as that uid
and never has the privilege to change anything, so whatever you mounted at `/data` has to
be owned by it already:

| Where | What to set |
|---|---|
| **TrueNAS SCALE** | the TrueNAS app's *Run As* user/group — its own convention is **568:568** |
| **OpenMediaVault** | `user: "1000:100"` — OMV shares arrive `root:users` mode 2775, so the `users` group is what makes them writable, and no `chown` is needed |
| **Docker Compose** | `user: "<uid>:<gid>"` on the service (see `deploy/docker/compose.yaml`) |
| **`docker run`** | `--user <uid>:<gid>` |
| **Unraid / Synology** | the container's user field, set to the share's owner |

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
in [`deploy/docker/compose.yaml`](deploy/docker/compose.yaml). Copy them into whatever your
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
[`deploy/docker/tabularr-docker.service`](deploy/docker/tabularr-docker.service);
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

### 4. Give it at least 256 MB

Set a memory limit in your NAS's app UI and Tabularr honors it. Task memory ceilings, the
automatic mediainfo worker count, and the memory panel all size themselves against the
container's limit rather than the machine's RAM.

256 MB is the floor, and it is measured rather than guessed: on a 1,830-file library, a
first full index fails under a 128 MB cap and completes under 256 MB. Below 256 MB Tabularr
puts a row on Settings → Status saying so, because nothing else will. A container runtime
reports an out-of-memory kill only for its own main process, so a worker killed inside the
container shows as `OOMKilled=false` on a container the platform still calls healthy. 512 MB
or 1 GB is comfortable, and Tabularr's steady-state working set is about 70 MB.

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

## How it runs

One PHP application and one SQLite database. Production runs it under FrankenPHP in worker
mode, so the process is long lived and a request does not pay for a boot. There is no
full-stack framework: the dependency injection container is hand wired, the server renders
HTML partials, HTMX swaps them, and Mercure pushes live updates so nothing polls. The
JavaScript is native ES modules with no bundler and no build step.

A background process turns schedules and filesystem events into queued work. Workers drain
the queue. Nothing runs media processing inside a web request.

[docs/README.md](docs/README.md) indexes the architecture in more depth, and a coding agent
starts at [AGENTS.md](AGENTS.md).

## Documentation

[docs/README.md](docs/README.md) indexes the engineering documentation: the architecture
guides, the contracts a change has to hold to, and the design record behind each area. The
ones to read first:

| File | Topic |
|---|---|
| [docs/CODING_STANDARDS.md](docs/CODING_STANDARDS.md) | The coding standards: architecture, patterns, and the rules PHPStan enforces |
| [docs/TASK_ENGINE.md](docs/TASK_ENGINE.md) | The task engine and every registered task |
| [docs/RESULT_FLOW.md](docs/RESULT_FLOW.md) | `Result` and `ResultHandler`, and when to handle, propagate, or translate |
| [docs/MEDIA_IDENTITY.md](docs/MEDIA_IDENTITY.md) | How a title, a volume, and a file stay bound to each other |
| [docs/LIBRARY_SCAN_CONTRACT.md](docs/LIBRARY_SCAN_CONTRACT.md) | What a scan is allowed to do, and what belongs to Scan and Update |
| [docs/MERCURE_HTMX.md](docs/MERCURE_HTMX.md) | The real-time architecture, and how to troubleshoot live updates |
| [docs/SECURITY.md](docs/SECURITY.md) | Access control, credential storage, and redaction |
| [docs/VERSIONING.md](docs/VERSIONING.md) | The version, the build number, and the release procedure |
| [docs/MERGE_GATES.md](docs/MERGE_GATES.md) | The queued local merge command, the tests it runs, and the check a session runs |

The user-facing website, [tabularr.com](https://tabularr.com), is built from [site/](site/),
[presets.tabularr.com](https://presets.tabularr.com) from [presets/](presets/), and its feedback form
from [feedback/](feedback/).

## Contributing

[CONTRIBUTING.md](CONTRIBUTING.md) covers the tests, the static analysis, the changelog
rule, the sign-off every commit needs, and where a question or a bug goes. Security reports go through the process in
[SECURITY.md](SECURITY.md) rather than a public issue.

## AI disclosure

AI assistance was used to build Tabularr.

## Thank you

<!-- credits:start. tools/export-site-credits.php writes the lists below from the app. -->

Tabularr is built on these open source projects. Every package carries THIRD-PARTY-NOTICES.txt with each license in full, and Settings → About in Tabularr opens it.

| Project | What it does for Tabularr | License |
|---|---|---|
| [FFmpeg](https://ffmpeg.org) | Converts, cuts, and remuxes video and audio, and finds the black screens a split cuts at. | GNU LGPL 2.1 or later, GNU GPL in most builds |
| [MKVToolNix](https://mkvtoolnix.download) | Edits Matroska tracks, flags, and tags in place, and extracts and merges tracks. | GNU GPL 2.0 |
| [MediaInfo](https://mediaarea.net/MediaInfo) | Reads the codec, language, and format of every track, which fills the Media Table. | BSD 2-Clause |
| [FrankenPHP](https://frankenphp.dev) | Runs Tabularr, serves its pages, and keeps its PHP workers warm between requests. | MIT |
| [PHP](https://www.php.net) | Runs every line of Tabularr's own code. | BSD 3-Clause |
| [Caddy](https://caddyserver.com) | Serves Tabularr over HTTP and HTTPS from inside FrankenPHP, and compresses its responses. | Apache 2.0 |
| [Mercure](https://mercure.rocks) | Pushes live updates, such as task progress, to every open tab. | GNU AGPL 3.0 or later |
| [SQLite](https://sqlite.org) | Holds the library index, the settings, and the history in one file. | Public domain |
| [htmx](https://htmx.org) | Swaps parts of a page in place, so Tabularr answers without reloading. | BSD Zero-Clause |
| [Shaka Player](https://github.com/shaka-project/shaka-player) | Plays video and audio in the browser. | Apache 2.0 |
| [JASSUB and libass](https://github.com/ThaUnknown/jassub) | Draw ASS and SSA subtitles over the player and in subtitle previews. | MIT and ISC |
| [libbitsub](https://github.com/altqx/libbitsub) | Draws PGS and VobSub image subtitles over the player. | MIT |
| [Tauri](https://tauri.app) | Builds the optional desktop window. | MIT or Apache 2.0 |
| [PHP-DI](https://php-di.org) | Wires Tabularr's services together. | MIT |
| [ForceUTF8](https://github.com/neitanod/forceutf8) | Repairs subtitle text that mixes UTF-8 with older encodings. | BSD 3-Clause |
| [Font Awesome Free](https://fontawesome.com) | Draws Tabularr's icons. | CC BY 4.0, SIL OFL 1.1, and MIT |
| [IBM Plex](https://github.com/IBM/plex) | Sets Tabularr's text and its tables. | SIL OFL 1.1 |
| [Twemoji](https://github.com/twitter/twemoji) | Draws the country flags beside track languages. | CC BY 4.0 |
| [Liberation, Noto, and DejaVu fonts](https://github.com/liberationfonts/liberation-fonts) | Draw subtitle previews at the size a player draws them. | SIL OFL 1.1 and the Bitstream Vera license |
| [7-Zip](https://www.7-zip.org) | Unpacks the media tools a Windows install downloads. | GNU LGPL 2.1 or later, with BSD parts |
| [WinSW](https://github.com/winsw/winsw) | Runs Tabularr as a Windows service. | MIT |
| [Probable-Wordlists](https://github.com/berzerk0/Probable-Wordlists) | Lists the common passwords Tabularr refuses as a new sign-in password. | CC BY-SA 4.0 |

### Inspired by

These projects shaped how Tabularr works, through their ideas or their code.

| Project | What it does for Tabularr | License |
|---|---|---|
| [Sonarr](https://sonarr.tv) | Shows how a self-hosted app manages a TV library from a browser tab, and Tabularr follows its lead. | GNU GPL 3.0 |
| [Radarr](https://radarr.video) | Does for movies what Sonarr does for TV, and Tabularr follows its lead too. | GNU GPL 3.0 |
| [Plex](https://www.plex.tv) | Started the media management Tabularr grew from: making each file play better in Plex. | Proprietary |
| [Tdarr](https://tdarr.io) | Transcodes and checks the video files of a whole library from a browser tab, with plugins and flows. Tabularr was inspired by Tdarr. | Proprietary |
| [Directory Opus](https://www.gpsoft.com.au) | Shows how far columns, groups, and filters over a file list can take a library. | Commercial |
| [ffmpeg-black-split](https://github.com/slhck/ffmpeg-black-split) | Cuts a video at its black screens, written by Werner Robitza. The black-screen detection in Split Multi-Episode Files is a PHP port of it. | MIT |
| [CuMediaExtenders](https://github.com/cy-gh/DOpus_CuMediaExtenders) | Shows MediaInfo fields as file list columns in Directory Opus, by cuneytyilmaz.com. It showed what a library looks like with a column for every track fact. | CC BY-SA 4.0 |
| [subcleaner](https://github.com/KBlixt/subcleaner) | Removes ads from subtitle files, written in Python by KBlixt. Clean Subtitle Files began as a PHP port of its scoring and its English regex profile. | MIT |

<!-- credits:end -->

### Metadata providers

A TMDB or TVDB connection reads each title's metadata from that provider's API.

- [TMDB](https://www.themoviedb.org): This application uses TMDB and the TMDB APIs but is not
  endorsed, certified, or otherwise approved by TMDB.
- [TheTVDB](https://thetvdb.com): Metadata provided by [TheTVDB](https://thetvdb.com). You can
  add missing information there, or [subscribe](https://thetvdb.com/subscribe) to support it.

## License and no warranty

Tabularr is free and open source software, licensed under the GNU Affero General Public License,
version 3 or later, with the additional terms in NOTICE. It comes with no warranty, to the extent
the law allows.

Tabularr can rename, change, and delete files. Keep backups of anything you cannot replace.

Copyright (C) 2023-2026 Christian Malazarte. Tabularr is licensed under the full text in
[LICENSE](LICENSE) and the three additional terms in [NOTICE](NOTICE).

You may use, study, change, and share it. A modified version passes on the same freedoms,
under the same license, with source. That holds when you distribute it and when you let
people use it over a network.

The additional terms keep the credit with the original:

- A copy or a modified version keeps the author attribution in NOTICE and in the License
  entry on Settings → Status.
- A modified version says that it is modified, and nobody presents Tabularr as their own work.
- The license grants no rights to the Tabularr name or logo, so a modified version you
  distribute or host takes a name of its own. The [brand page](https://tabularr.com/brand)
  has the terms for both.
