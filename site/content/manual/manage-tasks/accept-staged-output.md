---
title: Accept Staged Output
description: Accept Staged Output installs the new files you accept in Staged Files, each over its original, and moves the original to the trash.
order: 15
covers:
  - task:484d8c6c
  - src/Tasks/User/Manage/AcceptStagedOutput.php
  - src/Tasks/Staging/StagedOutputInstaller.php
  - src/Tasks/Staging/StagedOutputDecisions.php
help:
  - task:484d8c6c
---

## When to use it

You never pick this task yourself. Pressing *Accept* on [Staged Files](../tasks/staged-files.md) starts it, once for all the rows you accepted together. It finishes the work the staging task held back.

## What it does

This task puts each new file you accepted in place of its original, as the staging run would have done straight away. [Staged Files](../tasks/staged-files.md) explains why a file waits there, and how to check it before you accept it.

## How it works

<!-- task:summary 484d8c6c -->

1. One run covers the accepted rows of one staging run, and uses that run's *Ask Connections to Rescan* choice.
2. For each row it checks that the output is still waiting. A row that was accepted or rejected elsewhere first is skipped.
3. It checks that the original is still the file the staging run read, with the same size and modified time. If the original changed, the row fails with "The original changed after its output was staged. Reject the output and run the task again.", and the original stays as it is.
4. It installs the new file in place of the original, and the original goes to [the trash](../tasks/trash.md), into the folder of the task that made the new file, such as `ConvertToMkv`. When the trash cannot take the original, such as a trash folder on a drive that became read-only, nothing is installed, the original stays, and the row fails with "The trash could not take a file that Accept moves there." The {page:Settings.Events} says why and what to do.

   A split and a join, which have several files, install this way:

   - A split installs its parts side by side with their subtitle files, and only when every part's name is free, and it moves the original's subtitle files and the other files named after it, such as its NFO file, its thumbnail, and the pictures of its Jellyfin `.trickplay` folder, to the trash with the original. The original's own folder in its `Subs` folder is removed once it holds nothing else, and so is the `Subs` folder when nothing is left in it. It looks for those other files again when you accept, so one that Sonarr or a media server wrote while the parts waited goes too. They go as they are when you accept, so an NFO file that Sonarr wrote again while the parts waited refuses nothing, and one that is gone by then is passed over. If the trash cannot take the original, the files named after it stay beside it.
   - A split whose original has a subtitle file, beside it or in its `Subs` folder, that the split did not cut, such as one downloaded while the parts waited, fails with "A subtitle file of the original was not cut with it." on its row on the *Tasks* page and "The subtitle file ... of the original was not cut with it, so no part would get it" in its file's details, and one whose subtitle file changed since fails with "A file that Accept moves changed after the output was staged." and "... changed after the file was split". Nothing has moved then: reject the output and run the task again, so the new subtitle is cut with the others.
   - A split whose run stopped while it put the parts in place, as [Split Multi-Episode Files](split-multi-episode-files.md#a-split-that-stopped-partway) describes, passes over each part already at its name and puts the rest in place, and when that run had already sent the original to the trash, it finishes the split from there, with the original in the trash.
   - A join moves every part to the trash, and installs only when no part has changed since.
   - The SRT files of {task:e3d29fdc} go beside the video first, and the video without its image-based tracks takes the original's place after them. An SRT file that cannot be placed stays waiting with any correction you made to it, the video keeps its image-based tracks, and accepting the row again places what is left.
   - The subtitle files that {task:22da6dcb} took into a new video go to the trash after the video is in place, unless its *Keep Embedded Subtitle Files* was on. A file that changed while the video waited stays beside it and the result names it, because the new video does not hold the change, and one that is gone by then is passed over.
   - A cover of {task:47b73511} goes beside its subtitle under its own name, and the cover an earlier run wrote there goes to the trash. With *Keep Original Subtitle* off, the subtitle goes to the trash too. It installs only when the file at the cover's name is the one that was there when the cover was staged, or the name is still free. Otherwise nothing moves, the run's row on the *Tasks* page says what happened, with "A file took a name the output goes to after the output was staged.", "A file that Accept moves is no longer there.", or "A file that Accept moves changed after the output was staged.", and the file's details in the run name the file, as in "A file took the name ... after the output was staged."
   - A join whose run stopped while it put the joined file in place, as [Join Video Parts](join-video-parts.md#a-join-that-stopped-partway) describes, makes the moves the run had left, wherever it stopped.

   No other task can change a part while the install runs.
5. It records the file as processed by the staging task, so *Skip Processed Files* passes over it on that task's next run, and marks the file as changed in the staging run's results. For {task:48523bc2}, the new file is recorded as processed too, as a run that installs it at once records it, so the next run of {task:48523bc2} reports it as "Already processed by this task" rather than remuxing it again.
6. The rescans the staging run held back happen now.

### Undo

The original is in [the trash](../tasks/trash.md), and the file's [File History](../tasks/file-history.md) shows the new version after it. *Restore* on the original's version puts it back and moves the new file to the trash.

## What it needs

<!-- task:needs 484d8c6c -->

The trash has to be able to take each original, and each original has to be as the staging run left it.

## Options

<!-- task:options 484d8c6c -->

The run has no options of its own. It takes the *Ask Connections to Rescan* choice of the run that staged the files, so if that run had it off, this one does too.

## What it skips

<!-- task:skips 484d8c6c -->

A skipped row that is still waiting stays in *Staged Files*, and the run goes on with the rest.

## What overrides it

<!-- task:overrides 484d8c6c -->

The check for a file in use follows {setting:tasks.default_check_file_use}. {setting:library_read_only} refuses *Accept* while the library is read only.

## Pitfalls and quirks

### A rename after staging stops the Accept

The run looks for each original at the path the staging run read. An original that Sonarr or you renamed or moved after its output was staged is not there, so nothing is installed, the result says that the original changed or was not found, and its row keeps waiting. Run the staging task again on the file to stage a fresh output, and reject the old row.

## Examples

Two rows of a {task:4c0462e8} run accepted together, after one original was edited in the meantime.

| Original | Result |
|---|---|
| `Columbo (1971) - S01E01 - Murder by the Book.avi` | Changed: the new `.mkv` is in place, and the `.avi` is in the trash |
| `Columbo (1971) - S01E02 - Death Lends a Hand.avi` | Failed: The original changed after its output was staged. Reject the output and run the task again. |
