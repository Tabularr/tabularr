---
title: Fedora, Rocky, and RHEL
description: The .rpm installs Tabularr on Fedora and on Red Hat Enterprise Linux 8 and 9 and their rebuilds, Rocky Linux and AlmaLinux, as a service that starts with the computer.
order: 4
parent: install-on-linux
facts:
  Package: .rpm
  Tested on: Fedora 44, Rocky 9, and Rocky 8
  Media tools: Need extra repositories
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
  - page:Settings.Status
  - page:Settings.Tools
  - page:Settings.Libraries
---

This page is for Fedora and for versions 8 and 9 of Red Hat Enterprise Linux, Rocky Linux, and AlmaLinux. The package is tested on Fedora 44, Rocky 9, and Rocky 8. Version 10 of the Red Hat family has not been tested, and Tabularr has no measured commands for its media tools.

## Before you start

You need a 64-bit Intel or AMD computer and an account that may use `sudo`, which runs a command as the administrator. In a [terminal](install-on-linux.md#find-out-which-system-you-have), `cat /etc/os-release` names the system and its version, and `uname -m` prints `x86_64` on a computer the package fits. `sudo` shows nothing as you type your password, not even dots, so type it and press Enter.

<!-- fold What is `sudo`? -->

Linux keeps the power to change the whole system for one administrator account, `root`, and your own account changes only your own files. `sudo` runs the one command after it as `root`, which is why installing a package or restarting a service starts with it. It asks for your own password, so a program running as you cannot change the system behind your back, much as Windows asks whether to let an app make changes to your device. It then trusts you for a few minutes. Only the accounts an administrator allowed may use it, usually the first one made when the system was installed.

<!-- /fold -->

<!-- repository -->

## Add the repository

Two commands add Tabularr's package repository. The first saves the public key that signs it, and the second tells `dnf` where it is:

```console title="Terminal"
$ sudo curl -fo /etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr.new https://packages.tabularr.com/tabularr.asc && sudo mv /etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr.new /etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr
$ sudo curl -fo /etc/yum.repos.d/tabularr.repo.new https://packages.tabularr.com/tabularr.repo && sudo mv /etc/yum.repos.d/tabularr.repo.new /etc/yum.repos.d/tabularr.repo
```

Each command downloads to a name that ends in `.new` and moves the file into place only once it is complete, so a download that fails leaves a file you already have as it was. Adding it is your choice, and the package never does it for you.

<!-- fold What are a repository and a signing key? -->

A repository is an online collection of packages that your system trusts and checks for new versions. Your system came with its own, and you can add others. Each list of versions in one is signed with a secret key only its publisher holds, and the key you save here is the public half, which can check a signature and cannot make one. A list that somebody changed on the way fails the check, and nothing is installed from it.

<!-- /fold -->

## Install the package

```console title="Terminal"
$ sudo dnf install tabularr
```

Rocky, AlmaLinux, and RHEL ask whether to import the key, once for the list of versions and once for the package. Compare the fingerprint with the one at `https://packages.tabularr.com` and answer `y`. Fedora takes the key you saved without asking once its `dnf` is up to date, and asks the same before that. Fedora's `dnf` first prints `repomd.xml GPG signature verification error: Signing key not found`, which is expected, because it has not imported the key yet, and the next lines import it. GNOME Software lists Tabularr on Fedora as well, so you can install it there instead. `dnf` fetches the media tools its own repositories carry and starts the service.

<!-- until then -->

## Download the package

On the download page, pick Fedora and Rocky and save the file. Its name ends with `.x86_64.rpm`. A browser saves it in your `Downloads` folder. On a server with no browser, first move into a new, empty folder that only your account can write to with `cd "$(mktemp -d)"`, because in a folder that other accounts can write to, such as `/tmp`, another account could change the file before it is installed. Then copy the link from the download page and fetch it there with `curl -LO` followed by the link.

## Install the package

Go to the folder that holds the file, then install it:

```console title="Terminal"
$ cd ~/Downloads
$ sudo dnf install ./{file:rpm}
```

On a server, stay in the folder you fetched the file to and leave out the `cd`.

<!-- fold What do `~` and `cd` mean? -->

`~` is your home folder, `/home/you`, which holds your own files as `C:\Users\you` does on Windows. `cd` moves the terminal into a folder. Capitals count on Linux, so `downloads` and `Downloads` are two different names.

<!-- /fold -->

The `./` tells `dnf` to install this file rather than look for a package of that name online. `dnf` then fetches the media tools its own repositories carry and starts the service. Use `dnf` rather than `rpm -i`, which installs no recommended package. Type the whole file name. A name with a `*` can pick an older download in the same folder.

<!-- /repository -->

<!-- fold What are `dnf` and a dependency? -->

`dnf` is the package manager of Fedora and the Red Hat family. It installs programs from a package file and from repositories, the online collections your system trusts. A dependency is another package a program needs, and `dnf` fetches each one for you, which is why a Linux install takes one command rather than a row of installers.

<!-- /fold -->

<!-- repository -->

### Install a downloaded file instead

The download page has the same package as a file, for a computer with no way to the repository. Go to the folder that holds it, such as your `Downloads` folder, and install it:

```console title="Terminal"
$ cd ~/Downloads
$ sudo dnf install ./{file:rpm}
```

The `./` tells `dnf` to install this file rather than look for the package online. Use `dnf` rather than `rpm -i`, which installs no recommended package. Type the whole file name. A name with a `*` can pick an older download in the same folder. If you add the repository later, the next upgrade comes from it and keeps your data.

<!-- /repository -->

Your software app may call a downloaded file potentially unsafe or from a third party, because it did not come from your system's own store. On Fedora the software app cannot upgrade Tabularr from a download, so upgrade in a terminal.

The install ends with a report of where to open Tabularr and where everything is:

| The report names | Where it is |
|---|---|
| Open it at | `http://localhost:7676/`, and this computer's own addresses for another computer |
| Data folder | `/var/lib/tabularr`, which holds the settings, the databases, and the logs |
| See its state | `systemctl status tabularr` |
| Read its log | `sudo journalctl -u tabularr -e` |

When a firewall turns other computers away from Tabularr's port, the report says other computers cannot reach it yet and prints the commands that open the port. [Open it](#open-it) explains them.

## Add the media tools

FFmpeg, MediaInfo, and MKVToolNix do the work on your files, `inotify-tools` lets Tabularr watch folders, `bzip2` unpacks the speech language model, and Tesseract reads image-based subtitles as text. Some of them come from repositories your system does not have yet, and the install report gives the commands that add what is missing, in order, above the lines that say where to open Tabularr. They differ by system:

<!-- tabs -->
<!-- tab Fedora -->

MediaInfo, MKVToolNix, `inotify-tools`, `bzip2`, and Tesseract arrive with the package. FFmpeg comes from RPM Fusion, a repository you add once:

```console title="Fedora"
$ sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm
$ sudo dnf install --allowerasing ffmpeg
```

`--allowerasing` lets RPM Fusion's FFmpeg replace the reduced FFmpeg libraries Fedora installs for other programs, such as the window's WebKitGTK. Without it, `dnf` stops at a conflict and installs nothing.

<!-- tab Rocky and AlmaLinux 9 -->

Of the tools, only `bzip2` and Tesseract are in the base repositories. EPEL and CRB carry what the others need, RPM Fusion carries FFmpeg, and MKVToolNix has its own repository:

```console title="Rocky and AlmaLinux 9"
$ sudo dnf install epel-release
$ sudo crb enable
$ sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm
$ sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
$ sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract
```

<!-- tab Rocky and AlmaLinux 8 -->

Of the tools, only `bzip2` and Tesseract are in the base repositories. EPEL and CRB carry what the others need, RPM Fusion carries FFmpeg, and MKVToolNix has its own repository. Version 8 names CRB PowerTools, and `crb enable` turns it on by either name:

```console title="Rocky and AlmaLinux 8"
$ sudo dnf install epel-release
$ sudo crb enable
$ sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm
$ sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
$ sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract
```

On version 8 MediaInfo needs CRB too, so the install report prints `crb enable` whenever MediaInfo is missing, not only for FFmpeg.

<!-- tab RHEL 9 -->

Of the tools, only `bzip2` and Tesseract are in the base repositories, and RHEL's own repositories do not carry `epel-release`, so it comes from EPEL's address:

```console title="RHEL 9"
$ sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm
$ sudo crb enable
$ sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm
$ sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
$ sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract
```

<!-- tab RHEL 8 -->

Of the tools, only `bzip2` and Tesseract are in the base repositories, and RHEL's own repositories do not carry `epel-release`, so it comes from EPEL's address:

```console title="RHEL 8"
$ sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-8.noarch.rpm
$ sudo crb enable
$ sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm
$ sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm
$ sudo dnf install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract
```

<!-- /tabs -->

<!-- fold What are RPM Fusion, EPEL, and CRB? -->

They are repositories, the online collections of packages `dnf` installs from. Fedora and the Red Hat family leave some media tools out of their own, so other projects publish them. RPM Fusion carries FFmpeg, and EPEL carries extra packages for the Red Hat family. CRB is one of the system's own repositories, turned off until you enable it, which EPEL's packages rely on. Version 8 of Rocky Linux and AlmaLinux names it PowerTools, and RHEL names it CodeReady Builder. Adding a repository means installing a small package that tells `dnf` about it.

<!-- /fold -->

`dnf` asks you to accept the signing key of each new repository the first time it installs a package from it. On Rocky Linux, AlmaLinux, and RHEL it asks about three keys, which are those of EPEL, RPM Fusion, and MKVToolNix, and on Fedora it asks about the key of RPM Fusion. These questions are expected. Each question shows the fingerprint of the key, so answer `y` only when it is the fingerprint beside that repository in this table:

| Repository | Fingerprint of its signing key |
|---|---|
| EPEL for version 9 | `FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C` |
| EPEL for version 8 | `94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1` |
| RPM Fusion for version 9 | `EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3` |
| RPM Fusion for version 8 | `8379 35CD 19E1 23AA 7F8A 8E69 979F 0C69 158B 3811` |
| RPM Fusion for Fedora | `E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E` |
| MKVToolNix | `EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6` |

> [!CAUTION]
> **Use FFmpeg from RPM Fusion.** The `ffmpeg-free` package is built without codecs Tabularr needs.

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

Many installs of these systems run a firewall, firewalld, which turns other computers away from port 7676 until you open it. The install report checks, and when firewalld is in the way it says other computers cannot reach Tabularr yet and prints the two commands that open the port. The first opens it now, and the second keeps it open after a restart:

```console title="Terminal"
$ sudo firewall-cmd --add-port=7676/tcp
$ sudo firewall-cmd --permanent --add-port=7676/tcp
```

When the computer's network sits in a firewalld zone other than the default one, both commands name that zone, as in `--zone=home`. When another zone lets other computers in, such as those of a VPN, the report says which network cannot reach Tabularr yet and that computers of other networks may.

The install does not open the port itself, because letting other computers in is your choice. When the report says nothing about a firewall, it found none in the way. It also says nothing when rules it does not read could let other computers in, so when another computer still cannot open the address, check the firewall yourself. `sudo firewall-cmd --state` prints `running` when firewalld is on, and a report printed before you turned it on did not check it.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

The Tabularr entry in the applications menu opens Tabularr in its own window when WebKitGTK 4.1 is installed, which `dnf` adds on Fedora. Versions 8 and 9 of the Red Hat family have no WebKitGTK 4.1, so the entry opens your browser there. Its tray icon shows whether the server is running and starts or stops it, asking for your password to do so. KDE Plasma shows the icon, and GNOME shows it with the AppIndicator extension.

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

A long answer stops and waits, so press `q` to get back to the prompt. The `Status:` line of the first one says what Tabularr is doing. It is `Running on port 7676` once Tabularr is up, and it names the port while another program is using it, which Tabularr waits out.

<!-- fold What are `systemctl` and `journalctl`? -->

`systemctl` controls services, the programs that run in the background with no window, as the Services window does on Windows. `journalctl` shows what they printed, `-u tabularr` limits it to this one, and `-e` jumps to the newest lines. `systemctl status` needs no `sudo` because it only reads. `journalctl` takes `sudo`, because it shows the service's log only to administrators, and an account outside their groups sees `-- No entries --`.

<!-- /fold -->

<!-- repository -->

Tabularr upgrades with the rest of your system, through your software center or this command. An upgrade restarts the running service and keeps your data:

```console title="Terminal"
$ sudo dnf upgrade --refresh
```

`dnf` keeps the list of Tabularr's versions for up to two hours before it fetches it again, and `--refresh` fetches it at once, so this command finds a release as soon as it is out. Your system also fetches the list by itself every few hours, in its own check for updates.

The signing key changes every few years, and an upgrade brings the new one before the old one goes. Fedora then takes it by itself. Rocky, AlmaLinux, and RHEL ask once whether to import it, so compare the fingerprint again and answer `y`. When `dnf` ignores the repository because of a bad signature, the computer was off through the change. Run the first command under [Add the repository](#add-the-repository) again.

<!-- until then -->

To upgrade, download the newer package and install it the same way. It restarts the running service and keeps your data.

<!-- /repository -->

You can also choose *Install Update* on {page:Settings.Status} when it shows a new release. Tabularr's updater, which the package installed and which runs as root only when Tabularr asks, then installs the release with `dnf` and keeps your data, as [Install Update](../../manual/system-tasks/install-update.md) describes.

## If it does not start

Another program may be using port 7676. The install then names that program, and the service waits and starts by itself once the port is free, so close that program. To give Tabularr another port instead, install the `nano` editor with the first command, which Fedora has already, and open the settings file in it with the second. Set `server.port` in `global_config` to another port, save with Ctrl+O and Enter, and leave with Ctrl+X. The service that waits for the port starts on the new port within a few seconds of the save, and the third command is needed only when the service was not waiting, such as after you stopped it. When {page:Setup}'s *Automation* step added webhooks to Sonarr, Radarr, or Bazarr, {page:Settings.Status} then offers *Update Webhooks*, which moves those webhooks to the new port.

```console title="Terminal"
$ sudo dnf install nano
$ EDITOR=nano sudoedit /var/lib/tabularr/config.json
$ sudo systemctl restart tabularr
```

Rocky Linux, AlmaLinux, and RHEL open `vi` without `EDITOR=nano`, which is why the second command names it.

For any other failure, `sudo journalctl -u tabularr -n 50 --no-pager` shows what Tabularr said last.

## After an upgrade

An upgrade, or any restart, while a browser plays a video or downloads a file from Tabularr writes two lines at level `error` to the journal, from the web server. They come in the same second as the stop and look like these, shortened here:

```text title="Lines that are expected at a stop"
{"level":"error","logger":"http","msg":"server shutdown","error":"server graceful shutdown 5s timeout"}
{"level":"error","logger":"http","msg":"waiting for previous server shutdowns","error":"server graceful shutdown 5s timeout"}
```

Nothing failed. Tabularr gives the video or the download 5 seconds before it stops and then closes the connection on purpose, and the web server records that as an error. An upgrade from 0.3.0-beta or an earlier version writes about seven such lines while a Tabularr page is open, some of them from the Mercure hub, which sends a page its live updates, because the earlier version writes them as it stops. A page connects again by itself once Tabularr is back. A line at level `error` at any other time than a stop is a real one.

## Remove it

`sudo dnf remove tabularr` removes Tabularr and keeps `/var/lib/tabularr`, because it holds your library database, settings, logs, backups, and the tools Tabularr downloaded, and a later install picks it up again. Your library files are never touched.

After the removal, the command below deletes your library database, settings, logs, backups, and the tools Tabularr downloaded as well, which cannot be undone. It deletes only what Tabularr made in `/var/lib/tabularr`, and the folder itself once nothing else is left in it, so a file you put there yourself stays, and the command lists each one it left. The command stays until `/var/lib/tabularr` is gone, so once you have moved those files out, running it again deletes the rest. It also lists any folder where you had Tabularr keep its database, backups, or other data outside `/var/lib/tabularr`, and deletes nothing in it.

```console title="Delete the data as well"
$ sudo bash /var/lib/tabularr-removed/delete-data-root.sh
```

<!-- repository -->

The repository stays until you remove it:

```console title="Remove the repository"
$ sudo rm /etc/yum.repos.d/tabularr.repo /etc/pki/rpm-gpg/RPM-GPG-KEY-tabularr
```

<!-- /repository -->
