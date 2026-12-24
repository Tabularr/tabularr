---
title: Arch Linux
description: The Arch package installs Tabularr as a service you start once, after which it starts with the computer.
order: 6
parent: install-on-linux
facts:
  Package: .pkg.tar.zst
  Tested on: Arch Linux
  Media tools: One command after the install
covers:
  - deploy/arch
  - deploy/linux/tabularr.service
  - deploy/linux/com.tabularr.tabularr.desktop
  - deploy/run-app.sh
  - bin/install-summary.php
  - bin/tool-report.php
  - page:Settings.Status
  - page:Settings.Tools
  - page:Settings.Libraries
---

This page is for Arch Linux itself. A system built on Arch, such as Manjaro or EndeavourOS, has not been tested, and Tabularr does not offer it commands for the media tools.

## Before you start

You need a 64-bit Intel or AMD computer and an account that may use `sudo`, which runs a command as the administrator. `sudo` shows nothing as you type your password, not even dots, so type it and press Enter. Arch supports no partial upgrade, so bring the whole system up to date in a [terminal](install-on-linux.md#find-out-which-system-you-have) before you install anything:

```console title="Terminal"
$ sudo pacman -Syu
```

<!-- fold What is `sudo`? -->

Linux keeps the power to change the whole system for one administrator account, `root`, and your own account changes only your own files. `sudo` runs the one command after it as `root`, which is why installing a package or restarting a service starts with it. It asks for your own password, so a program running as you cannot change the system behind your back, much as Windows asks whether to let an app make changes to your device. It then trusts you for a few minutes. Only the accounts an administrator allowed may use it, usually the first one made when the system was installed.

<!-- /fold -->

## Download the package

On the download page, pick Arch Linux and save the file. Its name ends with `.x86_64.pkg.tar.zst`. A browser saves it in your `Downloads` folder. On a server with no browser, first move into a new, empty folder that only your account can write to with `cd "$(mktemp -d)"`, because in a folder that other accounts can write to, such as `/tmp`, another account could change the file before it is installed. Then copy the link from the download page and fetch it there with `curl -LO` followed by the link.

## Install the package

Go to the folder that holds the file, install it, then start the service. An Arch package leaves its service stopped, and `enable --now` starts it now and at every boot:

```console title="Terminal"
$ cd ~/Downloads
$ sudo pacman -U ./{file:arch}
$ sudo systemctl enable --now tabularr
```

On a server, stay in the folder you fetched the file to and leave out the `cd`. Type the whole file name. A name with a `*` can pick an older download in the same folder.

<!-- fold What do `~` and `cd` mean? -->

`~` is your home folder, `/home/you`, which holds your own files as `C:\Users\you` does on Windows. `cd` moves the terminal into a folder. Capitals count on Linux, so `downloads` and `Downloads` are two different names.

<!-- /fold -->

<!-- fold What are `pacman` and a dependency? -->

`pacman` is the package manager of Arch Linux. It installs programs from a file like this one and from repositories, the online collections your system trusts. A dependency is another package a program needs, and `pacman` fetches each one for you, which is why a Linux install takes one command rather than a row of installers.

<!-- /fold -->

The install ends with a report. It gives the command that starts the service, because Arch never starts one, and you ran it above. `pacman` lists the optional packages after it.

| The report names | Where it is |
|---|---|
| Then open | `http://localhost:7676/` |
| Data folder | `/var/lib/tabularr`, which holds the settings, the databases, and the logs |
| See its state | `systemctl status tabularr` |
| Read its log | `sudo journalctl -u tabularr -e` |

## Add the media tools

FFmpeg, MediaInfo, and MKVToolNix do the work on your files, `inotify-tools` lets Tabularr watch folders, and Tesseract reads image-based subtitles as text. They are optional dependencies, which `pacman` never installs on its own, so a new install has none of them. The install report gives one command that adds them all, above the command that starts the service:

```console title="Terminal"
$ sudo pacman -Syu --needed ffmpeg mediainfo mkvtoolnix-cli inotify-tools tesseract
```

Tesseract needs the data of at least one language, so `pacman` lists the packages that hold one, such as `tesseract-data-eng` for English, and asks you to enter the number of one. Any of them works, because Tabularr reads subtitles with language models of its own, which {page:Settings.Tools} installs.

Check that each tool answers with `ffmpeg -version`, `mediainfo --version`, `mkvmerge --version`, and `tesseract --version`. Tabularr starts, scans, and shows your library without them, and a feature that needs a missing tool says which one. Later, {page:Settings.Status} warns about each missing tool, and {page:Settings.Tools} shows the same command.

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

Open `http://localhost:7676` in a browser on the computer itself. From another computer, use this computer's address and port 7676, such as `http://192.168.1.20:7676`. `ip -brief address` prints the address. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows.

Arch runs no firewall until you add one. The install report checks none, because it runs before the service starts. With ufw on, `sudo ufw allow 7676/tcp` lets other computers in. With firewalld, `sudo firewall-cmd --add-port=7676/tcp` opens the port now, and the same command with `--permanent` after `firewall-cmd` keeps it open after a restart.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

The Tabularr entry in the applications menu opens Tabularr in its own window once `webkit2gtk-4.1` is installed, and your browser until then. `libayatana-appindicator` adds the window's tray icon, which shows whether the server is running and starts or stops it, and `polkit` lets the icon ask for your password to do so. KDE Plasma shows the icon, and GNOME shows it with the AppIndicator extension:

```console title="Terminal"
$ sudo pacman -S --needed webkit2gtk-4.1 libayatana-appindicator polkit
```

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

To upgrade, update the system with `sudo pacman -Syu`, download the newer package, and install it with `pacman -U` the same way. It restarts the running service and keeps your data.

You can also choose *Install Update* on {page:Settings.Status} when it shows a new release. Tabularr's updater, which the package installed and which runs as root only when Tabularr asks, then installs the release with `pacman` and keeps your data, as [Install Update](../../manual/system-tasks/install-update.md) describes.

## If it does not start

Another program may be using port 7676. The install then names that program. A service you start anyway waits and starts by itself once the port is free, so close that program. To give Tabularr another port instead, change its settings file. A new Arch install has no text editor, so the first command adds one. The second opens the settings file. Set `server.port` in `global_config` to another port and save. Save with Ctrl+O and Enter, and leave with Ctrl+X. A service that waits for the port starts on the new port within a few seconds of the save, and the third command is needed only when the service was not waiting, such as after you stopped it. When {page:Setup}'s *Automation* step added webhooks to Sonarr, Radarr, or Bazarr, {page:Settings.Status} then offers *Update Webhooks*, which moves those webhooks to the new port.

```console title="Terminal"
$ sudo pacman -S --needed nano
$ EDITOR=nano sudoedit /var/lib/tabularr/config.json
$ sudo systemctl restart tabularr
```

For any other failure, `sudo journalctl -u tabularr -n 50 --no-pager` shows what Tabularr said last.

## After an upgrade

An upgrade, or any restart, while a browser plays a video or downloads a file from Tabularr writes two lines at level `error` to the journal, from the web server. They come in the same second as the stop and look like these, shortened here:

```text title="Lines that are expected at a stop"
{"level":"error","logger":"http","msg":"server shutdown","error":"server graceful shutdown 5s timeout"}
{"level":"error","logger":"http","msg":"waiting for previous server shutdowns","error":"server graceful shutdown 5s timeout"}
```

Nothing failed. Tabularr gives the video or the download 5 seconds before it stops and then closes the connection on purpose, and the web server records that as an error. An upgrade from 0.3.0-beta or an earlier version writes about seven such lines while a Tabularr page is open, some of them from the Mercure hub, which sends a page its live updates, because the earlier version writes them as it stops. A page connects again by itself once Tabularr is back. A line at level `error` at any other time than a stop is a real one.

### An upgrade that was cut short

When the power goes, or `pacman` is killed, while it replaces Tabularr's files, it can leave only a part of them and a record of the package it can't read. The next `pacman -U` then ends with "invalid or corrupted package". When it says instead that it is "unable to lock database", first run `sudo rm /var/lib/pacman/db.lck`, once no other `pacman` runs. Remove the record, and install the package you downloaded again, over the files that are there:

```console title="Install it again"
$ sudo rm -r /var/lib/pacman/local/tabularr-*
$ sudo pacman -U --overwrite '*' ./{file:arch}
```

`--overwrite` writes over only the files the package holds. When the computer started again in the meantime, Tabularr does not run yet, and `sudo systemctl start tabularr` starts it. Your library, your settings, and the tasks that waited are in `/var/lib/tabularr`, which an upgrade never touches.

## Remove it

`sudo pacman -R tabularr` removes Tabularr, and `sudo pacman -Rns tabularr` removes the dependencies nothing else needs as well. Both keep `/var/lib/tabularr`, because it holds your library database, settings, logs, backups, and the tools Tabularr downloaded, and a later install picks it up again. Your library files are never touched.

After the removal, the command below deletes your library database, settings, logs, backups, and the tools Tabularr downloaded as well, which cannot be undone. It deletes only what Tabularr made in `/var/lib/tabularr`, and the folder itself once nothing else is left in it, so a file you put there yourself stays, and the command lists each one it left. The command stays until `/var/lib/tabularr` is gone, so once you have moved those files out, running it again deletes the rest. It also lists any folder where you had Tabularr keep its database, backups, or other data outside `/var/lib/tabularr`, and deletes nothing in it.

```console title="Delete the data as well"
$ sudo bash /var/lib/tabularr-removed/delete-data-root.sh
```
