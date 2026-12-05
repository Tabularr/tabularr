---
title: Docker Desktop on a Mac
description: Docker Desktop runs Tabularr's Linux image on a Mac, with its data in a Docker volume and your library folders mounted from the Mac.
order: 13
parent: install-on-a-mac
facts:
  Needs: Docker Desktop
  Tested on: macOS 27 with Docker Desktop 4.99
  Runs: While you are signed in to the Mac
covers:
  - deploy/docker/compose.yaml
  - deploy/docker/Dockerfile
  - deploy/docker/entrypoint.sh
  - page:Settings.Libraries
  - page:Settings.Security
  - setting:server.listen
---

Docker Desktop runs Linux containers on a Mac in a small Linux machine of its own. Tabularr's image runs there unchanged and reaches your library through folders you share with it.

<!-- fold What are an image and a container? -->

An image is a sealed copy of a program with everything it needs, which is downloaded once. A container is that image running, kept apart from the rest of the computer. A container can be thrown away and made again, so your settings and your library live outside it.

<!-- /fold -->

This was tested on macOS 27.2 with Docker Desktop 4.99, Docker Engine 29.9, and Compose 5.7, on a Mac mini with an Apple M2 and 16 GB. The image for Intel processors ran on the same Mac under Rosetta, Apple's translator, and has not run on an Intel Mac.

## Before you start

| You need | How to check |
|---|---|
| A macOS version Docker Desktop supports, which Docker's [system requirements](https://docs.docker.com/desktop/setup/install/mac-install/) list | Apple menu → About This Mac shows the version |
| Apple silicon or an Intel processor | About This Mac reads Chip for Apple silicon, such as Apple M2, and Processor for Intel |
| An administrator account to put Docker Desktop in Applications | System Settings → Users & Groups reads Admin under your name |
| Memory to share with Docker Desktop's Linux machine | About This Mac reads Memory. On a Mac with 16 GB and 8 processor cores, for example, Docker Desktop gives its Linux machine just under 8 GB and all 8 cores |

Docker Desktop is Docker's own product with its own terms. It is free for personal use, education, and a business with fewer than 250 employees and less than USD 10 million a year in revenue, and a larger company needs a paid Docker subscription.

## Install Docker Desktop

Download Docker Desktop for Mac from docker.com, choosing Apple silicon or Intel chip to match About This Mac. Open the downloaded `Docker.dmg` and drag Docker into the Applications folder.

Docker Desktop does not start by itself after it installs, so open it from Applications. Its first start asks you to accept the Docker Subscription Service Agreement, and it does not run until you do. It asks for no password, because it keeps its commands in a folder of your own rather than a system folder. Tabularr needs no Docker account, so you can skip signing in to one. macOS shows a notification that Docker can run in the background, which needs nothing from you. Docker Desktop's window reads Engine running once it is ready.

Every step from here happens in Terminal, the Mac's window for typing commands, like PowerShell on Windows. Open it from Applications, then Utilities, or press Command+Space, type Terminal, and press Return. To paste a command into Terminal, press Command+V. Docker Desktop adds its commands to Terminal on its first start, so open a new Terminal window after that, because a window that was already open does not see them yet, and check that Docker answers:

```bash title="Terminal"
docker version
docker compose version
```

Each prints its version. `docker version` prints a Server part only while Docker Desktop is running.

## Check that port 7676 is free

Tabularr in Docker answers on port 7676 of this Mac, the same port that [the Mac app](mac-app.md) and [the Homebrew install](homebrew-on-a-mac.md) use, and only one program should hold a port. See whether a program holds it already, in Terminal:

```bash title="Terminal"
lsof -nP -iTCP:7676 -sTCP:LISTEN
```

This prints nothing when no program of yours holds the port. Otherwise it prints the program that holds it under COMMAND, and `Tabularr` or `frankenphp` there is Tabularr's Mac app or its Homebrew install. A program that another account runs shows only with `sudo` in front of the command, which asks for your Mac's password. Either stop that program, or give Tabularr in Docker another port of this Mac, such as 7677:

- Write `"127.0.0.1:7677:7676"` as the `ports` line below, or type 7677 in the Host port field of [Docker Desktop's Run button](#start-it-from-docker-desktops-run-button).
- Open `http://localhost:7677` rather than `http://localhost:7676`. The last 7676 is the port inside the container, which stays.

Check the port before you start the container, because Docker does not always refuse a port that the Mac app holds. When Docker Desktop and the Mac app run in the same account on the Mac, which is the usual setup:

- While the Mac app answers only this Mac, as it does at first, Docker refuses `"127.0.0.1:7676:7676"` and says that the port is not available. But it starts a container published on `"0.0.0.0:7676:7676"` or on Host port 7676 of the Run button. Your browser on this Mac then still opens the Mac app at `http://localhost:7676`, and other computers reach Tabularr in Docker.
- While {setting:server.listen}, on {page:Settings.Security}, is *Any Device on the Network*, Docker refuses `"0.0.0.0:7676:7676"` and Host port 7676, but it starts `"127.0.0.1:7676:7676"`. Then `http://127.0.0.1:7676` opens Tabularr in Docker, while `http://localhost:7676` and other computers open the Mac app.

In both cases two copies of Tabularr share one port, and which one you reach depends on the address you type. When the Mac app runs in another account on the Mac, Docker refuses each of these ports.

## Write the compose file

Make a folder for the compose file and open a new file there in TextEdit:

```bash title="Terminal"
mkdir ~/tabularr
cd ~/tabularr
touch compose.yaml
open -e compose.yaml
```

<!-- fold What do `~`, `cd`, and `touch` mean? -->

`~` is your home folder, the one Finder shows under your name. `cd` moves the Terminal into a folder, so the commands after it work there. `touch` makes an empty file, which `open -e` then opens in TextEdit.

<!-- /fold -->

Paste this in, put the image the download page names in `image`, and put your library folder in place of `~/Movies`.

```yaml title="compose.yaml"
services:
  tabularr:
    image: [[<the image from the download page>]]
    container_name: tabularr
    ports:
      - "127.0.0.1:7676:7676"
    # user: "568:568"
    volumes:
      - tabularr-data:/data
      - [[~/Movies]]:/media
    stop_grace_period: 45s
    restart: unless-stopped
    environment:
      TABULARR_STAY_DOWN: "1"
      # PUID: "1000"
      # PGID: "1000"
      # Remove the # on the next line to ask for a claim code.
      # TABULARR_CLAIM_CODE: "1"
    init: false

volumes:
  tabularr-data:
```

Save it with Command+S and close TextEdit. TextEdit can turn straight quotes into curly ones as you type, so paste the text rather than typing it.

`127.0.0.1:7676:7676` lets only this Mac reach Tabularr. Docker Desktop makes every visitor look like one from your own network, so until a password is set Tabularr serves anyone who reaches the port, on a café's Wi-Fi as much as at home. [Reach it from another computer](#reach-it-from-another-computer) opens the port once a password is set.

<!-- fold What are `127.0.0.1` and `0.0.0.0`? -->

`127.0.0.1` is the address every computer has for itself, and no other computer can reach it. A port published there answers this Mac alone. `0.0.0.0` means every address the Mac has, including the one your network gives it, so a port published there answers any computer that can reach the Mac.

<!-- /fold -->

`tabularr-data` is a Docker volume, which keeps Tabularr's settings, databases, and logs inside Docker Desktop's Linux machine. Keep it a volume rather than a folder on the Mac. 500 writes to a database in the volume take about 3 ms, and the same writes in a folder under `~/Movies` take about 26 ms. Reading 1,000 files 200 times over takes about 0.2 s in the volume and 2.6 s in the folder.

`~/Movies:/media` shows your folder to Tabularr as `/media`, so `~/Movies/Films` is `/media/Films` inside. Add a line for each other folder, such as `/Volumes/Media:/media2` for an external drive. Docker Desktop shares your home folder and `/Volumes` by default, and a folder anywhere else has to be added in its Settings → Resources → File sharing first.

The `PUID` and `PGID` lines stay off with their `#`, as the `user:` line does. The Linux steps on the download page set them, but on a Mac they change nothing that matters: whatever user Tabularr runs as, it can write every folder you own, and every file it writes belongs to you.

<!-- fold What do the other lines of the file do? -->

| Line | What it does |
|---|---|
| `container_name: tabularr` | Names the container `tabularr`, the name the commands on this page use |
| `# user: "568:568"` | Names the account Tabularr runs as, in place of `PUID` and `PGID`. The `#` keeps it off |
| `stop_grace_period: 45s` | Gives running tasks time to finish before Docker stops the container |
| `restart: unless-stopped` | Starts Tabularr again when Docker Desktop starts, unless you stopped it yourself |
| `TABULARR_STAY_DOWN: "1"` | Keeps Tabularr stopped after you shut it down from its menu, which the `restart` line would otherwise undo |
| `init: false` | Tells Docker to add no starting program of its own, because the image starts one already. It matters only where Docker's settings add one to every container |

<!-- /fold -->

## Start it

```bash title="Terminal"
docker compose up -d
docker compose logs -f
```

The first command starts Tabularr in the background, and the second shows what it says. Press Control+C, not Command+C, to stop reading the log, which leaves Tabularr running. The log ends with the address and where the data is. If it ends with a warning that `/data` is on a volume without a name, or that no folder or volume is mounted there, correct the `volumes` lines before you set anything up, because the data then goes with the container. Open `http://localhost:7676` in your browser. If Docker says that the port is not available, a program holds port 7676, as [Check that port 7676 is free](#check-that-port-7676-is-free) says.

A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows. A library's path is the one inside the container, such as `/media/Films`.

Another program in a container reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

Tabularr can rename files and write new ones beside them in your folders, and every file it writes belongs to you on the Mac. Leave *Monitor for Changes* off on these paths, because a change made on the Mac reaches no watch inside the container. Give the library a scan on a schedule instead, as [Schedules](../tasks/schedules.md) describes.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after its first start. A new install can ask for a one-time claim code first instead, which the log prints, when you turn that on before the first start, as [The optional claim code](claim-code.md) says.

## Start it from Docker Desktop's Run button

Docker Desktop can also start Tabularr without a compose file, from the Run button beside the image on its Images page. The fields Tabularr needs are under Optional settings in the window that button opens. A container started with them left empty publishes no port, so no browser reaches it, and keeps its data in a volume without a name, which a new container never gets back. Its log says both in its last lines.

Download the image first, in Terminal, with the image the download page names:

```bash title="Terminal"
docker pull [[<the image from the download page>]]
```

In Docker Desktop, open Images, choose the Run button beside the image, and open Optional settings. Fill in these fields, then choose Run:

| Field | What to type |
|---|---|
| Container name | `tabularr` |
| Host port, beside `:7676/tcp` | `7676`, or another port such as `7677` when [the check above](#check-that-port-7676-is-free) found 7676 taken |
| Host path, under Volumes | `tabularr-data`, which makes a Docker volume of that name |
| Container path, beside it | `/data` |

Choose the + at the end of the Volumes row to add a row for your library folder, with the folder in Host path and `/media` in Container path. Docker Desktop then shows the container's log, and `7676:7676` under the container's name, which opens Tabularr when you choose it. The last line says that the settings, databases, and logs are in the volume `tabularr-data`.

A port typed in Host port answers on every address of this Mac, as `0.0.0.0` does, so other computers can reach it. Set a password right after the first start, as [Reach it from another computer](#reach-it-from-another-computer) says.

The Run button sets no `restart` policy, so this container does not start again by itself when Docker Desktop starts, as the compose file's `restart: unless-stopped` makes it. Start it again with the start button beside it on the Containers page.

### Move a container that was started with the fields left empty

A container that the Run button started with Optional settings left empty keeps its data in a volume without a name, which a new container never gets back. Once that container holds your settings, its log and {page:Settings.Status} give the steps that move everything into a volume named `tabularr-data`, with the container's own Container ID in the commands. The steps go like this:

1. Open a terminal with the `>_` button at the bottom right of Docker Desktop's window, and choose Enable if Docker Desktop asks. Run the two commands the log gives. They look like these, with the Container ID that the Containers page shows for your container:

   ```sh title="Docker Desktop's terminal"
   docker stop [[6349f15d0ae8]]
   docker run --rm --volumes-from [[6349f15d0ae8]] -v tabularr-data:/copy --entrypoint cp $(docker inspect --format "{{.Config.Image}}" [[6349f15d0ae8]]) -a /data/. /copy
   ```

   The first command stops the container, so that its databases are whole. The second copies everything the container keeps into the new volume, through a container of the same image, which keeps each file's owner.
2. Start a new container from the Run button with the fields in the table above. It opens with the same libraries, settings, task history, and sign-in.
3. Once it does, delete the old container on the Containers page. Docker Desktop deletes its volume without a name with it.

Docker Desktop's Volumes page can also copy a volume, but only after you sign in to a Docker account, so these steps do without it.

## Reach it from another computer

Set a password first in [Sign in and secure it](sign-in-and-secure-it.md), as the warning below explains. Then open the port to other computers by changing the ports line in `compose.yaml` to this:

```yaml title="compose.yaml"
      - "0.0.0.0:7676:7676"
```

Save the file, then run this in Terminal. `docker compose up -d` replaces the container with one on the new port and keeps the `tabularr-data` volume, so your settings and password stay.

```bash title="Terminal"
cd ~/tabularr
docker compose up -d
```

Other computers then reach Tabularr at this Mac's address, which System Settings → Network shows under the connection in use. If you turned on the macOS firewall in System Settings → Network → Firewall, check there that it lets Docker accept incoming connections.

> [!CAUTION]
> **Tabularr cannot tell visitors apart under Docker Desktop, so a password is what protects it.** Docker Desktop hands Tabularr every connection from the gateway of the container's network, an address such as 172.17.0.1, so a visitor from anywhere looks like one from your network and passes *Local Network Only*. Set a password before you publish the port on `0.0.0.0`, and never forward port 7676 from your router. With a password set, every visitor signs in, even under *Disabled for Local Addresses*, and a visitor from the internet who reaches the port still sees the sign-in page. {page:Settings.Security} and {page:Settings.Status} say the same on this install. While *Network Access* is *Local Network Only*, {page:Settings.Status} keeps a warning that names both ways out: publish the port on `127.0.0.1`, or set a password. Once a password is set you can dismiss it.

## Keep it running

Docker Desktop runs only while you are signed in to the Mac, and Tabularr runs only while Docker Desktop does. In Docker Desktop, open *Settings → General*, turn on Start Docker Desktop when you sign in to your computer, and apply the change. `restart: unless-stopped` then starts Tabularr again each time Docker Desktop starts, which takes a few seconds. A Mac that runs with nobody at it also needs automatic sign-in, in System Settings → Users & Groups, and with it Tabularr's container runs within about half a minute of the Mac starting.

To stop Tabularr and start it again:

```bash title="Terminal"
cd ~/tabularr
docker compose stop
docker compose start
```

## Upgrade it

```bash title="Terminal"
cd ~/tabularr
docker compose pull
docker compose up -d
```

The new image replaces the program and keeps the `tabularr-data` volume.

## Remove it

`docker compose down` in the folder removes the container and keeps the volume, so a later `docker compose up -d` picks your data up again. Your library files are never touched. To delete the data as well, remove the volume, which Docker names after the folder:

```bash title="Delete the data as well"
docker volume rm tabularr_tabularr-data
```
