---
title: Docker Desktop on Windows
description: Docker Desktop runs Tabularr's Linux image on Windows, with its data in a Docker volume and your library folders mounted from your drives.
order: 9
parent: install-on-windows
facts:
  Needs: Docker Desktop with WSL 2
  Tested on: Windows 11 with Docker Desktop 4.98
  Runs: While you are signed in to Windows
covers:
  - deploy/docker/compose.yaml
  - deploy/docker/Dockerfile
  - deploy/docker/entrypoint.sh
  - page:Settings.Libraries
---

Docker Desktop runs Linux containers on Windows in a small Linux machine of its own, which WSL 2 provides. Tabularr's image runs there unchanged and reaches your library through folders you share with it.

<!-- fold What are an image and a container? -->

An image is a sealed copy of a program with everything it needs, which is downloaded once. A container is that image running, kept apart from the rest of the computer. A container can be thrown away and made again, so your settings and your library live outside it.

<!-- /fold -->

This was tested on Windows 11 25H2 with Docker Desktop 4.98, WSL 3.0, Docker Engine 29.9, and Compose 5.6, in a per-user install. The same run updated Docker Desktop from 4.97 and Tabularr's image from an older build. The [Windows installer](windows-installer.md) is simpler, and it is the way to run Tabularr while nobody is signed in to Windows.

## Before you start

| You need | How to check |
|---|---|
| 64-bit Windows 10 22H2 or Windows 11 23H2, or later. Docker's [system requirements](https://docs.docker.com/desktop/setup/install/windows-install/) say which editions | Settings → System → About in Windows reads 64-bit operating system under System type, and the version under Windows specifications |
| Virtualization turned on in the computer's firmware | Task Manager → Performance → CPU reads Virtualization: Enabled |
| Administrator rights the first time WSL 2 is turned on | Once per computer. Docker Desktop's per-user install and its updates need none |
| 8 GB of memory, which Docker gives as its minimum | Settings → System → About in Windows. On a computer with 12 GB, for example, Docker Desktop's Linux machine uses about 2 GB while Tabularr is idle and 5.5 GB while its databases are busy |

Docker Desktop is Docker's own product with its own terms. It is free for personal use, education, and small businesses, and a larger company needs a paid Docker subscription.

## Install Docker Desktop

Docker Desktop needs WSL 2.1.5 or later, and a per-user install cannot turn WSL on by itself, so set WSL up first. Check the version in PowerShell, which the Start menu finds by name:

```powershell title="PowerShell"
wsl --version
```

With WSL in place, this prints a list of versions, and the first line is the WSL version. Without it, it says WSL is not installed and offers to install it. Press Esc to turn that down and follow the next step instead.

If WSL is missing or older than 2.1.5, right-click PowerShell in the Start menu and choose Run as administrator. Run this there:

```powershell title="PowerShell as administrator"
wsl --update
```

This installs WSL when it is missing and updates it otherwise. When it says the changes take effect after a restart, restart Windows, and otherwise go on without one.

Download Docker Desktop for Windows from docker.com and run the installer. It opens on one Configuration page. Keep Per-user installation, which Docker recommends and which needs no administrator rights, and WSL 2 beneath it, then choose OK. Changing to an all-users install later means uninstalling and installing again. The install ends with Installation succeeded and a Close button, and asks for no restart.

If WSL is still missing, the per-user install stops with Installation failed and names the Virtual Machine Platform feature. Run the command above, restart Windows, and run the installer again. With an older WSL the install succeeds, and Docker Desktop then reads WSL needs updating with the same command and a *Try Again* button.

Docker Desktop does not start by itself after it installs, so open it from the Start menu. On its first start it asks you to accept the Docker Subscription Service Agreement, and then offers to sign in to a Docker account, which Skip passes by. A window that welcomes you to WSL may open beside it, and closing it is harmless. Docker Desktop reads Engine running in its bottom corner once it is ready.

Check that Docker answers in a new PowerShell window:

```powershell title="PowerShell"
docker version
docker compose version
```

Each prints its version. `docker version` prints a Server part only while Docker Desktop is running.

## Check that port 7676 is free

Tabularr in Docker answers on port 7676 of this computer, the same port that Tabularr for Windows from the [Windows installer](windows-installer.md) uses, and only one program can hold a port. See whether a program holds it already, in PowerShell:

```powershell title="PowerShell"
Get-NetTCPConnection -LocalPort 7676 -State Listen -ErrorAction SilentlyContinue |
    ForEach-Object { Get-Process -Id $_.OwningProcess }
```

This prints nothing when the port is free. Otherwise it prints the program that holds it, whose name is under ProcessName, and `frankenphp` there is Tabularr for Windows. Either stop that program, or give Tabularr in Docker another port of this computer, such as 7677:

- Write `"127.0.0.1:7677:7676"` as the `ports` line below, or type 7677 in the Host port field of [Docker Desktop's Run button](#start-it-from-docker-desktops-run-button).
- Open `http://localhost:7677` rather than `http://localhost:7676`. The last 7676 is the port inside the container, which stays.

Docker refuses a port that another program holds, so the two never share it. While Tabularr for Windows holds port 7676, Docker Desktop refuses `127.0.0.1:7676:7676`, `0.0.0.0:7676:7676`, and `7676:7676` alike, with a message that the port is not available, and its Run button shows Failed to run image with the same message.

## Write the compose file

Make a folder for the compose file and open a new file there in Notepad:

```powershell title="PowerShell"
mkdir $HOME\tabularr
cd $HOME\tabularr
notepad compose.yaml
```

Notepad asks whether to create the file, so choose Yes. Paste this in, put the image the download page names in `image`, and put your library folder in place of `C:/Media`. Write the folder with forward slashes.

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
      - [[C:/Media]]:/media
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

Save it and close Notepad.

`127.0.0.1:7676:7676` lets only this computer reach Tabularr. Docker Desktop makes every visitor look like one from your own network, so until a password is set Tabularr serves anyone who reaches the port, on a café's Wi-Fi as much as at home. [Reach it from another computer](#reach-it-from-another-computer) opens the port once a password is set. Published this way, Tabularr answers this computer and other containers, and does not answer at the computer's network address.

<!-- fold What are `127.0.0.1` and `0.0.0.0`? -->

`127.0.0.1` is the address every computer has for itself, and no other computer can reach it. A port published there answers this computer alone. `0.0.0.0` means every address the computer has, including the one your network gives it, so a port published there answers any computer that can reach this one.

<!-- /fold -->

`tabularr-data` is a Docker volume, which keeps Tabularr's settings, databases, and logs inside Docker Desktop's Linux machine. Keep it a volume rather than a folder on your drive. 500 writes to a database in the volume take about 5 ms, and the same writes in a folder on `C:` take about 8 s, because every write crosses from Linux to Windows.

`C:/Media:/media` shows your folder to Tabularr as `/media`, so `C:\Media\Movies` is `/media/Movies` inside. Add a line for each other folder, such as `D:/Series:/series`.

The `PUID` and `PGID` lines stay off with their `#`, as the `user:` line does. The Linux steps on the download page set them, but under Docker Desktop on Windows they change nothing that matters, because Windows decides who may write a folder you share with Docker.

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

```powershell title="PowerShell"
docker compose up -d
docker compose logs -f
```

The first command starts Tabularr in the background, and the second shows what it says. Press Ctrl+C to stop reading the log, which leaves Tabularr running. The log ends with the address and where the data is. If it ends with a warning that `/data` is on a volume without a name, or that no folder or volume is mounted there, correct the `volumes` lines before you set anything up, because the data then goes with the container. Open `http://localhost:7676` in your browser. If Docker says that the port is not available, a program holds port 7676, as [Check that port 7676 is free](#check-that-port-7676-is-free) says.

A Windows Security window can come up, asking whether to allow public and private networks to access Docker Desktop Backend. Choose Cancel. Tabularr still opens on this computer, and [Reach it from another computer](#reach-it-from-another-computer) lets others in after you set a password. Allow opens every port Docker Desktop publishes, not only Tabularr's.

A new install opens {page:Setup}, which connects your apps and adds your libraries, as [Your first hour](your-first-hour.md#connect-your-apps) shows. A library's path is the one inside the container, such as `/media/Movies`.

Another program in a container reaches Tabularr at a different address, which [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists.

Tabularr can rename files and write new ones beside them in a folder you made in Windows. Leave *Monitor for Changes* off on these paths, because a change in a Windows folder reaches no watch inside the container. Give the library a scan on a schedule instead, as [Schedules](../tasks/schedules.md) describes.

The first person who opens a new install sets up its sign-in in the *Security* step of {page:Setup}, so open Tabularr right after its first start. A new install can ask for a one-time claim code first instead, which the log prints, when you turn that on before the first start, as [The optional claim code](claim-code.md) says.

## Start it from Docker Desktop's Run button

Docker Desktop can also start Tabularr without a compose file, from the Run button beside the image on its Images page. The fields Tabularr needs are under Optional settings in the window that button opens. A container started with them left empty publishes no port, so no browser reaches it, and keeps its data in a volume without a name, which a new container never gets back. Its log says both in its last lines.

Download the image first, in PowerShell, with the image the download page names:

```powershell title="PowerShell"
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

A port typed in Host port answers on every address of this computer, as `0.0.0.0` does. Choose Cancel when the Windows Security window comes up, which keeps other computers out, and set a password before you let them in, as [Reach it from another computer](#reach-it-from-another-computer) says.

The Run button sets no `restart` policy, so this container does not start again by itself when Docker Desktop starts, as the compose file's `restart: unless-stopped` makes it. Start it again with the start button beside it on the Containers page.

### Move a container that was started with the fields left empty

A container that the Run button started with Optional settings left empty keeps its data in a volume without a name, which a new container never gets back. Once that container holds your settings, its log and {page:Settings.Status} give the steps that move everything into a volume named `tabularr-data`, with the container's own Container ID in the commands. The steps go like this:

1. Open a terminal with the `>_` button at the bottom right of Docker Desktop's window, and choose Enable if Docker Desktop asks. Run the two commands the log gives. They look like these, with the Container ID that the Containers page shows for your container:

   ```powershell title="Docker Desktop's terminal"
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

Save the file, then run this in PowerShell. `docker compose up -d` replaces the container with one on the new port and keeps the `tabularr-data` volume, so your settings and password stay. If the Windows Security window comes up now, choose Cancel, as above.

```powershell title="PowerShell"
cd $HOME\tabularr
docker compose up -d
```

Windows Firewall still turns away other computers until it allows port 7676. Run this once in PowerShell opened as administrator:

```powershell title="PowerShell as administrator"
Disable-NetFirewallRule -DisplayName com.docker.backend.exe
New-NetFirewallRule -DisplayName "Tabularr in Docker Desktop" -Direction Inbound -Protocol TCP -LocalPort 7676 -Action Allow
```

Windows blocks Docker Desktop's backend as soon as the Windows Security window appears, and Cancel leaves the block in place. A block wins over any rule that allows a port, so the first line is needed. Together the two lines open port 7676 and no other, and they keep working after a Docker Desktop update.

`ipconfig` prints this computer's address, as IPv4 Address.

> [!CAUTION]
> **Tabularr cannot tell visitors apart under Docker Desktop, so a password is what protects it.** Docker Desktop hands Tabularr every connection from the gateway of the container's network, an address such as 172.18.0.1, so a visitor from anywhere looks like one from your network and passes *Local Network Only*. Set a password before you publish the port on `0.0.0.0`, and never forward port 7676 from your router. With a password set, every visitor signs in, even under *Disabled for Local Addresses*, and a visitor from the internet who reaches the port still sees the sign-in page. {page:Settings.Security} and {page:Settings.Status} say the same on this install. While *Network Access* is *Local Network Only*, {page:Settings.Status} keeps a warning that names both ways out: publish the port on `127.0.0.1`, or set a password. Once a password is set you can dismiss it.

## Keep it running

Docker Desktop runs only while you are signed in to Windows, and Tabularr runs only while Docker Desktop does. Signing out stops both within seconds. In Docker Desktop, open *Settings → General*, turn on Start Docker Desktop when you sign in to your computer, and choose Apply. `restart: unless-stopped` then starts Tabularr again each time Docker Desktop starts, which takes up to about 2 minutes after you sign in.

To stop Tabularr and start it again:

```powershell title="PowerShell"
cd $HOME\tabularr
docker compose stop
docker compose start
```

## Upgrade it

```powershell title="PowerShell"
cd $HOME\tabularr
docker compose pull
docker compose up -d
```

The new image replaces the program and keeps the `tabularr-data` volume.

Docker Desktop offers its own updates under Update version in its bottom corner. Installing one stops Tabularr for about 2 minutes and starts it again by itself. Docker Desktop then opens on its sign-in page again, which Skip passes by.

## Remove it

`docker compose down` in the folder removes the container and keeps the volume, so a later `docker compose up -d` picks your data up again. Your library files are never touched. To delete the data as well, remove the volume, which Docker names after the folder:

```powershell title="Delete the data as well"
docker volume rm tabularr_tabularr-data
```
