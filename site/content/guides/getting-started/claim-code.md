---
title: The optional claim code
description: A new install can wait for a one-time code that only an administrator of the computer can read before anyone can use it. The claim code is off unless you turn it on, and this page says what it protects against, why it is off, and how to turn it on for each kind of install.
order: 20
covers:
  - src/Web/Views/pages/claim.php
  - src/Web/Controllers/ClaimController.php
  - src/Web/Presenters/ClaimCodePlace.php
  - src/Config/Deployment/ClaimCodeCommand.php
  - src/Config/Deployment/ClaimCodeFile.php
  - src/Config/Deployment/ClaimCodeSwitch.php
  - bin/install-summary.php
  - desktop/src/claim_button.js
---

A new install of Tabularr asks for no claim code. The first person who opens it in a browser goes straight into {page:Setup} and sets up its sign-in in *Setup*'s *Security* step, as Sonarr, Radarr, Jellyfin, and Emby do. So open Tabularr right after you install it.

You can turn on the claim code before the first start instead. A new install then shows one page, Claim this install, with a field for a one-time code, and every other page waits until someone types the code in and chooses *Claim*. You enter it once, and the page never comes back.

## What the claim code protects against

A new install has no password yet, and an install that runs as a server answers every computer on your local network. Whoever opens it first could set their own password, choose which computers may reach it, and lock you out. With the claim code on, the install writes the code into a file that only an administrator of the computer can read, so typing it in shows that you are the person who controls that computer.

<!-- fold What is an administrator of the computer? -->

On Linux it is an account that may use `sudo`, which runs one command with the rights of `root`, the account that may read every file. The account you made while installing Linux usually may. On Windows it is an account in the Administrators group, which the account that installed Windows is. On a Mac it is your own account, because a Mac install keeps the file in your own folder.

<!-- /fold -->

## Why it is off

On a home network, the person who installs Tabularr is nearly always the first to open it, and a new server that nobody can get into without first reading a file on it is hard to set up from another computer. That is often the case, because a server may have no screen, and you reach it over the network. So Tabularr opens the way other apps of its kind do, and the claim code is there for anyone who wants it, such as on a network you share with people you do not know.

## Turn it on before the first start

Tabularr makes the code when it creates its settings file, which is the first time it starts, so turn the claim code on before that. An install that has started once never asks for a code, even when you turn it on later.

### Debian, Ubuntu, and Arch

Before you install the package, put the line `TABULARR_CLAIM_CODE=1` in the file `/etc/default/tabularr`, which the Tabularr service reads its settings from. This command creates the file with that line:

```console title="Terminal"
$ echo TABULARR_CLAIM_CODE=1 | sudo tee /etc/default/tabularr
```

Then install Tabularr as its guide says.

### Fedora, Rocky, RHEL, and openSUSE

These keep the same file in `/etc/sysconfig` instead. Before you install the package, run:

```console title="Terminal"
$ echo TABULARR_CLAIM_CODE=1 | sudo tee /etc/sysconfig/tabularr
```

Then install Tabularr as its guide says.

### Windows

Run *Setup* from PowerShell with `/CLAIMCODE` after its name. In File Explorer, open your `Downloads` folder, right-click an empty part of the folder, and choose Open in Terminal. Type a dot, a backslash, and `Tabularr`, then press Tab, which completes the name of the setup file you saved. Type a space and `/CLAIMCODE` after the name, and press Enter.

It works for both of *Setup*'s choices, *In My Windows Account* and As a Windows Service.

### The Mac app and Homebrew

Before you open the Mac app for the first time, or before `brew services start tabularr`, open Terminal from Applications → Utilities and run:

```console title="Terminal"
$ launchctl setenv TABULARR_CLAIM_CODE 1
```

It lasts until the Mac restarts, which is long enough, because Tabularr keeps the setting once it has made the code.

### Docker and Podman

Give the container the environment variable `TABULARR_CLAIM_CODE` with the value `1` before its first start. In `compose.yaml`, the file has the line ready under `environment:`, so remove the `#` before it:

```yaml title="compose.yaml"
    environment:
      TABULARR_CLAIM_CODE: "1"
```

With `docker run`, add `-e TABULARR_CLAIM_CODE=1`. In Podman's `tabularr.container` file, remove the `#` before the line `Environment=TABULARR_CLAIM_CODE=1` under `[Container]`.

<!-- fold What is an environment variable? -->

An environment variable is a name and a value that a program is given when it starts, beside the program itself. Tabularr reads `TABULARR_CLAIM_CODE` when it creates its settings file, and the value `1` turns the claim code on, as `true`, `yes`, and `on` do. The value `0` turns it off, as `false`, `no`, and `off` do, and these four are the only values that turn it off. Any other value turns the claim code on, so a value with a typing mistake in it never leaves a new install open by accident, and the lines Tabularr prints when it starts name that value and say that it turned the claim code on. An empty value leaves the claim code as it was.

<!-- /fold -->

## An install that still waits for its code

An install from an earlier build that waits for a code nobody has entered opens like a new install the next time it starts with the claim code off. Tabularr removes the code, and {page:Settings.Events} shows a row that says so. An install that was claimed stays as it is.

## What the claim page says

With the claim code on, the claim page says under its title that Tabularr opens once its claim code is entered, and then says where to find the code on your kind of install:

| Install | What the page says |
|---|---|
| Debian, Ubuntu, Fedora, Rocky, RHEL, openSUSE, and Arch | To open a terminal on the computer Tabularr runs on and run `sudo cat /var/lib/tabularr/claim-code.txt`, which asks for your password and prints the code |
| Windows | To open PowerShell as an administrator on the computer Tabularr runs on and run `Get-Content C:\ProgramData\Tabularr\claim-code.txt` |
| Homebrew on a Mac | To open Terminal on the Mac and run the `cat` command that prints the code from your Tabularr folder |
| Docker | To run `docker exec tabularr cat /data/claim-code.txt` on the computer that runs the container, with your container's name in place of `tabularr` if you gave it another |
| Podman | The same, with a command that starts with `podman` |

A browser on another computer sees the command too, unless the command names a folder of yours, such as a data folder you chose yourself. The page then says only that the code is in the file `claim-code.txt` in Tabularr's data folder, and that the page shows the command when you open it in a browser on the computer Tabularr runs on.

A container that keeps its data inside itself loses it when the container is replaced. Its claim page then also says so, with the same steps as the end of the container's log: the line that keeps the data on the computer and the commands that start the container again with it, or, for a container started with `docker run` or `podman run`, the command that removes it before you start it again with a volume, and for Podman the two lines a `tabularr.container` file takes instead. Do that first, because the new container prints a new code.

The code is 16 letters and digits, shown in four groups joined by dashes. It holds no 0, 1, O, or I, so no two of its characters look alike. Capitals, spaces, and dashes do not matter when you type it.

When you choose *Claim* with the right code on a new install with no library yet, Tabularr opens the Welcome of {page:Setup}, which walks you through connecting your apps, adding your libraries, and the sign-in in its *Security* step. An install that already has a library opens {page:Settings.Security}. Either way you can set a password now or leave sign-in off, as [Sign in and secure it](sign-in-and-secure-it.md) explains.

## Find the code on your install

With the claim code on, each kind of install shows the code once when it is installed, and a command prints it again for as long as nobody has entered it.

### Debian and Ubuntu

An install with `apt` ends with Tabularr's report of where to open it and where everything is. The last two rows of the report are the claim code and the command that prints it again. Ubuntu Server then prints its own list of the services it restarted, so scroll up a little to find the report there.

The command works in any terminal on that computer. `sudo` asks for your password, and shows nothing while you type it, not even dots.

```console title="Terminal"
$ sudo cat /var/lib/tabularr/claim-code.txt
```

### Fedora, Rocky, and RHEL

An install with `dnf` ends with the same report, with the claim code and the command that prints it again in its last two rows. The command is the same as on Debian and Ubuntu, and so it is on openSUSE and Arch.

```console title="Terminal"
$ sudo cat /var/lib/tabularr/claim-code.txt
```

<!-- fold Where else does the code show on Linux? -->

The service writes the code into its log each time it starts, until the code is entered, so `sudo journalctl -u tabularr -e` shows it too. The log of a service is the record of what it said while it ran, and `journalctl` reads it. Press `q` to leave it.

<!-- /fold -->

### Tabularr's own window on Linux

The Tabularr entry in the applications menu opens Tabularr in its own window, and on the claim page that window adds the *Enter the Claim Code* button. It asks for an administrator's password in your desktop's own password dialog, then reads the code and enters it for you, so you never see it. It asks for the password each time you choose it.

### Windows

Setup's last page shows the claim code under the sentence that says *Setup* has finished. You can select the code there and copy it.

*In My Windows Account*, Tabularr's window enters the code for you the first time it opens, and a browser asks for it only until then, as *Setup*'s last page says. As a Windows Service, the window shows the claim page too, so write the code down or copy it before you click *Finish*.

PowerShell prints the code again. Open it as an administrator: right-click the Start button, choose Terminal (Admin) on Windows 11 or Windows PowerShell (Admin) on Windows 10, and choose Yes when Windows asks whether to allow it. Then run:

```powershell title="PowerShell"
Get-Content C:\ProgramData\Tabularr\claim-code.txt
```

### The Mac app

The Mac app enters the code for you the first time it opens, so you never see the claim page in its window. A browser on the Mac or on another computer still asks for it until then, and the claim page in that browser names the command that prints it.

### Homebrew on a Mac

Homebrew keeps the code in your own folder, so no password is needed. Open Terminal from Applications → Utilities and run:

```console title="Terminal"
$ cat ~/Library/Application\ Support/Tabularr/claim-code.txt
```

### Docker and Podman

A container's first start ends with the lines you need:

- The address to open.
- The claim code that Tabularr asks for when it is first opened.
- The command that prints the code again.
- Where the data is.

`docker compose logs -f` shows them, and Ctrl+C stops reading the log while Tabularr keeps running. With Podman, `podman logs tabularr` shows them.

On the computer that runs the container, this command prints the code again:

```console title="Terminal"
$ docker exec tabularr cat /data/claim-code.txt
```

With Podman the command starts with `podman` in place of `docker`. If you gave the container another name than `tabularr`, put that name in its place.

<!-- fold Why does the command run inside the container? -->

A container is a program packed with everything it needs and kept apart from the rest of the computer, and it has its own files. `docker exec` runs one command inside the container, which is where Tabularr keeps the file, under `/data`. The command runs on the computer that runs the container, because that is where Docker or Podman listens.

<!-- /fold -->

## When it does not work

### The page says the code is wrong

The page says "That is not this install's claim code." Print the code again with your install's command, and copy it rather than type it. The code of one install never works on another, and a container that was replaced without its data has a new code.

### The page says too many wrong codes were entered

After many wrong codes, the page says to try again in a number of minutes and refuses every code until then, even the right one. Wait that long, then enter the code again.

### The code is lost

The code stays in its file until someone enters it, so your install's command prints it again as often as you need. Tabularr deletes the file once the code is entered, and then the claim page does not come back.

### No claim page came

The claim code was off when the install first started, so it opened straight into {page:Setup}. Turning it on afterwards changes nothing, because Tabularr makes the code only when it first creates its settings file. Set a password in *Setup*'s *Security* step or on {page:Settings.Security} instead.
