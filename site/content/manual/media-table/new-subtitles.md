---
title: New subtitles
description: New Subtitles lists every subtitle nobody has marked as checked for sync with its video. Review it in Edit Subtitles, then mark it as checked or ignore it, so you always know which subtitles you have already checked.
order: 11
where:
  - New Subtitles
covers:
  - src/Web/Views/pages/new-subtitles/index.php
  - src/Web/Views/partials/new-subtitles-content.php
  - src/Web/Views/partials/new-subtitles-row.php
  - src/Web/Views/partials/new-subtitles-marked.php
  - src/Web/Views/partials/new-subtitles-strip.php
  - src/Web/Views/partials/new-subtitles-bazarr-note.php
  - src/Web/Views/partials/settings/scanning/section-new-subtitles.php
  - src/Web/Controllers/NewSubtitlesController.php
  - src/Web/Services/NewSubtitlesPage.php
  - src/Web/Services/NewSubtitleRows.php
  - src/Web/Services/NewSubtitleStrip.php
  - src/Web/Presenters/NewSubtitleRowText.php
  - src/Web/Presenters/NewSubtitleAlerts.php
  - src/MediaProcessing/Subtitles/Facts/SubtitleComparison.php
  - src/MediaProcessing/Subtitles/Facts/SubtitleComparisonService.php
  - src/MediaProcessing/Subtitles/Facts/SubtitleTextLanguage.php
  - src/Web/Services/NewSubtitleTrashWarning.php
  - src/MediaProcessing/Subtitles/Timing/SubtitleTimingComparison.php
  - src/Web/Presenters/NewSubtitlesQuery.php
  - src/MediaProcessing/Subtitles/Checks/NewSubtitleAlertKind.php
  - src/MediaProcessing/Subtitles/Checks/NewSubtitleFilter.php
  - web/assets/js/app/new-subtitles.js
  - web/assets/js/app/subtitle-arrival-toast.js
  - src/MediaProcessing/Subtitles/Checks/SubtitleChecks.php
  - src/MediaProcessing/Subtitles/Checks/NewSubtitlesNotifier.php
  - src/MediaProcessing/Subtitles/Checks/BazarrArrivalSentence.php
  - src/Web/Presenters/NewSubtitleDownload.php
  - src/Web/Presenters/NewSubtitlePageRow.php
  - src/Web/Services/NewSubtitleRequests.php
  - src/Web/Services/Files/SubtitleCompareReader.php
  - src/Tasks/SubtitleChecks/TaskSubtitleTiming.php
  - src/Tasks/SubtitleChecks/TaskSubtitleCheckFollower.php
  - page:NewSubtitles
  - setting:new_subtitles.enabled
  - setting:new_subtitles.languages
  - setting:new_subtitles.list_no_language
  - setting:new_subtitles.list_embedded
  - setting:new_subtitles.list_existing
help:
  - page:NewSubtitles
  - subject:new-subtitle-waits-again#when-a-checked-subtitle-waits-again
---

## What the page is for

A subtitle can be out of sync with its video, so that each line shows up a little early or a little late. Watching a few minutes of the video with the subtitle tells you whether it is in sync. {page:NewSubtitles} remembers which subtitles you have already checked that way, so you never have to check one twice, and you don't have to embed a subtitle in its video just to remember that you checked it.

The page is for the subtitles that arrive from outside Tabularr: one Bazarr downloaded, one you or another program put beside a video, and one you uploaded. What Tabularr itself writes or changes never joins it, such as the subtitles of the parts of a split, an extracted or converted subtitle, or a track that a task added to a video. You check that work in [Staged Files](../tasks/staged-files.md) before you accept it, or in *Edit Subtitles*.

<!-- fold What is a subtitle file? -->
A subtitle file holds the lines of a video's dialogue with the time each line shows up, such as `Show - S01E01.en.srt` beside `Show - S01E01.mkv`. A video can also carry subtitles inside it as tracks. Sonarr, Radarr, and Bazarr name a subtitle file after its video, with its language before the extension.
<!-- /fold -->

*Subtitles* in the top bar, beside *Matches*, opens the page and counts the subtitles that wait for a check. The count changes as soon as a subtitle arrives or you check one, in every open window, and while no subtitle waits the link shows only its icon. When the window is too narrow for the top bar, the link folds into the button with three dots, whose menu lists {page:NewSubtitles} with its count or *None waiting*. While {setting:new_subtitles.enabled} is off, neither the bar nor the menu shows the page.

## Which subtitles are listed

*New Subtitles Settings* on the page opens the *New Subtitles* section of {page:Settings.Scanning}, which decides what reaches the page: whether new subtitles are listed at all, in which languages, whether a subtitle with no language is listed, and whether the subtitle tracks inside the videos are listed too. [New Subtitles](../settings/scanning.md#new-subtitles) describes each setting and its default. A setting you change leaves the rows and checks the page already has: a language you take out hides its subtitles, and putting it back shows them again with their checks, and turning {setting:new_subtitles.list_embedded} off stops listing new tracks while the tracks the page already lists keep their rows.

A subtitle file's language is the language its name gives before the extension. The name can carry labels after the language, such as `forced`, `sdh`, `hi`, `cc`, `default`, `commentary`, `full`, `signs`, or `songs`, and Tabularr reads the language behind them, so `Movie (2019).en.commentary.srt` is English. *Edit Subtitles* and every subtitle task read the language of a name the same way. A VobSub file, an `.idx` with its `.sub`, can hold several languages. Such a file goes by the languages it holds, whatever its name says: its row names each of them, and the page lists and finds it by any of them. *Checked* covers the whole file.

The tracks of a video are listed once MediaInfo has read the video. When the read fails, such as for a file that is still being copied, a later scan reads the video again and lists its tracks then. It reads only the videos whose MediaInfo is still missing, so it does not read again anything an earlier scan filled in.

## An existing library

The page starts with only the subtitles that arrive after the feature was enabled, so it does not open with every subtitle a library already holds. A library's first scan lists none of its subtitles either. *List Existing Subtitles* under {setting:new_subtitles.list_existing} adds the subtitles that the library you choose already holds under *Waiting*, as [New Subtitles](../settings/scanning.md#new-subtitles) describes. Choosing it again adds only the subtitles that arrived since.

## Finding a subtitle

The page groups its subtitles by title, and a show's subtitles by season, in the order of the titles' names, unless you choose another order with *Sort*, and then of the episodes. Each group's heading names its title and then its season, or says *Movie* for a movie. A heading that says *Episode not matched* holds the subtitles of a show whose video Tabularr has not linked to an episode yet, as when Bazarr reports a subtitle before a library scan has found its video. Tabularr then starts a library scan of the show's folder by itself, which links the video, and the subtitle moves under its season when that scan ends. The bar above the list narrows what it shows:

| Control | Shows |
|---|---|
| *Show* | All subtitles, only the subtitles of movies, or only the subtitles of shows |
| *Origin* | All subtitles, only the subtitle files, or only the subtitle tracks inside the videos. It appears while {setting:new_subtitles.list_embedded} is on |
| *Language* | The subtitles of the languages you choose. It appears while the page can list more than one language, which it does when {setting:new_subtitles.languages} holds more than one language, or one language with {setting:new_subtitles.list_no_language} on. While that setting is on, *No language* is the first button, so the subtitles whose names give no language are always in the same place. The *More Languages in This List* menu holds the languages that don't fit beside the buttons |
| *Alerts* | The subtitles that show one kind of alert, which you choose from its menu. The menu lists *All* first, with the number of subtitles the other filters show, and then every kind of alert with how many of those subtitles show it, so a kind no subtitle shows stays in the menu with 0 in a muted color. The counts come a moment after the list, because the menu counts them once the list is on screen, and the menu counts them again each time you open it, so they follow the subtitles that arrived or that you checked since. While you have chosen a kind, the button shows its name. [Grouping subtitles by their alerts](#grouping-subtitles-by-their-alerts) lists the kinds |
| The search box | The subtitles whose title or file path holds what you type |
| *Status* | *Waiting*, the subtitles nobody has checked, then *Checked* and *Ignored*, each with its count |

*Sort*, beside *Status*, chooses the order of the titles. *Title* lists them by their names. *Newest First* lists the title with the newest subtitle first, so what just arrived is at the top. It goes by the time each row shows, which is when the subtitle arrived, or under *Checked* and *Ignored* when you checked or ignored it. The subtitles of one title stay together in either order.

The filters and the search box stay pinned under the top bar while you scroll down the list, so you can change them from anywhere on the page. The list shows 25 subtitles a page, and the menu of subtitles per page, beside the page numbers under the list, shows 50 or 100 instead, which keeps your filters and goes back to the first page. The page remembers your choices of *Show*, *Origin*, *Language*, and *Sort* the next time you open it, but not your choice of *Alerts*, which is for the work at hand. The address in the browser holds every choice and the page size, so a bookmark opens the same list. An address that names some choices, such as a link to one kind of alert, keeps what it names, and the page fills in only the choices it leaves out from what it remembers.

The list follows what changes while it is open, whatever *Status* shows. When you check or ignore a subtitle in *Edit Subtitles* or in another window, its row on the page changes at once, in its place, even while you have checked boxes: a checked row is crossed out with the *Checked* label, and an ignored row is crossed out with the *Ignored* label and says "Ignored just now". Such a row leaves the list the next time the list is drawn again, as it would after a reload.

When a subtitle arrives, or a task marks or ignores one, the list is drawn again on the page you are reading, and the keyboard stays on the same row, or on the row that took its place when that row left the list. When one row changes, such as when Tabularr finishes reading its subtitle, the keyboard stays on the same button of that row, and so it does in the strip at the top of *Edit Subtitles*.

While you have checked a box, or just checked or ignored a row, the list waits, so your selection and the page stay as they are, and only the counts under *Status* follow. A line above the list then says how many subtitles arrived since the list was drawn, such as "3 more subtitles arrived after this list was drawn, and they wait for a check.", and its *Show Them* button draws the list again on the page you are reading and keeps the boxes you checked.

When the list has more than one page, the line says how many of the new subtitles land on the page you are reading and how many land on other pages, and it shows no *Show Them* button when none of them lands on your page. A checked row that the new subtitles push onto another page loses its check, and a line above the list then says how many selected subtitles moved off the page.

## Reading a row

The heading of each group names the movie, or the show and its season, so each row starts with what tells it apart from the other rows under that heading.

*Video* says which video the subtitle belongs to. An episode shows its number, such as S02E01, with its title under it, and a video of two episodes shows both numbers, such as S02E01-E02, with both titles. A movie shows its edition, such as Extended Cut, with its release under it, such as Bluray-1080p, or its release alone when it has no edition, so two videos of the same movie are told apart. When another video of the same movie shows the same edition and release, each one adds its release group after the release, such as WEBDL-1080p TURG, and when the group is the same too, each adds its video codec after the group, such as Bluray-1080p NCmt x264 and Bluray-1080p NCmt x265. The edition and the release are the ones Radarr holds for the file, or the ones Tabularr read from the file's name, and a video with neither shows its resolution, such as 1080p. A video that has none of these yet, such as one whose name holds no quality and whose MediaInfo has not been read, shows its file name, cut at the end to fit the column, with the whole name in its tooltip. When MediaInfo reads the video, the cell shows the resolution in place of the name without a reload.

*Subtitle* names the subtitle the way a player does, by its language with its flag, or by each language of a VobSub file that holds several, as in "English, French". Under the language, a subtitle file shows the end of its name after its video's name, such as `.en.sdh.srt`, which is what tells a player its language and flags, or its whole name when it does not start with its video's name. In a narrow window a long name is cut short rather than its language, and pointing at the name shows it whole. A name that says `.en` over a subtitle whose text reads as French is what the Reads as French alert is about. Point at the end of the name, or at the blank spot after it, and a copy button shows, which copies the file's full path. A subtitle track inside a video shows its track number before its language, and its own title under the language, or nothing under it when it has no title. Files and tracks read the same way, whether {setting:new_subtitles.list_embedded} is on or off.

*Flags* say whether the subtitle is forced, the video's default, for the hearing impaired, or a commentary, in the order *Edit Subtitles* shows them. A flag that is on is teal, except the forced flag, which is gold, and a flag that is off is a faint gray, so the flags that are on stand out. A subtitle file is the default only when its name says so with `default`, such as `Movie (2019).en.default.srt`, because Plex and Jellyfin read a file without it as not the default.

*Source* says how the subtitle arrived and how long ago, each on one line:

| The row says | The subtitle |
|---|---|
| From a scan | Was found by a library scan, such as one Sonarr or Radarr started by adding the file, or by a task that reached the file before a scan did |
| From Bazarr | Was downloaded by Bazarr, which told Tabularr through its trigger. With a Bazarr connection, a second line names the provider the subtitle came from and Bazarr's score for it |
| Uploaded | Was uploaded in *Edit Subtitles* or with {task:8dd9d4f9}, or was brought in with {task:70f261a3} |
| From a script | Was written by a [script task](../settings/script-tasks.md) of your own |
| Extracted, or From a task | Was listed by version 0.2.0-beta, which also listed what some tasks of Tabularr wrote. No subtitle is listed that way now, and an update took every one of them that nobody checked, and that Tabularr can tell was its own work, off the page |
| Already in the library | Was listed by *List Existing Subtitles* |
| Checked in *Edit Subtitles* | Was added to the page as checked by a timing change you saved in *Edit Subtitles*. A timing change leaves a subtitle waiting now, so only a subtitle the page listed that way earlier shows it |

*Alerts* says what Tabularr measured that asks for a look, each as a short label of at most three words whose tooltip holds the whole sentence, with its counts and an example. A row with many alerts wraps them onto more lines inside the column. A green check means the subtitle has no problems: every check ran and found nothing, the [check against the audio](#checking-against-the-audio) included, and its tooltip says what was measured. A subtitle the audio has not checked shows *Audio not checked* in its place.

Pressing an alert opens *Edit Subtitles* on the subtitle, already on the step that fixes what the alert found, and the alert's tooltip ends with the name of that step:

| Alert | Step it opens |
|---|---|
| *Ads found* | *Clean* |
| *Long lines* | *Fix*, with only *Wrap Long Lines* turned on |
| *Text errors* | *Fix*, with only the options that repair text errors turned on |
| Reads as French, French, no tag, or *No language tag* | *Label*, with the subtitle's language set to French |
| *May be forced* | *Label*, with the subtitle's role set to *Forced* |
| Stops at 79%, *Starts after video*, Ends 4 min 4 s late, Runs 1.4 s late, Speed 25 to 23.976, *Video changed* | *Basic Sync*, with the offset or the speed filled in when the alert names one |

An alert you can press is a button, with the corners of the buttons beside it and the color of its alert. An alert that no step fixes, such as *Not read yet*, *Timing check waiting*, *No cues*, *File replaced*, or *Lines missing* with its length, is a plain label with rounded ends, and pressing it does nothing, so *Review* opens *Edit Subtitles* on the subtitle as usual.

| Alert | Means |
|---|---|
| Stops at 79% | The last line ends at 79% of the video's length, well before the video does, which a subtitle for another release often does. A forced subtitle, or a track of signs and songs, shows only some lines, so it may end early and never raises this alert, and a subtitle with so few lines that it may be forced shows *May be forced* in its place |
| May be forced | Nothing marks the subtitle as forced, but it has so few spoken lines that it may be a forced subtitle, which shows only signs and the dialogue in another language. Tabularr compares the number of its lines with a subtitle track inside the video in its language, and when it has read no such track, with the length of the video. The tooltip says what it counted. Pressing it opens *Label* in *Edit Subtitles*, where you mark the subtitle as forced. Beside it, the row says nothing more about the subtitle's few lines, such as *Too few lines* |
| Lines missing 4 min | The subtitle has no lines for a minute or more in a part of the video where the subtitle track inside the video that it lines up with, in the same language, has many, so it may be missing the dialogue of that part. The label adds up those parts, and the tooltip names the longest of them with their times and the track. The part after the last line never counts, because the credits run there |
| Starts after video | The first line shows up after the video has ended |
| Runs 1.4 s late | A subtitle track inside the video starts its lines 1.4 seconds before this subtitle does, and the tooltip names that track, as [Comparing the timing with a track inside the video](#comparing-the-timing-with-a-track-inside-the-video) describes. Pressing it opens *Edit Subtitles* on *Basic Sync* with that offset filled in |
| Speed 25 to 23.976 | The lines drift steadily, as a subtitle made for a video of another frame rate does. Tabularr reads that from the video's length, or from a subtitle track inside the video, which the tooltip then names. Pressing it opens *Edit Subtitles* on *Basic Sync* with that speed, and any offset, filled in. When the video's length, the track, and the audio find the same speed, the row shows it once, and its tooltip names each check that found it |
| Ends 4 min 4 s late | The last line ends that long after the video does |
| French, no tag | The subtitle's name gives no language, and its text reads as French. It is a note in a plain color beside the green check, which says what language to give the subtitle and asks for no look, because a missing language is not a wrong one. A language whose name is too long for a label shows *No language tag*, and the tooltip names the language. A subtitle too short to tell and an image subtitle never show it |
| Reads as French | The subtitle's name says it is English, but its text reads as French. Tabularr reads the text with the same language detection, and the same certainty, as {task:1a61c5be}, so the page and the task always agree. A language whose name is too long for a label shows *Wrong language*, and the tooltip names the language. A subtitle too short to tell and an image subtitle never show it |
| Ads found | The subtitle holds advertisements, such as a subtitle site's address or a request to rate the subtitle, which *Clean* in *Edit Subtitles* removes, and *Fix* removes too with its *Subtitle Cleaning* and *Advertisements* on. The tooltip says how many, with one of them as an example. A credit for the people or the company that made the subtitle, such as a captioning company's line, is not an advertisement, so it raises no alert. The green check's tooltip, or this alert's, counts the credits apart, because *Clean* removes them and *Fix* keeps them unless *Remove Subtitle Credits* is on |
| Long lines | The subtitle holds cues with a line longer than the wrap length, which *Fix* in *Edit Subtitles* wraps when *Wrap Long Lines* is on. *Fix* leaves brackets, quotation marks, and music notes out of a line's length, so a line of 82 characters with two brackets is not long. The tooltip says how many, with one of them as an example. Tabularr checks this once when a subtitle file arrives, for SRT files |
| Text errors | The subtitle holds cues with a mistake that no correct subtitle holds, such as a character that a wrong encoding broke, an escape code such as `&amp;`, an italic tag that is never closed, or the number and timing line of another cue left inside a cue's text, such as `299 00:15: 00:15:14,145`. *Fix* in *Edit Subtitles* repairs them when *Repair Text Errors* and *Subtitle Cleaning* are on, and it removes such a timing line before it measures the line, so the cue is never wrapped or counted as a long line. The tooltip says how many, with one of them as an example. A subtitle from a disc or a streaming service raises it only when it holds such a mistake. A letter that OCR misread counts with the repairs of the language *Fix* repairs the subtitle by: the language its text reads as, or the language its file name says where the text is too short or too mixed to tell, when that is English, French, Swedish, or Spanish, such as a lone lowercase i that stands for I, `yOu` for `you`, or `Dont` for `Don't` in English and `lci` for `Ici` in French. A music note that a wrong encoding turned into a question mark, such as `?if it told that i love`, counts only in a subtitle whose text reads as English, and only when at least three lines of the subtitle start that way and it holds no music note. Tabularr checks this once when a subtitle file arrives, for SRT files |
| Not all checked | The cleaner and the checks for long lines and text errors have not run on the subtitle, and the tooltip says why: a track inside a video whose text Tabularr has not read yet, which it reads when it checks the track against the audio, a track whose text Tabularr failed to read, which *New Subtitles* reads again once 5 minutes have passed since the failure, a track whose text Tabularr could not get out of the video, a subtitle made of pictures, whose text none of them can read, or a WebVTT file, which the cleaner does not work on. It is muted and takes the place of the green check |
| Language unclear | Tabularr could not tell what language the text is in, because the text is too short, mixed, or close to another language, so it could not confirm the subtitle's tag. It is muted and takes the place of the green check |
| Language not checked | The subtitle's tag names a language whose text Tabularr cannot recognize, so it could not check the language. It is muted and takes the place of the green check |
| Blank subtitle | The subtitle has no visible text, only spaces or formatting, so it has no language to check. It is muted and takes the place of the green check. A subtitle with no cues at all says *No cues* instead |
| No cues | The subtitle holds no lines at all |
| Not read yet | Tabularr has not read the subtitle's lines yet, which it does in the background as [When the alerts are worked out](#when-the-alerts-are-worked-out) describes |
| Read failed | Tabularr could not read the subtitle track from its video, and the tooltip says when *New Subtitles* reads it again, which it does once 5 minutes have passed since the read failed |
| Cues unreadable | Tabularr could not read the subtitle's lines, and the tooltip says why |
| Video not measured | Tabularr does not know the video's length yet |
| "Video changed" or "File replaced" | A subtitle you checked waits again, and the tooltip says what happened, as [When a checked subtitle waits again](#when-a-checked-subtitle-waits-again) describes |

<!-- fold Why does a track inside a video say Not read yet? -->
For a subtitle track inside a video, MediaInfo reports how long the track runs from its first line to the end of its last line, but not where its first line starts. When that length is under half the video's, Tabularr reads the track's own lines before it says where they stop, because the first line may come late in the video. Reading a track means reading the whole video once, so the row says *Not read yet* while Tabularr reads it in the background, and it changes by itself when the reading is done. *Edit Subtitles* reads the same copy, so opening the track there afterwards is quick.

A read that fails, such as while the video cannot be opened, makes the row say *Read failed* in place of *Not read yet*, and *New Subtitles* reads the track again once 5 minutes have passed. Some videos are damaged in a way that keeps Tabularr from getting their subtitle tracks out. When it has tried twice, it stops reading the video again, and the row of such a track says what could not be checked in place of *Not read yet*. *Review* opens the track in *Edit Subtitles*, which tries once more.

A track says *Stops at* only when its lines really stop early and it should run the whole video. A forced track, or one whose title names signs, songs, or forced lines, shows only some lines, so its early end raises no alert, and the green check's tooltip says where it ends. A track that nothing marks as forced but whose lines are few says *May be forced* instead, because a forced subtitle often ends early.
<!-- /fold -->

## When the alerts are worked out

Tabularr works out a subtitle's alerts in the background as soon as the subtitle is listed, whatever listed it, with the system task [Read New Subtitles](/manual/system-tasks/read-new-subtitles). So when you open the page, its rows already show their alerts, and the *Alerts* filter finds every subtitle by them. The task reads ten subtitles at a time, the newest first, and an open page draws each row again with its alerts as soon as the task has read it. It never runs while a library scan runs, so it never slows one. On a server with little memory, such as 1 GB, it also waits while another task runs.

A row the task has not reached yet, such as one of the thousands that *List Existing Subtitles* lists at once, says *Not read yet* for a moment when you show it, because the page then reads it itself, as it reads five rows at a time. Such a row is under *Not Read* in the *Alerts* filter until it is read.

## Grouping subtitles by their alerts

The *Alerts* filter groups the subtitles by the kind of alert they show, so you can deal with all the subtitles of one kind at once. To delete every subtitle whose text reads as another language than its name says, choose *Reads as Another Language*, check *Select All Shown*, and press *Move to Trash*, which takes every subtitle of that kind on every page of the list.

| Kind | The subtitles that show |
|---|---|
| *Reads as Another Language* | Reads as French, or any other language than the one their name gives |
| *Ads Found* | *Ads found* |
| *Text Errors* | *Text errors* |
| *Long Lines* | *Long lines* |
| *Timing* | Stops at 79%, *Starts after video*, Ends 4 min 4 s late, Runs 1.4 s late, or Speed 25 to 23.976 |
| *Audio Sync* | Lines 2.7 s late, Lines in 3 parts, *No sync found*, or another alert of the [check against the audio](#checking-against-the-audio) |
| *Audio Not Checked* | *Audio not checked*, and every subtitle whose check against the audio is still running |
| *Not All Checked* | *Not all checked*, *Language unclear*, *Language not checked*, and *Blank subtitle* |
| *May Be Forced* | *May be forced* |
| *Lines Missing* | Lines missing 4 min, or any other length |
| *No Language Tag* | French, no tag, or another language, the note that gives a language to a subtitle whose name has none |
| *Video Changed* | *Video changed* or *File replaced* |
| *Not Read* | *Not read yet*, *Read failed*, *Timing check waiting*, *Timing check running*, *No cues*, *Cues unreadable*, or *Video not measured*, and every subtitle Tabularr has not read yet |
| *No Alerts* | The green check, which only a subtitle that every check found right shows |

The menu always lists every kind with the number of subtitles under it, and a kind with no subtitle shows 0 in a muted color, so a check such as *Reads as Another Language* is still there while no subtitle reads as another language. A subtitle with several alerts is under each of their kinds. The counts beside *Status*, the pages under the list, and *Select All Shown* follow the kind you chose, as they follow *Language*, and so does the list when a subtitle arrives or the background task reads one.

## Comparing the timing with a track inside the video
<!-- earlier name: comparing-the-timing-with-another-subtitle -->

Tabularr compares the timing of each subtitle on the page with a subtitle track inside its video, because a track that comes inside the video was usually made for that exact video. It never compares a subtitle with another subtitle file beside the video, because nothing says that the other file is any good.

Tabularr uses a track only once the [check against the audio](#checking-against-the-audio) found it in sync, because two subtitles that are off by the same amount line up with each other, and the comparison would then call this one right. While {setting:speech_sync.new_subtitles} is *For Every New Subtitle*, Tabularr asks for the check of a track it has not checked yet and passes that track over until the check is done. A track the check found off is never used, and neither is a commentary or an image track, such as the PGS subtitles of a Blu-ray, which has no text to compare.

When more than one track is in sync, Tabularr first tries the tracks whose lines it has already read, such as for *Edit Tracks* or for an earlier row. Reading the others means reading the whole video once, so the row then says *Timing check running* while Tabularr reads them in the background, and it changes by itself when the reading is done. Among the tracks, Tabularr prefers, in this order:

1. A track in the same language.
2. A track that is neither forced nor for the hearing impaired.
3. The track with the most lines.

A track with so few lines beside this subtitle that it may be a forced one counts only when this subtitle lines up with it, because it holds only signs and the dialogue in another language, so finding too few lines in common with it says nothing about this subtitle's timing.

A subtitle and a track in the same language are compared line by line: a line of the subtitle agrees when the same words start and end within half a second of the same words in the track. In different languages they are compared by when their lines start and stop, which still lines up, because both follow the same speech. Either way, Tabularr tries every offset up to ten minutes in each direction, and every speed that *Basic Sync* offers, and keeps the one that lines up the most lines. A subtitle that is more than ten minutes off gets no answer, so its row says nothing about the timing rather than name an offset or a speed that Tabularr can't be sure of. Lines that one of the two has and the other lacks, such as the credits or the hearing impaired descriptions, change nothing.

The row then says what it found in a short label, and the label's tooltip always names the track it compared with:

| The row says | Means |
|---|---|
| Runs 1.4 s late | Moving every line 1.4 seconds earlier lines most of them up with the track. Pressing it opens *Basic Sync* with that offset filled in, so you can watch the result on the video before you apply it |
| Speed 25 to 23.976 | Only a change of speed, and sometimes an offset too, lines the two up. Pressing it opens *Basic Sync* with both filled in |
| Lines up | The lines of the two start within a few tenths of a second of each other. It asks for no look, so it shows in the green check's tooltip, or, on a row with another alert such as "Ends 18 min late", in that alert's tooltip |
| Timing unclear | No single offset lines up enough lines to say how far apart the two are, which happens when they were made for different cuts of the video or split their lines differently |
| Too few lines | One of the two has fewer than 20 spoken lines, which is too few to tell |
| Timing check waiting | Tabularr has not compared the subtitle with the track yet |

*Timing unclear* and *Too few lines* are notes beside the green check rather than alerts, because they say nothing is known about the timing, not that something is wrong. They show only until Tabularr has checked the subtitle against the audio: once that check has run, whatever it found, the row says nothing of the comparison, in its notes or in any tooltip, because the audio has answered what the comparison left open. While {setting:speech_sync.new_subtitles} is *When Asked* and nobody has asked, or while the check waits, the note stays. A comparison that found an offset or a change of speed stays either way. A video with no track that Tabularr can use gives it nothing to compare with, so its row says nothing about this comparison, and the check of the subtitle against the audio decides. The row never says that a subtitle is in sync because it lines up with a track, because a subtitle can line up with it and still be meant for another release. A subtitle track inside a video is compared too, with another track of its video.

Tabularr keeps each answer until the video changes, until a check against the audio of one of the video's subtitles ends, or until the subtitle itself changes, even when another program rewrote it and no scan has seen it yet. In that last case, the row says *Not read yet* for a moment, and Tabularr reads the subtitle's new text before it shows the timing and the language again. When Tabularr could not read a subtitle, such as on a drive that did not answer, it keeps no answer and tries again later. When a check against the audio ends, an open page draws every row of that video again, because a track the check found in sync becomes the reference of the video's other subtitles, so a row of the same video may say *Timing unclear* or stop saying it without a reload.

## Checking against the audio

Tabularr also listens to the video, because most videos hold no subtitle track the timing check can use, and a track can be off too. It compares when people speak with when the subtitle's lines show, so it needs no speech recognition, and the row's alert then says what it found, such as Lines 2.7 s late. {setting:speech_sync.new_subtitles} chooses when this happens: *For Every New Subtitle* checks every new subtitle by itself, whatever brought it and whatever the timing check found, and *When Asked* waits for you. When Tabularr has kept the audio reading of the video for another of its subtitles, the check uses it and does not read the video again.

| Alert | What the check found |
|---|---|
| Lines 2.7 s late | The lines start 2.7 seconds after the speech. Lines 2.7 s early is the same the other way |
| Speed 25 to 23.976 | The subtitle was timed for a copy of the video at another frame rate |
| Lines drift 4.2 s | The lines drift up to 4.2 seconds off the speech by the end of the video |
| Lines in 3 parts | The video was cut differently, so the lines need moving in 3 parts, each by its own amount, as after an ad break |
| Scene not in video | The subtitle has lines of a scene the video lacks |
| No sync found | Tabularr found no place in the audio that lines the subtitle up clearly, or found one only in parts that cross one another, which it does not trust, so it moved no line. The tooltip says why, such as that the subtitle covers too little of the video, and that you can still move the lines yourself with *Basic Sync* |
| Too few lines | The subtitle has too few spoken lines to check |
| Only a dub | The video has no audio track in the film's original language |
| Audio not read | Tabularr has no audio to compare with, and the tooltip says why, such as that the video has no audio track, changed since the last library scan, or was not found |

*No sync found*, *Too few lines*, *Only a dub*, and *Audio not read* are drawn in lighter text, because they leave nothing to do, so they do not look like the *Sync to Audio* button beside a subtitle whose check found a change. Each still opens *Sync to Audio* when you click it.

A subtitle whose lines already start with the speech gets no alert, and the green check's tooltip says so. The check judges a subtitle by the lines that show alone, so a sign or a song shown beside the dialogue does not sway it, and it calls a subtitle in sync only when its lines start within a quarter of a second of the speech, so a subtitle half a second early or late gets an alert such as Lines 0.5 s late. *Sync to Audio* lines a subtitle up the same way, so it moves every subtitle with such an alert, and it leaves lines less than a quarter of a second early as they are, which the green check's tooltip says. A subtitle the audio has not checked shows *Audio not checked* in a muted color in place of the green check, and its tooltip says why, such as that the setting is *When Asked*. *Check Against Audio* beside it asks for the check. Any of the alerts above takes the green check away, because a check that found nothing it could be sure of confirmed nothing either, so you still look at the subtitle yourself. The alert of this check stands after the timing alerts, such as Stops at 79%, and before the others, such as *Lines missing*, and beside *May be forced* only an alert of a change shows, because *May be forced* already says that the subtitle has few lines.

- *Check Against Audio* on a row asks for a check of that subtitle, and the row says *Checking against the audio* until the check ends. While it waits, the row shows no green check and is not under *No Alerts*, because the check may still find that the lines need a sync.
- *Sync to Audio* on a row with an alert of this check opens the [Sync to Audio](edit-subtitles.md#sync-to-audio) step, which shows what the check found and writes it when you click *Sync*.
- *Always Check Against Audio* links to the setting on a row whose timing looks wrong while the setting is *Off* or *When Asked*.

A check reads the whole video file once, so Tabularr checks one video at a time, never during a library scan, and keeps what it read, the video's audio reading, for the number of days that {setting:speech_profiles.keep_days} sets. It changes no file by itself, except a subtitle from Bazarr while {setting:speech_sync.bazarr_write} is on, and only while its row still waits.

The timing check uses a subtitle track inside the video only after the check against the audio found that track in sync, as [Comparing the timing with a track inside the video](#comparing-the-timing-with-a-track-inside-the-video) says, so a track that is off itself never makes a new subtitle look right or wrong.

## Checking a subtitle

Every subtitle that waits shows the same buttons in the same places at the right end of its row: *Delete and Blacklist*, *Review*, the trash button, and *Checked*. A button that does not apply to a subtitle stays in its place, turned off and gray, and its tooltip says why, such as that no subtitle manager offers *Delete and Blacklist* for the subtitle, or that a subtitle inside the video is removed with [Edit Tracks](../edit-tasks/edit-tracks.md). The keyboard still reaches a button that is turned off, so a screen reader reads its reason too. While no subtitle manager connection is turned on, no row shows *Delete and Blacklist*.

*Review* on a row opens *Edit Subtitles* on the subtitle with its video, so you can play the video with it. The subtitle is the only one selected, and the video's other subtitles, such as an embedded track or an older subtitle file, are listed but not selected, so a step such as *Fix* acts on the new subtitle alone. A strip at the bottom of *Edit Subtitles* shows only what asks for a look:

- The sentence of why a checked subtitle waits again, such as "The video changed since you checked this subtitle.", followed by the question *Why does a checked subtitle wait again?*, which opens the help at the answer.
- The row's alerts, each with its whole sentence in its tooltip, and an alert you can press is a button there too. Pressing one opens the step that fixes it, as on the row. An alert that names a speed or an offset opens *Basic Sync* with it filled in, and the strip then holds a *Basic Sync* button that fills it in again.

Every step that fixes an alert of a selected subtitle is highlighted in the bar under the list, such as *Clean* for *Ads found* and *Fix* for *Long lines*, and the tooltip of each highlighted step names the alerts it answers and, when more than one selected subtitle has them, in how many of them. *Basic Sync* sits in the *More* menu, so *More* is highlighted too when *Basic Sync* is. When you select another subtitle or clear one, the highlight follows the selection.

When nothing asks for a look, the strip shows no text. Below it, a row of buttons holds *Back to New Subtitles* at the far left, and *Ignore* and then *Checked* at the far right, so you can decide without going back to the list. For a subtitle file in Bazarr's history, the strip also holds *Ask Bazarr to Sync* and, unless someone uploaded the subtitle in Bazarr, *Delete and Blacklist*, which [Asking Bazarr about a subtitle](#asking-bazarr-about-a-subtitle) describes. The *X* at the top closes the dialog.

*Review* also brings the video's other subtitles that wait, and *Checked* walks through them in the order *Edit Subtitles* lists them. It marks the subtitle the preview shows and moves the preview on to the next one that still waits, skipping any you already checked, and closes the dialog only when none is left. Moving on never changes which subtitles are selected, because the selection is yours. *Ignore* moves on in the same way. Beside *Checked*, a count such as "2 of 3 still wait" says how many of those subtitles still wait, the one shown among them, and it follows a subtitle you check in another tab, and the tooltip of *Checked* says whether it moves on or closes the dialog. Each subtitle you check shows a green *Checked* label in the list of *Edit Subtitles*, the same badge a checked row shows on this page. The *X* stops early and leaves the rest waiting.

After you press a button, the strip says what was done. To remove the cues an *Ads found* alert names, use the *Clean* button under the list, where the subtitle is already checked. After *Clean*, or any other step:

- The cue list and the player's subtitle show the file as the step left it.
- The video stays where you were watching.
- The strip drops the alert the step answered.

*Checked*, the button with the check mark, records that the subtitle is in sync with its video. The row is crossed out and stays where it is until the list is drawn again, and the count in the top bar goes down at once. The same happens when you check the subtitle in *Edit Subtitles*, in this window and in every other window open on the page. *Checked* under *Status* lists every subtitle you checked, for as long as its file is there, and each of those rows shows a green *Checked* badge in *Alerts* in place of the button.

To act on many subtitles at once, check their boxes, and a bar at the bottom of the page counts them and holds *Clear*, *Ignore*, *Review*, *Move to Trash*, and *Mark as Checked*, the last three in the order a row shows its own buttons. The box beside a title or a season checks every subtitle of it, and the box at the top of the list, *Select All Shown*, checks every subtitle that matches the filters on every page of the list. Only a subtitle that waits has a box, so with *All* chosen under *Status*, *Select All Shown* takes the subtitles that wait and leaves the checked and ignored ones as they are, and the bar says how many it holds. When no subtitle on the list waits, *Select All Shown* cannot be checked, and its tooltip says why.

*Review* in the bar opens *Edit Subtitles* on the videos of the checked subtitles of the page you are reading, at most 100, which is the largest page the list shows. Every one of those subtitles is selected, and none of the videos' other subtitles, so a step such as *Label*, *Clean*, or *Fix* acts on all of them at once, and the preview opens on the first of them. *Checked* then walks through every subtitle of those videos that waits, from the first checked subtitle. *Edit Subtitles* lists those videos in the order of the page, so *Checked* goes on to the next subtitle of the list. With *Select All Shown* checked, *Review* opens the subtitles of the page you are reading. A checked subtitle that *Edit Subtitles* cannot show, such as a subtitle file that is no longer on disk, is left out of the walk, and the strip says how many, such as "2 of the selected subtitles are not in Edit Subtitles, so review them on the New Subtitles page."

*Mark as Checked* and *Ignore* in the bar say how many subtitles they marked or ignored, such as "17 subtitles are marked as checked, and New Subtitles lists them on Checked." When *Select All Shown* takes more than 2,000 subtitles, *Mark as Checked* runs as the task [Mark New Subtitles as Checked](/manual/system-tasks/mark-new-subtitles-as-checked) rather than keeping the page waiting. While the task runs, the line above the list says how far it is, and the *Task Monitor* shows it too. When the task ends, the list is drawn again with the line that says how many subtitles it marked.

A right click on a row opens a menu with the same actions as the row's buttons:

- *Review*
- *Checked*, or *Still Fits the Video* on a row whose video was replaced
- *Stop Ignoring*, on an ignored row
- *Ask Bazarr to Sync* and *Compare*, when the row shows them
- *Copy*, a menu of the file's paths
- *Move to Trash*
- *Delete and Blacklist*, when the row shows it

A check belongs to the subtitle's exact content and the video it was checked on, because being in sync belongs to the pair. Tabularr reads the subtitle again when you mark it, so the check belongs to the subtitle as it is on disk at that moment. A subtitle you already checked on the same video is listed as checked when it arrives again, such as a copy of it in another folder.

## Ignoring a subtitle

*Ignore* takes a subtitle you don't want to check off *Waiting*, such as a subtitle for a show you never watch with subtitles. *Ignored* under *Status* lists it, and *Stop Ignoring* on its row puts it back on *Waiting*. An ignored subtitle stays ignored when its video or its file changes.

## Deleting a subtitle

The trash button on a row, and *Move to Trash* in the bar of a selection, open the *Delete* dialog for the subtitle files alone, so their videos stay. Once the dialog sends them to the trash, their rows leave the list at once, in their place, and the boxes you checked are cleared. The list is drawn again when the run that moves the files ends, so a file the run could not move comes back to the list. A subtitle track inside a video shows the trash button turned off, because it stays in its video and *Edit Tracks* removes it, and when a selection holds only tracks, *Move to Trash* opens nothing and a line above the list says why. For every subtitle whose row offers *Delete and Blacklist*, the *Delete* dialog says that Bazarr may download the same subtitle again at its next search, and that *Delete and Blacklist* on the subtitle's row stops that. That is a subtitle file Bazarr's trigger listed, or one a scan found whose download Bazarr's history holds, unless someone uploaded it in Bazarr.

## When Bazarr downloads a subtitle

Bazarr tells Tabularr about each subtitle it downloads through a trigger, which [Triggers](../settings/triggers.md) sets up. The subtitle joins the page as soon as Bazarr calls, whatever task the trigger runs, so a trigger whose task works on the video, such as *Clean Embedded Subtitles*, brings it to the page too. Bazarr 1.5 names only the video's folder when it calls, so the subtitle joins the page a little later, when the scan that the trigger runs finds it, and the message below comes once that scan ends. Each subtitle that waits for a check then raises a message at the corner of every open Tabularr page, such as "Bazarr downloaded English subtitles for Copper Valley (2019), Season 2, Episode 3.", and its *Open New Subtitles* opens the *New Subtitles* page with *Edit Subtitles* on that subtitle. The message stays at least 10 seconds, and longer while the pointer rests on it, so you have time to reach *Open New Subtitles*. Nothing opens by itself, so a form you are filling in stays as it is.

With a Bazarr connection on {page:Settings.Connections}, the row of a subtitle Bazarr downloaded shows the provider and Bazarr's score, such as "opensubtitlescom, 91.67%", under *From Bazarr*, and the line's tooltip says what the subtitle matched and missed, such as "It matched the series and episode, and not the release group." Tabularr reads them from Bazarr's history shortly after the download and keeps them, so the row still shows them while Bazarr is down.

Tabularr reads Bazarr's history in the background, so the page never waits for Bazarr. A row whose subtitle Tabularr has not looked up yet shows an hourglass and "Bazarr" after the time it was listed, and the tooltip of that word says that Tabularr has not read Bazarr's history for the subtitle yet. The line changes by itself, without a reload, when the read arrives, which takes a few seconds for the rows you are looking at.

When Bazarr does not answer, or answers with an error, the hourglass gives way to a warning sign before "Bazarr", and the tooltip of that word says that Tabularr could not read Bazarr's history and when it asks again, which is five minutes later. A row on {page:Settings.Events} says what went wrong.

Tabularr reads Bazarr's history that way, once, for two kinds of subtitle:

- A subtitle that arrived before the connection existed.
- A subtitle file that a scan found, because Bazarr sends Tabularr no call after someone uploads a subtitle in Bazarr, and a Bazarr without a trigger sends none after a download either.

Such a row says *From a scan*, and when Bazarr's history holds its subtitle, the line under it names Bazarr all the same, such as "Uploaded in Bazarr" or the provider and the score. The line says that Bazarr follows another Sonarr or Radarr when Bazarr's history lists the subtitle for a video whose IDs differ from those of the connection the Bazarr connection follows. [Bazarr](../../guides/connections/bazarr.md#add-the-connection) explains which Sonarr and Radarr that is.

When Bazarr's own sync ran after the download, as it does when Bazarr is set to sync each subtitle it downloads, a second line under the provider reads "Synced by Bazarr", and pointing at it shows what the sync moved, such as "Bazarr moved it 1.3 seconds later", or "Bazarr changed its speed from 25 to 23.976 frames a second and moved it 0.4 seconds later". Tabularr reads it from the sync's row of Bazarr's history, beside the provider and the score. A sync that moved the lines by less than a viewer notices adds no line.

The *Media Table* has the provider and the score too, as the columns *Subtitle Provider* and *Subtitle Score* of the *Calc: Subtitle* source, which a filter can use as well. Both have a value only for a subtitle file this page lists whose download Bazarr's history recorded, and only while that Bazarr connection is on. For example, *Subtitle Score* `<` 70 finds the weakest of them, and *Subtitle Provider* *contains* opensubtitles finds every subtitle that came from OpenSubtitles.

Bazarr's scheduled search can download many subtitles in a minute, so the subtitles that arrive within two and a half seconds of each other share one message, such as "Bazarr downloaded 4 subtitles, which wait on the New Subtitles page.", whose *Open New Subtitles* opens the page. A subtitle that arrives already checked or ignored raises no message, and neither does a second call from Bazarr about a subtitle that already waits and has not changed since.

A VobSub subtitle is two files, an `.idx` index and a `.sub` file of pictures, and the page lists the pair once, by its `.idx`. A check of the `.idx` covers the pictures, so new pictures under the same index put the pair back on the list. A `.sub` file with no `.idx` beside it is a MicroDVD text subtitle, and the page lists it by itself.

## Asking Bazarr about a subtitle

With a Bazarr connection on {page:Settings.Connections} that is turned on, a subtitle file that waits on the page offers two requests to Bazarr when Bazarr's trigger listed it or Bazarr's history holds it, so a subtitle a scan found offers them too. Both go to Bazarr from the task [Ask the Subtitle Manager](/manual/system-tasks/ask-the-subtitle-manager), so the page answers at once, and the row says that it waits for Bazarr until Bazarr is done, without a reload.

*Delete and Blacklist*, the red button at the start of the row's buttons and an item of the row's menu, asks first, and then has Bazarr do three things:

1. Delete the subtitle file.
2. Keep the subtitle on its blacklist, so it is never downloaded again.
3. Search for another subtitle for the video.

The row leaves the page once Bazarr deleted the file, and the subtitle Bazarr finds next arrives as any download does. *Move to Trash* stays for a subtitle you want gone without telling Bazarr.

A subtitle someone uploaded in Bazarr, whose line says "Uploaded in Bazarr", came from no provider, so a blacklist would keep nothing from being downloaded again. Its row offers *Move to Trash* and *Ask Bazarr to Sync*, and shows *Delete and Blacklist* turned off, with the reason in its tooltip.

*Ask Bazarr to Sync* has Bazarr line the subtitle up with the sound of its video, which takes about a minute. It is offered in two places:

- On the row, beside a timing alert that opens *Basic Sync*.
- In the strip of *Edit Subtitles*, on every subtitle file that offers the requests, an upload included.

A forced subtitle never offers it, because a sync with the whole sound of the video can pull its few lines out of place. Bazarr sends Tabularr no call when a sync ends, so Tabularr compares the subtitle before and after the sync itself. The row then says what the sync moved, such as "Bazarr's sync moved it 1.3 seconds later.", and its *Compare* button opens the subtitle before the sync beside the subtitle after it, line by line. The subtitle keeps the state it had, so one that waited still waits.

A request Bazarr could not do raises a red toast on every open Tabularr page that names the subtitle and says why, such as "Bazarr's history lists no download of the English subtitle file ending in .en.srt of Copper Valley (2019), so Bazarr has nothing to blacklist.", so the toasts of two requests that failed together are told apart. When it was the only subtitle you asked about, the line above the list goes away rather than say it again. The row then shows the alert *Not blacklisted* or *Not synced*, whose tooltip says why in the same words without the subtitle's name, and offers both buttons again.

Both requests have Bazarr change a file in your library, so while {setting:library_read_only} on {page:Settings.General} is *Read Only*, or the subtitle's library is read only, both buttons are turned off, on the row and in the strip, and say why when you point at them or reach them with the keyboard, and Tabularr sends Bazarr nothing.

The row names the Bazarr connection by the name you gave it on {page:Settings.Connections}, such as Lab Bazarr in the examples below, and its line ends when the line above the list says how the requests ended.

| You press | The row while Bazarr works | The row when Bazarr is done |
|---|---|---|
| *Delete and Blacklist*, and confirm | "Waiting for Lab Bazarr to delete and blacklist this subtitle and to search for another." | The row leaves the page |
| *Ask Bazarr to Sync* | "Waiting for Lab Bazarr to sync this subtitle with the sound of its video." | "Bazarr's sync moved it 1.3 seconds later.", with *Compare* |

## When a checked subtitle waits again

A check is kept when you rename or move the subtitle or its video, because the files are the same. It is also kept through everything Tabularr's tasks do to them. A change from outside Tabularr puts a checked subtitle back, and so can a restore of an earlier version:

| What happens | The check |
|---|---|
| A task that keeps the video's timing, such as {task:c89a360c}, a remux, or a conversion that keeps the frame rate, writes a new video | Moves to the new video |
| {task:4b48ea81}, {task:e4fe9391}, {task:b3fc5052}, or {task:dca621c0} changes the subtitle, also when you sync it with *Basic Sync* or *Sync to Audio* in *Edit Subtitles* | Is kept |
| {task:5819ec84}, {task:0dd0c39e}, or {task:0add3a7e} changes the video's timing | Moves to the new video, and to each part of a split |
| {task:0dd0c39e} cuts a subtitle file beside the video for each part, or {task:5819ec84} joins the subtitle files of the parts | Moves to the new subtitle. A joined subtitle waits when the subtitle of any part waited |
| You restore an earlier version of the subtitle file, or of the video the subtitle is inside, from *File History* or with {task:397a792f} | The subtitle is checked if you checked that version with that video, or if Tabularr kept your check on it, and waits otherwise. Your check on the later version is kept, so the subtitle is checked again if you restore that one |
| You restore an earlier version of the video, and the subtitle file beside it stays under its name | The subtitle is checked if you checked it with that version, or if Tabularr kept your check on it, and waits otherwise: "The video changed since you checked this subtitle." Your check with the later version is kept, so the subtitle is checked again if you restore that one. A restore that only puts track names, languages, or flags back keeps the check |
| The video is replaced from outside Tabularr, such as an upgrade by Sonarr, a remux in another program, or a script task of your own | The subtitle waits again: "The video changed since you checked this subtitle." |
| The subtitle file is replaced from outside Tabularr, such as a better one from Bazarr | The subtitle waits again: "The subtitle file was replaced since you checked it." |

A subtitle that still waits keeps waiting after any of these, except when you restore a version you had checked, and an ignored one stays ignored. The row of a subtitle that waits then shows the subtitle as it is after the change, with its alerts read again, so after a sync you can still fix whatever else it needs. When its video is replaced from outside Tabularr or cut by a Tabularr task, its alerts are read again against the new video, and an alert about the old video, such as one from a check against its audio, goes. Nothing Tabularr does to a subtitle adds one to the page that it did not list before, so syncing, splitting, or converting a subtitle that is not on the page leaves it off. Only you mark a subtitle as checked, with the *Checked* button, with the *Mark as Checked* button in the bar at the bottom of the page, or with the task [Mark New Subtitles as Checked](/manual/system-tasks/mark-new-subtitles-as-checked).

A video from another release can have another intro or another frame rate at the same length, so a replaced video puts every checked subtitle of it back on the list. Its rows offer *Still Fits the Video* in place of *Checked*: play the subtitle with the new video, and choose *Still Fits the Video* when it still fits.
