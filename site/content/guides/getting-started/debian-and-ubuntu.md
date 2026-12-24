---
title: Debian and Ubuntu
description: The .deb installs Tabularr on Debian, Ubuntu, and the systems built on them as a service that starts with the computer.
order: 3
parent: install-on-linux
facts:
  Package: .deb
  Tested on: Debian 12, Debian 13, and Ubuntu 24.04
  Media tools: Arrive with the package
covers:
  - deploy/debian
  - deploy/linux/tabularr.service
  - deploy/linux/com.tabularr.tabularr.desktop
  - deploy/run-app.sh
  - bin/install-summary.php
  - src/Core/Diagnostics/HostFirewall.php
  - bin/tool-report.php
  - bin/check-port.php
  - page:Settings.Status
  - page:Settings.Tools
  - page:Settings.Libraries
---

This page is for Debian 12 and 13 and Ubuntu 24.04, where the package is tested. A system built on Debian or Ubuntu, such as Linux Mint or Pop!_OS, takes the same package and the same commands, though it has not been tested.

## Before you start

You need a 64-bit Intel or AMD computer and an account that may use `sudo`, which runs a command as the administrator. Check both in a [terminal](install-on-linux.md#find-out-which-system-you-have):

```console title="Terminal"
$ dpkg --print-architecture
amd64
$ sudo true
[sudo] password for you:
```

`amd64` means the package fits. `sudo true` does nothing except ask for your password. `sudo` shows nothing as you type your password, not even dots, so type it and press Enter. If `sudo` answers that you are not in the sudoers file, ask whoever set up the computer to add your account, or sign in as one that has it.

<!-- fold What is `sudo`? -->

Linux keeps the power to change the whole system for one administrator account, `root`, and your own account changes only your own files. `sudo` runs the one command after it as `root`, which is why installing a package or restarting a service starts with it. It asks for your own password, so a program running as you cannot change the system behind your back, much as Windows asks whether to let an app make changes to your device. It then trusts you for a few minutes. Only the accounts an administrator allowed may use it, usually the first one made when the system was installed.

<!-- /fold -->

<!-- repository -->

## Add the repository

Two commands add Tabularr's package repository. The first saves the public key that signs it, and the second tells `apt` where it is:

```console title="Terminal"
$ sudo wget -O /etc/apt/keyrings/tabularr.gpg.new https://packages.tabularr.com/tabularr.gpg && sudo mv /etc/apt/keyrings/tabularr.gpg.new /etc/apt/keyrings/tabularr.gpg
$ sudo wget -O /etc/apt/sources.list.d/tabularr.sources.new https://packages.tabularr.com/tabularr.sources && sudo mv /etc/apt/sources.list.d/tabularr.sources.new /etc/apt/sources.list.d/tabularr.sources
```

Each command downloads to a name that ends in `.new` and moves the file into place only once it is complete, so a download that fails leaves a file you already have as it was. The package never adds the repository for you. The key is trusted for this repository alone, so it cannot vouch for any other package on your system. A minimal system without `wget` gets it with `sudo apt install wget`.

<!-- fold What are a repository and a signing key? -->

A repository is an online collection of packages that your system trusts and checks for new versions. Your system came with its own, and you can add others. Each list of versions in one is signed with a secret key only its publisher holds, and the key you save here is the public half, which can check a signature and cannot make one. A list that somebody changed on the way fails the check, and nothing is installed from it.

<!-- /fold -->

## Install the package

```console title="Terminal"
$ sudo apt update
$ sudo apt install tabularr
```

KDE's Discover and GNOME Software list Tabularr as well once `apt update` has run, so you can install it there instead. `apt` fetches the media tools the package recommends and starts the service.

<!-- until then -->

## Download the package

On the download page, pick Debian and Ubuntu and save the file. Its name ends with `.amd64.deb`. A browser saves it in your `Downloads` folder. On a server with no browser, first move into a new, empty folder that only your account can write to with `cd "$(mktemp -d)"`, because in a folder that other accounts can write to, such as `/tmp`, another account could change the file before it is installed. Then copy the link from the download page and fetch it there with `wget` followed by the link.

## Install the package

Go to the folder that holds the file, refresh the list of packages, then install it:

```console title="Terminal"
$ cd ~/Downloads
$ sudo apt update
$ sudo apt install ./{file:deb}
```

On a server, stay in the folder you fetched the file to and leave out the `cd`. `apt update` fetches the current list of packages, so `apt` downloads the versions the repositories still hold. Without it, on a system not updated for a few weeks, the install stops on `404  Not Found` errors and installs nothing.

<!-- fold What do `~` and `cd` mean? -->

`~` is your home folder, `/home/you`, which holds your own files as `C:\Users\you` does on Windows. `cd` moves the terminal into a folder. Capitals count on Linux, so `downloads` and `Downloads` are two different names.

<!-- /fold -->

The `./` tells `apt` to install this file rather than look for a package of that name online. `apt` then fetches the media tools the package recommends and starts the service. Use `apt` rather than `dpkg -i`, which installs no recommended package. Type the whole file name. A name with a `*` can pick an older download in the same folder.

<!-- /repository -->

<!-- fold What are `apt` and a dependency? -->

`apt` is the package manager of Debian and Ubuntu. It installs programs from a package file and from repositories, the online collections your system trusts, and `apt update` fetches their current lists. A dependency is another package a program needs, and `apt` fetches each one for you, which is why a Linux install takes one command rather than a row of installers.

<!-- /fold -->

<!-- repository -->

### Install a downloaded file instead

The download page has the same package as a file, for a computer with no way to the repository. Go to the folder that holds it, such as your `Downloads` folder, and install it:

```console title="Terminal"
$ cd ~/Downloads
$ sudo apt update
$ sudo apt install ./{file:deb}
```

The `./` tells `apt` to install this file rather than look for the package online. Use `apt` rather than `dpkg -i`, which installs no recommended package. Type the whole file name. A name with a `*` can pick an older download in the same folder. If you add the repository later, the next upgrade comes from it and keeps your data.

<!-- /repository -->

After the install of a downloaded file, `apt` may end with a notice that the file could not be accessed by user `_apt`. Nothing is wrong, and the install is complete.

Your software app may call the download potentially unsafe or from a third party, because it did not come from your system's own store. On Ubuntu the software app cannot upgrade Tabularr from a download, so upgrade in a terminal.

### Install on a server

On a minimal Debian 13 with no desktop, the install above adds about 420 packages and downloads about 390 MB. The packages Tabularr recommends include WebKitGTK, which draws the Tabularr window, and WebKitGTK brings most of a desktop's libraries with it. A server that nobody sits at needs none of them, so install Tabularr and its media tools without the recommended packages, which comes to about 200 packages and about 210 MB. The command names `bzip2` too, because it unpacks the speech language model that *Set Languages of Undetermined Audio Tracks* can use:

<!-- repository -->

```console title="Terminal"
$ sudo apt update
$ sudo apt install --no-install-recommends tabularr ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr
```

To install a downloaded file this way, write `./` and the whole file name in place of `tabularr`.

<!-- until then -->

```console title="Terminal"
$ sudo apt update
$ sudo apt install --no-install-recommends ./{file:deb} ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr
```

<!-- /repository -->

A server installed this way has no Tabularr window, no tray icon, and no `pkexec`. The window's *Start Server*, *Stop Server*, and *Enter the Claim Code* buttons are therefore not there, and the Tabularr menu entry opens your browser instead. Tabularr itself works the same, and you open it in a browser at its address.

The install ends with a report of where to open Tabularr and where everything is. The report comes after the lines of every other package. Ubuntu Server then prints its own list of the services that it restarted, so scroll up a little to find the report there:

| The report names | Where it is |
|---|---|
| Open it at | `http://localhost:7676/`, and this computer's own addresses for another computer |
| Data folder | `/var/lib/tabularr`, which holds the settings, the databases, and the logs |
| See its state | `systemctl status tabularr` |
| Read its log | `sudo journalctl -u tabularr -e` |

When a firewall turns other computers away from Tabularr's port, the report says other computers cannot reach it yet and prints the command that opens the port. [Open it](#open-it) explains it.

## Check the media tools

FFmpeg, MediaInfo, and MKVToolNix do the work on your files, `inotify-tools` lets Tabularr watch folders, `bzip2` unpacks the speech language model, and Tesseract reads image-based subtitles as text. `apt` installs all six with the package. Check that each answers:

```console title="Terminal"
$ ffmpeg -version
$ mediainfo --version
$ mkvmerge --version
$ tesseract --version
```

A system set to skip recommended packages installs none of them. The install report then gives the command that adds every missing one, above the lines that say where to open Tabularr, and it is this one when all six are missing:

```console title="Terminal"
$ sudo apt install ffmpeg mediainfo mkvtoolnix inotify-tools bzip2 tesseract-ocr
```

Tabularr starts, scans, and shows your library without them, and a feature that needs a missing tool says which one. Later, {page:Settings.Status} warns about each missing tool, and {page:Settings.Tools} shows the commands for this system.

## Let it read your library folders

The service runs as its own account, `tabularr`. Add that account to the group that owns your library folders, then restart the service. `ls -ld` shows a folder's owner and group:

```console title="Terminal"
$ ls -ld [[/srv/media]]
drwxrwsr-x 12 sonarr media 4096 Nov  2 10:14 /srv/media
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

Ubuntu carries a firewall, ufw, which stays off until someone turns it on, and Debian has none unless you add one. When ufw is on, it turns other computers away from port 7676. The install report checks, and then it says other computers cannot reach Tabularr yet and prints the command that opens the port:

```console title="Terminal"
$ sudo ufw allow 7676/tcp
```

The new rule goes after every rule you already have, so an address you or fail2ban banned stays banned. When a ufw rule of your own turns away every computer on your network, such as `sudo ufw deny 7676/tcp`, the report names that rule and prints no command, because only changing your rule would let them in. When your rules turn one network away and let other computers in, such as those of a VPN, the report says which network cannot reach Tabularr and that computers of other networks may. With firewalld in place of ufw, the report prints the two `firewall-cmd` commands that [the Fedora page](fedora-rocky-and-rhel.md#open-it) explains.

The install leaves the port closed, because letting other computers in is your call. A report that says nothing about a firewall found none in the way, or found only rules it cannot read, which might let other computers in. If another computer still cannot open the address, check the firewall yourself. `sudo ufw status` prints `Status: active` when ufw is on, and a report printed before you turned it on did not check it.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

The Tabularr entry in the applications menu opens Tabularr in its own window. The window needs WebKitGTK, which `apt` installs with the package, and without it the entry opens your browser. Its tray icon shows whether the server is running and starts or stops it, asking for your password to do so. KDE Plasma shows the icon, and GNOME shows it with the AppIndicator extension.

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

Tabularr upgrades with the rest of your system, through your software center or these two commands. An upgrade restarts the running service and keeps your data:

```console title="Terminal"
$ sudo apt update
$ sudo apt upgrade
```

When `apt update` says the repository's key is missing or expired, run the first command under [Add the repository](#add-the-repository) again. The key changes every few years, and a computer that was off through the change still holds the old one.

<!-- until then -->

To upgrade, download the newer package and install it the same way. It restarts the running service and keeps your data.

<!-- /repository -->

You can also choose *Install Update* on {page:Settings.Status} when it shows a new release. Tabularr's updater, which the package installed and which runs as root only when Tabularr asks, then installs the release with `apt` and keeps your data, as [Install Update](../../manual/system-tasks/install-update.md) describes.

## If it does not start

Another program may be using port 7676. The install then names that program, and the service waits and starts by itself once the port is free, so close that program. To give Tabularr another port instead, open the settings file with the first command, set `server.port` in `global_config` to another port, and save. Save with Ctrl+O and Enter, and leave with Ctrl+X. The service that waits for the port starts on the new port within a few seconds of the save, and the second command is needed only when the service was not waiting, such as after you stopped it. When {page:Setup}'s *Automation* step added webhooks to Sonarr, Radarr, or Bazarr, {page:Settings.Status} then offers *Update Webhooks*, which moves those webhooks to the new port.

```console title="Terminal"
$ sudoedit /var/lib/tabularr/config.json
$ sudo systemctl restart tabularr
```

For any other failure, `sudo journalctl -u tabularr -n 50 --no-pager` shows what Tabularr said last.

## After an upgrade

### Error lines in the journal

An upgrade, or any restart, while a browser plays a video or downloads a file from Tabularr writes two lines at level `error` to the journal, from the web server. They come in the same second as the stop and look like these, shortened here:

```text title="Lines that are expected at a stop"
{"level":"error","logger":"http","msg":"server shutdown","error":"server graceful shutdown 5s timeout"}
{"level":"error","logger":"http","msg":"waiting for previous server shutdowns","error":"server graceful shutdown 5s timeout"}
```

Nothing failed. Tabularr gives the video or the download 5 seconds before it stops and then closes the connection on purpose, and the web server records that as an error. An upgrade from 0.3.0-beta or an earlier version writes about seven such lines while a Tabularr page is open, some of them from the Mercure hub, which sends a page its live updates, because the earlier version writes them as it stops. A page connects again by itself once Tabularr is back. A line at level `error` at any other time than a stop is a real one.

<!-- repository -->

### `apt` says Tabularr needs to be reinstalled

When the computer lost power while an upgrade was installing Tabularr, `apt` can refuse every later upgrade with this message:

```text
E: The package tabularr needs to be reinstalled, but I can't find an archive for it.
```

Tabularr itself is fine. It starts again with the computer, on the version it had and with your data. The power cut emptied the list of Tabularr's versions that `apt` had just saved, and `apt update` keeps that empty list as long as the repository has not changed. Delete the list, fetch it again, and let the package system finish the step it was in the middle of:

```console title="Terminal"
$ sudo rm /var/lib/apt/lists/*tabularr*
$ sudo apt update
$ sudo dpkg --configure -a
```

Then `sudo apt upgrade` installs the new version and keeps your data.

<!-- fold What is the list `apt` keeps? -->

`apt update` saves a list of the versions each repository offers under `/var/lib/apt/lists`, and `apt` installs only what that list names. The `*` in the first command stands for any text, so it deletes only the files whose names contain `tabularr`. `dpkg` is the program under `apt` that unpacks and sets up each package, and `--configure -a` finishes every package that a cut left half set up.

<!-- /fold -->

<!-- /repository -->

## Remove it

`sudo apt remove tabularr` removes Tabularr. `sudo apt purge tabularr` removes its service settings as well. Both keep `/var/lib/tabularr`, because it holds your library database, settings, logs, backups, and the tools Tabularr downloaded, and a later install picks it up again. Each command ends by naming that folder and the command that deletes it. Your library files are never touched.

After the removal, the command below deletes your library database, settings, logs, backups, and the tools Tabularr downloaded as well, which cannot be undone. It deletes only what Tabularr made in `/var/lib/tabularr`, and the folder itself once nothing else is left in it, so a file you put there yourself stays, and the command lists each one it left. The command stays until `/var/lib/tabularr` is gone, so once you have moved those files out, running it again deletes the rest. It also lists any folder where you had Tabularr keep its database, backups, or other data outside `/var/lib/tabularr`, and deletes nothing in it.

```console title="Delete the data as well"
$ sudo bash /var/lib/tabularr-removed/delete-data-root.sh
```

<!-- repository -->

The repository stays until you remove it:

```console title="Remove the repository"
$ sudo rm /etc/apt/sources.list.d/tabularr.sources /etc/apt/keyrings/tabularr.gpg
```

<!-- /repository -->
