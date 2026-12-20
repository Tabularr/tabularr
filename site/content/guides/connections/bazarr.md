---
title: Bazarr
description: Connect Bazarr to see where each subtitle it downloads came from and how well it matched, and have every subtitle cleaned or converted as it lands, through a trigger that Bazarr calls after each download.
order: 3
where:
  - Settings → Connections
  - Settings → Triggers
covers:
  - page:Settings.Connections
  - page:Settings.Triggers
  - src/Connections/Bazarr/BazarrModule.php
  - src/Web/Services/SubtitleManagerTriggerWebhook.php
  - src/Web/Presenters/NewSubtitleDownload.php
  - src/Connections/Bazarr/BazarrFollowedManagers.php
  - src/Connections/Registry/ConnectionAvailabilityHealthCheck.php
  - task:86b07fbf
  - src/Web/Views/partials/settings/triggers/wizard-modal.php
  - src/Web/Views/pages/settings/triggers.php
  - web/assets/js/app/trigger-wizard.js
  - src/Web/Controllers/TriggerHookController.php
  - task:4b48ea81
  - task:dca621c0
  - task:d306d14d
---

## How Tabularr works with Bazarr

Bazarr works with Tabularr in two ways, and each works without the other.

- A connection on {page:Settings.Connections}, under *Subtitle managers*, lets Tabularr read what Bazarr recorded of each subtitle it downloaded, so the [New Subtitles](../../manual/media-table/new-subtitles.md) page shows the provider the subtitle came from, Bazarr's score for it, and what Bazarr's own sync moved. From that page you can also have Bazarr delete and blacklist a subtitle, or sync it with the sound of its video. The connection also lets Tabularr write its trigger into Bazarr's settings for you.
- A trigger on {page:Settings.Triggers} is an address that Bazarr calls after each subtitle it downloads, and the trigger runs one task with your preset on that subtitle.

| Task | What it does with a new subtitle |
|---|---|
| {task:4b48ea81} | Cleans and repairs the subtitle file |
| {task:dca621c0} | Repairs its text errors and timing mistakes, and with a preset reshapes its line breaks and SDH placement |
| {task:d306d14d} | Cleans the subtitle tracks inside the video beside it |

The task decides which file it runs on. A task that works on subtitle files runs on the subtitle, and a task that works on the video, such as {task:d306d14d}, runs on the video file in the same folder.

## What each release runs on

Tabularr is tested with Bazarr 1.5.4 and 1.6.2, both as a connection and as the caller of a trigger. Bazarr calls the trigger through its external webhook, on every system. The webhook needs Bazarr 1.5.4 or later.

| Bazarr | Runs on | Starts |
|---|---|---|
| 1.6.2 and later | The subtitle it wrote, or the video beside it | At once |
| 1.5.4 to 1.6.1 | The folder it wrote to | About 2 minutes later |
| Older than 1.5.4 | Nothing, because it has no webhook | Never |

Bazarr 1.6.2 and later name the subtitle in their call, and a deleted subtitle starts nothing. Releases from 1.5.4 to 1.6.1 name only the folder, and a deletion starts the task too. Update a Bazarr older than 1.5.4 before you add the trigger.

Bazarr calls the trigger once for each subtitle it saves, so the task runs on the same video again and again. A trigger can't use a preset that would change the video again at each of those calls, such as {task:22da6dcb} with *Keep Embedded Subtitle Files* on, which would embed the kept files again at each call. [A trigger whose preset would change the video again at each call](../../manual/settings/triggers.md#a-trigger-whose-preset-would-change-the-video-again-at-each-call) lists them.

[Set it up in Bazarr](triggers-from-sonarr-and-radarr.md#set-it-up-in-bazarr) has the steps, and [Add the trigger](triggers-from-sonarr-and-radarr.md#add-the-trigger) has the wizard that makes the trigger.

## Add the connection

1. On {page:Settings.Connections}, choose *Add Connection*. A Bazarr that answers on this machine at port 6767 is listed under *Found Services* at the top of the dialog, and choosing it fills in its address and port. Otherwise choose *Subtitle managers*, then *Bazarr*, and type the address of the computer Bazarr runs on.
2. Copy Bazarr's API key into *API Key*. Bazarr 1.6.1 and later show it under Settings → Application → General → Security → API Key, and earlier releases under Settings → General → Security → API Key. The dialog names both paths, and the link under them opens the page in either.
3. Choose *Test Connection*. A passing test fills in *Sonarr Connection* and *Radarr Connection* with the connections of yours that Bazarr's own settings name. Until a test fills them in, the connection's *Bound To* column says "As set in Bazarr".
4. Choose *Save Connection*.

<!-- fold What is an API key? -->
An API key is a long password that one program uses to talk to another. Bazarr makes one for itself when it is installed, and Tabularr needs a copy of it to read Bazarr's history and settings. Tabularr keeps the key on this machine and never writes it in a log.
<!-- /fold -->

Bazarr keys every episode by Sonarr's IDs and every movie by Radarr's, so Tabularr finds a subtitle in Bazarr's history by the IDs that the Sonarr or the Radarr connection named in the dialog holds for its video. *As Set in Bazarr* uses the one Bazarr's settings name each time, and *None* finds a subtitle by its file path alone. Tabularr knows the Sonarr or the Radarr that Bazarr's settings name by its API key, or by its address when no key matches. When two of your connections share the key, as a Sonarr copied from another one does, the one whose address matches as well is chosen. When the IDs of a video differ, the subtitle's row says that Bazarr follows another Sonarr or Radarr, and shows no provider and no score.

When Bazarr sees your files by another path, give the connection a path mapping, with *Manage Path Mappings* in its row's menu, so the paths in Bazarr's history match the files on this machine.

## Let Tabularr set the webhook

With the connection saved, Tabularr writes the trigger's address and its token into Bazarr's settings, so you copy nothing by hand.

- {page:Setup}'s *Automation* step lists Bazarr beside Sonarr and Radarr. Leave it checked and choose *Save and Continue*, and Tabularr makes a trigger named Bazarr: *Library Scan* and sets Bazarr's webhook to call it.
- On {page:Settings.Triggers}, the wizard of a Bazarr trigger shows *Set in Bazarr* above the steps that do it by hand.

Bazarr keeps one webhook address. When that address calls something other than Tabularr, such as Autopulse, Tabularr asks before it replaces the address, and names it, so you can keep it. A trigger you already set in Bazarr by hand stays, with its own task, and {page:Setup} leaves it as it is.

Bazarr sends the token with every call, and it has no test message to try an address first, so Tabularr sends a check message to *Tabularr Address* itself before it writes the webhook. When that message does not reach this Tabularr, as with a mistyped address, Tabularr writes nothing into Bazarr and says why. Deleting a Bazarr trigger leaves Bazarr's webhook as it is, and the message after the deletion says where to clear it in Bazarr.

### Move a command over to the webhook

An earlier version of Tabularr offered a command for Bazarr's Custom Post-Processing. The webhook replaces it, so move such a trigger over:

1. In Bazarr, open Settings → Subtitles, find Custom Post-Processing, remove the command, and save.
2. Update Bazarr if it is older than 1.5.4.
3. On {page:Settings.Triggers}, edit the trigger, choose *Change Source*, choose Bazarr, and save it.
4. Follow the steps the wizard then shows, which [Set it up in Bazarr](triggers-from-sonarr-and-radarr.md#set-it-up-in-bazarr) covers too.

## Why a folder waits

A subtitle Bazarr wrote seconds ago looks to Tabularr like a file still being written, so a task that started at once would skip the one file the call was about. When Bazarr names only the folder, the trigger queues the task to start about 2 minutes later instead.

The run walks the folder on the disk rather than listing it from the library database, so it finds the new subtitle before any scan has read it. [Where a run finds its files](../../manual/tasks/run-task.md#where-a-run-finds-its-files) explains the choice.

When Bazarr downloads several subtitles into one folder in quick succession, Tabularr handles them all in one run of the task. Each new call for the same folder moves the start later, up to about 9 minutes after the first call. A call too late for that start gets a run of its own. A file that is still being written when the run starts is left for a later run.

## Review what Bazarr downloads

Every subtitle Bazarr 1.6.2 or later downloads waits on the [New Subtitles](../../manual/media-table/new-subtitles.md) page, which a count in the top bar opens, and raises a message on every open Tabularr page. With the connection, its row shows the provider and the score under *From Bazarr*, and the line's tooltip says what the subtitle matched, such as the episode and the release group. Tabularr reads them from Bazarr's history a moment after the download and keeps them, so the row still shows them while Bazarr is down. Any Bazarr trigger brings the subtitle there as soon as Bazarr calls, whatever task the trigger runs. A trigger whose task changes the subtitle, such as {task:4b48ea81}, changes it before you review it, so choose another task when you want to judge the cleaning yourself.

When Bazarr synced the subtitle with the video's sound after the download, a second line reads "Synced by Bazarr", and pointing at it shows what the sync moved, such as "Bazarr moved it 1.3 seconds later".

A subtitle you delete in Tabularr alone stays wanted in Bazarr, so Bazarr may download the same subtitle again at its next search. *Delete and Blacklist* on the subtitle's row has Bazarr delete it, keep it on Bazarr's blacklist, and search for another one, which arrives on the page when Bazarr downloads it. *Ask Bazarr to Sync* has Bazarr line the subtitle up with the video's sound, and the row then says what the sync moved, with *Compare* to see each line before and after. [Asking Bazarr about a subtitle](../../manual/media-table/new-subtitles.md#asking-bazarr-about-a-subtitle) has the details.

Tabularr also checks each subtitle Bazarr downloads against the audio of its video while {setting:speech_sync.bazarr_check} is on, which it is unless you turn it off, and the row's alert says what it found. Turn on {setting:speech_sync.bazarr_write} to have Tabularr sync such a subtitle to the audio when the check lines it up clearly, before anyone looks at it.

Bazarr sends Tabularr no call after someone uploads a subtitle in Bazarr, so an uploaded subtitle reaches *New Subtitles* through the next scan, as one found by a scan. Its row still says "Uploaded in Bazarr" and offers *Ask Bazarr to Sync*, but shows *Delete and Blacklist* turned off, because a blacklist keeps nothing from coming back that came from no provider.

While Bazarr is unavailable, because it does not answer or refuses its API key, the *Health* list says so, and that *New Subtitles* gets no provider or score for a new subtitle and its requests to Bazarr fail until Bazarr is available again. Tabularr reads the provider and the score of those subtitles once Bazarr is back.

## When Bazarr runs in a container

Bazarr in a container often names a subtitle as `/tv/Show/Season 1/Episode.en.srt` where this machine sees `/media/Series/Show/Season 1/Episode.en.srt`. Give the trigger's token a path mapping from `/tv` to `/media/Series` when you create it in the wizard, or the task finds no file and the request is rejected. Give the Bazarr connection the same path mapping, so its history matches your files. A trigger that Tabularr sets in Bazarr gets a token with the connection's path mappings.

Bazarr in a container also calls Tabularr from inside that container, so `localhost` in the trigger's URL fails. [Check the address in the URL](triggers-from-sonarr-and-radarr.md#check-the-address-in-the-url) gives the address to use.

---

## Check that it works

Bazarr's *Test Connection* button checks the token and runs nothing. Tabularr answers that the test passed when the token may fire at least one trigger, and each such trigger's *Activity* lists a *Test* request. Save Bazarr's settings before you choose *Test Connection*, because the test reads the saved values.

After Bazarr's next download, the trigger's *Activity* on {page:Settings.Triggers} lists the request as *Accepted*, with a link to the task's run beside it.
