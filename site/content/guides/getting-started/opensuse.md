---
title: openSUSE
description: The .rpm installs Tabularr on openSUSE Leap and Tumbleweed as a service that starts with the computer.
order: 5
parent: install-on-linux
facts:
  Package: .rpm
  Tested on: Leap 16.0 and Tumbleweed
  Media tools: FFmpeg from Packman
covers:
  - deploy/rpm
  - deploy/linux/tabularr.service
  - deploy/linux/com.tabularr.tabularr.desktop
  - deploy/run-app.sh
  - bin/install-summary.php
  - src/Core/Diagnostics/HostFirewall.php
  - bin/tool-report.php
  - bin/check-port.php
  - src/Tools/Provisioning/HostPackageManager.php
  - src/Tools/Provisioning/HostDistribution.php
  - page:Settings.Status
  - page:Settings.Tools
  - page:Settings.Libraries
---

This page is for openSUSE Leap and openSUSE Tumbleweed. The package is tested on Leap 16.0 and on Tumbleweed. It also installs on Leap 15.6, which openSUSE stopped updating in April 2026, so move to Leap 16.0 first if you can.

## Before you start

You need a 64-bit Intel or AMD computer and the password of `root`, the administrator account. `sudo` runs a command as the administrator, and on openSUSE it asks for that password rather than your own. In a [terminal](install-on-linux.md#find-out-which-system-you-have), `cat /etc/os-release` names the system and its version, and `uname -m` prints `x86_64` on a computer the package fits. `sudo` shows nothing as you type the password, not even dots, so type it and press Enter.

<!-- fold What is `sudo`? -->

Linux keeps the power to change the whole system for one administrator account, `root`, and your own account changes only your own files. `sudo` runs the one command after it as `root`, which is why installing a package or restarting a service starts with it. On openSUSE it asks for the password of `root`, set when the system was installed, so only someone who knows it can change the system, much as Windows asks whether to let an app make changes to your device. It then trusts you for a few minutes.

<!-- /fold -->

<!-- repository -->

## Add the repository

Two commands add Tabularr's package repository. The first trusts the public key that signs it, and the second tells `zypper` where it is:

```console title="Terminal"
$ sudo rpm --import https://packages.tabularr.com/tabularr.asc
$ sudo zypper addrepo https://packages.tabularr.com/tabularr-opensuse.repo
```

Adding it is your choice, and the package never does it for you.

<!-- fold What are a repository and a signing key? -->

A repository is an online collection of packages that your system trusts and checks for new versions. Your system came with its own, and you can add others. Each list of versions in one is signed with a secret key only its publisher holds, and the key you save here is the public half, which can check a signature and cannot make one. A list that somebody changed on the way fails the check, and nothing is installed from it.

<!-- /fold -->

## Install the package

Answer `y` when `zypper` asks to continue:

```console title="Terminal"
$ sudo zypper install tabularr
```

The package is signed with the key you trusted, so `zypper` takes it with no extra option. `zypper` fetches the media tools openSUSE's own repositories carry and starts the service. A minimal or cloud image of openSUSE turns those recommended packages off, and the install report then names each tool it left out.

<!-- until then -->

## Install the package

The steps for openSUSE show here once Tabularr's package repository is up, because `zypper` installs the package only after it has the public key that signs it, and that key is published with the repository. The package is the same file Fedora installs, and `zypper` refuses it while it does not know that key.

<!-- /repository -->

<!-- fold What are `zypper` and a dependency? -->

`zypper` is openSUSE's package manager. It installs programs from a package file and from repositories, the online collections your system trusts. A dependency is another package a program needs, and `zypper` fetches each one for you, which is why a Linux install takes one command rather than a row of installers.

<!-- /fold -->

<!-- repository -->

### Install a downloaded file instead

The download page has the same package as a file, for a computer with no way to the repository. Go to the folder that holds it, such as your `Downloads` folder. Trust the public key that signs it, and install it:

```console title="Terminal"
$ cd ~/Downloads
$ sudo rpm --import https://packages.tabularr.com/tabularr.asc
$ sudo zypper install ./{file:opensuse}
```

Without that key, `zypper` stops with `Signature verification failed` and asks `Abort, retry, ignore?`. Answer `a`, because ignoring it installs a file nothing checked. For a computer with no internet, save `https://packages.tabularr.com/tabularr.asc` on another computer, copy it beside the package, and write `./tabularr.asc` in place of the address. The `./` tells `zypper` to install this file rather than look for the package online. If you add the repository later, the next upgrade comes from it and keeps your data.

<!-- /repository -->

The install ends with a report of where to open Tabularr and where everything is:

| The report names | Where it is |
|---|---|
| Open it at | `http://localhost:7676/`, and this computer's own addresses for another computer |
| Data folder | `/var/lib/tabularr`, which holds the settings, the databases, and the logs |
| See its state | `systemctl status tabularr` |
| Read its log | `sudo journalctl -u tabularr -e` |

When a firewall turns other computers away from Tabularr's port, the report says other computers cannot reach it yet and prints the commands that open the port. [Open it](#open-it) explains them.

## Add the media tools

FFmpeg, MediaInfo, and MKVToolNix do the work on your files, `inotify-tools` lets Tabularr watch folders, `bzip2` unpacks the speech language model, and Tesseract reads image-based subtitles as text. MediaInfo, MKVToolNix, `inotify-tools`, `bzip2`, and Tesseract come from openSUSE's own repositories, and usually arrive with the package. FFmpeg comes from Packman, a repository you add once. The install report gives the commands for whatever is missing, in order, above the lines that say where to open Tabularr:

<!-- tabs -->
<!-- tab Leap -->

```console title="Leap"
$ sudo zypper addrepo --refresh --priority 90 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Leap_$releasever/' packman
$ sudo zypper install --from packman --allow-vendor-change ffmpeg
$ sudo zypper install mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr
```

Keep the single quotes around the address. `zypper` puts your Leap version in place of `$releasever` itself.

<!-- tab Tumbleweed -->

```console title="Tumbleweed"
$ sudo zypper addrepo --refresh --priority 90 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Tumbleweed/' packman
$ sudo zypper install --from packman --allow-vendor-change ffmpeg
$ sudo zypper install mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr
```

<!-- /tabs -->

<!-- fold What are Packman and a vendor change? -->

Packman is a repository run by openSUSE volunteers, which carries media software openSUSE leaves out of its own. Its FFmpeg can replace some of openSUSE's media libraries with Packman's builds of them. Each package records who built it, its vendor, and `zypper` swaps one vendor's package for another's only when `--allow-vendor-change` says so.

<!-- /fold -->

The first command that reads Packman shows its signing key and asks whether to trust it. Its fingerprint ends in `1ABD 1AFB`, and `a` trusts it from then on.

> [!CAUTION]
> **Use FFmpeg from Packman.** openSUSE's own `ffmpeg` is built without codecs Tabularr needs.

Check that each tool answers with `ffmpeg -version`, `mediainfo --version`, `mkvmerge --version`, and `tesseract --version`. Tabularr starts, scans, and shows your library without them, and a feature that needs a missing tool says which one. Later, {page:Settings.Status} warns about each missing tool, and {page:Settings.Tools} shows the commands for this system.

## Let it read your library folders

The service runs as its own account, `tabularr`. Add that account to the group that owns your library folders, then restart the service. `ls -ld` shows a folder's owner and group:

```console title="Terminal"
$ ls -ld [[/srv/media]]
drwxrwsr-x. 12 sonarr media 4096 Nov  2 10:14 /srv/media
$ sudo usermod -aG [[media]] tabularr
$ sudo systemctl restart tabularr
```

The fourth word, `media` here, is the group. Use your own folder and its group in place of `/srv/media` and `media`. When `ls -ld` shows two numbers, such as `1500 1500`, where the two names should be, the folder is on an NFS share whose accounts live on another computer, such as a NAS. Give that number a group name here first with `sudo groupadd -g 1500 media`, then add `tabularr` to it as above. A file Tabularr writes into a library then takes the group of the folder it lands in, so Sonarr, Radarr, Plex, and you can still change it.

<!-- fold What are owners and groups? -->

Every file and folder has one owner and one group, with separate permissions for its owner, its group, and everyone else. In `drwxrwsr-x`, `rwx` means read, write, and open, and `r-x` means read and open only. The `s` gives a new file the folder's group. `usermod -aG` adds an account to a group, and the `-a` keeps the groups it already has. The service restarts because a running program keeps the groups it started with.

<!-- /fold -->

<!-- fold Where are my drives? -->

Linux has no drive letters. Everything hangs off one tree that starts at `/`, and a disk or a share appears as a folder in it, often under `/mnt`, `/media`, or `/srv`. `df -h` lists each disk with the folder it appears at. If Plex already reads your library, the folders in its library settings are the ones to use here.

<!-- /fold -->

A library folder Tabularr cannot write is named on {page:Settings.Status}, with its owner, its group, and the two commands that fix it.

## Open it

Open `http://localhost:7676` in a browser on the computer itself. From another computer, use this computer's address and port 7676, such as `http://192.168.1.20:7676`. `hostname -I` prints the address, and on a computer that runs Docker it also prints Docker's own `172.17.0.1`, which is not the one to use. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows.

openSUSE's firewall, firewalld, turns other computers away from port 7676 until you open it. The install report checks, and when firewalld is in the way it says other computers cannot reach Tabularr yet and prints the two commands that open the port. The first opens it now, and the second keeps it open after a restart:

```console title="Terminal"
$ sudo firewall-cmd --add-port=7676/tcp
$ sudo firewall-cmd --permanent --add-port=7676/tcp
```

When the computer's network sits in a firewalld zone other than the default one, both commands name that zone, as in `--zone=home`. When another zone lets other computers in, such as those of a VPN, the report says which network cannot reach Tabularr yet and that computers of other networks may.

The install does not open the port itself, because letting other computers in is your choice. When the report says nothing about a firewall, it found none in the way. It also says nothing when rules it does not read could let other computers in, so when another computer still cannot open the address, check the firewall yourself. `sudo firewall-cmd --state` prints `running` when firewalld is on, and a report printed before you turned it on did not check it.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

The Tabularr entry in the applications menu opens Tabularr in its own window when WebKitGTK 4.1 is installed, which `zypper` adds with the package. Without it, as on a minimal image, the entry opens your browser. Its tray icon shows whether the server is running and starts or stops it. To do so it asks for the password of `root`, as `sudo` does. GNOME's password box calls that account Administrator, and KDE Plasma's says it is authenticating as root. KDE Plasma shows the icon, and GNOME shows it with the AppIndicator extension.

> [!NOTE]
> **A new install serves your local network only, and asks no one to sign in.** [Sign in and secure it](sign-in-and-secure-it.md) sets a password and opens it to other networks.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after the install. A new install can ask for a one-time claim code first instead, which only an administrator of this computer can read, when you turn that on before you install, as [The optional claim code](claim-code.md) says.

## Run it day to day

The service starts with the computer. These commands show its state, restart it, and show what it said last:

```console title="Terminal"
$ systemctl status tabularr
$ sudo systemctl restart tabularr
$ sudo journalctl -u tabularr -e
```

A long answer stops and waits, so press `q` to get back to the prompt. The `Status:` line of the first one says what Tabularr is doing. It is `Running on port 7676` once Tabularr is up, and it names the port while another program is using it, which Tabularr waits out. Without `sudo`, `journalctl` prints `-- No entries --`, because openSUSE shows the service's log only to the administrator.

<!-- fold What are `systemctl` and `journalctl`? -->

`systemctl` controls services, the programs that run in the background with no window, as the Services window does on Windows. `journalctl` shows what they printed, `-u tabularr` limits it to this one, and `-e` jumps to the newest lines. `systemctl status` needs no `sudo` because it only reads the service's state.

<!-- /fold -->

<!-- repository -->

Tabularr upgrades with the rest of your system. On Leap that is `sudo zypper update`, and on Tumbleweed `sudo zypper dup`. An upgrade restarts the running service and keeps your data.

The signing key changes every few years, and `zypper` then shows the new one and asks whether to trust it. Compare its fingerprint with the one at `https://packages.tabularr.com` and answer `a`, which trusts it from then on.

<!-- /repository -->

You can also choose *Install Update* on {page:Settings.Status} when it shows a new release. Tabularr's updater, which the package installed and which runs as root only when Tabularr asks, then installs the release with `zypper` and keeps your data, as [Install Update](../../manual/system-tasks/install-update.md) describes.

## If it does not start

Another program may be using port 7676. The install then names that program, and the service waits and starts by itself once the port is free, so close that program. To give Tabularr another port instead, install the `nano` editor with the first command and open the settings file in it with the second. Set `server.port` in `global_config` to another port, save with Ctrl+O and Enter, and leave with Ctrl+X. The service that waits for the port starts on the new port within a few seconds of the save, and the third command is needed only when the service was not waiting, such as after you stopped it. When {page:Setup}'s *Automation* step added webhooks to Sonarr, Radarr, or Bazarr, {page:Settings.Status} then offers *Update Webhooks*, which moves those webhooks to the new port.

```console title="Terminal"
$ sudo zypper install nano
$ EDITOR=nano sudoedit /var/lib/tabularr/config.json
$ sudo systemctl restart tabularr
```

openSUSE's `sudoedit` opens `vi` on its own, which is why the second command names `nano`.

For any other failure, `sudo journalctl -u tabularr -n 50 --no-pager` shows what Tabularr said last.

## After an upgrade

An upgrade, or any restart, while a browser plays a video or downloads a file from Tabularr writes two lines at level `error` to the journal, from the web server. They come in the same second as the stop and look like these, shortened here:

```text title="Lines that are expected at a stop"
{"level":"error","logger":"http","msg":"server shutdown","error":"server graceful shutdown 5s timeout"}
{"level":"error","logger":"http","msg":"waiting for previous server shutdowns","error":"server graceful shutdown 5s timeout"}
```

Nothing failed. Tabularr gives the video or the download 5 seconds before it stops and then closes the connection on purpose, and the web server records that as an error. An upgrade from 0.3.0-beta or an earlier version writes about seven such lines while a Tabularr page is open, some of them from the Mercure hub, which sends a page its live updates, because the earlier version writes them as it stops. A page connects again by itself once Tabularr is back. A line at level `error` at any other time than a stop is a real one.

## Remove it

`sudo zypper remove tabularr` removes Tabularr and keeps `/var/lib/tabularr`, because it holds your library database, settings, logs, backups, and the tools Tabularr downloaded, and a later install picks it up again. Your library files are never touched.

After the removal, the command below deletes your library database, settings, logs, backups, and the tools Tabularr downloaded as well, which cannot be undone. It deletes only what Tabularr made in `/var/lib/tabularr`, and the folder itself once nothing else is left in it, so a file you put there yourself stays, and the command lists each one it left. The command stays until `/var/lib/tabularr` is gone, so once you have moved those files out, running it again deletes the rest. It also lists any folder where you had Tabularr keep its database, backups, or other data outside `/var/lib/tabularr`, and deletes nothing in it.

```console title="Delete the data as well"
$ sudo bash /var/lib/tabularr-removed/delete-data-root.sh
```

<!-- repository -->

The repository stays until you remove it:

```console title="Remove the repository"
$ sudo zypper removerepo tabularr
```

<!-- /repository -->
