---
title: Install on a Mac
description: The Mac app runs Tabularr on a Mac with Apple silicon, with a window and a menu bar icon. Homebrew installs the same server without the window, and Docker Desktop runs the Linux image instead, on Apple silicon or an Intel processor.
order: 10
covers:
  - deploy/macos/build-app.sh
  - deploy/homebrew
  - deploy/docker/compose.yaml
  - deploy/docker/Dockerfile
---

Three ways run Tabularr on a Mac. All three serve it on port 7676, and you open it in a browser. [Your first hour](your-first-hour.md#install-it) names the browser versions it needs.

| What differs | The Mac app | Homebrew | Docker Desktop |
|---|---|---|---|
| What you install | A disk image you drag to Applications | Homebrew, then Tabularr's formula | Docker Desktop, then Tabularr's image |
| Processor | Apple silicon | Apple silicon | Apple silicon or Intel |
| macOS | 15 or later | 15 or later | Any release Docker Desktop supports |
| Runs | While you are signed in | While you are signed in | While you are signed in and Docker Desktop is open |
| Media tools | Installed with Homebrew | Installed with the formula | Inside the image |
| Library folders | Every folder you can read, such as `~/Movies` and disks under `/Volumes` | The same | The folders you share with the container |
| Monitor for Changes | Works | Works | Sees no change made on the Mac |
| Other devices on your network | Not answered until you set a password and open it to them | Served | Served |
| Visitors from outside your network | Refused until you set a password | Refused until you set a password | Let in, because every visitor looks local, so set a password first |
| A window and a menu bar icon | Yes | No, you open it in a browser | No, you open it in a browser |

Choose the Mac app on a Mac with Apple silicon and macOS 15 or later. Homebrew runs the same server without the window, for a Mac you reach only from other computers. Choose Docker Desktop on a Mac with an Intel processor or an older macOS, or if you already run Docker Desktop and want every container in one place.

<!-- fold Which processor and macOS does my Mac have? -->

Choose About This Mac from the Apple menu, the apple in the top left corner of the screen. A Mac with Apple silicon shows a Chip line that names an M1 or a later chip. A Mac with an Intel processor shows a Processor line that names Intel instead. The macOS line names the release and its number, such as Sequoia 15.6.1.

<!-- /fold -->

## The three ways

<!-- pages:children -->
