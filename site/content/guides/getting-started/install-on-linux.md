---
title: Install on Linux
description: Each Linux package installs Tabularr as a service that starts with the computer. Find out which system you have, then follow its page.
order: 2
covers:
  - src/Tools/Provisioning/HostDistribution.php
  - deploy/linux/tabularr.service
---

Every Linux package carries its own copy of PHP and everything else Tabularr runs on, so you install nothing first. The package adds a `tabularr` service that runs in the background, starts when the computer starts, and serves Tabularr on port 7676. You then open Tabularr in a browser on your network. [Your first hour](your-first-hour.md#install-it) names the browser versions it needs.

<!-- fold What is a package? -->

A package is Linux's version of a setup file. You hand it to the system's package manager, which is `apt`, `dnf`, `zypper`, or `pacman`, rather than running it yourself. The manager fetches the other packages it needs, which Linux calls dependencies, so you never chase them down one by one.

<!-- /fold -->

<!-- fold What is a service? -->

A service is a program that runs in the background with no window, as on Windows. It keeps running after you sign out or close the terminal. `systemctl` starts and stops it, and `journalctl` shows what it printed.

<!-- /fold -->

## Find out which system you have

Open a terminal, a window you type commands into, like PowerShell on Windows. On a desktop, search the applications menu for Terminal. On a server, the terminal is the SSH session you are signed in with. Then print the file that names the system:

```console title="Terminal"
$ cat /etc/os-release
PRETTY_NAME="Ubuntu 24.04.4 LTS"
NAME="Ubuntu"
VERSION_ID="24.04"
ID=ubuntu
ID_LIKE=debian
```

To paste a command into a terminal, press Ctrl+Shift+V. In a PowerShell or Command Prompt window on Windows, right-click instead.

<!-- fold How do I read a command block? -->

A line that starts with `$` is a command, and the `$` is not part of it, so leave it out. The other lines show what the computer prints back. The *Copy* button takes the commands alone. Press Enter to run a command, and a new prompt means it has finished.

<!-- /fold -->

<!-- fold What does SSH mean? -->

SSH signs you in to another computer over the network and gives you its terminal, so a server needs no screen. PowerShell on Windows has it built in. Run `ssh you@192.168.1.20`, with your account on the server in place of `you` and the server's address after the `@`. Answer `yes` the first time it asks about the server's key.

<!-- /fold -->

Read `ID`, and `ID_LIKE` when the system is built on another one. Then pick the page below.

| `ID` or `ID_LIKE` holds | Your page |
|---|---|
| `debian` or `ubuntu`, as on Linux Mint and Pop!_OS | [Debian and Ubuntu](debian-and-ubuntu.md) |
| `fedora`, `rhel`, `rocky`, or `almalinux` | [Fedora, Rocky, and RHEL](fedora-rocky-and-rhel.md) |
| `opensuse-leap` or `opensuse-tumbleweed` | [openSUSE](opensuse.md) |
| `arch` | [Arch Linux](arch-linux.md) |
| Anything else, such as Gentoo or NixOS | [Install with Docker](install-with-docker.md) or [Install with rootless Podman](install-with-rootless-podman.md) |

Each package is built for 64-bit Intel and AMD processors, which most PCs and servers have. `uname -m` prints `x86_64` on one.

## Run it in a container instead

A container keeps Tabularr and its tools apart from the rest of the system, and suits a NAS. [Install with Docker](install-with-docker.md) covers Docker on any Linux host or NAS, and [Install with rootless Podman](install-with-rootless-podman.md) runs the same image under your own account with no root at all.

## The packages

<!-- pages:children -->
