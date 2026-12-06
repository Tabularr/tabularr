---
title: Install on Windows
description: The Windows installer is the way to run Tabularr on a Windows computer. Docker Desktop runs the Linux image instead, for a computer that already uses it.
order: 7
covers:
  - deploy/windows/installer/tabularr.iss
  - deploy/docker/compose.yaml
---

Two ways run Tabularr on Windows. Both serve it on port 7676 and open in a browser. [Your first hour](your-first-hour.md#install-it) names the browser versions it needs.

| What differs | Windows installer | Docker Desktop |
|---|---|---|
| What you install | One setup file | Docker Desktop, then Tabularr's image |
| Runs while nobody is signed in | When you install it as a Windows service | No, Docker Desktop runs only while you are signed in |
| Media tools | Downloaded by the installer | Inside the image |
| Library folders | Every drive you see, mapped drives included, unless you install it as a Windows service | Folders on this computer's own drives |
| Other devices on your network | Served when it runs as a Windows service. Served *In My Windows Account* once you set a password and open it to them | Served |
| Visitors from outside your network | Refused until you set a password | Let in, because every visitor looks local, so set a password first |
| Desktop app and notification area icon | Yes | No, you open it in a browser |

Choose the installer unless you already run Docker Desktop and want every container in one place.

## The two ways

<!-- pages:children -->
