---
title: Updates and versions
description: What a version number tells you, what an update keeps, how to update without risk, and how to go back to an older version.
order: 5
where:
  - Settings → Status
covers:
  - src/Core/AppVersion.php
  - src/Web/Views/pages/migration.php
  - src/Web/Services/DatabaseRecoveryGate.php
  - bin/check-downgrade.php
  - docs/VERSIONING.md
---

Every version can use the data of the versions before it, so you can update from any version to any newer one. An older version may not open a newer one's data, so a backup from before an update is how you go back.

{page:Settings.Status} shows the version you run and says when a newer one is out.

## What the number tells you

A version reads like `0.2.1-beta`.

| When this moves | The update |
|---|---|
| The last number, as from 0.2.0 to 0.2.1 | Fixes serious bugs and changes nothing else. It doesn't change the database, so you can go back to 0.2.0 by installing it again |
| The middle number, as from 0.1.1 to 0.2.0 | Brings new features and fixes, and may convert the database when it first starts |
| The first number, as from 0.9.0 to 1.0.0 | Is a large step, and may change something that other programs use |

The full version Tabularr shows also has a fourth number, the build number, as in `0.2.1.19583-beta`. It counts the changes the version was built from, so when a version is built again, for example to fix how it was packaged, the new build has a higher build number. When two versions have the same first three numbers, the one with the higher build number is the newer one, and {page:Settings.Status} offers it as an update.

Each version's notes are in the [changelog](/changelog). When a version needs you to do something, its notes start with Before You Update, so read that part first.

<!-- fold What does beta mean here? -->
A beta works and is meant to be used, but it is still changing. Every version is a beta until 1.0. Expect some versions to ask you to do something, which Before You Update explains.
<!-- /fold -->

## Update without risk

1. Read Before You Update in the new version's notes.
2. Choose *Create Backup* on {page:Settings.Backups}, and wait until the list shows it as done.
3. Copy `config.json` from the data folder to a folder of your own. {page:Settings.Status} shows where the data folder is.
4. Update the way your system does it. {page:Settings.Status} says how.

When the database needs converting, Tabularr shows the progress instead of its pages, and opens by itself once it is done. A large library takes longer. Leave the computer on until it finishes.

Before it converts the database, Tabularr backs it up in the backup folder, as a scheduled backup does, with a name that starts with `pre_update_` and says which schema version it was made from. That backup counts toward *Retention Count* like any other backup. When it cannot be made, for example because the disk that holds the database is full, Tabularr changes nothing and shows *The database was not updated* with the reason in place of its pages. Free up space on that disk, and Tabularr tries the backup again about every two minutes and then converts the database. You can also install the version you had before, which starts as it did, because nothing was changed.

A conversion that stops partway, for example because the disk filled up during it, shows *The database could not be updated* and names the backup made before it, which is the one to restore when you go back. When that backup is no longer in its folder, the page says so, because Tabularr does not make a second backup of a database that the conversion has partly changed, and going back then needs an older backup. The message that says what went wrong can name folders on the computer Tabularr runs on, so once sign-in is on, the page shows it only in a browser that was signed in to Tabularr before the update, or in a browser on that computer, and anyone else reads a sentence that says so.

<!-- fold What is the database? -->
It is one file, `tabularr.db`, that holds what Tabularr knows: your library's index, your presets, your schedules, and your settings. Your videos, music, and subtitles aren't in it. A newer version sometimes needs the file organized differently, and rewrites it when it first starts.
<!-- /fold -->

A backup protects Tabularr's own data, not your media files. Keep copies of any media you can't replace, because tasks can rename, change, and delete files.

## What an update keeps

| Thing | What you can count on |
|---|---|
| Settings | Every value you set stays. A default can change, but only where you never set a value. A setting that is removed is carried over, or named in Before You Update |
| Presets, schedules, filters, styles, and tags | Carried over |
| Backups and settings files | A newer version reads one from any older version. An older version refuses one from a newer version and changes nothing |
| Script tasks | Until 1.0, a class your script uses can change when the middle number moves, and Before You Update says so. A script that no longer fits shows *Failed* on {page:Settings.ScriptTasks} with the reason. From 1.0 this only happens when the first number moves, with notice one version ahead |
| The API | Until 1.0, a call your program makes can change when the middle number moves, and Before You Update says so. From 1.0 the API only grows |
| Trigger addresses and `/api/health` | Don't change, so what you pasted into Sonarr, Radarr, Lidarr, or Bazarr keeps working |
| Several versions at once | You can skip versions and update straight to the newest, until 2.0 |
| Your system | Support for a system is only dropped when the middle or the first number moves, with notice one version ahead where possible |
| Fixes | Only the newest version gets them, including security fixes. There are no promised release dates, and no support period |

## Go back to an older version

After an update that only changed the last number, install the older version over the newer one. Step 3 below says what a Linux package or Docker needs for that. Nothing else is needed.

After an update that changed the middle or the first number, expect to need the backup from before it, which is the one Tabularr made before it converted the database, with a name that starts with `pre_update_`, or one you made yourself. Everything Tabularr recorded since that backup is lost. Your media files stay as they are now, so a file a task changed since then stays changed.

1. Choose *Shut Down* in Tabularr, which the Windows app names *Quit*, or stop it the way your system does.
2. In the data folder, rename the `databases` folder to `databases-newer`. Nothing in it is lost.

If you keep the databases in a folder of your own, move `tabularr.db`, `tabularr.db-wal`, `tabularr.db-shm`, and the files whose names start with `runtime.db` out of it instead.

<!-- tabs -->
<!-- tab Linux -->

The first line also stops Tabularr. `sudo` asks for your password and shows nothing as you type it.

```console title="Terminal"
$ sudo systemctl stop tabularr
$ sudo mv /var/lib/tabularr/databases /var/lib/tabularr/databases-newer
```

<!-- tab Windows -->

Open PowerShell as administrator from the Start menu.

```powershell title="PowerShell"
Rename-Item C:\ProgramData\Tabularr\databases databases-newer
```

<!-- tab Mac -->

Open Terminal, the Mac's window for typing commands. The backslash keeps `Application Support` together as one name.

```console title="Terminal"
$ cd ~/Library/Application\ Support/Tabularr
$ mv databases databases-newer
```

<!-- tab Docker -->

Run this in the folder with your `compose.yaml`. The first line also stops Tabularr, and the second starts a container just to rename the folder. The same lines work in PowerShell with Docker Desktop.

```console title="Terminal"
$ docker compose stop
$ docker compose run --rm --entrypoint mv tabularr /data/databases /data/databases-newer
```

<!-- tab Rootless Podman -->

The first line also stops Tabularr. The others reach the `tabularr-data` volume, whose folder your account can only open through `podman unshare`.

```console title="Terminal"
$ systemctl --user stop tabularr
$ data="$(podman volume inspect tabularr-data --format '{{.Mountpoint}}')"
$ podman unshare mv "$data/databases" "$data/databases-newer"
```

<!-- /tabs -->

3. Install the older version.

| System | How |
|---|---|
| Debian and Ubuntu | Add `--allow-downgrades` after `apt install` |
| Fedora, Rocky, and RHEL | `dnf downgrade` in place of `dnf install` |
| openSUSE | Add `--oldpackage` after `zypper install` |
| Arch Linux | `pacman -U` with the older package |
| Windows | Run the older installer. When the databases are in a folder of your own, *Setup* finds none to check and asks whether to continue, so choose *Yes* |
| Mac app | Drag the older app to Applications, as for an update |
| Homebrew | It only installs the newest version. Run `brew services stop tabularr`, then install the older [Mac app](../../guides/getting-started/mac-app.md), which uses the same data folder |
| Docker and Podman | Replace the image's tag in `compose.yaml`, or in the quadlet, with the older version's number |

4. Start Tabularr and open it in a browser. It says the database is missing. Pick the backup from before the update, whose name starts with `pre_update_`, and choose *Restore Backup*.

With sign-in turned on, the page also asks for a *Recovery Code*, which is in a file in the data folder:

<!-- tabs -->
<!-- tab Linux -->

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

If Windows Setup or Tabularr says a newer version changed the settings file, `config.json`, replace the one in the data folder with the copy of `config.json` you made before the update. Then run *Setup* or start Tabularr again. [If you are locked out](../../guides/getting-started/sign-in-and-secure-it.md#if-you-are-locked-out) shows how to reach that file on each system.

Delete `databases-newer` once the older version works as you expect.

## Pitfalls

### The page says the database comes from a newer release

An older version was installed over a newer one's data. Nothing was changed. Install the newer version again and everything is back as it was, or follow the steps above.

### Windows Setup refuses to install the older version

Setup checks the data before it replaces anything, and stops if the older version couldn't read it. Rename the `databases` folder as above, and run *Setup* again.

### A version was withdrawn

A version with a serious problem is withdrawn, and Tabularr stops offering it. An install that already has it stays on it and gets the fix in the next version. The withdrawn version's notes say what to do until then.
