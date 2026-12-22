---
title: Ask the Subtitle Manager
description: Ask the Subtitle Manager sends Bazarr what you asked on the New Subtitles page, Delete and Blacklist or Ask Bazarr to Sync, and says on each row how it ended.
order: 31
covers:
  - task:86b07fbf
  - src/Tasks/System/AskSubtitleManagerSystemTask.php
  - src/MediaProcessing/Subtitles/Downloads/SubtitleManagerRequestRunner.php
  - src/Web/Services/NewSubtitleRequests.php
help:
  - task:86b07fbf
---

## When to use it

It is the task behind *Delete and Blacklist* and *Ask Bazarr to Sync* on the [New Subtitles](../media-table/new-subtitles.md) page and in the strip that *Review* opens across *Edit Subtitles*. Bazarr 1.5 searches for the next subtitle inside the request that blacklists one, and a sync takes about a minute, so the page hands both to this task and answers at once, and the row says that it waits for Bazarr until the task ends.

## What it does

*Delete and Blacklist* has Bazarr delete the subtitle file, keep the subtitle on its blacklist so it is never downloaded again, and search for another subtitle for the video. The row leaves the page once Bazarr deleted the file, and the subtitle Bazarr finds next arrives on the page as any download does.

*Ask Bazarr to Sync* has Bazarr line the subtitle up with the sound of its video, as Bazarr's own sync does after a download when that is turned on. Bazarr sends Tabularr no call when a sync ends, so Tabularr keeps the subtitle as it was, waits for the sync, and compares the two itself. The row then says what the sync moved, such as "Bazarr's sync moved it 1.3 seconds later", and its *Compare* button shows every line before and after. The subtitle keeps the state it had, so one that waited still waits.

## How it works

<!-- task:summary 86b07fbf -->

1. The page writes one request for each row you asked about, which says that it waits, and starts the task with those requests.
2. The task sends them to Bazarr one after another, from the worker, so the page never waits for Bazarr.
3. A blacklist request Bazarr refuses is asked once more 15 seconds later, because Bazarr refuses a subtitle it has not indexed yet, which it does in the seconds after a download. It is not asked again when another subtitle took the file's name in the meantime, because Bazarr 1.5 can save the next subtitle it finds under the same name before it answers, and a second request would delete that one too. The request is then done, and the *New Subtitles* page lists the new subtitle in place of the old one.
4. A sync is followed every 5 seconds for at most 15 minutes, from Bazarr's history and its list of running jobs.
5. When Bazarr does not answer or refuses the API key, the requests after it are not sent, and the run's message names Bazarr first, with why. A Bazarr that the connection monitor already found unavailable is sent nothing, and the toast and each row's tooltip say since when, such as "The request about the English subtitle file ending in .en.srt of Copper Valley (2019), Season 2, Episode 3 was not sent, because Lab Bazarr has been unavailable since 2026-12-10 07:02:02. Check Lab Bazarr on the Connections page of Settings, and try again once it is available."
6. Each request ends done or failed, and every open page hears of it at once. A done sync says on its row what it moved. A failed request raises a red toast that names the subtitle and says why, such as "Lab Bazarr did not delete and blacklist the English subtitle file ending in .en.hi.srt of Copper Valley (2019), Season 2, Episode 3. Lab Bazarr did not answer at 192.168.1.20:6767; nothing is accepting connections there.", so two failures at once are told apart. Its row shows the alert *Not blacklisted* or *Not synced*, whose tooltip says why in the same words without the subtitle's name. When Bazarr says why it did not, the toast says it in plain words, such as "Lab Bazarr did not delete and blacklist the English subtitle file ending in .en.hi.srt of Copper Valley (2019), Season 2, Episode 3. Lab Bazarr answered that it cannot find the subtitle file or is not allowed to change it." The request Tabularr sent, and Bazarr's full answer, are in the warning on {page:Settings.Events}.
7. When the run ends, the line above the list on {page:NewSubtitles}, which said "Tabularr is asking Lab Bazarr to delete and blacklist 1 subtitle and to search for another." when you clicked, says what happened instead. When you asked about one subtitle and Bazarr could not do it, the line goes away, because the toast already says why.
8. A request Bazarr declined with its own reason, such as a subtitle its history no longer lists or a sync that changed nothing, makes the run complete with a warning on {page:Settings.Events}, because the row already says why. The run fails, and the *Health* list on {page:Settings.Status} says so, only when no request ended as asked and one failed for another reason, such as Bazarr not answering.

<!-- fold Why does a sync keep the subtitle as it was? -->
Bazarr writes the synced subtitle over the file and keeps no copy. Tabularr keeps the subtitle as it was before the sync in its own records for 30 days, so *Compare* can show both, and so you can see what changed before you mark the subtitle as checked.
<!-- /fold -->

### Undo

There is no undo. A subtitle Bazarr blacklisted stays on Bazarr's blacklist until you remove it from the blacklist in Bazarr, and a synced subtitle stays synced, though *Basic Sync* in *Edit Subtitles* can move it back by the amount the row names.

## What it needs

<!-- task:needs 86b07fbf -->

A Bazarr connection on {page:Settings.Connections} that is turned on, and a subtitle file that waits on the *New Subtitles* page and that Bazarr's trigger listed or Bazarr's history holds. Start it with *Delete and Blacklist* or *Ask Bazarr to Sync* on the page. *Run Task* does not offer it.

Both requests have Bazarr change a file in your library, so {setting:library_read_only} on {page:Settings.General} must be *Read and Write*, and the subtitle's library must not be read only. A request asked before that changed is not sent, and its row says why.

## Options

<!-- task:options 86b07fbf -->

### Requests

The requests of the *New Subtitles* page to send, by their numbers, which *Delete and Blacklist* and *Ask Bazarr to Sync* fill in.

## What it skips

<!-- task:skips 86b07fbf -->

It sends nothing for a subtitle file that is no longer at its path, or that Bazarr's history does not list, and the row says so. It sends no *Delete and Blacklist* for a subtitle someone uploaded in Bazarr, which came from no provider, so the page does not offer it there. A forced subtitle is not offered *Ask Bazarr to Sync*, because it holds a few lines that a sync with the whole sound of the video can pull out of place.

## What overrides it

<!-- task:overrides 86b07fbf -->

Nothing overrides it. A dry run sends nothing.

## Pitfalls and quirks

### A canceled run ends every request it had not finished

A cancel stops the wait for a sync, and every request the run had not sent yet ends as failed, so no row waits for an answer that never comes. Bazarr may still finish a sync it had started, and the next scan then reads the subtitle.

### Bazarr's sync can find nothing to move

When ffsubsync cannot read the video's sound, or finds that the subtitle already lines up, Bazarr leaves the file as it was, and the row says that the sync changed nothing. Bazarr's own log says why.

## Examples

| You press | The row while it waits | The row when it ends |
|---|---|---|
| *Delete and Blacklist*, and confirm | "Waiting for Lab Bazarr to delete and blacklist this subtitle and to search for another." | The row leaves the page, and the next subtitle Bazarr downloads arrives |
| *Ask Bazarr to Sync* | "Waiting for Lab Bazarr to sync this subtitle with the sound of its video." | "Bazarr's sync moved it 1.3 seconds later.", with *Compare* |
| *Ask Bazarr to Sync* on a video whose sound ffsubsync cannot read | The same | "Bazarr's sync ended without changing the subtitle." and the reason |
