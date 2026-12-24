---
title: Shorten Long Paths for Windows
description: Shorten Long Paths for Windows cuts whole words from the end of the episode or movie title in a long file name, and from the title folder when you turn that on, until the whole path fits a length you set, so a Windows computer without long-path support can open it.
order: 7
covers:
  - task:180674e4
  - src/Tasks/User/Rename/ShortenFilenames.php
  - src/Library/Rename/RenamedNameFitter.php
  - src/Core/Files/WholeWordShortener.php
  - src/Core/Files/TitleCutRules.php
  - src/Core/Files/TitleFolderCut.php
  - src/Tasks/User/Rename/TitleFolderShortening.php
moved_from:
  - /manual/rename-tasks/shorten-long-filenames
help:
  - task:180674e4
---

## When to use it

Use it when a Windows player or Explorer cannot open some files over a share because the folder and the name together run past 260 characters. Linux and macOS take far longer paths, so the problem is a Windows one. It shortens only the title part of each long name, at whole words, and keeps the episode number, the year, the quality, the tags, and the release group. A file that cannot be made short enough this way fails, and its result tells you which folder to rename and by how much.

## What it does

Windows counts the whole path, from the drive or the share to the extension, and many programs still cannot go past 260 characters. A long episode title in a deep folder goes over, and the file opens everywhere except on that computer.

<!-- fold What is a path, and why does its length matter? -->
A path is the full address of a file: the share or drive, every folder on the way, and the file's name, such as `\\nas\tv\Show (2020)\Season 01\Show (2020) - S01E01 - Pilot.mkv`. Older Windows programs keep a path in a space of 260 characters, so a longer path is a file they cannot open, even though the file is fine. Newer programs can turn on long-path support, but many players and tools never do.
<!-- /fold -->

The task measures each path as the Windows computer sees it, and cuts words from the end of the episode title or the movie's title until the path fits *Maximum Path Length*, leaving room for a subtitle such as `.en.forced.srt` beside the video. The cut title ends after a whole word, with `...`, so a word is never cut in half, and a title written without spaces, such as a Japanese or Thai one, ends after a whole character instead. The title keeps at least *Fewest Characters Kept in the Title* of its characters, the show's title in an episode's name is cut too only when *Shorten the Show's Title* is on, and the title folder only when *Shorten the Title Folder* is on.

## How it works

<!-- task:summary 180674e4 -->

1. It measures the path as the client sees it. When Tabularr runs on Windows, that is the path itself. Elsewhere it is the path after the library's path mappings, such as `\\nas\tv\...` for `/mnt/tv/...`, and a path no mapping covers is measured as it is.
2. A path within *Maximum Path Length* is left alone, and the task monitor says how long it is.
3. For a longer path it finds the title in the name: the episode title after `S01E01` in a Sonarr name, or the film title. When the Sonarr or Radarr layout on {page:Settings.FileNaming} matches the name, it uses that layout's title token to find the title. Everything else stays:
   - the episode number, in each way a file can write it: `S01E01`, `1x01`, `E01`, `Episode 1`, or a number after a spaced hyphen, such as ` - 01` or the absolute number ` - 101`
   - the air date of a daily episode
   - the part number of a video that is split into parts, such as `cd1`, `pt2`, or `Part 1`
   - a year or a number in parentheses
   - every tag in brackets or braces
   - the release group
   - the extension

   A quality written without brackets, such as `WEBDL-1080p Proper` at the end of a Sonarr name, stays too, and so does what a scene name puts after its title, as [A scene name is cut between the dots of its title](#a-scene-name-is-cut-between-the-dots-of-its-title) shows.
4. It takes words off the end of the title, one at a time, until the path fits with room for the longest sidecar suffix, and puts `...` after the last word it keeps. A word ends at a space, at the wide space of Japanese text, at a dot, or at an underscore, so a dash on its own is not a word. The title keeps at least [Fewest Characters Kept in the Title](#fewest-characters-kept-in-the-title).
5. A title with none of these between its words, as a Japanese or Thai title often has, is taken one character at a time instead, where a character is what you see as one, so a Thai vowel mark stays on its letter, and the task monitor says how many characters the title kept.
6. When the episode title is down to its fewest characters and the path still does not fit, and *Shorten the Show's Title* is on, it takes words off the end of the show's title in the name the same way, down to *Fewest Characters Kept in the Show's Title*. With the option off, the show's title is never cut. The show's title is one decision for every episode of a season folder in the run, so the episode numbers line up down the folder, as [The show's title is cut the same in every episode of a folder](#the-shows-title-is-cut-the-same-in-every-episode-of-a-folder) describes.
7. When the name is cut as far as it goes and the path still does not fit, and *Shorten the Title Folder* is on, it cuts the title part of the title folder's name, such as `The Marvelous Mrs. Maisel` in `The Marvelous Mrs. Maisel (2017) {tvdb-349109}`, after a whole word with `...`, down to *Fewest Characters Kept in the Folder's Title*. The folder is cut once for the title, by the most that any of its files needs, and [Shorten the Title Folder](#shorten-the-title-folder) says what stays and how Sonarr or Radarr moves it.
8. A path that still cannot fit fails. Its row in the task monitor shows:
   - the whole name
   - how long the path is
   - how long the path would have to be
   - how many characters the folders take

   It then names the longest folder under the library's root, which is usually the show's folder, with how many characters its name would have to lose to keep the fewest words of the title and to keep the whole title. When turning on *Shorten the Show's Title* would help, it says that too. The run's closing line counts the files that failed this way and names each folder once. A dry run reports the same, as files that would fail.
9. Before it renames any file of a folder, it works out the shorter name of every file in that folder. A file whose shorter name another file would also get, or already has, fails and keeps its name, as [Two episodes whose titles start alike](#two-episodes-whose-titles-start-alike) describes.
10. It renames the file and its sidecars, such as its subtitles, its `.nfo`, and its pictures. A sidecar is no row of its own: the video's row names each one under *Sidecars*, with its new name, as every renaming task does. The task monitor shows the whole new name, with the words it cut struck through, and says how many words the title kept and how long the path is now. A sidecar whose video could not be shortened keeps its name with the video, and a subtitle that has no video beside it is never cut on its own.

### Undo

The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](/manual/tasks/task-monitor) offer *Undo Rename*, which starts {task:ee3206ea} to give each file and the subtitles and other files beside it the names they had before this run. A title folder that Sonarr or Radarr shortened for the run keeps its shorter name, because Sonarr or Radarr holds the title there, and each file gets its earlier name back inside it. A file whose earlier name, or the earlier name of a file beside it, is longer than a file name can be in its folder keeps its shorter name, and its row in the undo's run says which name and how long it is, while the other files get their names back. A file renamed or moved since is skipped too, and so is a file whose earlier name another file now has. *Undo Rename* works as long as the run's file list is kept, until {setting:tasks.prune.age_days} clears it.

The task writes down the name each file had before it shortened it, so that {task:cff71ed8} keeps the shorter name, as *Rename Shortened Files* says. A file whose long name the undo put back is no longer a shortened file, so {task:cff71ed8} renames it as usual. A file the undo gave the shorter name an earlier run of this task gave it is still a shortened file. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the full name on the version before. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs 180674e4 -->

It needs only write access to the folder. For a library that other computers reach through a share, the library's path mappings tell the task how long their path is. Without mappings it measures the server's own path.

## Options

<!-- task:options 180674e4 -->

### Maximum Path Length

259 characters is the longest path a Windows program without long-path support can open. Set it lower for a computer whose share path is longer than the server's, or for a sync tool with a stricter limit.

This limit belongs to this task alone. Every other renaming task follows {setting:library.long_names} and {setting:library.windows_path_limit} instead, and those tasks cut by characters rather than at whole words.

### Fewest Characters Kept in the Title
<!-- earlier name: fewest-words-kept-in-the-title -->

The first 12 characters of a title, such as `Someday in the` of `Someday in the Catskills`, usually still say which episode or movie a file is, and fewer often do not. The cut still ends after a whole word, so a title keeps its first whole words that reach this many characters, which is often a few more, as `Someday in the` keeps 14. Raise it when your episode titles start alike, such as a show whose every title begins with "The Adventure of", and lower it when you would rather keep a short title than rename a folder. Characters are counted rather than words, spaces and punctuation included, so a title of long words and a title of short ones keep about the same room. A title no longer than this is never cut, and neither is a title whose cut would not make the name shorter, such as `Alpha Beta Gamma I`, where the three dots are as long as the ` I` they would replace.

### Fewest Characters Kept in the Show's Title

This works as *Fewest Characters Kept in the Title* does, for the show's title in an episode's name, and only matters while *Shorten the Show's Title* is on. A show's title of 20 characters or fewer is never cut.

### Shorten the Show's Title

The show's title in an episode's name is the same in every episode, so cutting it loses less than cutting the episode title, but the name then no longer matches what Sonarr would write. Leave it off when you can rename the show's folder instead, and turn it on when the folder must keep its name. The show's title is cut the same in every episode of a season folder in the run, and an episode whose show's title would then differ from the others fails instead, as [The show's title is cut the same in every episode of a folder](#the-shows-title-is-cut-the-same-in-every-episode-of-a-folder) describes.

### Shorten the Title Folder

A long title folder takes room from every file inside it, so a file can fail however much of its own file name is cut. With this option on, a file that still cannot fit once its file name is cut to its fewest characters gets a shorter title folder too, and every other file of the title gains the same room. It is off by default, because it changes the folder of every file of the title, including files outside this run, and the folder then no longer has the name Sonarr or Radarr would give it.

Only the title part of the folder name is cut. The year, every tag in brackets or braces, and an ID tag in parentheses stay, and no season folder, library folder, or other folder changes. A year that {task:79c42c09} wrote without its parentheses, such as `_2024_` when its *Replace Special Characters* option replaces "(" and ")", stays too, while a number that is part of the title, such as the 2049 of the movie Blade Runner 2049, is cut with the title. Tabularr tells the two apart by the year the library holds for the title, so a year written right after the title, as `Eighty Six2021` when the replacement is blank, stays, and so does one the replacement surrounds, such as a digit, while the 1984 of a folder named `Wonder Woman 1984 {tmdb-464052}`, a movie from 2020, is part of its title. The folder moves only through Sonarr or Radarr, as {task:79c42c09} has it move one: Tabularr gives it the new path and has it move the files, waits until the move is done, keeps the library's own record of each file, and tells the media servers. When another task is changing a file in the folder, such as a conversion of the whole library that has reached this title, the run first waits for that file, up to {setting:tasks.file_lock_timeout_seconds}, and no other task starts on a file of the title until the folder has moved. When the file is not done by then, the folder keeps its name, and each file that needed the shorter folder is deferred with a reason that names the file in work. *Retry Deferred* tries again. Tabularr then marks the new folder name as kept on purpose, so {task:79c42c09} does not give the folder its long folder name back. A title whose folder would keep fewer characters than *Fewest Characters Kept in the Folder's Title* keeps its folder, and the result says why. A title that no Sonarr or Radarr holds keeps its folder, and its files fail as they do with the option off. When Sonarr or Radarr cannot be reached or does not move the folder, the folder keeps its folder name, its files fail, and the result names Sonarr or Radarr with its answer. A folder whose shorter folder name a folder or file beside it already has keeps its folder name too, and Sonarr or Radarr is not asked, because they would move the files into the folder that is there and replace any file of the same name. So does the second of two titles of one run whose shorter folder names would be the same. When Sonarr or Radarr moves the folder and then stops answering before Tabularr hears that the move is done, Tabularr looks at the folder itself, and a folder already at its new name is followed as a finished move. A run that stops while Sonarr or Radarr moves the folder leaves the folder either at its new name, kept on purpose, or at its old one, and the next library scan finds the title at whichever it is. A dry run lists each folder it would rename, once for the title, with the files that the shorter folder lets fit. A file that fits only because its folder is shorter keeps its own file name, and it counts as a file that would change, or in a real run as one that was renamed, because its path changes.

A media server finds a show or a movie by the ID tag in its folder name. When a folder name holds no ID that the server reads, the server goes by the folder's name and year, so it could match the shorter name to another show or movie. The servers read these tags:

| Media server | A show's folder | A movie's folder |
|---|---|---|
| Plex | `{tvdb-81189}`, `{tmdb-1396}`, `{imdb-tt0903747}`, or `[imdbid-tt0903747]` | `{tmdb-603}`, `{imdb-tt0133093}`, or `[imdbid-tt0133093]` |
| Jellyfin 12.0 and later | the TVDB, TMDB, or IMDb ID in braces, square brackets, or parentheses, such as `{tvdb-81189}`, `[tvdbid-81189]`, or `(tvdb-81189)` | the TMDB or IMDb ID in the same spellings, such as `{tmdb-603}` or `[tmdbid-603]` |
| Jellyfin 10.11 and earlier | `[tvdbid-81189]`, `[tmdbid-1396]`, or the IMDb ID in any of these spellings | `[tmdbid-603]`, or the IMDb ID in any of these spellings |
| Emby | the ID that TVDB gives the show, in braces or square brackets, such as `{tvdb-81189}` or `[tvdbid-81189]`, because Emby finds a show only by that ID | the TMDB or IMDb ID in the same spellings, such as `{tmdb-603}` or `[imdbid-tt0133093]` |

To give a folder name an ID, open the Media Management page of Sonarr's or Radarr's own settings, add the ID to the *Series Folder Format* or the *Movie Folder Format*, such as `{Series TitleYear} {tvdb-{TvdbId}}`, and give the folder its new name with {task:79c42c09}.

### Fewest Characters Kept in the Folder's Title

The title in the title folder's name keeps at least this many of its first characters, ending after a whole word, and a folder whose title is no longer than this is never cut. A file whose folder would have to lose more fails, and its result says how many characters the folder would have to lose.

## What it skips

<!-- task:skips 180674e4 -->

A path that already fits is listed as unchanged, not skipped, because the task measured it and found nothing to do. A file that cannot be made to fit is not skipped either: it fails, so the run says that something needs your attention.

## What overrides it

<!-- task:overrides 180674e4 -->

*Skip Processed Files* follows {setting:tasks.default_skip_processed}. *Ask Connections to Rescan* asks the connections that cover each renamed title to rescan it, so they find the file under its new name.

## Pitfalls and quirks

### A long show folder leaves no room

In a show whose own title is long, the folder and the file name both carry that title, so the name can be past the limit before its episode title is counted. Every episode then fails with the same recommendation. Turn on *Shorten the Title Folder*, or rename the show's folder in Sonarr, which moves its files, to a shorter name such as `The Laid-Off Mage (2026)`, and run the task again, or turn on *Shorten the Show's Title*.

### The show's title is cut the same in every episode of a folder

The episodes of a season folder sort by name, in a file browser and in the *Folder View* of the {page:MediaTable}, so a show's title that is cut in one episode and whole in the next moves the episode number to another place in each name, and an episode whose show's title is shorter sorts before or after the others rather than in its place. With *Shorten the Show's Title* on, the task therefore decides the show's title once for each season folder in the run, before it renames any file:

- When every episode of the folder in the run needs its show's title cut, each gets the same cut, as short as the episode that needs the most, and each episode title is then cut only as far as its own path still needs.
- When only some episodes need it, those fail and keep their names, because their show's title would no longer match the other episodes. The result says which cut the file would need and how to make room for the whole show's title: turn on *Shorten the Title Folder*, or give the series a shorter folder name in Sonarr. An episode that fits is never renamed only to match the others.
- An episode whose show's title an earlier run cut counts as an episode that needs the cut. When every episode needs it, one an earlier run cut less than the others is cut further to match. When the other episodes end up with a longer show's title than its own, it fails, because this task only shortens names and cannot give it the longer show's title back. The run's closing note names each such file. Rename it in Sonarr, which gives it its whole name, and run the task again, after making room first when the result says the longer show's title does not fit.

In a season of `Alya Sometimes Hides Her Feelings in Russian (2024)`, the second episode's title `So Much for Childhood...` cannot be cut, because a cut after a whole word would keep only the 11 characters of `So Much for`, fewer than the 12 of *Fewest Characters Kept in the Title*. Only that episode would need its show's title cut, so it fails, and the other episodes lose words of their episode titles only. Only the files the run holds are compared, so an episode outside the run neither changes nor decides the show's title.

### A scene name is cut between the dots of its title

In a name such as `Show.S01E01.The.Long.Title.1080p.WEB.x264-GRP.mkv`, the task keeps the year, the resolution, the source, the codec, the audio, and the release group after the title, and cuts only between the title's words, so the name becomes `Show.S01E01.The.Long...1080p.WEB.x264-GRP.mkv`. The three dots take the place of the dot that followed the last word kept.

### A title word that looks like a quality

The task knows the qualities by the names Sonarr, Radarr, and Lidarr write and by the words scene names use, such as `1080p`, `WEB-DL`, `HDTV`, and `x264`. A title that holds one of these words, such as "The DVD Commentary", keeps everything from that word on, so the task cuts less of it than it could, and the file may fail where a shorter cut would have fit. English words such as "Web" or "Proper" in a title's usual letter case are not taken for quality words, because scene names write those in capitals.

### Keeping the quality can make a file fail

Because the quality is kept whole, a name with a long quality such as `Bluray-1080p Remux` can fail where cutting the quality away would have fit. The task then names the folder to shorten, as it does for any file it cannot fit.

### Two episodes whose titles start alike

Two files whose titles share their first words can both be cut to the same name, such as two films named "... Extended Edition Part One (2001)" and "... Extended Edition Part Two (2001)" that differ only after the words the cut keeps. Both fail and keep their names, with their subtitles beside them, and each row names the other file. Rename one of them by hand, or shorten their folder, which leaves room for the word that tells them apart. A part written as a number, as in `Part 1`, is never cut, so two such files are told apart and are shortened as usual. A file whose shorter name another file in the folder already has fails too, because renaming it onto that name would fail or replace the other file. A dry run says the same, and so does every later run, until you rename one of the files yourself.

### A name's own limit depends on the server

Apart from the path, a file system holds a name of at most 255 characters. Windows counts them as NTFS does, one for each letter in most alphabets, while Linux and macOS count bytes, of which a Cyrillic letter takes two and a Japanese letter three. On a Linux server a Japanese name reaches that limit at about 85 letters, so the task leaves room for a subtitle in bytes there, and on a Windows server in characters. When Tabularr runs on Windows and the library is on a network share, the task counts bytes too, because the server behind the share is often a Linux computer that refuses a name of more than 255 bytes.

### Sonarr renames the file back

Sonarr and Radarr write the full title again the next time they rename the file themselves, such as after an upgrade. Set a maximum title length in their naming format, such as `{Episode CleanTitle:90}`, so the names they write fit in the first place. {task:cff71ed8} does not ask them to give a shortened file its long file name back while its *Rename Shortened Files* is off, and {task:79c42c09} leaves a shortened folder alone while its *Rename Kept Folder Names* is off.

### A shortened folder is kept on purpose

A folder this task shortened is listed in {task:cdcdeb71} as kept on purpose, with the reason that it was shortened for Windows, and *Stop Keeping* there lets {task:79c42c09} rename it again.

### The client's path is what counts

A 250-character name fits a 259-character path only in a very short folder. The length that counts is the one the Windows computer sees, so a file that opens on the server can still fail there, and the other way round.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, and a folder with the video's name inside `Subs` are renamed with the video, as {task:3b3ffe32} renames them. [Folders beside a video](/manual/rename-tasks/rename-from-template#folders-beside-a-video) on the page of {task:edf12298} says when such a folder keeps its name.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, {task:c5a94e17} gives those files the video's new name by itself within a minute. [A run stopped between a video and its subtitles](/manual/rename-tasks/rename-from-template#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or whose new name is taken.

A run with *Shorten the Title Folder* on that stops after Sonarr or Radarr moved a title folder, and before Tabularr's library has the shorter folder, leaves the library listing the title and its files in the old folder. {task:c5a94e17} has the library list them in the shorter folder within a minute, or, when Sonarr or Radarr still moves the files then, soon after they are all moved.

## Examples

Each example is the name the task gives a file in a folder 52 characters long, `/tv/Shows/The Marvelous Mrs. Maisel (2017)/Season 02`, with *Maximum Path Length* at 185 and *Fewest Characters Kept in the Title* at its default of 12. The task keeps free the 10 characters a `.en.forced.srt` subtitle needs beyond `.mkv`, so the new path is at most 175 characters.

| Before | Options | After |
|---|---|---|
| `The Marvelous Mrs. Maisel (2017) - S02E05 - Midway to Midtown and the Long Way Back Through the Catskills in the Rain [AMZN WEBDL-1080p][EAC3 5.1][h264]-GRP.mkv` | The defaults | `The Marvelous Mrs. Maisel (2017) - S02E05 - Midway to Midtown and the Long... [AMZN WEBDL-1080p][EAC3 5.1][h264]-GRP.mkv` |
| `The Marvelous Mrs. Maisel (2017) - S02E06 - Let's Face the Music and Dance [AMZN WEBDL-1080p][EAC3 5.1 Atmos][h264][EN]-GRP.mkv` | The defaults | `The Marvelous Mrs. Maisel (2017) - S02E06 - Let's Face the Music... [AMZN WEBDL-1080p][EAC3 5.1 Atmos][h264][EN]-GRP.mkv` |
| `The Marvelous Mrs. Maisel (2017) - S02E09 - Someday in the Catskills When All of This Is Over [AMZN WEBDL-1080p][EAC3 5.1 Atmos][h264][EN+DE+FR+ES+IT+PT]-GRP.mkv` | The defaults | Fails: Shorten the name of the folder "The Marvelous Mrs. Maisel (2017)", whose name is 32 characters long. To keep the first 14 characters of the episode title, it would have to lose 7 characters. |
| `The Marvelous Mrs. Maisel (2017) - S02E08 - Vote for Kennedy, Vote for Kennedy [AMZN WEBDL-1080p][EAC3 5.1 Atmos][h264][EN+DE+FR+ES]-GRP.mkv` | *Shorten the Show's Title* on, *Fewest Characters Kept in the Show's Title* at 10 | `The Marvelous Mrs... (2017) - S02E08 - Vote for Kennedy... [AMZN WEBDL-1080p][EAC3 5.1 Atmos][h264][EN+DE+FR+ES]-GRP.mkv` |
| `The Marvelous Mrs. Maisel (2017) - S02E07 - Look [AMZN WEBDL-1080p].mkv` | The defaults | Unchanged: The path is 124 characters, within the limit of 185 |
| `The Marvelous Mrs. Maisel (2017) - S02E01 - Simone and the Long Drive Back to the Catskills After the Summer WEBDL-1080p Proper.mkv` | The defaults | `The Marvelous Mrs. Maisel (2017) - S02E01 - Simone and the Long Drive Back to the Catskills... WEBDL-1080p Proper.mkv` |
| `The.Marvelous.Mrs.Maisel.S02E02.Mid-way.to.Midtown.and.the.Long.Drive.Back.Through.the.Catskills.1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv` | The defaults | `The.Marvelous.Mrs.Maisel.S02E02.Mid-way.to.Midtown.and.the.Long.Drive.Back...1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv` |

The second example keeps 20 characters of its title, because that cut is enough, and with three more language tags in its name it would fail like the third. The third cannot keep fewer than the 14 characters of `Someday in the`, the first whole words that reach 12. With *Shorten the Title Folder* on, it still fails, because its folder's title would have to lose 7 of its 25 characters and would then keep fewer than the 20 of *Fewest Characters Kept in the Folder's Title*, so the folder keeps its name and the result says so. The fourth fails with the defaults too, so the show's title loses its last word, `Maisel`, instead, which it may only because its floor is 10 there. The sixth is named by Sonarr's default format, whose quality has no brackets, and the seventh is a scene name joined by dots, and both keep everything after their title.
