---
title: Triggers
description: Triggers lists each web address another app calls to start a task, with the task and preset it runs and what its latest request did.
order: 13
where:
  - Settings → Triggers
covers:
  - page:Settings.Triggers
  - src/Web/Views/pages/settings/triggers.php
  - src/Web/Views/partials/settings/triggers
  - web/assets/js/app/settings-triggers.js
help:
  - page:Settings.Triggers
---

Come here to have Sonarr, Radarr, Lidarr, or Bazarr start a task on each file they import, or to find out why a request didn't start one. [Triggers from Sonarr and Radarr](../../guides/connections/triggers-from-sonarr-and-radarr.md) walks through setting one up in each app.

## Triggers

Each trigger runs one task with its presets, and is fired by one app using its own API token. *Refresh* reloads the list.

| Column | Shows |
|---|---|
| *Trigger* | The trigger's name, and below it why it can't run, if something is wrong |
| *Source* | The calling app |
| *Task* | The task it starts, and its preset or *Task Defaults*. A *Removes Tracks* badge marks a trigger whose presets can remove tracks. |
| *Last Request* | What the newest request did, and when |
| *Enabled* | A switch that turns the trigger on. When the switch is off, Tabularr answers a request as ignored and starts nothing, so the calling app does not try again. |

The menu at the end of a row edits the trigger, opens its *Activity*, copies its URL with *Copy URL*, and deletes it. Deleting a trigger removes each webhook that Tabularr added for it from Sonarr, Radarr, or Lidarr. A message says where a webhook is still to be removed when that app does not answer, when its connection is turned off on {page:Settings.Connections} and so was not asked, and when a webhook that someone renamed in Sonarr, Radarr, or Lidarr still calls the deleted trigger, because Tabularr removes only a webhook under a name it gave. A trigger whose token was revoked, expired, or deleted says on its row that it needs a token.

### A trigger whose task a trigger can no longer start

A trigger of {task:5184af5c} whose preset had the *Add Release Group Tags* switch off when the task was *Add Locking Tags* only removed duplicate tags, and {task:5184af5c} always adds them, so Tabularr turned it off when it was updated, and its row says why. Turn it on only if it should add release group tags in Sonarr and Radarr, and the line goes away.

A trigger you saved for a task that a trigger can no longer start, such as *Retime Subtitle Files*, stays in the list turned off, and its row says why. Its switch can't turn it on, and a request to it starts nothing and turns it off, and its *Activity* shows the request as *Ignored* with the same reason. Tabularr never deletes such a trigger, so edit it to choose another task, or delete it from the row's menu. It stays off after you choose another task, until you turn it on with its switch.

### A trigger whose preset would change the video again at each call

Sonarr and Radarr call a trigger again for the same video when they upgrade or rename it, and Bazarr calls once for each subtitle it saves beside the video. A preset that would take something more from the video, add something more to it, or replace it with a new copy at each of those calls can't be used by a trigger:

| Task | The preset that a trigger can't use | What each later call would do |
|---|---|---|
| {task:57ce6efd}, {task:8ee24614} | A list of positions as the only rule | Remove the track that moved into the position of the track the last call removed |
| {task:e14e526a} | *Skip Already Forced Files* off | Add another blank forced subtitle track |
| {task:22da6dcb} | *Keep Embedded Subtitle Files* on, unless *Keep Existing Subtitle Tracks* and *Convert Video to MKV* are on too | Embed the kept subtitle files in the video again |
| {task:4c0462e8}, {task:e40c0c9c} | The task's own container in *Required Extensions*, such as `mkv` for {task:4c0462e8} | Convert the video into its own container again and put the file it replaces in the trash |

Tabularr therefore refuses to save, edit, or turn on a trigger with such a preset, and says why. A trigger that already has one stays in the list with *Cannot run* and the reason on its row. A request to it starts nothing, shows as *Ignored* in its *Activity* with the same reason, and adds a row on {page:Settings.Events} that names the trigger. Change the preset in one of these ways and the trigger runs again:

- Give a position rule another rule to narrow, such as a language to remove.
- Turn *Skip Already Forced Files* on.
- Let *Embed Subtitles* move the embedded files to the trash.
- Take the task's own container out of *Required Extensions* of {task:4c0462e8} or {task:e40c0c9c}.

An {task:c89a360c} preset whose edits would change the video again at every call, such as a custom rule that removes a track by its position in the file, or one that removes the audio track marked *Default* while *Default Track* marks the first audio track, can be used by a trigger. The first call changes the video once, and each later call for the same video skips it with the reason on its row in the task monitor, as [A schedule or a trigger changes a file only once](/manual/edit-tasks/edit-tracks#a-schedule-or-a-trigger-changes-a-file-only-once-when-its-presets-would-change-it-at-every-run) describes.

Some presets only make each call do the same work again, which leaves the video as the first call left it, so a trigger can use them, though a schedule can't:

- {task:df956d14} with *Replace Existing Output Files* on
- {task:bb911f39} with *Existing Artwork Files* set to *Replace*

### A trigger whose URL changed

A trigger's URL ends with an ID of 32 letters and digits that is unique to it, such as `/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47/sonarr-imports`, and Tabularr finds the trigger by that ID. A settings file includes the ID, so the URL keeps working on a new install.

A row that says its URL changed shows the old URL the other app may still be calling, which now starts nothing. To fix it:

1. Choose *Copy URL* in the row's menu.
2. Paste the URL into the webhook or command of the calling app, which the *Source* column names.
3. Save it there.

The row stops reminding you once you copy the URL. Until then, a call to the old URL is refused, and *Activity* shows it as *Rejected*.

<!-- fold Why did the URL change? -->
A trigger's URL used to contain its number, such as `/hooks/triggers/12`, and a settings file moved to a new install could give that number to a different trigger. The update that introduced IDs gave every trigger one, and a URL that *Setup* wrote into Sonarr, Radarr, or Lidarr is rewritten with the new ID the next time that app responds. A URL you pasted yourself has to be pasted again.
<!-- /fold -->

A right click on a trigger's row opens the menu at the end of the row at the mouse, with the same items. The Menu key or Shift+F10 on a control of the row opens it under the row, and Escape closes it and returns to the control.

## Add Trigger

*Add Trigger* asks what fires the trigger, a media manager, Bazarr, a *Custom Webhook*, or a *Custom Command*, and then takes three steps:

1. The task and its preset.
2. The token the calling app sends.
3. What to paste into the other app, and for Sonarr, Radarr, or Lidarr with a connection, whether that app reaches Tabularr and *Add to Sonarr*, which adds the webhook for you.

[Add the trigger](../../guides/connections/triggers-from-sonarr-and-radarr.md#add-the-trigger) describes each step.

A trigger runs its task on every file the calling app sends, without anyone looking at the file first, so the task list leaves out:

- the tasks that need a person's judgment of each file, such as *Retime Subtitle Files*, *Join Video Parts*, and *Split Multi-Episode Files*
- the tasks that undo something a person did, such as *Remove .plexmatch Files*
- *Export Table View as CSV*, which needs a table

The list also leaves out the tasks that always work on the same things and not on the files the calling app sends, because every call would do all of their work again: *Re-read Release Facts* works on every library, *Rebuild Music Credits* on every music library, *Rebuild Title Metadata* on every title, *Sync Title Tags* on every tag mapping, *Save Watch History* on every media server, *Find Unrecorded Trash Files* on every trash folder, and *Get Recent Changes from Metadata Providers* on every title a metadata provider changed since its last run, which never includes the file that just arrived. *Run Task* still offers all of them.

Every trigger's URL starts with *Tabularr Address* from {page:Settings.General} when it is set, and otherwise with the address your browser opened Tabularr at. With a Sonarr, Radarr, or Lidarr connection on {page:Settings.Connections}, the last step asks each connection of the trigger's app to send its test message to that address and says beside *Done* whether it reached Tabularr, with *Check Again* when it did not. *Add to Sonarr*, named for the trigger's app, adds a webhook named *Tabularr:* and the trigger's name to each checked connection, and never changes the webhook *Setup* added or one that Tabularr did not add for this trigger. [Let Tabularr add the webhook](../../guides/connections/triggers-from-sonarr-and-radarr.md#let-tabularr-add-the-webhook) has the details.

Bazarr is set up with its external webhook, which needs Bazarr 1.5.4 or later. Older versions don't have one. With a Bazarr connection on {page:Settings.Connections}, the last step of a Bazarr trigger's wizard has *Set in Bazarr*, which writes the trigger's address and token into Bazarr's webhook for you. When the webhook calls an address that is not one of Tabularr's triggers, a dialog names that address and asks before replacing it. A *Custom Command* reads the path from the environment variable named in *Path Variable*, which the calling app sets. [Set up a script or another app](../../guides/connections/triggers-from-sonarr-and-radarr.md#set-up-a-script-or-another-app) covers both custom sources.

## Where the run finds its files

A run started by a trigger reads its files from the disk. A file Sonarr, Radarr, or Bazarr names is read directly, and a folder, such as the one Bazarr names when it doesn't send a file, or the folders a script names, is walked, so a file Tabularr hasn't scanned yet is found. A script that names no file or folder sends `runAll=true` to run the task over every library, which is walked the same way. A task that works on files refuses a script request that sends neither, and its row under *Activity* says *Rejected*. A preset can set *File List Source* to *Library Database* to take the folder's files from the library instead, which is faster for a large folder but misses files no scan has read. [Where a run finds its files](../tasks/run-task.md#where-a-run-finds-its-files) describes the choices.

A Bazarr trigger's run starts 135 seconds after the call, so the files Bazarr writes have settled. A Bazarr trigger of {task:c89a360c} plans which files to edit and how only when its run starts, so a video that lands in the named folder during the wait is in the run, and a file that changes during the wait is planned as it is then. The call is *Accepted* once the checks that need no plan pass, such as whether the folder is in a library. A problem that only the plan finds, such as a folder with no video in it, ends the run with that reason, which the run's task log and the [task monitor](../tasks/task-monitor.md) show, rather than *Rejected* under *Activity*.

## Activity

*Activity* lists the newest requests a trigger received. Each shows:

- the outcome
- the event the calling app named
- the number of paths
- the reason
- the run it started

| Outcome | Means |
|---|---|
| *Accepted* | The task is queued, to start now or after a short wait |
| *Skipped* | The task is already running for that path, or another reason the row names |
| *Ignored* | The request had no file, the trigger is off, or its preset would change the video again at each call |
| *Test* | The calling app's own test, and nothing ran |
| *Rejected* | The request was refused, such as for a path outside every library |

A rejected request also adds a row on {page:Settings.Events}.

A request with no token, or with a token that was deleted, revoked, or has expired, is rejected before it reaches the trigger. *Activity* and *Last Request* show the newest such request, with when it came and why it was refused. If the calling app keeps sending one, give it a new token:

1. Edit the trigger.
2. Create a token on its access step.
3. Paste the new password into the calling app.

{page:Settings.Status} warns once an app's calls to an enabled trigger have been refused three times, an hour or more apart, with none accepted in between. The item names the trigger, how long its calls have been refused, and why, and its link opens the trigger. It clears with the next call the trigger accepts, such as the calling app's own *Test*, or when you turn the trigger off, delete it, or give it a different token.

A refused call only counts when it comes from your local network, from an address a trigger accepted a call from before, or with another of Tabularr's tokens. Other refused calls don't count, so nobody on the internet can raise the warning by calling a trigger's address. For the same reason, an app outside your network that was never accepted isn't counted, so look at *Last Request* for it.

## Pitfalls

### Every request is rejected for its path

The calling app sees the library under a different folder, such as `/tv` in a container. A token's path mappings are set when it is created, so give the calling app a new token:

1. Edit the trigger.
2. Create a token with the pair under *Path Mappings* on its access step.
3. Paste the new password into the calling app.

### Requests are accepted and nothing changes

The task ran with its preset and found nothing to do, or it ran as a dry run. The link beside an accepted request opens the run on the {page:Tasks}.
