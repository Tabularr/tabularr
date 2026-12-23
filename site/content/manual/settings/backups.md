---
title: Backups
description: Backups keeps copies of the database and puts one back, writes a list of every title and file to rebuild from, and moves your settings to another install as a settings file.
order: 22
where:
  - Settings → Backups
covers:
  - page:Settings.Backups
  - src/Web/Views/pages/settings/backups.php
  - src/Web/Views/partials/settings/backups
  - src/Web/Views/partials/settings-bundle-modals.php
  - src/Web/Views/partials/settings/backups/section-sharing.php
  - web/assets/js/app/settings-bundle.js
  - web/assets/js/app/settings-database.js
  - src/Backup/BackupService.php
  - src/Backup/Recovery/DatabaseRecovery.php
  - src/Web/Views/pages/database-unavailable.php
  - bin/restore-backup.php
  - src/Auth/RecoveryAccountInstaller.php
  - src/Backup/SettingsBundle/SettingsBundleCipher.php
  - src/Backup/SettingsBundle/SecretsBundleSection.php
  - src/Backup/SettingsBundle/MachineBundleSection.php
  - src/Web/Views/partials/import-report-modal.php
  - setting:db_backup_dir
  - setting:backups.retention_count
  - setting:backups.compress
  - setting:backups.auto_backup_before_restore
  - setting:backups.export_library_list
  - setting:library_list_dir
  - setting:backups.library_list_retention_count
  - task:8edff3d9
  - task:f1a3180f
  - task:eaed39c0
  - task:56b77da5
help:
  - page:Settings.Backups
  - dialog:backup-download#backup-history
  - dialog:bundle-export#export-settings
  - dialog:bundle-import#import-settings
---

Come here before a risky change, to take a backup you can go back to. When someone helping you asks for your database or your logs, [Support](logs.md#support) on {page:Settings.Logs} makes the files. A backup contains the database, which is your whole library index with its presets, tags, and settings. A library list records what was in the library, as files a spreadsheet and the media managers can read, so you can rebuild a collection after losing the media.

## Backup Settings

| Setting | What it does |
|---|---|
| {setting:db_backup_dir} | The folder backups are written to. If blank, Tabularr uses `backups` in the data folder, and the hint shows that path. A folder on another disk or a network share works, because each backup is made beside the database first and moved there whole. |
| {setting:backups.retention_count} | How many backups are kept, 4 by default. After every backup, whether scheduled, by hand, before an update, or before a restore, the oldest ones beyond this number in the backup folder are deleted. A backup counts whatever it is named, because Tabularr looks inside each `.db` and `.db.gz` file in the backup folder. A file that a restore would refuse, because it can't be read, has no schema version, or comes from a version too old or too new for this one, doesn't count and isn't deleted, so it never pushes out a backup you can restore. Other programs' files there are neither listed nor deleted, and a backup in a previous backup folder stays until you delete it. 0 keeps every backup. |
| {setting:backups.compress} | Saves each backup as `.db.gz`, about a quarter of the size. A restore unpacks it automatically. On unless you turn it off. |
| {setting:backups.auto_backup_before_restore} | Backs up the current database before a restore replaces it, so the restore itself can be undone. A restore that waits for the next start takes another backup just before it goes through. On unless you turn it off. |

## Schedule

*Recurring Backup* shows the weekday, the date, and the time {task:8edff3d9} runs next, every three days at 01:00 on a new install. When {task:a5f0a296} is still running at that time, the backup waits for it to finish. *Edit Schedule* changes its timing or pauses it. {page:Settings.SystemSchedules} shows the same schedule as *Back Up Database*, and a change on either page shows on both.

## Backup History

The list shows each backup with its size and status. *Created* is a backup that finished and passed its check. *Creating* is one still being written or checked, which shows on top of the list as soon as it starts, also when another tab or a schedule started it, and the list changes it to *Created* by itself when it finishes. *Stopped* is one that ended before it finished, and *Failed* is one whose copy, check, or move into the backup folder failed. Neither has a file, so neither has a *Download* or a *Restore* button, and each row says why beside the backup's name: *Stopped by a person* when someone stopped its run on the *Tasks* page, *Stopped when Tabularr stopped* for a restart or an update, or the reason it failed, such as *The disk was full.* The list shows such a row for a day after the backup ended, and then removes it, and {setting:backups.retention_count} never counts it. The line under the list counts only the backups that finished, and the size beside the count adds every file the list shows, because each of them takes space in the backup folder. A backup contains the library database and `config.json`, with every connection's API key, every notification address, the API tokens, and the sign-in password's hash, so keep backup files as private as the database. It doesn't include the event history, the task logs, or the media files.

- *Create Backup* takes one now, after asking.
- *Restore* on a row puts that backup back, and *Restore Latest* puts back the newest one that finished. Only a *Created* row has *Restore*. Both ask first, listing what they replace: the database, the libraries, the connections with their API keys, and a few preferences.
- *Download* on a row saves that backup on the computer you are browsing from. While sign-in is on, it asks first for the *Current Password* you sign in with, because the file holds the sign-in account and every API key. The download starts within a minute, in the browser that asked for it, and a download manager that the browser hands it to, such as Internet Download Manager, can fetch the file in several parts at once during that minute. Only a *Created* row has *Download*.
- *Export Library List* opens the dialog below.

To restore a downloaded backup in another install, such as a new computer or a new container, copy the file into that install's backup folder, named by {setting:db_backup_dir}. It then shows in *Backup History* with *Restore*, whatever it is named.

A restore takes the install back to the moment of the backup, without a restart. The libraries, the connections, and your preferences come back with it, so a library added since then is gone and one deleted since then returns. This machine's folders, tool paths, server, and security settings stay as they are, and so do the task logs and the events. The permissions of each connection, such as *Allow Writing Watch History*, also stay as they are now. A connection that comes back, or moves to another address, has every permission off.

*Restore Complete* then opens as the page loads. It:

- counts what is in the database
- names the backup taken first as the point to roll back to
- lists anything that needs your attention, such as a library path that doesn't open on this machine, or a connection whose permissions were on in the backup and are off now

After a restore:

- A schedule that came back already overdue moves to its next run instead of starting at once.
- A task that was waiting or running when the backup was made comes back canceled, with *The backup was restored.* as its reason, so it never runs on today's files. *Restore Complete* says how many were waiting, and you can start again any you still want.
- A connection the restore turns on, or checks for a library path, is read in full for that library, just as when you add it in {page:Settings.Connections}.
- When the restore turns a connection on or off, {task:ea85805a} then works out again the titles that connection holds, and for a Plex, Jellyfin, or Emby server, {task:a37d48ec} gives its files their *File Added* date again, as turning it on or off in {page:Settings.Connections} does.

The libraries and connections are kept in the database, so they come back with it. A backup made by a version of Tabularr that also kept them in `config.json` brings them back from its copy of `config.json`. A backup without settings, such as a database file copied by hand, brings back the database with the libraries and connections it holds, and your preferences stay as they are. The same happens with a backup whose settings are damaged or come from a newer version.

A restore first makes a copy of the backup beside the database. When the disk that holds the database is too full for that copy, the restore stops before it changes anything, and the message says:

- that the disk is full
- how much room the copy needs
- how much room is free

Free up space on that disk and restore again.

Before an update converts the database, Tabularr backs it up here too, with a name that starts with `pre_update_`. That backup is a `.db` file while the update runs, and {task:54e25720} makes it a `.db.gz` file starting five minutes after it while {setting:backups.compress} is on. One that is still a `.db` file when Tabularr next starts, because the setting was off then or the run was stopped, is compressed five minutes after that start. The newest of these backups is marked *Kept* and stays outside {setting:backups.retention_count} until the next update makes another, because it is the backup an older version of Tabularr offers to restore when you go back. An older one counts toward {setting:backups.retention_count} like the others. Beside each of these backups, Tabularr keeps `config.json` as it was before the update, under the same name with `.config.json` at its end, and deletes it with the backup, because an older version needs it back when you go back. [Updates and versions](../reference/updates-and-versions.md) says how to go back, and what happens when that backup can't be made.

A backup made by an older version of Tabularr is brought up to date first. The page shows *Updating the Database* while that runs, and *Restore Complete* appears when it finishes, with the backup's libraries and connections already put back.

When the backup's `config.json` differs from this machine's, a copy of the backup's is saved next to it as `config.restored-from-backup.json`. The copy holds secret keys, so delete it once you no longer need it.

A restore stops if the backup taken before it fails. Turning {setting:backups.auto_backup_before_restore} off lets it go ahead without one.

A restore won't start while a task is running, because what the task does after the restore would be lost. The message names the running tasks. Let them finish, or stop them on the *Tasks* page, and restore again. Tasks that are only waiting in the queue don't stop a restore, because they are part of the database the restore replaces.

### Where the libraries and connections are kept
<!-- earlier name: Libraries on hold -->

Tabularr keeps your libraries and connections in its database, with everything you set for each of them. After every change, it also writes a copy of them to `libraries-and-connections.json` in the data folder, beside `config.json`. A new database takes them from that copy, so they are still there after you start a new database with *Start New Database* or after the database is lost. The copy holds every connection's API key, so keep it as private as a backup.

Tabularr reads the copy only into a new database, so a change you make in it by hand changes nothing. `config.json` holds only the settings of this machine, such as its folders, and a library or a connection you add to it by hand changes nothing either. Change them on {page:Settings.Libraries} and {page:Settings.Connections}.

<!-- fold Why does config.json no longer hold them? -->
Tabularr 0.2.0-beta and earlier kept the libraries and connections in `config.json` as well as in the database. The first start after the update moves them into the database and writes `config.json` without them. If moving them would have taken more files out of the *Media Table* than {setting:library.bulk_delete_guard_percent} allows, Tabularr keeps the libraries its database held, saves `config.json` as it was in `config.before-one-store.json`, and {page:Settings.Status} says so. Check the libraries on {page:Settings.Libraries}, then delete that file, because it holds every API key.
<!-- /fold -->

## Export Library List

The dialog writes a library list with {task:f1a3180f}. Pick the *Date* to list, today or any day since the library's first scan, and the *Files*:

| Choice | What it lists |
|---|---|
| *Every File* | Everything in the library at the end of that day, each title and file marked by whether it is still here. |
| *Removed Files Only* | Only what has left the library since that day, with when and why. |

*Export* starts the run, and the status line above *Backup History* shows its progress. [Export Library List](../system-tasks/export-library-list.md) says what each file holds and how Radarr, Sonarr, and Lidarr import the list files.

## Set-Aside Files

Going back to an older version, restoring a backup when Tabularr stops at its database, and starting a new database there each move the file they replace aside rather than delete it, with a name that holds `.set-aside-` and the date and time in UTC, such as `tabularr.db.set-aside-20261219-000021`. This section lists each such file of the library database and `runtime.db` in the `databases` folder, and of `config.json` in the data folder, with its date and its size, which counts the `-wal`, `-shm`, and journal files beside it. The section is on the page only while there are such files.

Tabularr never deletes a set-aside file itself, because it can be the only copy of what a newer version recorded. *Delete* on a row deletes that file and the files beside it that belong to it, after asking, and nothing else. When the system refuses the delete, for example because the file is read-only, the section says why.

## Library Lists

| Setting | What it does |
|---|---|
| {setting:backups.export_library_list} | Writes a library list of every title and file after each backup, on the backup's schedule. It is off by default. A list that fails never fails the backup. |
| {setting:library_list_dir} | The folder library lists are written to. If blank, Tabularr uses `library-lists` in the data folder. A folder inside a library is refused, and you get a warning if the folder is on the same disk as the database or the backups. |
| {setting:backups.library_list_retention_count} | How many library lists are kept, 14 by default. After each list, the oldest ones beyond this number are deleted. 0 keeps all of them. |

The table shows each list, newest first, with:

- the day it covers
- whether it came with a backup
- its title and file counts
- its size

*Titles*, *Files*, *Radarr*, *Sonarr*, and *Lidarr* on a row download that file. The caption names the folder.

## Watch History

What each person has watched on Plex, Jellyfin, and Emby, saved to a file only Tabularr can read. These saves aren't part of a backup, a settings file, or a support export. They are in the `watch-history` folder in the data folder, so copy it yourself when you move to another machine.

- *Save Watch History* opens a dialog for the media server, the accounts, and how many saves stay, and starts {task:eaed39c0}. While no Plex, Jellyfin, or Emby connection is added and turned on, the button is dimmed, and its tooltip and the empty table say what to do on {page:Settings.Connections} first. When you turn one on in another tab, the button lights up as soon as you come back to this page. When Tabularr's database holds no record of a connection that the settings file holds, the dialog names that connection and says to save it again on {page:Settings.Connections}.
- *Restore…* on a row compares that save with the server, shows what would change, and starts {task:56b77da5}. It needs *Allow Writing Watch History* on the connection. While the save's server is turned off or no longer connected, the button is dimmed and its tooltip says which. After you restore an older backup of the database or start a new database, it offers no choice of titles for a save made before, because the save names its titles by the numbers of the earlier database.
- *Delete* removes a save after asking. Nothing changes on the server.

The table shows each save with the server, what it covers, how many accounts and watched marks it has, and its size. A badge in *Accounts* says how many couldn't be read, and hovering over it says who and why.

![The Watch History section of Settings → Backups with three saves](shot:watch-history "Three saves of the watch history of a Plex server, each with its accounts, its watched marks, and its size.")

## Settings Transfer

*Export* and *Import* open the two dialogs below.

A settings file contains your setup rather than your media. Use it to move your setup to another install or keep a copy of it. A database backup holds the rest, which is what Tabularr knows about your media.

## Export Settings

Check the parts you want under *Shareable Parts*. *File Contents* shows the file as it will be saved, and *Copy to Clipboard* or *Download File* gets it.

| Part | What it carries |
|---|---|
| *Settings* | The preferences on the settings pages, except the few that *Libraries & Connections* and *This Machine's Settings* include. |
| *Favorites & Recent Paths* | The folders under Favorites, with their names, icons, and groups, and the folders under Recent. An import replaces both lists. |
| *Task Presets* | The saved option sets of tasks. A task preset from the file replaces the preset here that it was exported from, or else the preset of the same task that has the same name, and *Import Complete* names each one whose options or description the file changed under *Presets Replaced*, with its task. A file you exported from this install changes none of them, so it names none. |
| *Schedules* | Recurring task runs with their timing and target paths. A built-in schedule only includes its timing. |
| *Triggers* | The webhooks other apps call, with their ID, task, and presets. |
| *Notifications* | Notification targets with their events and conditions. A *Script* target arrives switched off, so you switch it on where its script runs. |
| *Saved Presets* | Column, filter, style, rename, and track title presets. A preset from the file replaces the preset here that has the same name, and *Import Complete* names each one whose settings the file changed under *Presets Replaced*. Tag workspaces stay behind. |
| *Title Tags* | The same data as the [title tags export](title-tags.md#export-and-import). |
| *Libraries & Connections* | Libraries, connections with their path mappings, *Client Path Translation*, and a few Tabularr preferences. An import replaces the paths of a library both installs have, and the client path mappings. A connection both installs have keeps its path mappings here when the file has none for it. As long as its address stays the same, it keeps its API key and stays on or off as it is here. One the file moves to a different address arrives switched off and asks for its key again. |

*Left Out of This File*, at the bottom of the dialog, lists what the file you are about to save won't include, in three groups. A shareable file leaves out every secret and this machine's own settings, so it is safe to attach to a support request or give to a friend.

| Group | What it holds | What happens on import |
|---|---|---|
| Secrets adds these | The sign-in account and API tokens, connection API keys, notification addresses and secrets | A new connection or notification target stays switched off until you enter its key or address and switch it on, and a new trigger until you choose a token and switch it on. A new connection whose service needs no key arrives as it is in the file |
| This Machine's Settings adds these | Folders and tool paths, server settings, and the sign-in and network rules | The receiving install keeps its own |
| Every installation keeps its own | The keys that sign live updates, the database and data folders, *Reachable From*, *Allowed Host Names*, whether the *Tabularr Metadata Provider* is on and its address, the settings changed only in config.json, run state, and the library | The receiving install keeps its own. A database backup copies the library |

Checking an encrypted part takes its group off the list, so the list always matches the file you'll get.

### Encrypted Parts

The two parts under *Encrypted Parts* include what a shareable file leaves out, so a fresh install works without typing any keys again. Neither is checked when the dialog opens.

| Part | What it carries |
|---|---|
| *Secrets* | Each connection's API key, each notification target's address and signing secret, the sign-in account, every API token, and the token each trigger uses. The account replaces the receiving install's, password included. |
| *This Machine's Settings* | Folders, tool paths, server settings such as the port, and the sign-in and network rules from {page:Settings.Security} except {setting:security_allowed_host_names}, which only applies to this computer. A folder or tool the receiving install doesn't have keeps its own value. |

Checking either one replaces the preview with a *File Password* field, typed twice, of at least 12 characters. While sign-in is on, it also asks for the *Current Password* you sign in with, because the file can contain the sign-in account. *Download Encrypted File* then saves the file. It only opens with that password, and nothing can open it if the password is lost.

Anyone who has the file and its password can read everything in it. With *Secrets*, they can use every connected app and API token, and try to guess the account password. Keep it off shared folders and chat, and delete it once the move is done.

<!-- fold What does encrypted mean here? -->
The file is scrambled with AES-256-GCM, a standard cipher, using a key made from your password. Without the password the file is unreadable. The same check also notices any change to the file after it was saved, so a damaged or edited file is refused instead of being half applied.
<!-- /fold -->

## Import Settings

*Load from File…* reads a settings file, or you can paste one into *Settings File*. *What to Import* then lists the parts in the file, with a count for each, for you to check. When the checked parts include connections, notification targets, or triggers, a note below says what to enter after the import. A connection the import turns on, or checks on a library path, is read in full for that library, just as when you add it in {page:Settings.Connections}. When the import turns a connection on or off, {task:ea85805a} then works out again the titles that connection holds.

An encrypted file asks for its *File Password* first. *Open File* then lists its parts under *What to Import*, with a count for each, including the encrypted parts, for you to check. A wrong password opens nothing and says so, and so does a file changed since it was exported. If you check *Secrets*, the file's sign-in account replaces this install's, so every browser has to sign in again with the account and password from the old install. Each connection, target, and trigger both installs have is switched on or off as it was there. Uncheck it, and this install keeps its own account, API tokens, and connection keys. A note under the parts says what the checked encrypted parts replace. While sign-in is on, importing *Secrets* or *This Machine's Settings* also needs the *Current Password* you sign in to this install with, because either can replace the account or the sign-in rules. Server settings take effect when Tabularr restarts.

Two kinds of settings can stay as this install has them, and *Import Complete* says why. The sign-in and network rules stay if they would lock out the device you are importing from, just as saving them on {page:Settings.Security} would refuse. On a Windows Desktop or Mac app install that other devices can reach, they also stay if they would let those devices in without signing in. When you import over plain HTTP, *Network Access* stays as it is if the file would change it to *Anywhere*, because passwords from other networks would then travel unencrypted. To open Tabularr anyway, choose *Anywhere* on {page:Settings.Security}, save, and confirm. Server settings stay if this install couldn't start with them, such as a port its live updates aren't set up for. In a container, the port always stays as this install has it, because the port that the container's mapping publishes is the one your browser opens.

An import adds and updates. A schedule, preset, trigger, target, tag, connection, or library that isn't in the file stays as it is, and so does any part you uncheck. Favorites, recent paths, the client path mappings, and the paths of a library both installs have are replaced by the file's. A library in the file that has the name of a library here is that library, even when the two installs gave it different IDs, so it is updated and no second library of the same name appears. *Import Complete* then counts what each part brought in, and closing it reloads the page so the new settings take effect.

The default column, filter, and style presets on {page:Settings.MediaTable} are matched by name, so the *Media Table* opens here with the presets of the same names. A preset that doesn't exist here is left out, and *Import Complete* names it. When none of a default's presets exist here, the default stays as it is.

Libraries, connections, and presets are matched by name rather than by number, so a task preset that scans TV scans the library called TV here. This covers the options of task presets and schedules, {setting:ui.default_library}, the rules of filter and style presets and of tag rules, and a notification's libraries. Anything this install doesn't have is left out, and *Import Complete* names it:

- A list keeps the libraries or connections that exist here. When none of them exist here, the task preset, schedule, or trigger is left out, because an empty list would mean all of them. {setting:ui.default_library} then keeps its value.
- A schedule or trigger whose preset doesn't exist here is left out, because it would run with the task's own defaults. So is one whose presets, options, or paths can't be read, which can happen after a mistake in an edited file.
- A filter preset or a tag rule that names a library that doesn't exist here is left out entirely. A style preset is imported without the style that names it.
- A name shared by two libraries, connections, or rename presets matches neither.

A file that isn't encrypted never starts any work by itself:

- A tag rule it adds arrives turned off, and so does a connection's own tag sync schedule. A tag rule this install already has by name keeps its own conditions and stays on or off as it is here.
- A safety policy arrives as it is in the file, because it protects files.
- A schedule or trigger the file adds arrives turned off, and so does one it changes: a different task, presets, options, or paths, a different interval, or a different app calling the trigger. When the file changes a task preset's options, every schedule and trigger that uses the preset is switched off too.
- One the file doesn't change stays on or off as it is here, and the file can turn a schedule off but never on.

A schedule is left out when this install doesn't have its task, or when it runs more often than {setting:schedules.minimum_interval_minutes} on {page:Settings.Tasks} allows. A schedule of a task that can't run on a schedule, such as {task:48523bc2}, arrives turned off from any file, an encrypted one too, and *Import Complete* says why. *Import Complete* names each one under *Schedules, Triggers, and Tag Rules Switched Off*, so you can check what it does and switch it on.

An encrypted file keeps its schedules, triggers, and tag rules on or off as they are in the file, and the next {task:15411cb5} applies each tag rule that arrives on to every title.

An import that fails stops there, and the message says which parts were already applied. Those parts stay. Fix what the message names, and import the file again.

A trigger keeps its ID, so the webhook URL in Sonarr, Radarr, Lidarr, or Bazarr still fires it. A trigger this install already has by name keeps the ID it has here. *Import Complete* lists every trigger whose URL changed under *Trigger URLs to Change*, with the old URL and the new one to paste into the calling app, and the trigger's row on {page:Settings.Triggers} says so until you use *Copy URL* to copy the new one.

<!-- fold What is a trigger's ID? -->
Each trigger has an ID of 32 letters and digits, which is part of its URL, such as `/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47/radarr-clean-subtitle-files`. Tabularr finds the trigger by that ID alone, and the name at the end is only there for you to read. A call to an ID that doesn't exist here starts nothing.
<!-- /fold -->

A file exported by an older version of Tabularr still imports. A file from a newer version asks you to update first.

## Pitfalls

### A restore waits for the next start

On Windows a restore usually can't replace the database while Tabularr is running, so it restarts Tabularr and goes through as it starts. Nothing changes until then. If another program still has the database open, or Tabularr can't restart itself, the restore waits, and {page:Settings.Status} shows it under *Health*.

Until it goes through, Tabularr keeps using the current database. *Cancel Restore* in that row drops the waiting restore and keeps the current database. A restore that is being put in place by a start at that very moment can't be canceled. Restoring another backup replaces the one that is waiting.

With {setting:backups.auto_backup_before_restore} on, Tabularr backs up the current database just before the restore goes through, so whatever you did in the meantime is in the newest `pre_restore_` backup. That backup is made in a hidden `.backup-working` folder beside the database and moves to the backup folder the next time {page:Settings.Backups} lists the backups. If it can't be written, for example because the disk that holds the database lacks room for the copy, the restore waits, and the log says why, naming the disk and how much room the copy needs. A current database too damaged to copy is moved aside under a name ending in `.set-aside-` and the date.

A power cut in the middle of a restore loses nothing. The next start either finishes it or undoes it.

### Tabularr stops at its database

When the database file is damaged, isn't a database, or has gone missing or is empty on an install that had one, Tabularr stops before opening it and every page shows what it found. Nothing has been changed at that point. The page names the database files, the error, and the folders only in a browser on the computer that runs Tabularr, in one that was signed in before Tabularr stopped, or when sign-in lets every device in, because a folder's name can say who you are and where your disks are. Any other browser sees what happened and what to do. The page offers three choices.

| Choice | What it does |
|---|---|
| *Restore Backup* | Replaces the database with the backup you pick. Whatever Tabularr recorded after that backup is lost. The newest backup in the backup folder is picked at first. The restore runs in the background, so the page shows each step and how much of the backup is copied, and Tabularr opens by itself when it is done. Closing the page does not stop it. As with any restore, a task that was waiting in the backup comes back canceled, and *Restore Complete* opens after the next start. |
| *Start New Database* | Starts with an empty database. Libraries and connections stay, because the new database takes them from `libraries-and-connections.json` in the data folder, and a library scan indexes the files again. Everything else in the database starts over, and the page lists it: tags, choices made by hand, the settings that are not in `config.json`, presets, schedules, triggers, notification targets, API tokens, the history, the outputs in *Staged Files*, and what the trash knows about its files. The sign-in account is kept in the database too, so with sign-in turned on, the page asks for a new username and password, and the account is created when the new database opens. |
| *Check Again* | Looks at the file again. Choose it after you connect the drive the database is on. |

Both of the first two choices move the current file aside under a name ending in `.set-aside-` and the date, in the same folder, and never delete it. With sign-in turned on, the page also asks for a *Recovery Code*, which is in `runtime/database-recovery-code` in the data folder on the server, and under the field it gives the command that reads the file on your install, with a *Copy* button. After five wrong codes the file gets a new code, so read it again.

On the very first start Tabularr simply creates its database, because there is nothing to lose. It knows it had one before from a note in `runtime` in the data folder and from `runtime.db` beside the database. A file that exists but can't be opened offers no choices, because the cause is usually the file's permissions or a disconnected share, and the file itself may be fine.

A new install whose disk is full says so on every page instead of starting. Free some space on the disk the database folder is on, and reload the page.

If you can't reach the server in a browser, the same choices are available as a command. Run it with `--list` first, which shows what is wrong and lists the backups without changing the database, then with `--backup=` and a file name from that list, or with `--new-database`. On Linux you can also run it as root, and it then runs as the account that owns the data folder. The command doesn't ask for a new sign-in account, so after `--new-database` with sign-in turned on, follow [If you are locked out](../../guides/getting-started/sign-in-and-secure-it.md#if-you-are-locked-out).

<!-- fold What is a terminal command? -->
A terminal is the text window where you type commands. On Linux, open Terminal, or connect to the server with `ssh`. On Windows, open PowerShell as administrator from the Start menu. Type or paste the command and press Enter. `sudo` asks for your own password, and nothing shows while you type it.
<!-- /fold -->

<!-- tabs -->
<!-- tab Linux -->

```console title="Linux"
$ sudo -u tabularr env TABULARR_DATA_DIR=/var/lib/tabularr PHPRC=/opt/tabularr/deploy/php.posix.ini /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/bin/restore-backup.php --list
```

<!-- tab Windows -->

```powershell title="Windows"
$env:TABULARR_DATA_DIR = 'C:\ProgramData\Tabularr'
$env:PHPRC = 'C:\ProgramData\Tabularr\runtime\php'
& 'C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe' php-cli 'C:\Program Files\Tabularr\bin\restore-backup.php' --list
```

<!-- tab Docker -->

```console title="Docker"
$ docker exec --user tabularr tabularr frankenphp php-cli /app/bin/restore-backup.php --list
```

<!-- /tabs -->

### A backup was not kept

A damaged database can't be copied, so the backup fails and the older backups stay. Every new copy is also checked before older backups are deleted. A copy that fails the check is deleted instead, the older backups stay, and {page:Settings.Status} reports the damage. Either the database or the backup disk is at fault. Run {task:a5f0a296} to check the database, and restore one of the older backups if the check fails.

A check that can't run because another program has the new file open doesn't count as damage. The copy is kept, no older backup is deleted that time, and the log says why.

### A backup expands to more than it should

A `.db.gz` that expands to more than 30 times its size, and to more than 256 MB, is refused, and the message names the limit. A backup made by Tabularr expands to about five times its size. Nothing is changed. If the file is a database you compressed yourself, unpack it and restore the `.db`.

### The library list is on the disk that failed

The default folder is next to the database. Point {setting:library_list_dir} at another disk, or download the files now and then, so losing a disk doesn't take the list with it.

### The backup I meant to restore is gone

{setting:backups.retention_count} counts the backup taken before a restore and the one taken before an update, so a restore or an update at the limit deletes the oldest one. The backup being restored is never the one deleted. Raise the count before doing several restores.

### A backup on another computer

A backup restored on another install brings back the database, the libraries, and the connections, but that install keeps its own folders, tool paths, server, and security settings, so *Restore Complete* lists each library path that doesn't open there. To move only your setup, and not what Tabularr knows about your media, use a settings file instead. A shareable file leaves out this machine's folders and every secret, and a file with *Encrypted Parts* checked includes them.

### The encrypted file's password is lost

Nothing can open the file without it. Export a new one from the old install, if it still runs, or import a shareable file and enter the keys again.

### A webhook fires the wrong task after an import

The trigger it calls arrived at a different URL, because a trigger here already had its name. *Import Complete* named the new URL, and the trigger's row on {page:Settings.Triggers} says its URL changed. Choose *Copy URL* in its menu, and paste the URL into the webhook of the calling app.

### A folder or tool path did not come across

A folder the new machine doesn't have, or a tool it can't run, keeps the new install's own value. *Import Complete* names each one. Create the folder or install the tool, then set it under {page:Settings.General} or {page:Settings.Tools}.
