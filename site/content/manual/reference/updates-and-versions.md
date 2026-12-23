---
title: Updates and versions
description: What a version number tells you, what an update keeps, how to update without risk, and how to go back to an older version.
order: 5
where:
  - Settings → Status
covers:
  - src/Core/AppVersion.php
  - src/Web/Views/pages/migration.php
  - src/Web/Views/pages/restore-offer.php
  - src/Backup/Recovery/NewerDataRestore.php
  - src/Web/Services/DatabaseRecoveryGate.php
  - bin/check-downgrade.php
  - docs/VERSIONING.md
---

Every version can use the data of the versions before it, so you can update from any version to any newer one. An older version may not open a newer one's data, so it offers the backup Tabularr made before the update, which is how you go back.

{page:Settings.Status} shows the version you run and says when a newer one is out. While one is out, the badge in the top bar of every page shows a reminder that names the new version and links to its release notes, and you can dismiss the reminder until a still newer version comes out.

## What the number tells you

A version reads like `0.2.1-beta`.

| When this moves | The update |
|---|---|
| The last number, as from 0.2.0 to 0.2.1 | Fixes bugs, small or large, and brings no new feature. It doesn't change the database or the settings file, so you can go back to 0.2.0 by installing it again |
| The middle number, as from 0.2.1 to 0.3.0 | Brings new features and fixes, or changes how the database or the settings file is organized, and may convert the database when it first starts |
| The first number, as from 0.9.0 to 1.0.0 | Is a large step, and may change something that other programs use |

The full version Tabularr shows also has a fourth number, the build number, as in `0.2.1.19583-beta`. It counts the changes the version was built from, so when a version is built again, for example to fix how it was packaged, the new build has a higher build number. When two versions have the same first three numbers, the one with the higher build number is the newer one, and {page:Settings.Status} offers it as an update.

Each version's notes are in the [changelog](/changelog). When a version needs you to do something, its notes start with Before You Update, so read that part first.

<!-- fold What does beta mean here? -->
A beta works and is meant to be used, but it is still changing. Every version is a beta until 1.0. Expect some versions to ask you to do something, which Before You Update explains.
<!-- /fold -->

## Update without risk

1. Read Before You Update in the new version's notes.
2. Update the way your system does it. {page:Settings.Status} says how.

When the database needs converting, Tabularr shows the progress instead of its pages, and opens by itself once it is done. A large library takes longer. Leave the computer on until it finishes.

Before it converts the database, Tabularr backs it up in the backup folder, as a scheduled backup does, with a name that starts with `pre_update_` and says which version made it and which schema version it was made from. The backup holds a copy of `config.json` too, and Tabularr also keeps `config.json` as it was beside the backup, under the same name with `.config.json` at its end, which you put back when you go back to an older version. Tabularr checks the copy of the database before it converts anything. Five minutes after the update has finished, {task:54e25720} compresses it when {setting:backups.compress} is on, and the {page:Tasks} shows when it starts and then how far it is. Tabularr keeps the newest of these backups outside *Retention Count* until the next update makes another, and {page:Settings.Backups} marks it *Kept*, because it is the backup an older version offers to restore when you go back. When the backup before the update cannot be made, for example because the disk that holds the database is full, Tabularr changes nothing and shows *The database was not updated* with the reason in place of its pages. Free up space on that disk, and Tabularr tries the backup again about every two minutes and then converts the database. You can also install the version you had before, which starts as it did, because nothing was changed.

A backup of your own, with *Create Backup* on {page:Settings.Backups}, is still a good idea before a large update, because you choose when it is made and how long it is kept.

A conversion that stops partway, for example because the disk filled up during it, shows *The database could not be updated* and names the backup made before it, which is the one to restore when you go back. When that backup is no longer in its folder, the page says so, because Tabularr does not make a second backup of a database that the conversion has partly changed, and going back then needs an older backup. The message that says what went wrong can name folders on the computer Tabularr runs on, so once sign-in is on, the page shows it only in a browser that was signed in to Tabularr before the update, or in a browser on that computer, and anyone else reads a sentence that says so.

Tabularr tries a step that fails again a few times, and a step that fails three times in a row stops the update, because a step that fails each time would otherwise hold every page at the same place. The page then says *The Database Update Stopped* at which step and what went wrong, and gives the way back: the version that last opened the database, the command or steps that install it on your kind of install, and the backup that version then offers to restore, as [Go back to an older version](#go-back-to-an-older-version) says. When the message names a cause you can remove, such as a full disk, remove it and choose *Try Again*, which gives the update three more tries.

<!-- fold What is the database? -->
It is one file, `tabularr.db`, that holds what Tabularr knows: your library's index, your presets, your schedules, and your settings. Your videos, music, and subtitles aren't in it. A newer version sometimes needs the file organized differently, and rewrites it when it first starts.
<!-- /fold -->

A backup protects Tabularr's own data, not your media files. Keep copies of any media you can't replace, because tasks can rename, change, and delete files.

## What an update keeps

| Thing | What you can count on |
|---|---|
| Settings | Every value you set stays. A default can change, but only where you never set a value. A setting that is removed is carried over, or named in Before You Update |
| Presets, schedules, filters, styles, and tags | Carried over |
| Backups and settings files | A newer version reads one from any older version. An older version refuses one from a newer version and changes nothing, and offers the backup made before the update instead |
| Script tasks | Until 1.0, a class your script uses can change when the middle number moves, and Before You Update says so. A script that no longer fits shows *Failed* on {page:Settings.ScriptTasks} with the reason. From 1.0 this only happens when the first number moves, with notice one version ahead |
| The API | Until 1.0, a call your program makes can change when the middle number moves, and Before You Update says so. From 1.0 the API only grows |
| Trigger addresses and `/api/health` | Don't change, so what you pasted into Sonarr, Radarr, Lidarr, or Bazarr keeps working |
| Several versions at once | You can skip versions and update straight to the newest, until 2.0 |
| Your system | Support for a system is only dropped when the middle or the first number moves, with notice one version ahead where possible |
| Fixes | Only the newest version gets them, including security fixes. There are no promised release dates, and no support period |

## Go back to an older version

Install the older version over the newer one, the way your system installs an older version. In a command, `<version>` is the older version's number, such as `0.2.0-beta`, and `<package version>` is the same number with `~` in place of `-`, such as `0.2.0~beta`, as a package names it. When an update stops, its page names the version you had and shows the command for the way this copy of Tabularr was installed, so you can copy it from there.

| System | How |
|---|---|
| Debian and Ubuntu | Download the .deb package of Tabularr `<version>` from https://tabularr.com/download into an empty folder, and in that folder run `sudo apt install --allow-downgrades ./tabularr_<package version>_*.deb` |
| Fedora, Rocky, and RHEL | Download the .rpm package of Tabularr `<version>` from https://tabularr.com/download into an empty folder, and in that folder run `sudo dnf downgrade ./tabularr-<package version>-*.rpm` |
| openSUSE | Download the .rpm package of Tabularr `<version>` from https://tabularr.com/download into an empty folder, and in that folder run `sudo zypper install --oldpackage ./tabularr-<package version>-*.rpm` |
| Arch Linux | Download the package of Tabularr `<version>` from https://tabularr.com/download into an empty folder, and in that folder run `sudo pacman -U ./tabularr-<package version>-*.pkg.tar.zst` |
| Windows | Download the installer of Tabularr `<version>` from https://tabularr.com/download and run it. Setup says that a newer version changed the data and names the backup the older version can go back to, so choose *Yes*. |
| Mac app | Quit Tabularr from its menu bar icon, download the disk image of Tabularr `<version>` from https://tabularr.com/download, open it, and drag Tabularr onto Applications. |
| Homebrew | Homebrew installs only the newest version, so stop its server with `brew services stop tabularr`. Then download the Mac app of Tabularr `<version>` from https://tabularr.com/download, which uses the same data folder, open its disk image, and drag Tabularr onto Applications. |
| Docker | In compose.yaml, change the tag of the image to `<version>`, and in the folder that holds compose.yaml run `docker compose up -d` |
| Podman | In the quadlet, change the tag of the image on its Image line to `<version>`, then run `systemctl --user daemon-reload` and then `systemctl --user restart tabularr` |

After an update that only changed the last number, that is all, because the database is the same.

After an update that changed the middle or the first number, the newer version may also have changed the settings file, `config.json`, and an older version stops partway through its install when it finds one a newer version wrote. So put back the copy of `config.json` from before the update first, and then install the older version. Before the update changed anything, Tabularr kept that copy in the backup folder, beside the backup of the database, with the same name and `.config.json` at its end. The commands below put back the newest copy for the usual data folders. Run them before you install the older version.

<!-- tabs -->
<!-- tab Linux -->

The .deb package does this itself when you install the older version: it sets the newer `config.json` aside and puts back the copy from before the update, and the installer's output names both files. With the .rpm package and on Arch Linux, run these commands before you install the older version, because the older version reads `config.json` before anything of the newer one runs. `sudo` asks for your password and shows nothing as you type it. The first command stops Tabularr, so it cannot write the settings file again before the older version is installed.

An older .rpm installed without these commands shows an error about `config.json` and ends with an error status, and the newer package then puts the copy back and starts Tabularr, so the older version runs all the same.

```console title="Terminal"
$ sudo systemctl stop tabularr
$ sudo sh -c 'cp "$(ls -t /var/lib/tabularr/backups/pre_update_*.config.json | head -n 1)" /var/lib/tabularr/config.json'
```

<!-- tab Windows -->

```powershell title="PowerShell as administrator"
$copy = Get-ChildItem C:\ProgramData\Tabularr\backups\pre_update_*.config.json | Sort-Object LastWriteTime | Select-Object -Last 1
Copy-Item -LiteralPath $copy.FullName -Destination C:\ProgramData\Tabularr\config.json
```

<!-- tab Mac -->

Quit Tabularr from its menu bar icon first.

```console title="Terminal"
$ cp "$(ls -t ~/Library/Application\ Support/Tabularr/backups/pre_update_*.config.json | head -n 1)" ~/Library/Application\ Support/Tabularr/config.json
```

<!-- tab Docker -->

Run it while the newer version's container still runs, before you change the tag of the image.

```console title="Terminal"
$ docker exec tabularr sh -c 'cp "$(ls -t /data/backups/pre_update_*.config.json | head -n 1)" /data/config.json'
```

<!-- tab Rootless Podman -->

Run it while the newer version's container still runs, before you change the tag of the image.

```console title="Terminal"
$ podman exec tabularr sh -c 'cp "$(ls -t /data/backups/pre_update_*.config.json | head -n 1)" /data/config.json'
```

<!-- /tabs -->

After an update that changed the middle or the first number, the newer version changed the database or the settings file, `config.json`, and the older version cannot read them. It changes nothing by itself, and shows *This Data Comes from a Newer Version* in place of its pages. The page names the backup Tabularr made just before the update changed the database, and says when it was made and by which update. It offers to restore that backup:

- Everything Tabularr recorded since the backup is lost, such as what library scans found, what tasks did, and your changes to libraries, connections, and settings.
- Your media files stay as they are now, so a file that a task changed since then stays changed.
- The newer database is moved aside in the same folder, not deleted, with a name that starts with `tabularr.db.set-aside-`. So is the settings file when the newer version changed it.

Check the box that says you understand what is lost, and choose *Restore Backup*. The page then shows each step of the restore and how much of the backup is copied, and Tabularr converts the backup for the version you installed and opens by itself once it is done. A backup of several gigabytes takes a few minutes, and closing the page does not stop the restore.

To keep everything instead, install the newer version again. It opens the database and the settings file as they are, and nothing is lost.

When you open the page in a browser on another computer, it also asks for a *Recovery Code*, because it cannot check a sign-in against a database it cannot read. The code is in a file in the data folder, which only someone who can read the files of the computer Tabularr runs on can open. Under the field, the page gives the command that reads the file on your install, with its real path and a *Copy* button, and the commands for the usual data folders are these:

<!-- tabs -->
<!-- tab Linux -->

`sudo` asks for your password and shows nothing as you type it.

```console title="Terminal"
$ sudo cat /var/lib/tabularr/runtime/database-recovery-code
```

<!-- tab Windows -->

```powershell title="PowerShell as administrator"
Get-Content C:\ProgramData\Tabularr\runtime\database-recovery-code
```

<!-- tab Mac -->

```console title="Terminal"
$ cat ~/Library/Application\ Support/Tabularr/runtime/database-recovery-code
```

<!-- tab Docker -->

```console title="Terminal"
$ docker exec tabularr cat /data/runtime/database-recovery-code
```

<!-- tab Rootless Podman -->

```console title="Terminal"
$ podman exec tabularr cat /data/runtime/database-recovery-code
```

<!-- /tabs -->

When no backup from before the update is left, the page says so. Install the newer version again, which opens everything as it was.

Once the older version works as you expect, you can delete the files it set aside on {page:Settings.Backups}, where the *Set-Aside Files* section lists each one with *Delete*. Tabularr never deletes them itself, because a file set aside can be the only copy of what the newer version recorded.

## Pitfalls

### The page says the data comes from a newer version
<!-- earlier name: The page says the database comes from a newer release -->

An older version was installed over a newer one's data. Nothing was changed. Install the newer version again and everything is back as it was, or restore the backup the page offers, as [Go back to an older version](#go-back-to-an-older-version) describes.

### Windows Setup does not install the older version in a silent install
<!-- earlier name: Windows Setup refuses to install the older version -->

A silent install has nobody to read what is lost, so *Setup* stops when a newer version changed the data. Run *Setup* without `/SILENT` to read it and choose, or add `/FORCEDOWNGRADE` to install the older version anyway.

### A version was withdrawn

A version with a serious problem is withdrawn, and Tabularr stops offering it. An install that already has it stays on it and gets the fix in the next version. The withdrawn version's notes say what to do until then.
