---
title: Libraries on network storage
description: A library on a NAS or a share works like one on a local disk once Tabularr can open the folder. What decides that is the account Tabularr runs as and, on Windows, the session it runs in.
order: 3
where:
  - Settings → Libraries
  - Settings → Connections
covers:
  - page:Settings.Libraries
  - page:Settings.Connections
  - page:Settings.Status
  - setting:library_read_only
  - src/Core/Utils/PathReachability.php
  - src/Core/Utils/DriveLetterResolver.php
  - src/Web/Presenters/PathStatusPresenter.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Web/Views/partials/settings/libraries/master-detail.php
  - src/Web/Views/partials/settings/connections/path-mapping-modal.php
  - src/Web/Views/partials/settings/connections/table.php
  - src/Library/Health/LibraryWritabilityHealthCheck.php
  - src/Library/Health/MissingLibraryRootHealthCheck.php
  - deploy/windows/installer/tabularr.iss
  - deploy/windows/install-service.ps1
  - deploy/linux/tabularr.service
  - deploy/docker/compose.yaml
---

## The one rule

Tabularr opens a library folder as the account it runs as, and nothing else about a share is different from a local disk. Any path that this account can open can be a folder of a library, whether it is on a local disk or on a share. A path it cannot open is refused when you save it in the *Add Library Path* dialog, and the line under *Path* says why.

So every fix on this page is one of two things: mount the share where Tabularr can see it, or run Tabularr as an account that can open it.

## On Linux

Mount the share on the host, so it is there after a reboot. Then add the folder you mounted it at as the library's path, such as `/media/nas/Movies`.

<!-- fold What does mounting mean? -->

Mounting makes a disk or a share appear as a folder, which Linux calls its mount point. It does the job a mapped drive letter does on Windows. `/etc/fstab` is the file that lists what the computer mounts each time it starts.

<!-- /fold -->

Install the tools that open shares:

<!-- tabs -->
<!-- tab Debian and Ubuntu -->

```console title="Debian and Ubuntu"
$ sudo apt install nfs-common cifs-utils
```

<!-- tab Fedora, Rocky, and AlmaLinux -->

```console title="Fedora, Rocky, and AlmaLinux"
$ sudo dnf install nfs-utils cifs-utils
```

<!-- tab Arch Linux -->

```console title="Arch Linux"
$ sudo pacman -S nfs-utils cifs-utils
```

<!-- /tabs -->

Make the folder, then open the file of mounts:

```console title="Terminal"
$ sudo mkdir -p /media/nas
$ sudoedit /etc/fstab
```

Add one line at the end, for the kind of share your NAS offers, then save with Ctrl+O and Enter and leave with Ctrl+X. On Rocky 9 and Arch Linux, `sudoedit` needs `nano` first, as [Sign in and secure it](../getting-started/sign-in-and-secure-it.md#if-you-are-locked-out) shows. Replace `nas` with the NAS's name or address, and `/volume1/media` or `media` with the path or name of its share.

<!-- tabs -->
<!-- tab NFS -->

```text title="A line for an NFS share"
[[nas]]:[[/volume1/media]] /media/nas nfs nofail,_netdev 0 0
```

An NFS share usually compares accounts by number rather than by name, so a group on this computer needs the same number it has on the NAS. `id tabularr` prints the account's numbers, and `ls -ln` a folder's.

<!-- tab SMB -->

```text title="A line for an SMB share"
//[[nas]]/[[media]] /media/nas cifs credentials=/etc/nas-credentials,uid=tabularr,gid=[[media]],file_mode=0664,dir_mode=0775,nofail,_netdev 0 0
```

An SMB share gives every file the account and group the line names, so use your library's group in place of `media`. A Docker host has no `tabularr` account, so write the numbers `PUID` and `PGID` hold, such as `uid=1000,gid=1000`.

The line reads the NAS's account from a file of its own, which only root may read. Make it with these commands, and write two lines in it, `username=` and `password=`, each followed by that value.

```console title="Terminal"
$ sudoedit /etc/nas-credentials
$ sudo chmod 600 /etc/nas-credentials
```

<!-- /tabs -->

Then mount it. `mount -a` mounts every line of the file and says when one is wrong, so run it before you restart the computer.

```console title="Terminal"
$ sudo systemctl daemon-reload
$ sudo mount -a
$ findmnt /media/nas
```

`findmnt` prints the share once it is mounted, and prints nothing otherwise. `nofail` lets the computer and Tabularr start as usual while the NAS is off, and `sudo mount -a` mounts the share once the NAS is back.

The package runs Tabularr as the `tabularr` account. It needs to read every file in the library, and to write there for any task that renames, converts, or edits a file. When the library's files belong to a group, add the account to that group and restart Tabularr:

```console title="Give Tabularr a library's group"
$ sudo usermod -aG [[media]] tabularr
$ sudo systemctl restart tabularr
```

What Tabularr writes into a library then takes the group and permissions of the folder it lands in, so the other members of the group can still change it.

In Docker, mount the share on the host and pass it into the container as a volume under `/media`. Set `PUID` and `PGID` to the account and group that own the files, which `stat -c '%u %g'` on the share prints. The group is the half that matters on a NAS, because it decides whether Tabularr can write beside your files.

## On a Mac

Connect the share in Finder with Go → Connect to Server, such as `smb://nas.local/Media`. It appears as a folder under `/Volumes`, named as Finder names it in its sidebar, so add a folder inside it as the library's path, such as `/Volumes/Media/Movies`.

<!-- fold What is /Volumes? -->

A Mac has no drive letters. Each disk and each share you connect appears as a folder in `/Volumes`, and disappears again when you eject it or the connection ends. While a share is not connected, Tabularr says that nothing by its name is mounted in `/Volumes`, and a scan keeps every file it already indexed there.

<!-- /fold -->

The first time Tabularr opens the share, macOS asks on the Mac's screen whether "Tabularr" may access files on a network volume. Choose Allow. A scan of the share waits up to 2 minutes for someone to answer, then goes on without the share and keeps its files, and its message says that macOS may be asking on the Mac's screen. In the path dialog, the line under *Path* says after 3 seconds that the folder has not answered and that macOS may be asking on the Mac's screen. Choose Allow there, then *Check Again*. A share that is down gives the same message, so if no prompt is showing, check that the NAS is on and the share is still connected in Finder.

If you chose Don't Allow, the scan and {page:Settings.Status} say that macOS has not allowed Tabularr to read the share. Open System Settings, choose Privacy & Security, then Files & Folders, open Tabularr, and turn on Network Volumes. Tabularr needs no restart, and *Monitor for Changes* picks the share up within seconds.

*Monitor for Changes* sees what this Mac changes on the share, such as a file you copy there in Finder. It does not see a change made on the NAS itself or on another computer, so keep a scheduled scan for a library on a share. The path dialog says so under *Monitor for Changes* when the path you type is on a share.

## On Windows

A Windows drive letter belongs to the session that mapped it, which is your own sign-in. Setup runs Tabularr in your Windows account unless you choose otherwise, and there it sees every drive you see, a mapped `Z:` and RaiDrive, rclone, or Google Drive included. Type the path as you see it in File Explorer.

As a Windows Service, Tabularr runs in a session of its own, so it does not see your `Z:` drive at all. Setup lists each library the service cannot see before you switch to it, and once the service runs, a warning on {page:Settings.Status} names any library on such a drive. The rest of this section is for that choice.

### Use the share's own path

Type the share's UNC path instead of the drive letter. It starts with two backslashes, then the name or address of the computer that holds the share, then the share's name and the folder in it. Replace `server` below with that computer's name or address, such as `nas` or `192.168.1.10`, and `share` with the share's name:

```text title="A library path on a share"
\\[[server]]\[[share]]\Movies
```

Type a mapped drive letter and the line under *Path* names the share behind it, with a button that fills in that path. The button appears only when Tabularr can open the share.

### Give the service an account that can open the share

The service runs as a built-in Windows account, Network Service on a new install, which a NAS usually refuses. Reinstall the service under an account that has access to the share, from a PowerShell window run as administrator:

```powershell title="Run the service as another account"
& 'C:\Program Files\Tabularr\deploy\windows\install-service.ps1' `
    -DataDir         C:\ProgramData\Tabularr `
    -ServiceAccount  .\[[<account>]] `
    -ServicePassword '[[<password>]]'
```

Replace `<account>` with the account's name and `<password>` with its password. Keep `.\` in front of an account of this computer, and write a domain account as `DOMAIN\name`. The script grants the account the right to log on as a service, and gives the Tabularr service itself access to Tabularr's data folder. An update keeps the account. A share open to guests needs none of this, because Network Service opens it.

Use an account whose only privilege is reading the share. Windows stores its password in the service's configuration, where an administrator of the machine can read it.

### Run Tabularr in your Windows account

Some drives exist only in the session that made them: RaiDrive, an rclone mount you started yourself, Google Drive for desktop. No path reaches them from a service. Run *Setup* again and choose *In My Windows Account*, and Tabularr sees exactly the drives you see.

| Behavior | In My Windows Account | As a Windows Service |
|---|---|---|
| Starts | When you sign in | About two minutes after the computer starts |
| Runs while nobody is signed in | No | Yes |
| Sees mapped drives and RaiDrive, rclone, or Google Drive | Yes | No |
| Sees `\server\share` | Yes | With an account that can open it |
| Installs its own updates | No, it downloads them for you to run | Only as Local System or an administrator account. As Network Service, the default, it downloads them for you to run |

Choose the service only for a computer that stays on with nobody signed in, with every library on a local disk or a `\server\share` path.

## When a share is asleep or gone

A share that is down when you add it is still your library, so *Add Anyway* in the path dialog saves it after you confirm. While a path cannot be opened, {page:Settings.Libraries} says so above the libraries and lists the paths under *Show the Paths*, and *Check Again* asks again.

A scan skips a path it cannot open and keeps every file it already indexed there. On Linux, a Windows or Samba share whose server stops answering can stay mounted for a few minutes and show an empty folder. The scan keeps every file indexed there too, and its message says that the share is mounted but lists nothing, so scan again once the share answers. Shares that are mounted and do not answer hold the scan for up to 2 minutes in all, and the scan says so in its message. After that the scan goes on with the other paths, keeps every file on the silent shares, and says to scan again once they answer. A share whose server stops answering while the scan lists its folders gets the same 2 minutes, counted from when the scan first had to wait for it, and a share that answers within them is listed to the end. When the scan had to wait for a share before it started, its result says which share and for how long. A scan of folders inside a library, such as one *Monitor for Changes* starts, that finds none of them ends as completed with the reason, and raises no failed-task alert. A scan whose every path is on shares that do not answer ends the same way, whether it names a show's folder or a whole library. A scan of a whole library that cannot open any of it for another reason fails. In the path dialog such a share gets a line saying it has not answered, with *Check Again* in place of *Add Anyway*, because saving it would wait on the same silence.

A share that stops answering partway through a scan keeps every file the scan had not reached yet. The scan's result names the share and says how many files it kept, and a scan after the share is back checks them again. The scan reads no media info on that share either, so it ends rather than waiting for the share, and the next scan reads what it skipped. A share that stops answering later, while the scan reads media info, is waited for 2 minutes at most, and then its remaining files wait for the next scan in the same way. *Re-read MediaInfo* skips such a share too, and its files keep the media info they had.

A share that stops answering while a task copies or moves a file to it or from it, as *Move Files* and *Import Files* do, holds that file for many minutes, because the computer's own system waits for the share's server to come back before it gives up the bytes it has not sent yet. The file then fails with "The share stopped answering", and the sentence under it names the share's folder and says that the original is untouched. *Cancel Task* in the task monitor ends the wait at once. Once the share answers again, run the task again: it removes the partial copy and copies or moves the files that are left. A task that has not reached a file yet when the share that holds it stops answering cannot tell that file from one that was deleted, so it asks whether the share itself still answers. When it does not, each file that is left fails with "The share stopped answering" and a sentence that names the share, rather than being skipped as not found, and running the task again once the share is back takes those files.

A share mounted in a folder inside a library, such as `/media/films/nas` inside a library at `/media/films`, leaves an empty folder behind when it unmounts. The scan keeps the files of that folder in each of these cases, and its result says which one it found:

- `/etc/fstab` or a systemd `.mount` unit mounts a share there.
- An earlier scan saw a share mounted there.
- A systemd automount, which mounts a share the moment something opens its folder, cannot reach the share.

A folder that still holds most of the files the scan found there before is scanned as usual, so an `/etc/fstab` line you no longer use does not stop scans of a folder that holds the files itself. A share you mount by hand with the `mount` command is learned the first time a scan sees it mounted, also when you mount it on the library path itself or on a folder above it, such as a share on `/mnt/nas` for a library at `/mnt/nas/Films`. Once a share above a library unmounts, the scan says the share is not mounted, rather than that the library folder was renamed. Before that scan, its empty folder looks like one you emptied, so its files are marked missing until a scan with the share back finds them again. A folder that still holds most of the files the scan found there before is an ordinary folder, and a file gone from it is marked missing. A folder that holds other things, such as a show folder a program wrote into it while the share was unmounted, is still a share that is away, so its files are kept. The scan does not open a folder whose share is away, so nothing a program writes into it, such as that show folder or a single file, is added to the library, and once the share is mounted again its files are found as they were.

If a share you mounted by hand in a folder inside a library is gone for good, delete its folder, and the next scan forgets the share and marks its files missing. If you mounted it on the library path itself, that folder is the library's own, so remove the path from its library in {page:Settings.Libraries} rather than delete the folder. The scan's warning says which of the two to do.

A line with `x-systemd.automount` in its options mounts the share the first time something opens it, rather than at startup. If its server is away when a scan opens it, the mount fails, and the scan keeps every file there and asks no more. That matters because systemd stops mounting a share whose mounts fail five times in 10 seconds, and the share then stays away after its server is back.

> [!CAUTION]
> **A sleeping NAS looks like a missing library.** Wake it before you add or edit a library path on it, because saving checks that the folder is there. After a reboot, a NAS that takes minutes to wake can miss the first scheduled scan.

## When the NAS changes files itself

A Windows computer reading a Samba share can keep showing an old copy of a file that a program on the NAS itself changed, such as Tabularr, Sonarr, or Plex running there. The Windows app then reads the old text while the file's size is already the new one, for as long as it keeps opening the file. Tabularr notices this for NFO files whose size changed, skips them, and reads them again later. A change that keeps the size is not noticed.

To end it, open the NAS's Samba settings file in a terminal on the NAS:

```bash
sudo nano /etc/samba/smb.conf
```

Under the share's own section, the line in square brackets with the share's name, add this line, save with Ctrl+O and Enter, and leave with Ctrl+X:

```ini
   kernel oplocks = yes
```

Then restart Samba:

```bash
sudo systemctl restart smbd
```

<!-- fold What is an oplock? -->

An oplock, or lease, lets a Windows computer keep a copy of a file it opened, so it need not ask the NAS each time. The NAS takes the lease back when another computer changes the file through the share, but with Samba's defaults it never notices a change a program on the NAS itself makes. `kernel oplocks = yes` makes Samba notice those too. `oplocks = no` instead turns the copies off, which works as well and costs some speed.

<!-- /fold -->

A NAS with its own settings pages, such as Synology or TrueNAS, may have no `smb.conf` you should edit. Look in its SMB settings for an option named like opportunistic locking.

## When Tabularr can read a share and not write it

A share can let Tabularr read and still refuse every write, and the permissions do not always show it. So when you add or save a path, Tabularr writes a small file into the library, reads it back, and deletes it. A scan, a settings import, and a backup restore never write one, because another app that watches the folder, such as Plex Autoscan, would see the file and scan the folder again.

A library that refuses the write has a warning beside its path on {page:Settings.Libraries}, with the system's own reason in the tooltip, and a warning on {page:Settings.Status} names it. Every task that would change a file there says why it will not. There are two fixes:

- Set the path's *Access* to *Read Only*, if the share is meant to be read only. The warning clears at once.
- Fix the ownership and permissions on the share. Tabularr tries again every 10 minutes and clears the warning once the write works.

A share can also let Tabularr add files and refuse to delete them, as a drop box does. Tabularr treats that library as one it cannot write, because every task that replaces a file deletes the old one. The warning on {page:Settings.Status} says that Tabularr can add files to the folder but not delete them. The fix is the permission to delete files, given on the computer that shares the folder to the account Tabularr uses there, or *Read Only* as above. The small files the refused deletes left begin with `.write-probe-` and are safe to delete.

<!-- fold How do I let an account delete files on a Windows share? -->

On the Windows computer that shares the folder, right-click the folder and choose Properties, then the Security tab, then Edit. Select the account Tabularr uses for the share, check Allow beside Modify, and click OK. Windows' Modify permission includes reading, writing, and deleting. A NAS has the same setting in its own pages, often called the delete or modify permission of a shared folder.

<!-- /fold -->

A library you never mean Tabularr to change can be read only from the start, by path, or for the whole install with {setting:library_read_only}. Scans, metadata, playback, and media server updates keep working either way. A read-only path or install gets no small file and no *Cannot write* warning, because Tabularr writes nothing there. Switching the whole install to *Read and Write* checks each library once.

## When another app sees the share by another path

Sonarr, Radarr, and your media servers may reach the same share by a different path, such as `/data/movies` in their container where Tabularr sees `/media/nas/Movies`. A path mapping tells Tabularr that the two paths are the same folder, so that Tabularr can match the paths each app reports to its own files.

Open the connection's menu on {page:Settings.Connections} and choose *Manage Path Mappings*. The dialog lists the folders that app reports, such as Sonarr's root folders or Plex's library folders, and asks only where each one is on this machine. *Test Mappings* checks each one against the files Tabularr indexed and the folders on disk.

> [!NOTE]
> **A missing mapping looks like missing metadata.** Titles still match by the ID in their folder name, so names, posters, and ratings fill in, while columns that need the file, such as Sonarr's quality, stay blank. A scan warns when a connection matched none of its files.

---

## Before you commit to it

- A scan over a share is slower, and reading tracks much slower, because every file is opened across the network. Allow for that before the first scan of a large library over Wi-Fi.
- Keep Tabularr's data folder on a local disk. Its databases can be damaged on a network share.
- Add a share once. The same folder by its UNC path and by a drive letter counts every file twice, and the path dialog says when a new path is already covered by another.
- On Windows a deep folder under a long share path passes the 260-character limit sooner. The scan reads past it, and shorter names fix a file a tool still cannot open.
- *Monitor for Changes* on a share reports less than on a local disk, as [Scan and update](scan-and-update.md#monitor-for-changes) lists. Under a built-in Windows account it watches no share at all. Keep the nightly scan for every share.
