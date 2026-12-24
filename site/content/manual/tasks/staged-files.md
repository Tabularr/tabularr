---
title: Staged Files
description: Staged Files lists the new files a task holds for you to check before they replace the originals. Play each one, see what changed, and Accept or Reject it.
order: 4
where:
  - Staged Files
covers:
  - src/Web/Views/pages/staged/index.php
  - src/Web/Views/partials/staged-files-content.php
  - src/Web/Views/partials/staged-changes.php
  - src/Web/Views/partials/topbar-alerts.php
  - web/assets/js/app/staged-files.js
  - src/Web/Controllers/StagedFilesController.php
  - src/Web/Controllers/StagedFilesPageController.php
  - src/Tasks/Staging
  - src/Tasks/User/Manage/AcceptStagedOutput.php
  - src/Tasks/Staging/StagedOutputReturner.php
  - src/Tasks/Execution/Models/MasterOptions.php
  - src/Config/Cli/FinishedOutput.php
  - src/Tasks/Execution/StagedRerun.php
  - src/Tasks/Execution/ItemsAdjustment.php
  - web/assets/js/app/choose-items.js
  - page:Staged
  - page:Tasks
  - page:Settings.Tasks
  - page:Settings.Status
  - setting:tasks.default_finished_output
  - setting:tasks.staged.size_warning_gb
  - setting:library_read_only
  - task:484d8c6c
  - task:0dd0c39e
  - task:5819ec84
help:
  - page:Staged
  - dialog:choose-items#adjust-a-tasks-output
buttons:
  - Changes
  - Outputs
---

## What it is for

A task that converts or edits a file writes a whole new file first. Then it either puts the new file in the original's place right away, or leaves it beside the original and asks you. {page:Staged} lists the ones waiting for an answer. Until you answer, your original stays where it is, and it is still the file your media server plays. A change of only the languages, titles, or flags of an MKV file's tracks, as {task:c89a360c} and {task:247a092a} make, is the exception: it is written into the file's header where the file stands, so it never waits here.

Use it the first time you run a task, or whenever you want to see a task's result before it goes live. Play the new file, look at what changed, then choose *Accept* or *Reject*.

<!-- fold What happens if I do nothing? -->
Nothing. The new file waits as long as you leave it, and the original stays in use. It only takes up disk space, about as much as the original.
<!-- /fold -->

## Hold a task's output

1. Open [Run Task](run-task.md) and choose a task that changes files.
2. On *Run Options*, set *Finished Output* to *Always Wait*.
3. Choose *Run*. Each new file shows up here once it passes its checks.

*Finished Output* applies to one run, and has three values:

| Value | What happens to a new file that passes its checks |
|---|---|
| *Install* | It takes the original's place at once |
| *Always Wait* | It waits here until you accept or reject it |
| *Wait When Unsure* | It takes the original's place, unless the task is unsure of it by the task's own measure, and then it waits here with a sentence that says why |

These tasks have a measure of their own:

- {task:0dd0c39e}: a split waits when a cut is at a nearly black screen, at a scene change during a silence, or where no break was found, or lies far from where it was expected, as [its page](../manage-tasks/split-multi-episode-files.md#when-a-split-is-unsure) says.
- {task:5819ec84}: a join waits when one part is a fifth of the longest part or shorter, because such a part may be a sample or an extra.
- {task:0add3a7e}: a fixed file waits when only one of mkvmerge and MediaInfo reads the delay of an audio track.
- {task:e40c0c9c}: a new MP4 waits when it leaves out a subtitle it cannot hold, or keeps the words of an ASS or SSA subtitle without its styling.
- {task:ee4009d0} and {task:a0c5135a}: a file with a new track waits when no audio track is marked *Default* and more than one track could have been the main one, because the first is then only a guess.
- {task:4b48ea81} and {task:d306d14d}, and {task:dca621c0} and {task:2b024fe0} with *Subtitle Cleaning* on: a cleaned or fixed subtitle or video waits when the cleaner removed a cue whose score is exactly the *Removal Score Threshold*.
- {task:e4fe9391} and {task:b3fc5052}: a sync *Against the Audio* waits when its match is weak, which the *Sync to Audio* step calls *Fairly sure*.
- {task:56e572fc}: a converted file waits when the enhancement layer the conversion drops is a full one.
- {task:8b800b18}: a file waits when it had a profile 7 enhancement layer, which the removal drops.

Every other task installs every new file under *Wait When Unsure*.

{setting:tasks.default_finished_output}, in *Safety* on {page:Settings.General} and in the *Safety* step of *Setup*, sets the value for every task. It starts at *Automatic*, which is *Install* in *Run Options*, because a new file that waits here takes its disk space a second time until you accept it, and a scheduled run whose files wait installs nothing until you come back. A few tasks have a value of their own, and the stricter of that value and the setting holds: {task:0dd0c39e} and {task:5819ec84} start at *Always Wait* whatever the setting says, and {task:0add3a7e}, {task:56e572fc}, and {task:8b800b18} start at *Wait When Unsure*, or at *Always Wait* when the setting is. So with the setting at *Always Wait*, every new version waits. The tasks that read image-based subtitles keep every new file here whatever anyone chooses, because Tesseract misreads some cues. A value you choose for one run or in a preset wins over the setting.

The option only shows on tasks that write a new file over the original, such as a conversion, a remux, or a track edit. Edits that change only the titles, languages, or flags of an MKV are written into the file right away. *File History* can restore the old ones. A [dry run](../../guides/tasks/dry-runs.md) writes nothing, so it stages nothing.

While a new file waits, the things that normally follow a change are held back:

- Sonarr, Radarr, and your media servers are not asked to rescan.
- The task doesn't count the file as processed yet, and a later run of the same task skips the file with "Output is waiting in Staged Files". When another program, such as Sonarr upgrading the file, changed the original after its new file was staged, the waiting file can no longer be accepted, so a later run of the same task works the changed file and its new output takes the place of the old one here, which goes to the trash, as *Run Again with Other Options* does.
- Every other task that changes files skips the original too, and says whose new file waits, such as "The output of Add Stereo AAC Track is waiting in Staged Files, so accept or reject it first". A change to the original would leave the waiting file with nothing to replace, so accept or reject it first. The run says how many files it skipped for that reason and whose outputs they wait for, in its task monitor and on the [Task Dashboard](task-dashboard.md), such as "Skipped 3 files, because outputs of Convert to MKV were waiting in Staged Files". A restore from [File History](file-history.md) or from {page:Settings.Trash} that would replace the original refuses for the same reason and changes nothing.

A task can also hold back a new file for a look whatever *Finished Output* says, such as a split whose subtitle file cannot be cut at the parts. That file is marked *Needs a look*, and the task's reason stands under its file name, or in the tooltip of *Needs a look* when the task gives every file the same reason.

A split that {task:0dd0c39e} installs straight away records itself here first, and so does a join that {task:5819ec84} installs straight away. The row goes once the output is in the folder. When the run stops partway, the row stays and says that the run stopped while it put the output in place, so *Accept* can put the rest in place, and *Reject* puts back everything the run moved, so the folder holds the original and its files as it did before, each with the modified time it had. While that run is still working, the row is marked *Installing* and stands above the first page of the list under *Being installed now*, with the other files under *Waiting for approval*, and neither *Accept* nor *Reject* touches it. It waits for nobody, so nothing that counts waiting files counts it: the *Staged* button, the totals at the top of the page, the chips, the *All Runs* menu, the number of files under the list, and the count under the run on the [Task Dashboard](task-dashboard.md). Once the run has ended, whether it finished, failed, was stopped, or ended with a restart of Tabularr, every open page counts the row, shows its reason, and turns its buttons on. A run that replaces a split or a join waiting here records nothing, because the waiting row stays until the new output is in the folder.

## The page

*Staged* in the top bar opens {page:Staged} and shows how many files are waiting. While nothing is waiting, it shows only its icon, and its tooltip says “Staged Files, none waiting.” In a window too narrow for the top bar, it folds into the button with three dots, whose menu lists {page:Staged} with the number of files waiting or *None waiting*. A run's [task monitor](task-monitor.md) lists its staged files on the *Staged* tab, and *View Staged Files* in its footer opens this page on that run. So does the link under the run's results on the [Task Dashboard](task-dashboard.md).

![Staged Files with the outputs of five tasks waiting](shot:staged "Each original with its new file, their sizes, and what the task changed.")

The top of the page adds up what is waiting: the number of files, the size of the originals and of the new files, and the difference. The chips under it show one task's files, or the ones that need a look. *All Runs* narrows the list to one run, the search box finds a file by name, and the column headings sort the list. The chips, *All Runs*, and the search box stay pinned under the top bar while you scroll down the list, so you can change them from anywhere on the page.

The page keeps up with a run while you work on it. A file a run stages appears as a new row, the totals, the chips, and the *Staged* button count it at once, and a file accepted or rejected somewhere else leaves the list. Every other row stays as you left it, so the open *Outputs* or *Changes* panel stays open, a new file you are playing keeps playing, and an open *All Runs* menu stays open. When the row you are on with the keyboard leaves, or you press its *Accept*, the focus moves to the same button on the next row, so you can work down the list with the keyboard alone.

Each row starts with the file name of the original. Under it stand the task, its run, and what the task changed, such as "2 parts", and the run's number shows only the files of that run. *Needs a look* marks a file the task was unsure of, and its reason stands on a line of its own below, such as "The cut at 12:06 can be inside an episode." A reason the task gives every file the same, such as that Tesseract can misread a cue, which the tasks that read image-based subtitles give, is the tooltip of *Needs a look* instead. Then come the size before and after, with the difference under it, when the file was staged, and the buttons. A file whose size changed by more than 1 percent also shows the new size as a percentage of the old one, with a bar. A row whose task only adds a file beside the original, such as an SRT file that {task:38fe7369} adds beside its video, shows the size it adds, such as +69.35 KB marked *Added*, because the original stays where it is.

One row is open at a time. *Outputs* or *Changes* on another row closes the panel that was open, and the row you pressed stays where it is on the screen, or moves up where the page is too near its top to scroll back that far. A line down the left side joins the open row to its panel, and a gap below the panel shows where it ends.

At the top, *Originals*, *Outputs*, and *Change* count only the rows whose *Accept* replaces a file, and *Added* counts the new files apart. Below the task, a row says what the [task monitor](task-monitor.md) says below the same file, such as that a split was cut at a chapter mark or at half of the file's length, so you can tell which split to check before you open it. When the drive that holds a new file does not answer, such as a network share that has gone to sleep, its size reads *Drive not answering* until the drive answers, and the row offers no player for it.

| Control | Does |
|---|---|
| *Outputs* | Lists the new files, so you can watch one before you decide. *Original* plays the original, also from [the trash](trash.md) when a split that stopped partway already sent it there, and each new file has its own button: *Output*, or for a split file one per part, named by its number, with *Last 10 s* on the first part to show whether it ends well at its cut. A later part starts at its cut, so its own button plays from there. Under each part are the subtitle files cut for it from the original's, each by its file name, or by its path from the part's folder when it is in the part's own folder in `Subs`, such as `Subs/Show S01E01/2_English.srt`. A subtitle file that cannot be cut at the parts, such as a MicroDVD file, goes to the trash with the original, and a sentence under the parts says so. A split whose original had no subtitle file lists only the parts. A new file plays as it would in the {page:MediaTable}: the *Subs* list offers the subtitles inside it and a subtitle file the task wrote beside it, and audio the browser cannot decode, such as DTS, is converted while it plays. The conversion stops when you close the player, *Accept*, or *Reject*. The copy button after a file's name copies the full path where the file waits now, in the hidden `.tmp` folder, and its tooltip names the path *Accept* installs it at. Under the new file is each subtitle track the run wrote into it, as every task that writes subtitle tracks into a video does, such as {task:b8e4abd5}, {task:2cb5ac23}, and {task:d306d14d}, by its number and title, such as "Subtitle 4, English (Converted from ASS)". *View* opens the text of the track as the run wrote it, and *Compare* opens it beside the text it was made from, beside it in the new file or at its own place in your video, which a track Tesseract read from an image-based subtitle does not have. *Edit* opens [Edit Subtitles](../media-table/edit-subtitles.md) at its *Edit* step with the track's cues as the run left them, and saving writes your cues into the new file with [Edit Subtitle Tracks in Staged Files](../subtitle-tasks/edit-subtitle-tracks-in-staged-files.md), so the row then holds the edited file, while your video stays as it is until you accept |
| *Changes* | Compares the new file with the original, showing *Only what differs from the original*: the container, the tracks removed, added, and changed, such as a video whose HDR format went from Dolby Vision profile 7 to 8.1, and the size. For a split file it also lists the parts, the subtitle files cut for them, and, under *Subtitles moved to the trash*, each subtitle file that cannot be cut and that no part gets, such as a MicroDVD file, and under *Files that go to the trash with the original*, its NFO file, thumbnail, and the other files named after it. A track re-encoded in the same language shows as one line, from the old format to the new. *Compare in Full* opens every track and field side by side, and a subtitle shows each cue the task changed, both as [Compare](file-history.md#compare-two-versions) in *File History* does |
| *Accept* | Installs the new file over its original, or beside it when the task adds a new file, such as an SRT file for a video. A row that holds both, such as the SRT files and the video without its image-based tracks that {task:e3d29fdc} stages, puts the SRT files beside the original first and then the new video in its place, so a file that cannot be placed stays here with its changes and the original keeps its tracks, and accepting the row again finishes it |
| *Reject* | Moves the new file to the trash, or deletes it when the trash can't take it, and keeps the original |

![The Changes panel of a staged file](shot:staged-changes "Changes lists only what differs from the original, here the container and the size.")

A right click on a row opens its *Outputs*, *Changes*, *Accept*, and *Reject* in a menu at the mouse. The menu ends with *Copy Full Path*, which copies the original's path, and *Copy Folder Path*, which copies the folder that holds it. The paths for your own computer and the keys that open the menu work as on [the Task Dashboard's menu](task-dashboard.md#the-right-click-menu).

Check rows to accept or reject many files at once, with the bar at the bottom.

## Media servers while a file waits

A file that waits here has a dot in front of its name and `.tabularr-part` at the end of it on the disk, such as `.Firefly - S01E01.3f9a1c2e.mkv.tabularr-part`, and gets its real name when you accept it. Plex, Jellyfin, Emby, Sonarr, Radarr, and Lidarr read no file whose name ends in `.tabularr-part`, so nobody starts a new file you have not looked at yet. Tabularr also puts an empty file named `.ignore` into the folder the file waits in, which keeps Emby out of that folder, and takes it away with the folder. {page:Staged} always shows the name the file will get.

A double click does not open such a file, because no program knows its ending. You can still open it in another program, such as a text editor or a player: copy its path with the copy button after its name, and paste it where that program opens a file.

<!-- fold Why do I not see the file in its folder? -->
A name that starts with a dot is hidden on Linux and on a Mac, and on a network share of most NAS devices and Linux servers. The folder `.tmp`, which the file waits in, is hidden in the same way. In the Finder of a Mac, press Command, Shift, and the period key to show hidden files. In File Explorer on Windows, choose "View", "Show", and then "Hidden items". Most file managers on Linux show them when you press Ctrl and H.
<!-- /fold -->

### Autoscan

A program such as [Autoscan](https://github.com/Cloudbox/autoscan) watches your library and asks Plex to scan the folder of every file that appears, so it also asks for a scan of the `.tmp` folder each time a task writes a file there. The scan finds nothing, but it keeps Autoscan and Plex busy. In tests that split 60 files, Autoscan asked Plex for 84 to 118 of these scans while the parts were made, and for none with the lines below. You can have Autoscan leave out the folders `.tmp` and `.trash`, and the hidden folder whose name ends with `.trading-names`, which files wait in for a moment while they trade names, with these lines under `inotify` in its `config.yml`, and then start it again:

```yaml
triggers:
  inotify:
    - priority: 0
      exclude:
        - '/\.(tmp|trash|[0-9a-f]{8}\.trading-names)(/|$)'
      paths:
        - path: /mnt/media
```

Keep your own `paths`, and add only the line `exclude:` and the line below it.

## Run a task again

*Run Again with Other Options*, in a row's *Outputs*, opens [Run Task](run-task.md) on the row's original with the options of the run that staged it, so you can change an option and run the task again without starting from its defaults. Check the rows of one task and choose *Run Again with Other Options* in the bar at the bottom to run the task again on all of them, with the options of the run that staged the newest of them. The bar offers it only while every checked row is of the same task.

The new run replaces each output that waits here only once it has a new output for the same file. Then the old output goes to the trash, and its run's row in the task monitor says "Replaced by the output of a later run". A run that fails, is stopped, or skips the file leaves the old output here as it was. A row of a split that stopped while it put its parts in place is the one exception: its original is put back from the trash before the new run starts, because the task reads the original.

## Adjust a task's output

A task that offers a way to adjust its output shows a button for it in a row's *Outputs*, before *Run Again with Other Options*, or in the row of the one file it opens. The button shows on an output staged after the task kept what the button opens on, and not while the row is being accepted or put in place.

| Button | Tasks | Does |
|---|---|---|
| *Adjust Cuts* | {task:0dd0c39e} | Opens a timeline of the original where you move, add, or remove the cuts and run the split again with them, as [its page](../manage-tasks/split-multi-episode-files.md#adjust-the-cuts) explains |
| *Keep Tracks* | {task:57ce6efd}, {task:8ee24614}, {task:3bb18fdb}, {task:5cf91dee} | Lists the tracks the task removed, each with the reason, and runs the task again keeping each track you check |
| *Choose New Tracks* | {task:ee4009d0}, {task:a0c5135a} | Lists a new track for each audio track the task could make one from, the ones it added checked, and runs the task again adding each new track you check. Keeping none is the original, which *Reject* keeps |
| *Choose Parts* | {task:5819ec84} | Lists the parts in the order they were joined, and runs the join again with the parts you check, in the order you set with the arrows. The first part stays first, because the joined file takes its place |
| *Trim at the Joins* | {task:5819ec84} | Opens a timeline of the joined file with a line at each join, where you mark a stretch to cut out, such as a recap that one part repeats, and runs the join again without it, as [its page](../manage-tasks/join-video-parts.md#trim-at-the-joins) explains |
| *Open in Edit Subtitles* | {task:d306d14d}, {task:4b48ea81}, {task:47b73511}, {task:dca621c0}, {task:2b024fe0}, {task:e4fe9391}, {task:b3fc5052} | Opens [Edit Subtitles](../media-table/edit-subtitles.md) on the original, on the task's own step with the options of the run, where you change an option or a cue's choice and apply it |
| *Edit Cues*, in the row of each SRT file | {task:38fe7369} | Opens [Edit Subtitles](../media-table/edit-subtitles.md) on the *Edit* step with that waiting SRT file chosen, where you correct the cues Tesseract misread. *Save* writes the corrections into the waiting file, which keeps waiting until you accept it |
| *Check Spelling*, in the row of each SRT file and each SRT track | {task:38fe7369}, {task:e3d29fdc}, {task:2cb5ac23}, {task:fe2ebb3f} | Opens [Edit Subtitles](../media-table/edit-subtitles.md#check-the-spelling) on the *Spelling* step with that waiting subtitle, where you read each line of the text under the image it was read from and correct it. *Save* writes the corrections into the output that waits |
| *Open in Edit Tracks* | {task:c89a360c} | Opens [Edit Tracks](../media-table/edit-tracks.md) on the original with the presets of the run and the edits the new file holds, where you change a track and apply it |

Each of them runs the task again and replaces the output that waits here as *Run Again with Other Options* does, so a run that fails, is stopped, or skips the file leaves it as it was. In *Keep Tracks*, *Choose New Tracks*, and *Choose Parts*, a track or a part whose box you change says what *Apply* does with it, such as *Kept when you apply*, in place of the task's reason, which comes back when you set the box back. *Keep Tracks*, *Choose New Tracks*, *Choose Parts*, and *Trim at the Joins* ask beside *Apply* whether the new output waits here or is installed at once, and *Open in Edit Subtitles* and *Open in Edit Tracks* keep the new output here. *Changes* on a row of a track removal lists each track the task removed with *Keep This Track*, which opens *Keep Tracks* with that track checked.

## Accept

*Accept* runs {task:484d8c6c}, which shows on the {page:Tasks} with its own task monitor. Until it finishes, the row is dimmed, its buttons are off, and the tooltip of its *Accept* says *Being accepted*.

It first checks that the original is still the file the task read, with the same size and modification time, and on a share whose file numbers do not last, such as a Windows share a Linux computer mounted without `serverino` or an sshfs or rclone mount, with the same first and last 64 KB. If the original changed after the new file was staged, the accept fails with "The original changed after its output was staged", and the original is left alone. To get a fresh one, reject the new file and run the task again. The task won't touch a file while its output is waiting here.

Otherwise the new file takes the original's place and the original goes to [the trash](trash.md), into the folder of the task that made the new file, as it would in a run of that task at *Install*. What the run held back happens now: the rescans, and the task's record of the file. For {task:48523bc2}, that record covers the new file too, so its next run passes over the new file as "Already processed by this task". If the install fails, for example because the trash is full or the folder can't be written to, the new file stays here and the original stays in place, so you can try again. A file split into parts is only installed when every part's name is free, and its parts are installed with the subtitle files cut for them, while the original's subtitle files, NFO file, thumbnail, and Jellyfin `.trickplay` folder go to the trash with the original. *Accept* looks for those files again, so one that arrived while the parts waited goes too. Parts joined into one file are only installed when no part has changed since the join, and the other parts go to the trash along with the first. A cover of {task:47b73511} is only installed when the file at its name is the one that was there when it was staged, or the name is still free, and otherwise the accept says whether a file took the name, the earlier cover is gone, or it changed.

*Accept* changes files, so it is refused while {setting:library_read_only} is *Read Only*.

## Reject

*Reject* asks once for all the files you chose. The new file moves to [the trash](trash.md), into the folder of the task that made it, and the original stays as it is. When the trash can't take the new file, because no trash folder is set, or the trash folder is missing, not answering, or can't be written to, the new file is deleted instead. The button and its question are red either way, because red marks every action that removes something, and the question says first whether the new files go to the trash or are deleted. When one would be deleted, the question says why, and when you chose files of both kinds, it says how many are deleted and how many go to the trash. If the trash folder goes away after the page is drawn, a *Reject* that would have moved the new file to the trash keeps it instead and says why.

With *Skip on Later Runs* checked, the task passes over that file on every later run. To let it process the file again:

1. Open the run that staged the file on the {page:Tasks}.
2. Find the file's row, which says "Rejected in Staged Files, and skipped on later runs".
3. Choose *Allow Again* on the row.

*Allow Again* stays on that row for as long as the task passes over the file, and a later run that passed over the file offers it on its *Skipped* tab too. Once you choose it in either place, or bring the file back with *Return to Staged Files*, the button leaves the row of the run that staged the file, and the row says only "Rejected in Staged Files", on every open page. When you reject the file again with *Skip on Later Runs*, the row says again that the task skips it. Under that line, the row names the change the task had staged, such as "Staged change: Split into 2 parts", without saying that it waits here, because it no longer does.

## Return to Staged Files

*Return to Staged Files* on a rejected file's row on {page:Settings.Trash} brings it back here, so you can accept it without running the task again. It runs {task:7a631241}, brings back every file of that output together, and undoes *Skip on Later Runs*.

The button is dimmed, with a tooltip saying why, in three cases.

- A file of that output has left the trash, because a partial output cannot be accepted.
- Another output of that task and file is waiting here. Accept or reject that one first.
- The original has changed since the output was made, so the output belongs to a version that is gone.

---

## Space and history

A waiting file takes as much room as the file it would replace. {setting:tasks.staged.size_warning_gb} raises a warning on {page:Settings.Status} and in the top bar once the waiting files pass that size. It starts at 0, which turns the warning off.

A run with files still waiting keeps its record and file list whatever the retention settings say, and *Delete* on the {page:Tasks} skips it, until every one of its files is accepted or rejected. A run is also kept while a file you rejected can still come back, until that copy leaves the trash.
