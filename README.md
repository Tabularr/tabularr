# Tabularr

Tabularr reads the MediaInfo of every audio, video, and subtitle track in your movie, series,
and music libraries, and places it beside what Sonarr, Radarr, Plex, Jellyfin, and Emby know
about each file. Find and manage your media from one table, and run tasks on the files you pick,
such as cleaning a subtitle or removing a track you never play.

[Website](https://tabularr.com) · [Download](https://tabularr.com/download) ·
[Your first hour](https://tabularr.com/guides/getting-started/your-first-hour) ·
[Manual](https://tabularr.com/manual) · [Changelog](https://tabularr.com/changelog)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="site/public/shots/dark/hero.jpg">
  <source media="(prefers-color-scheme: light)" srcset="site/public/shots/light/hero.jpg">
  <img alt="The Media Table in Tabularr, showing the files of one library with columns for their size, their languages, and their audio tracks." src="site/public/shots/light/hero.jpg">
</picture>

Tabularr is in beta, and the [changelog](https://tabularr.com/changelog) names each version and
what it changed. It is free and open source software under the GNU Affero General Public
License, version 3 or later, as [License and no warranty](#license-and-no-warranty) says.

## What it does

- Track columns show the MediaInfo of every audio, video, and subtitle track, such as its codec,
  language, channels, and default and forced flags. Tabularr reads each file once, so a filter
  across the whole library, such as every file with no English subtitles, reads no file again,
  and Edit Tracks manages what it finds. See
  [Columns](https://tabularr.com/manual/media-table/columns#sources-and-fields).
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
- Presets start from templates and from presets.tabularr.com. More than 260 templates for column,
  filter, and style presets come with Tabularr, and presets.tabularr.com lists each of them, while
  more than a dozen templates for track presets come only with Tabularr. Each preset exports to a
  file that another Tabularr imports. See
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
  moved. A task set to Dry Run in Run Task lists what it would change and changes nothing, and a
  task runs by hand, on a schedule, from a trigger, or from the API. See
  [Run Task](https://tabularr.com/manual/tasks/run-task) and
  [Dry runs](https://tabularr.com/guides/tasks/dry-runs).
- Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby join their data to your files, Bazarr says
  where each of its subtitles came from, and TMDB and TVDB add what your own services lack.
  Each connection is optional, and Tabularr browses a library with none of them. See
  [Connections](https://tabularr.com/manual/settings/connections).

A dry run of a task lists every file it would change, and why, before anything changes:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="site/public/shots/dark/monitor-dry.jpg">
  <source media="(prefers-color-scheme: light)" srcset="site/public/shots/light/monitor-dry.jpg">
  <img alt="A dry run of Remove Subtitles in Other Languages in the task monitor, naming each of the 18 files out of 65 that would lose subtitle tracks, with nothing changed yet." src="site/public/shots/light/monitor-dry.jpg">
</picture>

The Sources tab of the media panel shows what each connected service knows about a title, and
where they differ:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="site/public/shots/dark/detail-sources.jpg">
  <source media="(prefers-color-scheme: light)" srcset="site/public/shots/light/detail-sources.jpg">
  <img alt="The Sources tab of a title in the media panel, with the facts each connection holds and where they differ." src="site/public/shots/light/detail-sources.jpg">
</picture>

## Where it fits

Tabularr replaces none of the apps it works with. Sonarr, Radarr, and Lidarr find and download
your media, Bazarr fetches subtitles, and Plex, Jellyfin, and Emby play it. Tabularr runs beside
them, reads what each one knows, and manages the files once they are in your library.

Tdarr also works on a whole library from a browser tab, and it transcodes and checks video files
through plugins and flows. Tabularr starts from a table of what every file holds, and a task
runs on the files you pick, with a dry run first.

## What it needs

- A computer to run it on, which is one of these:
  - Windows 10 or 11, 64-bit.
  - A Mac with Apple silicon and macOS 15 or later. A Mac with an Intel processor runs the
    Docker image in Docker Desktop instead.
  - Linux on a 64-bit Intel or AMD processor, for the Debian and Ubuntu, Fedora and Rocky,
    openSUSE, and Arch Linux packages.
  - Docker or Podman on any Linux host or NAS with a 64-bit Intel, AMD, or ARM processor.
- At least 256 MB of memory for Tabularr itself. 512 MB or 1 GB is comfortable.
- A browser on any computer on your network, which is
  Chrome and Edge 123 or later, Firefox 128 or later, and Safari 17 or later.
  An older browser gets a message that says so.
- The media tools FFmpeg, MediaInfo, and MKVToolNix, which do the work on files.
  [The media tools](#the-media-tools) says how each install gets them.
- Nothing else. Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, Emby, TMDB, and TVDB are
  optional, and each one connects on its own.

## Install

Every install runs the same Tabularr. Each row names the guide that walks through it.

| Install | How | Where it keeps its data |
|---|---|---|
| [Windows 10 and 11](https://tabularr.com/guides/getting-started/windows-installer) | Run the installer from the [download page](https://tabularr.com/download). | `C:\ProgramData\Tabularr` |
| [Mac app](https://tabularr.com/guides/getting-started/mac-app), macOS 15 or later on Apple silicon | Open the disk image from the download page, and drag Tabularr to Applications. | `~/Library/Application Support/Tabularr` |
| [Homebrew on a Mac](https://tabularr.com/guides/getting-started/homebrew-on-a-mac), macOS 15 or later on Apple silicon | Run `brew install tabularr/tap/tabularr` in Terminal. | `~/Library/Application Support/Tabularr` |
| [Debian and Ubuntu](https://tabularr.com/guides/getting-started/debian-and-ubuntu), tested on Debian 12 and 13 and Ubuntu 24.04 | Add the [package repository](https://tabularr.com/guides/getting-started/debian-and-ubuntu#add-the-repository), or install the `.deb` from the download page with `sudo apt install ./` and its name. | `/var/lib/tabularr` |
| [Fedora, Rocky, AlmaLinux, and RHEL](https://tabularr.com/guides/getting-started/fedora-rocky-and-rhel), tested on Fedora 44 and Rocky 8 and 9 | Add the [package repository](https://tabularr.com/guides/getting-started/fedora-rocky-and-rhel#add-the-repository), or install the `.rpm` from the download page with `sudo dnf install ./` and its name. | `/var/lib/tabularr` |
| [openSUSE](https://tabularr.com/guides/getting-started/opensuse), tested on Leap 16.0 and Tumbleweed | Add the [package repository](https://tabularr.com/guides/getting-started/opensuse#add-the-repository), then run `sudo zypper install tabularr`. | `/var/lib/tabularr` |
| [Arch Linux](https://tabularr.com/guides/getting-started/arch-linux) | Install the package from the download page with `sudo pacman -U ./` and its name. | `/var/lib/tabularr` |
| [Docker](https://tabularr.com/guides/getting-started/install-with-docker) | Copy [`compose.yaml`](deploy/docker/compose.yaml) into a folder of its own, and run `docker compose up -d` there. | The `/data` volume |
| [Rootless Podman](https://tabularr.com/guides/getting-started/install-with-rootless-podman) | Set up the systemd quadlet that [deploy/podman/README.md](deploy/podman/README.md) describes. | The `/data` volume |
| From the source | Follow [docs/PROCESS_LIFECYCLE.md](docs/PROCESS_LIFECYCLE.md), and run `bin/provision.php` and then `bin/render-caddyfile.php --write` before the first start. | `TABULARR_DATA_DIR`, or else `data` in the program folder |

Tabularr then opens in your browser at http://localhost:7676 on the computer it runs on, and at
that computer's address on port 7676 from another computer.

### Try it

1. Install Tabularr for your system, from the table above or the
   [download page](https://tabularr.com/download).
2. Open http://localhost:7676. The first person to open a new install goes straight into Setup,
   which connects your apps, adds your libraries, sets up the sign-in, and starts the first scan.
3. Follow [Your first hour](https://tabularr.com/guides/getting-started/your-first-hour), eight
   steps from a new install to a library Tabularr knows, with nothing on disk changed.

A new install is read only. It scans and reads your library, and it changes no file until you
switch Library Access to Read and Write on Settings → General. After that, only a task you
start, or a schedule or trigger you set up, writes to a file.

An empty library on a new install is correct rather than a fault, because nothing has been
scanned yet. Add your media on Settings → Libraries.

### Who can reach it

A new install answers the devices on its own local network, and it answers the internet only
once a password is set and Network Access is Anywhere on Settings → Security. The Mac app, and a
Windows install that runs in your own Windows account, answer only the computer they run on.
[Sign in and secure it](https://tabularr.com/guides/getting-started/sign-in-and-secure-it)
walks through each step.

The shipped compose file and quadlet keep each client's own address. A container started
another way can make a client outside the network look local, so read
[The address a container sees](docs/SECURITY.md#the-address-a-container-sees) first.

### Your data stays when you uninstall

`apt remove`, `apt purge`, and `dnf remove` all leave the data folder in place, because it holds
the library database, so delete it yourself if you want it gone. The `.rpm` never claims
`/var/lib/tabularr`, so there is nothing in it for `dnf` to remove. The Windows uninstaller keeps
the data folder too, unless you check its box to delete it as well.

### Give Tabularr your media

On a `.deb` or `.rpm` Tabularr runs as the `tabularr` account. Add that account to the group
that owns your media and restart it:

```sh
sudo usermod -aG media tabularr
sudo systemctl restart tabularr
```

Use the group your library folders belong to in place of `media`. `ls -ld <folder>` shows it.
systemd starts the service with every group its account belongs to, so nothing else changes.
[Let it read your library folders](https://tabularr.com/guides/getting-started/debian-and-ubuntu#let-it-read-your-library-folders)
explains owners and groups, and which ones the files Tabularr writes get.

Once Library Access is Read and Write, Settings → Status names a library Tabularr cannot write
to, with the folder's owner and group and the two commands for it, and the warning clears once
Tabularr restarts and can write there. While Library Access is Read Only, as a new install
starts, Tabularr writes nothing into a library and so gives no such warning. A library that
Tabularr should only ever read is marked read only on Settings → Libraries.

### The media tools

FFmpeg, MediaInfo, and MKVToolNix do the work on files. Tabularr starts and browses without
them, and only the features that need a given tool refuse, each saying which tool, so you can
add them whenever you like.

| Install | How the tools arrive |
|---|---|
| Windows | Setup has three boxes for them, checked by default, which download about 73 MB. The Install button on Settings → Media Tools does the same later. |
| Mac app | Run `brew install ffmpeg media-info mkvtoolnix fswatch` in Terminal. Then open Tabularr's menu bar icon and choose Stop Server and then Start Server, so the server finds them. |
| Homebrew on a Mac | They arrive with the formula. |
| Debian and Ubuntu | The package recommends them, so `apt install ./tabularr_….deb` pulls them in, but `dpkg -i` does not. OpenMediaVault and other hosts that turn recommended packages off do not either, and the install report then gives the one command that adds them. |
| Fedora | MediaInfo and MKVToolNix are weak dependencies, so `dnf install` pulls them in. FFmpeg comes from [RPM Fusion](https://rpmfusion.org), and the install report gives the command. Do not use `ffmpeg-free` instead, because it is built without codecs Tabularr needs. |
| Rocky, AlmaLinux, and RHEL 8 and 9 | None of the tools is in the base repositories, so they need EPEL, CRB, RPM Fusion, or the MKVToolNix repository. The install report names each missing tool's repository and gives the commands, in order. |
| openSUSE | MediaInfo and MKVToolNix usually arrive with the package. FFmpeg comes from Packman, and the install report gives the commands. |
| Arch Linux | They are optional dependencies, which pacman does not install. The install report gives the one command that adds them. |
| Docker and Podman | They are inside the image. |
| Any install | Install them yourself, and either put them on `PATH` or name each one's path on Settings → Media Tools. |

Tabularr says so later too, in case the install report has scrolled away. Each missing tool is
a warning on Settings → Status and in the top bar's badge, and Settings → Media Tools gives the
commands that install them on your system.

### Running it on a NAS

A NAS app form writes only what its own fields cover, and Tabularr needs a few lines it leaves
out. [Install with Docker](https://tabularr.com/guides/getting-started/install-with-docker)
covers each one: running the container as the account that owns your media,
`stop_grace_period` and `TABULARR_STAY_DOWN`, keeping the data on the NAS's own disks, giving
the container at least 256 MB, and what to do around a snapshot rollback or a remount.

## Help

- The [manual](https://tabularr.com/manual) describes every page and task, and the
  [guides](https://tabularr.com/guides) walk through installing, connecting your apps, and
  running tasks.
- A question goes to the Question form on the
  [issues page](https://github.com/tabularr/tabularr/issues/new/choose), and a bug to its Bug
  report form.
- A message that only the maintainer should read goes through the
  [feedback form](https://tabularr.com/feedback).
- A security problem goes through [SECURITY.md](SECURITY.md), never a public issue.

## For developers

One PHP application and one SQLite database. Production runs it under FrankenPHP in worker
mode, so the process is long lived and a request does not pay for a boot. There is no
full-stack framework: the dependency injection container is hand wired, the server renders
HTML partials, HTMX swaps them, and Mercure pushes live updates so nothing polls. The
JavaScript is native ES modules with no bundler and no build step.

A background process turns schedules and filesystem events into queued work. Workers drain
the queue. Nothing runs media processing inside a web request.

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
| [docs/PACKAGING.md](docs/PACKAGING.md) | Every install, how each package is built, and running it on a NAS |
| [docs/VERSIONING.md](docs/VERSIONING.md) | The version, the build number, and the release procedure |
| [docs/MERGE_GATES.md](docs/MERGE_GATES.md) | The queued local merge command, the tests it runs, and the check a session runs |

A coding agent starts at [AGENTS.md](AGENTS.md).

[Building the packages](docs/PACKAGING.md#building-the-packages) gives the commands that build
each package from a clone, and
[A Linux package updated from a checkout](docs/PACKAGING.md#a-linux-package-updated-from-a-checkout)
says how an installed `.deb` or `.rpm` runs a newer checkout.

The user-facing website, [tabularr.com](https://tabularr.com), is built from [site/](site/),
[presets.tabularr.com](https://presets.tabularr.com) from [presets/](presets/), and its feedback
form from [feedback/](feedback/).

[CONTRIBUTING.md](CONTRIBUTING.md) covers the tests, the static analysis, the changelog rule,
the sign-off every commit needs, and where a question or a bug goes.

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

## AI disclosure

AI assistance was used to build Tabularr.
