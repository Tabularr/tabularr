---
title: Install with Docker
description: One container runs Tabularr on any Linux host or NAS, with its data in one folder and your library folders mounted beside it.
order: 14
facts:
  Needs: Docker with Compose
  Tested on: Debian 13, Ubuntu 24.04, OpenMediaVault 8, TrueNAS SCALE 25.10, and CasaOS 0.4
  Media tools: Inside the image
covers:
  - deploy/docker/compose.yaml
  - deploy/docker/Dockerfile
  - deploy/docker/entrypoint.sh
  - page:Settings.Libraries
  - page:Settings.Status
  - deploy/docker/healthcheck.php
  - src/Core/Lifecycle/ContainerData.php
  - page:Settings.Backups
---

The image holds Tabularr, its PHP runtime, and the media tools, so the host needs only Docker. It is tested on Docker 29 with Compose, on Debian 13, Ubuntu 24.04, OpenMediaVault 8, TrueNAS SCALE 25.10, and CasaOS 0.4. On Windows, [Docker Desktop on Windows](docker-desktop-on-windows.md) covers what differs there, and [Install with rootless Podman](install-with-rootless-podman.md) runs the same image with no root and no Docker.

<!-- fold What are an image and a container? -->

An image is a sealed copy of a program with everything it needs, which is downloaded once. A container is that image running, kept apart from the rest of the computer. A container can be thrown away and made again, so your settings and your library live outside it.

<!-- /fold -->

<!-- fold What is Compose? -->

Compose starts containers from a file that describes them, so one command brings Tabularr up the same way each time. The file sits in a folder of its own, and `docker compose` reads the file in the folder you run it from.

<!-- /fold -->

## Check Docker

A NAS that offers apps or containers has Docker already. On any other Linux host, check in a terminal:

```console title="Terminal"
$ docker --version
$ docker compose version
```

Each prints its version. `command not found` means Docker is missing, and Docker's own install guide at docs.docker.com covers each system. If `docker compose` answers that `compose` is not a docker command, install Docker's Compose plugin, which that guide covers too. A command that answers permission denied needs `sudo` in front of it, or your account in the `docker` group.

## Write the compose file

Make an empty folder and open a new file in it with `nano`, a text editor that runs in the terminal. If the system answers that `nano` is not found, install it with the system's package manager, such as `sudo apt install nano`.

```console title="Terminal"
$ mkdir ~/tabularr
$ cd ~/tabularr
$ nano compose.yaml
```

Paste the file below into `nano` with Ctrl+Shift+V, or with a right-click in a window on Windows. Put the image the download page names in `image`, and your own library folder in place of `/srv/media`. Keep the spaces at the start of each line, because they give the file its meaning. Save with Ctrl+O and Enter, and leave with Ctrl+X.

```yaml title="compose.yaml"
services:
  tabularr:
    image: [[<the image from the download page>]]
    container_name: tabularr
    ports:
      - "0.0.0.0:7676:7676"
    # user: "568:568"
    volumes:
      - tabularr-data:/data
      - [[/srv/media]]:/media
    stop_grace_period: 45s
    restart: unless-stopped
    environment:
      TABULARR_STAY_DOWN: "1"
      PUID: "[[1000]]"
      PGID: "[[1000]]"
      # Remove the # on the next line to ask for a claim code.
      # TABULARR_CLAIM_CODE: "1"
    init: false

volumes:
  tabularr-data:
```

`/data` holds Tabularr's settings, databases, and logs. Everything else in the container is the program, so a newer image replaces it without touching your data. `tabularr-data` is a Docker volume, a folder that Docker keeps for the container and that the last two lines of the file make. It stays when the container is removed, and the next container finds it again. A folder of yours works in its place, such as `- ./data:/data` for a `data` folder beside this file.

<!-- fold How do I read the `ports` and `volumes` lines? -->

Each line has two sides of a colon, with the host on the left and the container on the right. `/srv/media:/media` shows the host's `/srv/media` to Tabularr as `/media`, and `tabularr-data:/data` shows the volume to Tabularr as `/data`. `7676:7676` passes the host's port to Tabularr's.

<!-- /fold -->

<!-- fold What do the other lines of the file do? -->

| Line | What it does |
|---|---|
| `container_name: tabularr` | Names the container `tabularr`, the name the commands on this page use |
| `# user: "568:568"` | Names the account Tabularr runs as, in place of `PUID` and `PGID`. The `#` keeps it off, and the next section says when to use it |
| `init: false` | Tells Docker to add no starting program of its own, because the image starts one already. It matters only where Docker's settings add one to every container |

`stop_grace_period`, `restart`, and `TABULARR_STAY_DOWN` are the lines a NAS form leaves out, which a section below explains.

<!-- /fold -->

> [!CAUTION]
> **Keep `0.0.0.0` at the start of the `ports` line.** It takes visitors over IPv4 only. A line without it, such as `"7676:7676"`, or one for IPv6, such as `"[::]:7676:7676"`, also takes visitors over IPv6. Docker hands each of those to Tabularr from its own address on this computer, which Tabularr counts as local, so *Local Network Only* lets every visitor over IPv6 in. To reach Tabularr over IPv6, put a reverse proxy in front of it, as [Behind a reverse proxy](behind-a-reverse-proxy.md) says.

<!-- fold What is IPv6? -->

IPv6 is the newer form of internet address, written with colons, such as `2001:db8::50`. Most home networks and many internet providers hand out both kinds, so a visitor may arrive over either one.

<!-- /fold -->

## Run it as the account that owns your files

Tabularr runs as the account `PUID` and `PGID` name, so set them to whoever owns your library folders. The host prints both numbers:

```console title="Terminal"
$ stat -c '%u %g' [[/srv/media]]
1000 1000
```

The container starts as root only long enough to take that account's IDs and take over `/data`, then runs Tabularr as that account. A mount under `/data` is never taken over, and `PUID: 0` is refused.

The files Tabularr creates in `/data` can be read by that account and its group, and by no other account of the host. So read a log file of the volume, or of the folder you mounted at `/data`, as that account, as a member of its group, or with `sudo`. `docker compose logs` and the {page:Settings.Logs} page in Tabularr show the logs without any of that.

<!-- fold What are `PUID` and `PGID`? -->

Linux knows an account by a number, its user ID, and a group by another, its group ID. `PUID` and `PGID` hand those numbers to the container, which has no accounts of its own to match by name. `id` prints your own numbers, and `stat` above prints the folder's.

<!-- /fold -->

<!-- fold What is root? -->

Root is Linux's administrator account, which may do anything. `sudo` runs one command as root.

<!-- /fold -->

A NAS field named Run As, or the `user:` line in the compose file with its `#` removed and the account's two numbers in it, does the same job without the root start. `/data` must then already belong to that account. Set one of the two, because `user:` wins and the container logs that `PUID` was ignored.

> [!NOTE]
> **`PGID` decides whether Tabularr can write beside your files.** A subtitle, a renamed file, or a converted track lands in your library folder, so Tabularr's group needs write access there.

## Keep the lines a NAS form leaves out

A NAS app form writes only the fields it shows. Copy these three lines into whatever it asks you to paste:

| Line | Why |
|---|---|
| `restart: unless-stopped` | Starts Tabularr again after the host reboots |
| `TABULARR_STAY_DOWN: "1"` | Keeps Tabularr stopped after you shut it down in Tabularr, which the restart line would otherwise undo |
| `stop_grace_period: 45s` | Gives Tabularr 45 seconds to stop, because it waits up to 30 seconds for running tasks to finish and needs the rest to close down, before Docker stops the container |

The first two work together, so set both or neither.

## Start it

```console title="Terminal"
$ docker compose up -d
$ docker compose logs -f
```

The first command starts Tabularr in the background, and the second shows what it says. Press Ctrl+C to stop reading the log, which leaves Tabularr running.

If Docker says that the port is already allocated or the address already in use, another program has port 7676. Change the first 7676 in the `ports` line to a free one, such as 7677.

A start ends with the lines you need: the address and where the data is.

```text title="The end of a first start"
[entrypoint] Tabularr is running, and it listens on port 7676 inside this container. A browser reaches it only at a port of this computer that was published for the container, such as http://localhost:7676 for a container started with `-p 7676:7676` or with the ports line of compose.yaml.
[entrypoint] A container cannot see which ports were published for it, so if that address does not answer, look in the PORTS column of `docker ps`, which is empty for a container started without a published port.
[entrypoint] Its settings, databases, and logs are in /data, the volume tabularr_tabularr-data.
```

If the last line is a warning that `/data` is on a volume without a name, or that no folder or volume is mounted there, fix that before you set anything up, as [Keep the data outside the container](#keep-the-data-outside-the-container) says.

Open `http://localhost:7676` in a browser on the host itself. From another computer, use the host's address and port 7676, such as `http://192.168.1.20:7676`. [The computer's address](../monitoring/uptime-monitors.md#the-computers-address) says how to find the host's. A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows. A library's path is the one inside the container, such as `/media/Movies`.

When Sonarr, Radarr, or Bazarr runs in a container, it reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

> [!NOTE]
> **A new install serves your local network only, and asks no one to sign in.** [Sign in and secure it](sign-in-and-secure-it.md) sets a password and opens it to other networks.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after its first start. A new install can ask for a one-time claim code first instead, which the log prints, when you turn that on before the first start, as [The optional claim code](claim-code.md) says.

## Keep the data outside the container

A container is made to be thrown away, and everything kept inside it goes with it. The `- tabularr-data:/data` line keeps Tabularr's settings and databases in a volume instead, which stays when the container goes. Tabularr runs without that line, so nothing looks wrong until the container is removed, such as by `docker compose down`. The log's last lines and {page:Settings.Status} both say so. The path after the colon has to be `/data`, so `tabularr-data:/dat` and `tabularr-data:/data/databases` both leave it unmounted.

On a new install, correct the line and run `docker compose up -d`.

On an install you have set up, copy the data out first. Run these in the folder that holds `compose.yaml`, with `sudo` in front of the second if it answers permission denied:

```console title="Terminal"
$ docker compose stop
$ docker cp tabularr:/data/. ./data
```

Then add `- ./data:/data` under `volumes` in `compose.yaml`, with the spaces the other lines there have, and start Tabularr on it. The data then stays in the `data` folder beside the file, which works as well as the volume:

```console title="Terminal"
$ docker compose up -d
```

The log's last line now says that the data is in the folder you mounted, and your libraries are there as before.

<!-- fold What is mounting? -->

Mounting shows a folder of the host inside the container, under a path of its own. The container reads and writes the host's folder there, so what it writes stays when the container goes.

<!-- /fold -->

### When the log says the data is kept in memory

A `tmpfs` line at `/data` keeps the data in the host's memory, which is empty again after every stop, so copy the data out while Tabularr runs. Make a backup on {page:Settings.Backups} first, so that the copy holds one. Then run these in the folder that holds `compose.yaml`. The first copies the data from memory into the container's own disk, because `docker cp` does not read a `tmpfs`, and the second copies it from there into `./data`:

```console title="Terminal"
$ docker exec tabularr cp -a /data/. /tmp/tabularr-data
$ docker cp tabularr:/tmp/tabularr-data/. ./data
```

Then replace the `tmpfs` line with `- ./data:/data` under `volumes` and run `docker compose up -d`. The copy is taken while Tabularr runs, so if the new container reports a damaged database, restore that backup on {page:Settings.Backups}.

### When the container was started with `docker run`

A container started with `docker run` rather than from `compose.yaml` is not reached by `docker compose stop`, so its log names it by its ID, a name such as `6349f15d0ae8`, and gives the commands for it instead. Before you set anything up, they remove the container with its data and say to start it again with your `docker run` command and `-v tabularr-data:/data` added to it. Once it holds data, they pause the container, copy its data into a volume named `tabularr-data`, and remove the container, then say to start it again the same way and to delete the old volume once it opens. It is paused rather than stopped, because a container started with `--rm` deletes its data when it stops. {page:Settings.Status} shows the same commands.

## Read the container's health

`docker compose ps` shows the container's health beside its state, as Portainer and a NAS do.

| Health | What it means |
|---|---|
| `starting` | Tabularr has not answered yet |
| `healthy` | Tabularr answers |
| `unhealthy` | Tabularr does not answer, its start was refused, it was shut down from its menu, or it waits for you |

This prints the reason an unhealthy container gives:

```console title="Terminal"
$ docker inspect --format '{{json .State.Health.Log}}' tabularr
```

A refused start and a shutdown from the menu both leave the container up with nothing running in it. Docker's `restart` line looks only at containers that stop, so neither starts again by itself. Fix what the log names, then run `docker compose restart`. A tool that restarts unhealthy containers, such as autoheal, starts an app again that you shut down from its menu.

## Put the data on the host's own disks

Tabularr keeps its databases in `/data`, and SQLite cannot run on an SMB share. Tabularr refuses to start there and says why on the first line of its log. Mount the share as a library folder instead, which is what a NAS is for.

Give the container at least 256 MB of memory. A first scan of 1,830 files fails under 128 MB and finishes under 256 MB, and below 256 MB {page:Settings.Status} says so. 512 MB or 1 GB is comfortable.

> [!CAUTION]
> **Stop Tabularr before you roll back a snapshot.** A rollback while Tabularr runs damages its database, and a restart does not repair it. After a rollback with Tabularr stopped, the container can restart over and over on the web server's certificate store, which is kept in `.local` and `.config` in the data folder. Delete those two folders before you start Tabularr again, and Tabularr makes them anew.

After a host remount of a library folder, restart the container. A running container keeps seeing the folder as it was, and the next scan finds everything again.

## Upgrade it

Run these in the folder that holds `compose.yaml`.

```console title="Terminal"
$ docker compose pull
$ docker compose up -d
```

The new image replaces the program and keeps the `tabularr-data` volume.

## Run it day to day

Run these in the folder that holds `compose.yaml`. The first stops Tabularr, the second starts it again, and the third shows what it says until you press Ctrl+C.

```console title="Terminal"
$ docker compose stop
$ docker compose start
$ docker compose logs -f
```

## Remove it

`docker compose down` in the folder removes the container and keeps the volume, so a later `docker compose up -d` picks your data up again. Your library files are never touched. To delete the data as well, remove the volume, which Docker names after the folder:

```console title="Delete the data as well"
$ docker volume rm tabularr_tabularr-data
```
