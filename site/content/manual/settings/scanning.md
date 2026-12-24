---
title: Scanning
description: Scanning decides which files enter a library, which of them are read by MediaInfo and matched, whether Tabularr may write NFO files, which new subtitles wait for a check, how quickly a watched folder is scanned, and when a scan stops to protect the library.
order: 3
where:
  - Settings → Scanning
covers:
  - page:Settings.Scanning
  - src/Web/Views/pages/settings/scanning.php
  - src/Web/Views/partials/settings/scanning
  - web/assets/js/app/settings-extension-groups.js
  - web/assets/js/app/settings-suggestion.js
  - setting:skip_hidden
  - setting:library.index.only_extensions
  - setting:library.exclude.ignore_extensions
  - setting:library.exclude.ignore_patterns
  - setting:library.enrich.only_extensions
  - setting:library.exclude.no_enrich_extensions
  - setting:library.exclude.no_enrich_patterns
  - setting:library.new_paths_read_nfo
  - setting:library.allow_nfo_writing
  - setting:new_subtitles.enabled
  - setting:new_subtitles.languages
  - setting:new_subtitles.list_no_language
  - setting:new_subtitles.list_embedded
  - setting:speech_sync.new_subtitles
  - setting:speech_sync.bazarr_check
  - setting:speech_sync.bazarr_write
  - setting:speech_profiles.keep_days
  - setting:speech_profiles.max_mb
  - setting:library.watch_debounce_seconds
  - setting:library.media_server_notify_gap_ms
  - setting:library.bulk_delete_guard_percent
  - setting:scan.read_mediainfo
  - setting:mediainfo_workers
  - setting:scan.detailed_mediainfo
  - setting:scan.parallel_enrichment
  - setting:scan.parallel_enrichment_processes
help:
  - page:Settings.Scanning
  - subject:scan-safety#safety
  - subject:extension-groups#extension-groups
---

Come here when files you don't want, such as `.nfo` files or sample clips, show up in the {page:MediaTable}, or when a scan wastes time probing files that aren't media. A rule here applies from the next scan of a folder. [Scan and update](../../guides/your-library/scan-and-update.md) explains the scans themselves.

## Two questions for each file

The page asks two questions about every file a scan finds. *Indexing Scope* decides whether the file is added to the library at all. *MediaInfo and Matching* decides whether MediaInfo reads a file in the library and whether it is matched with Sonarr, Radarr, Lidarr, and the media servers. A file it leaves out still shows in the table, without tracks or metadata.

In each section, the list of extensions to keep is applied first, and the exclusions are applied on top. An extension in both lists is left out.

## Indexing Scope

| Setting | What it does |
|---|---|
| {setting:skip_hidden} | Leaves out dot files, and dot folders inside a title, as Sonarr and Radarr do. Tasks skip dot files too. A title whose name starts with a dot, such as `.hack SIGN`, is still indexed. Files Tabularr wrote as hidden are left out too, such as the ones {task:180b9ff0} writes with *Hide Output Files* on. Turning it on doesn't remove any file already in the library, because a hidden file that already has a row keeps it. On unless you turn it off. |
| {setting:library.index.only_extensions} | Only files with one of these extensions are added to the library, and an indexed file without one is removed at the next scan. Blank, the default, indexes every file. |
| {setting:library.exclude.ignore_extensions} | Files with one of these extensions are kept out of the library, and an indexed one is removed at the next scan. |
| {setting:library.exclude.ignore_patterns} | Files whose path matches one of these patterns are kept out of the library, and an indexed one is removed at the next scan. One pattern per line. Blank on a new install. |

Saving a change that would remove indexed files from the library asks first. The dialog says how many of your files the next scan will remove, and what is removed with them. The files on disk stay, and {setting:library.bulk_delete_guard_percent} doesn't stop this scan. Remove the rule and scan again to bring the files back. Saving, deleting, or resetting an extension group that a rule uses asks the same way.

*Use the Suggested List* fills the two exclusions with what downloads usually leave beside the video: `nfo, txt, db, @text, @image` for the extensions, and `*/Sample/*` and `*/Samples/*` for the paths.

Some files are never read, whatever these settings say:

- Tabularr's own files: everything in a `.trash` or `.tmp` folder, everything in the folder that {setting:trash_dir}, {setting:temp_dir}, or {setting:transcode_dir} points to when it is inside a library, however the path is written, and any file whose name ends in `.trashed`
- a recycle bin, a snapshot folder, and the folders an operating system keeps beside the media, such as `#recycle`, `@eaDir`, or `System Volume Information`

## MediaInfo and Matching
<!-- earlier name: metadata-enrichment -->

| Setting | What it does |
|---|---|
| {setting:library.enrich.only_extensions} | Only indexed files with one of these extensions are read by MediaInfo and matched. A new install has `@audio, @video, @disc`, and *Use Default* puts that back. Blank reads and matches every indexed file. |
| {setting:library.exclude.no_enrich_extensions} | Files with one of these extensions stay indexed, but MediaInfo doesn't read them and Tabularr doesn't match them. |
| {setting:library.exclude.no_enrich_patterns} | Files whose path matches one of these patterns stay indexed, but MediaInfo doesn't read them and Tabularr doesn't match them. One pattern per line. |
| {setting:scan.detailed_mediainfo} | When Tabularr reads the full MediaInfo details of each file. *Automatic* is the default: when a scan finds up to 100 new files, it reads the *Detailed MediaInfo* of each one right away. When it finds more, it reads only the start of each file, so your files show several times sooner, and {task:344efb6d} reads each file in detail afterwards, in the background, newest files first, with as many reads at once as {setting:mediainfo_workers} allows, and never while a library scan runs. A scan the folder watcher starts follows the same rule, and so does a scan of a library you add later. *Fast Scan Only* leaves the detailed read to you. *During the Scan* reads every file in detail while it scans, which can be five to fifteen times slower on a single spinning drive, most of all on files with many subtitle tracks. A fast read stores every track, language, codec, resolution, and duration. For some video files it leaves a few audio and video details empty or wrong, such as DTS for a DTS-HD Master Audio track, and *What a Fast Read Can Get Wrong*, under the setting, lists them. A task that acts on a file by one of those details leaves the file out until {task:344efb6d} has read it, and a task a trigger started reads it first. |

## Patterns and extension groups

A pattern matches the whole path:

- `*` matches any number of characters, including slashes.
- `?` matches one character.
- `[abc]` matches one of the characters listed.

`*/Extras/*` matches every file in a folder named Extras, at any depth.

### Extension Groups

An extension group is a named list of extensions that a field takes in one word. An extension field takes extensions such as `nfo, txt`, and extension groups written as `@name`, such as `@video`. The *Extension Groups* section, under *MediaInfo and Matching*, lists every group with its extensions. *Edit* changes a group, even a built-in one, and *Add* makes your own. A `@name` that isn't a group can't be saved. When a group's new list would hide files already in the library, through one of the fields above that uses the group, saving says how many first and asks. The *Auto Tagging* rules on {page:Settings.Tags} name groups too, such as `@video, @disc`. Saving a shorter list, deleting a group, or resetting a built-in group to a shorter list asks first when a rule names the group, and lists those rules. A rule set to *Maintain* takes its tag off a title whose files it no longer looks at, at the next {task:15411cb5} run. A rule whose group is deleted leaves every title it looks at undecided, and keeps the tags it gave, until you change the extensions in its sentence.

## New Library Paths

| Setting | What it does |
|---|---|
| {setting:library.new_paths_read_nfo} | Whether a path you add on {page:Settings.Libraries} starts with *Read NFO Files* checked, so each scan of it reads the [NFO files](libraries.md#nfo-files) beside the videos. Off unless you turn it on, here or on the *Connections* step of {page:Setup}. A change leaves every path you already added as it is, and a path's own dialog can change it later. |

## NFO Files

| Setting | What it does |
|---|---|
| {setting:library.allow_nfo_writing} | Whether Tabularr may write NFO files. When it is off, Tabularr only reads them and never writes, fills, or deletes one, and {task:7587aec0} does not run, whoever starts it. Its tile in [Run Task](../tasks/run-task.md) says so before you can press *Run*. On unless you turn it off. A video that is moved or renamed still takes its NFO file along with its contents unchanged, and an NFO file you upload, send to the trash, or restore yourself is handled as before. |

## New Subtitles

The *New Subtitles* page lists the subtitles that arrive in your libraries from outside Tabularr, so that you can play each one with its video and mark it as checked when it is in sync. This section decides which of them the page lists. A subtitle that Tabularr itself writes or changes is never listed, whatever these settings say.

| Setting | What it does |
|---|---|
| {setting:new_subtitles.enabled} | Lists each subtitle that a library scan, an upload, or Bazarr adds. When it is off, nothing is added, the top bar shows no link to the page and no count, and the subtitles listed already keep their rows and their checks. The top bar of every open Tabularr page follows as soon as the setting is saved. On unless you turn it off, here or on the Features step of {page:Setup}, which shows this setting, *Languages to List*, *List Subtitles with No Language*, and *Check New Subtitles Against the Audio* with the same names. *List Embedded Subtitles* is only on this page. |
| {setting:new_subtitles.languages} | Lists only the subtitles in these languages. Type a language's name and choose it from the menu to add it, and press the cross on a language to take it out. A subtitle's language is the one its file name gives, such as `en` in `Episode.en.srt`. A VobSub file that holds several languages is listed when one of them is in the list. English unless you change it. |
| {setting:new_subtitles.list_no_language} | Lists a subtitle when neither its file name nor its track says a language, whatever *Languages to List* holds, because nobody can tell its language until someone looks. On unless you turn it off. |
| {setting:new_subtitles.list_embedded} | Lists each subtitle track inside a video as well as the subtitle files, and the *New Subtitles* page then shows an *Origin* filter. A track's language is the one the video's own information gives. Off unless you turn it on, because a track inside a downloaded video nearly always matches it, while the subtitles that do not match are the files downloaded from sites such as OpenSubtitles. The Features step of {page:Setup} leaves it out, so you turn it on here, and saving that step leaves it as it is. |
| {setting:speech_sync.new_subtitles} | Checks the subtitles on {page:NewSubtitles} against the audio of their videos, and the row's alert then says how far the lines are off. *For Every New Subtitle* checks every new subtitle in the background, whatever brought it and whatever its timing check found, *When Asked* checks one when you press *Check Against Audio* or open *Sync to Audio*, and *Off* checks none unless a task or Bazarr asks. Each check reads the whole video file once, which can take a few minutes for a long video and keeps the processor and the drive busy while it runs, so Tabularr checks one video at a time and never during a library scan, and it changes no file until you press *Sync*. While {setting:new_subtitles.enabled} is off, Tabularr checks nothing by itself, whatever this setting says. *For Every New Subtitle* unless you change it, here or on the Features step of {page:Setup}. |
| {setting:speech_sync.bazarr_check} | Checks each subtitle that Bazarr downloads against the audio of its video as soon as it arrives, whatever *Check New Subtitles Against the Audio* says, while {setting:new_subtitles.enabled} is on. On unless you turn it off. |
| {setting:speech_sync.bazarr_write} | Syncs a subtitle from Bazarr to the audio when its check lines it up clearly, before anyone looks at it. Tabularr runs *Retime Subtitle Files* with the method *Against the Audio* on it, so the run shows in the task history, and a subtitle the audio does not line up clearly stays as it was. A subtitle whose row on {page:NewSubtitles} you marked checked or ignored is never synced, and neither is one that changed after its check was asked for, such as one you synced yourself. Off unless you turn it on. |
| {setting:speech_profiles.keep_days} | The audio reading of a video, which shows when people speak in it, is kept for this many days after a subtitle check last used it, and the waveform that the *Edit* step of [Edit Subtitles](/manual/media-table/edit-subtitles#the-waveform) draws is kept for this many days after it was last shown, so the next check, sync, or waveform of that video reads nothing from the video file. A shorter time takes less space, but a check of a video whose audio reading was deleted reads the whole video file again, which takes from about half a minute to a few minutes for a two-hour film. 90 days unless you change it. Shown while *Show Advanced* is on. |
| {setting:speech_profiles.max_mb} | Past this size, the audio readings and the waveforms used longest ago are deleted first, both counted together. An audio reading takes about 255 KB for each hour of video and a waveform at most 360 KB, so the 1,024 MB it starts with holds about 4,000 hours of audio readings alone, or about 1,700 hours of video with both. Shown while *Show Advanced* is on. |
| {setting:new_subtitles.list_existing} | Lists the subtitles that a library, or every library, already holds. Choose a library or *All Libraries* in the menu, which starts with no choice, and press *List Existing Subtitles*. The line under the button counts the external and embedded subtitles it listed and those the settings above left out, such as "40 external subtitles of Chinese Shows are listed on the New Subtitles page. 10,361 embedded subtitles were left out." The menu is no setting, so choosing a library leaves the page saved. |

The page starts with the subtitles that arrive after the feature was enabled, so that it does not open with every subtitle your libraries already hold. *List Existing Subtitles* is how you check the subtitles a library held before, with the tracks inside its videos while *List Embedded Subtitles* is on, and you can press it again after you change the settings, because it lists only the subtitles the page does not hold yet. It reads the settings as they were last saved, so press *Save* before you press it, and until you do, the line under the button asks you to save first.

A language you take out of *Languages to List* leaves the *New Subtitles* page at once, with the subtitles you checked or ignored in it. When you add the language again, its subtitles come back as they were.

<!-- fold How does Tabularr tell a subtitle's language? -->
A subtitle file's language is the short code before its extension, such as `en` in `Show - S01E01.en.srt` or `pt` in `Show - S01E01.pt.forced.srt`. Most downloaders, Bazarr among them, name subtitles this way. A label such as `forced`, `sdh`, or `hi` between the code and the extension is read past, and a file named `Show - S01E01.srt` gives no language.
<!-- /fold -->

## Filesystem Watcher

| Setting | What it does |
|---|---|
| {setting:library.watch_debounce_seconds} | A watched folder waits until there have been no changes for this many seconds before its scan starts, so a copy in progress is scanned once it finishes. From 1 to 300. Advanced. |

A path's folder is watched when *Monitor for Changes* is on in its dialog on {page:Settings.Libraries}.

## Media Server Rescans

| Setting | What it does |
|---|---|
| {setting:library.media_server_notify_gap_ms} | The minimum gap between two scan requests to the same media server, in milliseconds. 0 sends them back to back. The default is 1,000 milliseconds, and the field takes 0 to 10,000. Advanced. |

## Safety

| Setting | What it does |
|---|---|
| {setting:library.bulk_delete_guard_percent} | A scan that would mark more than this percentage of your files as missing stops instead, and says so in its result and on {page:Settings.Status}. A scan you start only counts the files it finds missing itself. An automatic scan also counts the files automatic scans marked missing in the last 24 hours that are still missing, when its own missing files and theirs come to more than 25. A file that came back, moved, or was replaced doesn't count. If the files really are gone, start a scan of your libraries yourself, and raise the setting if that scan stops too. {page:Settings.Status} shows the stop until a scan reads the same folders without stopping. The same percentage also holds back a config.json that would remove more than that when Tabularr starts, which {page:Settings.Status} reports too. 100 turns the guard off. The default is 50 percent, and the field takes 1 to 100. Advanced. |

## Performance

| Setting | What it does |
|---|---|
| {setting:scan.read_mediainfo} | A library scan reads the MediaInfo of each file it adds, so the file's tracks and details show at once. Turn it off when MediaInfo makes a scan of disks that read slowly take too long, or while you test something that does not need the tracks. Every library scan, {task:df67aee3} and the scans the folder watcher starts included, then adds files and asks your apps about them without reading their MediaInfo, and the files wait until {task:a3596770} reads them, or until a scan reads them once the setting is on again. {page:Settings.Libraries} says how many files wait. {task:3dd385ff} still reads files when you start it. Advanced. |
| {setting:mediainfo_workers} | How many MediaInfo reads run at the same time during a scan and during {task:344efb6d}. *Automatic* finds the fastest number during each scan, because it depends on the disks more than on the processor. A scan starts with 2 reads at once and adds more while the files are read clearly faster, up to a limit it takes from the processor and the memory, and it tries more again after a slowdown that passes. The scan's log and the task's line on the {page:Tasks} say which number it settled on and why. A number you set here stays fixed. Advanced. |
| {setting:scan.parallel_enrichment} | A scan with enough work asks the media managers and media servers while MediaInfo is still reading files, which makes it shorter. When this setting is off, Tabularr asks them one after another once MediaInfo has read every file. Advanced. |
| {setting:scan.parallel_enrichment_processes} | How many of those media managers and media servers are asked at once, each in its own process. On a large library each process uses a good deal of memory until it finishes, and the rest wait their turn in the same scan. TMDB and TVDB are asked in processes of their own too, which start at once and are not counted here. Automatic runs as many as the available memory allows when the scan starts them, after it keeps memory for the scan itself, which needs more the more files it goes through, and for the TMDB and TVDB processes. With a library of 70,000 files, a 2 GB machine asks one at a time, a 4 GB machine three, and a 16 GB machine all of them. When Tabularr cannot read how much memory is available, *Automatic* plans as it would for a machine with 2 GB, and the line under the setting says so. Advanced. |

## Pitfalls

### A new rule hid files that were already in the library

A rule applies to files that are already indexed, too. The next scan hides every file the indexing rules now leave out, and the table stops showing them. Nothing is deleted: remove the rule and scan again, and each file comes back with its history. Try a narrow list of extensions on one library first, because on a large library it can hide tens of thousands of files in one scan.

### Subtitles disappeared after an extension list

{setting:library.index.only_extensions} set to `@video, @audio` leaves out every `.srt` and `.ass` file. Add `@subtitle` to keep them.
