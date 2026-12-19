---
title: Install with rootless Podman
description: Podman runs Tabularr's image under your own account, with no root and no daemon, and systemd starts it with the computer.
order: 15
facts:
  Needs: Podman 4.4 or newer, and passt
  Tested on: Debian 13, Ubuntu 24.04, Fedora 44, Rocky 9, and Arch Linux
  Runs as: Your own account
covers:
  - deploy/podman
  - deploy/docker/Dockerfile
  - deploy/docker/entrypoint.sh
  - page:Settings.Libraries
  - page:Settings.Status
  - deploy/docker/healthcheck.php
  - src/Core/Lifecycle/ContainerData.php
  - page:Settings.Backups
---

Rootless means the container runs as you rather than as the administrator, so nothing it does can reach further than your own account can. The image is the one [Install with Docker](install-with-docker.md) uses, and it holds Tabularr, its PHP runtime, and the media tools. systemd starts it from a quadlet, a short file that tells Podman how to run the container.

<!-- fold What are an image and a container? -->

An image is a sealed copy of a program with everything it needs, which is downloaded once. A container is that image running, kept apart from the rest of the computer. A container can be thrown away and made again, so your settings and your library live outside it.

<!-- /fold -->

## Check your system

Podman's version decides whether this works, and one line of the quadlet differs between Podman 4 and Podman 5. A quadlet needs Podman 4.4 or newer.

| System | Podman it installs | passt |
|---|---|---|
| Debian 13 | 5.4 | Arrives with Podman |
| Ubuntu 24.04 | 4.9 | Arrives with Podman |
| Fedora 44 | 5.8 | Arrives with Podman |
| Rocky 9 and AlmaLinux 9 | 5.8 | Arrives with Podman |
| Arch Linux | 6.2 | Arrives with Podman |
| Rocky 8 and AlmaLinux 8 | 4.9, which cannot run it as your own account | Not available |
| Debian 12 | 4.3, too old for a quadlet | Not installed |

The table gives the version each system's own repositories install. On Debian 12, use the [Debian and Ubuntu](debian-and-ubuntu.md) package instead. On Rocky 8 and AlmaLinux 8, use the [Fedora, Rocky, and RHEL](fedora-rocky-and-rhel.md) package, because the system does not let your account run a container under systemd and no repository offers passt.

passt is the package that holds `pasta`, the network this page uses. It hands Tabularr each visitor's own address, so Tabularr can tell a visitor on your network from one anywhere else.

## Install Podman

Open a [terminal](install-on-linux.md#find-out-which-system-you-have) and install Podman with your system's package manager. `sudo` shows nothing as you type your password, not even dots, so type it and press Enter:

<!-- tabs -->
<!-- tab Debian and Ubuntu -->

```console title="Debian and Ubuntu"
$ sudo apt install podman
```

<!-- tab Fedora, Rocky, and AlmaLinux -->

```console title="Fedora, Rocky, and AlmaLinux"
$ sudo dnf install podman
```

<!-- tab Arch Linux -->

```console title="Arch Linux"
$ sudo pacman -Syu podman
```

<!-- /tabs -->

<!-- fold What is `sudo`? -->

Linux keeps the power to change the whole system for one administrator account, `root`, and your own account changes only your own files. `sudo` runs the one command after it as `root`, which is why installing a package or restarting a service starts with it. It asks for your own password, so a program running as you cannot change the system behind your back, much as Windows asks whether to let an app make changes to your device. It then trusts you for a few minutes. Only the accounts an administrator allowed may use it, usually the first one made when the system was installed.

<!-- /fold -->

Then check both versions:

```console title="Terminal"
$ podman --version
podman version 5.4.2
$ command -v pasta
/usr/bin/pasta
```

The first line must read 4.4 or newer. The second prints where `pasta` is, and prints nothing when passt is missing. On Debian and Ubuntu that happens when `apt` is set to skip recommended packages, and installing passt fixes it:

<!-- tabs -->
<!-- tab Debian and Ubuntu -->

```console title="Debian and Ubuntu"
$ sudo apt install passt
```

<!-- tab Fedora, Rocky, and AlmaLinux -->

```console title="Fedora, Rocky, and AlmaLinux"
$ sudo dnf install passt
```

<!-- tab Arch Linux -->

```console title="Arch Linux"
$ sudo pacman -S passt
```

<!-- /tabs -->

Without passt the service fails to start, and `journalctl --user -u tabularr` says pasta was not found.

On Debian, skipping recommended packages also leaves out `dbus-user-session`, which lets Podman hand each container to systemd. Check for it:

```console title="Debian"
$ dpkg -s dbus-user-session | grep Status
Status: install ok installed
```

When `dpkg` says the package is not installed, install it and restart the computer:

```console title="Debian"
$ sudo apt install dbus-user-session
$ sudo reboot
```

Without it Tabularr still starts, but `podman exec`, which runs a command inside the container, fails with `OCI permission denied`.

<!-- fold What is a recommended package? -->

A package can name others it works best with. `apt` installs those too unless it is told to skip them, which some servers are set up to do to stay small.

<!-- /fold -->

## Write the quadlet

Run every command from here on as yourself, without `sudo` unless it is shown. Make the folder systemd reads your quadlets from, and open a new file there:

```console title="Terminal"
$ mkdir -p ~/.config/containers/systemd
$ nano ~/.config/containers/systemd/tabularr.container
```

`nano` is a text editor that runs in the terminal. Rocky and Arch Linux may not have it yet, so install it first with `sudo dnf install nano` or `sudo pacman -S nano`.

<!-- fold Why can I not see `.config`? -->

A name that starts with a dot is hidden, so `ls` leaves it out and `ls -a` shows it. Programs keep their settings in hidden folders like this one inside your home folder, which `~` stands for.

<!-- /fold -->

Paste this in with Ctrl+Shift+V, or with a right-click in a window on Windows. Put the image the download page names in `Image`, and your own library folder in place of `/srv/media`.

```ini title="tabularr.container"
[Unit]
Description=Tabularr (Podman container)
Documentation=https://tabularr.com/guides/getting-started/install-with-rootless-podman
After=network-online.target
Wants=network-online.target

[Container]
Image=[[<the image from the download page>]]
ContainerName=tabularr
PublishPort=7676:7676
Network=pasta:--host-lo-to-ns-lo,-4
Volume=tabularr-data:/data
UserNS=keep-id:uid=1000,gid=1000
Volume=[[/srv/media]]:/media
SecurityLabelDisable=true
Environment=TABULARR_QUADLET=1
# Environment=TABULARR_CLAIM_CODE=1
HealthCmd=/usr/local/bin/frankenphp php-cli /app/deploy/docker/healthcheck.php
HealthInterval=30s
HealthTimeout=90s
HealthStartPeriod=1s
HealthRetries=1

[Service]
TimeoutStopSec=45
TimeoutStartSec=300
Restart=on-failure
RestartSec=10
RestartPreventExitStatus=69 78

[Install]
WantedBy=default.target
```

On Podman 4, such as on Ubuntu 24.04, write `Network=pasta:--map-gw,-4` in place of the `Network` line. Podman 4's passt does not know `--host-lo-to-ns-lo`, so the service never starts, and `journalctl --user -u tabularr` says `unrecognized option '--host-lo-to-ns-lo'`.

Press Ctrl+O and Enter to save, then Ctrl+X to leave `nano`.

| Line | What it does |
|---|---|
| `Network=pasta:--host-lo-to-ns-lo,-4` | Hands Tabularr each visitor's own address, so it can tell your network from the internet, and keeps it on IPv4, so a visitor over IPv6 reaches it only through a [reverse proxy](behind-a-reverse-proxy.md). The fold below the table says why each part is there |
| `Network=pasta:--map-gw,-4` | The line for Podman 4. It hands Tabularr each visitor's own address as well, and lets Tabularr reach other programs on this computer, as [Reach a program on this computer](#reach-a-program-on-this-computer) says |
| `UserNS=keep-id:uid=1000,gid=1000` | Runs Tabularr as you, so it can change the files you own. Without it your files look like a stranger's inside the container, and every rename fails |
| `Volume=tabularr-data:/data` | Keeps Tabularr's settings, databases, and logs in a Podman volume |
| `Volume=/srv/media:/media` | Shows your library folder to Tabularr as `/media`. Add a line for each other folder |
| `SecurityLabelDisable=true` | Lets the container read your folders on Fedora, Rocky, and AlmaLinux, whose SELinux would refuse it, without relabeling a file. Other systems ignore it |
| `Environment=TABULARR_QUADLET=1` | Tells Tabularr that this file starts it, so the steps its log gives name this file and its service |
| `Environment=TABULARR_CLAIM_CODE=1` | Makes a new install ask for a claim code, which the log prints, before anyone can use it. The line starts with a `#`, which keeps it off, so remove the `#` before the first start to turn it on, as [The optional claim code](claim-code.md) says |
| `HealthCmd=` and the four lines after it | Let Podman ask Tabularr every 30 seconds whether it answers, so `podman ps` shows the container as `healthy`, or as `unhealthy` when Tabularr stops answering. Podman runs each check from a timer of your own account, so `systemctl --user list-timers` lists one you did not add |
| `TimeoutStartSec=300` | Gives the first start time to prepare the image |
| `RestartPreventExitStatus=69 78` | Keeps a start Tabularr refused stopped, rather than retrying it every 10 seconds |

<!-- fold Why does the `Network` line have those parts? -->

Podman 5 hands Tabularr each visitor's own address already, and Podman 4 without this line hands it every visitor from 10.0.2.100, which Tabularr takes for a local address. `--host-lo-to-ns-lo` matters only when this computer has no address on your network, such as a rented server reached only at a public address, because without it opening Tabularr from this computer itself is refused as if it came from the internet. `-4` keeps Tabularr on IPv4, because Podman can hand Tabularr a visitor over IPv6 as if it came from this computer, and *Network Access* could then not refuse one from the internet.

<!-- /fold -->

## Let it run while you are signed out

Your own services stop when you sign out and do not start at boot, unless your account lingers. Turn that on once:

```console title="Terminal"
$ sudo loginctl enable-linger "$USER"
$ loginctl show-user "$USER" --property=Linger
Linger=yes
```

This is the one command that needs `sudo`, because over SSH your account may not grant linger to itself.

## Start it

```console title="Terminal"
$ systemctl --user daemon-reload
$ systemctl --user start tabularr
$ systemctl --user status tabularr
```

<!-- fold What does `--user` mean? -->

`systemctl` alone controls the computer's services, which need `sudo`. `systemctl --user` controls your own account's services, which run as you and need no `sudo`. systemd is the program behind both, which starts services and watches them.

<!-- /fold -->

The first command turns the quadlet into a service, and the second starts it. The first start fetches and prepares the image, which takes between a few seconds and about three and a half minutes, so wait for the prompt to come back. `status` then reads `active (running)`.

Open `http://localhost:7676` in a browser on the computer itself. From another computer, use this computer's address and port 7676, such as `http://192.168.1.20:7676`. [The computer's address](../monitoring/uptime-monitors.md#the-computers-address) says how to find it. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows. A library's path is the one inside the container, such as `/media/Movies`.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

> [!NOTE]
> **A new install serves your local network only, and asks no one to sign in.** [Sign in and secure it](sign-in-and-secure-it.md) sets a password and opens it to other networks.

The first start can take some minutes and prints nothing while it does. If Podman says that the address is already in use, another program has port 7676. Change the first 7676 in the `PublishPort` line to a free one, such as 7677.

A start ends with the lines you need: the address and where the data is. `podman logs tabularr` shows them. If the last lines warn that `/data` is on a volume without a name, or that no folder or volume is mounted there, fix that before you set anything up, as [Keep the data outside the container](#keep-the-data-outside-the-container) says.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after its first start. A new install can ask for a one-time claim code first instead, which the log prints, when you turn that on before the first start, as [The optional claim code](claim-code.md) says.

## Keep the data outside the container

systemd removes the container each time the service stops, and everything kept inside it goes with it. The `Volume=tabularr-data:/data` line keeps Tabularr's settings and databases in a volume instead. Tabularr runs without that line, so nothing looks wrong until the service restarts or the computer does. The log's last lines and {page:Settings.Status} both say so. The path after the colon has to be `/data`.

On a new install, add the line under `[Container]` and restart the service:

```console title="Terminal"
$ systemctl --user daemon-reload
$ systemctl --user restart tabularr
```

On an install you have set up, copy the data out first. Do not stop the service, because that deletes the data. Pausing the container holds Tabularr still while you copy:

```console title="Terminal"
$ mkdir -p ~/tabularr-data
$ podman pause tabularr
$ podman cp tabularr:/data/. ~/tabularr-data
```

Then add `Volume=%h/tabularr-data:/data` under `[Container]` in the quadlet, where `%h` stands for your home folder, and restart the service with the two commands above. The log's last line now says that the data is in the folder you mounted, and your libraries are there as before.

<!-- fold What is a volume? -->

A volume is a folder Podman keeps for a container, under a name. It stays when the container goes, and the next container that names it finds everything as it was.

<!-- /fold -->

### When the log says the data is kept in memory

A `Tmpfs` line at `/data` keeps the data in the computer's memory, which is empty again after every stop. Podman makes that memory folder belong to the administrator, so with the `UserNS` line above Tabularr cannot write it and does not start, and its log says to replace the line with `Volume=tabularr-data:/data`. Nothing was kept then, so replace the line and restart the service with the two commands above.

A `Tmpfs` line that lets Tabularr write the folder, such as `Tmpfs=/data:U`, which gives it to the account Tabularr runs as, or `Tmpfs=/data:mode=1777`, which lets every account write it, lets Tabularr start, so copy the data out while Tabularr runs. Make a backup on {page:Settings.Backups} first, so that the copy holds one. Then run these. The second copies the data from memory into the container's own disk, and the third copies it from there into your home folder. The third may warn that it skips the socket `admin.sock`, which Tabularr makes again each time it starts:

```console title="Terminal"
$ mkdir -p ~/tabularr-data
$ podman exec tabularr cp -a /data/. /tmp/tabularr-data
$ podman cp tabularr:/tmp/tabularr-data/. ~/tabularr-data
```

Then replace the `Tmpfs` line with `Volume=%h/tabularr-data:/data` and restart the service with the two commands above. The copy is taken while Tabularr runs, so if the new container reports a damaged database, restore that backup on {page:Settings.Backups}.

### When the container was started with `podman run`

A container started with `podman run` rather than from a quadlet is not reached by `systemctl --user stop tabularr`, so its log names it by its ID, a name such as `6349f15d0ae8`, and gives the commands for it instead. Before you set anything up, they remove the container with its data and say to start it again with your `podman run` command and `-v tabularr-data:/data` added to it. Once it holds data, they pause the container, copy its data into a volume named `tabularr-data`, and remove the container, then say to start it again the same way and to delete the old volume once it opens. It is paused rather than stopped, because a container started with `--rm` deletes its data when it stops. {page:Settings.Status} shows the same commands.

If `podman pause` answers `cannot pause the container without a cgroup`, or that the freezer is not supported, your account had no user session of systemd when the container started. That happens when you reach the account with `sudo -u` or `su` rather than signing in to it, and when the account does not linger. Podman then runs the container without systemd, and a container that runs that way cannot be paused. Do these steps in this order:

1. Make a backup on {page:Settings.Backups}, so that the copy holds one.
2. Skip the pause, and run the log's copy command while Tabularr runs.
3. Remove the container with the log's `rm -f` command, from the same terminal you started it in.
4. Turn on linger, as [Let it run while you are signed out](#let-it-run-while-you-are-signed-out) shows.
5. Sign out, then sign in again over SSH or at the computer itself, so that the new sign-in starts your user session.
6. Start the container again from that sign-in with your `podman run` command and `-v tabularr-data:/data` added to it.

From then on `podman pause` works. Turn on linger only after the old container is gone, because Podman then keeps its containers' state in another folder and loses track of the one that still runs, which it can then neither pause nor remove. The copy was taken while Tabularr ran, so if the new container reports a damaged database, restore that backup on {page:Settings.Backups}.

## Reach a program on this computer

Tabularr reaches another program on this computer, such as Sonarr, at an address that depends on Podman's version, which `podman --version` prints.

| Podman | Quadlet line | *Address or Host* |
|---|---|---|
| 5, such as on Fedora 44 | `Network=pasta:--host-lo-to-ns-lo,-4`, as written above | `host.containers.internal` |
| 4, such as on Ubuntu 24.04 | `Network=pasta:--map-gw,-4`, as written above | The default gateway, which `ip route` prints after `default via`, such as `192.168.1.1` |

On Podman 4, `host.containers.internal` is the container's own address, so the connection is refused.

On Podman 5, `host.containers.internal` reaches a program that listens on every address, as Sonarr does unless told otherwise. A program that listens only on `127.0.0.1` answers at neither address. Change the line to `Network=pasta:--host-lo-to-ns-lo,--map-gw,-4`, and it answers at the default gateway. Visitors keep their own addresses with each of these lines. After changing the line, run `systemctl --user daemon-reload` and restart the service.

## Run it day to day

The service starts with the computer, because the quadlet's last section says so and your account lingers. There is nothing to enable. These commands show its state, restart it, and show what Tabularr said last:

```console title="Terminal"
$ systemctl --user status tabularr
$ systemctl --user restart tabularr
$ journalctl --user -u tabularr -e
```

A long answer stops and waits, so press `q` to get back to the prompt.

To show another library folder, add a `Volume=` line to the quadlet, then run `systemctl --user daemon-reload` and restart the service.

## Upgrade it

Fetch the newer image, then restart the service. The `tabularr-data` volume keeps your data.

> [!CAUTION]
> **Check that the quadlet has a `Volume` line for `/data` first.** The restart deletes the data of one that has none, so copy it out as [Keep the data outside the container](#keep-the-data-outside-the-container) says. This prints the line: `grep ":/data" ~/.config/containers/systemd/tabularr.container`.

```console title="Terminal"
$ podman pull [[<the image from the download page>]]
$ systemctl --user restart tabularr
```

### Let Podman upgrade it

Podman can fetch a newer image and restart Tabularr by itself once a day. Add this line under `[Container]` in the quadlet:

```ini title="tabularr.container"
AutoUpdate=registry
```

Then load the changed quadlet and turn on Podman's daily check:

```console title="Terminal"
$ systemctl --user daemon-reload
$ systemctl --user enable --now podman-auto-update.timer
```

Podman then asks the registry once a day whether the image in the `Image` line changed, pulls it when it did, and restarts the service. The `Image` line needs the registry's name, as `ghcr.io/tabularr/tabularr:latest` has, and a tag that moves to each release, such as `latest`, because an image tagged with a version never changes. `podman auto-update --dry-run` shows what the next check would update.

<!-- fold What does the timer do? -->
A systemd timer starts a service at set times, as a scheduled task does on Windows. `podman-auto-update.timer` comes with Podman and starts `podman auto-update` each day, which looks at every container whose quadlet says `AutoUpdate=registry`. `--user` runs it as your own account, as the Tabularr service runs.
<!-- /fold -->

## Remove it

Stop the service and delete the quadlet. Your library files are never touched.

```console title="Terminal"
$ systemctl --user stop tabularr
$ rm ~/.config/containers/systemd/tabularr.container
$ systemctl --user daemon-reload
```

The `tabularr-data` volume keeps your data, so a later install picks it up again.

```console title="Delete the data as well"
$ podman volume rm tabularr-data
```
