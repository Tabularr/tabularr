---
title: The media panel
description: The media panel above the Media Table shows everything Tabularr knows about the row you click, from the file's tracks to what each connected service says about its title. Select several rows and it totals them instead.
order: 5
where:
  - Media Table
  - Settings → Media Table
covers:
  - src/Web/Views/partials/ctx-dialog-release-info.php
  - src/Web/Views/partials/title-edit-dialog.php
  - web/assets/js/app/preview-modals.js
  - web/assets/js/app/player-seek-note.js
  - src/Web/Views/pages/media-table.php
  - src/Web/Views/partials/media-detail-panel.php
  - src/Web/Views/partials/media-detail/band.php
  - src/Web/Views/partials/media-detail/sheet.php
  - src/Web/Views/partials/media-detail-title-panel.php
  - src/Web/Repositories/AlbumArtistTextRepository.php
  - src/Web/Views/partials/provider-match-block.php
  - src/Web/Views/partials/media-detail/comparison.php
  - src/Web/Views/partials/media-detail/folder-files.php
  - src/Web/Views/partials/media-detail/totals.php
  - src/Web/Views/partials/media-detail/tags.php
  - src/Web/Views/partials/media-panel-idle.php
  - src/Web/Views/partials/library-stats-panel.php
  - src/Web/Views/partials/media-table/media-panel-options-menu.php
  - src/Web/Views/partials/media-table/media-panel-columns-menu.php
  - web/assets/js/app/media-panel-sheet.js
  - web/assets/js/app/selection-band.js
  - web/assets/js/app/library-band.js
  - web/assets/js/app/title-tag-panel.js
  - web/assets/js/app/task-picker.js
  - page:Settings.MediaTable
  - setting:library_read_only
  - setting:ui.default_header_visibility
  - setting:ui.show_poster_in_detail
  - setting:ui.show_banner_in_detail
  - setting:ui.title_tags_in_detail
  - setting:ui.media_panel_band
  - setting:ui.media_panel_ratings
  - setting:ui.media_panel_title_tags
  - setting:ui.media_panel_location
  - setting:ui.media_panel_tab_summaries
  - setting:ui.media_panel_connections
  - setting:ui.media_panel_ids
  - setting:ui.external_ids_compact_in_detail
  - setting:ui.media_panel_copy_buttons
  - setting:ui.media_panel_sheet_keep_open
  - setting:ui.media_panel_episode_columns
  - setting:ui.media_panel_selection_columns
  - setting:ui.media_panel_folder_files_columns
help:
  - dialog:release-info#release-info
  - dialog:edit-title#edit-a-title-in-its-media-manager
  - dialog:tool-output#tool-output
  - dialog:file-preview#file-preview
---

![The media panel of an episode, open on its Tracks tab](shot:detail-tracks "A file's band, with its Tracks tab open on the sheet below.")

## What the panel shows

The panel follows what you select in the table. Clicking a row fills it, and it always shows one of three bands.

| You select | The panel shows |
|---|---|
| Nothing | The library band, with the library's counts and its recently added titles. The counts of titles, files, and size on disk appear once the library has a file, so a library that nothing was found in yet shows only its name. |
| One file or one folder | The detail band of that file or folder, and the title it belongs to |
| Two or more files | The selection band, with their count, their size, and the tasks you pinned |

When a scan, a task, or a sync from Sonarr, Radarr, or Lidarr changes the row you selected, such as a new title or a film that Radarr no longer has, the panel shows the change by itself, on the tab you have open and where you scrolled it to. If the file is no longer in the library, the panel closes. With several rows checked, the *Files* or *Totals* tab you have open in the selection band shows such a change of a checked file in the same way, and the size of the selected files at the top of the band changes with it, so the two always agree.

The button to the left of the view buttons hides and shows the panel. {setting:ui.default_header_visibility} on {page:Settings.MediaTable} decides whether it is shown when the page opens. Until a library has files, the panel stays hidden, and it opens by itself when the first scanned files reach the table.

## The band

The band is the top part of the panel, laid over the title's artwork. It starts with the title, its kind and year, its ratings, and the title tags set to show here. Below them are the episode or season code, the library, and the folder, and then the tabs. A library name too long for the band is cut with an ellipsis, and resting the pointer on it shows the whole name.

The right side has links. A chip for each media manager and media server that has the title opens it there, and the TVDB, TMDB, and IMDb chips open the title on those sites. An album's chips open the album and its artist on MusicBrainz. The TVDB and TMDB chips start with the provider's colored dot while its connection is enabled on {page:Settings.Connections}. The last buttons open the band options and the title commands, and the close button takes the panel back to the library band, as Esc does.

The bottom right of the band names every source the title's details came from, such as "Metadata from Radarr, TMDB, and Plex". The source that gave the most details comes first, and pointing at a name says how many it gave. Each name opens the title in that source where Tabularr knows its page there, and *NFO Files* and *File Tags*, the tags inside the files themselves, are plain text. Sonarr's details come from TVDB, Radarr's from TMDB, and Lidarr's from MusicBrainz, so a title from one of them also names that site, even when the site gave no detail of its own, and pointing at it says so. A title whose sources gave nothing has no such line. When the tabs leave too little room for the line beside them, as in a narrow window, it moves under the tabs to the top of the open sheet, where it shows as one line. The line follows [Metadata Priority](../settings/metadata.md#metadata-priority): a source that comes first there gives more of a title's details.

## The tabs

A tab opens the sheet under the band on that tab's pane. Clicking the open tab, or the sheet's chevron, closes it again. A tab only shows when it has something to show.

| Tab | Shows |
|---|---|
| *Overview* | The episode's or the movie's summary, then the title's, with its genres, network, and ratings, and below them the title's details and how TMDB and TVDB matched it. The title's summary starts on the source [Metadata Priority](../settings/metadata.md#metadata-priority) picks, and the names above it switch to another source's. For an album, *Artist* is beside it |
| *File* | The file's name, folder, size, dates, container, and the tools that wrote it |
| *Tracks* | Every track of the file, with its codec, language, and flags. A *Forced* flag is gold and a *Default* flag teal, so a track with both shows two flags you can tell apart. *Edit Tracks* opens the track editor on it |
| *Episodes* or *Tracklist* | Every episode of the season, or every track of the album, side by side with their files. The songs of a release other than the album's own, such as a deluxe edition in the same album folder, come under a row that names the release by its album tag, or by its MusicBrainz release ID when the songs have no album tag |
| *Order* | For a series, how many of your files each episode order has at the same episode number, which order Tabularr, Sonarr, and each media server use, and which orders Plex offers |
| *Sources* | What each media manager, media server, metadata provider, and the title's NFO files say about it, one at a time |
| *Cast* | The title's cast, with the role each one plays |
| *Tags* | Your title tags, and the tags each connection keeps for the title |
| *Links* | The title in every connection and on every site that knows it, with lookups on others. An ID longer than 10 characters, such as a Jellyfin item's, shows its first 10 and an ellipsis, and pointing at it shows the whole ID, which its copy button copies |

![The Sources tab of a title, with what each service knows](shot:detail-sources "The Sources tab. Each connection's facts, and Where They Differ beside them.")

A metadata provider's facts on the *Sources* tab end with its lists, such as TVDB's *Trailers*, where each trailer is a link that opens in a new tab, and its *Links* to the title's other pages.

*Where They Differ* on the *Sources* tab puts the connections side by side and lists only the fields where they disagree. *Show Every Field* lists the rest too. A connection's name has a note such as "1 differs" when it disagrees with the others.

A connection you turned off on {page:Settings.Connections} stays on the *Sources* tab, with the note *Turned Off* beside its name and the line "This connection is turned off, so its values are not used." above its facts. Its overview stays among the names above the summary on the *Overview* tab, with the same line under it. Tabularr uses none of its values until you turn it on again.

A Sonarr series that Sonarr gets from another source than TVDB, such as TMDB, has no TVDB ID, so Sonarr's source shows *None* in its *TVDB ID* row and a line below that says why. [When Sonarr gets its series from TMDB](../../guides/connections/sonarr-radarr-and-lidarr.md#when-sonarr-gets-its-series-from-tmdb) explains it.

A media server's source shows the episode order the series uses there, such as `TheTVDB (DVD)`, and the TVDB, TMDB, and IMDb IDs the server has for the file's episode. They show which episode the server matched, and an unmatched episode has none.

*NFO Files* shows what the title's [NFO file](../settings/libraries.md#nfo-files) says, including the episode order it gives for a series, and when it was read. For a series it also says how many episodes take values from an NFO file, and *Show Files* lists the videos whose file gives none. For an album it also says why the IDs in `album.nfo`, or in an `artist.nfo`, aren't used. When TMDB or TVDB has nothing under an ID the file gives, a line says the ID is left out and on what date the provider was asked.

TMDB's source shows:

- how the title was matched to TMDB
- whether the sources disagree on its TMDB ID
- how many of your episodes have a different number there, need a review, or have no match

When a title's [NFO file](../settings/libraries.md#nfo-files) gives a different ID from one of your services, that service's source shows both as *ID Conflict*, and the NFO file's ID isn't used. When no service has that ID and the NFO file disagrees with the folder's name, the match you confirmed, or the record TMDB or TVDB found by another ID, the *TMDB*, *TVDB*, and *NFO Files* sources show both, and the NFO file's ID isn't used. The folder's ID is tried first.

A movie's *Collection* is the one TMDB puts it in. When TMDB's data is based on a different ID from the one Sonarr or Radarr has, the *ID Conflict* line names the media manager's ID, and once the manager's other IDs confirm it, the panel's TMDB link and the *TMDB ID* column show the ID the data is based on. Its link opens the title's page on TMDB.

When TMDB or TVDB answers that it no longer has the record of a match you confirmed, the last line of that provider's source says so, such as “TMDB no longer has this record. Use Search Match to choose another.”, in place of the *Fetch Failure* line, and Tabularr keeps your match until you choose another.

When you marked a title as not on TMDB or TVDB, the ID at the top of the panel is the one Sonarr or Radarr holds, so it is labeled as theirs, such as “Sonarr's TMDB”, because it is not a match. Once you rename the title's folder, your mark no longer holds, and the ID is TMDB's or TVDB's own again.

Below the match, TMDB's and TVDB's sources show what Tabularr keeps of the title for the media table, such as its networks, its vote count, and its next episode, and, for a connection that keeps *Detailed*, lists such as its keywords and other names. A list shows its first 20 names, and a button under them shows the rest.

If {task:20c92dd9} locked the titles or summaries of a series or a movie, the source of each server it locked them in, Plex, Jellyfin, or Emby, says what it locked and when, with *Unlock*.

If you chose a first source for the title, the *Sources* tab marks it and says what it left empty, and *Metadata Choices* in the title's details on the *Overview* tab lists what you chose. [Metadata choices](metadata-choices.md) covers both.

*Artist* on an album's *Overview* tab shows what the artist's [NFO file](../settings/libraries.md#albums-and-artists), a small text file named `artist.nfo`, says: when they were formed or born, a biography, and their genres. *Title Details* below has the whole biography. An album by several artists shows the first one that has a file, by name, and the others' biographies are in *Title Details*, each under the artist's name. Various Artists has no *Artist* block, and neither does an artist whose file gives only a name. The biography disappears when the file does, or when *Read NFO Files* is turned off for the path.

The TVDB and TMDB switches on the *Overview* tab show *Matched* while that provider has a match for the movie or series, and *Metadata Matches…* beside them opens a dialog with each provider's match, where *Search Match* finds the right one for a wrong one. [Metadata Matches](metadata-matches.md#in-the-media-panel) covers it.

On the *Tags* tab, *Your Tags* lists the tags a person added, and *Edit* opens [Edit Title Tags](../settings/title-tags.md#tags-on-one-title), where you can change any tag of the title. Below your tags, each connection's group says how its tags sync with yours, and each tag's tooltip says what changed it last.

Clicking another row closes the sheet. The pin beside the sheet's close button keeps it open as the selection changes, on the tab you used last, and across page loads.

### Episode order

A series' *Order* tab shows the season table of the series' card under *Episode Matching* in {page:ReviewMatches}: how many of your episodes each order has at the same episode number, which order Tabularr, Sonarr, and each Plex, Jellyfin, and Emby server use, with where Tabularr's order came from, and whether Plex offers each order. The tab changes nothing. When the series waits for you, one button beside the line at the top opens the view of {page:ReviewMatches} that lists it, where you choose the order, set it in Plex, and compare its episodes. [Episode orders](episode-orders.md#on-the-order-tab) explains the tab, and the notices above the table when a media server shows the wrong episode or the next episode will have another number.

A series' episode order is changed on its card under *Episode Matching* in {page:ReviewMatches}, by clicking an order's name and choosing an action in the panels below the table, and nowhere else, so *Metadata Choices* shows a series' order with a button that opens that card. [Get Latest from TVDB](../system-tasks/get-latest-from-tvdb.md#episode-orders) covers the orders, and [Plex after TVDB](../../guides/connections/plex-after-thetvdb.md) explains how to set a show's order in Plex, and which of your shows Plex numbers by TVDB.

TVDB offers its own DVD and Absolute orders and any alternate order a series has, such as a streaming service's, under the name Sonarr uses for it. TMDB offers its own *Aired* order, *Absolute from Aired*, which numbers the episodes of TMDB's aired seasons in one run, and the episode groups its community has made. When two of a series' groups have the same name, the second has a number after its name, so you can tell them apart.

## A folder

A folder row fills the band with the folder's title, and a season folder adds its code, such as `S01`. *Files* lists the folder's files with their size, tracks, subtitles, and artwork, and *Tracks* adds up the tracks of every file in it. A season folder's *Overview* adds a section for the season.

The tabs keep the same names and order as you move between a title's folders and files, so the sheet reopens where you were.

## Several files

![The selection band for two files, open on Files](shot:selection-band "Two files selected. Files compares them, and Totals adds them up."){.narrow}

The selection band shows how many files you selected and their size, over the same placeholder a title with no artwork shows. A selected folder's files are counted on the server, so until that count arrives the band says *Counting the selected files…*, and then it shows the number of files and of folders they lie in, as the heading of *Run Task* does. When the server cannot answer, the band says *Counting the selected files failed.*, and selecting again asks once more. Beside the count are the tasks you pinned in *Run Task* that can run on this selection. A pinned task with no options runs on the selection at once, and one with options opens *Run Task* on it. A pinned task that cannot run, because a connection it needs is missing or a setting keeps it from running, is dimmed, and pressing it says why without opening anything. *Choose Task* opens *Run Task* for any other task. *Clear Selection* empties the selection, as Esc does.

*Files* compares the selected files side by side, and *Totals* adds up what is in them.

## Title commands

The title commands button on the band has the actions for the whole title, covering all its files in any view. It is the same as the *Media Table*'s right-click menu on a title folder, with the same items and submenus, plus *Move Title* and *Delete Title* for the whole title, and *Select All Files*.

| Command | Does |
|---|---|
| *Open* | Opens the title's folder in the table |
| *Open in New Tab* | Opens the title in a new browser tab |
| *Show in File Manager* | Opens the folder in your file manager, when Tabularr runs on this computer. It is *Show in Finder* on a Mac |
| *Select All Files* | Selects every file of the title |
| *Run Task* | Runs a task on every file of the title |
| *Scan* | Has {task:df67aee3} and {task:46b98506} for the title's folder, and {task:eb7dd9e5}, which asks your other apps to look at it |
| *Edit* | Has the *Tracks*, *Subtitles*, and *Release Info* editors for the title's files, *Episode Cuts* for one video file, which opens the [cuts](../manage-tasks/split-multi-episode-files.md#adjust-the-cuts) of a split that waits in {page:Staged} or of a file {task:0dd0c39e} skipped, and below a divider the commands for the title itself: *Title Metadata Choices*, *Metadata Matches…* for a movie or a series, *Title Tags*, *Title in* each connection that has the title, and for a series, whether or not a media server has it, *Open in Episode Matching*, which opens the series' card under *Episode Matching* in {page:ReviewMatches}, where you change its order. A series that no view there lists yet gets a sentence that says why in its place |
| *View* | Has *History*, which opens the [history](../tasks/file-history.md#folder-history) of the title's files, and [Title History](../tasks/title-history.md), which lists the title's folder moves, merges, and the choices made on it |
| *Copy* | Copies the folder's name or path, or the title's names and links |
| *File* | Uploads files into the folder, moves the title, copies the folder, and renames the folder or the files inside it |
| *Delete Title* | Opens the *Delete* dialog on the title |

*Title Metadata Choices* chooses which source the title's details come from first, and in which language. [Metadata choices](metadata-choices.md) covers it. The commands that change files are unavailable while {setting:library_read_only} is *Read Only*.

### Release info

*Release Info* edits what Tabularr knows about a file's release, for one file or a selection. *Quality*, *Release Group*, *Streaming Service*, *Edition*, *Revision Version*, and *Real Revision* are release metadata, and *Proper* and *Repack* are its flags.

A blank field clears its value, except *Quality*, which Sonarr and Radarr need when the edit updates them. A value that differs between files stays as it is unless you edit it. *Notes* is only kept in Tabularr. Each field is a column of the *Release Info* group too, which filters and styles can test, so a filter on *Notes* finds the files you wrote a note on.

The dialog counts the files that can update Sonarr or Radarr. When Tabularr's value differs from the connection's, the field shows the other value, and *Use Remote Value* takes it. *Edition* only updates Radarr, and *Streaming Service* is only saved in Tabularr, because Sonarr keeps it in custom formats. If the rename the edit asks for is refused, the edit is saved anyway, and the dialog stays open and says why. If some files fail to update there, the rest are updated and renamed, and *Retry Update* tries the failed ones again.

### Edit a title in its media manager

*Edit Title* changes the title in Sonarr or Radarr. The title commands offer it once for each connection that has the title, named after the connection. The dialog's header shows the title's artwork with its name and year. A Lidarr title has no *Edit Title*, because Lidarr edits the artist rather than the album. The form opens with the connection's current values, and its lists, such as the quality profiles, come from that app. *Path* shows the folder as that app sees it, with a lock because it can't be edited here, and a line below giving the folder here when Tabularr sees it under a different path. *Move Title*, beside *Cancel* at the bottom of the dialog, moves the title to another folder.

*Save* only sends the fields you changed. If the media manager accepts everything, the dialog closes. If it keeps a different value, or its auto tagging rules change the title's tags, the dialog stays open showing the saved values and names each one. If the media manager refuses the save, your values stay and the reason shows beside the field. *Move Title*, *Edit Title Tags*, and *Delete Title* open their own dialogs.

A copy of a series in a second root folder shows the series too, but Sonarr only knows one of the two folders. Opened from the copy, *Edit Title* names the folder Sonarr knows and saves nothing, because a save would change the series there. Open it from the title in that folder instead.

The form shows the connection's answer, so a connection that is off or doesn't have the title shows just that one line and *Delete Title*.

### Tool output

*MediaInfo*, *mkvmerge*, and *FFprobe* under *View* in a file's right-click menu show what that tool reports about the file. *Plain Text* and *JSON* switch the format, *Pretty* indents the JSON, and the copy button copies it. It only reads the file, and the file has to be on disk.

## File Preview

*Open* on a file's row, or Enter, shows the file in *File Preview* over the table. A video or an audio file plays, an image shows as it is, and a subtitle, NFO, or text file shows its text. Nothing in the preview changes the file, and Esc closes it. A video or an audio file whose name is too long for the title shows its whole name when you point at the title or reach it with Tab.

Picture-in-Picture plays the video in a small window that stays above your other windows. Press P while the player has the focus, or right-click the video and choose Picture-in-Picture. In Edge that window shows the subtitles when you open Tabularr over HTTPS, or on the computer it runs on at `localhost` or `127.0.0.1`. At any other address that starts with `http://`, such as `http://192.168.1.20:7676`, and in a browser that has no such window, it shows the video without subtitles.

A video streams from the server as it plays. The *Audio* and *Subs* lists at the top switch its audio track and its subtitles. For PGS, VobSub, or DVB subtitles, which are pictures, a button in the header opens *Bitmap Subtitles*. The choice there is remembered in this browser, and {setting:ui.player_bitmap_subtitle_mode} applies in any browser that hasn't made one. When this browser cannot draw a track, the badge beside the choice says why, and *Burn in at 480p* or *Burn in at Full Quality* draws it on the server instead.

When the browser can't play the video, such as HEVC in some browsers, the preview asks before the server converts it to H.264. It also asks for some AVI files, whose video a browser cannot play from an AVI whatever it can decode. The server encodes it live for as long as the preview is open, and stops when you close it. When the browser goes away without closing it, as when the browser crashes or the computer sleeps, the server stops the conversion five minutes later, and a paused preview that stays open keeps its conversion. The size list sets the largest picture size, *Convert and Play* starts it, and *Do Not Convert* leaves the player empty. *Remember My Answer and Stop Asking* saves the answer as {setting:ui.player_video_transcode} on {page:Settings.MediaTable}.

No browser can play DTS, AC-3, or TrueHD audio, so the server converts a video's audio track or an audio file in one of them to AAC while it plays, and a note above the player says so. The conversion stops when you close the preview. A converted audio file shows a thin time line, which still seeks, in place of its waveform. An audio file with more than one audio track, such as a Matroska file with a DTS and an AC-3 track, has an *Audio* list above the player. A browser plays only a file's first audio track, so another track plays converted too.

When only the sound is converted, the picture can start only at certain points of the file. Tabularr reads where they are from an MKV, a WebM, an MP4, an M4V, or a MOV, so the video plays from the moment you choose. Some files hold no list of them, such as a TS or an FLV. The video then usually plays from the moment you choose as well. When it cannot, or when you choose a moment past its end, it goes on from another moment, and the player says so for a few seconds, as in "This video can only start at certain points, so it plays from 1:46 instead of 1:21." While a video is still being copied into the library, a moment past what has been copied plays the last part copied so far, and the player says "This video is still being copied, so it plays from 2:50, the last part copied so far." A later moment plays what has been copied by then.

A recording of a broadcast keeps the clock of the broadcaster, which can start hours from 0, and an MKV cut out of a longer recording keeps the time it had there. The preview plays such a file from 0:00, as other players do, so its time bar and its subtitles count from the start of the video. Tabularr reads where such a file starts from its MediaInfo, and from the file itself when MediaInfo does not say, as for some files read with {setting:scan.detailed_mediainfo} set to Fast Scan Only. A video that holds a still picture before the film, such as a cover in an MP4, plays the film, and a file whose only pictures are covers plays its sound.

## Band options

The band options button decides what the band shows. A title's band and the selection band have it among their buttons, and the library band has it to the left of *Explore Library*, where it shows only *Full* or *Slim* and *Pin Open Across Selections*, because the other options are about a title's band. Each choice is saved at once, and each is also a setting on {page:Settings.MediaTable}.

| Option | Shows |
|---|---|
| *Full* or *Slim* | The full band with its tabs, or one slim line for the library, a file, and a selection alike, which is {setting:ui.media_panel_band} |
| *Ratings* | The ratings on the band, which is {setting:ui.media_panel_ratings} |
| *Title Tags Set to Show Here* | The title tags marked to show in the panel, which is {setting:ui.media_panel_title_tags} |
| *Location* | *Library and Title Folder*, or the *Full Folder Path*, which is {setting:ui.media_panel_location} |
| *Summaries on the Tabs* | A short summary or a count beside each tab's name, which is {setting:ui.media_panel_tab_summaries} |
| *Media Managers and Servers* | A link to the title in each connection that has it, which is {setting:ui.media_panel_connections} |
| *TVDB, TMDB, IMDb, and MusicBrainz* | The site chips, which is {setting:ui.media_panel_ids}. *With the ID Numbers* adds each ID to its chip, and an ID longer than ten characters shows its first ten, with the whole ID in its tooltip |
| *Always Show Copy Buttons* | The copy buttons all the time, not just when you point at them, which is {setting:ui.media_panel_copy_buttons} |
| *Pin Open Across Selections* | The sheet kept open, as the pin beside it does, which is {setting:ui.media_panel_sheet_keep_open} |

{setting:ui.show_poster_in_detail}, {setting:ui.show_banner_in_detail}, and {setting:ui.title_tags_in_detail} on the same page set the poster, the artwork behind the band, and how the title tags fit. When a title's banner and fanart are missing or don't load, its poster shows behind the band instead, slightly blurred to soften the stretched picture. A title with no artwork at all, or whose every picture fails to load, shows a placeholder picture, and so does every title under *None*, except an album, which shows its artist's fanart whichever background is chosen.

When Plex, Sonarr, Radarr, Jellyfin, and Emby have no poster, backdrop, or banner for a title, it shows TVDB's or TMDB's if a connection to either is enabled, in the order {page:Settings.Connections} ranks them. The *Cast* tab does the same for an actor no other source has a photo of. A picture Tabularr hasn't fetched before is fetched one at a time with the posters of *Posters View*, so on a slow server it can take a few seconds to appear. Until it does, its frame looks as it does while any picture loads.

A season folder shows the season's own poster, and an episode file shows its season's poster with the episode's still behind the band. They come from Plex, Jellyfin, or Emby when one of them has the season or episode, and from TVDB or TMDB otherwise. When neither has one, the title's poster and artwork show instead.

For a title with data from TVDB, the band's first line ends with a credit linking to TVDB's site, because TVDB's terms ask for one wherever its data shows. The images have no separate credit, as in Sonarr and Plex, and {page:Settings.About} credits both providers.

## Columns in the panel

The *Episodes*, *Tracklist*, and *Files* panes, and the selection's *Files*, compare files in a small table of their own. Its *Columns* button chooses what it shows, separately from the *Media Table*'s [column preset](columns.md).

| Pane | Its columns are |
|---|---|
| *Episodes* and *Tracklist* | {setting:ui.media_panel_episode_columns} |
| A folder's *Files* | {setting:ui.media_panel_folder_files_columns} |
| The selection's *Files* | {setting:ui.media_panel_selection_columns} |

A short column, such as *Folder*, *Size*, or *Modified*, is as wide as its values and never wraps, and the file name takes the rest of the row. In a narrow window, a column that is empty in every row is left out, and its entry in *Columns* says so. It comes back as soon as one row has a value. A long file name is shortened in the middle, and hovering over it shows the whole name.

---

## With nothing selected

The library band shows the selected library's titles, files, and size on disk, and a shelf of the titles added in the last 30 days. Rest the pointer on a poster for a card about its title, and click it to open the title in the table. Once a card is open, sliding along the shelf shows the next poster's card at once, and sliding sideways from one poster into the next opens the first card too. Passing over the shelf on the way to the table opens nothing, however slowly. A title with no poster shows its initials. A title that only TVDB or TMDB has artwork for still appears on the shelf and behind the band. When the library has no background or banner to show, as a music library whose albums have only covers, the band shows a cover or a poster from the shelf, slightly blurred. A music library's band shows an album's artist fanart first, whichever background is chosen. The band draws the same placeholder picture as a title with no artwork when no title of the library has artwork, when every picture fails to load, or, in a library of movies or series, when the chosen background is *None*. When no title has artwork and no connection could supply any, the shelf says so and links to {page:Settings.Connections}. *Explore Library* opens a drawer of the library's statistics, by resolution, codec, language, and more, with a history of what was added. Its *Sources* section shows how many files MediaInfo analyzed, how many titles each media manager and media server holds, and how many movies and series TMDB and TVDB each matched, counting for each provider only the kinds the *Title Matching* section of {page:Settings.Metadata} requires it for, and clicking a count shows the files or titles it leaves out in the table. With the band set to *Slim*, the library band is one line with the library's name, its counts, the titles added in the last 30 days, the band options button, and *Explore Library*, and it leaves out the shelf, so the table stays where it is when you click a row or clear the selection. In a window narrower than 960 pixels the slim line leaves out the titles added, which the full band and *Explore Library* still show. The band options button sets the band back to *Full* from there.

![The Explore Library drawer on its overview](shot:stats-overview "Explore Library. A value opens the files it counts.")

Clicking a value in the drawer applies a temporary filter for the files it counts, as [Filters](filters.md#temporary-filters) describes.
