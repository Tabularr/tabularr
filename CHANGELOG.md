# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow the standard in
[docs/VERSIONING.md](docs/VERSIONING.md).

## [Unreleased]

### Added

- **Processing — Check the text of an image-based subtitle beside its images.** Tesseract misreads some
  words as other real words, which no spell checker notices. The new Spelling step of Edit Subtitles
  shows each line of a cue's image right over the same line of its text, so you see what was misread and
  correct it where you click. Check Spelling opens it from the row of each SRT file and SRT track that
  waits in Staged Files after Tabularr read it from images, and Spelling in the bar of Edit Subtitles
  opens it later, while the video still holds the image-based track. It corrects nothing by itself. You
  can go from Edit to Spelling and back with unsaved changes, and Undo works across both.
- **Processing — Replace All can leave longer words alone.** With Whole Words checked in the Edit step of
  Edit Subtitles, Find Next and Replace All take a text only where it is a whole word, so replacing `can`
  no longer changes `cannot`.
- **Tasks — Add Locking Tags keeps a series or movie to one release group, streaming service, or word.**
  It adds a tag such as `lock-mark` to the title in Sonarr or Radarr, and the release profile that
  requires MARK of every title with that tag, so later downloads come from the group most of its files
  have. A title you locked with a release profile of your own keeps that lock, and Tabularr never
  changes a profile you made. Each Sonarr and Radarr connection has a permission for it, *Allow Adding
  Release Profiles*, which is off until you turn it on. Add Release Group Tags and Add Streaming Service
  Tags still only tag.
- **Processing — Tabularr reads the language of subtitles in 27 more languages.** Check Actual Subtitle
  Language, the tasks that set the languages of undetermined subtitles, Embed Subtitles, and New
  Subtitles now read Afrikaans, Albanian, Azerbaijani, Belarusian, Bosnian, Breton, Esperanto,
  Faroese, Haitian Creole, Irish, Kazakh, Kurdish, Kyrgyz, Latin, Luxembourgish, Maltese, Maori,
  Marathi, Nepali, Norwegian Nynorsk, Pashto, Swahili, Tajik, Urdu, Uzbek, Welsh, and Yiddish. The
  language fields offer Faroese, Luxembourgish, and Pashto by name.
- **Tasks — Eight more tasks can wait for your approval.** Embed Subtitles, Add Blank Forced Subtitle
  Tracks, Mark Commentary Tracks, Set Languages of Undetermined Audio Tracks, Set Languages of
  Undetermined Subtitle Tracks, Remove Words from Track Titles, Name Tracks from MediaInfo, and Set
  File Titles from Media Titles wrote a new video in the place of the old one at once, whatever you
  had chosen. They have Finished Output in their Run Options now, so the new video can wait in Staged
  Files. Embed Subtitles leaves the subtitle files beside the video until you accept.
- **Settings — The Safety step of Setup asks whether new versions wait for you.** It shows Finished
  Output with its three choices, so you know from the start whether a task puts its new file in place
  at once.
- **Tasks — A script task can stage its output.** A script that declares `stagesOutput` has Finished
  Output in its Run Options.
- **Processing — The subtitles of a DVD folder are read.** A DVD keeps the language and the colors of
  its subtitles in its IFO files, such as `VTS_01_0.IFO`, and not in the VOB files that hold the
  video. When the IFO file is beside the VOB file, as in a DVD folder copied whole, Add SRT Files from
  Image-Based Subtitles now reads the VOB file's subtitles as text, and Convert to MKV keeps them in
  the MKV with their languages and colors. Each VOB file of a DVD that spreads one film over several
  then becomes an MKV of its own, where the task failed before because mkvmerge joined them. When the
  IFO file is missing, damaged, or from another disc, the task's result names it.
- **MediaInfo — Edit Tracks says where a codec it shows can be wrong.** A fast MediaInfo read can
  show DTS for a DTS-HD Master Audio track, so a file whose tracks can be wrong in this way says so
  above them. Read Detailed MediaInfo beside the notice reads it for every file in the list that
  waits for it, and changes only the codecs and details of those tracks, so your edits stay.

### Changed

- **Performance — The background service uses less memory.** It is the part of Tabularr that runs
  all day, and it now loads what a job needs once there is work for it rather than at its start. On
  a Debian computer with a small library, it held 116 MB of memory after its start rather than 139
  MB.
- **Performance — A task keeps most of its speed after an update that works MediaInfo values out
  again.** Tabularr then goes through every file once in the background, and a task beside that work
  took up to twice as long. The work now rests while a task runs. On a computer with 2 cores, a move
  of 3,000 files took 46 seconds beside it and now takes 30, where it takes 22 with nothing beside
  it. The work itself ends later when tasks run meanwhile.
- **Performance — Update Library Statistics and Rebuild Music Credits use less memory on a large
  library.** On a library of more than 500,000 files, Update Library Statistics held 17 MB rather
  than 61 MB for its counting, and Rebuild Music Credits 3 MB rather than 27 MB, in the same time as
  before.
- **Settings — Finished Output is in Safety, on Settings → General.** It was on Settings → Tasks. Its
  three choices are Automatic, which was named Install, Wait When Unsure, and Always Wait, and your
  choice is kept.
- **Tasks — Always Wait means always.** Fix Audio Sync Delay, Convert Dolby Vision Profile 7 to 8.1,
  and Remove Dolby Vision Layer still put files in place while the setting was at Always Wait. The
  stricter of the setting and a task's own value holds now, and a value you choose for one run or in a
  preset still wins. A preset that only holds the value its task had anyway follows the setting.
- **Tasks — A skipped file says whose new version it waits for.** The task's result and its row on the
  Task Dashboard say how many files a run skipped because an output of another task was waiting in
  Staged Files.
- **UI — Edit Tracks and Edit Subtitles say which edits do not wait.** With Finished Output at Always
  Wait, the note beside Apply says that new titles, languages, and flags of an MKV are written into
  the file right away, and that File History can restore the old ones.
- **Tasks — An HDR10+ video is cut exactly where FFmpeg can keep its metadata.** Split Multi-Episode
  Files and Trim at the Joins cut every HDR10+ file on keyframes. With the FFmpeg that Media Tools
  installs on Windows, and any other whose x265 encoder has HDR10+, Exact Cuts now cuts such a file at
  its cuts, and each frame it re-encodes keeps the HDR10+ metadata it had. With another FFmpeg the file
  is cut on keyframes as before, and the row says why.
- **Tasks — A split or a trim with Exact Cuts off says which frames it leaves out.** Many videos store
  the few frames before a keyframe so that they cannot be shown without it, so a cut there loses them.
  The row, Adjust Cuts, and Trim at the Joins now say about how many, and that Exact Cuts keeps them.
- **Tasks — Removes Files says what goes and what takes its place.** The tooltip of the red label in
  Run Task said the same for every task, that nothing takes the place of a file. Each task now has a
  sentence of its own, such as "Puts a new file for each episode in place of the original video,
  which goes to the trash." for Split Multi-Episode Files. A script task can word its own with
  `removesFilesTitle`.
- **Tasks — A run that renames title folders says how many it looked at.** Rename Title Folders to
  Match Media Manager and Rename Title Folders from Template end with both numbers, as in "2 of 12
  title folders would be renamed", in a dry run and in a real one.
- **Performance — Six sorts of the Media Table open five to nine times as fast on a large library.**
  Container Overhead, Languages (Audio + Text), Commentary Tracks, Forced Audio Tracks, Forced
  Subtitle Tracks, and SDH Subtitle Tracks are stored when a file's MediaInfo is read. On a library
  of more than 500,000 files, the first page of such a sort took 1.2 to 2.2 seconds and takes 0.2 to
  0.4 seconds now.
- **Performance — The Release Year chart and a sort by Year are faster where only TMDB or TheTVDB
  knows the years.** On a library of more than 500,000 files whose titles neither Sonarr, Radarr, nor
  a media server dates, the chart is counted in 0.3 seconds rather than 1.1, and a sort by Year takes
  half the time.
- **Performance — A library scan no longer has Unplaced Albums counted again.** The count is made
  again only when a scan writes or settles a read that a media manager owes.
- **Desktop — An update on Windows shows how far it is.** The window closed and nothing showed
  Tabularr until it was back, about a minute later on a slow computer. When you allow the installer
  yourself, a small window now shows its progress until Tabularr is back. It asks nothing and takes no
  keyboard from what you type. The update to this version is still started by the older one, so it
  shows no progress yet.
- **Desktop — An update that has only begun is no longer called finished.** The notification of
  Install Update says "Tabularr is updating", and the run says that Tabularr comes back by itself.
- **Tasks — Join Video Parts says before it joins that FLAC audio cannot be joined.** Parts with FLAC
  audio, and AVI parts with WMA audio, failed with "mkvmerge could not join the parts" after the task
  had started its work. They are left alone now, in a dry run too, and the row says what to do first.
- **Tasks — Convert to MKV says when an MP4 hides its start.** An MP4 can hold seconds at its start
  that a player leaves out, which an MKV would show, so the conversion is refused and the original
  stays. The row said only that the durations differ. It now says how many seconds the file hides.
- **MediaInfo — On Windows, Media Tools installs MediaInfo 26.12.** It leaves out the bitrates and
  sizes that FFmpeg copied from another file into an MKV, so such a track shows no size rather than a
  wrong one, and Rebuild Track Size Metadata still finds the file and writes the right ones. MediaInfo
  26.12 also names the container of an MP4 or MOV file differently and swaps the width and height of a
  video recorded upright. Tabularr stores both as it did before, whichever version reads the file, so
  your filters and file name templates find new files as they find the old ones.
- **Performance — Tabularr on Windows starts its work sooner.** Each task, and each part of the app
  that runs beside it, looked for FFmpeg, MediaInfo, and the other tools by asking the disk for every
  possible name in every folder of the system's `PATH`, which took about half a second where `PATH` is
  long. It now reads each folder once. A library scan on a computer without FFmpeg no longer starts
  PowerShell for each new file.
- **Performance — A new database is made in a tenth of the time.** The first start of a new install
  and Start a New Database wait less than before.
- **Performance — The Media page works out the names of its columns once.** It made them again
  several times for each page.

### Fixed

- **Tasks — Add Release Group Tags knows its own tag of a group with a dot in its name.** Sonarr and
  Radarr hold the group `E.N.D` as the tag `-e-n-d`, which the task did not recognize, so it tried to add
  the tag again on every run and could give the title a second group's tag.
- **Processing — The language of a short subtitle is read far more often.** Tested on texts of 20
  lines, about what a forced subtitle has, in the languages it already read, Tabularr is now sure of
  the right language in 9 of 10, where it was sure in 1 of 3. Close languages such as Danish and
  Norwegian, Croatian and Serbian, and Indonesian and Malay are told apart in shorter texts. After
  the update, New Subtitles reads its rows once again, and a row you ignored stays ignored.
- **Processing — A subtitle is no longer given the language next to its own.** Afrikaans was read as
  Dutch, Yiddish as Hebrew, Assamese as Bengali, and Tigrinya as Amharic, and a task could write that
  language into a file. A text in a language Tabularr does not read is now left alone.
- **Processing — An old subtitle that is not UTF-8 is read in its own letters more often.** Hebrew was
  read as Cyrillic unless the file name gave the language, and some Italian, Hungarian, and other
  Central European subtitles got wrong accents.
- **Docs — An old link into the manual still finds its heading.** When a heading of the manual or the
  guides got another name, a bookmark of its address opened the page at its top. An address with an
  earlier name now goes to the heading, on the website and in the app's help panel.
- **Tasks — A background job that cannot start no longer stops the others.** When a part of the
  background service could not start, the whole service did not start, and no schedule or folder
  watcher ran. Now the other parts go on, the Events page says which one failed and why, and
  Tabularr tries it again every minute.
- **Tasks — Exact Cuts no longer breaks the later parts of an H.265 MP4 on Windows.** With FFmpeg 9.1, which
  Media Tools installs on Windows, each part after the first of an H.265 MP4, M4V, or MOV showed a
  broken picture after its first seconds. A part that was split before this version is not mended: reject it
  in Staged Files, or restore the original from the trash, and split the file again. Parts of an MKV, a
  TS, and an M2TS, and H.264 parts, were right.
- **Tasks — A part or a stretch cut on a keyframe no longer starts with a broken picture.** With Exact
  Cuts off, a later part of many H.265, H.264, and MPEG-2 videos, and a stretch kept by Trim at the
  Joins, started with a few frames that need pictures from before the cut, which a player could show
  broken for about 0.16 seconds. Those frames are left out now.
- **Tasks — The subtitle file beside an exact part of an MP4 stands on its picture.** Its lines came
  0.08 seconds before the same lines inside the part. They now come at the same time.
- **Tasks — Adjust Cuts says beforehand that an MP4 is cut on keyframes for its start.** An MP4 that hides
  its first frames and has no keyframe in the next 15 seconds is cut on keyframes with Exact Cuts on, but
  the dialog said that it is cut exactly.
- **Processing — An MP4 with a timecode can be split, remuxed, and edited.** Every task that writes an
  MP4 or an M4V again failed on one with a timecode, which many cameras write, with "Could not find tag for
  codec none", or skipped it. The new file now has the timecode, and each part of a split has its own.
- **Processing — A copy of a MOV keeps how its timecode counts.** At 29.97 and 59.94 frames a second a
  timecode can leave numbers out to keep up with the clock. A copy lost that mark, so 01:09:40;10 read
  as 01:09:36:04, and an editing program placed the picture up to 3.6 seconds an hour off.
- **Processing — The bytes a failed edit leaves on a full btrfs disk are removed later.** btrfs refuses to
  cut off the last few hundred bytes an edit had added to an MKV while the disk is full. They did no harm
  and stayed for good. Tabularr now removes them once the disk has room.
- **Processing — A capital I that OCR read as a small L is repaired at the start of any common English
  word.** OCR reads "I want" as `lwant`, "It's" as `lt's`, and "Inspector" as `lnspector`. Repair Text
  Errors of the Fix tasks and the tasks that read image-based subtitles now write such words right, by
  a list of common English words, so a name such as `lwabe` stays as it is. The Text errors alert on
  New Subtitles counts them too, so Tabularr reads each subtitle on that page again after the update.
- **Processing — The French word ici that OCR read as `lvl` is written as ici.** Repair Text Errors
  wrote it as `Ivl`, which is no word. `lvl` that is short for level, as in `lvl 20`, stays, and so do
  abbreviations such as `lcd` and `ltd`, which became `Icd` and `Itd`.
- **Connections — Plex drops the old path of a renamed title soon after the rename.** Plex can go on
  listing a video at its old path when the library holds an identical copy of it. Tabularr now asks
  Plex about such a title a minute after the run, and has Plex scan the old folder when the path is
  still there. Before, that waited for the next Scan & Update. Titles without a copy cost Plex nothing
  more.
- **Connections — An album with new files leaves Tabularr together with the other albums of its
  artist.** After you delete an artist in Lidarr, an album whose new files a large Scan & Update was
  still reading stayed for one Scan & Update longer than the artist's other albums.
- **Tasks — Deep Scan & Update and both Get Latest tasks of TMDB and TheTVDB go on where they were
  stopped.** When a provider ends the run early, or you cancel it, the next run starts with the titles
  that were not reached and then goes round to the first one. Before, every run started from the first
  title, so the last titles of a large library could wait for many runs, although Get Latest from TMDB
  and Get Latest from TheTVDB said that the next run resumes. Each task keeps a place of its own, and
  so does a run of some folders.
- **UI — A poster on Title Matching that failed to load comes back.** When TMDB or TheTVDB does not
  answer for a moment, Tabularr asks for the poster again the next time you look, after a minute.
  Before, the poster stayed missing for six hours.
- **Tasks — Shorten the Title Folder keeps as many words as Shorten Long Titles does.** In a folder
  name such as `Starship!__2026__{tvdbid=1}`, where the separator is also the replacement for the
  parentheses, it could cut one word more than it needed to.
- **Connections — Deep Scan & Update notices a changed rating that holds a `|`.** Two different
  ratings of TMDB or TheTVDB could read as the same one when their text held that sign.
- **Processing — A power cut in the middle of an edit of an MKV is undone.** Edit Tracks and the
  other tasks that change an MKV where it stands could leave it with no tracks when the power went,
  or the system ended Tabularr, in the moment of the edit. Tabularr now writes the part of the file
  an edit changes to its own disk first. When it starts again, it puts a file whose edit had not
  finished back as it was, and Settings → Events names the file. A file that another program changed
  in the meantime stays as that program wrote it.
- **Library — A video restored from the trash has its subtitle tracks listed.** With List Embedded
  Subtitles on, a new video that went to the trash before a scan had read its tracks never had them
  on the New Subtitles page after its restore.
- **Tasks — A subtitle file beside a split part stands on its picture with Exact Cuts off.** The lines
  of the file beside each later part came about a tenth of a second before the same lines inside the
  part. Both now stand on the same picture.
- **Tasks — Every part of a split MOV has a timecode.** Only the first part kept the timecode of the
  file. Each later part now has its own, the file's plus the frames before the part.
- **Tasks — Fix IsStreamable works on a MOV file.** It failed with "The output is still not
  streamable", because Remux wrote the index of a MOV at its end. Fix AAC 5.1 Channel Layout and
  Repair Duration Mismatch put the index of a MOV at its start now too.
- **Tasks — Convert to MKV takes an H.265 MP4 that starts on no keyframe.** It counted the frames
  before the first keyframe as missing, though no player can show them and mkvmerge leaves them out.
  A file that lacks a frame after its first keyframe is still refused. The file's row says how many
  frames the MKV leaves out, and the same holds for Edit Tracks and Embed Subtitles when they convert a
  video.
- **Deploy — A stop or an update with a page open keeps Tabularr closed about 5 seconds less.** The
  live connection of an open page never ends by itself, so each stop waited 5 seconds for it and then
  wrote errors with long stack traces into the service's log, although nothing was wrong. The server
  now ends those connections itself, and the page connects again on its own. On a test computer a stop
  with a page open went from 5.2 to 0.4 seconds. A video or a download that is being sent still gets
  its 5 seconds.
- **Settings — A change you save while Tabularr compacts its database is answered at once.** While
  Optimize Databases compacted a large database, a save waited 30 seconds and then failed without
  naming the reason. Now Tabularr says that it is compacting its database, that nothing was
  saved or started, and to try again in a few minutes, and what you typed stays on the page. The API
  answers the same with status 503 and `Retry-After`. A save still waits, and is then made, when the
  compaction ends within its first 10 seconds. While only the runtime database is compacted, changes
  are saved as always and a task you start waits in the queue.
- **Tasks — Cancel Task works on Optimize Databases while it compacts, and says why it cannot cancel
  another task then.** The button failed after a long wait. It now ends the compaction at once and
  leaves the database as it was, and for another task it says that the task goes on and to press the
  button again in a few minutes.
- **Desktop — On Windows, Tabularr's window opens again after an update.** Install Update closed the
  window and never opened it again, so you had to start Tabularr yourself. Each window that was open
  now opens again once the update is done, in front of your other windows and on the page it showed,
  for everyone who is signed in to the computer. The update to this version opens it on the first
  page, because 0.3.0-beta does not remember the page.
- **Desktop — Tabularr's window comes back where it stood.** Its place and size were written only when
  the window closed by itself, so a window you had moved came back at its earlier place after an
  update, a power cut, or a sign-out. They are now written a moment after you stop moving or resizing
  it, for each open window.
- **Desktop — An update on Windows no longer waits for a person who signed out.** When several people
  were signed in and one signed out during the update, Setup waited 30 seconds for that person's tray
  icon and 30 more for their window before it was done.
- **Desktop — A maximized window gets its earlier size back.** After an update or a power cut, a
  window that comes back maximized still has the size it had before, and a minimized one comes back
  where you can see it.
- **Settings — Before You Update on the Updates card has the size of the text around it.** Its title
  and its list were larger than everything else on the card, and a long list has more space between
  its entries now. A few values on the About and Developer pages, which were larger than their rows
  too, have the size of the rest.
- **Tasks — A folder rename that is stopped halfway finishes by itself.** When Rename Title Folders to
  Match Media Manager was canceled or stopped right after Sonarr or Radarr moved a folder, the title
  stayed at its old folder in Tabularr until the next library scan. The title and its files now get
  the new folder within a minute, or as soon as the database takes the change and Sonarr or Radarr has
  moved every file.
- **Tasks — Reorder Files always renames the files you set.** For a series no media manager manages,
  a restart in the moment after you chose the episodes kept your choices and started no rename.
  Tabularr now queues the rename once it runs again, also when the folder of the series was renamed or
  moved in the meantime.
- **Tasks — A restart holds the tasks Tabularr had queued by itself for five minutes too.** A task
  that still waited when Tabularr restarted could start in the first minutes after the restart. It
  now waits as the others do, and a task you started keeps its start.
- **Processing — A subtitle track you checked is checked again when its video comes back.** In New
  Subtitles, a track without an ID of its own, as in an MP4, waited after you restored a version that
  a task had retimed or cut, although you had checked it in that very version. A check that an earlier
  version of Tabularr made without a record of the track's place still leaves the track waiting.
- **Processing — The update deletes the subtitles that Tabularr's own tasks had listed in New
  Subtitles.** 0.2.0-beta listed them, and the page has left them out since 0.3.0-beta, which made the
  count in the top bar slow where there were thousands. A subtitle that you checked or ignored stays.
- **Tasks — A clock set back does not hold a task that waits for the first five minutes.** On a small
  computer that finds the time only after it started, such a task waited for as long as the clock
  went back.
- **Performance — An ffprobe that hangs holds a library scan once.** The scan waited 45 seconds for
  each MKV file whose statistics it asked ffprobe about. After the first such wait it now leaves the
  other files to be read in the background, and its log says so.
- **Deploy — An update that was interrupted goes on as soon as Tabularr starts again.** When Tabularr
  was stopped just after a database update began and started again within 15 seconds, the update page
  stood still for up to a minute.
- **Deploy — An update of a Linux package whose last step fails starts the new version all the same.**
  The old server ran on with its program replaced, so its pages opened and every task failed or stayed
  at starting. The `.deb`, the `.rpm`, and the Arch package now restart the service then too. When the
  service cannot start, or the system allows no restart, the package manager's output says why and
  gives the command that puts it right.
- **Deploy — A webhook that arrives while pacman replaces Tabularr's files is no longer lost.** For
  about two seconds of an update on Arch Linux the web server answered 404 to every request, and
  Sonarr, Radarr, Lidarr, and Bazarr send a webhook once. Tabularr now keeps such a webhook and
  takes it up when the new version has started. It helps updates from this version on. The same
  holds when pacman was ended partway and the program's files are missing until you update again,
  and the update after it restarts the server that still runs.
- **Deploy — No task starts while `brew upgrade` replaces Tabularr.** A task that started in the moment
  between the new version's install and the restart was stopped or failed, because Homebrew deletes
  the old version's files. It now waits and starts on the new version.
- **Deploy — The install report says which computers a firewall rule turns away.** A ufw rule that
  denies one network made the report say that other computers cannot reach Tabularr, even while a
  computer on a VPN had it open. The report now names the network, says that computers of other
  networks may reach Tabularr, and does the same for firewalld. It names the network also when the
  report shows an address that computers do reach, such as that of a VPN.
- **Deploy — An update of the `.deb` leaves a service stopped that you had stopped.** It started the
  service again, while an update of the `.rpm` and the Arch package leaves it stopped.
- **Deploy — `dnf` no longer says "remove failed" for files of retired tasks.** An update of the `.rpm`
  deleted them before `dnf` came to do so. Nothing was wrong, and the lines are gone.
- **Tasks — Stopping Tabularr while a task runs no longer writes a warning about a canceled task.** The
  stop and the task both recorded the cancel, and the second one was a row on the Events page.
- **Performance — The first jump far down the Folder view after a scan is quick again.** In a large
  library, the first jump to the end of the *Folder* view after a scan or any other change walked
  every folder before it showed a row. It now shows the rows from the folder counts the scan kept,
  and the walk runs once they are on the page.
- **Connections — A media server that never lists the renamed files no longer says All correct.** After
  files of a series took other episode numbers, a server that was not asked to scan its library, or
  that had not scanned it yet, could say *All correct* on the *Episode Matching* card, although it
  still listed the files by their old names. Its cell now counts each such file as missing, as the list
  that opens from it does, and *Media Server Matching* and the notifications name none of them as the
  wrong episode. The count is right again by itself once the server lists the files.
- **Connections — An Emby or Jellyfin library that uses both TheTVDB and TMDB is read from the one it
  puts first.** The *Episode Matching* card took every such library for one that reads TMDB, so it said
  that TheTVDB's orders cannot be set there. An Emby library that uses neither is no longer taken for
  one that reads TheTVDB.
- **Connections — Tabularr no longer adds an artist you deleted in Lidarr.** When you deleted an artist
  in Lidarr and kept the files, the next rescan Tabularr sent by itself, such as after it changed a
  file in the artist's folder, had Lidarr add the artist again. *Ask Connections to Rescan*, when you start it,
  still lets Lidarr add artists.
- **UI — A card in an old tab no longer says Saved for a series that was merged.** After a series was
  merged into another title, or lost its last file, *Set in Tabularr* and *Undo* on its old card said
  that the order was saved or undone, and nothing changed. The card now says that the series holds no
  files any more, and keeps nothing.
- **Connections — A media server that is off no longer shows renamed files as missing.** After files
  of a series were renamed, a server that did not answer said "1 missing" on the series' *Episode
  Matching* card, though Tabularr had not read it since. Its cell now says *Not read yet*, and its
  tooltip says why and when Tabularr tries again. The count is back once the server answers.
- **Connections — A media server that stays off keeps saying Not read yet after a rename.** After 14
  days, the *Episode Matching* card showed the count from before the rename again, such as "1 missing".
  It now says *Not read yet* until the server answers. *Media Server Matching* and the notifications
  no longer name the series meanwhile for files Tabularr could not ask the server about.
- **Connections — Tabularr knows when Jellyfin reads its episodes from TMDB.** Jellyfin gives such
  episodes only a TVDB ID, so Tabularr took it for a server that reads TVDB. *Episode Matching* put
  Jellyfin on TVDB's orders and asked you to put TMDB first, where it already was. The next sync of
  Jellyfin corrects it.
- **Connections — A server that lists no episode of a series no longer says All correct.** An *Episode
  Matching* card said *All correct*, and its dialog said that the server shows every file right, when
  Jellyfin had not listed a new series' episodes yet. Both now count the files as missing.
- **Connections — The dialog of wrong files reads the server each time you open it.** It could list
  files as wrong that the server already showed right, because it drew an earlier read.
- **Connections — The dialog of wrong files names steps that work.** It suggested *Rename Files to
  Episode Order* where the media server numbers the episodes in another way, and a metadata refresh in
  Emby, which reads the wrong episodes again. For Emby it now names *Identify*.
- **Connections — Setting an order in a Jellyfin that reads TMDB no longer warns about right files.**
  The run said that Jellyfin still showed files elsewhere when it showed them right, and the dialog
  said that Jellyfin does not offer an order it does. *Closest Order of Each Series* now finds that
  order there too.
- **Connections — An Episode Matching card counts what the server shows after you set an order.** An
  order that leaves files wrong kept the old count until the next sync, such as "1 not known" in place
  of "11 wrong".
- **Connections — A rename no longer changes which files are marked wrong before a server is read.**
  The marks under *Media Server Matching* were judged again at once, by what the server showed before
  the rename.
- **Library — A card left open in an old tab no longer acts for another order.** On an *Episode
  Matching* card, *Rename Files to Episode Order* and *Write .plexmatch Files* started for the order in
  use at that moment, even if the card showed another one, and *Undo* took back an order you had chosen
  since in another tab. The card now starts nothing, shows the order as it is, and says so.
- **Processing — A subtitle file beside a restored video waits for a check like the others.** A
  subtitle file you had checked with the video a task made stayed checked when you restored the
  earlier video. It now waits in *New Subtitles* unless you checked it with the restored video.
- **Library — Names with a backslash work in two more places on Linux and a Mac.** A task limited by
  title tags found no file in a folder such as `AC\DC`, and a cue sheet that names `AC\DC.flac`
  matched no file.
- **MediaInfo — A file MediaInfo 26.12 cannot open is still read with ffprobe.** That version reports
  such a file as an error, where earlier versions gave an empty answer, so a read outside a library
  scan failed instead of asking ffprobe.
- **Deploy — Every message of the Windows uninstaller has Tabularr's name.** The last one, which says
  what happened to your data, had the title Uninstall. Its title is now Tabularr Uninstall, as on the
  messages before it.
- **Tasks — A preset opens at once from Edit Tracks with many files.** The preset builder compared
  each file in the list with every one before it, so 300,000 files took about 45 seconds. It now reads
  only as many as it shows samples of.

### Security

- **Desktop — The Tabularr window uses Tauri 2.13.** On Linux it leaves behind an old version of the
  GLib library's bindings with a known memory fault in a part the window never used, and two libraries
  that nobody maintains any more.

## [0.3.0-beta] - 2026-12-23

0.3.0-beta adds 34 new tasks, reads image-based subtitles as text, edits subtitles cue by cue beside
the video, reads the subtitles inside an MKV without reading the whole video, and installs its own
updates on the Mac and on Linux. It is a minor version because it adds features and changes the
database. The new tasks are:

- For subtitles: Add SRT Files from Image-Based Subtitles, Add SRT Tracks from Image-Based Subtitles,
  Convert Image-Based Subtitles to SRT Files, Convert Image-Based Subtitles to SRT Tracks, Add SRT
  Tracks from ASS or VTT Subtitles, Edit Subtitle Files, Edit Embedded Subtitles, Edit Subtitle Tracks
  in Staged Files, Set Languages of Undetermined Subtitle Files, and Set Languages of Undetermined
  Subtitle Tracks.
- For audio: Add AC3 Track from DTS or TrueHD, Add Stereo AAC Track, Mark Commentary Tracks, and Set
  Languages of Undetermined Audio Tracks.
- For video: Convert Dolby Vision Profile 7 to 8.1, Remove Dolby Vision Layer, Name Tracks from
  MediaInfo, and Set File Titles from Media Titles.
- For music: Write ReplayGain Tags and Embed Cover Art in Music Files.
- To find problems: Find Duplicate Episode Files, Find Duplicate Movie Files, Find Interlaced Videos,
  Find Low Bitrate for Resolution, Record File Checksums, and Check Files Against Checksums.
- For folders and leftover files: Rename Title Folders from Template, Move Episodes into Season
  Folders, Remove Empty Title Folders, and Remove Release Leftover Files.
- For Tabularr itself: Compress Update Backups, Finish Stopped Renames, Rebuild File Added Dates, and
  Save Posters.

### Before You Update

- **Deploy — Install 0.3 the way you installed 0.2, and later versions install from the Updates
  card.** Install Update for the Mac app and the Linux packages comes inside this version, so it
  cannot install this version for you. Install the new package on Linux, or put the new app in place
  of the old one on a Mac, once more. From then on, Install Update on Settings → Status does it. On
  Windows, 0.2 can already download this version from Settings → Status, and a Windows service that
  runs with administrator rights installs it too.
- **Performance — The update keeps Tabularr closed for about two and a half minutes on a library of
  more than 500,000 files.** On such a library and a computer with 4 cores and 6 GB of memory, the first page
  opened 142 seconds after the update started. 112 of them went to the backup that the update makes
  first, so a slow disk makes it longer. A library of 20,000 files on a computer with 2 cores and 2
  GB took 12 seconds. Leave the computer on until the pages open again.
- **Tasks — Two subtitle tasks have new names, and a script that starts one by its handle uses the
  new one.** Convert Embedded ASS to SRT is now Convert ASS Subtitles to SRT Tracks, and Convert
  Embedded VTT to SRT is now Convert VTT Subtitles to SRT Tracks. Your presets, schedules, triggers,
  and API calls that name a task by its key need nothing. A command line or a script that starts one
  by its handle, such as `--run convert-embedded-ass-to-srt`, uses the new handle, such as
  `convert-ass-subtitles-to-srt-tracks`.
- **Tasks — Extract Audio extracts only English tracks by default.** A new run of Extract Audio
  works on English tracks, `en` and `enm`, rather than on every language. Your presets, schedules,
  and triggers of it keep doing what they did. A script that starts it through the API without
  naming Track Languages to Extract gets English, and one that wants every language sends an empty
  list.
- **Tasks — A script task that starts FFmpeg itself names the format of its output.** The path
  Tabularr gives a script's output ends in `.tabularr-part` after the output's own extension, such
  as `.Movie.a1b2c3d4.mkv.tabularr-part`, so no media server reads the file while it waits. A script
  that runs FFmpeg or mkvmerge through `CommandRunner` needs no change. A script that starts FFmpeg
  in another way adds the format, such as `-f matroska`, because FFmpeg chooses it by the last
  extension.
- **Tasks — Auto-accept Output is now Finished Output, and the API and the command line take its new
  values.** A launch, a preset, a schedule, or a trigger sent through the API names the option
  `finished_output` with `install`, `always-wait`, or `wait-when-unsure`, and the command line takes
  `--finished-output` with the same values. A script that still sends `auto_accept` or
  `--auto-accept` is refused, so change it before you update. Every value Tabularr saved, in
  Settings, presets, and schedules, moves to the new option by itself and keeps what it did.
- **Security — You sign in to Tabularr once more after the update.** Each installation now names its
  sign-in cookie by a key of its own, so two Tabularr servers that you open in one browser under one
  address, such as two containers on one NAS, keep a sign-in each. The old cookie no longer counts,
  so every browser shows the sign-in page once. An installation that asks for no sign-in shows its
  pages as before.
- **API — `tasks.queued` in the system summary no longer counts a task set to start later.** A run
  that waits for a start time set on it, such as a scheduled task that starts at midnight, is
  counted in `tasks.queued` of `GET /api/v1/system/summary` only once that time comes. A Homarr,
  Dashy, or Homepage tile that shows the field therefore shows fewer waiting tasks.
- **Library — Metadata Matches no longer lists moved titles.** The Title: Moved view, Keep as One
  Title, and Keep Both are gone, because a library scan now merges a title whose folder moved by
  itself. The first scan after the update merges a pair that waited there when its files moved in
  the last 7 days, and an older pair stays two titles. A pair you kept apart with Keep Both is never
  merged.
- **Tasks — Seven tasks no longer do extra work by default.** A new run of Check Actual Subtitle
  Language copies no flagged track to the trash, the two tasks that convert ASS and VTT tracks clean
  nothing, and Fix Embedded Subtitles and Fix Subtitle Files neither clean nor remove
  advertisements. Remove Words from Track Titles leaves the title of the file itself, and Replace
  Special Characters in Filenames keeps accented letters. Your presets, schedules, and triggers of
  these tasks keep doing what they did. A script that starts one of them through the API without
  naming the option gets the new default.
- **Processing — Saved language lists at an English default gain `enm`.** The update adds `enm`
  beside `en` to every preset, schedule, and waiting run whose language list was exactly the old
  default of its task, and every other list stays as it was. A subtitle tagged or named `enm` now
  counts as Middle English rather than as undetermined. So if a Subtitle Languages to Clean list of
  your own holds `und` but not `enm`, add `enm` to it to keep cleaning such subtitles.
- **Connections — After the update, the tags in Tabularr decide the tags of each linked
  connection.** The first Sync Title Tags after the update gives each linked connection the tags
  each title has in Tabularr, unless its link only pulls. A tag the connection lacks is added there,
  and a tag it holds that the title does not have here is taken off there. If you changed tags in a
  connection since it last synced, bring them here before you update: run Get Latest from Plex,
  Jellyfin, or Emby for a media server, and then Sync Title Tags.
- **Settings — The database holds your libraries and connections, and config.json no longer does.**
  The first start after the update moves them there by itself. Tabularr also writes a copy of them
  to `libraries-and-connections.json` in the data folder, which a new database reads if you lose the
  old one. A change you make by hand to either file changes nothing, so make every change on the
  Settings → Libraries and Settings → Connections pages. If the move would take many files out of
  the Media table, Tabularr keeps the libraries it had and says so on the Settings → Status page.
- **Connections — Unlinking a connection tag and deleting a rule leave the titles their tags.**
  Before the update, unlinking took off the tags the link had brought in, and deleting an Auto
  Tagging rule took off the tags it had given. Now the titles keep them, so remove the tag from the
  titles when you want it gone.
- **Processing — Split Multi-Episode Files splits files it left whole before.** It now also cuts at
  a nearly black screen and at a scene change during a silence, and such a cut can lie inside an
  episode. At Finished Output's default for this task, Always Wait, the parts wait in Staged Files
  as before. If a preset of yours, or a script that calls the API, runs this task with Install, set
  it to Wait When Unsure to check these parts before they replace the original.
- **Settings — Tabularr needs at least 1 GB of memory, and Settings → Status says so on a server
  with less.** With 512 MB of memory, a first library scan of 2,000 videos runs out of memory and
  fails. A server or container with less than 1 GB, which the pages called enough before, shows the
  warning "Less memory than Tabularr needs" after the update. Give it 1 GB, or 2 GB to be
  comfortable.

### Added

- **Tasks — A script task can ask whether a time limit or a Stop ended a read.** `WorkStops` joins
  the classes a script task may use, so a task that goes on after a failed read can end the file as
  stopped rather than decide something from a read that never finished.
- **Tasks — Split Multi-Episode Files cuts each part exactly at its cut.** A part could start only
  on a keyframe, up to several seconds from its cut. With the new Exact Cuts option, on by default,
  each part starts on the frame at its cut, and only the few seconds up to the next keyframe are
  re-encoded. It works for H.264 and H.265 video, and it keeps HDR10 and Dolby Vision profile 8. An
  AVI, a WMV, a VOB, an MPG, an interlaced video, and a file with a track such as teletext are cut
  on keyframes as before, and the file's row says why.
- **UI — Set Episode Order for one series has Dry Run.** The dialog that a series' card under
  Episode Matching opens has Dry Run beside Set Order. It compares the series with the order you
  chose, writes the result to the task's log, and changes nothing.
- **Tasks — Run Task labels a task that removes or replaces tracks, or removes files, in red.**
  Removes Tracks, Replaces Tracks, and Removes Files stand beside the effect of a task that can do
  so, such as Remove Subtitle Tracks, a Convert task, or Move to Trash. Each tooltip says what
  happens. The Irreversible label is red now too.
- **Tasks — Run Task's search finds a task by words its name does not hold.** A search for OCR finds
  the tasks that read image-based subtitles, demux finds Extract Audio and Extract Subtitles, and
  hardsub finds Cover Burned-in Subtitles. The task lists of Schedules, Triggers, and Task Presets
  and the website's search find them the same way.
- **Library — A file named by its air date finds its episode in a series Sonarr doesn't manage.** A
  daily series' file such as `Show - 2024-03-06 - Title.mkv` goes on the episode that TVDB or TMDB
  lists on that date, so it gets that episode's title, and Rename from Template names it like any
  other file. When several episodes aired on that date and the title does not tell which, its match
  is marked Review, and you choose the episode in Choose Episodes. The update places the files
  already in your library in the background.
- **UI — Four columns say what a file holds, and find files by it.** Episodes in File counts the
  episodes or tracks one file holds, so a filter for more than 1 finds every file that holds
  several. File Versions counts the versions a file has had, the current one included. Part Number
  says which part a file is when an episode or a movie is split into several files, and Belongs to
  Video names the video that a subtitle, an NFO file, or an image goes with. Each is in Calc: File,
  and each works as a filter, a sort, and a column.
- **Processing — Edit Subtitles edits the subtitle tracks inside a video, and WebVTT and SSA
  subtitles too.** The Edit step opens an SRT, ASS, SSA, or WebVTT track of an MKV, MP4, M4V, or MOV
  video, and saving writes your cues into the track. The track keeps its name, language, flags, and
  place, and everything else in the video stays as it was. A track in a copy that still waits in
  Staged Files can be edited there before you accept it, and the video in your library stays as it
  is until you do. A subtitle keeps its format, its styles, and each cue's position.
- **Tasks — Every task that writes subtitle tracks into a video lists them for View, Compare, and
  Edit.** Staged Files and the task monitor's Files menu name each track such a task wrote. View
  shows its text, Compare shows it beside the track it was made from, and Edit opens it in Edit
  Subtitles. A subtitle file that waits in Staged Files is compared from the task monitor in the
  same way.
- **Library — Rename Title Folders from Template and Rename Title Folders to Match Media Manager
  keep watch history.** Their new Keep Watch History option starts on, as in Rename Files to Episode
  Order. Jellyfin and Emby take a series whose folder was renamed as a new series with no watch
  marks, so Tabularr saves the marks of every account before the first folder moves and puts them
  back once the server lists the new folder.
- **Tasks — Add SRT Tracks from ASS or VTT Subtitles adds an SRT track and keeps the original.** It
  converts each ASS or VTT track inside an MKV or MP4 to SRT and adds the SRT track right after it,
  so a TV that shows only SRT and a player that draws ASS both have a subtitle. The new track is not
  the Default unless Use as Default Track is on, and a second run adds nothing twice.
- **Tasks — Run Task names a tool or a model a task needs that is not installed, and a run that
  would be blocked on every file stops at its start.** A task's row in Run Task names what is
  missing and where to install it, such as the Tesseract English model or the speech language model.
  A run in which every file needs what is missing stops before its first file with one sentence that
  says so, and a run in which only some files need it works on the rest.
- **Tasks — A canceled run offers Run Again, and blocked files offer Retry Blocked.** Run Again, in
  the Task Monitor and on the run's row, runs the whole task again on the same files and options.
  Retry Blocked runs only the blocked files again, such as the files a missing language model
  blocked, once you have installed it.
- **Backup — Settings → Backups lists the files Tabularr set aside, each with Delete.** Going back
  to an older version, or restoring a backup when the database does not open, moves the database or
  `config.json` you had aside rather than deleting it. A list under the backups now shows each such
  file with its date and its size. Delete asks first, and Tabularr never deletes one itself.
- **Deploy — Install Update installs a new release on the Mac app and the Linux packages.** On
  Linux, the .deb, the .rpm, and the Arch Linux package install a small updater that checks the
  signed release list and installs only a newer release. The Mac app downloads the new version,
  checks its signature and Apple's notarization, and comes back the way it was. On Windows, a
  Tabularr service that has no administrator rights now asks a person signed in to the computer to
  allow the update. Docker, Podman, and Homebrew keep their own commands.
- **Deploy — The Updates card lists what the versions you skip ask before you update.** When a
  version between yours and the new release has a Before You Update entry in its release notes, the
  card lists its title above the install button, oldest version first, and the confirmation asks you
  to read it.
- **Deploy — An update keeps config.json as it was beside its backup.** Before an update changes
  anything, Tabularr keeps a copy of config.json in the backup folder, beside the backup of the
  database. Installing an older .deb puts that copy back by itself, and the manual's Go Back to an
  Older Version gives the commands for every other kind of install.
- **Deploy — An update that fails at the same step three times stops and says how to go back.** The
  Updating the Database page no longer tries the same step again and again. After the third try it
  says at which step the update stopped, what went wrong, and how to install the version you had
  again. A Try Again button gives the update three more tries once the cause is gone, such as a full
  disk.
- **Deploy — The update log gives each step's time and memory.** Each step of a database update
  writes how long it took and the most memory it used. When an update runs out of memory or time,
  the log, the Events page, and the Updating the Database page name the step and say so in words.
- **Backup — Restore Backup shows its progress, and closing the page does not stop it.** Restore
  Backup on the pages Tabularr shows when it cannot open its database now works in the background
  and shows each step, with a bar for the copy. The app opens by itself when the restore is done,
  and a restore that fails says what to do.
- **Security — The recovery code field gives the command that reads the code.** On another computer,
  the page that restores a backup gives, under the Recovery Code field, the command that reads the
  code on this install, with its real path and a Copy button.
- **Library — An OptimFROG file has its length, channels, sample rate, and bit depth.** MediaInfo
  reads nothing from an OptimFROG file, so a library scan now reads them from the file itself, with
  its tags, and the Media Table shows them as it does for any other music file.
- **Tasks — Undo takes back eight more tasks.** They are Move Files, Import Files when it moved the
  files, Move Episodes into Season Folders, Shorten Long Paths for Windows, Rename Subtitle Files,
  Rename from MediaInfo, Replace Special Characters in Filenames, and Set Languages of Undetermined
  Subtitle Files. Undo is on the run's row of the Tasks page and in its task monitor. Undo Move puts
  each file back in the folder it came from, and Undo Rename gives each file its earlier name back.
  A file it leaves is named with the reason.
- **Processing — Split Multi-Episode Files says when a file may hold fewer episodes than its name
  gives.** When a file runs much shorter than its episodes should, and about as long as fewer of
  them, its row says how many episodes it may hold. The sentence changes no cut.
- **Tasks — Four new tasks read image-based subtitles as text.** Tabularr reads the PGS subtitles of
  a Blu-ray copy, the VobSub subtitles of a DVD copy, and the DVB subtitles of a TV recording with
  Tesseract, in twelve languages. Add SRT Files from Image-Based Subtitles writes each as an SRT
  file beside the video, and Add SRT Tracks from Image-Based Subtitles adds it as a track inside the
  video. Convert Image-Based Subtitles to SRT Files and Convert Image-Based Subtitles to SRT Tracks
  do the same and remove the image-based tracks. Every result waits in Staged Files, because
  Tesseract misreads some cues, and you can correct it in Edit Subtitles.
- **Settings — Tesseract and its language models are on Settings → Media Tools.** Install beside
  Tesseract downloads its English model, and Install beside Other Subtitle Languages downloads the
  models of eleven more languages. The Debian and RPM packages recommend Tesseract, the Arch package
  lists it as optional, and the container image includes it. The report that a Linux package prints
  at its install names it when it is missing. On Windows and macOS the page says how to install it.
- **Tasks — Set Languages of Undetermined Audio Tracks gives an undetermined audio track its
  language.** It sets the title's original language when Sonarr or Radarr confirms it. With the
  speech language model, about 200 MB, which you install on Settings → Media Tools, the task also
  listens to the speech of each track and sets the language it hears, such as a dub's. A track whose
  signs name different languages is left and listed with each.
- **Tasks — Settings, Subtitles holds Strings to Keep and Strings to Remove for every subtitle
  clean.** A cue that holds a string you save there is kept, or removed, by every task that cleans
  subtitles and by the Clean step of Edit Subtitles. Always Keep and Always Remove in Edit Subtitles
  now add a cue's text to these lists.
- **Tasks — Convert Dolby Vision Profile 7 to 8.1 and Remove Dolby Vision Layer.** Convert Dolby
  Vision Profile 7 to 8.1 rewrites the Dolby Vision of a UHD Blu-ray copy as profile 8.1, which most
  televisions, streaming boxes, and media players play. Remove Dolby Vision Layer takes the Dolby
  Vision data out and keeps the HDR10, HLG, or SDR picture under it, for players that show Dolby
  Vision badly. Neither re-encodes the video, and a file that would lose its enhancement layer waits
  in Staged Files by default. Both use dovi_tool, which the Media Tools page of Settings installs.
- **Processing — Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD add a track that more
  players and sound systems play.** Add Stereo AAC Track adds a stereo AAC track made from a video's
  main audio track, for TVs, phones, and browsers that cannot play the main track. Add AC3 Track
  from DTS or TrueHD adds an AC3 track, for TVs and soundbars that cannot pass those formats to the
  speakers. Every other track is kept as it is.
- **Processing — Mark Commentary Tracks sets the commentary flag on commentary audio tracks.** A
  track whose title names a commentary, such as "Director's Commentary", is marked, so a player
  never picks it as the main audio. The Default track, the only audio track, and a title such as "No
  Commentary" are left and listed with the reason.
- **Tasks — Trim at the Joins cuts a stretch out of a joined file that waits in Staged Files.** The
  button, in the row's Outputs, opens a timeline of the joined file with a line at each join. Add a
  mark on each side of a stretch, such as a recap or credits that one part repeats, clear its Keep
  box, and Apply joins the parts again without it. The subtitles and the chapters move to match.
- **Tasks — Write ReplayGain Tags and Embed Cover Art in Music Files are new.** Write ReplayGain
  Tags measures each song and each album and writes the result into the music files, so a player
  plays them all at the same loudness. Embed Cover Art in Music Files writes each album's cover into
  its music files, for players and devices that read no image beside the music. Both keep the audio
  and every other tag as they are.
- **Tasks — Remove Release Leftover Files moves the files a release brought that nothing reads to
  the trash.** It takes files such as `.txt`, `.url`, `.exe`, `.nzb`, and `.par2`, and a sample
  video no longer than five minutes that no media manager or media server lists. NFO files,
  subtitles, pictures, music, disc images, and playlists always stay. You start it yourself, never a
  schedule or a trigger, and a dry run lists each file with a check box first.
- **Tasks — Remove Empty Title Folders removes series, season, and movie folders that hold no
  file.** A folder that holds only files Windows, macOS, or a NAS writes by itself, such as
  `Thumbs.db` or `.DS_Store`, counts as empty, and any other file keeps it. Each media server gets a
  library scan of the folder that held a removed one.
- **Tasks — Move Episodes into Season Folders moves each episode that sits loose in its series
  folder into the folder of its season.** The episode keeps its file name and takes its subtitles
  along. The season folder the series already has is used, and a new one is named by your Season
  Folder Format. A series that Sonarr keeps without season folders stays as it is.
- **Tasks — Record File Checksums and Check Files Against Checksums find files damaged without a
  word.** Record File Checksums reads every byte of each video, audio, disc, and subtitle file and
  records its checksum. Check Files Against Checksums reads each file again and lists it as Damaged
  when its content changed while its size and modified time did not, which a failing disk or faulty
  memory does. A file a program changed is listed as Changed, and a renamed or moved file keeps its
  checksum. Both can work through a large library over several nights.
- **Tasks — Four new tasks set the languages of undetermined subtitles and the titles of tracks and
  files.** Set Languages of Undetermined Subtitle Files adds the language to the name of a subtitle
  file that names none, and Set Languages of Undetermined Subtitle Tracks tags a track inside a
  video, an image-based one too once Tesseract is installed. Both write a language only when the
  text reads clearly as one, and list the rest for you to choose. Name Tracks from MediaInfo titles
  the audio and subtitle tracks, such as English 5.1 DTS-HD MA. Set File Titles from Media Titles
  replaces the release name often stored inside a video with its episode or movie title.
- **Tasks — Cover Burned-in Subtitles can wait in Staged Files.** With Finished Output at Always
  Wait, the cover waits beside the subtitle, and no file changes until you accept it. Open in Edit
  Subtitles, in the row's Outputs, opens the Cover step with the run's options.
- **Tasks — Four new tasks find low bitrates, interlaced videos, and duplicate files.** Find Low
  Bitrate for Resolution lists videos whose bitrate is under the lowest you set for their
  resolution. Find Interlaced Videos lists videos that MediaInfo reads as interlaced. Find Duplicate
  Episode Files and Find Duplicate Movie Files list the files of an episode or a film that you hold
  more than once, and leave out a copy at another resolution, in HDR, or of another edition, because
  you keep those on purpose.
- **Tasks — A file that waits in Staged Files can be adjusted before you accept it.** Keep Tracks
  lists each track a task removed and keeps the ones you check. Choose Parts joins the parts you
  check in the order you set, Open in Edit Subtitles opens the subtitle on the task's own step, and
  Open in Edit Tracks opens the track editor with the run's edits. Each runs the task again and
  replaces the file that waits only once the new one exists.
- **Tasks — Adjust Cuts moves, adds, or removes the cuts of a split that waits in Staged Files.**
  The button in the row's Outputs opens a timeline of the original with the cuts, the black screens,
  and the chapter marks. Drag a cut, step it by a frame or a second, or move it to a black screen,
  and a small preview shows the picture the next part starts on. You also choose the episode each
  part becomes. Apply splits the file again with your cuts.
- **Tasks — Choose Where to Cut sets the cuts of a file Split Multi-Episode Files skipped.** A file
  that the task leaves whole because it finds no break offers it on its row in the task monitor. The
  right-click menu of a video offers the same timeline under Edit as Episode Cuts.
- **Tasks — Run Again with Other Options runs a staged file's task again.** The button in a Staged
  Files row's Outputs opens Run Task on the original with the options of the run that staged it. The
  new output replaces the one that waits only once it exists, so a run that fails leaves the old one
  as it was.
- **Processing — Edit Subtitles lets you change a cleaned or fixed subtitle by hand, and edit its
  cues in a step of their own.** In the Fix step, Undo on a change leaves that one change out, and
  in the Clean and Fix steps the pencil on a cue edits its text in place. The new Edit step opens a
  table of the cues beside the video, where you change text and times, split, merge, insert, and
  delete cues, find and replace text, and undo and redo. Save keeps the original in the trash.
  Closing the dialog, or going back to the list, asks first while a step holds edits you have not
  applied.
- **UI — The Edit step of Edit Subtitles measures each cue and sets its times from the video.**
  Three columns show how long each cue shows, the gap to the next cue, and its reading speed, each
  tinted when it passes the limits of Netflix's subtitle guide. Set In and Set Out give the selected
  cue the video's time. The arrow keys change the hours, minutes, seconds, or milliseconds the
  cursor is on, by ten with Shift held.
- **UI — The Edit step of Edit Subtitles draws the sound of the video, with a box for each cue to
  drag.** Show Waveform draws the waveform above the cues. Drag an edge of a box to change the cue's
  start or end, or its middle to move the cue. The waveform and the table follow the video while it
  plays, and the Auto Scroll switch turns that off.
- **Tasks — A finished dry run runs for real on the files it found.** The task monitor of a dry run
  that found files offers Run for Real on 5 Files, which runs the task only on the files the dry run
  would change, failed on, or put off. Clear the check box beside a file to leave it out. Run for
  Real still runs on everything the dry run ran on and checks it all again.
- **Processing — Edit Tracks edits a MOV, and an AVI or a WebM by converting it to MKV.** A MOV
  stays a MOV and keeps the title, the language, and the Default flag you set. An AVI or a WebM, and
  a MOV or an MP4 that cannot hold the edit, becomes an MKV while Convert Unsupported Videos to MKV
  is on, and the dialog asks first while it is off. The video and the audio are not encoded again,
  and the original goes to the trash.
- **Processing — Edit Subtitles embeds into an M4V, a MOV, an AVI, or a WebM.** Edit Subtitles used
  to refuse these formats, and an image-based subtitle in an MP4. An M4V now takes a text subtitle
  as it is, and for the others Edit Subtitles asks whether to convert the video to MKV and says what
  happens to the originals. Label and Move to Trash ask the same for a subtitle track inside a MOV,
  an AVI, or a WebM.
- **MediaInfo — A track tagged `ice` is Icelandic.** Tabularr showed such a track as an unknown
  language, and a language option with Icelandic in it did not cover the track. In a file name,
  `ice` is still read as the word, so `Black.Ice.srt` is not an Icelandic subtitle.
- **Tasks — Save Posters saves the posters of new titles before you open a page.** After a library
  scan or a Get Latest run, the new system task Save Posters saves the poster of each new title, the
  newest first, so Recently Added shows them at once. The scan does not wait for it, and you can
  stop it on the Tasks page. When the 2 GB that Tabularr keeps for artwork is full, the pictures
  looked at longest ago make room for the 1,000 newest titles.
- **UI — New Subtitles can list the newest first.** A Sort menu beside the status menu orders the
  titles by Title, as before, or by Newest First, which lists the title with the newest subtitle
  first. The browser remembers the choice.
- **Library — An album shows its own cover art.** An album that no Lidarr or media server gives a
  cover now shows the `cover.jpg` or `folder.jpg` image in its folder, or else the cover embedded in
  its first music file. Nothing is written into the album folder. Write Artwork Files writes an
  embedded cover as the album's cover file. A music library also shows the background of one of its
  artists behind the library's name.
- **Library — A title whose folder moved merges by itself, and Title History shows what happened to
  each title.** When a show or film is moved to another drive, the next scan makes the title at the
  old folder and the title at the new folder one title, with your tags, matches, choices, and each
  file's history. A second copy you keep on purpose is never merged, and nothing merges while a
  drive or share is away. Title History, on a title folder's menu, lists each folder move, merge,
  and choice you made on the title, with View Log for a line that a run wrote. Split Apart on a
  merge gives both titles back as they were.
- **Library — Reorder Files puts each file of a series on the episode it really is and renames it in
  one step.** After TVDB changes the order of a season, the old file names, shuffled, are often the
  right titles. Reorder Files, on a series' card under Episode Matching, shows each file beside the
  episode it is on, and Auto Match by Title sets each file to the episode whose title its file name
  gives. Sonarr moves and renames the files of a series it manages, and Tabularr renames the rest,
  with their subtitles. Two files set to one episode are kept as two parts, joined, or chosen again,
  as you say.
- **UI — A library in Setup can hold more than one folder, and a library you added can be edited.**
  The Add Library dialog of Setup's Libraries step has Add Another Folder under the Folder box. A
  library you added there has Edit beside Remove, so a wrong media type no longer means adding it
  again.
- **UI — Each title in Title Matching links to it in Sonarr, Radarr, or Lidarr.** The name of the
  app that holds a title stands on the line under the title, and a click opens the title there in a
  new tab.
- **Tasks — Rebuild File Added Dates gives files their dates again when a media server changes.**
  When a Plex, Jellyfin, or Emby server is turned on or off or is deleted, this system task gives
  each of its files the File Added date of the media servers still turned on. Tabularr starts it by
  itself, a run that stops goes on from where it stopped, and you can start it from Run Task.
- **Connections — Edit Title Tags shows what changed each tag, and the title's History.** Each tag's
  tooltip says what changed it last and when, such as "Added by a change in Plex, Dec 12, 2026". The
  History section of Edit Title Tags lists the title's tag changes, newest first, each saying what
  changed, where, and by whom.
- **Tasks — Edit Options changes a dry run's options and runs it again.** When a dry run's list is
  not what you wanted, Edit Options in its Task Monitor opens Run Task on the same task, with the
  dry run's options, files, and folders. A file that is gone or on a drive that does not answer is
  left out, and Run Task says how many. For Set Episode Order in Media Servers, Restore Watch
  History, Move to Trash, and Delete Title it opens the task's own dialog. The Delete dialog has a
  new Dry Run button, which lists what would go to the trash and changes nothing.
- **Library — Rename Title Folders from Template renames the folders of series and movies that
  Sonarr or Radarr does not manage.** It names each series folder by the Series Folder Format and
  each movie folder by the Movie Folder Format of the File Naming settings page, and a dry run shows
  each new name first. The whole folder moves with every file in it, and Tabularr's records and the
  media servers follow. A title that Sonarr or Radarr manages is left for Rename Title Folders to
  Match Media Manager. Rename Season Folders, off at first, renames the season folders too.
- **Library — Title folders can get simpler and shorter names.** Rename Title Folders to Match Media
  Manager and Rename Title Folders from Template have two new options, both off at first. Replace
  Special Characters replaces the symbols in the new folder name, and Shorten Long Titles cuts a
  title longer than the number of characters you set after a whole word. The year and an ID tag such
  as `{tvdb-371980}` are never cut. Rename Kept Folder Names gives a folder its full name back.
- **Connections — A rule's tags reach Plex, Jellyfin, and Emby too.** Send to Connections in an Auto
  Tagging rule now also lists your Plex, Jellyfin, and Emby connections. A checked one gets the tag
  under its own name, and the server makes the label or tag with the first title that gets it.
- **Connections — Edit Title Tags sends a tag you have to Plex and the other connections.** Typing
  the name of a tag you have in a connection's section offers that tag, as Send 4K to Plex, in place
  of a new label of that name. Save links the tag to the connection, so the connection gets it on
  every title that has it, and the line under the section says how many titles that is. A name you
  create in a connection also becomes a tag here.
- **Connections — Plex, Jellyfin, and Emby get the tags of your music albums.** A rule's tag, a tag
  you add in Edit Title Tags, and a link's tags now reach the album in Plex, Jellyfin, and Emby, and
  a label you give an album there comes back here after Sync Title Tags. Two albums of one artist
  can carry different tags, even when the tag is linked to Lidarr, which tags the artist. The Tags
  page counts and syncs a connection that serves only music.
- **UI — Explore Library's Sources section shows TMDB and TVDB.** Each metadata provider that is
  turned on gets a row after the media servers, with the share of the movies and series it matched.
  Click its count to see the ones it has not matched in the table. A row counts only the kinds that
  the Movie Matching and Series Matching settings require that provider for.

### Changed

- **Tasks — Convert to MP4 tags H.265 video as Apple's devices ask.** FFmpeg tagged H.265 from an
  MKV `hev1`, which Apple advises against. It is now tagged `hvc1`, and Dolby Vision profile 5
  `dvh1`. A video that comes from an MP4 keeps the tag it had.
- **Tasks — The weekly Optimize Databases compacts a database only when that is worth it.** It
  compacts a database when a tenth of its file or more is free space, and its result says how much
  each one gave back and which stayed as it is. The Optimize button and every other run you start
  still compact both databases.
- **Deploy — On Linux, runs wait while an update replaces the program.** A run that started in the
  seconds in which the package's files were written could fail, because it loaded half of each
  version. From this version on, runs, schedules, and webhooks wait for the new version to start, so
  the update to this version itself goes as before. On Arch Linux, a webhook that arrives in the two
  seconds between the removal of the old files and the new ones is still lost.
- **Performance — The Media page and a title page open faster.** Each of them carries the list of
  Run Task, which Tabularr prepared again at every visit. Tabularr now keeps the list until a
  setting, a connection, a script task, or a tool it names changes. On a test server with more
  than 500,000 files, the Media page took 18 ms where 0.2.0-beta took 45, and a title page 24 where it
  took 50.
- **Connections — A series' runtime on TMDB and TVDB is the usual length of its episodes.** For many
  series Tabularr took the length of the last episode, which is often a finale of double length, so
  the right series scored 0% on Runtime in Title Matching, and another of the same name could stand
  above it. The runtime is now the median length of the regular episodes, and a runtime that nobody
  knows counts neither for nor against a match. The update works it out again for the series you
  have, and the next pass that searches looks again for each series that has no match yet.
- **UI — The last pages of the Folder view of every library load fast.** A block far down it read
  every folder before it again, 0.4 seconds in a large library and about 20 ms now.
- **UI — A portrait video in Edit Subtitles takes at most half of the column at Small.** In a window
  about 800 pixels high it lay over the buttons below it, and scrolling did not bring them back.
- **UI — History and Title History of a folder are under View.** The right-click menu of a title's
  folder, and of a folder inside it, such as a season, has them in a View submenu, as a file's menu
  does. So does the title commands button of the media panel.
- **UI — Staged Files opens one row at a time, and its panel is drawn as part of the row.** Outputs
  or Changes on a row closes the panel open on another, and the row you pressed stays where it is on
  the screen. A line down the left side joins the open row to its panel, and a gap below the panel
  shows where it ends, so you see which file a panel is about.
- **UI — New Subtitles lists only the subtitles that arrive from outside Tabularr.** Subtitles a
  task wrote, extracted, or cut were listed too, and so were the subtitle tracks of the parts of a
  split. Now nothing Tabularr itself writes or changes joins the page, and you check that work in
  Staged Files or in Edit Subtitles. A subtitle that waits still waits after Tabularr splits, joins,
  syncs, fixes, or embeds it, and one you marked as checked stays checked. The page also leaves out
  the rows an earlier version listed for Tabularr's own work, where the database can tell.
- **UI — The Audio menu of Edit Subtitles stands below the video.** For a video with more than one
  audio track, the menu that chooses the track you hear was drawn inside the video's black box. It
  now has a row of its own below the video, and its tooltip shows a long track name in full.
- **UI — The text of a subtitle in Edit Subtitles follows the size of the video.** SRT and WebVTT
  subtitles had the same text size on a Small video as on a Large one. The text is now smaller on
  the Small video, so its lines no longer wrap where they should not, and larger in full screen.
- **UI — The video player grows with your browser window.** The player takes the largest size at
  which the whole picture fits, and follows the window when you resize it, so a video fills most of
  a 4K screen where the player stopped at 1,200 pixels. The audio player keeps its size.
- **Tasks — A run stopped at its time limit, and a canceled run, count every file they went
  through.** The line of such a run counted only the files it changed or checked, so it could read
  "0 of 20,000 files done" after thousands of files were skipped. It now says how many files the run
  went through and what it did, such as "Stopped after 1 minute, the time limit per run, after going
  through 47 of 247 files, and 3 files were modified."
- **Tasks — Run Info names what a run's options hold.** The Task Monitor's Run Info showed IDs and
  stored values, such as a series' ID or a scope like "path:3". It now shows the series, title,
  file, or library folder by its name, the episode order by the name the dialog gave it, and a list
  by how many it holds.
- **UI — A video your browser cannot decode leaves a note in the browser's console.** When a video
  does not play with "This browser cannot decode the video in this file.", the browser's console
  holds one line that you can send with a report. Nothing on the page changes.
- **Tasks — Rename from MediaInfo reads only video files.** A run on a folder now takes only the
  video files in it and passes over the music and other files beside the episodes, because its tags
  describe a video.
- **Library — A subtitle loose on an Other path belongs to the title of its video.** A subtitle, an
  NFO file, or a picture named after a video beside it, such as `birthday.en.srt` beside
  `birthday.mp4`, became a title of its own in a library path of the Other kind or in a work folder.
  It now joins the video's title, and the next scan moves such a file there.
- **Performance — Subtitles inside an MKV are read without reading the whole video.** Every task and
  page that reads a subtitle track out of an MKV that mkvmerge wrote now reads only the places the
  file's index gives for that track. On a test machine, two tracks of an 8.5 GB MKV took 2.0 seconds
  rather than 7.7. A track the index does not hold whole, and every other container, is read from
  the whole file as before.
- **Deploy — The GitHub build of the macOS and Linux aarch64 runtimes signs what it built in a job
  of its own.** Only that job, which runs no code of the build, can attest a file as the workflow's,
  so no source the build downloads can attest a file of its own.
- **Tasks — Remove .plexmatch Files is labeled Removes files.** In Run Task, its label read "Adds
  files", though the task deletes the `.plexmatch` files that Tabularr wrote.
- **Library — Write .plexmatch Files writes the file of a new series before Plex adds it.** When
  Sonarr imports a series, the run that the import trigger starts first reads what a library scan
  reads for it, so it writes the `.plexmatch` file, with a line for every episode file, before Plex
  lists the series.
- **Tasks — The monitor of Restore Watch History lists the marks it could not restore.** Below the
  counts, Marks Not Restored lists each mark the server did not keep, with its episode, its account,
  and why, so you can see which episodes to look at.
- **UI — A message or a status box at the top or the bottom of a card stands as far from the card's
  edge as from its sides.** The install message on Settings → Media Tools sat against the card's top
  border, and the results on Updates, Storage, Database, and Backups each kept a different gap.
  Every such box now keeps the same room.
- **Tasks — A task that writes a MOV again keeps every track's language, or skips the file and says
  why.** A MOV can hold a language that FFmpeg cannot write into one, such as Filipino, and a task
  that wrote the file again lost it. Such a task now skips the file and says to convert it to MKV
  first, and a dry run says so too. Edit Tracks makes an MKV, which keeps the language, while
  Convert Unsupported Videos to MKV is on.
- **Tasks — A task's row in the Task Monitor says only what is news.** A row no longer repeats a
  limit, a count, or a file name that the task monitor already shows beside it, in the tasks that
  check videos, upload files, and rebuild metadata.
- **UI — The Task Monitor gives a finder's related files a tab of their own.** A finder that lists
  files beside what it found, such as Find Abnormal Episode Size with the other files of the season,
  counts them under a tab of their own name rather than under Normal.
- **Tasks — A task that goes on from its place ends a run its time limit stopped as Canceled.**
  Rebuild Episode Matches, Record Trash Moves, Restore Watch History After Renames, and the other
  tasks that go on from their place say what the run did and that the next run goes on from there,
  rather than failing.
- **UI — An advanced option a run changed shows with the other options in the Task Monitor.** The
  Settings panel keeps an advanced option under More Options only while it holds its default, so you
  see at once what a run changed.
- **Library — The Year a title shows follows the Year field's order in Metadata Priority.** A title
  with no year of its own shows the year of the provider the Year field puts first, TheTVDB or TMDB,
  and the release date beside it comes from the same provider. Until now it always took TheTVDB's
  year first. Nothing changes until you put TMDB before TheTVDB.
- **Library — The TVDB ID and TMDB ID columns show the ID of a match a search found.** A title that
  TheTVDB or TMDB found by its name, and that has no ID of its own, now shows that provider's ID in
  the column and in the detail panel. Filters and sorts on the two columns still read the title's
  own ID.
- **Diagnostics — A count in the log and on the Events page names its noun in the form the count
  needs.** A line reads "Added 1 library." where it read "Added 1 librar(ies).", in the log, the
  task logs, and the Events messages, and a count of a thousand or more is written with commas.
- **Performance — Moves and renames of many files are faster.** Move Files, Import Files, Rename
  Subtitle Files, and Rename Files in Media Manager write down where their files go many files at a
  time, rather than waiting for the disk for each file. On a test machine, a move of many files
  took about 1,390 seconds rather than 2,240 or more. A run that stops still leaves the records
  knowing every file it moved.
- **Deploy — Removing the Linux package names a command that deletes only what Tabularr made.** The
  message after the removal named `sudo rm -r /var/lib/tabularr`, which deleted the whole folder. It
  now names a command that deletes your library database, settings, logs, backups, and the tools
  Tabularr downloaded, and keeps and lists every file you put there yourself. It also lists each
  folder outside `/var/lib/tabularr` where Tabularr kept data, and deletes nothing in it.
- **Deploy — The texts about deleting your data name the backups.** The Windows uninstaller, the
  Linux packages, and the install guides now say that deleting your data deletes its backups too, as
  it always did.
- **UI — A click with a key is written with a plus sign.** The hints, the manual, and the docs write
  "Ctrl+click" and "Shift+click", as the rest of Tabularr does.
- **Tasks — Embed Subtitles embeds into an M4V, and Convert Subtitle Files and Clean Subtitle Files
  take SSA.** An M4V takes a text subtitle as an MP4 does and stays an M4V. An SSA file can be
  converted to SRT, and cleaned and kept as SSA, by the tasks and in Edit Subtitles. A preset or
  schedule takes the new formats unless you changed its list of extensions.
- **Tasks — A schedule whose time came in the 15 minutes before Tabularr started runs once the first
  five minutes after the start have passed.** A restart or an update just after a schedule's time
  used to start that task at once, in the minutes when the first pages load. The Tasks page shows
  when the run starts.
- **UI — Run Task labels Compress Update Backups, Save Watch History, and Export Table View as CSV
  "Tabularr's files".** The tooltip says that the task works on Tabularr's own files, such as its
  backups, and changes no media file.
- **UI — A Mac says Cmd.** On a Mac, every tooltip, hint, menu, and message that names the Ctrl key,
  the shortcuts dialog, and Settings → Keyboard now say Cmd, the key that works there. Move to Trash
  also has Cmd+Delete, as in the Finder, and Redo in Edit Subtitles is Cmd+Shift+Z. The computer you
  open Tabularr on decides it, not the one it runs on.
- **Settings — A tool download that stops goes on where it stopped.** When the connection drops, you
  stop the run, or the computer restarts, the next Install on Settings → Media Tools goes on with
  what is already here, and the tool's line says how much that is. Install External Tools no longer
  has a time limit of 30 minutes, so a large tool also installs over a slow connection. A download
  that stands still for a minute still ends.
- **Deploy — The download of an update stops only when it stands still.** Install Update stopped
  after an hour, so an update that came over a slow connection was never installed. A download now
  goes on as long as it moves, and one that stands still for a minute stops and says so.
- **Settings — A Mac says how much memory Tabularr uses.** Settings → Status and the log give the
  memory of the web server and of the background runner, the figure Activity Monitor shows.
- **Tasks — On a server with little memory, the tasks that run in the background wait while another
  task runs.** Read Detailed MediaInfo, Read New Subtitles, Read Audio for Subtitle Checks, Rebuild
  Episode Matches, and Save Posters run beside every other task, and on a server with 1 GB of memory
  the system could end Tabularr for using too much. There they now wait until the other task has
  ended and go on by themselves later. A task you start never waits for one of them, and on a server
  with more memory nothing changes.
- **Tasks — The run that staged a rejected file offers Allow Again on its row.** After Reject with
  Skip on Later Runs, the file's row in the run that staged it offers Allow Again for as long as the
  task passes over the file, so you can let the task process it again without first waiting for a
  later run to skip it.
- **Tasks — Staged Files stays quick while a fast run stages many files.** An open Staged Files page
  reads its list at most once a second while a run stages files, and waits while you scroll or type.
  With 20,000 files waiting it opens in under a second, where it ran out of memory before.
- **UI — A conversion's report on Staged Files leaves out the sentence about its sizes.** The row
  shows both sizes, so the report of Convert to MKV, Convert to MP4, and Remux no longer repeats
  them there.
- **UI — The Metadata Matches page reads its counts again when it reconnects.** After a restart, the
  heading, the counts, and the list no longer show what they held before. The open card, the place
  on the page, and the focus stay as they are.
- **UI — People Count, Distinct Role Count, and Credited People count the cast a title's page
  shows.** They added up the people of every source, so a title whose cast Plex, TMDB, and TheTVDB
  each gave counted more people than its page shows. They now count the cast of the one source the
  page shows. The column, its filter, its sort, and an export give the same number.
- **Processing — Split Multi-Episode Files looks for every sign of a break by itself.** Where it
  finds no black screen and no chapter mark near a cut, it now looks for a nearly black screen
  during a silence, and then for a scene change during a silence, and cuts there. The file's row
  says where it was cut and at what. A file in which it finds none of these is not split, and its
  row says how to cut it yourself.
- **Processing — Allow Unconfirmed Cuts is now Split Evenly When No Break Is Found.** It decides
  only whether a file in which the task finds no break is split into equal parts. It is off by
  default, and every preset that had it on keeps it on. Scripts that call the API still name it
  `allow_unconfirmed_cuts`.
- **UI — A row of Staged Files reads from its top, with the file name first.** The file name, the
  checkbox, the size, the date, and the buttons all start on the row's first line, and the task, its
  run, and the tags stand under the name. The reason a file needs a look shows in the row, so you no
  longer open Outputs to read it. A file that is being installed right now stands above the list.
- **UI — Edit Subtitles stays quick with a long subtitle, and a video keeps its place when you
  choose another of its subtitles.** Every list of Edit Subtitles draws only the rows near the
  screen, so a subtitle of 30,000 cues opens, scrolls, and plays as a short one does. The browser's
  own search finds only those rows. When you choose another subtitle of the same video, the video
  plays on from where it stands.
- **UI — An open Edit Subtitles dialog goes on with the file that replaced its video.** When a task,
  Sonarr, or Radarr replaces a video while the dialog shows it, each subtitle keeps your choices,
  and a video that plays goes on from the same moment. Your edits are saved into the new file as
  long as the subtitle holds the text you edited. When it holds other text, nothing is saved over
  it, and a button copies your edits.
- **MediaInfo — MediaInfo History keeps the MediaInfo of a video that an upgrade under another name
  replaced.** It kept it only for a file that was replaced at its own path, so Compare had nothing
  to show for such an upgrade.
- **UI — Season / Disc + Episode / Track shows every episode of a file.** A file that holds S02E18
  and S02E19 showed 2 x 18 and now shows 2 x 18-19, and a file of episodes 18 and 20 shows 2 x 18,
  20. The side panel, Compare, and Copy show the same.
- **UI — Three columns name the episode or the track instead of an entry.** Files on This Entry is
  now Files on This Episode / Track, and the other two follow it. They count what they counted
  before.
- **UI — A file that was only moved or renamed keeps its version number.** File History gave each
  place the file had been a number of its own, so a file that was renamed twice and never changed
  was at v3. Its rows now share one number.
- **Connections — The connection dialog says what each choice of Scan Requests and Details to Keep
  does in their open menus.** Each option is described under its name, for the connection's own
  type, and Off says what the app misses.
- **UI — The built-in column preset is called Built-In Columns.** It was called Default, which is
  also the badge of the option a setting starts with. A preset of your own with the new name stays
  beside it.
- **Settings — Four settings have clearer names.** Parallel Enrichment is now Read Connections While
  Reading MediaInfo, and Parallel Enrichment Processes is Connections Read at Once. The settings
  search still finds each by its earlier name, and no saved value changes.
- **Diagnostics — An Events row about something slow says what was slow.** "A page took longer than
  expected to respond." now names the page, or what the page was doing for you, such as "Starting
  the video player took longer than expected." What nobody waits for stays in the log and is no
  longer an event.
- **Settings — A dropdown on a Settings page says what each option does in its open menu, and its
  default option shows Default.** Time Display, Long Name Handling, Folder Row Style, Update
  Channel, and others describe each option under its name. Long Name Handling's Automatic says what
  it picks on this computer.
- **Settings — The Health row of Status names the connections that do not answer.** It reads, for
  example, "Lidarr and Bazarr are unavailable", with when each stopped answering, and a help icon
  says what fails until they answer.
- **Settings — The Metadata Enrichment section of Scanning is now called MediaInfo and Matching.**
  It decides which files MediaInfo reads and which Tabularr matches.
- **UI — A message about a task, a setting, or a page draws the names it holds as names.** The name
  of a button, an option, a page, or a task inside a message or a description is set apart from the
  sentence around it, in the Task Monitor, Run Task, File History, Settings, and the Events page. A
  tooltip, a log file, and the command line write the same words plain.
- **Tasks — Fix Subtitle Files and Edit Subtitles fix WebVTT files.** A WebVTT file is fixed and
  written back as WebVTT, with its notes and settings, and the fix can wait in Staged Files. A
  preset or a schedule that holds `srt` alone takes `srt` and `vtt`, and one saved with any other
  list of extensions keeps that list.
- **UI — The Tracklist names each release of an album other than the album's own.** The songs of
  another release in the same album folder, such as a deluxe edition, come under a row that names
  the release.
- **MediaInfo — A correction of how Tabularr reads a song's music tags reaches every song by
  itself.** When a later version reads music tags differently, Tabularr works out each song's values
  again in the background, with no new read of the file.
- **Tasks — Picture subtitles are called image-based subtitles.** Every page and guide that said
  picture subtitle now says image-based subtitle, as Edit Subtitles already did.
- **Processing — Most Space for Audio Readings holds the speech profiles and the waveforms
  together.** The setting is one space for what Tabularr keeps of the sound it read, and past it the
  least recently used is deleted first.
- **Tasks — The highlighted reason of a file names its cause.** A file whose tracks were all left
  for one cause shows that cause as its reason, with the step to mend it below, in place of a
  general line. A file skipped because a tool cannot run names the tool, such as "mkvmerge is not
  installed, or not on this machine's PATH", and Retry Blocked runs it again once the tool runs.
- **Settings — A tool's version on Media Tools stands beside Up to date, not in its status.** A tool
  Tabularr installed reads "Ready, installed by Tabularr", and its version stands on the right, so
  the number no longer reads as Tabularr's own.
- **Deploy — Install Update on Windows Desktop installs the update after Windows asks.** It used to
  download the installer and leave it for you to run. It now starts it through Windows'
  administrator prompt, and when you choose No, nothing is installed and the Updates card says so.
  Tabularr and its tray icon start again after the update.
- **UI — The Updates card has one Install Update button, with a sentence that says what it does.**
  The sentence under the button says how this installation installs the release before you choose
  it.
- **UI — Install and update commands stand one a line in a block with a Copy button.** The Copy
  button on the Updates card, and on the pages that say how to install tools, copies all the
  commands of a block. The notes about them open from the help icon beside them.
- **Processing — Repair Text Errors repairs more of what OCR misreads, in English, French, Swedish,
  and Spanish.** A subtitle that a person or a program read from pictures now gets more repairs,
  such as `I'l` to `I'll`, `yOu` to `you`, `itis` to `it is`, and `Dont` to `Don't` in English,
  `lci` to `Ici` in French, and a zero inside a Spanish word to an o. Each changes only text that no
  correct subtitle holds. A subtitle gets the repairs of the language its text reads as, whatever
  its file name says. A short subtitle whose name gives no language gets none of them.
- **UI — Timing unclear and Too few lines show only until the subtitle is checked against the
  audio.** Once Tabularr has checked a subtitle against the audio, a comparison with a track inside
  the video that was not sure no longer adds a note. A comparison that found an offset or a change
  of speed stays.
- **Tasks — The copy button of a file that waits in Staged Files copies the path where it is now.**
  It copied the path the file will have once you accept it, which the button's tooltip still names.
- **Backup — The update after a restore on a gate page starts from the restored backup.** After
  Restore Backup on a page Tabularr shows when it cannot open its database, the update of that
  backup makes no second copy of it first, so the app opens sooner.
- **Tasks — The Live and Dry Run switch of Run Task sits in the footer.** It sits beside the buttons
  that run, so you choose a dry run once you have filled in the options, without going back to the
  top of the dialog.
- **Tasks — The recently used tasks of Run Task read as one panel.** Each row on the Recently Used
  tray takes the tray's faint color, in the light and the dark theme.
- **Tasks — Check Actual Subtitle Language tells a blank subtitle apart.** A subtitle with no cues,
  or with only spaces, such as the blank track Add Blank Forced Subtitle Tracks adds, reads "The
  subtitle is blank, so it has no language to check" and counts as skipped rather than blocked. New
  Subtitles shows it as Blank subtitle in place of Language unclear.
- **Settings — Your libraries and connections are kept in one place, the database.** A change on the
  Settings → Libraries or Settings → Connections page is saved at once, and a start no longer reads
  config.json to bring them up to date, which took several seconds whenever it had changed. Held
  Libraries on the Status page is gone, because a library or a connection now leaves only when you
  remove it. A restore brings back the libraries and the connections of the backup. A connection
  that an earlier version stopped using without showing it comes back turned off, so you can delete
  it.
- **UI — A preset or rule you add from Templates takes each later fix of its template while you
  leave it as it is.** A column, filter, style, or Edit Tracks preset and an Auto Tagging rule that
  you added from a template take the template's new form when an update ships one. A preset or rule
  you change in any way, its name included, keeps what you saved from then on. The update finds the
  unchanged copies you saved before it, and those follow too.
- **Tasks — A task writes a small file on a nearly full disk, and the message about free space gives
  sizes you can read.** Tabularr keeps 256 MB free beside each output a task writes, but a small
  output, such as a subtitle file, now needs only its own size free. A larger output that does not
  fit is refused with a message that names the disk, its free space, and the space the output needs.
- **UI — A value Tabularr is working out again shows faded, and a filter leaves its file out.**
  After an update that changes how Tabularr works out a value, such as a file's bitrate, it works
  the value out again for every file in the background, without reading the files again. Until then
  the table shows the stored value faded, a filter or an Auto Tagging rule leaves the file out, and
  a line under the path bar says how many files wait.
- **Library — A file's History lists its own versions, then the other files of each episode it
  holds.** Two copies of one episode shared one History, which numbered each copy as a version of
  the other. Each copy of an episode, a film, or an extra now has its own line of versions, and so
  does each subtitle, NFO file, and poster. The other files of the same episode or film stand in a
  section of their own below. The update gives each file its own line once.
- **Library — A whole album in one audio file holds each track its cue sheet lists.** An album
  ripped to one FLAC or APE file with a cue sheet beside it linked to one track at most, so the
  album showed one song. The file now links each track the sheet lists, in order, and each is
  credited with the performer, the composer, and the other artists in the file's tags. The update
  links the whole-album files already in the library.
- **Library — Two releases of an album in one folder each keep their own songs.** When an album
  folder held two releases of the album, such as the original and a deluxe edition, two songs with
  the same disc and track number shared one track and one title. Each song now has a track and a
  title of its own, and the update gives each such song its track. The API says which release a disc
  is of, in `release` of a volume and `volumeRelease` of an entry in a `file.changed` notification.
- **Performance — A filter on an episode field that most files match loads faster in Folder view.**
  A rule such as Episode Number is not empty is about a tenth faster on a large library.
- **UI — The path bar names a title's folder only when another title would read the same.** The last
  part of the path bar shows the folder name rather than the title only when another title of the
  same kind and year has that title, as two copies of one movie do. An album is named by its folder
  only beside an album of the same artist.
- **Tasks — Accept Staged Output's reasons on the Tasks page are clearer.** A refused Accept names
  the Staged Files row and the first part of a join. When the trash could not take a file, or a file
  could not be moved into place, the row says that the Events page says why.
- **UI — In the dark theme, the current page's wash in the top bar is teal.** It read as a blue
  beside the teal of the Filters box. The light theme is unchanged.
- **Tasks — A name Tabularr gave a preset, a system schedule, or a trigger follows its task's
  name.** A preset saved without a name, a system schedule, and a trigger that still has the name
  the trigger wizard offered take the task's new name whenever an update renames the task. A name
  you typed is never changed.
- **Deploy — The .deb and the .rpm recommend bzip2, and the Arch package lists it as an optional
  dependency.** The speech language model comes as a .tar.bz2, which a minimal Debian cannot unpack
  without bzip2. A normal install now brings it, and the report an install prints names it when it
  is missing.
- **UI — The Rotten Tomatoes ratings sit on a dark gray square.** The detail panel drew their red
  logos on a dark red square, on which the tomato and the popcorn were hard to see.
- **UI — The Filters and Libraries boxes of the media toolbar take a faint wash while they narrow
  the table.** Beside their highlighted edge, they take a faint wash of the same color, so a box
  that narrows the table reads as on.
- **UI — The Bitrate column of the Video group shows the bitrate Find Low Bitrate for Resolution
  compares.** Where the bitrate MediaInfo gives for a video is not the stream's own, such as one
  copied from the file it was made from, the column now shows, sorts, and filters by the figure the
  task works out. A tooltip says where such a figure comes from.
- **Library — A scan takes Musepack, Speex, TAK, OptimFROG, M4B, AIFF-C, and DSF files as music.** A
  scan of a music library now puts files ending in `.mpc`, `.spx`, `.tak`, `.ofr`, `.m4b`, `.aifc`,
  and `.dsf` into their albums. An `audio` extension group you changed yourself stays as you set it.
  FFmpeg cannot decode OptimFROG, so a task that decodes audio skips such a file with that reason.
- **Tasks — A system task's count shows under its results bar, as a user task's does.** A system
  task, such as Library Scan or Get Recent Changes from Managers and Servers, now writes what it did
  under its results bar on the Tasks page, as "1 of 12 titles changed" or "No changes needed", and
  counts along while it runs. The line under the task's name keeps only what the results do not say,
  such as which connection did not answer.
- **Library — Tabularr asks Plex only about the Plex libraries it reads.** A scan and Get Recent
  Changes from Managers and Servers asked Plex what changed in every Plex library, also in the ones
  no Tabularr library covers. They now ask only about the Plex libraries that share a folder with a
  library in Tabularr.
- **Tasks — Write .plexmatch Files and Remove .plexmatch Files name their option Scan Series in
  Plex.** The option was Refresh Series in Plex, but it sends Plex a library scan of each series
  folder and no metadata refresh. Presets and schedules keep their value of the option.
- **Tasks — A title that Check Modification Time put off says why in one sentence.** Its row in the
  task monitor names the file that holds it back, and says "seconds" where it said "s".
- **Library — The Library Scan names a folder that is no longer on disk only when it marked files
  missing there.** The closing sentence no longer names a folder that held no file Tabularr had
  listed, such as the old folder of a title that was renamed.
- **Tasks — Clean Subtitle Files can wait in Staged Files, as Fix Subtitle Files does.** With
  Finished Output at Always Wait, the cleaned copy waits in Staged Files, and the subtitle stays as
  it is until you accept the copy. At Install, the default, the task cleans the file where it stands
  as before.
- **Diagnostics — The memory panel names the run each task worker holds.** A task worker's row on
  the memory panel reads "Task worker: Library Scan (run #45934)", where it read "Task worker task
  #45934".
- **Tasks — A task worker loads only the task it runs.** Every run starts with about 11 MB less
  memory, because its process reads only its own task.
- **Tasks — Tasks use less memory on a large library.** A task that only reads files, such as the
  Find tasks, no longer loads the library's records of its whole scope first, which saves about 100
  MB on a run over 100,000 files. A task that reports by season or title needs about 110 MB less on
  a large library.
- **Library — The Delete, Move, and Copy dialogs list 1,000 files and warn of the rest.** The list
  of the files a dialog acts on named only the first 50 to 200 and counted the rest at its end,
  where it was easy to miss. It now names the first 1,000, and a warning below the list says how
  many more files the dialog acts on.
- **Tasks — Finished Output replaces Auto-accept Output and adds Wait When Unsure.** Install, the
  default, puts a verified new file in place of the original at once, and Always Wait keeps it in
  Staged Files until you accept or reject it, as on and off did. Wait When Unsure installs a new
  file unless the task is unsure of it, such as a split at a scene change, a join with a very short
  part, or a weak match against the audio, and the file's row then says why. Fix Audio Sync Delay
  starts at Wait When Unsure, and Split Multi-Episode Files and Join Video Parts still start at
  Always Wait.
- **Connections — A library scan that reads a whole library is sent at most once per library in a
  run.** Plex, Jellyfin, and Emby get a library scan of each title folder a run changed. A library
  scan of a whole library is sent once, at the end of a run, and only where no scan of a title
  folder reaches the change, such as for a file that lies directly in a library's own folder, or
  past 25 folders. A rescan you ask for with Ask Connections to Rescan still reaches the whole
  library.
- **Diagnostics — A Windows path is named with backslashes.** On Windows, the Events page, the logs,
  and the closing lines of a run named a path with forward slashes, such as `C:/media/Movies`, where
  Settings shows `C:\media\Movies`. Every message now names a path as Settings does, and a library
  on a Windows share shows as `\\nas\media`.
- **UI — The media panel shows what a live update changed.** When a sync or a task changes the row
  you selected in the Media Table, the media panel beside it shows the change without a new click,
  and keeps its open tab, its place, and the focus. When the file is no longer in the library, the
  panel closes.
- **Library — Shorten the Title Folder shortens a folder whatever ID its name holds.** This option
  of Shorten Long Paths for Windows kept a folder's name when it held no ID that each media server
  reads. Such a folder now gets the shorter name too. A media server could match a folder with no ID
  in its name to another series or movie.
- **Tasks — A language option covers every way the language is written.** In every task with a
  language option, and in a filter by Language, `no` now covers Norwegian Bokmål and Nynorsk, which
  are tagged `nb` and `nn`. So with `no` among the languages to keep, Remove Audio in Other
  Languages and Remove Subtitles in Other Languages keep these tracks, where they removed them.
  Remove Audio Tracks and Remove Subtitle Tracks now also remove a track tagged `pob` for `pt-BR`,
  and one tagged `zhtw` for `zh-TW`.
- **UI — The columns of the column presets fit their values.** Most columns of the column presets
  that come with Tabularr had a fixed width, which cut the languages, formats, and bitrates of a
  file with several tracks. They now widen to show them. While Auto-expand Columns is off, a column
  of short values, such as a year or a count, opens narrow. A preset saved from one of them and
  never changed takes the new widths, and one you changed stays as it is.
- **UI — Colorful title tags are softer in both themes.** A tag's color is now a hint behind its
  name, so the name is easier to read and a long list of tags stays calm. The colors you picked for
  your tags are unchanged, and so are the Soft pills of your table styles.
- **UI — The column presets have short headers over short values.** A long header made its column
  wide over a single digit, so Season and Episode is now S & E, Audio Tracks is A:Tracks, and Media
  Manager Status is MM Status. Point at a header to see the column's full name. A preset saved from
  one of them and never changed takes the new headers, and one you changed stays as it is.
- **UI — New Subtitles compares a subtitle only with a track inside its video.** Another subtitle
  file beside the video no longer judges a subtitle, because nothing says that the other file is any
  good. After the update, Tabularr works out the alerts of every row again in the background, so a
  row says Not read yet until it is done.
- **UI — New Subtitles says when the text of a subtitle track cannot be read.** Some videos are
  damaged in a way that keeps Tabularr from getting their subtitle tracks out. The row of such a
  track now says which checks could not run, where it waited for good before. Opening the track in
  Edit Subtitles tries once more.
- **UI — A folder you choose in Add Library shows at once, with a line that says its files are being
  counted.** The path is in the Folder box the moment the folder picker closes, and Add Library no
  longer waits for the count, which arrives on the library's card. A count that runs out of time
  says "Counting took too long", where it said "More than 0 files" with a green check.
- **Security — The warning about plain HTTP names the devices it is about.** When you choose
  Anywhere in Setup or on the Security page, the warning says that a password typed on a device
  outside your network crosses the internet unencrypted. It no longer says that the page you are
  reading is served over plain HTTP, because that is safe on Tabularr's own computer.
- **Backup — Compress Update Backups compresses the backup from before an update, on the Tasks
  page.** Five minutes after an update that changed the database, Tabularr starts this new task, so
  the pages you open first are not slowed by it. The Tasks page shows how far it is. While Compress
  Backups is off on the Settings → Backups page, it does not start by itself.
- **Tasks — What Tabularr starts by itself for the whole library waits five minutes after it
  starts.** Rebuild Title Metadata, Rebuild Episode Matches, Fetch Other Orders, Read New Subtitles,
  and Read Audio for Subtitle Checks wait until five minutes after Tabularr started, so the pages
  you open first are not slowed by them. The Tasks page shows when each starts. A run you start
  yourself starts at once.
- **UI — A time past an hour reads the same everywhere.** A length writes the minutes after an hour
  with two digits, as "1h 05m", in every list and message, and a place in a file reads as a player
  shows it, "0:21" rather than "0:00:21".
- **Connections — A tag is on or off for a title, and every connection follows its last change.** A
  change made in Plex, Jellyfin, Emby, Sonarr, Radarr, or Lidarr since the last sync is brought here
  and sent to every other connection the tag is linked to, and a change made here is sent to each of
  them. When a tag is added on one side and removed on the other between two syncs, the addition
  wins. A rule's tag removed in a connection stays removed on that title. A Pull link brings its
  connection's changes here and sends nothing back.
- **Tasks — A task does only what its name says unless you turn more on.** The option that does more
  is off and sits in the Advanced section of the task's options, such as Subtitle Cleaning of Fix
  Subtitle Files, or Replace Accented Letters of Replace Special Characters in Filenames. The
  built-in Fix presets still clean and remove advertisements.
- **Settings — The Naming Formats section of the File Naming page holds every Sonarr and Radarr
  naming format.** It replaces Filename Layouts and holds the episode, series folder, season folder,
  movie, and movie folder formats. Each follows Sonarr or Radarr while its Automatic box is checked,
  and Copy Formats from Sonarr and Copy Formats from Radarr fill every format of that app at once.
  Without Sonarr or Radarr, the folder, daily, and anime formats start from the TRaSH guides'
  formats.
- **Library — Rename from Template names files with the Naming Formats when no template is chosen.**
  With neither a Template Preset nor a Filename Template, a movie takes the Standard Movie Format,
  and an episode takes the format Sonarr would name it with, by the type of its series. An empty
  format stands for the built-in one. Rename Title Folders, in the Advanced section and off at
  first, renames each title folder too.
- **Library — An episode title in a file name ends as in Sonarr.** Rename from Template writes
  `{Episode Title}` without the dots, question marks, and spaces at the end of the title, so `Who?`
  becomes `Who`, where it wrote `Who!` before. A file of two or more episodes gets their titles
  joined as Sonarr joins them. Files you named before get the new name the next time you rename
  them.
- **Library — A clean title in a file name has plain letters, as Sonarr 5 and Radarr write it.**
  `{Episode CleanTitle}`, `{Series CleanTitle}`, `{Movie CleanTitle}`, and the other tokens with
  "Clean" in their name write `Cafe` for "Café". Rename from Template kept such letters before, so
  it gave them back to files that Sonarr or Radarr had named without them. In a library that Sonarr
  4 manages, the clean titles keep the letters, because Sonarr 4 does.
- **Connections — Add Titles Back to Media Manager gives a series the type it had.** A daily series
  came back to Sonarr as Standard, and an anime series only sometimes as Anime. A series now comes
  back as the Standard, Daily, or Anime series it was.
- **Library — The version tag and Long Name Handling follow the format of each series' type.** An
  episode of a daily or anime series gets its version tag, and a long name of it is shortened, by
  the Daily or Anime Episode Format, where both followed the Standard one before. The first Prune
  History and Logs after the update reads the types of the series you already have.
- **Tasks — A task that counts in its own words reads its result as a sentence.** The closing line
  of a run reads "Completed: 4 title folders checked, 4 changed." in place of "Completed: of 4 title
  folders, 4 were checked and 4 changed.".
- **Library — The TMDB links of the episodes Sonarr manages arrive over the first days after the
  update.** Each daily refresh of TMDB asks for the links of the series that have none yet, rather
  than waiting until each series is fetched again months later.
- **Tasks — The Task Monitor lists one row for each season or title of a task that works on whole
  seasons or titles.** Tasks that work on whole titles, such as Rename Title Folders to Match Media
  Manager, list one row for each series or movie, and the Find Mixed tasks list one row for each
  season. A row takes the outcome of its worst file and opens to list its files, and Retry runs the
  task again on the whole title or season. The counts on the Tasks page are of titles or seasons
  too, as "12 title folders renamed". The `/api/v1` job adds `unit` and `unitCounts`, and `counts`
  stays a count of files.
- **UI — Jellyfin and Emby tags are called Tags in the Media Table.** The column and the filter use
  the servers' own word, Tags, and Plex's keep Labels.
- **UI — The Tags page counts the links of a connection whose sync is Off.** The connection's entry
  in the left column shows how many tags are linked to it, and a gray dot marks that its sync is
  off, in place of the word Off.
- **UI — The Health section's reminders and warnings are shorter and have more room.** They say in
  two or three sentences what happened and what to do, with clear space around each link and button.
  The reminder that a newer Tabularr is available links Read the Release Notes, and the Updates
  section says Update available beside the newer version.
- **Performance — People Count and Distinct Role Count answer at once on a large library.** A filter
  or a sort by one of them counted the people of every file again for each page. Tabularr now counts
  them once after the library changes, so on a large library a filter that took 3.6 seconds takes a
  few milliseconds after the first time.
- **Performance — The web server uses about 70 MB less memory on a large library.** While Library
  Cache Size on the Database settings page is Automatic, each Tabularr process keeps less of the
  database in memory, and pages open as fast as before. A Library Cache Size you typed stays as it
  is.
- **Processing — Tasks that keep or work on English tracks also keep `enm`, which some releases tag
  English tracks with.** `enm` is the code of Middle English, and some releases tag English tracks
  with it. The tasks that keep, clean, convert, or extract English tracks now include it by default,
  and Fix Subtitle Files and Fix Embedded Subtitles give such a subtitle the English repairs. The
  track keeps its tag and is named Middle English wherever Tabularr names a language.

### Fixed

- **Tasks — An H.265 film keeps its end when an MP4, M4V, or MOV becomes an MKV.** mkvmerge left out
  the last seconds of the video, 8 of them in a test, when the subtitles or a sound track ended
  earlier than the video, and the original went to the trash without a word. Convert to MKV, Edit
  Tracks, Embed Subtitles, Fix Audio Sync Delay, and Join Video Parts now keep every frame, and
  count the frames before the original goes. When some are missing, the original stays and the
  file's row says how many. If you converted or joined such a video before, the original may still
  be in the trash, from which you can restore it.
- **Tasks — Split again the files that build 27264 of 0.3.0-beta split.** That build was out for
  some hours before this one and could leave out pictures after a cut, so reject its parts that wait
  in Staged Files and split those files again, and for parts you accepted, restore the original from
  the trash and split it again.
- **Tasks — An edit of an MKV that fails leaves the file as it was.** Edit Tracks and the other
  tasks that change the titles, languages, flags, or track statistics of an MKV write into the file
  itself. When a full disk, a time limit, or a Cancel ended such an edit partway, the file could be
  left with no track. Tabularr now keeps the bytes the edit can change and puts them back, but never
  into a file that Sonarr or another program put in its place meanwhile. Where it cannot, the file's
  row says so.
- **UI — The title of File History, Folder History, and Title History stays on one line.** Beside a
  long folder path it broke into two lines. The path now ends in an ellipsis sooner instead. In Save
  as Preset and in the dialog of a preset collection, a long name beside the title broke both of
  them, and now stands on a line of its own below the title.
- **Tasks — A subtitle track that arrived with a video reaches New Subtitles after a task made a new
  file of the video.** With List Embedded Subtitles on, the tracks of a video that waited for its
  MediaInfo were never listed when a task, a rename, or a restore came first.
- **Connections — Allow Changing Library Agents says only what it does.** The text under the
  permission of a Plex connection said that Add to Plex refreshes the libraries you check. Add to
  Plex gives them another agent and asks Plex for no metadata refresh.
- **Connections — Tabularr on Linux finds a file that Plex names with backslashes.** Tabularr's
  metadata provider answered that it knows no such movie or series when Plex named the file with the
  backslashes of Windows. This is for a Plex that runs on Windows while Tabularr runs on Linux or in
  Docker. Refresh Metadata in Plex brings the text and artwork of titles added in the meantime.
- **Connections — A backslash typed in URL Base counts as a slash on every system.** On Linux, in
  Docker, and on a Mac, a URL Base typed as \sonarr was saved in a form that no app answers. It is
  now read as /sonarr, and a connection saved that way before works after the update without a
  change.
- **UI — The Rename dialog takes a backslash in a file name on Linux and a Mac.** There a backslash
  is an ordinary character, so a file such as AC\DC.mkv can keep it. The dialog refused such a name
  in List mode, and typed no backslash in a name you edit. On Windows, a backslash still separates
  folders and is refused.
- **Tasks — Tasks that ask Sonarr or Radarr about a file find it when the app runs on Windows and
  Tabularr on Linux.** Set Audio Languages in Media Manager and the tasks that read a file's release
  group found no record of a file in a season folder. They find each file again.
- **Tasks — A MOV from a phone or a camera keeps its tags and its sensor tracks.** Every task that
  wrote such a MOV again dropped the camera's model, the date, and the place. It also left the
  sensor tracks without the description that says what they hold, and Edit Tracks left them out. The
  copy now keeps both.
- **Tasks — An M4V with H.265 video can be copied.** Remux, Edit Tracks, Fix AAC 5.1 Channel Layout,
  and Repair Duration Mismatch failed on one whose tracks have no titles.
- **Tasks — Split Multi-Episode Files finds a break in a TS or M2TS file it used to miss.** It did
  not see the pictures between the start of its search and the next keyframe, so a file with few
  keyframes could be left whole. It now sees the whole stretch it searches.
- **UI — A subtitle alone no longer counts as an episode, and an episode in the search opens on its
  video.** An episode whose subtitle Tabularr found before its video, such as one whose video was
  replaced by a better one, opened on the subtitle, and an episode in two parts could open on its
  second part. An episode that has only a subtitle in the library now reads as not in the library,
  and a series' panel no longer counts it.
- **Performance — The Extension filter lists its values about five times as fast on a large
  library.** On a test computer, the list of a large library took 210 ms to read and now takes 44
  ms. It offers the extensions of the files in your library, and no longer one that only removed
  files had.
- **Performance — The Media Table shows a new sort by an episode field of a media server about half
  a second sooner.** In the Flat view, the first rows of such a sort, such as by the episode title
  in Plex, waited until every episode of every media server had been read. On a large library with
  four media servers that took up to 0.6 seconds.
- **Tasks — A time limit that ends the check of a new file never lets it take the old one's place.**
  When Time Limit Per File or Time Limit Per Run ended the read that tells whether a source was read
  to its end, the new file could be installed unchecked. The file now ends as stopped, and the
  original stays.
- **Tasks — Stop during Sync to Audio's read of the audio lists the file as canceled.** Retime
  Subtitle Files and Retime Embedded Subtitles listed it as unchanged or Blocked.
- **UI — A subtitle you upload is previewed with the audio of its own language.** The preview in the
  Upload step of Edit Subtitles started on the video's default audio.
- **Diagnostics — Monitor for Changes no longer writes a warning for each new folder on Arch
  Linux.** `inotifywait` 4.26, which Arch Linux ships, says each folder it starts to watch, and each
  one became a warning on the Events page, the folders a task works in included. They are now in the
  log at the debug level alone. A new folder that `inotifywait` cannot watch is still a warning.
- **Diagnostics — A start of Tabularr no longer writes warnings about its own web server.** The
  background runner starts beside the web server and asks it to give memory back before the server
  listens, so the Events page of any install could get three warnings at a start. A web server that
  is still silent five minutes later is a warning, as before.
- **UI — Live updates work right after a start.** Several live updates sent in the moment before the
  web server listens could stop all of them for 30 seconds, with a warning on the Events page.
- **Tasks — A file replaced while it is split stays in the library.** When Sonarr or another app put
  a better release in place while Split Multi-Episode Files cut the old one, the new file went to
  the trash. It now stays, the parts of the old one are deleted, and the row says that the file
  changed. Join Video Parts says so too when a part was replaced while it worked.
- **Tasks — Join Video Parts places subtitles and chapters in every part.** When part 1 was an MKV
  whose own times start hours from zero, the subtitle files and chapters of part 2 were placed that
  many hours late. In a part whose video starts after its sound, they were late by as much as the
  video was. They now stand on the pictures of their part.
- **Tasks — A join or a conversion to MKV that lost the video waits for a look.** mkvmerge says
  nothing of a track it cannot read, and Tabularr named only a missing audio or subtitle track. The
  row now says "mkvmerge left out 1 video track", and the file waits in Staged Files.
- **Processing — A restored subtitle keeps its place in New Subtitles, and reads as checked only
  where you checked it.** When you checked the version of a subtitle a task had made and then
  restored the earlier one, the earlier one read as checked too, though nobody had checked it. It
  now waits in New Subtitles, unless you had checked that version with that video, and the later
  version is checked again if you restore it. The same holds for the subtitle tracks inside a
  restored video. A restore also no longer lists the subtitle as a new one or takes it off the page.
- **Tasks — A time limit or a Stop that ends the search for a break splits no file.** Split
  Multi-Episode Files took a search that Time Limit Per File, Time Limit Per Run, or a Stop had
  ended as one that found nothing, and cut the file at an even share of its length, or said that no
  break was found. The file now ends as stopped, and the next run searches it again.
- **Tasks — A subtitle line that runs across a cut is in both parts.** In a split, such a line was
  whole in the first part and missing from the second, and a Blu-ray or a DVB subtitle could stay on
  the screen past the end of its part. Split Multi-Episode Files now ends the line at the cut and
  shows the rest of it from the start of the next part, in text, VobSub, PGS, and DVB tracks.
- **Performance — The Tags page opens faster on a large library.** It counted the titles of every
  tag to show one page. On a large library, reading the tags by name took 147 ms and now takes 5 ms. A sort by the number of titles still counts them all.
- **UI — A file or folder name with a backslash is shown whole on Linux and a Mac.** There a
  backslash is an ordinary character, but a few places showed only the end of such a name, so
  AC\DC.mkv read DC.mkv. They include the card of a file's task result, notifications, and Run Task.
  A folder with a backslash in its name that you type in the address bar of the Media Table is now
  scanned as well.
- **Tasks — Schedules, runs, and webhooks wait while Optimize Databases compacts a database.** On a
  large library that takes minutes, and nothing else can write meanwhile. The background runner
  stopped and started again, a webhook could fail, and the Events page got errors that say "database
  is locked". They now wait, and Tabularr takes up a webhook from Sonarr, Radarr, Lidarr, or Bazarr
  when the task ends. A script that changes something through the API is told when to come back, and
  a task you start on a page in a long compaction says at once why it cannot start.
- **Tasks — An Optimize Databases that runs out of disk space gives back all it took.** On a disk
  with less free space than the database needs, the task failed and left the disk full, so Tabularr
  could record no webhook and write no log line until you made room. It still fails there, and
  Tabularr goes on working. Webhooks that arrive while the disk is full are kept as well.
- **Connections — A file no library scan has added yet is no longer blamed on the path mappings.**
  When Get Recent Changes read a title moments after its import, a warning said that a wrong path
  mapping is the usual cause. Tabularr now looks for the file on the disk first and warns only when
  no file is where the path mappings point. A disk that does not answer is named as that.
- **Tasks — A file or series that needs nothing no longer counts as blocked.** Write .plexmatch
  Files said that a series was blocked when every file was already at its own episode number, or
  when no file had a sure episode. Set Audio Languages in Media Manager said it of a file it left
  because Allow Partial Language Updates is off. Such a file or series is no longer counted as
  blocked or listed on the Blocked tab, also in a run from before the update.
- **Library — An Episode Matching card follows a rename to its end.** After Rename in Sonarr renamed
  the files, the card kept saying that they are named for other episodes until you loaded the page
  again, and then counted files as missing on Plex, Jellyfin, and Emby that those servers were only
  about to list. The card now names each task that is renaming or moving the files while it runs,
  and draws itself again when it ends. A server's cell says Updating until Tabularr has read the
  server again and found the renamed files, and then gives its count by itself.
- **Tasks — A file the time limit stopped is left for the next run, not failed.** When a run's Time
  Limit Per Run passed while a file was in work, the file was marked failed, which made an error on
  the Events page. It now reads "Stopped at the time limit per run" and counts with the files the
  run did not reach. A file that the run had already changed in part says so, counts with the files
  the run modified, and is taken again by the next run. A file that fails for another reason still
  fails and shows its own cause.
- **UI — The player's title shows the whole file name in a tooltip.** The video and audio players
  cut a long file name, with no way to read the rest. Point at the title, or reach it with Tab, to
  read the whole name.
- **Processing — A subtitle task that leaves a video as it was leaves nothing in the trash.** Clean
  Embedded Subtitles and the other tasks that take subtitle tracks out of a video kept copies of the
  tracks in the trash even when they never changed the video, because the rewrite failed, changed
  nothing, or was stopped. Those copies are now deleted. The copies of a video that was replaced, or
  whose new version waits in Staged Files, stay.
- **Tasks — Split Multi-Episode Files finds the break in a video that starts after its sound.** In
  such a file the task counted a black screen or a chapter mark from the start of the sound and cut
  the video that much later, so the first part could hold the first pictures of the next episode. It
  now counts each from the start of the video, so the cut and the times on the file's row stand at
  the break.
- **UI — Picture-in-Picture of the video player no longer opens unstyled.** In Edge and Chrome, the
  `p` key, the player's right-click menu, and the browser's media controls opened the player in a
  window without its styles. The window now looks like the player in the page, shows its subtitles,
  stays open when you choose another audio track, and has a button, which Tab reaches too, that puts
  the video back. Edge and Chrome have this window only on a page opened over HTTPS or on the
  computer Tabularr runs on. Everywhere else the video's own window opens, as before, and shows the
  video without the subtitles.
- **Tasks — A Dolby Vision MP4, M4V, or MOV keeps its Dolby Vision record in every copy.** A player
  reads the record to show Dolby Vision, and FFmpeg writes it into such a file only when told to. A
  track edit, an added audio track, embedded or changed subtitles, a split, and Convert to MP4 all
  wrote the file without it, so the video played as plain HDR10, and a profile 5 video in the wrong
  colors. The copy now keeps the record, and where it cannot be written into a MOV, the file's row
  says so.
- **Tasks — A split keeps the region of each track's language.** A part of an MKV lost the region,
  so a track in `es-419` or `pt-BR` said only Spanish or Portuguese, and a track that is not enabled
  came out enabled. Split Multi-Episode Files now sets both again on each part with mkvpropedit.
- **Tasks — A folder an output is about to be written into is no longer removed.** When a task
  finished with one working file, it removed the hidden `.tmp` folder if it was empty, even when it
  or another task was about to write a file there. That file then failed with "No such file or
  directory" or "Failed to open stream". The folder now stays until no file is expected in it.
- **Tasks — A split on keyframes follows the edit list of an MP4 that hides its first frames.** In
  an MP4 cut without encoding, the first part showed the frames the file hides, and the row gave
  each part's start later than the file's own time, by as long as the hidden frames last. The first
  part now keeps them hidden, and the row gives the file's own time.
- **Tasks — Update Library Statistics keeps a library's figures when it cannot read them.** When the
  read of a library's statistics failed, the Media page showed its files and titles as zero. The
  library now keeps the figures it had, and the run ends with errors and names the library.
- **Tasks — A task's line says what it does when it starts long work.** The Task Dashboard could
  keep showing the work before while a long piece of work ran. The line that names long work is now
  written at once.
- **Connections — A release sample beside an episode no longer costs the episode its .plexmatch
  line.** A sample such as `Show.S02E01.sample.mkv` beside the episode's file made the episode one
  to review, so Write .plexmatch Files gave neither file a line and Plex placed the episode by its
  file name. The sample is now no copy of the episode, so the episode keeps its line.
- **Library — A file that a task adds while a library scan of its folder runs is listed once.** A
  task that adds a file while the folder watcher scans the same folder could make the library list
  the file twice. Whichever comes second now finds it listed and adds nothing.
- **Connections — Get Recent Changes from Metadata Providers no longer fetches the whole library
  again after a day TMDB listed too many changes.** After a day with a very long list of changes,
  such as December 20, 2026, every movie and series fetched before that day was fetched again. Now
  Tabularr reads up to 5,000 pages of a day's list from TMDB, and that day had 1,704. After a day
  with more, only your movies are fetched again, once, and each series is asked whether it changed,
  so only the ones that did are fetched. A run that ends early keeps the series it fetched, and the
  next one goes on where it stopped. A day TheTVDB cannot list in full fetches again only the titles of its
  own kind.
- **Tasks — The task log viewer no longer reads "Last line 3 h ago" while a run works.** It now says
  how long ago the run was last active, so a run at work on a long file no longer looks stuck.
- **Tasks — A step whose work failed in part, or was stopped, no longer shows a check mark.** A step
  of a run or of a library scan showed the check mark when some of its files failed, when an app or
  a media server could not be read, and when the run was canceled or reached its time limit. It now
  shows the warning sign of a step done with errors, or shows that it stopped, and its count says
  how much of its work was done.
- **UI — A video played from the file's own address goes to the time asked while it loaded.** A seek
  made while such a video loaded was lost, and the video started at the place it opened at.
- **Tasks — Undo Rename gives back every file and subtitle that a stopped run renamed.** A run wrote
  each rename down for Undo only after it made it, so Undo of a run that stopped in between left out
  a file or a subtitle. Each file now goes into the list with its subtitles before it is renamed.
- **Connections — A run that restores watch history series by series waits once for a server that
  keeps no mark.** Write .plexmatch Files, Set Episode Order in Media Servers, and the other tasks
  that put marks back waited up to a minute for each series on a server that never kept the marks,
  about 100 minutes for 100 series. Once a run has waited the whole minute, it no longer waits for
  its later series.
- **Tasks — A canceled Restore Watch History says what it wrote.** A restore you cancel now ends
  with a line such as "Canceled after 4 marks were written. 4 were not seen on the server yet."
- **UI — Edit Tracks keeps checking a file while a track's language is one Tabularr does not know.**
  One unknown language made the dialog say that its checks were unavailable. The dialog now names
  that language as a problem of its track and keeps its other checks.
- **Tasks — Find Unrecorded Trash Files records or deletes at least one file before its time limit
  stops it.** In a large trash, a short time limit passed before the first file at every run, so
  nothing was ever recorded.
- **Tasks — Moves and copies of many files no longer run out of memory.** A move of 200,000 files
  could run out of memory before it started on a server with 1 GB, because the dialog and the run
  held its whole plan. Both now work through the plan a page at a time, and so do Copy Files, a
  retry, and Run for Real, so the memory stays the same whatever the number of files.
- **Connections — The background runner no longer waits on a share that stopped answering after a
  stopped move.** After a stopped move, no schedule ran and no folder was watched until the share
  came back. Tabularr now leaves that run for later while the share stays silent.
- **Deploy — A commit builds for Windows and the Mac after FrankenPHP rebuilt its release.**
  FrankenPHP replaces the files of its newest release each night, so a build of an older commit
  could no longer find the runtime it needs. tabularr.com now keeps those files, and the builds
  download them from there.
- **Deploy — Setup shows the checkbox that deletes your data whole.** On an installed Tabularr, the
  checkbox under Remove wrapped to a second line that the list cut off. It is now shown whole, and
  one click checks it.
- **Deploy — THIRD-PARTY-NOTICES.txt carries Mercure's and Vulcain's COPYRIGHT files.** The file now
  prints both whole beside the license text of their modules.
- **Library — A subtitle in a work folder is checked against its video.** New Subtitles showed
  "Video not measured" and "Audio not checked" for a subtitle beside its video in a work folder, and
  a check against the audio did nothing. The subtitle now finds its video by its name, as in a
  library.
- **Tasks — The Undo of a rename asks the media servers what the rename asked.** When a rename took
  the choice to ask connections to rescan from Settings, its Undo asked no server, and Plex went on
  listing the names the rename gave. Its Undo now asks the same servers.
- **Library — A new copy of an episode no longer takes over the history of a file that is still
  there.** When a library scan found a new copy of an episode while it could not open the folder of
  another copy, it listed the new copy as the next version of the other. Each copy now keeps a
  history of its own.
- **Tasks — A note that lists a run's languages names them in words.** A note such as "No subtitle
  file beside the video is named for en, und" now reads "for English or undetermined", and a note
  about a run limited to undetermined tracks no longer leaves them out.
- **Connections — A canceled run tells the media servers, Sonarr, and Radarr what it changed.** When
  a run that moves, renames, or changes files was canceled or stopped, the apps were told nothing
  about the files it had already finished, so a media server went on listing them at their old
  place. Tabularr now sends the same library scans of those title folders that the finished run
  would have sent. A run that asks no connection to rescan sends nothing.
- **Library — A move into a work folder deleted from the disk is no longer refused.** A move into a
  work folder that was deleted from the disk was refused because "the drive that holds these
  destinations is not answering". The move now makes the folder again. A share that is not connected
  still refuses a move, so files are never copied under its empty mount point.
- **Deploy — The Windows uninstaller's last message says what happened to your data.** It said that
  your data was still in `C:\ProgramData\Tabularr` "unless you chose to delete them", also after you
  deleted it. A message now says that your data was deleted, or where the data you kept is.
- **Tasks — The count at the top of the Task Monitor counts each file once.** A run that could not
  do its work on some files counted each of them twice.
- **Tasks — Remove .plexmatch Files no longer fills the Events page with a warning for each
  episode.** The run logged a warning for each video beside a file it deleted, though it changes
  only the `.plexmatch` files. It logs none now.
- **Library — A rename that stopped in the middle is finished by itself.** When Tabularr or the
  computer stopped during a rename, the library kept the old names until the next library scan, and
  a file could be left under a temporary name. The new task Finish Stopped Renames now runs by
  itself within a minute and gives each file its name, in the library too. It waits while the share
  that holds the files is not connected, and Settings → Status says so.
- **Tasks — File History lists a run of a Metadata task once.** A run of a task that changed only
  what Tabularr records about a file showed two lines in its File History. It now shows the change
  alone.
- **Tasks — A canceled run keeps the result of every file it finished.** The last files of a run
  that was canceled, or that a stop of Tabularr ended, could read "Not reached before the run was
  canceled" though they were finished. Each finished file now keeps its result, on Windows, on
  Linux, and for a run started in a console. The file the run was working on says so, and only the
  files it never reached are listed as not reached.
- **Tasks — A run that a stop of Tabularr's service ends reads as stopped.** When a package update
  stopped the service while a task ran, the run could read "The task stopped unexpectedly." It now
  reads "The task stopped when Tabularr was stopped. Run it again to finish it."
- **UI — Bulk Rename, Move to Folder, and Move to Trash of many files work behind a reverse proxy.**
  With thousands of files, a reverse proxy such as nginx refused the server's answer. The run still
  started, but the dialog stayed open and the table never showed the new names.
- **UI — A refused Bulk Rename keeps its reason in view.** The dialog's next preview wrote its count
  over the reason. The reason now stays until you change the rules.
- **UI — Space works after a Ctrl+click.** After a Ctrl+click, Space checked no row, or the row of
  an earlier click. It now acts on the row clicked last, in every table and list whose rows are
  checked.
- **Deploy — Deleting your data on Windows leaves nothing Tabularr wrote.** The uninstaller left
  some folders of downloaded tools, the backups from before an update, and small files of the
  runtime folder. It now deletes everything Tabularr put in its data folder, and still leaves every
  file you put there.
- **UI — On a Mac a Ctrl+click on a row opens the row's menu, as a right-click does.** The menu
  macOS opens for a Ctrl+click closed as soon as it opened, and the row was checked. The menu now
  stays open, and a Cmd+click adds a row to the checked ones.
- **Settings — A tool download that stood still says so.** It said that the download server could
  not be reached, although it had been reached.
- **UI — The selection bar of Title Tags works on a full page of 500 links.** With every link of a
  500 row page checked, Set Group, Set Appearance, Archive, and Direction were refused.
- **UI — A tab whose live updates were down shows the new file names.** A tab that lost its live
  connection while a rename, a move, or a task ran kept the old names until the page was loaded
  again. The table now reads its rows again when the connection comes back.
- **Performance — A rename asks Sonarr and Radarr for each title twice.** It asked four times
  before.
- **Connections — A library scan of one title on a Windows share reaches only that title in Emby.**
  Tabularr named the folder to Emby on Windows with forward slashes, which Emby took for no folder
  it holds, so it scanned its whole library instead.
- **Processing — A new output of a file never takes the name of an earlier one that still waits.**
  In rare draws of a temporary name, a later output replaced an earlier one of the same file in
  Staged Files, and the earlier one was lost.
- **Processing — A split's cut far from where it was expected names the time it was expected at.**
  The row says "Cut at 4:50, at a black screen 0:39 before the expected 5:29.", so you can check the
  distance.
- **Processing — The Outputs panel of a split gives its cuts and its parts' starts to the tenth of a
  second.** Staged Files and the file's row now give the same time for one cut.
- **Diagnostics — The message of a split names the file that was split.** A webhook, a script, and a
  chat message named the first part, and now name the file the parts replaced.
- **UI — A move, a rename, or the trash counts as a change in File History.** File History listed a
  run that moved a file, renamed it, moved it to the trash, or brought it back as No Change, hidden
  behind Skipped. Such a run now shows as Changed. A run that read the file and changed nothing
  stays No Change.
- **UI — Shortcuts with Option and a letter work on a Mac.** A key such as Alt+L, chosen on another
  computer, did nothing on a Mac and could not be recorded there.
- **UI — The Rename, Release Info, Move, Copy, Bulk Rename, and Delete dialogs act on the file that
  took the place of a replaced one.** When a task replaced a file while one of these dialogs was
  open, the dialog said that the file is no longer in the library. It now changes the new file, and
  a task you start from it takes the new file too.
- **Library — The library shows the subtitles that Sonarr or Radarr renamed at once.** Rename Files
  in Media Manager left the rows of subtitles such as `.en.2.srt` under their old file names until
  the next library scan of the title. The library now lists each under its new file name when the
  run ends.
- **UI — A page that names a replaced file shows the file that took its place.** The player, the
  download, the MediaInfo view, the subtitles, and Edit Tracks said that the file is not in the
  library when a task replaced the file after the page was opened. They now use the new file.
- **UI — A very long subtitle opens in every step of Edit Subtitles.** Fix ran out of memory with
  about 30,000 cues, and Cover Burned-in Subtitles with about 10,000, and the dialog then stayed on
  the list with no message.
- **UI — The cues of Edit Subtitles stay where you scrolled them when you change an option.** In a
  step with one subtitle, every change of an option moved the cues up by about a third, and Label
  went back to its first cue.
- **Processing — A subtitle track keeps its own check when its video is written again.** Two
  translations of one subtitle have the same number of lines, so a track could get the check of the
  other language.
- **UI — A folder that a task emptied leaves the table when the task ends.** After Move Files took
  every file of a folder to a place outside your libraries, the open Media Table kept listing the
  folder until the page was read again. The folder now goes once the task has ended, and the table
  stays where it was.
- **UI — The table stays where you left it when a task adds many files above it.** When an import or
  a library scan added many files above the rows on the screen, the table showed other rows at the
  same place. It now keeps the same rows on the screen.
- **Library — A title whose files left every library and came back opens the right folder again.**
  After a title's folder was moved outside your libraries and back by hand, its poster still led to
  the folder outside, which holds no file.
- **Tasks — Copy Files, Move Files, Import Files, and Rename Files no longer skip a file they
  already processed.** A file you copied once was skipped when you copied it to a second folder,
  with the reason "Already processed by this task", and a file you moved out of your libraries and
  back was skipped by its next move.
- **Tasks — No media server lists a file that still waits in Staged Files.** Where a program such as
  Autoscan asks Plex to scan the folder of every new file, or where Emby runs on Windows, the server
  listed files that still waited in Tabularr's hidden folder as episodes or movies of their own. A
  waiting file's name now ends in `.tabularr-part`, which no media server and no media manager
  reads, and it gets its real name when you accept it. A file that already waits when you update
  keeps its name, and you accept or reject it as before. If Plex still lists one, choose Scan
  Library Files in Plex.
- **Tasks — A file with a name near the limit of 255 bytes can be split and joined.** For such a
  name, a helper file's name was too long for the disk, so the task failed.
- **Library — A file keeps its versions wherever it is renamed or moved.** A file that was renamed
  to another episode, moved to another title's folder, or traded names with another file could lose
  its earlier versions in File History, or be listed with another file's. Its history and its
  checked subtitles now go with it. The update joins the earlier versions of files that were renamed
  or moved before it.
- **Library — A library scan leaves the folders of a running move alone.** A library scan that ran
  while a task moved or renamed files could make a second title of a folder the task was still
  filling. The scan now leaves those folders alone and scans them by itself once the task has ended.
  A title that an earlier move left twice becomes one title again at the next library scan.
- **Tasks — One title that cannot take its new folder no longer keeps the others from being
  updated.** When another title held the new folder, no app was told about that title's files. Every
  app is told now, and the next library scan merges the two titles.
- **Settings — Change Media Location moves a library back to a folder where one of its titles was
  left without files.** It refused such a location as one that already holds a title. That title now
  joins the title that moves to its folder, with its history, and Split Apart can take it apart
  again. A title that holds files there still keeps the location from changing.
- **Tasks — The reads a media server owes after a task are no longer lost on a busy database.** When
  another task wrote to the database while a task ended, Tabularr could give up on checking that
  each media server showed the task's changes. It now waits for the database.
- **Tasks — A task keeps the history of a file that was renamed before any library scan.** A task
  that was given a file renamed after the last library scan took it as a new file, so the library
  listed it twice, once without its history. The task now finds the file the library knew.
- **Library — A library scan that finds many folders gone, or merges many titles, lets other writes
  in.** On a large library, such a scan held the database for seconds or minutes, so tasks and pages
  failed with "database is locked". It now works a part at a time, and a scan that is stopped
  partway leaves the rest for the next one.
- **Library — A library scan that finds many copies of the same episodes is much faster.** For each
  new copy of an episode, a scan asked the disk about every copy it had found before. On a test
  computer, 60,000 copies took 194 seconds, where they took 3 hours and 49 minutes.
- **Connections — Restoring watch history no longer reports marks as failed that the server took a
  few seconds late.** A media server can go on answering with the old marks for some seconds. A
  restore now reads the marks that differ again, for up to about a minute, before it lists them as
  not taken.
- **Tasks — A move or rename of many files no longer slows down as it goes.** The last files of a
  large run took much longer than the first, and a move of a whole library took minutes to start.
  Each file now takes the same time, and a file whose content is unchanged keeps its MediaInfo
  rather than having it read again, so a move within one disk takes about a third of the time.
- **Settings — Change Media Location no longer refuses a location for a library path you removed.**
  A library path that was removed, and the files of it that are gone, no longer hold a file name at
  the new location.
- **UI — Compare shows on a version whose next one was renamed or moved later.** In a file's
  History, a version had no Compare once the version after it had been renamed. Compare now reads
  the version where it is now.
- **Tasks — The Staged button counts every waiting file while a run still works.** A file that
  waited for your approval was left out of the number in the top bar until its run ended. The
  button, the page, and the Task Dashboard now count the same files.
- **Tasks — A page that is open shows why a file waits as soon as a stopped install ends.** When a
  split or a join was stopped while it put its parts in place, an open Staged Files page could go on
  showing the file as being installed, with Accept and Reject turned off. Every open page now reads
  again when such a run ends.
- **Tasks — Reject names the right runs when you reject files of several runs.** With Skip on Later
  Runs, its question spoke of one task and one run whichever files were selected.
- **UI — The totals at the top of Staged Files stay on the page with a large browser font.** The
  last totals ran past the right edge of a narrow window. They now go to a second line when they do
  not fit.
- **UI — A screen reader names the file that Accept installs and the sort that the size heading
  applies.** Each row's Accept said only "Accept", and the heading that holds two sorts did not say
  which was applied.
- **UI — A page that updates itself keeps your place.** When a list gained or lost its page
  controls, the keyboard focus left the button it was on and an open preview started over.
- **Desktop — On a Mac with a nearly full disk, the app starts again once there is room.** The first
  open of a new version copies its server, and on a full disk the copy could miss files, so the app
  never started, even after you freed space. It now says that there is not enough space, and copies
  the server again when you open the app once there is room.
- **Desktop — On a Mac, the server follows an app you replaced while it was closed.** An app
  replaced by hand and next started at sign-in showed its icon while the old version of the server
  went on running. The app now starts its own server.
- **Library — A file's History no longer lists a file that only had the same path once.** When a
  file was renamed and another file later arrived at the old path, the History of each listed the
  other as a version of its own. A file replaced in place still lists the file before it.
- **UI — A filter by People Count or Distinct Role Count finds every file whose column passes it.**
  A filter such as People Count > 5 left out some files that the column showed with more.
- **Backup — Restore Complete shows every note after a restore that the next start applies.** When
  the next start applied the settings of a restored backup, Restore Complete could look as if
  nothing needed your attention, and pages could go on with the settings from before. Every part of
  Tabularr now waits until the settings are applied, and settings that could not be applied are
  named in the report.
- **Tasks — The Task Dashboard opens quickly when the history holds very large runs.** With 5,000
  runs in a test, 30 of them of 50,000 files, the list took 7 seconds to read and now takes a few
  milliseconds.
- **Performance — The web server gives back the memory that a very large request took.** After a run
  of 50,000 files, the web server kept about 90 MB that nothing used, which a server with 1 GB of
  memory then lacked.
- **Library — A file that moves while its MediaInfo values are worked out in the background gets
  them in the same pass.** After an update that changes such values, a file that a task moved or
  renamed meanwhile was left out of filters and sorts for up to 6 hours.
- **Library — A library scan leaves a file on the episode Sonarr has it on.** A file whose name
  gives two episodes, and that Sonarr has on one of them, went back to both at the next library
  scan. It now stays where Sonarr has it.
- **Processing — Every rename lets files trade names.** When two files each take the name the other
  one has, the rename tasks, Rename Files in Media Manager, and Bulk Rename left them with their old
  names. Each file now gets its new name in one run, with its subtitles and images, and Undo Rename
  gives every old name back. When one of the files cannot be renamed, all of them keep their names,
  and the report says why.
- **Connections — A file Tabularr renames, converts, or joins keeps its details in Sonarr, Radarr,
  and Lidarr.** The media manager read such a file as a new one, so it lost its release group, its
  languages, and its quality, which were then guessed from the new file name. Each file now keeps
  them, and only what the new file name says takes their place. Undo Rename gives back the details a
  file had before. When the media manager does not answer, Tabularr gives the details back once it
  does.
- **Tasks — Undo Rename gives every file its name back after a power cut.** When the computer lost
  its power during a rename or a move, Undo Rename could miss the last files the run had renamed.
- **Tasks — List mode of Bulk Rename keeps the text after a dot.** With Keep Original Extensions on,
  a name such as Mr. Robot lost everything after its last dot. Only a file extension is replaced
  now, so a title with a dot in it stays whole.
- **Processing — Rename Files in Media Manager keeps each subtitle with its own video.** After files
  had changed episodes in Sonarr, a subtitle could end beside another video. The files beside such
  videos now wait until Sonarr has renamed the videos.
- **Processing — Undo Rename works for videos that have seek previews.** Rename Files in Media
  Manager could not be undone when Jellyfin kept seek previews in a folder beside one of the videos.
- **Tasks — A task stopped in the middle of a move on an NFS share is followed up right.** An NFS
  share can show a file under its old name for more than a minute. In that time, Undo Rename could
  leave a file with its new name, and Restore could say that a file could not be moved although it
  was back. Each now asks the folder which files it holds.
- **Connections — Recent Requests names every episode Plex asked about.** A request for a file of
  several episodes named only the first of them, and now reads as S02E18-E19.
- **Library — An episode counts as removed only while no file holds it.** When a file of two
  episodes was replaced by a file of one of them, the lists of removed files no longer named the
  other episode. A removed file is now listed until every episode it held has a file, and the list
  says which one is still missing.
- **UI — The totals of a season and of a title count each file and each episode once.** The totals
  of a season, a disc, and a title counted a file of two episodes twice, and some counts read only
  the first episode of such a file.
- **UI — Every text names each episode of a file that holds several.** New Subtitles, Edit
  Subtitles, the notifications, and other messages named only the first episode, or wrote S01E04-E06
  for a file of episodes 4 and 6.
- **UI — The options button of the library band is as high as Explore Library beside it.**
- **Connections — A run names a connection that answered only with errors.** A run in which an app
  answered every request with an error of its own ended as Completed. It now names that connection
  first, with the reason, and ends Completed with errors.
- **Tasks — Lock and Unlock Titles and Summaries in Media Servers name the reason of every server.**
  When a title is in several media servers and the run changed none of them, its row gave the reason
  of one server alone. It now names each reason and its servers.
- **Tasks — Write .plexmatch Files counts the files whose episode Plex lists nowhere.** The row of a
  series counted such a file among the files that are right by their names, and now counts it in a
  line of its own.
- **Tasks — The subtitle tasks name every reason they left a subtitle.** When a video's subtitles
  were left for different reasons, the row in the Task Monitor gave one of them, or a general one
  such as "No track synced to the audio". It now counts the reasons, with a line for each that names
  its subtitles. Fix Embedded Subtitles now lists a track it would take too many cues from, rather
  than calling it fine.
- **Library — A renamed video's subtitles and other sidecars keep their whole ending on a Mac.** An
  accented letter can be stored in two ways, and where the video used one and its subtitle the
  other, a rename cut the subtitle's name in the wrong place.
- **UI — An HEVC video in an MKV plays to its end in Safari and in the Mac app, and an H.264 one
  with open GOPs plays in every browser.** An HEVC video made with x265's own settings stopped about
  two seconds after it started, and an H.264 video as many recordings of a broadcast have it stopped
  at its second keyframe. Both now play, and a seek lands where you ask.
- **Library — Renaming a folder in letter case alone works on Windows, on a Mac, and on a share that
  ignores letter case.** Renaming `the office` to `The Office` ended with "File is already in the
  destination folder" for every file, and the folder kept its name. The folder is now renamed, with
  everything in it.
- **Settings — A tool you install with your system's package manager is found without a restart.**
  Media Tools and the tasks kept saying that a tool was not installed until Tabularr restarted.
  Reload the page a few seconds after the install, and the tool is there.
- **Library — Monitor for Changes starts by itself once you install the tool it needs.** A Tabularr
  that started without `inotifywait` or `fswatch` watched no folder until it restarted. It now looks
  for the tool again every minute.
- **Settings — The sentence under a Settings page's title is shown whole.** It ended in three dots
  on several pages in a window 1024 pixels wide. Every settings page now starts 12 pixels lower, so
  the sentence also stands clear of the first section where it takes two lines.
- **Library — The last line of a library scan's progress says "MediaInfo and matching done".** It
  said "Enrichment done", a word no setting uses any more.
- **Connections — Plex, Jellyfin, and Emby hear of a change in a title whose folder is a library of
  its own.** Where one library holds every series and another holds the folder of one of them, or of
  one season, some media servers were sent no library scan after a rename and went on showing the
  old file names. Tabularr now sends the library scan of such a folder to every library that holds
  it.
- **Processing — A subtitle track that a task rewrites in an MKV no longer reads as a dubbed
  track.** A player takes an Original flag that is turned off to mean a dub, and a rewrite wrote
  that flag on every track. A rewritten track now names only the flags it had.
- **Processing — On Windows, a video that plays in Tabularr's own player can be replaced, moved,
  renamed, deleted, and restored.** Windows does not move a file that is being read, so a task,
  Move, Rename, Move to Trash, or Restore could fail while the video played. Tabularr now ends its
  own reads of a file just before it moves the file, and the player goes on with the video it
  opened.
- **UI — A video goes on playing after a task replaced it.** The video stopped without a word, or
  waited about 30 seconds. It now goes on where it was, and a video that can no longer be played
  says why.
- **Processing — The text subtitles of a MOV video are read.** The tasks that work on the subtitles
  inside a video failed on them or passed them by, because a MOV names its text tracks in another
  way than an MP4. A MOV whose video track names no language is no longer refused.
- **Processing — An MP4 with chapters keeps its chapter track with FFmpeg 9.1.** With that version,
  a task that wrote a subtitle track into an MP4 with chapters failed, or left the chapters out.
- **Processing — Fix, Clean, and Convert read every cue of a WebVTT subtitle.** Text after a line
  that holds only spaces was lost, and a cue that follows another with no empty line between them
  was read as text of the one before it.
- **Tasks — A stopped run leaves no track file behind.** A run that writes a subtitle track into an
  MKV and was stopped during the write left a small file in the folder `.tmp` beside the video.
- **Library — A WebVTT track that FFmpeg wrote into an MKV or a WebM is listed as WebVTT.** Edit
  Subtitles called its format Other and offered nothing for it.
- **Connections — Restore Watch History After Renames puts the marks back in more cases, and waits
  less.** It waited 30 minutes for a media server that was not asked for a library scan, and gave up
  on a series whose folder was renamed in Jellyfin or Emby, on one that two Emby libraries hold, and
  on one that two libraries show in two episode orders. It now puts each mark back on its own
  episode there, and goes on after Tabularr stopped while it ran. Its closing line names a server it
  left out and what to do. The watch history stays saved until it is put back.
- **Connections — Plex stops listing a title at the folder it left.** When a renamed or moved title
  had a video with an identical copy elsewhere in the library, Plex went on listing that video at
  the old path too. Tabularr now sends Plex one library scan of the old folder, once Plex lists
  every file at the new one, which keeps the title's watched marks and added dates.
- **UI — Every page loads without counting the albums with no match again.** The Unplaced Albums
  warning counted the albums of every library path on each page, which made each page slower on a
  large music library.
- **Settings — Copying the formats from Sonarr or Radarr says why it failed, and shows that it is
  working.** The message says whether the service did not answer or refused its API key, and the
  button is busy until the service answers.
- **Settings — The examples of the Wrap menu show your own version tag prefix.** They showed the
  built-in prefix whatever Prefix held.
- **Settings — A default whose preset or library was deleted shows what the Media Table opens
  with.** Default Column Preset and Default Filter Preset showed an empty box, and Default Library
  counted libraries that are gone.
- **Settings — An open help in the Health section of Status says what the row under it says.** When
  the section was drawn again, an open help went on naming the connections it was opened with, or
  closed. It now takes the new words and stays open.
- **UI — A screen reader reads the name, the badge, and the description of a menu's option as
  separate words.** It read them as one word.
- **Diagnostics — A log no longer fills with the sound of a video.** At the Debug level, comparing a
  video's speech with a subtitle wrote the sound itself into the log as thousands of unreadable
  characters.
- **Diagnostics — A script's message stays readable when it holds a control character or comes in
  UTF-16.** One such character in the output of a script made Tabularr leave the whole output out of
  the log. The words are now kept.
- **Diagnostics — A connection that is down no longer counts a second time as failed tasks.** While
  a connection was unavailable, Settings → Status named it and also counted each scheduled run that
  could not reach it under failed tasks, where the count stayed after the connection was back. A run
  whose only problem is a connection that Status already names is no longer counted there. Runs from
  before the update stay counted until you dismiss them.
- **Connections — A second connection that becomes unavailable sends an alert of its own.** A Health
  Alert was sent for the first connection only, so nothing was sent when Plex went down while Sonarr
  was still unavailable. Each connection that becomes unavailable is now sent once.
- **UI — Closing the video player no longer holds the server for up to half a second.** On Linux and
  macOS, Tabularr deleted the converted parts of the video before it answered. It now deletes them
  afterwards.
- **Deploy — On Windows, a start of Tabularr no longer waits up to 12 seconds on a network that
  drops requests.** When Windows' list of root certificates was out of date, each start waited for
  Windows to fetch a new one, which a firewall can block. Tabularr now waits at most a second.
- **Tasks — Run Again says it runs the task again.** It said "Retrying as task #33.", the words of
  Retry Failed. It now says "Running again as task #33.", and the row says "Run again from #32".
- **Tasks — A finished run's sentence on the Events page names the files it blocked and skipped.** A
  run whose every file was blocked, as when mkvmerge cannot run, said "0 files were checked; nothing
  was changed.", which read as clean. It now says how many files were blocked or skipped.
- **Tasks — A file a task settles on its own keeps its result on its own row.** In a large run, the
  result of a series' `tvshow.nfo` could be written on the row of a video, so its own row said it
  was skipped with no reason.
- **Tasks — A run on a folder typed in another case finds its files on a Linux disk that ignores
  case.** On such a disk or share, such as an SMB share or an NTFS disk, a run that named a folder
  in another case, the library's own folder included, found none of the library's files, or listed
  each as a new file. The folder now takes the spelling the disk holds.
- **Deploy — On Windows, the Tabularr tray icon comes back after an update.** After some updates, no
  tray icon came back until each person signed in again. Setup now starts each icon it closed.
- **Deploy — After an install or an update on Windows, the first page opens without a long wait.**
  Microsoft Defender read every new file when Tabularr was first opened, about a minute on a
  computer with two cores. Setup now starts Tabularr once and opens the first page while its own
  progress shows.
- **Library — A library scan that changes no title still makes the title merges Tabularr owes.**
  When a connection's data was cleared, a title could keep the values of that connection until a
  later scan changed a title. Every library scan now works them out.
- **Connections — Tabularr waits as long as each Jellyfin and Emby server before it reads it again
  after a library scan request.** Tabularr reads the server's Library Monitor Delay, so a server set
  to wait longer than a minute no longer starts its wait over.
- **Deploy — `bin/install-tool.php` downloads FFmpeg, MediaInfo, and MKVToolNix only on Windows.**
  On Linux it fetched the Windows download, and it now says to install them with the system's own
  packages.
- **Tasks — A staged output on a drive that does not answer reads Drive not answering.** Staged
  Files showed a red Missing for a file on a drive that gave no answer, such as a network share that
  is asleep, as if the file were gone.
- **Library — A file a task rewrote keeps the File Added date it was first added on.** A file that a
  task replaced with a new version took the new version's date when no media server dates it, so
  Recently Added listed it as new.
- **Library — A lyrics file goes with its song.** A lyrics file of an album, such as `01 - Tide.lrc`
  beside `01 - Tide.flac`, now goes on its song's line, as a subtitle goes on its video's, so the
  song's History lists it.
- **UI — A dialog opened from a menu gives the focus back to the menu's button.** Closing a dialog
  that a row of a menu opened put the focus on something else. It now goes to the button that opens
  the menu.
- **Processing — Fix Subtitle Files writes a WebVTT file back as WebVTT, and names the formats it
  works on.** With `vtt` added to Required Extensions, a fixed WebVTT file was written as SRT text
  under its `.vtt` name, which a player refuses. The file now stays WebVTT. A file in another
  format, such as ASS, is skipped with the formats the task works on, where it failed with a message
  about an empty subtitle.
- **Processing — A subtitle task no longer drops a track of an MKV that mkvmerge cannot read.** A
  task that changes or adds a subtitle track inside an MKV wrote the video again without any track
  mkvmerge cannot read, such as some DVB subtitle tracks, and said nothing. Tabularr now keeps such
  a track, and compares every track, attachment, and chapter with the video's before the new file
  takes its place. A video that would lose any of them is left as it is, with a result that names
  what it would lose.
- **UI — The New Subtitles page shows the Alerts counts and the other rows of a checked video as
  they are now.** The counts in the Alerts menu, and the other rows of a video whose check against
  the audio had ended, stayed as they were until a reload. Both now follow by themselves.
- **UI — The strip of Edit Subtitles shows what the check against the audio found as soon as it
  ends.** The strip above the steps kept saying Audio not checked after the check had ended, until
  the dialog moved to another subtitle.
- **UI — Another subtitle in a step of Edit Subtitles opens at its first cue.** It showed its cues
  scrolled as far as those of the subtitle before. Each subtitle now keeps its own place.
- **UI — The Column, Filter, and Style Preset Builders keep their name and description inside the
  window.** In a window 960 pixels wide or narrower, the end of the Description field was cut off.
- **Deploy — The install log of a Windows service no longer says the server did not stay up when it
  is still starting.** Setup stopped asking after 30 seconds, which a first start on a slow computer
  did not meet. It now waits up to 90 seconds.
- **Deploy — Install Update does not install while a task that started during the download runs.**
  It checks the running tasks again just before it installs, and stops the update when one is
  running.
- **Deploy — A build newer than every release is no longer called the newest release.** Check for
  Updates and the Updates card say that the running build is newer than the newest release on its
  channel, and name that release.
- **UI — The rows of a tab under the title band no longer cover the path bar.** While the sheet
  under the band opened, a tab's rows drew over the path bar and the files under it.
- **Tasks — The Find Mixed and Find Abnormal Episode tasks always compare each file with its own
  season.** A run in batches of a title or of every file, which only `--batch-mode` on the command
  line sets, compared each file with the files of other seasons.
- **UI — The Status column of Edit Subtitles shows every chip whole.** It cut a chip at its left.
  The column now takes the width of its widest chips.
- **Connections — Tabularr keeps knowing that a server holds a title whose files are gone.** Once a
  title's files were gone, Tabularr forgot that the server still listed it, and its next request
  could name the whole library rather than the title's folder. It now remembers the title until the
  server no longer lists it.
- **Tasks — A run by season or title counts what it deferred.** A run in which every title was
  deferred counted the titles as files, and a run that changed a title and deferred a file said
  "Nothing was processed". Both now say what they changed and how many files they deferred.
- **Backup — A failed restore on the recovery page says to choose a backup.** It said to press
  Restore Backup again, which for a damaged backup fails the same way.
- **Deploy — The command that reads the recovery code works in a folder whose name has a curly
  apostrophe.** On Windows, that command and the start of a task failed for a data folder whose path
  holds a curly quotation mark, such as `Pat’s`.
- **Settings — Idle web workers give their memory back even while tabs are open.** With Idle Memory
  Release on, a page that refreshes itself in an open tab counted as use, so the web workers kept
  their memory. They now restart once nobody has opened a page, clicked, or typed for the idle time,
  and pages the other workers answer meanwhile no longer wait. A video or audio that plays, and
  typing in a dialog, now count as use. The log says how much memory each release gave back.
- **Library — A new folder on a watched Windows share is scanned once.** A new title folder on a
  share that Tabularr watches from Windows started a second Library Scan of the same folder about 16
  seconds after the first.
- **Library — A library scan that finds a file gone tells the media servers.** Plex, Jellyfin, and
  Emby are sent the same library scan of the title's folder that a scan sends for a new file, so a
  deleted episode or movie no longer stays listed until the server's own scan. A scan started from
  the command line does the same.
- **Library — The library band says a library is not counted yet before its first count.** Before
  the first count, its Recently Added shelf said "Nothing in the last 30 days". It now says "Not
  counted yet".
- **Library — A click in the Media Table no longer waits behind the path bar.** The path bar asked
  the disk about every entry of a library folder at each click, which took almost five seconds for a
  large library on a network share. It now asks once and stops at the first folder it finds.
- **Tasks — The progress card of a queued task says Queued.** It added "Waiting for an available
  worker." whatever the task waited for, which the Monitor window names above.
- **Processing — A subtitle file named with pob or enm keeps its language.** A file such as
  `Movie.pob.srt` reads as Portuguese (Brazil), and one such as `Movie.enm.srt` as Middle English,
  as a track tagged with either code does.
- **Processing — Extract Subtitles cleans SRT and ASS files and places a WebVTT file as extracted.**
  With Clean Extracted Subtitles on, a WebVTT track was refused and logged. It is now placed as it
  was extracted.
- **Tasks — A script task's SubtitleFiles lists every subtitle file beside a video.** SAMI, TTML,
  DFXP, and SBV files are listed too.
- **Docs — The texts about a media server's requests say which request it gets.** The texts of Look
  for New Orders, Set Episode Order in Media Servers, Write NFO Files, and Lock and Unlock Titles
  and Summaries in Media Servers now say metadata refresh or library scan where they said refresh.
- **Tasks — Delete Title leaves an NFO file it deferred where it is.** When the run deferred an NFO
  file that may still be open for writing, the file could go to the trash with the title anyway.
- **Tasks — Stopping a run names what it removed.** The line now names output files and folders
  apart.
- **Tasks — Staged Files names the ASS tags Remove ASS Tags from SRT Files translated.** The
  output's row reads "2 ASS tags translated to SRT formatting" in place of "2 translated to srt".
- **UI — The library band has the band options button.** It sits to the left of Explore Library and
  shows Full, Slim, and Pin Open Across Selections, so a slim band can be made full again without
  opening a title first.
- **API — Import Files makes a destination folder inside a library that does not exist yet.** A
  script that imports a new series can now name a folder that is not made yet. A destination outside
  every library is still refused.
- **MediaInfo — An Opus track that opusenc encoded with no mode named has the Bit Rate Mode VBR.**
  opusenc encodes with a variable bitrate unless it is told otherwise. Tracks already read are
  worked out again in the background, without reading the files again.
- **Connections — Plex adds and takes away a file that lies directly in a library's own folder.** A
  library scan that finds such a file now asks Plex for a library scan of the folder that holds it,
  because Plex does nothing with a request that names the file.
- **Library — Turning Monitoring on or off in Setup and importing settings keep a library another
  page adds at the same moment.** A library added in another tab while either ran could be deleted.
  Both now wait for the other page's change.
- **Tasks — Every copy a task writes checks the free space first.** Copy Files, Import Files, Move
  Files to another drive, Upload Subtitles, the copies kept in the trash, and a subtitle written
  over its original now check the disk before they write, rather than failing partway. A refusal
  says how much space the file needs and how much is free.
- **Library — A subtitle or NFO file named in other letters than its video belongs to the video on a
  drive that ignores letter case.** On Windows, on macOS, and on such a Linux folder, `MOVIE.en.srt`
  and `movie.nfo` now go with `Movie.mkv` in a library scan, in every rename and move, and to the
  trash. On a drive that tells letter case apart they stay other files.
- **Tasks — An Accept that the trash refuses says so, and the advice fits the trash folder.** The
  run says "The trash could not take a file that Accept moves there.", and says whether to make the
  drive writable, change the folder's permissions, or choose another trash folder.
- **Settings — An install that fails on a certificate says so.** It said only that the download
  failed. It now asks for the computer's list of certificate authorities to be updated.
- **Tasks — Move Files and Import Files leave no empty folder behind for a file they put off.** When
  a file waits because it changed moments ago or another program has it open, the folder made for it
  is removed again.
- **Diagnostics — A row about a file that could not be moved, copied, or written says what the drive
  did.** Such a row gives the reason in plain words, such as "The trash folder /srv/trash2 is
  read-only.".
- **Tasks — A track's format reads the same on every page.** Every page names a format as the media
  table does, such as TrueHD where MediaInfo says MLP FBA.
- **Tasks — A run's Started line on the Events page says what it was started on.** It names a
  library, a title folder, a folder, or a file with its count, as "on 1 library.", where it called
  every target a file.
- **Tasks — A running task's counts move on a page left open.** The count under a running task's
  results bar, and the count in the task monitor, changed only when the page was drawn again. They
  now move as the run works, also for a task started from the command line, which shows its line and
  its steps too.
- **Tasks — Two scans started at the same moment queue one Library Scan.** When a schedule and a
  folder change started a scan at the same moment, each queued one, and both ran.
- **Tasks — Rebuild Track Size Metadata repairs every MKV that holds another file's sizes.** FFmpeg,
  HandBrake, Tdarr, and Unmanic keep the size tags of the file they encode, and the task missed some
  of those files. It now takes every MKV whose tags another program wrote as one with wrong track
  sizes.
- **Tasks — A run from the Tasks page or a schedule replaces the waiting output of a file another
  program changed.** Staged Files then holds one row for the file, the new output, and the older
  output goes to the trash.
- **Tasks — The results bar of a run adds up to the whole run.** The part for files left as they
  were no longer leaves a gap beside the failed files.
- **Library — A new folder that only Plex, Jellyfin, or Emby names is scanned as soon as that server
  answers again.** When a media server did not answer, a new folder that only its changes name
  waited for the next Library Scan. Tabularr now reads the server again as soon as it answers.
- **Library — A folder that changes while a long Library Scan runs is never left unscanned.** A
  folder that changed just as a running scan had passed it could be left out of the scan that waited
  behind it. It now waits in a list of its own until a scan has read it.
- **Library — An NFO file goes to the trash with its video, and comes back with it.** In Move to
  Trash, an NFO file that the run met before its video went to the trash on its own, so restoring
  the video did not bring it back. It now goes with its video, and its row says so. When the video
  cannot be moved, the NFO file goes on its own.
- **Tasks — A run's closing sentence counts the outputs it staged.** A run that staged three files
  now reads "Completed: 4 checked, 1 changed, 3 staged of 4."
- **Tasks — A run that found one file says "1 match".** It said "1 matches".
- **UI — Two rows of the top search that read the same name their library or their folder.** Two
  copies of one series or movie, such as a dub kept in another library, showed the same name and
  year in the top search. Each such row now names its library, or its folder when one library holds
  both.
- **Performance — The path bar of a title no longer reads every title's name.** Each fetch of the
  Media Table opened on a title read the names of all titles, which took about 23 ms on a large library, and
  now takes well under 1 ms.
- **Tasks — Look for New Orders counts the shows a media server does not hold.** The run's line said
  once "Plex does not hold this series." however many it missed. It now says how many.
- **Tasks — Read Detailed MediaInfo with nothing to read says so.** It said "no files were found in
  the selected location", as if a chosen folder were empty.
- **Tasks — A second run with Skip Processed Files on no longer runs out of memory on a large
  library.** Before its first file, such a run read every file the task had ever processed, and
  could end with "Worker exited unexpectedly". It now reads what it needs a part at a time and skips
  the same files as before. A run whose list of files cannot be saved, as when the disk is full, now
  stops before it works on any file.
- **Tasks — An Accept Staged Output run that could not install says why on the Tasks page.** The
  run's row said only "Could not install the staged output". It now gives the reason, such as "A
  file took a name the output goes to after the output was staged."
- **Tasks — Tasks no longer run out of memory on a library of millions of files.** A task held every
  file of its run in memory from the start, so some ran out of memory from about 1.6 million files
  on. Every task now holds a few thousand files at a time, in every batch mode, with the same
  results. A run stopped while it is still finding files says so in its Task Monitor.
- **Tasks — Two rows of one name in a task's list name their library.** A series whose folders of
  one name sit in two libraries gave two rows that you could not tell apart. Each now names its
  library, or its folder where one library holds both.
- **Tasks — Rename Title Folders to Match Media Manager leaves a file that has no title folder.**
  For a file directly in a library's folder, the dry run promised to rename its folder and the real
  run failed. Both now leave the file and say why.
- **Library — A Library Scan's line says what it waits for.** Once MediaInfo is read, the line names
  the media managers and media servers the scan still waits for, where it said "waiting for the
  satellite lanes".
- **Tasks — A task leaves an original alone while another task's new file made from it waits in
  Staged Files.** A second task could change the original, which left the waiting file with nothing
  to replace. Every task that changes files now skips such a file and says whose new file waits. A
  restore that would replace the original refuses too.
- **Tasks — A split stopped while FFmpeg cuts leaves no half-cut part behind.** The cut part stayed
  in the hidden `.tmp` folder beside the file until the daily cleanup. The stop now removes it.
- **Tasks — Join Video Parts joins parts that have subtitle files again.** Such a join failed with
  "The joined file does not have the tracks of part 1" and joined nothing.
- **Library — Library Scans no longer queue one another without end.** When a media server named a
  file that Tabularr does not hold and then did not answer, each Library Scan queued another scan of
  the same folders, about two a second, until Tabularr was restarted. A folder is now queued once
  for each change a server names.
- **Library — A scan of a new folder finds its movie or series on a media server that names it
  otherwise than the folder.** The scan searched the media server by the folder name, so it found
  nothing when the server's title differs from it. It now reads the title by the IDs the server gave
  for it.
- **Tasks — Check Actual Subtitle Language checks the text tracks of an MP4 or an M4V.** A timed
  text track was left out of every run, and a track that was read could be taken from another
  subtitle of the file. Each text track is now read from its own stream.
- **Tasks — A run on named files lists a file that was deleted since.** A run on named files, such
  as Retry Failed, now lists a file that was deleted meanwhile as File not found under Blocked,
  where only the run's log said so.
- **Library — The Library Scan dialog's finished rows say what they read.** A Jellyfin or Emby row
  kept "Finishing up" beside its name until the whole scan ended. It now says what it read, such as
  "4 titles, 4 files", as soon as its read ends.
- **Tasks — A split installed at once names the original's file that stayed in the folder.** When
  the trash does not take a file of the original, such as its subtitle, the run's row now says "Not
  moved to the trash" with the file name.
- **UI — Episode Cuts no longer slows the file menu.** The file menu read every file that waits in
  Staged Files each time it opened, which took 0.9 seconds with 20,000 files waiting.
- **Library — Get Recent Changes from Managers and Servers ends With errors when a media server does
  not answer.** Such a run ended Completed although it had not read every title. It now ends With
  errors, and its message says how many requests the server did not answer and that the next run
  reads those titles again.
- **MediaInfo — An MP4 whose edit list starts late counts the frames it holds.** The Frame Count
  column showed far too many frames for a file cut out of a longer recording. A read now counts the
  frames of the video's own length, and the update corrects the stored files without reading them
  again.
- **Tasks — A deferred title says what holds it.** A title whose folder waits for a file in use now
  names the file and what was found, such as the media server playing it, where it named only the
  file or a count of deferred files.
- **Connections — A movie loose in a library's folder appears in Plex after Write NFO Files.** Plex
  was not asked to read the NFO file of a movie that lies directly in a library's own folder. Each
  such library now gets one library scan once the run is over.
- **Library — A file on a share whose clock runs ahead waits until its copy ends.** A file still
  being copied to a share whose clock runs ahead was taken for finished, so a scan read it partway
  through its copy. It now counts as still being written until the server's clock passes its time. A
  time more than an hour ahead counts as a wrong time, so no file waits for it.
- **Library — A Library Scan's Plex row shows the full metadata it reads in its count cell.** While
  Plex's titles or episodes are read in full, the row shows how many have been read of how many, as
  Jellyfin's and Emby's rows do.
- **Connections — A Jellyfin series that Jellyfin no longer holds no longer holds up Get Recent
  Changes from Managers and Servers.** When Jellyfin gave a series a new ID, such as after its
  folder moved, every run asked for the old one again, about ten seconds a series, and with a few
  hundred of them stopped at its one-hour time limit. Tabularr now removes a series Jellyfin no
  longer holds, and asks no second time for what a server refuses.
- **Connections — Jellyfin and Emby read a whole library once per task, not once per changed
  folder.** These servers read a new, renamed, or deleted title folder only through a library scan
  of the whole library, and a task that changed many folders asked for one each time. It now sends
  each library one such scan when it ends. None of these requests is a metadata refresh.
- **Connections — Sonarr, Radarr, and Lidarr are asked to rescan a title once, however many of its
  folders changed.** A move over three season folders of one series sent Sonarr three rescans of the
  whole series, and each track loose in a Lidarr root folder made Lidarr rescan that folder. Each
  title, and each such folder, is now asked for once in a task.
- **Connections — A library scan never asks Sonarr, Radarr, or Lidarr to rescan a whole library.**
  When a scan found changed files in many titles, it asked Sonarr, Radarr, or Lidarr to rescan every
  title it holds. It now asks for each changed title alone, 25 at a time. Only Rescan All in a
  connection's menu on the Connections page rescans a whole library.
- **Connections — Tabularr no longer asks Plex for a metadata refresh of a whole library.** Since
  0.1.0-beta, after a title folder was moved or renamed, and after some other changes, Tabularr sent
  Plex a request that Plex turned into a metadata refresh of every show in the library. A rename of
  55 folders kept Plex busy for about ten hours on a library of about 2,500 series. Tabularr now
  sends a library scan of the changed title's folder, which is light, and one library scan of a
  whole library only where no folder reaches the change. The only metadata refresh it sends is of a
  single title, such as one you confirmed on Metadata Matches.
- **Connections — Subtitles beside the videos of a folder Tabularr renamed play in Plex again.**
  Plex reads the subtitle files beside the videos again only in a folder whose modified time
  changed, and a renamed folder keeps its time. Tabularr now sets the time of a folder it moves or
  renames, or asks Sonarr or Radarr to rename, before the library scan. The Plex connection's new
  Allow Setting Folder Times, on by default, turns this off, and Tabularr then asks Plex to refresh
  that one title's metadata instead.
- **Security — Two Tabularr servers opened in one browser keep a sign-in each.** Two of them opened
  under one address, at different ports, took each other's sign-in, so pages had requests refused.
  Each installation now names its cookies by a key of its own.
- **Library — A file copied over a library file keeps its row until the copy ends.** While a file
  was being copied over one in the library, a page that showed it started scan after scan, and a
  player open on it stopped. A scan now leaves a file that is still being written, and reads it two
  minutes after the copy ends. When a file changes under an open player, the player says so and how
  to play the new one.
- **Library — Long Name Handling cuts the titles of a file of several episodes as Sonarr does.**
  When the name of a file that holds two or more episodes was too long, Tabularr and Sonarr
  shortened it differently. It now keeps the first and the last title around `...` when both fit,
  else the first title, as Sonarr does.
- **UI — Restoring a file on the Trash page keeps the list.** A Restore button in the list of
  Settings → Trash put a line of raw data in place of the whole list. The list now stays, and the
  row says it is restored.
- **Library — Move to Trash and Delete Title take NFO files with them.** Move to Trash of a film's
  video left its `movie.nfo` in the title folder, and Delete Title left every NFO file. Move to
  Trash now takes the NFO file named for a video, and Delete Title takes every NFO file of the
  title, while one that belongs to a video that stays is kept. Restoring the file or the title puts
  its NFO files back.
- **Processing — Keep Every Line no longer shows the lines it holds at the start all at once.**
  Lines a sync would move to before the start of the video were all shown at 0:00 at the same time.
  They now show one after another before the first line that stays, each for at least 1 second.
- **Processing — A subtitle track whose text Tabularr failed to read says so.** The row said Not
  read yet, as if no read had been tried. It now says Read failed, and that New Subtitles tries
  again after 5 minutes.
- **UI — An MKV without Cues whose video starts late shows the right first picture.** With FFmpeg
  5.1, which Debian 12 ships, the first picture of such a video carried a wrong time in the player.
- **Connections — The Episode Matching card counts a slow server's files within a minute.** After
  you set an order on a slow media server, the card showed the counts from before the change until a
  read 5 minutes later. Tabularr now also reads the series 2, 3, and 4 minutes after the change.
- **Library — A second copy of an episode no longer hides behind the first on an Episode Matching
  card.** The On Disk cell counted episodes and called them files, and Tabularr read only the first
  file of each episode, so a second copy that held another episode was never noticed. The cell now
  says "8 episodes", and Compare Episodes lists each further copy in a row of its own, tagged Copy.
  A copy whose file name gives another episode makes its episode one to review. The update checks
  every series that has two files of one episode.
- **UI — A click on an order's name on an Episode Matching card never leaves the panels of another
  order to press.** The panels of the order shown before stayed for a moment after the click, so a
  button pressed then could set the order you had clicked away from. They now leave at once.
- **Tasks — A run that waits for its start time is no longer shown as active all day.** A run set to
  start later had a card in Active Now and was counted in the top bar from the moment it was queued.
  It now shows there only once its start time comes, by itself. Its row in the task history still
  says when it starts, and you can cancel it there. A run that waits only for another run to finish
  shows as before.
- **UI — An MP4 or a MOV plays from the moment you choose.** When Tabularr converted only the sound
  of an MP4, an M4V, or a MOV, a click on the time bar or on a subtitle's line could play the video
  from seconds or minutes away. It now plays from the moment you chose. Where a file can start only
  at certain points, the player says from where it plays.
- **UI — A video plays at its true times from the first second.** The picture and the sound of a
  converted video ran 0.08 seconds late against its subtitles until you first moved to another
  moment.
- **UI — A recording whose clock starts late plays from 0:00.** A recording of a broadcast, or a
  video cut out of a longer one, opened on a black picture, or its time bar did not start at 0:00
  and its subtitles did not meet the picture. It now plays from 0:00 with its subtitles in place,
  and Sync to Audio, Edit Subtitles, and Extract Subtitles read it on the same clock. Its Duration
  column shows the length it plays for, and the update corrects the lengths Tabularr already keeps.
- **UI — An MP4 or a MOV with a still picture before its film plays the film.** Such a video, as one
  with a cover stored in front of the film, could not be previewed. A file whose video tracks are
  all pictures, such as an audiobook with its cover, plays its sound.
- **UI — The video player keeps your place when its stream changes.** When you burned a subtitle in
  or changed the sound track, a click made at that moment was lost, or the video went back to its
  start. The player now goes on from the last moment you chose.
- **UI — A converted video no longer skips a part when you come back to it.** The part that was
  being converted when you left could be jumped over, which could be half a minute.
- **UI — On Windows, moving through a converted video leaves no conversions running.** Each time you
  moved to another moment, the conversion before it went on to the end of the film in the
  background.
- **Library — A title folder gets no empty ID tag.** Sonarr and Radarr write an empty tag, such as
  `{tmdb-}`, into the folder name of a title whose ID they do not know, and Rename Title Folders to
  Match Media Manager took it over. The tag is now left out until the ID is known.
- **Library — Shorten the Title Folder keeps the year and every ID tag.** This option of Shorten
  Long Paths for Windows took a tag such as `(tmdbid-603)` for a part of the title and could cut it
  away. It now keeps it whole, as it keeps one in brackets or braces.
- **Connections — The albums of an artist you deleted in Lidarr are no longer shown as held by
  Lidarr.** They stayed held however often Tabularr synced. They are now let go once two full syncs
  in a row find neither the album nor its artist in Lidarr. Add Titles Back to Media Manager can
  still bring the artist back.
- **Connections — A scan while Lidarr is off no longer marks albums as missing from Lidarr.** The
  scan took the artist list it could not read for an empty one, so later scans did not look for a
  new album in Lidarr again. The next scan now looks for it.
- **Tasks — A script task that ends itself no longer fails with a message about something else.** A
  script task that called `exit()` failed with a warning that did not matter. The run now says that
  its worker exited unexpectedly.
- **Library — A title keeps its history when a folder rename is stopped partway.** When Rename Title
  Folders to Match Media Manager was canceled just after Sonarr or Radarr had moved a folder, the
  folder became a second title, and the first kept the tags and the history. The title and its files
  now follow to the new folder.
- **Tasks — A task on a file and a task on its folder no longer change files at the same time.** A
  task started on one episode could run beside a task that was renaming the whole series, so the
  file could move while the first task was about to work on it. The two now take turns, and the
  waiting run says which run it waits for. A long conversion of a library holds back no import, and
  tasks that only read still run beside the others.
- **Tasks — A task on a whole library that waits for a long conversion no longer holds back the
  tasks after it.** While a rename of a library waited for a conversion, every task you started
  afterward on that library waited too, new imports included. Once the conversion has run for 10
  minutes, the later tasks go ahead.
- **Tasks — Renaming a title folder waits for a file in it that another task is changing.** A rename
  of a title folder could move a file that another task was converting. It now waits for that one
  file. When the file is not done after the time set as File Lock Wait, the folder keeps its name,
  and the result names the file.
- **Tasks — A run works on a file that was renamed or moved while the run was going.** When a file
  or its title folder was renamed before a run got to it, the run said "File not found". It now
  looks up where the file is and works on it there. A file that went to the trash or out of the
  folders you chose is skipped, and the result says where it is.
- **Tasks — Rename Title Folders to Match Media Manager says when Sonarr or Radarr did not finish.**
  A folder that Sonarr or Radarr did not move counted as renamed, and each title after it waited up
  to 10 minutes more. That title now fails with the reason, and the later titles are left for Retry
  Deferred.
- **Tasks — A background runner that stops while it starts is started again soon.** The runner
  starts schedules, checks connections, and watches folders, and when it stopped while it was
  starting, no other started for 30 minutes. Tabularr now starts another after a minute. The Events
  page says so when it stops each time, and why.
- **Tasks — A queued run no longer works on the folders of a command someone typed.** When you
  started a system task with `bin/run.php`, the same program then took the runs that waited in the
  queue, and each of them also got the folders and files of your command. A task meant for one file
  could so change files in a folder it was never given. Each queued run now works only on its own
  files with its own options.
- **Connections — Add Titles Back to Media Manager still works after a sync noticed that a title is
  gone.** The sync replaced what Tabularr remembered of the title, and the task then skipped it with
  "Tabularr has no quality profile for this title". Tabularr now keeps the quality profile, the
  monitoring, and the series type a title was last held with. A title that lost them before this
  update has to be added by hand, and the task says so.
- **Library — A title folder is never moved onto another one whose folder name differs only in
  letter case.** On a disk that tells upper and lower case apart, a task that renames title folders
  took such a folder for the title's own, and files of the same name could have been replaced. The
  folder now keeps its name, with the reason.
- **Tasks — A title folder renamed just before Time Limit Per Run is shown as renamed.** The run
  listed the files of that title under "Not reached before the time limit per run", although the
  folder had its new name.
- **UI — A button no longer does the work of the button whose place it took.** When a page updated
  while you watched it, a button that took the place of another could send the other's request too,
  without asking first. Each button now does only what its label says.
- **UI — The preview plays an AVI whose video it could not copy.** An AVI with HEVC or H.264 video,
  as most encoders write it, showed "Cannot read properties of null" in place of the video. The
  preview now asks to convert such a video while you watch. A file whose stream holds no picture
  says that it cannot be previewed.
- **Processing — Embed Subtitles no longer loses a track when it converts a video to MKV.** With
  Convert Video to MKV on, a MOV whose own text subtitles cannot be copied into an MKV was replaced
  by an MKV without them. The video now stays as it is, and the run says why and what to do next.
- **Processing — Embed Subtitles, New Subtitles, and Edit Subtitles know every language of a VobSub
  file.** An `.idx` file with several languages was listed with one language or none, and Embed
  Subtitles gave the language to its first track alone. Each track now gets its own language, title,
  and flags, and the lists and their language filters name every language. Subtitle Languages to
  Embed picks among the languages of the file. When it leaves one out, the file stays beside the
  video, and the run names that language.
- **UI — A language chip in Edit Subtitles says its subtitle again after a filter hid it.** The
  tooltip of a chip beside a video was empty once a filter had hidden its subtitle and shown it
  again.
- **Tasks — A failed run says its reason once on the Events page.** It listed the same "Task failed"
  row twice, and one of the two did not name the run.
- **Tasks — Add Titles Back to Media Manager says that Lidarr holds the artist.** An album you
  removed from Lidarr while its artist stayed was skipped with "Lidarr holds this title already".
  The task adds whole artists, so it now says "Lidarr holds this artist already".
- **Tasks — Write to Log File decides for a run you start in the browser.** The option did nothing
  for a run started in the browser, by a schedule, or by a trigger, which always wrote a log file. A
  run with it off now writes none. Fifteen Find and Check tasks had it off by default, and they now
  start with it on, in your presets and schedules too, so they keep their log files.
- **Tasks — A file beside a video that a task moves to the trash is recorded with its run.** Embed
  Subtitles, Write Artwork Files, Rename Subtitle Files, and the uploads moved such a file to the
  trash without recording it at once. It is now listed with the run that moved it, where you can
  restore it.
- **UI — Edit Subtitles shows the lines of a subtitle track inside a WebM.** It could not find the
  track before, so it showed none of its lines.
- **UI — The preview plays a video without sound that it converts.** Such a video did not start when
  your browser needed it converted.
- **UI — The headings of Edit Title Tags have their space again.** This library stood right under
  the search box, and its icon nearly touched the words.
- **UI — A page full of new posters no longer leaves empty frames.** A page gave up on a new poster
  after asking three times, so Recently Added could show empty frames until you refreshed it. Every
  page now keeps asking while Tabularr is busy, and shows the empty frame only when no source has
  the poster.
- **Tasks — Read Audio for Subtitle Checks says why it did not read a video.** Its closing line gave
  a dubbed video as the example whatever the reason was. It now counts the videos by their reasons.
- **Settings — Searching Settings for "recalculate" finds Recalculate Now.** The search now lists
  Library Statistics Refresh Interval, which holds the button.
- **UI — Setup's Summary opens Connections for a media server with no API key.** Its button opened
  the Metadata page. It now opens the Connections page of Settings, where the key goes.
- **UI — A title with no poster shows its icon in the middle of the frame on the Metadata Matches
  page.** The icon sat in the top left corner of a dark frame.
- **UI — Pictures show sooner after their source was unavailable.** When Plex, Jellyfin, Emby,
  Sonarr, Radarr, TMDB, or TVDB did not answer for a poster, a background, or a person's photo, the
  picture stayed empty for six hours. Tabularr now asks again after an hour.
- **Library — The picture behind the library's name no longer disappears after it loaded.** When a
  background did not load and the media panel was drawn again in the first seconds, the band could
  lose its picture. It now shows the first picture that loads.
- **UI — New Subtitles rows no longer stay at Not read yet or Timing check waiting.** When the list
  was drawn again at the moment the page asked for its unread rows, those rows waited until the page
  was reloaded. The page now asks again for every row that got no answer. A subtitle that could not
  be read, such as one on a drive that did not answer, is tried again later by itself.
- **UI — The Alerts filter of New Subtitles finds a row by every alert it shows.** A row that waited
  for the subtitle tracks of its video was only under Not Read while it showed other alerts too.
- **Tasks — Write Artwork Files writes posters from TMDB and TVDB.** With only TMDB or TVDB
  connected, the task wrote nothing. It now asks them after the media managers and media servers,
  for posters, backgrounds, banners, and season posters. When a media manager or media server that
  has the title does not answer, nothing is written in place of its image, and the result says so.
- **Tasks — Write Artwork Files leaves an album one cover.** An album whose folder held a
  `folder.jpg` got a `cover.jpg` beside it. With Existing Artwork Files set to Skip, a `folder.jpg`
  or `folder.png` now counts as the album's cover, and Replace moves it to the trash and writes the
  new cover.
- **Tasks — A run's card no longer says when it starts once it has started.** It said "Starts at"
  while it ran and after it ended.
- **Tasks — A queued run names the run it waits for.** On the Tasks page, a run that waits says, for
  example, "Waiting for Library Scan #6000 to finish.", where it said "Waiting for a conflicting
  task to finish."
- **Tasks — Run Task names one file and one folder as "1 file and 1 folder selected".** It said "1
  file in 1 folder selected", which read as a file inside the folder.
- **UI — The facts under a title in Title Matching stand on one line.** The runtime, the language,
  and the episode count sat a little higher than the IDs beside them.
- **UI — A percent sign or an underscore in a search matches only itself.** On the Events page and
  in the list of values a filter offers, `%` matched any text and `_` matched any one character, so
  searching for `%` listed every event.
- **Tasks — A task you start is never held by a run Tabularr delayed.** Starting a task from Run
  Task, or with a schedule's Run Now, could join a run of it that Tabularr had queued for later, and
  wait with it. Your run now starts when its turn comes.
- **Connections — A Plex link made from a label's number sends the label, not the number.** A link
  made before Plex listed the label, such as from an imported settings file, sent the label's number
  to Plex as its text, so each title got a new label named after the number. Tabularr now sends and
  reads the label by its name.
- **UI — Setup says what Media Server Matching needs while no media server is connected.** Setup
  called the feature on although it could do nothing. It now says "Media Server Matching needs a
  media server", or names the one that has no API key. Your switches stay as you saved them.
- **UI — An install with only TMDB and TheTVDB reads as finished.** Work that needs a media manager
  or a media server now says so once, where it lives, and does nothing until one is added, rather
  than ending with errors. This holds for System Schedules, Sync Title Tags, Metadata Matches, and
  Setup. A new install with no library no longer adds a warning to the Events page for each
  scheduled scan.
- **Connections — A tag Plex, Jellyfin, or Emby does not keep names a cause those servers have.**
  The Events line said that an auto tagging rule there undid the change, which only Sonarr, Radarr,
  and Lidarr have. It now says that the title usually moved to another library there.
- **UI — A refusal in Edit Subtitles names every container its task takes.** Edit Subtitles named
  only MKV and MP4 where its tasks also take M4V and MOV files.
- **Library — A media server that is turned off no longer dates a file.** A file's File Added date
  still counted the date of a media server that was turned off or deleted. It now counts only the
  ones that are turned on, and the update dates again the files of a server that is already off.
- **Settings — Turning a connection on or off no longer makes the save wait on a large library.**
  The save took up to 9 seconds on a library of more than 500,000 files. It now records only the connection,
  and Rebuild Title Metadata does the rest in the background.
- **Library — A title that no Sonarr, Radarr, Lidarr, or media server dates gets an added date.** It
  takes the oldest modified date of its files, so a library with only TMDB and TheTVDB now fills the
  Recently Added shelf, the Added and History charts, and the Title Added column. A date from an app
  or a media server still comes first. A file that Tabularr rewrites leaves its title's date as it
  was. The update dates the titles already in your library.
- **Library — A title TMDB or TheTVDB matched by its name shows the year and the release date they
  give it.** With only TMDB and TheTVDB connected, a title whose folder names no year showed a dash
  in the Year column, and filters, searches, and charts left it out. They now show the provider's
  year, and the release date of the same provider beside it. Neither is saved to the title, or
  written into a file name or an NFO file, until you confirm the match.
- **Library — A title whose only match is one TMDB or TVDB found by searching its name gets no file
  written from that guess.** Write NFO Files, Write Artwork Files, and the tasks that rename leave
  such a title's files as they are, because a wrong guess would reach your media servers. Each
  file's row says that the match must be confirmed first. The Metadata Matches dialog now has a
  Confirm button beside such a match. The pages still show the plot, the cast, and the artwork it
  gives.
- **UI — Posters show on every page when TMDB or TheTVDB holds them.** On an install whose only
  artwork came from TMDB or TheTVDB, every poster on Metadata Matches was a broken image. Every page
  now takes posters, banners, backgrounds, and stills from the same place, and falls back to TMDB or
  TheTVDB when no app or media server has one.
- **Connections — A tag removed in Plex, Jellyfin, or Emby no longer comes back.** Removing a tag in
  one media server took it off everywhere, and the next sync put it back. The removal now stays,
  here and in every server.
- **Library — A library scan removes the files an upload left when Tabularr stopped during it.**
  When Tabularr stopped during an upload, the unfinished files stayed in the hidden `.tmp` folder of
  the destination. A library scan now removes them once nothing has written to them for a day.
- **Performance — The background runner gives its memory back when it has nothing to do.** Release
  Cached Memory reached only the web server, and the background runner kept the memory its work had
  grown. With Idle Memory Release on, and each time you press Release Cached Memory, the runner now
  gives its memory back too, once no task runs.
- **Processing — Fix Subtitle Files reads a subtitle's language from its own file name.** A subtitle
  file named for another language, such as `.de.srt`, could get repairs meant for English letters,
  such as `l'm` to `I'm`, because the task read the language from the name of its working copy.
- **Tasks — A failed run protected by a safety policy whose name has a dot shows why it failed.**
  The Task Dashboard row of a run showed only counts when the policy's name held a dot, such as
  "Keep v2.0 files".
- **Library — Rename Title Folders to Match Media Manager no longer moves a folder while one of its
  files is in use.** Every file of the title is now checked for use before Sonarr or Radarr is
  asked, and a file in use defers the whole title with a reason that names the file.
- **Library — A scan or Get Latest says when Plex, Jellyfin, or Emby did not answer part of its
  read.** The run showed as clean although a part of its read was missing. It now says how many
  pages the server did not answer, and ends with a warning.
- **Settings — To review on the Tags page says which connection each new tag comes from.** Two
  connections that offer a tag of one name showed two rows that read the same. A Connection column
  now names each row's connection.
- **Connections — Set Episode Order says what the server shows, and which checks are still to
  come.** Where a server still showed the old files a minute after the change, the run said that the
  server is still applying the order. Its closing line now names those files, and says when Tabularr
  reads the series again. While it reads, an open card says Updating without a reload.
- **UI — Closing the dialog of the files a server shows wrong puts the focus back on the cell that
  opened it.** The focus went to the Plex cell whichever server's cell had opened the dialog.
- **Connections — A series that Plex gave a new ID is checked, and Tabularr says what the check
  found.** Plex can give a series a new ID when it matches it to another show, and also for the same
  show. Tabularr said it was another show in both cases. The Set Episode Order dialog, the card, and
  the run now name another show only once a check found one, or say why it could not be checked.
- **Connections — A media server's cell counts the same files as the dialog it opens.** The cell and
  its dialog under Episode Matching counted subtitle files, files of two episodes, and second copies
  in different ways. Both now count the same. A file the server lists but has matched to no episode
  is called not matched, and missing only means a file on disk that the server holds no episode of.
- **Connections — Get Latest from Media Managers finishes normally when Sonarr, Radarr, or Lidarr
  does not have a title.** One such title ended every run with errors. The closing line now says how
  many titles each connection does not have, and the run ends with errors only when a connection did
  not answer. When a connection holds the titles under another folder, a warning names that folder
  and says to check the path mappings.
- **Library — A renamed file moves to the episode its new name gives.** A file renamed from S01E02
  to S01E03 could still count under S01E02. Every rename now moves the file to the episode of its
  new number, whether Sonarr, Tabularr, or you renamed it, with its history and its subtitles.
- **Library — Each file is on the episode Sonarr has it on, in the whole app.** A file whose name
  says S01E02 that Sonarr has on S01E03 showed Episode 2 in the Media Table, and was renamed and
  described as S01E02. Every read of Sonarr now puts each file on Sonarr's episode, whatever its
  name says. A file that Sonarr does not have goes by its name. The first Get Latest from Media
  Managers after the update puts your whole library right, and Settings → Libraries offers to run
  it.
- **Library — A daily episode named by its air date is on its episode when Sonarr has it.** Tabularr
  reads no episode number in such a file name, so the file was on no episode. It is now on the
  episode Sonarr has it on.
- **Connections — The .plexmatch Files panel waits while Plex applies an order.** It offered hints
  for the files Plex showed wrong before the change. It now waits until Plex has applied the order.
- **UI — Texts about episode orders say which files are at their own episode numbers.** Compare
  Providers, Set Episode Order, and two error messages said that an episode order fits a series.
- **Tasks — A task run lists each file once when the file left its path and came back.** After a
  file was moved away and back, the Task Monitor listed it twice. It now lists it once, with its
  result.
- **UI — The download box of the Updates section no longer touches the card's top edge.** While an
  update downloads and once it is downloaded, the box at the top of the Updates card sits as far
  from the card's top edge as from its sides.

### Security

- **Security — Every package runs FrankenPHP 1.14.2 with PHP 8.6.1.** The two fix 15 vulnerabilities
  in PHP and 13 in FrankenPHP, and Go 1.27.5, which builds them, fixes 2 in its web server. Two of
  PHP's reach Tabularr: the web server could crash while pages load right after an update, and on a
  system set to an old Chinese or Japanese character set, a file name made for it could change one
  command Tabularr runs. The hub that updates open pages is Mercure 1.1.9.

## [0.2.0-beta] - 2026-12-12

The second beta. 0.2.0-beta finishes work that didn't make it into 0.1.0 and fixes what came up
since. It also syncs a subtitle to the audio of its video, so a subtitle whose lines come early or
late, or drift apart after an ad break, lines up with the dialogue. It is a minor version because it
changes the database, and from 0.2.0 on, an older version that finds a database a newer version
changed offers to restore the backup the update made before it changed anything.

### Before You Update

- **Library — Shorten Long Filenames is now Shorten Long Paths for Windows, and it keeps a number of
  characters rather than of words.** A saved run, preset, schedule, or trigger that set a number of
  words takes the new defaults, so set *Fewest Characters Kept in the Title* and *Fewest Characters
  Kept in the Show's Title* again where you changed the old options.
- **Processing — Remove Subtitles in Other Languages and Remove Audio in Other Languages keep `en`
  and `mul` by default.** The update gives the new default to every list that held the old one, and
  a list you changed keeps every language you gave it.
- **Connections — A trigger that starts a task no longer runs it for a file that Sonarr, Radarr, or
  Lidarr renamed.** A webhook that still sends the rename event to such a trigger starts nothing,
  and the trigger's *Activity* names the event to uncheck in that webhook in the app.
- **Deploy — On a Mac that runs Tabularr's server with Homebrew, update it with Homebrew too.** Run
  `brew upgrade tabularr` in Terminal when you update the Mac app, because the Mac app opens only a
  server that carries Tabularr's signature, which a Homebrew server from 0.1.0-beta lacks.
- **UI — The Metadata line of the detail band and the Metadata Sources column fill in at the next
  library scan.** Until the next library scan or *Rebuild Title Metadata*, a title shows no Metadata
  line and an empty Metadata Sources cell.
- **UI — Folder rows no longer show their values unless you turn them on.** Turn on Show Folder
  Values in the Folder View group of the media table's options menu to see the values again.
- **Processing — Split Multi-Episode Files no longer splits a file whose cut nothing confirms unless
  you allow it.** To keep splitting such files, turn on Allow Unconfirmed Cuts, under Advanced in
  the task's options, and keep Auto-accept Output off when you want to check the parts before they
  replace the original.
- **Processing — For Every New Subtitle now checks every new subtitle against the audio.** If you
  never changed Check New Subtitles Against the Audio, Tabularr now checks every new subtitle
  against the audio, not only one whose timing check could not tell. After the update, Tabularr
  reads the audio of more videos in the background, one video at a time and never during a library
  scan, the videos of the subtitles already on the New Subtitles page included, and it reads no
  video twice. To check only the subtitles you ask for, set it to When Asked on the Scanning
  settings page.
- **UI — Auto-expand Columns is on unless you turned it off.** If you never changed it, the Auto and
  Fit Content columns of the media table widen to fit their rows after the update, and the table
  opens a little more slowly. If you turned it off, it stays off, and a new install starts with it
  on. The switch is under Display in the media table's options menu.
- **API — The health status can read not_checked.** The health endpoint and the dashboard summary
  answer `not_checked` when no problem was found but a check on the Status page could not run, and
  the summary adds a `notChecked` count. A Homarr tile set up from the 0.1.0-beta guide shows that
  status as a red Error, and an Uptime Kuma monitor or a Home Assistant automation that expects `ok`
  alerts on it. Paste the Homarr block again from its guide, and add a `not_checked` line to the
  remap of a Homepage or Dashy widget.
- **Performance — The update keeps Tabularr closed for about two and a half minutes on a library of
  more than 500,000 files.** On such a library and 4 cores, the Media Table answered 144 seconds after the
  start, 128 of them for the backup the update makes first.

### Added

- **Processing — New Subtitles works out each subtitle's alerts in the background, and each alert
  opens the step that fixes it.** Tabularr reads each new subtitle in the background, so New
  Subtitles already shows its alerts when you open the page. An Alerts menu narrows the list to one
  kind of alert, and pressing an alert opens the step of Edit Subtitles that fixes it.
- **Tasks — Run for Real works while a dry run waits or works.** When the first results of a dry run
  look right, Run for Real in the task monitor starts the real run at once. The dry run stops, and
  the real run takes every file the dry run was given.
- **UI — Metadata Matches' search finds a title by its ID.** The search field of every view of
  Metadata Matches finds a title by its TMDB, TVDB, or IMDb ID, as well as by its name, year, and
  folder name.
- **UI — The Order tab opens the place on Metadata Matches that lists the series.** When a series
  waits under Episode: No Match or Media Server: No Match, its Order tab has a button that opens the
  page that lists it, with the series already found.
- **Docs — The manual says what the Order tab shows and how to search by an ID.** The manual
  describes the Order tab and lists each kind of ID the search field of Metadata Matches takes.
- **UI — Set in Tabularr lists every series whose episode order you set.** A view of that name under
  Episode Matching lists each series whose order you set in Tabularr, the newest first, with Undo on
  each.
- **UI — Your Matches lists every title match you chose.** A view of that name under Title Matching
  lists each title match you chose, the newest first, with Clear Decision on each.
- **Tasks — Add Streaming Service Tags removes duplicate service tags.** With Remove Duplicate
  Service Tags on, a title that carries more than one streaming service tag keeps the first one and
  loses the rest. The option is off by default.
- **UI — The Move to Folder and Copy to Folder dialogs show the destination under its field.** The
  folder a file goes to shows under the destination field, with each folder name read in its own
  direction.
- **UI — A Library Folder column and condition name the folder of a library that holds each file.**
  The Library Folder column shows which of its library's folders holds each file. The filter builder
  lists every library's folders, so you pick a folder rather than type a path.
- **Backup — The support exports download from the Logs page.** Once a support export has run, the
  Support section of the Logs page has a button that downloads each file it wrote. The download asks
  for your password while sign-in is on, because the files hold the paths and titles of your
  library.
- **Backup — Back Up Database shows in Backup History while it runs, and says how far it is.** A
  running backup shows at the top of the Backups page, also when another tab or a schedule started
  it, with how far its copy, check, and compression are.
- **Backup — A backup that was stopped or that failed stays in Backup History for a day.** Its row
  says Stopped or Failed and why, and the list removes it a day later. It has no Download or Restore
  button, because it has no file.
- **Tasks — Run Task's System tiles say what each task changes.** Each System tile carries a label
  such as Library data, Irreversible, or Adds files, as the other tiles do.
- **Library — Shorten Long Paths for Windows can shorten the title folder too.** With the new
  Shorten the Title Folder option, a file that still has too long a path once its own name is cut
  gets a shorter title folder, which Sonarr or Radarr moves so it keeps every file's history. A
  folder or a file that the task shortened stays shortened when other rename tasks run later.
- **UI — The detail band names every source a title's details came from.** The detail band says
  where a title's details came from, such as Radarr, TMDB, and Plex, the source that gave the most
  first. Each name links to the title's page in that source.
- **UI — The Media Table has a Metadata Sources column and filter.** Metadata Sources lists the
  sources a title's details came from, the source that gave the most first. Its filter finds every
  title that a source gave details to.
- **Desktop — A launch that asks for another port says which port the open Tabularr keeps.** Opening
  Tabularr with another port while it is open opens a window on the server already running, and a
  dialog names the port it keeps and how to switch.
- **Tasks — Run Task's folder step has a Libraries list, where checking a library checks all its
  folders.** Checking a library checks every folder it holds, and the line under the list says what
  is checked. Saved runs and the API work as before.
- **Tasks — Two library folders with the same name say which library each belongs to.** When two
  libraries each have a folder of the same name, such as Movies, each folder shows the name of its
  library beside it.
- **Settings — Every list of tags on the Title Tags page has one menu for a tag, and a connection's
  Imported list sets each link's direction.** Every list of tags on the Title Tags page has the same
  menu for a tag. A connection's Imported list shows whether each link pulls tags or goes both ways,
  and it changes or unlinks several links at once.
- **UI — The Templates view of the preset builders links to the page where you share a preset.**
  Share a Preset on presets.tabularr.com, at the bottom of Templates in the column, filter, and
  style builders, opens the form for sending a preset to the preset website.
- **Settings — A library path can move to another library while its files stay where they are.**
  Move to Library, in the menu of each path on the Libraries page of Settings, moves the path to
  another library. Its files stay where they are and keep their MediaInfo and their matches, and
  nothing changes on disk or in your other apps.
- **Settings — Each library names the view the Media Table switches to when you pick it.** The Add
  Library and Edit Library dialogs have a Default View, and picking that library in the Media Table
  switches to its view. A library left on Last Used keeps the view you chose yourself.
- **UI — Every ID on Metadata Matches has a button that copies it.** Pointing at an ID on Metadata
  Matches shows a button after it that copies the ID.
- **UI — Metadata Matches marks an ID that its site no longer holds.** An ID that TMDB or TVDB no
  longer holds reads No longer exists, because the site deleted the record or merged it into
  another.
- **UI — The Seasons row of a candidate's Details says how many of your episodes the record holds.**
  A line under the record's seasons, such as Holds 14 of the 15 episodes on disk, says what the
  Seasons score measures.
- **Connections — Plex shows a match you choose on Metadata Matches without a refresh by hand.**
  When Plex takes a title's text from the Tabularr Metadata Provider, Tabularr asks Plex to refresh
  the title once you confirm a match. When Plex matched the title to something else, the line after
  Confirm says so and that Fix Match in Plex changes it.
- **Docs — The website sends a manual page's old address to its new one.** A bookmark to the old
  address of a renamed task's manual page opens the page at its new address.
- **Docs — The Mac guides say what macOS asks, where Shut Down is, and show the Mac app as it is
  now.** The Mac guides say to choose Allow when macOS asks whether Tabularr may find devices on
  local networks, because Tabularr cannot reach your other apps without it. They also say where Shut
  Down is, and their pictures show the Mac app as it is now.
- **Docs — The manual says how automatic matching weighs each signal.** The Metadata Matches page of
  the manual says how much the name, the year, the seasons, the runtime, and the language each
  count, and what a candidate needs to be matched without you.
- **Internal — A development install can send TMDB's requests to a stand-in.** While development
  mode is on, a setting sends TMDB's requests to another address, so a test machine needs no TMDB
  key or network. Any other install ignores it.
- **Connections — Sync Title Tags reaches Jellyfin and Emby.** Title tags link to the tags of
  Jellyfin and Emby as they link to Plex labels, so a tag you add in Tabularr reaches the server,
  and a tag added on the server comes into Tabularr. Each server has a card on the Title Tags page
  with the same Off, Review, and Automatic modes.
- **Connections — Jellyfin and Emby bring cast and crew with their photos.** Get Latest from
  Jellyfin and Get Latest from Emby read the actors, directors, writers, and producers of each
  title, and the Cast tab shows them with the photos the server holds.
- **Connections — Lock and Unlock Titles and Summaries work in Jellyfin and Emby.** The two tasks
  lock and unlock a title's name and summary in every Plex, Jellyfin, and Emby server that holds it,
  so a refresh in any of them keeps the text you see in Tabularr. Their names now say Media Servers,
  and your presets, schedules, and triggers take the new names.
- **Connections — Set Episode Order works in Jellyfin and Emby.** A series' card under Episode
  Matching can set its display order on a Jellyfin or Emby server, through the same dialog, Undo,
  and task log as Plex. The task is now named Set Episode Order in Media Servers.
- **UI — Episode Matching lists the files whose names hold no episode number.** A series whose file
  names carry no episode number waits under Episode: No Episode Number, and its card shows each such
  file with the name to rename it to.
- **Docs — The home page shows Set Episode Order in Media Servers, New Subtitles, and Sync to
  Audio.** The home page shows Set Episode Order in Media Servers setting a series' order in Plex,
  Jellyfin, and Emby, the alerts of New Subtitles beside Fix in Edit Subtitles, and Sync to Audio
  moving a subtitle's lines to where people speak.
- **UI — The New Group and Edit Group dialogs on the Title Tags page show what the group will look
  like.** A Preview row shows how the group and a tag of the group will look, and it changes as you
  type the name and pick the color and the icon. The dialog is also narrower, so it no longer leaves
  half of its space empty.
- **UI — A tag can be dragged onto a group from every view of the Title Tags page that lists tags.**
  Every view of the Title Tags page that lists tags lets you drag a tag onto a group in the list on
  the left, and dragging a checked row drags every checked row with it.
- **Tasks — Staged Files lists the subtitle files a split cut for each part.** The Outputs panel of
  a split shows the subtitle files cut for each part, so you can see them before you accept the
  split.
- **Settings — The Web Server section says how many web workers and PHP threads Tabularr is running
  now.** When you save a new number of web workers or PHP threads, a sentence under the setting says
  how many Tabularr runs now and how many it runs after a restart.
- **Processing — Tabularr can read the audio of a video for a subtitle check.** Tabularr can read
  how loud the voices of a video's audio track are, so a subtitle check can compare the speech with
  the times of the subtitle's lines without speech recognition.
- **Processing — The speech is read from the audio track in the original language.** Tabularr reads
  the speech from the track in the original language of the movie or series, so an anime is read
  from its Japanese track behind an English dub. It never reads a commentary track or a track that
  describes the picture.
- **Processing — Each video's speech profile is kept, so its audio is read only once.** Tabularr
  keeps what it read from each video's audio, so it reads the audio again only when the file
  changes. Prune History and Logs removes readings no sync used for a long time.
- **Processing — Read Audio for Subtitle Checks reads the audio a check asks for in the
  background.** The new system task reads the audio of the videos a check asks for, one at a time,
  and waits while a library scan runs.
- **Processing — Tabularr can line a subtitle up with the audio of its video.** Tabularr finds the
  shift and the speed that put a subtitle's lines on the speech of its video. Where an ad break, a
  cut, or a second disc moved part of the lines, it moves each part on its own, and when no answer
  is clear it leaves the subtitle as it is and says why.
- **Processing — A subtitle sync can move each stretch of a subtitle by its own offset and speed.**
  The sync tasks and Edit Subtitles can move the lines after an ad break or on a second disc apart
  from the lines before them. Picture subtitles in PGS and VobSub move this way too.
- **UI — New Subtitles checks a subtitle against the audio of its video.** When New Subtitles has no
  other subtitle to compare with, Tabularr listens to the video, and the row's Audio Sync alert says
  how far the lines are off. Check Against Audio checks one row, and Sync to Audio opens the step
  that writes the change.
- **UI — Edit Subtitles has a Sync to Audio step.** The step shows what the check found, a strip of
  the speech and of the lines before and after the sync, and a Check button that plays each part.
  When the check refuses, it says why and offers Basic Sync, Ask Bazarr to Sync, or another audio
  track.
- **Settings — Check New Subtitles Against the Audio.** The setting chooses whether a new subtitle
  is checked against the audio for every new subtitle, only when you ask, or never. A check reads
  the whole video file once, so Tabularr checks one video at a time and never during a library scan.
- **Performance — The audio of a video is read at low priority.** FFmpeg reads the audio at a lower
  priority, so the read gives way to playback and to everything else on the machine.
- **Settings — Subtitles from Bazarr can be checked and synced to the audio.** Check Subtitles from
  Bazarr Against the Audio, on by default, checks each subtitle Bazarr downloads. Sync Subtitles
  from Bazarr to the Audio, off by default, syncs a subtitle that the check lines up clearly before
  anyone looks at it.
- **Tasks — Retime Subtitle Files and Retime Embedded Subtitles can sync to the audio.** The new
  method Against the Audio lines each subtitle up with the audio of its video. A subtitle that the
  audio does not line up clearly is left as it was, and the run lists it with the reason.
- **Connections — Rename from MediaInfo gives a renamed file its new quality in Sonarr or Radarr.**
  When a file's new name carries another quality than Sonarr or Radarr has for it, the task sets the
  new quality there, so a later rename in Sonarr or Radarr no longer puts the old quality back. It
  does so only while the new Allow Changing File Qualities permission is on.
- **UI — A click on a task's chip in the media table says what the task did to that file.** The chip
  opens a small card that names the task, says when the run ended, and says in plain words what the
  run did to that file. The card's Open the Task Log link opens the run's log.
- **UI — A filter on a year can count back from this year.** A year field in a filter, a style, or a
  tag rule takes this year, last year, or a number of years ago, so a filter of recent years keeps
  up with the date. The Recent Movies template is now Released in the Last 5 Years.
- **Settings — Specials Shown as Another Episode lists the specials a media server shows wrong.**
  The new setting in Settings, Metadata lists each special that Plex, Jellyfin, or Emby shows as
  another episode, as Tabularr does for a regular episode. It is off unless you turn it on.
- **Tasks — Fetch Other Orders fetches the episode orders of the whole library.** The new Fetch
  Other Orders task fetches the episode orders that TMDB and TVDB offer for every series whose
  orders Tabularr does not hold yet. Tabularr runs it once by itself in the background after the
  update, and you can go on using Tabularr while it runs.
- **Tasks — Find Tracks Longer Than Video can compare audio or subtitles alone.** The new Tracks to
  Compare option checks audio tracks, subtitle tracks, or both. Both is the default, so a schedule,
  a trigger, or a preset you saved lists the same files as before.
- **UI — New Subtitles says May be forced on a subtitle with so few lines that it may be a forced
  subtitle nobody marked as one.** Tabularr compares the subtitle's spoken lines with another
  subtitle in its language, or with the length of the video, and the alert opens Label in Edit
  Subtitles, where you mark the subtitle as forced.
- **UI — New Subtitles says Lines missing on a subtitle with no lines for a minute or more where
  another subtitle of the same video in its language has many.** The alert says how long the missing
  parts last, and its tooltip names the longest of them with their times. Tabularr reads every
  listed subtitle again after the update, so earlier rows get the new alerts too.
- **Docs — The website's home page has a section on the tracks inside each file.** The section shows
  the Media Tracks column preset on a library of movies, with the format, channels, language, and
  flags of every audio track and subtitle track. It says that Tabularr reads each file once, so a
  sort or a filter over the whole library reads no file again.
- **UI — Sync to Audio says how sure it is in a word.** The How Sure fact and its column say Sure,
  Fairly sure, or Not sure, and the tooltip gives the figure behind the word. Fairly sure asks you
  to check a few lines first.
- **UI — The strip of Sync to Audio plays the video and finds the line.** Clicking a row of the
  strip plays the video from that point and scrolls the list to the line there. The strip works from
  the keyboard too.
- **Processing — Sync to Audio keeps every line.** Keep Every Line, on by default, keeps the lines
  the check would take out, each moved with the lines around it. A kept line is marked, and its Take
  Out button takes it out.
- **UI — Sync to Audio says how much of the audio it has read.** While the check waits, the step
  says how many minutes of the video it has read, such as "It has read 4 of the video's 11 minutes."
- **Settings — Check New Subtitles Against the Audio says what a check costs.** Its note says each
  check reads the whole video file once, which can take a few minutes for a long video and keeps the
  processor and the drive busy.
- **Tasks — A script task can mark itself as reading connections.** A script task of your own that
  reads Sonarr or Radarr names each one it could not read, and why, as the built-in tasks do.
- **UI — Each change label of a row in Fix says what changed the cue.** Pointing at a label such as
  Rewritten, Removed, or Retimed shows a sentence for each rule that changed that cue. A cue whose
  Before and After look the same now says why it changed.
- **UI — Label in Edit Subtitles lists the cues of the subtitle you pick.** A list under the rows
  shows the number, start time, and text of each cue of the subtitle you click, so you can read a
  subtitle before you set its language.
- **UI — Fix writes Empty on the Before and After sides of a cue that shows no words.** A cue that
  holds nothing, only spaces, or only tags a player hides used to leave its Before side blank.
- **UI — Choose Episodes is where you choose the episode a file holds.** Choose Episodes lists the
  files Sonarr does not manage that Tabularr is not sure of, each with a list of the order's
  episodes that you can search, Add an Episode, and Clear My Choices. It opens from the Choose
  Episodes button on an Episode Matching card while such a file waits, and from the buttons under
  the list of the files a media server shows wrong. It changes no order.
- **Library — Every series is matched to its episodes again after an update that changes how
  Tabularr matches.** After such an update, Rebuild Episode Matches runs by itself in the background
  and matches a few series at a time from what Tabularr already stores, without asking any provider
  or server. Each Episode Matching card then shows the new version's answers without waiting for a
  scan of the series. It pauses for a library scan and goes on where it stopped, also after a
  restart.
- **UI — A dialog lists the files a media server shows wrong for a series.** A server's count on an
  Episode Matching card, such as 21 wrong or 1 missing, opens a dialog over the page that lists each
  of those files by the title in its file name, Sonarr's title, and what the server shows, with
  buttons that switch between the files with a problem and all files. Each sentence under the list
  says in plain words what is wrong and ends in the button that puts it right, such as Rename in
  Sonarr or Choose Episodes. The dialog changes nothing, and its title says when nothing is wrong,
  such as Plex Shows Every File Right. Where Emby shows no episode ID for a file, the dialog says
  why it cannot check it.
- **UI — Rename in Sonarr renames the files named for other episodes than Sonarr has them under.**
  Rename in Sonarr beside the warning on an Episode Matching card lists every file Sonarr manages
  whose file name gives another episode title than Sonarr's, with its file name now over the one
  Sonarr would give it, and Rename renames those files in Sonarr. Letter case, punctuation, spacing,
  and a title cut short do not count, and a file whose episode Sonarr titles only TBA or Episode 5
  is left out, so no real title is replaced. It asks Sonarr again before it renames, and the card is
  drawn again by itself when the rename ends. On Sonarr 4, the card's Used By puts Sonarr on TVDB
  Aired, the only order Sonarr 4 knows.
- **UI — The Set Episode Order dialog names another Plex server that reads the same .plexmatch
  file.** Setting an order in Plex empties the .plexmatch file Tabularr wrote for the series. When
  another connected Plex server reads the same folder, the dialog names that server and says that it
  will then show those files as the wrong episode.

### Changed

- **UI — The Order tab shows the season table of the series' card and changes nothing.** A series'
  Order tab shows the same season table as its card under Episode Matching on Metadata Matches. Its
  buttons are gone from the tab, because Metadata Matches offers each of them.
- **UI — Each view of Metadata Matches is named by a short term for its state.** Title Matching's
  views include No Match, Moved, Set by You, and Hidden, and Episode Matching's include No Match
  with its halves Wrong Order and No Perfect Match. Each area's page has Show What Each View's Name
  Means, and the manual lists every term with its meaning.
- **UI — Move to Trash, Delete Title, and Shut Down are red again.** Every menu row and button that
  removes something is red, such as Move to Trash, Delete Title, Empty Trash, and Shut Down. Orange
  stays for an action that removes nothing but has a cost to weigh, such as a restart.
- **UI — Look for New Orders runs as a task, and the dialog shows each series it is at.** Look for
  New Orders starts a task that fetches each series' orders from TMDB again and asks Plex to refresh
  it, and the dialog says which series it is at. The rest of Tabularr answers while it works on many
  series.
- **UI — A movie's Video cell on New Subtitles tells two videos apart.** When two videos of the same
  movie show the same edition and release, each Video cell adds its release group, and its video
  codec where the group is the same too.
- **UI — Two filters and a column name the episode number they compare.** The filter is now named
  Newest Episode at Same Number, and the column Next Episode at Same Number. Saved presets and
  filters that use them keep working.
- **UI — Dialogs that describe each field are large.** The dialogs for paths, libraries, schedules,
  notifications, tags, titles, and metadata choices give each description room for two or three
  lines rather than a narrow column.
- **UI — A row on New Subtitles starts with its video and names its subtitle by its language.** The
  Video column shows an episode's number and title, or a movie's edition and release, so two videos
  of one movie are told apart. The Subtitle column shows the subtitle's language with its flag, and
  under it the end of its file name or the track's title.
- **Desktop — A run nobody started raises a desktop notification only when it brings news.** A
  scheduled or automatic run, such as the nightly check for updates, raises a notification only when
  it finds something to tell you. A run you started still raises one whatever it found.
- **Performance — Set Episode Order in Media Servers ends a series without waiting for the server.**
  After it sets the order of a series, Tabularr reads the series once and moves on, so a run ends in
  seconds. A file the server has not moved yet is reported as waiting for the server, and Tabularr
  reads the series again over the next 15 minutes.
- **Performance — The put-back reads the accounts' watch history together.** After Set Episode Order
  in Plex changes a series, Tabularr reads the watch history of several accounts at once, and each
  account only once.
- **UI — Set Episode Order in Plex for several series sums each series up on a row, and reviews one
  series or the checked ones.** Each series' row sums up its result in one chip, and Review opens
  the series' page with every file before and after. Choose Several reviews the checked series
  together before Dry Run and Set Order, and Back keeps every check and choice.
- **UI — Title Matching names where Tabularr's own values came from.** The column of what Tabularr
  knows of a title names the source that gave the most details, such as In Tabularr (from Sonarr),
  and pointing at the heading lists what each source gave.
- **UI — A note that explains how something works has an X that hides it.** Notes that explain how
  something works, such as the note about the drive of the trash folder, can be hidden once you have
  read them, and a note comes back when its text changes.
- **UI — Check Again, Refresh, and Try Again show that they ran.** Each of these buttons stays
  pressed with a turning icon until the answer arrives, so a check that answers at once no longer
  looks as if the button did nothing.
- **UI — The Settings side list keeps its place from one Settings page to the next.** When you
  scroll the list and choose a page, the list stays where it was on the next page.
- **UI — The trigger wizard's Set up step shows its two ways apart, and a webhook that was added
  shows as done.** Add to Sonarr, Add to Radarr, and Add to Lidarr stand apart from the steps to set
  the webhook up by hand. Once the webhook is added, the step says so, and a failed add shows the
  reason and Try Again.
- **UI — The Source column of Settings, Triggers shows each app's logo before its name.** Each
  trigger's source is quick to find, with the logo of Sonarr, Radarr, Lidarr, or Bazarr before the
  app's name.
- **Settings — The tag sync dialog of an app Tabularr never read offers Read Tags Now.** The dialog
  of an app whose tags Tabularr never read has Read Tags Now, or Read Labels Now for Plex, which
  reads the app's tags and lists them. A dialog whose last read failed says so, with the reason.
- **Performance — Set Episode Order in Plex asks plex.tv for the accounts once a run.** A run shares
  one list of the Plex accounts, so it asks plex.tv three times rather than nine.
- **Internal — runtime.db drops two columns nothing reads.** A schema step removes two columns that
  Tabularr no longer uses from its kept reads of episode orders.
- **Internal — A development server's answer memo names the time the server started.** A new
  development server reads none of the answers an older server kept, even when it gets the older
  server's process ID.
- **UI — An empty list keeps its heading and the line under it together.** Every empty list and
  panel, such as the empty Media Table, sets its picture, heading, filter chips, and buttons apart
  by one even gap, with the line under the heading close beneath it.
- **UI — A library chip shows only its name.** On a narrow window, where the libraries of the
  Libraries page of Settings become a row of chips, every chip shows only the library's name, so the
  chips stand evenly apart.
- **Tasks — Eight system tasks say what failed in a sentence.** A failed run of a system task such
  as Back Up Database or a library scan says in a whole sentence what went wrong. A support download
  whose file is gone says so and names the button that makes a new one.
- **UI — No dot sets two parts of a line apart.** The parts of a line, such as a size, a date, and a
  count, stand apart by a gap. The top bar's Tasks shows its name at all times, so the bar no longer
  shifts when a task starts or ends.
- **Performance — The Set Episode Order in Plex and Pin to TVDB dialogs read a series without
  reading anyone's watch history.** Opening either dialog no longer reads every Plex account's watch
  history, which on a server with many accounts held other pages up. Preserve Watch History still
  saves the watch history and puts it back when you set the order.
- **UI — The waiting line of Set Episode Order in Plex says when a long series takes a while.**
  After a few seconds of reading, the dialog says that a series with many episodes takes longer to
  read.
- **UI — Edit on TMDB and Edit on TVDB are quieter on Metadata Matches.** The Edit on buttons are in
  a muted color until you point at them, so the candidates' titles and facts stand out first.
- **UI — A confirmed match looks like the candidate you confirmed.** After Confirm, the result keeps
  the candidate's layout in a green box, with the record's poster, name, and year where they were,
  and only the rows that differ.
- **UI — An Episode Matching card on Metadata Matches shows one order at a time and what it would do
  in Tabularr, on each media server, and in your files.** Clicking an order's name opens a panel for
  Tabularr, each media server, the .plexmatch files, and your files, each saying what that order
  would do there, with the button that does it. A Used By column shows which app uses which order,
  and In Plex, In Jellyfin, and In Emby say whether each server offers it, with Not updated on an
  old TVDB order that Plex still offers.
- **UI — The Compare Episodes dialog keeps every row the same height.** A row whose episode title
  wraps is as tall as the rest, and the file's column and the provider's column share the width
  alike.
- **UI — The "Try searching for" names on Metadata Matches are spaced evenly.** The names have an
  even gap between them, and every line is the same height in every script.
- **UI — An empty Media table of fewer than all libraries says how many files its filters match in
  the other libraries.** When a filter leaves one library's table empty, the table says how many
  files match the same filters in your other libraries, beside the Show All Libraries and Clear All
  Filters buttons.
- **Performance — A scan reads MediaInfo faster while it reads the media servers.** A scan writes
  MediaInfo for many files at once and keeps reading while a media server step writes, so its
  MediaInfo step finishes sooner.
- **Tasks — The closing lines of the system tasks say what happened in plain words.** A run names
  the task and says what it did, such as "Prune History and Logs found nothing to clean up."
- **Processing — Task messages name their options as the options read.** The messages of tasks such
  as Clean Subtitle Files and Embed Subtitles name each option the way the option reads.
- **Diagnostics — The actions on the Status page read as buttons do.** Each item's action is in
  title case, such as Review Library Paths and Edit Path.
- **UI — The Libraries menu on the Media Table writes *Edit Libraries…* in the capitals of the menus
  beside it.** It read Edit libraries, while the preset menus beside it end with Edit Column Presets
  and the others.
- **Backup — Back Up Database's closing line and a failed backup's line read as sentences.** A run
  ends with a sentence that says how large the backup is and how many backups are kept. A failed
  backup says what failed and what to do, such as freeing space and running Back Up Database again.
- **Docs — The website's pictures show Tabularr as it is now.** The pictures of the website and the
  manual are taken again in both themes. The home page shows The Office under Title: No Match, Slam
  Dunk's Episode Matching card under Episode: No Match (Wrong Order), and Batman: The Brave and the
  Bold in Compare Episodes.
- **UI — The switch at the top of a settings page reads Show Advanced.** The switch's label now uses
  title case, like the other buttons of the page.
- **UI — Menu items and choices take one name each.** Each menu item and choice now has one name in
  every place, such as Edit Column Presets in the preset menus and File Tags as a source.
- **Settings — A beta build offers no Stable update channel.** Update Channel offers Automatic and
  Beta until 1.0, because no stable version exists yet.
- **Deploy — Tabularr drops the steps it took for installs made before 0.1.0-beta.** Windows Setup
  and the first start no longer carry the changes for installs older than 0.1.0-beta, because every
  supported install already went through 0.1.0-beta.
- **Docs — The Tracks Preset Builder is described on the manual's Edit Tracks page.** The page
  describes every setting of the Tracks Preset Builder and how each one treats a track, and the Task
  Presets guide links there.
- **Performance — The Posters view opens sooner the first time for a filter.** The first visit of
  the Posters view with a filter works the filter out once rather than twice, so it opens sooner.
- **Performance — The first visit of a filter on a calculated field is quicker.** Tabularr stores
  the values of a calculated field, such as Duplicate Group Size, more simply, so the first visit of
  a filter on one opens sooner.
- **Performance — The Preview of the styles Problem Marks, Release Flag Marks, and Collection Health
  finds its files sooner.** The Preview of these styles finds the files each condition names
  directly, so it shows its files sooner on a large library.
- **Tasks — A run's sentence stays short however many folders, files, or servers it names.** A run's
  sentence names at most three folders, files, or servers and says how many there are in all, and
  Run Info lists each one.
- **Docs — The install guides were followed step by step on real systems and say what each step
  does.** Every install guide was followed on real systems, and the guides say what each step does.
  They also say how to run Tabularr day to day and how to remove it.
- **Performance — A filter you used before is quick again on every request of the Media table.**
  Tabularr keeps what the Media table worked out for a filter, so going back to a filter you used
  before is quick, and the two parts of the first request no longer each work it out.
- **Internal — Every index of the media, MediaInfo, media server, and metadata provider tables that
  a statement reads is held by a test of that statement's plan.** Every database index that the
  media tables read has a test that fails when a query stops using it. No index was removed.
- **UI — Set Episode Order in Plex calls TMDB by the name the rest of Tabularr uses.** The dialog
  says TMDB, as the rest of Tabularr does, where it said The Movie Database. The orders in the menus
  keep the names Plex gives them.
- **UI — The toolbars of long lists stay in sight while the page scrolls.** The toolbars of Metadata
  Matches, New Subtitles, and Staged Files stay pinned under the top bar while the page scrolls. So
  do the filters and search boxes of the Events, Logs, and Trash pages of Settings.
- **Tasks — Rename to Episode Order is named Rename Files to Episode Order.** Presets, schedules,
  and triggers that Tabularr named after the task take the new name, and so does a settings file
  exported before when you import it.
- **Performance — The counts of Media Server Matching no longer read every media server file on a
  database that has no statistics of its tables yet.** The counts of the files a media server shows
  as the wrong episode stay quick on a new install, where they used to read every media server file
  for each count.
- **Performance — A library scan's check of the files a media server has not listed yet takes
  seconds where it took minutes.** The step of a scan that checks the files a media server has not
  listed yet finishes in seconds, so a scan with many changed files ends sooner.
- **Connections — A change to a Plex music library is read by its album.** Getting recent changes
  from a Plex music library reads only the albums that changed, rather than every album of each
  changed artist.
- **Tasks — The Monitor dialog of a scan shows each step's state, its own count, and what it waits
  for on lines of their own.** Each step in the Monitor dialog of a scan shows whether it is
  waiting, running, done, stopped, or failed, with a count of its own work. A step that waits for
  another says what it waits for.
- **Performance — Automatic MediaInfo Workers reaches its number of reads within the first seconds
  of a read.** When MediaInfo Workers is Automatic, a fast disk reaches its full number of reads a
  few seconds after a read starts.
- **Deploy — The Linux runtime build refuses a SQLite that cannot make the index the search of file
  names reads.** A Linux build stops when its SQLite cannot make the index that the search of file
  names uses, so an install never gets such a build.
- **Desktop — The desktop window runs on Tauri 2.12.** The window on Windows, Linux, and the Mac
  runs on Tauri 2.12.7, and five crates that nobody maintains anymore left with the update.
- **Security — The desktop window's pages still cannot open the Open and Save dialogs.** The dialog
  plugin still has a flaw that no release fixes, so the window's pages keep only the message dialog,
  and the folder and program pickers of Settings stay Tabularr's own.
- **UI — News, a person's own choices, and limits are drawn in blue rather than amber.** Amber now
  means only that something is wrong or needs care before you act. News, such as a newer release,
  and your own choices show in the blue information color.
- **UI — Each page of Tabularr's own shows in the top bar at every count, and a button with three
  dots holds what the bar has no room for.** Staged, Matches, and Subtitles show only their icons
  while nothing waits, and their names and counts while something does. On a narrow window, what has
  no room folds into a button with three dots, which lists each page with its count.
- **Security — The Mac app opens a Server only when it carries Tabularr's own signature.** The Mac
  app opens a server only when the program carries the Developer ID signature of Tabularr's team. A
  program that Tabularr did not sign gets no request, and the start screen names it and says why.
- **Deploy — The Tabularr server that Homebrew installs carries Tabularr's signature.** The Mac app
  opens a Homebrew server because both carry the same signature. macOS asks once more about each
  protected folder after that update.
- **Desktop — The startup problem on Windows names each program that holds the port on a line of its
  own.** The startup problem report shows each program that holds the port on a line of its own,
  with its full path and its process ID, and the message is laid out in short paragraphs.
- **Settings — The tags in the lists of the Title Tags page sit on a fainter gray in the light
  theme.** A column of tags reads as tags rather than as buttons, and its names are easier to read.
  The dark theme keeps its gray.
- **Settings — The Title Tags page calls Sonarr, Radarr, Lidarr, and Plex connections, as
  *Settings*, *Connections* does.** The headings, dialogs, and manual page of Title Tags say
  connection where they said app.
- **Settings — Four connection cards fit on a row of the Title Tags page, and a card's footer shows
  the Sync Now icon in place of the word Synced.** A card that syncs shows the time since its last
  sync after the Sync Now icon, and its footer stays on one line at every window width.
- **Performance — A click on a row and the title page no longer read every NFO file.** Opening a
  file's panel or a title page no longer reads every NFO file Tabularr lists, so both open sooner on
  a large library.
- **Tasks — Active Now on the Task Dashboard waits a moment before it adds or removes a card, goes
  oldest first, and can be turned off.** A card shows once its run has lasted two seconds and stays
  three seconds after the run ends, so a burst of short runs shows no cards. The cards go oldest
  first, and the Active Now switch hides them.
- **Performance — The file count on the Scanning page, the Preview of a style or filter, and the
  list of extensions in the filter builder no longer count the library each time.** These read
  stored counts that every change to the library keeps up to date, so they open at once on a large
  library.
- **Performance — The Search box of the Media page finds files without reading every file.**
  Tabularr keeps an index of the words in every file's name, so a search shows its rows at once on a
  large library. The update builds the index in a few seconds.
- **Settings — The paths card on *Settings*, *Libraries* has no *Paths* title in its head.** Select
  Multiple stands at the left of the card's head and Add Path at the right.
- **Performance — After an update, a browser fetches only the files of the Media page that
  changed.** Each stylesheet and script is named by its contents, so an update makes your browser
  fetch only the files that changed.
- **Performance — The Posters view after a file changes takes a tenth of a second on a library of more
  than 500,000 files.** Tabularr brings the Posters view up to date from the files that changed since the
  last scan, so the view opens at once after a change.
- **Performance — The Preview of a style on duplicates, genres, or another field of a title takes a
  fraction of a second.** The Preview of styles such as Duplicate Marks and Genre Mood Dots reads
  only the files each condition names, so it opens at once on a large library.
- **UI — The notices inside the Media Table are tinted strips, and a media manager that cannot be
  used is named once.** Each notice inside the Media Table spans the table as a tinted strip. When
  the notices of a filter and of the styles are about the same media manager, they become one
  notice.
- **Performance — A Flat View that the table's indexes cannot page scrolls in milliseconds after its
  first 200 rows.** Tabularr keeps the order of such a view after the first block, so scrolling on
  loads each further block at once.
- **Performance — Tabs that open the same page at once get its rows and panels together.** Several
  tabs of the same page now get their rows and panels at the same time, where they used to get them
  one tab after another.
- **Performance — A task run no longer reads the default Folder View before its first write unless
  someone opened it that day.** A task run no longer reads a Folder View before it starts writing
  unless someone opened that view in the last day.
- **Performance — Three indexes an earlier update removed are back, because Tabularr reads with them
  on a large library.** The update adds back three database indexes that a large library uses, and a
  test now keeps an index that a query needs from being removed.
- **Performance — A Folder View sorted by Path shows its folders in milliseconds.** The first block
  of a Folder View sorted by Path opens at once on a large library.
- **Performance — MediaInfo starts the next files before it saves what it read.** A library scan
  starts its next MediaInfo reads before it saves the ones that ended, so no read waits for a save.
- **Performance — A new worker of the web server reads its list of pages while it starts.** A new
  web worker prepares its list of pages before it takes requests, so its first page no longer waits.
- **UI — Every list with bullets or numbers stands at the same indent.** Every list with bullets or
  numbers in Tabularr stands at the same indent, two characters in from its text.
- **Performance — The first scan of a large library takes about half as long.** A library scan
  writes the new files of a folder together, so the first scan of a large library spends far less
  time saving.
- **UI — Four long tooltips say what the control does, and a help popover beside it gives the
  reason.** The sort buttons in the Column Preset Builder, the Kept badge on the Backups page, and
  the held-library buttons on the Status page say in one short sentence what they do. A help icon
  beside each one gives the reason.
- **UI — Help on buttons, badges, and headers shows in Tabularr's own tooltip.** About 440 hints on
  buttons, badges, and headers open in Tabularr's own tooltip after a short pause, wrapped to fit,
  where the browser showed them late on one long line.
- **Tasks — A Bazarr trigger of Edit Tracks plans its files when its run starts, 135 seconds after
  the call.** A video that lands in the folder while the trigger waits is now part of the run. A
  problem that only the plan finds ends the run with the reason in its task log.
- **Deploy — The feedback website and the preset website send their mail through Hostinger's mail
  server as noreply@tabularr.com.** Mail from the feedback website and the preset website is signed
  for tabularr.com, so mail services trust it.
- **Internal — The media manager's own cover address, `/MediaCover/`, is gone.** No page used the
  address, because every cover is drawn through the artwork address of its title.
- **Performance — The top bar's memory figure on Windows answers in milliseconds.** Tabularr reads
  its memory on Windows directly rather than by starting PowerShell, so the figure in the top bar
  shows at once.
- **Performance — The first page after Tabularr starts waits for no media tool.** Tabularr remembers
  the version of each media tool until the tool's file changes, so the first page after a restart no
  longer waits for six programs.
- **Performance — Title Matching opens faster after Tabularr starts.** A web worker prepares the
  conversion of Chinese, Japanese, Korean, and Cyrillic titles while it starts, so the first Title
  Matching page opens sooner.
- **Desktop — Every build of the desktop window uses one pinned Rust version and refuses a
  warning.** Every build of the desktop window uses the same Rust version, and a build stops on a
  warning in Tabularr's own code.
- **Diagnostics — A newer release shows as a reminder in the top bar on every page.** While a newer
  release is out, the health badge in the top bar shows a reminder on every page, with the new
  version and a link to its release notes. A dismissed reminder comes back when an even newer
  release is found.
- **Performance — The Posters view opens in about a second the first time after an idle spell.** The
  Posters view reads a small index and keeps its list of titles for every worker, so its first visit
  no longer reads the whole table of files. The update adds the index in a few seconds.
- **Performance — A decision on Metadata Matches while a library scan runs, and the counts of the
  Metadata Matches pages, take less time.** Hiding a title or making another decision while a scan
  runs counts again only what your decision changed. The counts of Metadata Matches take less time
  too.
- **UI — Every Suggested box on Metadata Matches opens the view it names.** The sentence of each
  Suggested box ends with a button such as Open Episode: No Match, which opens the series it speaks
  of.
- **Docs — The website's own pages say what Tabularr does today.** The home page, the download page,
  the changelog, and the About page describe Tabularr as it is today. The download page shows the
  compose file that comes with Tabularr and how each install gets the media tools.
- **Internal — Running `land` again for a branch that waits in the line keeps its place.** Running
  the landing command again for a waiting branch gives its place the new commit, so the branch no
  longer goes to the end of the line.
- **Internal — A rejected landing names every failure of its first phase.** A landing that fails
  names every failure of its first phase at once, so a branch with two broken checks is rejected
  once.
- **Internal — A check and a landing say when a branch in the line takes the same schema number.**
  The check and the landing name a waiting branch that takes the same schema number, so a session
  renumbers its step before it waits.
- **Internal — A check runs the tests that list every table when a branch changes the schema.** A
  branch that changes a table runs the tests that check the whole schema in its check, so a problem
  shows there before the landing.
- **Performance — A Folder View opened while a library scan runs opens in about 300 ms.** Tabularr
  keeps the files of each Folder View opened during a scan and counts again only what changed, so a
  filtered Folder View opens at once while a scan runs.
- **UI — The slim band covers the library band too, so the media table stays where it is.** With
  Band Height set to Slim, the band over the library is one line too, so the table no longer jumps
  when you click a row and back. The shelf of recent posters shows only with Full.
- **UI — Edges read more clearly in the dark theme.** In the dark theme, the edges of fields,
  buttons, chips, and badges are a step stronger than a panel's, so each control reads as one thing.
  The light theme looks as it did.
- **UI — The Recently Used section of the Run Task dialog stands apart in the dark theme.** In the
  dark theme, the Recently Used rows have a faint teal ground and edge, so the section stands apart
  from the categories below it.
- **Internal — The development tools keep their temp files under the system temp directory.** The
  development tools no longer leave their scratch files in the checkout.
- **Internal — A data root of throwaway data can skip the backup before an update.** A development
  data root can skip the backup an update makes, which saves minutes on a large test database. An
  ordinary install always makes the backup.
- **Internal — The license notices describe only the macOS runtime this project builds.** The
  license notices describe only the macOS runtime that Tabularr builds, and the notices themselves
  are the same as before.
- **UI — Tabularr says folder where it said directory.** The settings, messages, pages, and manual
  say folder, as Windows and macOS do. Every name that a program reads, such as the keys of the
  settings file and the API, stays as it was.
- **Desktop — On Linux, opening Tabularr again while its window is open brings that window to the
  front.** Opening Tabularr while its window is open brings that window to the front, restored if it
  was minimized, on GNOME and KDE Plasma. New Window and Ctrl+N still open a second window.
- **Desktop — On Windows, the tray icon and the taskbar button's menu have New Window.** The tray
  icon's menu and the taskbar button's menu offer New Window, as the Linux and macOS tray icons
  already did. Windows opened from the Start menu and the desktop icon share one taskbar button.
- **Performance — The preset website draws its previews sooner.** A preview on presets.tabularr.com
  loads only the styles it uses, and your browser keeps each card, so the previews show sooner.
- **Performance — Two different Folder views opened at once seldom wait for each other.** Two
  different Folder views opened at once seldom wait for each other. Prune History and Logs also
  removes stored counts that nothing has used for 30 days.
- **Connections — Setup's Automation step and Update Webhooks add every app's webhook in the
  background, all at once.** Setup's Automation step and Update Webhooks ask every checked Sonarr,
  Radarr, Lidarr, and Bazarr at once, and each app's result shows as soon as it answers. When an app
  fails, a message names it and the reason, and the next press asks it again.
- **Backup — An older version offers the backup from before the update.** When Tabularr starts on
  data that a newer version changed, it offers to restore the backup made before that update, and
  restores it only when you confirm. This works when you go back from 0.2.0 or any later version.
- **Deploy — A release of bug fixes is a patch release.** A version whose last number moves, such as
  0.2.1, holds only bug fixes and never changes the database or the settings file, so you can go
  back from it by installing the version before it.
- **Performance — The first Folder View page after a scan that added files opens as fast as any
  other.** A scan that adds files counts the default Folder View as it ends, so the next page opens
  without counting.
- **Performance — The Preview of the styles Recently Added and Missing IDs opens in a fraction of
  the time.** The Preview of these two styles reads only the rows each condition names, so it opens
  at once on a large library. The update adds an index for the dates titles and files were added.
- **Deploy — The third-party notices no longer name libedit and ncurses as part of the Linux
  runtime.** The notices credit only the libraries the Linux runtime holds.
- **UI — Hidden on Metadata Matches lists each file a media server shows wrong under its series.**
  Each series is a heading row with how many of its files you hid, and each file is one row with the
  episode it holds and, in orange, the episode the media server shows. The table no longer scrolls
  sideways at 1280 pixels.
- **UI — The advice of a gone ID's warning on Metadata Matches is in the text color.** The warning
  keeps its orange for what happened, and the advice after it follows in the ordinary text color.
- **Desktop — The menu of the Windows tray icon follows the Windows theme.** The menu is dark when
  Windows uses the dark app mode and light when it uses the light one, as the Start menu is.
- **Security — A page in the Tabularr window may call the window, and a page in a browser still may
  not.** The Tabularr window's calls, such as opening a file or starting a drag, no longer fail once
  before they work. A page that Tabularr serves to a browser still allows no address but Tabularr's
  own.
- **UI — The line after Confirm on Metadata Matches names the record and the title.** The line
  reads, for example, "Confirmed TMDB's Severance (2022) for Severance (2022).", so after several
  decisions each line says which title it is about.
- **UI — Each view of Metadata Matches keeps its own Details choice.** Turning Details off on one
  view leaves the other views as they were, and every Matched view starts with Details on.
- **UI — Hide and Unhide on Metadata Matches draw the page again in place.** The rows below move up,
  and the page stays full and scrolled where it was, with the count and the pages up to date.
- **Tasks — Run & Monitor shows no message that the run was queued.** The task monitor it opens
  shows the run from the start.
- **Settings — The Development section is drawn as every other section.** The Development section no
  longer carries a blue Dev mark or a blue icon.
- **Docs — README.md is rewritten for a person deciding whether to try Tabularr and for a person
  installing it.** The README links the website, says where Tabularr stands beside Sonarr, Radarr,
  Plex, and the rest, and shows a quick way to try it that changes no file. Its tables add openSUSE,
  Homebrew on a Mac, and Arch Linux, and it thanks each open source project Tabularr is built on.
- **Docs — The manual's task pages are shorter and say what Tabularr does today.** The pages of the
  scan tasks say once what every scan shares, and pitfalls that several pages repeated are written
  once and linked. Install Update says how the Mac app updates.
- **Docs — The manual's Media Table and Settings pages are easier to find your way in.** Episode
  orders and Compare providers sit under Metadata Matches in the menu, and the settings pages open
  with what you come to them for. The settings rows give their default and their range.
- **Docs — The guides on connections, your library, tasks, and scripts are easier to follow and say
  what the app does.** Triggers from Sonarr and Radarr is now Triggers from other apps, because
  Lidarr, Bazarr, and scripts call triggers too. The guides say the Media Table, name tasks and
  pages as links, and list the fields of every connection.
- **Processing — Split Multi-Episode Files follows Allow Unconfirmed Cuts as its name reads.** With
  Allow Unconfirmed Cuts off, which is the default, a file whose cut no black screen or chapter mark
  confirms is left as it is, and the task monitor lists it with the reason. With the option on, the
  file is cut at the exact half, and the parts follow Auto-accept Output like any other split.
- **Docs — The website's home page shows a Split Multi-Episode Files run in the task monitor.** The
  picture beside "Check what a task made" shows four files of SpongeBob SquarePants, each split into
  two parts that wait in Staged Files.
- **Library — A series whose episode order comes from Sonarr is numbered by TVDB's order.** Sonarr
  numbers your files in TVDB's order, so Tabularr now numbers such a series by TVDB's order too. An
  order you chose yourself stays as it is.
- **UI — Episode Matching compares every order of TMDB and TVDB, and judges only the order Tabularr
  numbers a series by.** A series is Episode: Matched when the order Tabularr numbers it by has
  every file at its episode number, whatever a media server shows. Otherwise it waits under Episode:
  No Match, where Wrong Order holds the series another order has every file for, and No Perfect
  Match the series no order has every file for.
- **UI — Set in Tabularr sets any order of TMDB or TVDB.** Set in Tabularr on a series' card works
  for every order the card lists, TVDB's orders included, so you can number a series the way Sonarr
  numbers its files. Undo puts back the order the series had before.
- **UI — Title Matching asks about TMDB only when Series Matching does.** While Series Matching uses
  TVDB alone, Title Matching and the top bar no longer ask for a TMDB match for every series.
- **Library — Tabularr names Norwegian Bokmål with its ring.** Every list, filter, and alert writes
  Norwegian Bokmål with its ring, and a subtitle or a track named Bokmal is still read as Bokmål.
- **Performance — Get Recent Changes reads a Jellyfin or Emby library at most once a run, also when
  it read only what changed.** Once Get Recent Changes reads a Jellyfin or Emby library in a run, it
  does not read that library again in the same run.
- **UI — Show Folder Values is off by default.** Folder rows show their folder's name across the
  row, because the table looks neater without the values. Turn on Show Folder Values in the Folder
  View group of the media table's options menu to see them, and a value you set yourself is kept.
- **Internal — Tabularr is analyzed with PHPStan 2.3.** Every finding of the new version is fixed,
  and the custom rules run as before.
- **Internal — The bulk-read rule reads the bound a list of IDs gives.** The rule that checks large
  database reads reads a bound list of IDs as a bound, and it no longer passes a read built in steps
  that it cannot vouch for.
- **Performance — A page reads the database's change marks once.** A page asks the database once
  whether its tables changed, rather than once for each count, so the Media page and the top bar's
  alerts run fewer statements.
- **Docs — The website draws the default of an option the page fills in as Filled in by the page.**
  An option that the page fills in no longer shows a default the option would refuse.
- **UI — The .plexmatch tasks say every file is at its own episode number.** Write .plexmatch Files
  and Remove .plexmatch Files say that every file is at its own episode number in the order Plex
  uses.
- **Tasks — Finish Media Server Reads reads a file again at most three times.** A file a media
  server has not listed after a scan is read again 1, 5, and 15 minutes later, so a season arriving
  one episode at a time no longer starts a task every few minutes. After that, the file waits for
  the server's next scan.
- **UI — New Subtitles tells a subtitle with no language apart from one with the wrong language.** A
  subtitle with no language in its name, whose text reads as French, shows French beside the green
  check rather than the Reads as French alert, which is for a subtitle whose name gives another
  language.
- **UI — The preset builders say which fields of the preset need a source you have not set up.** The
  Style, Column, and Filter Preset Builders say which fields of a preset come from a source you have
  not set up, what that leaves empty, and how to set the source up.
- **UI — Edit Subtitles says which subtitles Move to Trash left where they were, and when they can
  go.** Tabularr leaves a file that a program wrote less than two minutes ago, in case it is still
  being written. Edit Subtitles names such a subtitle and says when it can move to the trash.
- **UI — The reasons under Ask Connections to Rescan say where a library path's media servers are
  chosen.** When no media server is asked to rescan, each reason says what is missing and that the
  library path's Media Servers setting changes it.
- **UI — An episode order's name stands out inside a sentence.** An episode order's name inside a
  sentence is drawn at a medium weight, so it no longer blends into the words around it.
- **UI — Empty Trash's question says what it deletes in words.** The question says how many files it
  deletes from the trash and how much space they take.
- **UI — Edit Subtitles' Move to Trash step draws its icon in red.** The step's icon is red in the
  stepper and over its list, as its button is, because it moves files to the trash.
- **Internal — The GitHub release's text ends with a link to every change since the release
  before.** The text of a GitHub release ends with a link that compares it with the release before.
- **Connections — A connection that has never answered is held unavailable too.** After two failed
  checks in a row, Settings, Connections shows such a connection as Unavailable with the reason, and
  tasks stop waiting for it until it answers.
- **Tasks — Rename from MediaInfo keeps the quality Sonarr or Radarr holds while Allow Changing File
  Qualities is off.** The new name carries the quality that Sonarr or Radarr holds, so its rescan
  never changes the quality. The dry run says the quality stays and names the connection where the
  permission can be turned on.
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name each media server
  they could not read.** The run's message names each server it could not read, and why, and the run
  ends Completed with errors. A server known to be unavailable is left out.
- **UI — Text calls an episode's title its episode title.** Metadata Choices, the File Naming
  settings, task descriptions, and the manual say episode title, file name, and folder name where
  they said a bare name.
- **UI — Every icon picker finds icons by what they show, not only by their names.** Each icon
  carries search words for what it shows, so searching for block finds a cube, a square, a ban sign,
  and a stop sign. The closest icons come first.
- **Tasks — The first part of a split plays its last 10 seconds in Staged Files.** The button plays
  the last 10 seconds of the first part, because a few seconds show whether the part ends well at
  its cut.
- **Connections — Choices for Every Connection in setup is proved to set Jellyfin and Emby.** Each
  permission switch of Choices for Every Connection sets Plex, Jellyfin, and Emby, and a server
  added before the step is saved takes them too.
- **Settings — Web Workers says when a worker uses its memory.** The setting's description and the
  manual say that a worker uses up to about 100 MB once it has answered pages of a large library,
  and gives most of it back after a restart.
- **UI — Shipped column templates head their columns in whole words.** Column headers that shipped
  templates abbreviated, such as SE, now read in whole words, such as Season and Episode. A preset
  saved from one of these templates and never changed takes the new headers.
- **UI — A toolbar's combo box is as wide as the name it shows.** Each combo box of the media
  toolbar and of New Subtitles is as wide as the name it shows, so a short name no longer sits
  before an empty gap. Its open list is still as wide as its longest name.
- **Connections — A connection that did not answer says why, in one sentence, everywhere.** The Test
  button, the Connections settings page, and the tasks name the connection, the address Tabularr
  asked at, and what went wrong, such as "Sonarr did not answer at 127.0.0.1:8989; nothing is
  accepting connections there."
- **Connections — A task names the connections that did not answer first, and only once.** The
  closing line of these tasks opens with one sentence that names every connection that did not
  answer and what that leaves for the next run. A connection already known to be unavailable is not
  sent a request.
- **Connections — Fetch Other Orders, Look for New Orders, and Ask the Subtitle Manager name the
  connections that did not answer first, and only once.** Their message opens with one sentence that
  names the connection that did not answer, and why, and Tabularr does not ask it again for the rest
  of the run.
- **UI — The task chips in the media table are calm to look at in both themes.** A chip for a file
  that a task updated or is working on is a white icon on a mid-tone fill, so a renamed file no
  longer shows a black icon on a bright color. A working chip no longer spins.
- **UI — Each task has an icon of its own that says what it does to a file.** No two tasks share an
  icon, so the chip in the media table names the task that ran, and tasks of one kind use icons of
  one family. The new icons show in the Run Task dialog, the task monitor, and the Task Presets page
  too.
- **UI — Library Links, Metadata Compare, and Release Dates Compare show Jellyfin and Emby beside
  Plex.** The three column templates show Jellyfin and Emby columns beside each Plex column, under
  headers that name the server. A column preset saved from one of them and never changed takes the
  new columns.
- **UI — People and Ratings writes Rotten Tomatoes in full.** The columns read Rotten Tomatoes
  Critics and Rotten Tomatoes Audience, and they are wide enough to show it.
- **UI — Three filter templates are named for what they find.** Added This Month is now Added in the
  Last 30 Days, Changed This Week is Changed in the Last 7 Days, and Truncated / Damaged Files is
  Truncated Files. A filter preset saved from one of them and never changed takes the new name.
- **UI — Yes and No Marks and Yes and No Dots mark an answer that is neither good nor bad in blue
  and gray.** Fields such as TMDB's In Production and Has Trailer show yes in blue and no in gray,
  where they used green and red. Every other field keeps its green and red.
- **UI — Media Tracks and Video Tracks head the container column Container.** The column read Format
  beside the video track's format. A column preset saved from either template and never changed
  takes the new header.
- **UI — A bitrate in Mbps or Gbps shows one decimal.** A Bitrate column in the Mbps or Gbps style
  shows one decimal, such as 24.5 Mbps, where it showed two.
- **UI — The Delete dialog's buttons say what they trash, and each mode lists its files.** The
  button says how many files or folders it moves to the trash, such as Trash 15 Files. A list you
  can open names the files the button acts on, and in Folders mode it marks the files the filters
  hide.
- **UI — Move to Folder and Copy to Folder follow the table's filters as Delete does.** Files mode
  moves or copies exactly the checked files the table shows, and Folders mode takes whole folders
  with the files the filters hide. The button says what it acts on, such as Move 15 Files.
- **UI — The folder picker's header row checks every row it shows.** Every list in the folder picker
  starts with a header row whose box checks every row it shows, so the Select All button is gone. A
  switch beside the path goes between Libraries and Library Paths.
- **UI — Every library path in the folder picker names its library.** On Library Paths, each folder
  names the library it belongs to, and a folder in two libraries names both.
- **UI — Delete's Titles mode lists the files of each title.** A list you can open names every file
  the Delete Title button moves to the trash, grouped by folder, and marks the files the table's
  filters hide.
- **UI — Scrolling the cue list turns Follow video off.** Scrolling the cue list in a subtitle
  preview turns Follow video off, so the list stays where you put it while the video plays. Turning
  the switch on again jumps back to the cue that is playing.
- **UI — A bitrate in Kbps shows whole kilobits.** A Bitrate column in the Kbps style shows whole
  kilobits, such as 4,000 Kbps.
- **UI — Template names and descriptions say what each one shows.** English Audio No Subs is now
  English Audio Without English Subtitles, and other templates say more clearly what they find.
  Metadata Compare and Release Dates Compare write TVDB in their headers.
- **UI — Every list Tabularr shows is its own combo box, the same in every browser.** The lists the
  browser used to draw open as Tabularr's own menu, which follows the theme and works from the
  keyboard as every other list does. A long list, such as a list of languages, has a search box at
  its top.
- **UI — Every date and time field opens Tabularr's own calendar and list of times.** Every date and
  time field opens a calendar or a list of times that follows the theme. A date can still be typed,
  and a date outside the field's range is marked as wrong.
- **UI — The local folder list of a path mapping says when it has nothing to suggest yet.** Until
  the connection reports its folders, the list says that Tabularr has nothing to suggest yet and
  that you can type the folder.
- **Docs — The coding standards and the style guide say that Tabularr draws its own menus.** The
  developer documents name the combo box and date field each list uses, because a menu the browser
  draws ignores the theme and differs between browsers.
- **Performance — Get Recent Changes reads a Jellyfin or Emby library once a run while the server
  still saves new items or a TV library's count of episodes differs.** A large flood of changes no
  longer reads such a Jellyfin or Emby library again for every part of the run.
- **API — A trigger report that joins a waiting rescan says when that rescan starts.** When a report
  from Sonarr or Radarr joins a rescan already waiting, the answer says how many seconds remain
  until that rescan starts.
- **Docs — The manual says when Tabularr reads a media server again after a scan.** The manual says
  that Tabularr reads each changed title again 1, 5, and 15 minutes after a scan, and that Get
  Recent Changes from Managers and Servers reads it after that.
- **Internal — A running worker brings an older database copy swapped in up to its schema.** On a
  development data root that a worktree shares, a running worker brings an older database copy up to
  its schema, as a fresh start would. An ordinary install gets no new check.
- **UI — TMDB shows its square logo everywhere, at the size of TheTVDB's.** TMDB shows a square logo
  for a light ground and one for a dark ground, beside TheTVDB's at the same size, in Settings, the
  connection cards, the media panel, and the website.
- **UI — Unlinked Records shows TMDB's and TheTVDB's logos at one size.** The headings of the Links
  to TVDB and Links to TMDB columns show both providers' logos at one size, and the heading row
  keeps its height.
- **UI — Title Matching's comparison shows TMDB's and TheTVDB's logos at one size.** The headings of
  the TVDB and TMDB columns show both providers' logos at one size, centered on the heading.
- **UI — The media panel's Metadata line has no shadow.** The line that names where a title's
  details came from is drawn without a dark shadow around its letters.
- **Settings — The starter rule Wrong Media Server Match looks at every media server.** The rule
  takes the place of Wrong Plex Match and tags a series where Plex, Jellyfin, or Emby shows a file
  as another episode. A Wrong Plex Match rule you never changed looks at every media server after
  the update, and one you changed stays as you left it.
- **Tasks — A canceled run says on the Task Dashboard what it did before it stopped.** The row says
  what the run did before it stopped, such as "Canceled after 3 files were renamed."
- **UI — Compare Episodes names a file Sonarr has no record of by the title its file name holds.**
  Such a file is named by the episode title its file name holds, such as A Dream Encounter, rather
  than by its whole file name.
- **UI — Settings lists draw again only the rows an action changed.** The Notifications, Triggers,
  Trash, Backups, and other lists of Settings change only the rows an action changed, so a fold you
  opened, the focus, a selection, and the text you typed stay as they were.
- **UI — The Status page's Health section and the Title Tags page's app cards change in place.** A
  refresh changes only what changed, so the place you were on stays where it was.
- **UI — The button on the library access notice is named Open Library Access.** The button opens
  the Library Access page, and its link and menu item carry the same name. The button on the notice
  about new subtitles is now Open New Subtitles.
- **UI — A badge holds a short word, and a sentence stands beside it as text.** A badge shows a
  short word such as Set, Warning, or Not available, and the sentence that explains it stands below
  it as ordinary text that wraps at whole words.
- **UI — Setup's comparison of the apps' settings and the guides name Jellyfin and Emby where a rule
  holds for every media server.** Setup's comparison and the guides say that an order set for a show
  in Plex, Jellyfin, or Emby comes before a library path's Episode Order.
- **Tasks — Find Tracks Longer Than Video names the kind of track it compared.** A file listed as
  Within video says which tracks were compared, such as "Every audio track ends within 10.0 s of the
  video".
- **Connections — A Sonarr, Radarr, or Lidarr that never answers holds a task for 30 seconds on each
  title, not two minutes.** A frozen Sonarr, Radarr, or Lidarr costs a task 30 seconds for each
  title it asks about, rather than two minutes. A manager that is slow but working still answers in
  time.
- **Processing — Split Multi-Episode Files says how far apart two cuts that fall too close are.** A
  file left whole because two cuts fall less than a minute apart says how many seconds apart they
  are, with both times.
- **UI — Live updates patch more of the page in place.** More notices and lists, such as the first
  scan's notice, the library statistics, and the Title Tags lists, change in place when a live
  update arrives, so what you opened, scrolled to, or focused stays as it was.
- **UI — A notice with a button keeps its message readable.** When the button's label is long beside
  a short message, the button moves under the message instead of squeezing it.
- **UI — A busy button keeps its look.** A button that is working keeps its color and its place,
  with a spinning icon, rather than looking pressed in.
- **Internal — A worktree's preview updates the shared database copy only with develop's schema
  steps.** On a development machine, a worktree's preview refuses to start when it holds a schema
  step that the shared database copy's trunk lacks, and it says why and where to try the worktree
  instead.
- **Docs — The guides say how a worktree's preview treats the shared database copy.** The developer
  guides say which worktree may update the shared database copy and how to try a worktree on a
  private copy.
- **Internal — The main checkout's data root names the checkout whose code owns its database copy,
  so a script a worktree runs there is held as its preview is.** On a development data root that a
  worktree shares, a script that a worktree runs is held to the same schema steps as its preview. An
  ordinary install is checked by nothing new.
- **Internal — A started worker preview notices when the main checkout brings the shared copy past
  its code.** A worktree's preview notices when the shared database copy moves past its code, and
  from the next request on it shows a page that says why it leaves the copy alone.
- **Connections — Choices for Every Connection are the starting permissions of a server added
  later.** A Jellyfin, Emby, or Plex server added after the Connections step is saved starts with
  the permissions that the step's switches hold.
- **Tasks — Rename Temporary Episode Names is now Rename Temporary Episode Titles.** The task, its
  manual page, and the links to it use the new name, and the old manual address leads to the new
  page. Saved runs, presets, schedules, and triggers keep working.
- **UI — Title Matching, Media Server Matching, and Compare Providers say one fact in each line.**
  The line under a view's name, each empty view, and each note say one thing, and what a view lists
  is in a tooltip.
- **UI — Recommended in the icon picker also finds icons by Font Awesome's search words.**
  Recommended searches the words Font Awesome publishes for each icon, as the Icon library tab does.
- **UI — Merge into Another Tag, Link, and Set Appearance in Title Tags are 640 pixels wide.** These
  dialogs hold one to three fields each, so they are now as wide as the group dialog, with each
  description on the row of its field.
- **UI — Set Episode Order's strip over the list is one panel.** The strip names the server's
  library and shows Order Now with an arrow to New Order.
- **UI — Different Seasons says matches, not fits.** On TVDB's side of Compare Providers, the view
  says that a TMDB episode group with TVDB's seasons gives every Tabularr user an order that matches
  their files.
- **Docs — The website separates parts with a dash, not a middle dot.** The browser tab reads a
  page's title, a dash, and Tabularr, such as "Arch Linux - Tabularr", and the preset website does
  the same.
- **Library — The message about two overlapping library paths says which path holds which.** The
  message says, for example, that a path is inside another library path and that one library path
  cannot hold another. The dialog, the save of a library, and the check of the settings file all use
  the same sentence.
- **Tasks — Write .plexmatch Files writes the hints where Plex lists another order that fits.** When
  Plex lists another order that has every file at its own episode number, the task writes the hints
  of the order Plex shows the series in, rather than skipping the series.
- **Docs — The website's home page leads with the MediaInfo of every track.** The line under the
  headline says that Tabularr reads the MediaInfo of every track in your files and the data from
  your media apps, and puts it all at your fingertips.
- **Docs — The home page's description for search engines leads with the MediaInfo of every track.**
  The description that search engines show says that Tabularr reads the MediaInfo of every track and
  the data from Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby.
- **Docs — The README leads with the MediaInfo of every track.** The README's first sentence says
  that Tabularr reads the MediaInfo of every track and the data from Sonarr, Radarr, Lidarr, Plex,
  Jellyfin, and Emby. The first item of What it does describes the track columns.
- **Deploy — The descriptions of the Debian and RPM packages and of the Linux app lead with the
  MediaInfo of every track.** The package descriptions open with the README's first sentence, so
  they name Jellyfin and Emby too, and they say cleaning subtitles.
- **UI — Read New Subtitles says what it read in plain sentences.** Its message on the Task
  Dashboard reads, for example, "Read 1 new subtitle. Its alerts show on the New Subtitles page."
- **UI — An alert in Edit Subtitles says only what a click opens.** The tooltip of an alert ends
  with what a click opens, such as "Click the alert to open Sync to Audio."
- **Processing — Sync to Audio refuses one shift where a stretch of lines has a place of its own.**
  When most of a subtitle lines up with one shift but a long stretch of its lines lines up much
  better somewhere else, the check says No sync found rather than moving every line by the one
  shift.
- **UI — The Media Tracks column presets show each track's format.** The Media Tracks presets show
  each audio and subtitle track's format, such as AAC or VobSub, where they showed the codec ID. A
  copy you saved from a template and never changed takes the same columns.
- **UI — Codec ID columns start wider and grow to three codec IDs.** Every Codec ID column starts at
  120 pixels, and with Auto-expand Columns on it grows wide enough to show three codec IDs whole.
- **UI — A track edit you put back in Edit Tracks no longer holds off a preset.** When you undo an
  edit by hand, such as typing a title back to what it was, the track is left to the presets again,
  so a preset you choose afterward changes it.
- **Connections — Tabularr sets a series in Plex to every order Plex lists for it, TheTVDB's
  included.** Tabularr sets every order that Plex lists for a series, the Deprecated TheTVDB orders
  included, for as long as Plex lists them. When you choose a TVDB order for a series that has not
  ended, Tabularr warns that Plex gets no new data from TVDB.
- **UI — The speech alerts name the lines.** The alerts say Lines 2.8 s late, Lines drift 1.2 s, or
  Lines in 5 parts, and a check that found no place to move the lines says No sync found, with a
  tooltip that says you can still move them with Basic Sync.
- **UI — Sync to Audio says Before the Sync.** The strip and the video's switch say Before the Sync
  beside After the Sync, where they said Now.
- **UI — The Video Shows hides with the video.** While the video is hidden in Sync to Audio, its
  switch is hidden too, and it keeps its choice for when the video shows again.
- **UI — Only a person marks a subtitle as checked.** Sync to Audio, Basic Sync, a retime, and a
  saved timing change leave the subtitle waiting on New Subtitles. Only Checked, Mark as Checked, or
  Mark New Subtitles as Checked mark it as checked.
- **UI — The rule and policy dialogs on the Title Tags page are named after their sections.** The
  dialogs read New Auto Tagging Rule, Edit Auto Tagging Rule, New Safety Policy, and Edit Safety
  Policy.
- **UI — Preview in an Auto Tagging rule's menu opens a dialog.** The dialog shows the rule's
  counts, its conditions as one sentence, and the titles it would tag. Adding a starter rule opens
  its preview too.
- **Library — The Add Library Path dialog says a missing folder or an overlapping path once.** When
  a save is refused because the folder does not exist or overlaps a library path, only the line
  under the Path field says why.
- **Library — The line under the Path field of the Add Library Path dialog says which path holds
  which.** For a folder that overlaps a library path, the line says which path holds which, and it
  names the library of a path that belongs to another library.
- **Library — The message about a missing library folder names the library by its name.** The
  message names the library, such as "Foreign Shows Q", where it named it by an internal key.
- **UI — Regional languages show their names in the Edit Tracks language picker and their whole tag
  in the Tracks Preset Builder's Result.** The picker lists regional tags with their names, such as
  pt-BR Portuguese (Brazil), and the Result shows a pt-BR track as pt-BR, where it showed pt.
- **UI — The Preset list of the Tracks Preset Builder is as wide as the Preset list of the Column,
  Filter, and Style Preset Builders.** The Preset list is as wide as in the other preset builders,
  and the Description field takes a full row of its own, so a preset's description shows whole.
- **Internal — The check of CHANGELOG.md refuses an entry that stops partway through a sentence.** A
  merge once left a copy of an entry cut off after two lines, and the check now catches that.
- **UI — Media Server Matching lists each series a media server shows wrong as its Episode Matching
  card.** Media Server: No Match judges Plex, Jellyfin, and Emby alike, with a switch between Wrong
  Order, where an order the server offers has every file, and No Perfect Match, where none does. The
  count in a server's column of a card opens a dialog of the files that server shows wrong.
- **UI — Title: No Match takes in To Decide.** Every title that Tabularr could not match by itself
  is on one page, with a switch between With Candidates, where you choose among the candidates a
  search found, and No Candidates, where the search found nothing.
- **Connections — A sync that would release every title of a connection releases none.** When
  Sonarr, Radarr, or Lidarr suddenly lists none of the titles Tabularr holds for it, as after a
  wrong path mapping, Tabularr keeps them all and says why in the log and on the Events page.
- **Library — Tabularr never moves a series to an episode order with no file at its number.** A
  scan, a sync, or a media server's order passes over an order that has none of the series' files at
  their episode numbers, and the series keeps the order it has.
- **UI — Media Server Matching judges a series by every library of a Plex server that holds it.** A
  series that a Plex server holds in two libraries is judged by both, and a series Tabularr has not
  read from the server yet counts as unknown rather than as not shown.
- **UI — Set Episode Order counts Jellyfin and Emby from a fresh copy of the order.** The forecast
  and the message after the run read the provider's order again, and they say so where Tabularr
  cannot tell which episode a file goes to. The Will Show column writes episode titles.
- **UI — Write .plexmatch Files says why it wrote nothing.** When no file would get a line, the task
  monitor says why, and the series' card keeps its Write .plexmatch Files button off with that
  reason, until something changes.
- **UI — A New Subtitles row whose check against the audio waits has no green check.** While the
  check against the audio waits, the row shows that it is checking and is not counted under No
  Alerts.
- **Processing — Sync Subtitles from Bazarr to the Audio changes only a subtitle that still waits.**
  It leaves alone a subtitle that you checked or ignored.
- **UI — Fix names its last two steps *Overlap Removal* and *Empty Cue Removal*.** Both steps now
  read in the capitals of the steps beside them, and the Fix Subtitle Files page names them the same
  way. The empty cue step was called Empty line removal in 0.1.0-beta.
- **UI — A subtitle task says in plain words which subtitle it picked and why.** The note under a
  file reads like "Tabularr picked subtitle 1 (English, ASS), because the run works on English
  tracks in ASS or SRT." A subtitle the run does not pick says what left it out.
- **UI — Fix names a cue it cannot read *Unreadable Cue*.** The label now reads in the capitals of
  the steps beside it.
- **UI — Extract Audio, Remove Audio Tracks, and Remove Subtitle Tracks say in plain words which
  track they picked and why.** A note reads like "Tabularr picked audio 4 (French, AC3) to remove,
  because its language, French, is not in Audio Languages to Keep." A kept track's note names the
  setting that keeps it.
- **UI — Convert Embedded ASS to SRT and Convert Embedded VTT to SRT say which subtitles they pick
  only to clean.** With Clean Subtitles After Conversion on, a note says which subtitles Tabularr
  picked only to clean, and a video with nothing to convert says why its other subtitles were left
  alone.
- **UI — A series' Order tab and a card that moved name the half of Episode: No Match.** The Order
  tab says Episode: No Match (Wrong Order) or Episode: No Match (No Perfect Match), and a card whose
  series moved says which half it now belongs in.
- **UI — Set Order says that a media server no longer lists an order.** When Plex, Jellyfin, or Emby
  has stopped offering the order you asked for, the refusal says so and names the server.
- **UI — The Add Library Path dialog names the work folder a path is inside.** The line under the
  Path field names the work folder that a path is inside and says to remove the work folder first.
- **UI — The Result of the Tracks Preset Builder says when it shows your edits in Edit Tracks.** A
  preset that changes nothing yet says that the tracks below show your edits in Edit Tracks.
- **UI — The Result of the Tracks Preset Builder shows a track's whole title.** A long track title
  goes on to a second line rather than being cut.
- **UI — Each Plex server that holds a series has its own column in the season table.** With two
  Plex servers, the season table shows a column for each, named after the server.
- **Processing — Sync to Audio leaves a subtitle alone when its parts cross.** When the audio lines
  a subtitle up in parts that cross one another, Sync to Audio moves no line and says why. Such
  answers were more often wrong than right.
- **UI — Edit Tracks' Flags menu writes each flag's full name, and its Language box writes None.**
  The Flags menu names Hearing Impaired (SDH) and Visually Impaired (AD) in full, and an empty
  Language box reads None.
- **UI — A flag Tabularr has not read says what that means.** The flag's tooltip says that the flag
  stays as the file has it unless you turn it on or off.
- **UI — The bar of a selection on New Subtitles lists its actions in the order of a row's
  buttons.** The bar reads Ignore, Review, Move to Trash, and Mark as Checked, in the order each row
  shows its buttons.
- **UI — Every row of New Subtitles shows the same buttons in the same places.** A waiting subtitle
  shows Delete and Blacklist, Review, the trash button, and Checked, in that order. A button that
  does not apply stays in its place, turned off, with a tooltip that says why.
- **UI — An alert you can click on New Subtitles is a button.** An alert that opens a step of Edit
  Subtitles looks like the buttons beside it, while a label that only reports keeps its rounded
  shape, so you can tell what you can click.
- **UI — A check against the audio that found nothing to change is drawn lighter on New Subtitles.**
  Alerts such as No sync found and Too few lines have lighter text and a lighter edge, because they
  leave nothing to do. Each still opens Sync to Audio when you click it.
- **UI — The strip of Edit Subtitles names a step without the dialog it stands in.** The tooltips in
  the strip say what fixes each alert, such as "Clean removes it", without naming Edit Subtitles,
  which is already open.
- **UI — The tooltips of the buttons on New Subtitles end with a period.** Every tooltip of a row's
  buttons ends with a period, as the tooltips of the alerts beside them do.
- **UI — A button that Library Access turns off says where to change it in the banner's words.** The
  tooltip reads "Library Access is read only. Change it in Settings → General to allow file
  changes.", in the same words as the banner above it.
- **Processing — The Long lines alert on New Subtitles opens Fix with only Wrap Long Lines.** Fix
  opens with only Wrap Long Lines and Keep Line Breaks on, so its After shows the wrapped lines
  alone. You can still change the options in Fix Options.
- **Processing — Restyle Punctuation and Capitals repairs Greek text that a wrong character set
  broke.** It turns Greek text that a wrong character set broke back into the Greek it was, where it
  used to remove the text.
- **UI — The flags Hearing Impaired (SDH) and Visually Impaired (AD) are written alike everywhere.**
  Label and Edit Tracks both write Hearing Impaired (SDH) and Visually Impaired (AD).
- **UI — Label in Edit Subtitles writes None for a subtitle with no language.** It wrote none in
  lowercase.
- **Processing — The Text errors alert on New Subtitles opens Fix with only the text repairs.** Fix
  opens with only the text repairs on, so its After shows those repairs alone. You can still change
  the options in Fix Options.
- **UI — The language list of Label in Edit Subtitles writes each language as Edit Tracks does.**
  Each language is written as its code and then its name, such as "en English".
- **UI — A language alert on New Subtitles opens Label with that language set.** An alert such as
  Reads as English opens Label with the language set to English, and May be forced opens it with the
  role set to Forced. Nothing is written until you apply.
- **UI — The Matches menu marks the No Match page of each area with an icon.** Title: No Match,
  Episode: No Match, and Media Server: No Match each start with the same icon as the Needs a Match
  band.
- **UI — The switch of Episode: No Match and Media Server: No Match leads the line with Compare and
  the search.** The two pages are laid out as Title: No Match is, with Export Table as CSV at the
  right of the heading.
- **UI — Set Episode Order in Media Servers ends with a short message.** The message counts the
  files that the server's list of the order puts at another episode, and leaves their names to the
  run's log. It names the page a series is listed on now.
- **UI — The language list of Edit Tracks writes each language as "yi Yiddish".** Every language in
  the main list is written as its code and its name, as the other lists of the dialog write it.
- **Processing — The {language_name} token writes the region of a regional language tag.** A track
  tagged pt-BR is named Portuguese (Brazil), and en-US English (United States), in the track names
  that Edit Tracks and a Tracks preset write.
- **Docs — The home page's headings say what Tabularr does.** The section on other apps' data is
  headed "Every source, on the same row", and the New Subtitles section says that each new subtitle
  is read against its video when it arrives.
- **Docs — Picture captions on the website show no asterisks.** Captions write names such as Wrong
  Order and Tree View as plain text, without asterisks around them.
- **UI — One series' episode order is changed only on its card, and every other place opens the
  card.** The title panel's menu, the right-click menu of one series, the series' Metadata Choices,
  and each series under Compare: Different Seasons offer Open in Episode Matching for every series,
  whether or not a media server holds it. It opens the series' card on the Metadata Matches page,
  where you click an order's name and choose an action below the table. The actions for several
  series at once stay as they were.
- **UI — Compare Episodes opens on no order and changes no order.** Compare Episodes opens with an
  empty order box from every button, lists each order by its name alone in a list of Tabularr's own,
  and shows the files once you choose an order. It shows each file's episode in that order as text
  and has no footer, because an order is changed on the series' card and an episode is chosen in
  Choose Episodes.
- **UI — Clicking an order on an Episode Matching card changes nothing above its table.** The
  Compare Episodes button, its tooltip, and the warning keep their words whichever order you click.
  Only that order's row and the panels below the table change.
- **UI — A panel's first button stands where another panel's first line of text stands.** On an
  Episode Matching card, a panel that starts with a button, such as Open in Sonarr, puts it as far
  below its heading as another panel puts its first line of text.
- **Tasks — The subtitle tasks you start read their files from the library.** Clean Subtitle Files,
  Convert Subtitle Files, Fix Subtitle Files, Retime Subtitle Files, and the other subtitle tasks no
  longer walk the disk before they start when File List Source is Automatic, so a run on a large
  library starts at once. A run that Bazarr or another trigger starts, and one with File List Source
  set to Disk, still walks the folders, and so does a run on a work folder outside every library or
  on a library whose first scan has not finished.
- **UI — The green check on New Subtitles means that a subtitle has no problems.** A subtitle shows
  the green check only once every check ran and found nothing, the check against the audio included.
  A subtitle the audio has not checked shows Audio not checked instead, with Check Against Audio
  beside it, and the Alerts filter finds it under Audio Not Checked. A subtitle track inside a video
  shows the check only once Tabularr has read its text, and a subtitle whose language Tabularr could
  not tell shows Language unclear or Language not checked.
- **UI — Every rating column of the column templates says it is a rating.** People and Ratings names
  its columns IMDb Rating, TMDB Rating, Metacritic Rating, Rotten Tomatoes Critics Rating, and
  Rotten Tomatoes Audience Rating, and the Plex, Jellyfin, and Emby Details templates name theirs
  Content Rating and Audience Rating. A copy of one of these templates that you never changed takes
  the new names.
- **UI — Set Episode Order only changes an order.** On an Episode Matching card, you change an order
  by clicking its name in the season table and choosing an action in the panel under it, and the
  panel of an order a server already shows says so and offers no button. Set Episode Order no longer
  lists the files a server shows wrong or offers to rename them or write .plexmatch files for them,
  because a server's count on the card opens a dialog of those files.
- **UI — No Perfect Match under Media Server Matching also holds a series whose order is not read
  yet.** Its definition on the page and in the manual now says that it also lists a series whose
  order on the server Tabularr has not read yet.
- **Processing — Write .plexmatch Files plans from what the last sync of Plex stored.** Each sync of
  a Plex server keeps the episode number Plex lists for each file, and Write .plexmatch Files plans
  from those numbers instead of reading each series from Plex again. A series that Plex shows in
  another order than the one its last sync stored is still read from Plex.
- **Library — A file Sonarr does not manage keeps its own name as its evidence.** Where such a
  file's name names another episode than the one Sonarr has at its number, its match is never Sure
  until you choose its episode in Choose Episodes. Until then, the Episode Matching card and Set
  Episode Order count the file as not known.
- **Library — A file Sonarr manages is the episode Sonarr has it on.** Sonarr numbers by TVDB's
  aired order, and its import is where a file's episode is checked, so a file name that names
  another episode is out of date and never makes the file wait or count as not known. On TVDB Aired
  the match is Sure, also on an order TVDB marks randomized, every other order follows from that
  episode, and the file takes that episode's title, air date, and plot. Every series is matched
  again by this rule after the update.
- **Library — In every TMDB order, a file Sonarr manages is the episode TMDB links to Sonarr's.**
  Tabularr asks TMDB which of its episodes is the TVDB episode Sonarr has the file on, and that
  episode is Sure even where TMDB titles or dates it otherwise. Such a file waits for you only where
  TMDB links the TVDB episode to no episode or to more than one.
- **UI — Media servers are judged by the episode Sonarr has a file on.** A server that shows the
  episode an out-of-date file name gives counts as showing the wrong episode, so a series whose
  files carry TMDB's Blu-ray numbers while Sonarr has them in TVDB Aired matches TVDB Aired and
  counts as wrong in a server set to Blu-ray. A file a server shows under IDs Tabularr cannot link
  counts as right only where the server shows Sonarr's whole episode title, and as not known where
  both titles are placeholders such as Episode 3.
- **UI — Set Episode Order says before a set what the card will say after it.** File Holds and its
  CSV file name the episode Sonarr has a file on, or, for a file Sonarr does not manage, the episode
  its file name gives, and never join two titles with "or". The dialog reads what a file holds the
  way the Episode Matching cards do, so it counts the same files wrong that a card counts after the
  change. When no watch marks move, it says that each file keeps its own watch marks.
- **UI — A choice you made for a file Sonarr manages stays stored but no longer counts.** Choose
  Episodes does not list such a file, and your choice counts again if Sonarr stops managing it.
- **UI — No panel on an Episode Matching card points at a server's not known count.** Each panel
  says only what its own order would do, and the filter of Compare Episodes for the files named for
  other episodes is now called Named Otherwise.
- **UI — Rename Files to Episode Order stays in view on a series Sonarr manages.** On such a series,
  the Files on Disk panel shows the button turned off and says to delete the series in Sonarr with
  Delete Series Folder unchecked to keep the files in the order. The task asks Sonarr before it
  renames and skips a series Sonarr holds or does not answer for, and once the series is deleted in
  Sonarr, the next Scan & Update turns the button on.
- **UI — The toast of a failed Bazarr request names its subtitle.** When Delete and Blacklist or Ask
  Bazarr to Sync did not end as asked, the toast now names the subtitle by its language, the end of
  its file name, and its episode or movie. Two failures at once no longer raise two toasts that read
  the same.
- **UI — Sync to Audio says whether its check waits for its turn or reads the audio.** While the
  check against the audio waits behind another video or a library scan, the Sync to Audio step says
  that it waits for its turn. Once the read begins, it says that Tabularr is reading the audio and
  how far the read has got.
- **Docs — The website's pages on matching say what matches instead of what fits.** The website's
  guides and settings pages on matching, and the manual's page on Matcher Calibration, say that a
  title or an episode order matches your files.
- **UI — Matcher Calibration names the cause File matches another.** The developer page names the
  cause of a wrong pick whose file's runtime matches the accepted title File matches another.
- **UI — Set Episode Order shows one fact at a time.** For a series held by two or more media
  servers, the Media Server menu is the first thing over the list, and it works while the series is
  read and after a read fails. The sentence that no file on your disks changes stands beside Cancel
  and Set Order, and every warning looks alike.

### Fixed

- **Performance — The background runner keeps about 55 MB less memory on a large library.** The
  background runner held as much of the database in memory as the folder view uses, though it never
  shows the folder view. It now keeps only a small part of the database in memory, whatever Library
  Cache Size says, and its work takes no longer. It also no longer loads the code that reads
  subtitles only to check whether New Subtitles waits for a read.
- **Performance — The message at the end of a run takes the same memory for any number of files.**
  The message sent to Discord, ntfy, or Apprise at the end of a run over a whole library no longer
  keeps every changed file in memory, and it says what it said before.
- **UI — The slim selection band shows a task's message beside Choose Task.** With the band set to
  Slim, the message a task launch writes, such as "Queued Rename Files for 2 files.", shows on the
  band as it does on the full one.
- **UI — The Links tab of the detail band keeps its columns apart.** A long ID, such as a Jellyfin
  item's, shows its first 10 characters and the whole ID in its tooltip, so no column runs over
  another.
- **Performance — A purge runs in the background, so a large library's purge no longer stops the
  page.** Purge Scanned Data, Delete Library with its purge, and the other purges run as a task with
  its progress on the Tasks page, so the page no longer waits for minutes. A purge stopped partway
  leaves the library in place to purge again.
- **Performance — The event at the end of a run reads only the files it names.** The event that a
  webhook or a script receives at the end of a run reads only the files it names, so a run over a
  whole library ends sooner.
- **UI — The status beside Choose Task reads on the selection band in every theme.** The line that
  says how a task launch went, such as "Renaming 12 files...", uses the band's light text in every
  theme, so it can be read on the band's dark artwork.
- **Library — Shorten Long Paths for Windows cuts the show's title the same in every episode of a
  season folder.** With Shorten the Show's Title on, every episode of a season folder gets the same
  shortened show's title, so the episodes still line up and sort in order. When only some episodes
  need it, those fail and the result says how to make room.
- **Connections — Every TMDB episode order of a series has a name of its own.** Tabularr's own order
  that numbers TMDB's aired seasons in one run is named Absolute from Aired, and two episode groups
  with the same name get a number after the second one.
- **UI — A card of Episode Matching is drawn again in every open tab once its series is set in a
  media server.** After Set Episode Order in Media Servers sets a series in Plex, Jellyfin, or Emby,
  each tab that shows its card draws it again in its place, saying where its series now belongs, not
  only the tab that set it.
- **Diagnostics — `/api/health` reads the disk each time it is asked.** A data folder whose disk
  filled after Tabularr started answers that storage is full, rather than the free space it had at
  the start.
- **UI — A long episode name stays in its column in Compare Episodes.** A long episode name wraps
  inside its column, so the other columns stay in view.
- **UI — A button that shows a name stays inside its row and its dialog.** A long name on a button
  is cut with an ellipsis inside the button and shows whole in its tooltip.
- **UI — A callout keeps its distance from the text and the buttons around it.** Warnings and errors
  inside a dialog or a card keep a gap from the text and the buttons around them.
- **UI — Metadata Matches no longer says no media server is connected while one waits for its first
  sync.** Until the first sync of a connected media server ends, the card says that the server is
  connected and counts its episodes once the sync ends.
- **Desktop — On macOS, opening Tabularr while its window is already open always brings that window
  forward.** On a busy Mac, the open window sometimes missed a second launch, and now it always
  comes forward.
- **Desktop — The desktop window opens a link in the web browser only when it leads to another
  site.** A link to an address of this computer stays in the window, so Tabularr's own pages never
  open in a web browser by mistake.
- **Connections — A put-back no longer lets the marks of two files meet.** When a series is in two
  libraries, Tabularr waits until both show each file as one episode before it puts the watch
  history back.
- **Connections — Marks a media server refused during a put-back stay owed.** A watch mark Plex
  refused while the watch history was put back is kept, so the next put-back writes it.
- **UI — The card's Set in Plex stays pressed while its run goes on.** The button stays pressed
  while the run goes on, and once the run ends the card leaves a view it no longer belongs to, in
  every open tab.
- **Security — A visitor gets the page that says the disk is full while every block of the disk is
  used.** A disk with no free space now shows the page that says the disk is full, where only a disk
  with no free inodes did.
- **Tasks — Emptying a task preset's description clears it, and emptying its name is refused.** Both
  kept the stored text before.
- **UI — The empty Media Table's heading speaks of one library.** The heading says that the library
  has no files, since the Libraries menu chooses one library.
- **UI — An out-of-date library panel reads itself once per refresh, not twice.** A library panel
  that is out of date reads its figures once when it refreshes, rather than twice.
- **UI — The toolbar of the Logs, Events, and Trash pages of Settings passes under the bar that
  holds Save.** In a narrow window, the toolbar used to cover the page's title and the Save button
  as the list scrolled.
- **Security — The page you get while sign-in is on and no account exists says how to get in.** The
  page gives the steps to turn sign-in off in the settings file and restart Tabularr, and links to
  the guide's section for a locked-out user. Tabularr also writes the steps to the system's log at
  each start.
- **Desktop — Sign In with Plex in the desktop window opens Plex's sign-in page in your web browser
  and says when to come back.** Sign In with Plex opens plex.tv in your default web browser, and the
  dialog says to come back to the window once plex.tv says you signed in. The dialog then lists your
  servers.
- **UI — *Undo* after *Use in Tabularr* puts back the series' first source.** Undo now puts back the
  default first source, where TMDB stayed first and the series kept TMDB's names and details.
- **UI — *Undo* after *Use in Tabularr* says when its refetch could not be queued, and the toast of
  the *Use* leaves.** The toast of an Undo says when the series' episodes could not be fetched
  again, and why. The toast of the Use it reversed goes away.
- **UI — A long record name stays inside its card on *Metadata Matches*.** A record name with a long
  word breaks at the card's edge, rather than running past the card and scrolling the page sideways.
- **Library — A Jellyfin or Emby library with thousands of items of one sort name is read in full.**
  A Jellyfin or Emby library with thousands of items of the same sort name, such as a large music
  library, is now read and counted in full at every scan.
- **UI — A full disk gets messages that say so.** While the disk that holds Tabularr's data is full,
  the sign-in page, a run that cannot start, and a backup say that the disk is full and what to do.
- **UI — The Result column of Set Episode Order in Plex keeps a pill on one line.** The column is as
  wide as its longest pill, so each pill stays on one line.
- **UI — A long name breaks instead of running off the page.** A very long library name breaks
  inside the empty Media Table's message and the library list, rather than running off the page.
- **UI — A popover places itself again when it grows or shrinks.** A folder picker near the bottom
  of the window moves above its button when it no longer fits below, and keeps its header and Choose
  This Folder in view.
- **UI — Status messages on settings pages have room above them.** The status lines of support
  exports, backups, database maintenance, and media tools stand a clear gap below the text above
  them.
- **UI — The Groups heading of Title Tags stands as far down as the other headings.** The side
  list's Groups heading has the same space above it as the other headings.
- **UI — Small tables keep even rows.** The small tables of the History, Watch History, and task
  option dialogs keep one line a row, with the whole text in a tooltip.
- **Library — A library folder whose name holds an underscore or a percent sign holds only its own
  files.** Tabularr matches a folder's name as it is written, so with folders such as TV_Shows and
  TV Shows side by side, the files of one are no longer counted in the other or purged with it.
- **Backup — A support export or a support log export that fails says what failed in a sentence.** A
  failed support export says, as a failed backup does, whether a disk was full or a folder could not
  be used.
- **Docs — The website's list of the app's button names holds Task Monitor.** The website's list of
  button names holds Task Monitor and three other names, where it held pieces of code.
- **Performance — Pages no longer wait for a busy runtime.db.** While another process holds
  Tabularr's runtime database, the Media Table and the Posters view no longer wait for minutes or
  fail. A warning logged meanwhile is kept and shows on the Events page a few seconds later.
- **Performance — A scan's MediaInfo reads no longer wait for a media server step's write to move
  the progress bar.** A scan's MediaInfo reads no longer wait up to five seconds while a media
  server step writes.
- **Backup — The Backups page lists the backup from before an update once.** The backup made before
  an update is listed once, where it could show both as a plain copy and as its archive.
- **UI — Set Episode Order in Plex names each of TVDB's orders the same way in every column.** Order
  Now and the New Order menu both use Plex's own name for an order, such as Deprecated - TheTVDB
  (Aired), and a note under Order Now says Not updated.
- **UI — Every row of Set Episode Order in Plex for several series keeps one height.** A long reason
  why a series cannot be set is cut after two lines and shows whole when you point at it, so every
  row keeps one height.
- **Backup — Create Export finishes on a database whose API tokens already read redacted.** Create
  Export works on a database copy whose API tokens are already hidden, and every secret is still
  removed from the export.
- **Internal — A `php -S` server keeps its folder checks and the Windows version between requests.**
  A development server keeps its folder checks and the Windows version between requests, so its
  pages no longer take a second longer each.
- **UI — The warning icon beside the Filters menu shows only when the preset can match no file in
  the libraries chosen.** The warning shows only when the filter preset can match no file in the
  chosen libraries, and its tooltip names the condition and the libraries.
- **Backup — A backup that two compressions reach at once keeps its archive.** When two compressions
  of a backup ran at once, the backup made before an update could be left with no copy at all. It
  now keeps its archive.
- **UI — The notes about first scans, the line that says the index of the file names was built, and
  the update step that indexes the file names say the Media Table, as the page is called.** Each of
  them says Media Table, where they said Media page.
- **UI — Live updates start at once and catch up after the connection comes back.** Each page opens
  its live connection at once, where the desktop window on Windows waited a few seconds and missed
  updates. A page reads its state again when the connection comes back after a restart.
- **UI — A name or a path written right to left keeps its own direction and no longer turns its
  sentence around.** A name in Hebrew or Arabic reads as it is, and the rest of the sentence around
  it still reads left to right. A path still copies exactly as it is on disk.
- **UI — A toast no longer covers the head of a page.** A toast stays below the head of every page,
  so it no longer covers the Run Task button or a settings page's Save button.
- **UI — A filter whose rules share stored results matches the files it should.** A filter with
  several rules could match no file when one rule's stored results were cleared while another was
  read. It now matches the files it should.
- **Processing — A timing line written with a tilde is read as a timing line, and a time that
  dialogue reads out stays.** An SRT timing line written with a tilde in place of the arrow is read
  as a timing line, and a time that dialogue reads out, such as "At 00:00:10,000 we leave.", stays
  in the text.
- **UI — A decided title leaves Metadata Matches in every open tab.** When you confirm a match or
  hide a title in one tab, every other open tab of Metadata Matches takes its card away.
- **Connections — A second Confirm of the same match sends nothing again.** A second Confirm of a
  match that is already confirmed changes nothing and says so.
- **Library — Find Mixed Release Groups no longer takes an episode's title for its release group.**
  In a name in Sonarr's default format, the episode title after the last dash is no longer read as a
  release group. The files are read again after the update.
- **Tasks — Rename Files in Media Manager says why it skips a Lidarr title.** The reason now says
  that Tabularr renames files through Sonarr and Radarr only.
- **Tasks — Run Task no longer shows an empty band above a task's options.** The row for the task's
  presets reads Presets while they load, where it stood empty.
- **UI — A long library name no longer squeezes the Media Table's toolbar.** A long library name is
  cut short in the toolbar, with the whole name in its tooltip, so it no longer squeezes Styles,
  Columns, and Filters.
- **UI — The Folder View filtered to a File Extension that is not two or more extensions lists every
  other file.** A rule such as File Extension is not srt, jpg used to find no files in the Folder
  View. It now lists every other file.
- **UI — A control that Shift+Tab or Tab reaches is never hidden under a pinned row.** When you move
  through a page with Tab or Shift+Tab, the page scrolls so that the control shows below the pinned
  toolbars and headings.
- **UI — A help tooltip no longer comes back with the page after Back or Forward.** A tooltip that
  was open when you followed a link no longer hangs over the page when you come back to it.
- **Library — A title folder is never moved onto a folder or file that is already there.** When a
  folder of the new name is already there, the title folder keeps its name and the result says which
  folder is in the way, where the media manager used to move the files into it.
- **Backup — A backup's download address is written to the log without its ticket.** The log hides
  the one-minute ticket of a backup download, as it hides the other secrets an address can carry.
- **Tasks — The Monitor dialog of a scan drops a step the scan drops.** When a scan drops a step it
  does not need, the step's row leaves the Monitor dialog rather than waiting to the end.
- **UI — The video preview draws one subtitle track after a quick change of bitmap track.** Choosing
  a new picture subtitle track while another was still loading left both on the video. Only the
  track you chose last is drawn now.
- **Tasks — The Task Dashboard keeps a finished run's results in its Results cell.** A finished run
  keeps its counts, such as "6 checked", in the Results cell, rather than showing only Completed
  until the page is loaded again.
- **UI — Run Task's folder step keeps a long or right-to-left library name in its place.** A long or
  right-to-left library name stays in its row, breaks where it must, and keeps its direction to
  itself.
- **UI — An exported episode list's file name loses a backslash and the characters that turn text
  around.** A file name offered for an exported episode list leaves out a backslash and the
  characters that turn text around, so Windows can save it.
- **Settings — The Title Tags page's lists fit long names in a window 1280 pixels wide.** A long tag
  or group name ends in an ellipsis and shows whole when you point at it, so each row's other
  columns and menu stay in view.
- **Tasks — Run Task's folder step lists Library Paths again each time it opens.** After a run
  renames a title folder, the folder step lists it by its new name, and a picker that lists a folder
  that is gone opens on the nearest folder above it.
- **Library — A media server connected after the first library scan no longer leaves its tables
  without database statistics until the night's maintenance.** The first sync of a newly connected
  media server refreshes the database's statistics, as a library scan does, so the pages that read
  the server's data stay fast.
- **Desktop — Tabularr refuses a launch whose arguments are not text, and says so.** A launch with
  such an argument shows a message that names it, rather than ending without a word.
- **Desktop — On a Mac, a later launch of Tabularr is answered even while another program holds its
  way in.** On a Mac, another program can no longer keep a later launch of Tabularr from bringing it
  to the front.
- **Backup — A download manager can save a backup.** A backup's download address opens the file for
  every request of your browser during its minute, so a download manager or a resumed download saves
  the whole file. It still opens only that backup, only for that browser, and only after the
  password check.
- **Desktop — The search box keeps its room in a narrow desktop window with large counts.** In a
  window about 1024 pixels wide, Back, Forward, and Reload leave the top bar before the search box
  shrinks. Alt+Left, Alt+Right, and F5 still work.
- **UI — A group of Episode Matching lists the series it counts while Tabularr regroups many
  series.** Just after a connection was turned on or off, a group could count series while its list
  showed none. The list now shows the series the count counts.
- **UI — The button that copies a title shows wherever the pointer is beside the title.** The copy
  button shows wherever the pointer is in the space beside the title, not only over its words.
- **UI — A provider's credit stays readable under the pointer.** The link in a Candidates from
  TheTVDB or Metadata from TheTVDB line keeps the text color under the pointer and is underlined, so
  it no longer disappears into the artwork.
- **UI — The Share dialog of a preset gives a too-large preset's message a line of its own.** The
  message that a preset is too large to share by address takes the dialog's width, where it stood in
  a narrow column of many lines.
- **Tasks — "Task queued" after Run on the Run Task dialog shows in the corner of the window.** The
  message no longer appears at the top left of the window over the task monitor's header.
- **Deploy — A command run on a data root that no Tabularr of its own serves sends nothing to
  another Tabularr on the same computer.** A command run on a development data root or a copy of a
  database no longer sends its live updates to the Tabularr installed on the same computer.
- **Docs — The settings and style guides name the color tokens the stylesheets define.** The
  settings and style guides name only the color tokens the stylesheets define, and a test keeps them
  that way.
- **Internal — The visual suite's Setup tests finish on Windows.** The Setup tests of the visual
  suite finish in time on Windows.
- **Desktop — The Linux start screen names the program that holds Tabularr's port for what it is.**
  The start screen says that another copy of Tabularr holds the port only when it really is one, and
  then says to open that copy or stop it first. Any other program is called another program.
- **Desktop — On Windows a later launch reaches the open Tabularr whole.** An argument that holds a
  | arrives as one argument, and a launch made while Tabularr is still opening waits and opens its
  window there.
- **Settings — Below 960 pixels a section's buttons stand under its description.** On a window
  narrower than 960 pixels, a section's buttons stand on their own line under its description.
- **Connections — Moving the webhooks to a new port waits long enough for a slow Sonarr, Radarr, or
  Lidarr.** Moving the webhooks to a new port now waits long enough for a slow app to answer every
  read.
- **Settings — The tag dialogs show no color or icon that nobody chose.** The color and icon grids
  show a selection only while Color or Icon is chosen, so a sync setting of None, Random, or Follow
  Group stores no color or icon. New Tag and New Group start with no color.
- **Settings — Two changes to the libraries saved at the same moment are both kept.** When the
  Libraries page of Settings is open in two tabs and both save at nearly the same moment, both
  changes are kept.
- **Backup — The Posters view shows the restored files right after a restore.** After a restore, the
  Posters view, the Folder view, and a sort show the restored files at once, where they could show
  the replaced database's titles for up to five minutes.
- **Desktop — On Windows, the start screen names the program that holds Tabularr's port now.** When
  another program takes Tabularr's port while the start screen is open, the screen names the new
  program.
- **Security — A picture your browser kept keeps its own protections when Tabularr says it has not
  changed.** A picture your browser kept keeps the stricter protections it was served with.
- **Library — Deep Scan & Update leaves an unchanged NFO file alone where its values are not read.**
  In a library path that does not read NFO files, Deep Scan & Update no longer writes and counts an
  unchanged NFO file's record at every run. The first run after the update writes each one once
  more.
- **Performance — An update that changes the database opens Tabularr again sooner.** Tabularr
  compresses the backup an update makes after the update has finished and its pages are open again.
  The backup is still made and checked before the update changes anything.
- **Library — The progress bar of a scan keeps to the time.** The progress bar weighs each step by
  the work it really does, so it no longer sits at 89%, 96%, or 99% with much of the scan still to
  go.
- **Library — A sidecar renamed with its video takes the place of a record whose file is gone.**
  When a rename runs again, a sidecar such as a subtitle that lands on the name of a file that is
  gone takes over that record, so the next scan finds nothing missing.
- **Performance — TMDB and TheTVDB are read at the whole 20 requests a second.** Tabularr now uses
  the providers' full limit of 20 requests a second, so Deep Scan & Update checks a large library
  against TMDB and TheTVDB much sooner.
- **UI — A media manager column in the Media Table is read for each file by the file's own
  manager.** When one media manager cannot be used, the files it holds take no style marks and match
  no filter conditions from what it stored earlier, and a notice names it. The files of the managers
  that work keep their marks.
- **UI — *Set Episode Order in Plex* counts the episodes of the library it shows.** For a series in
  two libraries, each filter counts the episodes of the library chosen beside it.
- **UI — The library header on the Media page keeps Explore Library at its top right when it shows
  no posters.** A library with no posters to show keeps Recently added and Explore Library at the
  top right of its header.
- **Internal — The container image passes its install check again.** The install check of the
  container image no longer fails three rows for an image that works.
- **Tasks — Edit Tracks changes the flags and names of a track with no track UID in place.** Edit
  Tracks changes the flags and names of tracks in an old MKV file in place, rather than copying the
  whole file. File History can still undo the edit.
- **Tasks — A second run of the same Edit Tracks preset that starts while the first is still
  planning no longer fails with "other tracks".** When a schedule and a trigger start the same
  preset a moment apart, the second run looks at the file again before it edits it and skips a file
  the first run already changed.
- **Tasks — A run started for a file or folder whose name ends in a space finds it.** A run that
  names such a path keeps the space and finds the file. Only the line break at the end of a pasted
  path is removed.
- **Processing — A subtitle file that is rewritten no longer keeps the cached facts of its older
  versions.** When a subtitle file changes, Tabularr removes what it stored for the file's older
  versions.
- **Connections — A restart of the background runner no longer makes New Subtitles ask a failing
  Bazarr again at once.** Tabularr remembers when Bazarr last failed to answer across a restart of
  its background runner, so it waits five minutes before it asks again.
- **Performance — Pages are fast right after an update, without a restart.** After an update, every
  page reads the new database statistics at once, so a large library's pages are fast without a
  restart.
- **Library — A title split by two scans gives its confirmed match to neither part.** When a title
  is split into two parts, a part takes the title's confirmed match and media server row only when
  it holds every file of the title.
- **Backup — Counts are right after a restore.** After a restore, the counts that Tabularr shows are
  those of the restored database.
- **UI — The feedback website's notice of one message says "Read it in the Inbox:".** The notice
  says "Read it" for one message and "Read them" for several.
- **Backup — A backup keeps the copy that a restore still running is using.** A backup no longer
  deletes the copy that a running restore is still using.
- **Library — A video's `.trickplay` folder and its folder in `Subs` follow it in every task that
  renames or moves it.** Every task that renames or moves a video takes its Jellyfin .trickplay
  folder and its folder in Subs with it, so no seek previews or subtitles are left behind under an
  old name.
- **Library — After Rename Files in Media Manager, the library follows the files Sonarr or Radarr
  renamed itself.** After Rename Files in Media Manager, the subtitles, EDL files, and thumbnails
  that Sonarr or Radarr renamed follow their video at once, rather than at the next scan.
- **Library — Two runs that start at once after a stopped rename no longer take each other's
  subtitles as files of their own.** When two runs start at once after a stopped rename, neither one
  takes the other's subtitles as files of its own.
- **Library — A dry run after a stopped rename shows the files beside the video as the real run
  would leave them.** A dry run after a stopped rename shows the files beside the video as the real
  run would leave them.
- **Library — The run that finishes a stopped rename tells the media servers and the open Media
  Table.** With Ask Connections to Rescan on, the run that finishes a stopped rename asks the media
  servers to read the new names, and an open Media Table shows them at once.
- **Library — A rename task that fails partway no longer leaves its subtitles waiting for its worker
  to end.** When a rename task fails partway, it hands the subtitles it was moving to the next run
  at once.
- **Backup — The next start deletes the copy of a backup that a stopped restore left.** The next
  start of Tabularr deletes the large copy that a restore stopped by a power cut left beside the
  database.
- **UI — The log line of a task's popover wraps between words.** The log line in a running task's
  popover wraps between words rather than in the middle of a word.
- **Processing — The timing line of another cue left inside a cue's text is removed, not wrapped.**
  The new text correction Remove Malformed Timing Lines, on by default in the Clean and Fix tasks,
  removes the number and timing of another cue from a cue's text. A cue that only mentions a time or
  a number keeps its text.
- **Performance — An update that adds an index no longer slows metadata merges until that night's
  maintenance.** An update that adds an index refreshes the database's statistics at once, so
  merging a title's metadata stays fast after the update.
- **Performance — Metadata Matches opens at once after a restart and while a library scan runs.**
  The counts of Metadata Matches and the top bar's Matches count are stored once for every web
  worker, so the pages open at once after a restart. While a scan runs, they show the counts from
  before it.
- **Backup — Tabularr no longer stays on *Database from a newer release* once the database reads
  again.** When the record of the last database update was wrong, Tabularr refused every page until
  it was restarted. It now clears the wrong record and opens the database.
- **UI — The video preview no longer says "This browser draws them" beside the badge that says this
  browser could not draw the subtitles.** The Bitmap Subtitles hint is hidden while the badge shows
  that the browser could not draw a track, and it shows again once another track draws.
- **Library — A movie collection's folder split into a title per film no longer gives every film the
  collection's TMDB or TVDB match.** When each film of a collection's folder becomes a title of its
  own, a film takes the collection's match only when it holds every file, so TMDB and TVDB search
  for each film otherwise.
- **Library — A Library Scan that stops before the new titles take an old title's matches leaves
  them to the next scan.** Each scan writes down which files it moved, so when a scan stops partway,
  the next scan passes the old title's tags, choices, and matches on to the new titles.
- **Library — The cast a title shows comes from its first provider in Metadata Priority also when
  the saved order lacks TMDB or TVDB.** The cast follows the same provider order as the title's name
  and poster, so a title no longer shows TVDB's cast beside TMDB's name.
- **Connections — A path with a NUL byte that a connection sends is logged wherever Tabularr leaves
  it out.** Each path with a NUL byte that a connection sends is written as a Warning on the Events
  page, where most connections left it out without a word. A sync or a page no longer stops with an
  error at such a path.
- **Backup — A backup that holds a path with a NUL byte is not restored.** Restore and the offer to
  restore an older version's backup refuse such a backup before they replace the database, say where
  the paths are, and change nothing.
- **Security — A path with a NUL byte is refused where Tabularr takes it in.** Tabularr leaves out
  such a path wherever it takes text in, goes on with the rest, and writes a Warning on the Events
  page that says where it came from. A settings file that holds one is refused, and the message
  names the setting to correct.
- **Desktop — The folder picker of the desktop app is titled "Choose a folder".** The picker that
  the folder button beside a path field opens was titled "Choose directory".
- **UI — The video preview draws DVB subtitles, and the Bitmap Subtitles badge says why when this
  browser cannot draw a track.** The video preview now draws DVB subtitle tracks. When the browser
  cannot draw a track, the badge says why and suggests burning the subtitles in.
- **Library — After a metadata provider is turned on, later Library Scans reach every title it still
  owes.** A title that a scan could not answer goes to the back of the line, so later scans reach
  every title a newly turned on provider still owes.
- **UI — The list of what Setup adds under an app shows the new trigger's own URL as soon as its
  save ends.** The list no longer shows a placeholder for the trigger's ID until the page is
  reloaded. A late webhook job also no longer asks an app beside a newer save.
- **Deploy — Deleting the data root on Windows when Tabularr is uninstalled also deletes the
  receipts of the address check.** Before, the uninstaller kept that folder and listed it as a
  folder that is not Tabularr's.
- **Security — A trigger's token goes to Sonarr, Radarr, Lidarr, or Bazarr only at an address that
  leads to this Tabularr.** Before it writes a webhook, Tabularr checks that the app's address
  really reaches this Tabularr, so a token never goes to another server. Deleting a Bazarr trigger
  says where to clear its webhook in Bazarr.
- **Library — Keep Both on a moved title stays kept, and a moved title a scan finds stays offered,
  when another page counts the moved titles at the same moment.** A decision on a moved title, or a
  moved pair a scan finds, is no longer lost when another page counts the moved titles at the same
  moment.
- **Performance — Every page answers a few milliseconds sooner on a library with many folders bound
  to a media manager.** A page with many library folders bound to Sonarr, Radarr, or Lidarr no
  longer checks each table for changes again for every count.
- **Library — A title that both TheTVDB and TMDB give a cast keeps both casts, and a Deep Scan &
  Update no longer writes them again every time.** Each provider replaces only its own cast, so a
  title keeps both, and a Deep Scan & Update of an unchanged title writes nothing. The title shows
  the cast of its first provider in Metadata Priority.
- **Deploy — On Windows, a root certificate added to or removed from Windows reaches Tabularr within
  a minute.** While Tabularr runs on Windows, it reads a change to the trusted root certificates of
  Windows within a minute, without a restart.
- **UI — A VobSub subtitle inside a video shows in the video player.** The player now draws a VobSub
  track inside a video, where it drew nothing.
- **Performance — Folder View opens a filter faster on a large library.** A filter on a file
  extension that few files have, or on one library, opens in a fraction of the time, and a filter
  that matches most of the library opens more than twice as fast the first time.
- **Desktop — Opening the Mac app again brings its window to the front instead of starting a second
  copy.** When another account on the Mac had used Tabularr, a second launch opened a second window
  and a second menu bar icon. The running app now comes to the front.
- **Desktop — The Mac app opened from its disk image says at once to move it to the Applications
  folder.** Opened from its disk image, the Mac app says at once to quit Tabularr, drag it into the
  Applications folder, and open it from there.
- **Security — A visit from this computer that names no port counts as this computer only on port 80
  or 443.** On any other port, a visit that names no port is treated as a relayed visit rather than
  one from this computer.
- **UI — Folder View shows its first page before it has counted the files.** Folder View shows its
  first rows at once while the footer says that Tabularr is counting the files, and the count fills
  in when it is ready.
- **Deploy — The check of the Mac runtime refuses an extension nobody asked for again.** The check
  of the Mac runtime reads every extension the program links, so a build with an extension nobody
  asked for fails again.
- **Library — A title left with no file by a new title depth hands its matches to the titles that
  took its files.** When each album folder becomes a title of its own, every new album title takes
  the artist title's matches, choices, and tags. The artist title keeps everything it held, so
  nothing is lost.
- **UI — Every column template's Size column holds a size such as "1,016.31 MB" whole.** The Size
  column of these templates is wide enough to show a size such as 1,016.31 MB whole.
- **UI — Clean in Edit Subtitles counts the lines a cue loses.** A cue that loses two ad lines says
  so, rather than speaking of one line.
- **Processing — Clean Subtitle Files and Fix Subtitle Files leave a UTF-16 or UTF-32 subtitle that
  needs nothing as it is.** Both tasks leave a UTF-16 or UTF-32 subtitle that needs no change as it
  is, rather than rewriting it and saying it was converted.
- **Desktop — A drag from File Explorer onto the Tabularr window on Windows no longer writes a log
  line that says the page held no drop target.** A drag from File Explorer no longer writes a log
  line that the page held no drop target.
- **Desktop — Notifications on Windows name Tabularr as their sender from the first start.**
  Notifications name Tabularr as their sender right after installation.
- **Desktop — On a Mac, the Tabularr window trusts a Server installed by Homebrew only in Homebrew's
  own folders.** The window trusts a Homebrew server only in the two folders Homebrew installs into.
- **Deploy — The toolchain record of the Mac runtime names the version of the macOS SDK it was built
  with.** The record now holds the SDK version on macOS 27.2 too.
- **Library — Choosing the episode order a series' episodes are stored in already takes effect.**
  When the episodes are already stored in the order you chose, Tabularr now numbers the series by it
  as soon as the fetch finishes, and the spinner in the Used By column clears.
- **Tasks — Staged Files keeps what you are looking at when a run stages another file.** A file that
  a run stages arrives as a new row, and every other row keeps its open panel and the focus. A
  filter, a sort, or a page you choose fetches the page as before.
- **Connections — Add Release Group Tags tags a file Sonarr or Radarr has only just imported.** When
  Tabularr does not yet know a new file's release group, the task asks Sonarr or Radarr, so a file
  that was just imported gets its tag. Add Streaming Service Tags does the same.
- **Library — A busy disk no longer shuts its files out of Edit Subtitles and playback.** A disk
  that answers slowly is no longer taken for unreachable storage, so Edit Subtitles and the video
  player keep working. Only a share that does not answer in time is refused.
- **Connections — Get Recent Changes reads a title whose metadata Plex refreshed.** Get Recent
  Changes asks each Plex library which items Plex updated since its last run, so a metadata refresh
  in Plex reaches Tabularr without a scan.
- **UI — The Tags pane shows the tags Save Tags saved.** After Save Tags, the Tags pane shows the
  tags you saved.
- **UI — A Metadata line name's tooltip opens beside the name.** The tooltip of a name on the
  Metadata line opens centered on the name.
- **Processing — Repair Text Errors turns lost music notes back into notes.** In an English subtitle
  where lost music notes became question marks, Repair Text Errors writes them as ♪ again. Real
  question marks stay, and so does every question mark of a subtitle in another language.
- **Processing — Repair Text Errors and Repair Broken Characters repair an ellipsis that a wrong
  encoding broke.** Text such as â€¦that's becomes …that's, and New Subtitles counts it in its Text
  errors alert.
- **Connections — Set Episode Order in Plex no longer waits on a series whose title only starts with
  the title of the series it set.** The task no longer takes an update of Dragon Ball Z for one of
  Dragon Ball, and waits only on the series it set.
- **UI — A click anywhere on a subtitle in the list of an Edit Subtitles step opens it.** A click
  anywhere on a subtitle's card in the list opens it, except on its checkbox.
- **UI — New Subtitles says that no subtitle matches the filters when a search or a filter finds
  none.** When a search or a filter finds nothing, the page says that no subtitle matches the
  filters and how to see the others.
- **Connections — Set Episode Order in Plex no longer waits three minutes for each series while Plex
  updates something else.** After it sets an order, the task waits only while Plex updates that
  series, rather than for every update on the server. The Task Monitor says how many accounts it has
  read, rather than naming each account.
- **Tasks — A run that waited behind a stopped run starts as soon as the stop ends it.** The run
  that waits behind a stopped run, such as the real run that Run for Real starts, starts at once.
- **UI — The labels on the Run Task tiles explain themselves in Tabularr's own tooltip.** Pointing
  at a label such as Adds files or Lossy shows Tabularr's own tooltip.
- **Library — A Linux folder name with a backslash stays one name when Sonarr or Radarr renames
  it.** On Linux, a series folder such as AC\DC stays one folder when Sonarr or Radarr renames it.
- **UI — A canceled run's Task Monitor counts only the files it reached.** A run stopped partway
  counts the files it never reached apart from the ones it did.
- **Library — A Linux or macOS folder whose name holds a backslash is scanned as one folder.** On
  Linux and macOS, a backslash is part of a folder or file name everywhere, so such a folder is
  scanned and shown as one. On Windows, a backslash still separates names.
- **UI — The detail band's TVDB and IMDb chips cut a long ID.** An ID longer than ten characters
  shows its first ten, with the whole ID in its tooltip, so it leaves room for the title.
- **UI — Episode Matching lists nothing while no TMDB connection works.** While no TMDB connection
  works, each Episode Matching list is empty with a note that says TMDB has to be connected, where
  the lists still showed series that the menu counted as 0.
- **UI — An Episode Matching card stays in its place after anything you do on it.** Set in Tabularr,
  Undo, and the end of a fetch or a Set draw the card again in its own place, with the page's scroll
  and every other card kept. A series moves to its new group when you load the list again.
- **UI — The Rename dialog shows a safety policy's refusal as the policy's own words.** The dialog
  says which safety policy refused a name, and why.
- **Tasks — Get Recent Changes from Managers and Servers reads a library whole at most once a run.**
  When a media server changes thousands of titles in one library, as Plex does after a change of
  metadata agent, a run reads that library whole once rather than eight or nine times.
- **Docs — The website calls each view of Metadata Matches by the name the app gives it.** The
  manual, the home page, and Compare Providers use the names the app gives each view, such as Title:
  No Match, and a test keeps them in step.
- **Docs — The website names what the app shows on a page and in a picture.** The Bazarr guide, the
  picture captions, and the home page name what the app shows, such as The Office under Title: No
  Match and Slam Dunk's Episode Matching card.
- **Tasks — A dry run runs for real once.** Pressing Run for Real twice, or from two tabs, starts
  one real run, and the second press says so and offers Open Task.
- **Tasks — Two runs of a task that allows one run at a time no longer start together.** Two purges
  of one library pressed at the same instant used to both start and each remove part of it.
- **Settings — Remove Albums Without Audio or Video removes every checked album when thousands are
  checked.** The dialog sends a large selection in one request, so every checked album is removed. A
  form the web server may have cut short is refused rather than acted on in part.
- **UI — The questions of Purge Scanned Data, Delete Library, and Delete Path name the library or
  the path they act on.** Each question says which library or path it will purge or delete.
- **UI — A long library name in the detail band is cut with an ellipsis inside the band.** Resting
  the pointer on the cut name shows it whole.
- **UI — A working run's Task Monitor counts its deferred files as done.** A run whose files were
  all deferred so far no longer reads 0 of its total while it works.
- **UI — A message a Task Monitor footer button answers with stays on screen while the run works.**
  The message stays on screen while the run's updates redraw the footer.
- **Internal — The timed speed run times the page of the first title the Media Table lists.** The
  speed run times the page of the first title the Media Table lists, where it always timed the first
  title in the database.
- **UI — A long order name in a right-to-left script keeps its first words.** A long order name in a
  right-to-left script, such as a TMDB group named in Hebrew, is cut at its own end, so it keeps its
  first words.
- **UI — Edit Subtitles' preview goes back to its hint after a subtitle is moved to the trash.**
  When no subtitle is left in the list, the preview shows its hint to click a subtitle rather than
  the cues of the trashed file.
- **UI — A movie's possible matches no longer list a Seasons signal.** Each possible match of a
  movie no longer lists Seasons unknown among its signals.
- **Internal — The GitHub release's Downloads table has a row for the container image.** The
  Downloads table of a GitHub release has a row for the Docker and Podman image, with a link to the
  Install with Docker guide.
- **Connections — Release Info shows the new file ID and quality right after a rename.** Once Sonarr
  or Radarr has rescanned a renamed file, Tabularr reads the title again, so Release Info shows the
  new file at once.
- **Connections — A connection a firewall drops is said to have run out of time.** When a firewall
  drops a connection, Settings, Events, and the task's message say that it ran out of time, which
  points to the network between the two.
- **Connections — A connection that does not answer is named by its own name.** Messages name the
  connection, such as "Sonarr 4K did not answer at 192.168.1.20:8989", rather than only its type.
- **Connections — One failed request to a media server writes one line in Events.** A failed request
  for artwork, cast photos, or Plex's metadata writes one line in Events rather than two.
- **Tasks — Ask the Subtitle Manager says a held subtitle manager was left out for every request to
  it.** A subtitle manager that is held unavailable is named once, and two connections refused for
  different reasons each get their own sentence.
- **UI — Follow Video stays off in the review of a subtitle when you move to the next track of the
  same video.** Follow Video no longer turns on again when you move to the next track of the same
  video.
- **UI — The Episode Matching orders table keeps every row the same height.** Every row of the
  orders table is the same height, with the Closest tag on the order's line.
- **UI — The Filters menu's first option reads No Preset every time.** The first option of the
  Filters menu reads No Preset in title case every time.
- **Deploy — Restart in Tabularr's menu applies the web server's settings on Linux, on a Mac, and in
  a container.** A restart from the power button's menu applies a change to Web Workers, the port,
  or the other web server settings at once, on Linux, on a Mac, and in a container, as it already
  did on Windows.
- **Library — Delete, Move, and Copy open at once under Also Show.** With a filter preset that shows
  whole folders or titles, Delete, Move, and Copy open at once, where Delete took about five seconds
  on a large library.
- **UI — The Delete dialog opens with the focus on the dialog.** The dialog takes the focus itself,
  so pressing Enter or Space no longer moves the files to the trash at once.
- **UI — A date and time in a filter shows a space and no seconds.** A date and time in the Filter
  Preset Builder reads like 2025-01-05 09:07, as its placeholder shows.
- **UI — The Styles, Columns, and Libraries boxes of the media toolbar have names.** A screen reader
  names each box by what it chooses.
- **UI — The Filter Preset Builder's Also Show box wraps under the description at a narrow window.**
  At 1024 pixels, the Description box no longer runs under the Also Show label, and a long preset
  name on a gallery card wraps.
- **UI — The 4K filters find every picture the Resolution column calls 4K.** The 4K filters ask for
  the resolution itself, so a 3600 by 2160 picture that the Resolution column calls 4K is found. A
  preset saved from one of these templates and never changed takes the fix.
- **MediaInfo — A video whose only track is Motion JPEG has a resolution.** A file whose only video
  is Motion JPEG, such as an old camera clip, shows its resolution, and Rename from MediaInfo works
  on it.
- **MediaInfo — A frame size too large to add gives the highest resolution.** A video track with an
  absurd frame size gives the highest resolution rather than an error, and a quality such as Raw-HD
  keeps its own name.
- **Connections — A dry run of Rename from MediaInfo says when the quality stays.** The dry run says
  that the quality stays, and why, when Sonarr or Radarr has no quality of that name.
- **Connections — Prune History and Logs no longer fails when Sonarr or Radarr is down.** When
  Sonarr or Radarr is down, the run ends Completed with errors, names the managers that did not
  answer, and says what it pruned.
- **Connections — A failed request to a connection writes one row on the Events page.** A request to
  a connection that did not answer writes one row on the Events page, which says why in the same
  words as the Test button.
- **Connections — Fetch Other Orders no longer says that every series holds its orders while TMDB
  and TVDB are down.** When TMDB and TVDB do not answer, the run names them and why, and ends
  Completed with errors.
- **Connections — The connection monitor on Windows says that nothing is accepting connections at a
  closed port.** On Windows, the Connections settings page says that nothing is accepting
  connections at a closed port, where it said the request ran out of time.
- **MediaInfo — Every frame size has a resolution, and one rule names it everywhere.** One rule now
  turns a frame size into a resolution everywhere, so DVD encodes such as 720 by 540 get a
  resolution and Rename from MediaInfo no longer fails them. A cropped 1920 by 804 film is 1080p,
  and 960 by 540 is the new 540p.
- **MediaInfo — A cover image is never read as the video.** The columns, filters, and styles of the
  Video section read the main video and leave cover pictures out, so a 4K cover beside a 1080p
  episode no longer looks like 4K video.
- **Library — A quality in a renamed name follows Sonarr's and Radarr's own rule.** Rename from
  MediaInfo writes the quality that Sonarr or Radarr would give the file, so an HDTV episode of 576
  lines becomes SDTV rather than a quality Sonarr does not have.
- **Library — Numbered repacks are read as repacks.** Names such as REPACK2 and RERIP are read as
  repacks, as Sonarr and Radarr read them. Re-read Release Facts brings existing files up to date.
- **UI — A folder in the folder picker shows a bar when a folder inside it is checked.** A folder
  shows a bar in its box when a folder inside it is checked, as a library does.
- **UI — A checked folder in the folder picker covers the folders inside it.** Checking a folder
  clears the checks inside it, and the folders inside show as checked, so the line under the list
  names each chosen folder once.
- **Connections — Get Recent Changes from Managers and Servers no longer reads a Jellyfin or Emby
  title twice after a flood.** After a flood of changes, the next run reads only the titles the
  server saved again, rather than reading many titles a second time.
- **UI — A menu or a calendar stops following its field once both have left the page.** Closing a
  dialog while one of its menus was open no longer leaves the page doing work for the gone field
  until a reload.
- **UI — The date popover in the filter builder stays beside its value.** The date popover moves
  with its value when a row above it grows, and closes when the value scrolls away.
- **UI — Older Video Codecs no longer counts VP9.** VP9 came out with HEVC, so the filter finds
  MPEG-4 Visual, MPEG Video, and VC-1 alone. A filter preset saved from it and never changed takes
  the fix.
- **UI — A checked folder the filters show part of no longer stands for the files they hide.**
  Checking a folder that the filters show only part of checks only the files the table shows, and
  the folder's box shows a bar. Delete, Move, Copy, and Run Task take only those files.
- **UI — The Delete dialog's Files mode never trashes a file the filters hide.** Files mode is
  exactly the checked files the table shows, and the dialog opens on Folders only when the selection
  is whole folders.
- **UI — Compare Episodes and Set Episode Order keep up with every Set in a media server.** Set
  Episode Order follows the end of every run, and a server that does not answer is named once. While
  a server is being set to one order, the other orders show it busy, so a second Set cannot race the
  first.
- **UI — Episode Matching counts series under a card that names a server's wrong files.** The pager
  below such a card counts series, where it said files.
- **UI — Set Episode Order names an episode by its number when the new order lists it without a
  name.** The Will Show column and its CSV export name such an episode by its number rather than
  leaving it blank.
- **UI — A closed combo box is as wide as its longest choice, and its text never runs under the
  arrow.** Every combo box that sizes itself to its choices takes the width of the longest one, and
  its text stops before the arrow.
- **UI — A menu or calendar stays against its field when the page moves the field.** An open list or
  calendar follows its field when the page moves the field, rather than covering the page.
- **UI — The column picker of the builders shrinks to the columns a search finds.** When you search
  the column picker, it shrinks to its results and stays against its field.
- **UI — A Review of a selection on New Subtitles selects every subtitle it opened.** Review in the
  bar selects every subtitle New Subtitles names, so Fix or Clean acts on all of them at once. A
  row's own Review still selects that row's subtitle alone.
- **Processing — Repair Text Errors keeps a closing bracket that a stray opening bracket stood
  before.** Fix turns [tense orchestral music[] into [tense orchestral music], and it never leaves a
  bracket or a parenthesis open that the subtitle closed.
- **UI — Movie Browser and TV Episode Browser show each file's resolution under Resolution.** The
  two templates show the Video section's Resolution column, such as 4K or 1080p, where they showed
  the width. A column preset saved from either one and never changed takes the fix.
- **UI — Five filter templates find what their names say.** Large Audio Tracks, Mono or Stereo Only
  on 4K, Low Bitrate 1080p, DTS-HD Audio, Lossless Audio, and Sidecar Subtitles now find what their
  names say. A filter preset saved from one of them and never changed takes the fix.
- **UI — Every column template shows its whole headers, in title case.** The headers of every column
  template are written out in title case, such as Season Average Size, and each column is wide
  enough for its header. A column preset saved from one of them and never changed takes the new
  headers.
- **Connections — The In Jellyfin and In Emby strip of Set Episode Order counts the series' own
  episodes.** Where Jellyfin or Emby matched several folders to one show, the strip counts only the
  episodes of the series in the dialog.
- **UI — Set Episode Order keeps the focus on its Media Server list after a pick.** After you choose
  another media server, the focus returns to the Media Server list.
- **UI — The Details tables of Title Matching keep their headings at the height of the text.** The
  TMDB and TVDB marks in the heading row are the height of the text, so the row is no taller than
  the others.
- **Connections — Every series holds every episode order TMDB and TVDB offer.** A scan fetches every
  episode order that TMDB and TVDB offer for each series it finds, so a series such as Cowboy Bebop
  has a row for TVDB Absolute. Tabularr fetches a series' orders again only on a day the provider
  lists it as changed.
- **Connections — Every series Jellyfin or Emby matched to the same show keeps its server data.**
  When Jellyfin or Emby matched several series folders to one show, each folder now keeps the
  server's data, its card names the server, and Set Episode Order lists only its own files.
- **Connections — Set Episode Order offers to fetch a series' other orders where it cannot list
  them.** When Tabularr does not yet hold a series' other orders, the dialog says so and offers
  Fetch Other Orders, and then draws the series again in place.
- **Connections — Set Episode Order on Jellyfin and Emby lists Aired for a series whose files all
  fit it.** The dialog lists Aired from the episodes Tabularr already holds and lets you review Set,
  which was the common case on these servers.
- **UI — Set Episode Order's Media Server menu is as wide as the longest server name.** The Media
  Server menu is as wide as the longest server name, rather than the whole dialog.
- **UI — An Episode Matching card says when a media server shows only specials as the wrong
  episode.** The card says how many specials the server shows as the wrong episode and that Fix
  Match in Plex, or Identify in Jellyfin and Emby, matches them again.
- **UI — A Hide or an Unhide on Metadata Matches reads the page once.** After a Hide or an Unhide,
  the list's redraw carries the heading and its count, so the page is read once.
- **UI — Set Episode Order names Jellyfin or Emby in its waiting lines and its step two.** The
  dialog for a Jellyfin or Emby server names that server in its waiting lines and steps, where it
  named Plex.
- **Connections — Write .plexmatch Files writes the hints of a series that goes on and fits only
  TheTVDB's order.** Plex has gotten no new data from TheTVDB since December 3, 2026, so a TVDB
  order now counts only for a series that ended. The task writes the hints of a series that goes on,
  and says why when it skips one.
- **Tasks — Find Tracks Longer Than Video skips a file with no track of the kind it compares.** A
  file with no track of the kind compared is skipped with "The file has no subtitle track" or "The
  file has no audio track".
- **Library — A file whose title two episodes share takes the one beside its neighbors.** When two
  episodes share a file's title, the file takes the one beside its neighbors. A title whose
  neighbors point to neither still waits for you in Choose Episodes.
- **UI — A long file name in the Task Monitor ends before the Files button.** A long file name in
  the Task Monitor starts at its beginning and ends in an ellipsis before the Files button.
- **Tasks — A run that waits in the queue shows every stage it has not finished as waiting.** A run
  that goes back to the queue shows every stage it has not finished as waiting.
- **Connections — A Sonarr or Radarr report of a file missing while it is on disk joins the rescan
  that already waits for its title.** The report adds the title to the rescan that already waits,
  rather than starting a run that ends at once.
- **UI — Retry Deferred Files on a Task Dashboard row is drawn with the retry icon.** The button has
  the retry icon, where it had the pause icon.
- **UI — A folder picker says when the share that holds every library path does not answer.** The
  folder picker says that the drive or share that holds the path did not answer, and names the path,
  rather than saying that no library paths are set up.
- **Docs — The manual and the guides say what Tabularr does in eleven places where they did not.**
  The manual and the guides now match Tabularr in eleven places, such as when a media server is read
  again after a scan and which tokens wait for Detailed MediaInfo.
- **UI — Saving or deleting a library keeps the Libraries page as it was.** Saving or deleting a
  library changes only that library in the list, so a library you opened stays open and the focus
  stays where it was.
- **UI — The focus stays near the place of a control a dialog took away.** When a dialog's action
  removes the control that opened it, the focus moves to the next item of its list rather than to
  the top of the page.
- **UI — The top search box shows Scan This Path for a library path.** Typing a path inside a
  library in the top search box shows Scan This Path, which scans that folder.
- **UI — The Events history no longer refreshes into the save status of the Events settings.** After
  an action, the Events history draws again in its own place.
- **Connections — Set Episode Order in Media Servers empties the .plexmatch hints Tabularr wrote for
  another order.** Before it sets a new order, the task empties the .plexmatch file Tabularr wrote
  for another order and asks Plex to scan the folder. A .plexmatch file Tabularr did not write is
  never touched.
- **Connections — Closest Order of Each Series counts the orders of the provider each server reads
  the series from.** A Jellyfin or Emby series that its server reads from TVDB is offered the TVDB
  order closest to its files. On Jellyfin and Emby, the New Order menu shows Aired where it showed
  Library Default.
- **UI — Metadata Matches keeps every other row as it was after a Hide or an Unhide.** After a Hide
  or an Unhide, every other card keeps its open Details, and the focus moves to the same button of
  the next row, so you can hide one row after another from the keyboard.
- **Connections — A title is managed by Sonarr, Radarr, or Lidarr only while that manager holds
  it.** Once Sonarr no longer lists a series, Tabularr stops treating it as Sonarr's, so Rename
  Files to Episode Order can rename it. A manager that did not answer changes nothing.
- **UI — The .plexmatch Files panel on an Episode Matching card offers hints for the files Plex
  shows as the wrong episode.** When every file has its number in the order Plex shows but Plex
  still shows some of them wrong, the panel offers hints for exactly those files.
- **UI — The panels on an Episode Matching card give no advice from counts an order does not have.**
  An order whose files are not counted yet says so in each panel and offers Fetch Other Orders, and
  no panel gives advice from counts it does not have.
- **UI — The Files on Disk panel waits for Tabularr before it offers a rename.** While Tabularr
  fetches the episodes of the order you set, the panel says Not yet, and Rename Files is offered
  once Tabularr has them.
- **UI — Rename Files to Episode Order names the media servers it would leave showing fewer files
  right.** Before its button, the Files on Disk panel names each server that would show fewer files
  as the right episode after the rename.
- **UI — Plex's panel on an Episode Matching card offers Refresh in Plex.** Where Plex has not
  listed TMDB's orders for the series yet, the panel asks Plex to refresh the series.
- **Tasks — Ask Connections to Rescan says what holds a title back, and no longer counts its free
  files as in use.** When a file of a series is still being copied or replaced, the run skips the
  title once with a sentence that names each file and why. Only the files in use are deferred.
- **Tasks — A title Ask Connections to Rescan waits for is one run on the Tasks page.** While a
  title waits for files that are still being copied, the run goes back to Queued, says what the
  title waits for and when it looks again, and shows its result once the files settle. The Tasks
  page no longer fills with orange Nothing done rows.
- **Library — A file's own episode title decides which episode it holds.** When a file's name gives
  the title of one of the provider's episodes, Tabularr matches the file to that episode, even when
  Sonarr or a media server put it at another number. A title that names another episode only by
  chance still leaves the file at its own number.
- **Library — A file whose title names an episode elsewhere is matched to it.** A file whose title
  names an episode in another season, a special, or a season numbered by year is matched to that
  episode, and two files that each hold half of one episode are both matched to it.
- **Library — Episode Matching follows the new matches after the update, with nothing to start.**
  Each series is matched again by the daily maintenance task or by the next library scan, and moves
  to the group its new counts give. You do not need to start anything.
- **Connections — Look for New Orders names the media server it asked to refresh, and the series
  each problem is about.** A run on a Jellyfin or Emby connection names that server, and each
  problem starts with the name of its series.
- **Library — A library scan no longer waits for a share already marked as not answering.** When a
  library's share is already known not to answer, a scan goes on without it at once and treats
  nothing there as deleted. Once the share answers again, Tabularr scans what it passed over.
- **Library — Norwegian Bokmål is spelled with its å everywhere.** A language stored as Norwegian
  Bokmal is rewritten when you update, so a filter offers the language once and New Subtitles names
  it as the rest of Tabularr does.
- **UI — Save Tags for a title removed while its dialog was open says the title is gone.** Saving
  the tags of a title that was purged while the dialog was open says that the title is no longer in
  the library and keeps the dialog open.
- **UI — A primary button's keyboard focus is as easy to see as any other button's.** A primary,
  warning, or danger button reached with the keyboard shows an outline that stands clear of its
  fill, in both themes.
- **UI — A folder picker that cannot list a folder keeps its crumbs above the error.** When the
  picker cannot list a folder, the path you were in stays at the top with the reason below it, so
  you can step back to a folder above.
- **UI — Creating or revoking an API token no longer reloads the Security page.** The list of tokens
  is drawn again in place, and the new token's card scrolls into view.
- **UI — A finished Change Media Location no longer reloads the Libraries page.** The list of
  libraries is drawn again with the new paths, and the rest of the page stays where it was.
- **UI — Deleting a title tag group no longer leaves the Title Tags page.** The dialog closes, the
  group leaves the list, and the pane shows the ungrouped tags, where the group's tags went.
- **UI — Scan This Path no longer takes you to the media table.** The scan starts, and a notice
  beside the search box says which folder is being scanned, with an Open in Media Table button.
- **UI — Allowing or dismissing a refused host name no longer redraws the Security page.** The host
  name leaves the notice, Allowed Host Names shows it, and any edit you were making there is kept.
- **UI — A media server's panel on an Episode Matching card is no longer Done while the server shows
  files as the wrong episode.** When a server shows the series in the card's order but some files
  wrong, the panel says what to check in the server.
- **UI — An Episode Matching card of a series Plex holds keeps its In Plex column when the card
  lists only TheTVDB's orders.** The In Plex column stays on the card of a series Plex holds, also
  when the card lists only TheTVDB's orders.
- **UI — The tip that says to click an order's name stands once before the first card of the page.**
  The tip appears once, before the first card, rather than over every card.
- **Connections — Get Recent Changes reads each Plex section once when it finishes a read in
  parts.** When a read of Plex finishes in parts, each part starts where the last one stopped.
- **UI — Set Episode Order names a file Jellyfin or Emby shows as no episode by its file name's
  number.** The File column, the CSV, and the list of waiting files show the number from the file's
  name, such as S01E09, where they showed S00E00.
- **UI — The Edit submenu's Title in Sonarr row reads as one phrase.** The connection's name no
  longer stands apart from the words around it with a wide gap.
- **UI — An Episode Matching card names only the media servers its season table and Compare Episodes
  show.** A server that has no column on the card is no longer counted in its note as showing files
  as the wrong episode.
- **Tasks — Staged Files names a subtitle that goes to the trash once.** A subtitle that goes to the
  trash with the original is named once.
- **UI — The Filters button keeps Temporary Filters, Task Results, and Work Folder in title case.**
  The button keeps the names in title case after a live update.
- **UI — The Icon library keeps the icons it found when a synonym search fails.** When a synonym
  search fails, the results you already had stay.
- **UI — A tag dropped on the group it is already in is named as the tag.** The message says that
  the tag was already in the group, or counts the tags you dropped.
- **UI — A chip's value edited in place keeps editing on a click in its text.** A click inside the
  value you are editing places the cursor, and a drag selects text. Only a click outside, Enter, or
  Escape ends the editing.
- **UI — A task chip's card says when what the task did could not be read.** The card says when its
  request failed, rather than staying open and empty.
- **UI — The Delete dialog reads its files again after a live update.** A scan or task that changes
  files under an open Delete dialog updates its counts, and the dialog keeps its mode, checks,
  scroll, and focus.
- **UI — Closing a dialog opened from a row's menu gives the focus back to the row.** After a dialog
  opened from a row's menu closes, the arrow keys move through the table again.
- **Docs — Shorten Long Paths for Windows says folder name and file name.** The option text and the
  manual page say folder name and file name.
- **Processing — Sync to Audio refuses one shift where most lines belong elsewhere.** When Sync to
  Audio falls back on one shift for the whole file, it refuses that shift where the parts it found
  put most of the lines elsewhere. The subtitle stays as it was rather than having every line moved
  wrongly.
- **Processing — The Sync to Audio summary counts every line it writes.** With Keep Every Line on,
  the sentence above the parts counts the lines a sync writes, the kept ones included, and how many
  have no place in the video.
- **UI — The Keep and Take Out tooltips end with a full stop.** The tooltips of a kept line's
  buttons end with a full stop, like the step's other tooltips.
- **UI — An Auto Tagging rule's sentence joins its file groups with or.** The rule's preview joins
  its file groups with or, such as "any of its @video or @disc files".
- **Tasks — A system task that ends with errors offers Run Again.** A task that works on series
  rather than files, such as Fetch Other Orders, offers Run Again on the Task Dashboard.
- **UI — A date and its time stay on one line.** A date and its time no longer break onto two lines.
- **UI — Take Out sits inside its row.** The Take Out button stays at the end of the line's row.
- **UI — The marked line follows the video after a click on the strip.** After a click on the strip,
  the marked line keeps moving with the video.
- **Tasks — Waiting for an audio reading adds no Task Dashboard row each time.** A check that waits
  for a video's tracks to be extracted waits within its own run, rather than adding a Task Dashboard
  row each time it looks again.
- **Processing — A timing change Tabularr makes adds no subtitle to New Subtitles.** Syncing a
  subtitle that New Subtitles never listed no longer adds it to the page.
- **Processing — Sync to Audio writes the parts that cross.** When a few lines at the join of two
  parts would cross, Sync to Audio moves them to the part they belong with and writes the sync,
  where it refused.
- **UI — Auto and Fit Content columns fit every row you scroll to.** With Auto-expand Columns on,
  Auto and Fit Content columns widen to each block of rows that loads, so a value further down is no
  longer cut.
- **UI — The Tracks Preset Builder's Result shows your edits in Edit Tracks.** The Result shows the
  tracks you kept, removed, or changed by hand in Edit Tracks, and the track's tooltip says it was
  your edit.
- **UI — Edit Tracks says when your edit keeps a preset from changing a track.** A notice names each
  track your edit holds back and what the preset would do, and Let the Preset Change It drops those
  edits.
- **Library — Libraries save again after a path moved back into a library that had removed it.**
  After a path moved back into a library that had removed it, every later save of the libraries
  failed. Saves work again.
- **Library — Move to Library keeps one record of a path in the library it moves to.** A path moved
  into a library that held it before keeps one record, with its first scan and its media servers.
- **Library — Updating folds the old record of a path that a library holds twice.** The update
  repairs a library that a move left holding the same path twice, so it saves again, and its files
  and first scan are kept.
- **Library — A library save that fails says which library and path it could not save.** The message
  names the library and the path that could not be saved and says that nothing was saved, where it
  said only that the database reported an error.
- **Library — Messages about a library path spell it as the Libraries page does.** On Windows,
  messages about a library path show it with backslashes, such as S:\Media\Shows, as the Libraries
  page does.
- **UI — The Tracks Preset Builder's Result shows a track order you dragged in Edit Tracks.** The
  Result lists the tracks in the order your edits write them, and a track's tooltip says when your
  edit moved it or kept it in its place.
- **UI — The Tracks Preset Builder and Edit Tracks show a preset's whole name.** Both show a
  preset's whole name in the Preset field, the chip of an applied preset, and the list of presets,
  where they cut a long name short.
- **UI — The Tracks Preset Builder's Name field shows a preset's whole name.** The Name field grows
  to the name it holds, and the Description field beside it takes the rest of the row.
- **UI — Edit Tracks shows the whole name of a track's language.** The Language column fits a
  regional code with its name, such as pt-BR Portuguese (Brazil), where it cut the name short.
- **Library — With Show Paths As set to Client Paths, messages about a library path name it as your
  computer does.** Messages about a library path show it as the Libraries page does, such as
  Z:\Shows, rather than as the server holds it.
- **UI — The Media Tracks column preset tells its two Language columns apart.** While both show, the
  audio and subtitle language columns read A:Language and S:Language. A header you named yourself
  keeps your name.
- **UI — The Events page counts one new event as one.** Its button reads "1 New Event" where it read
  "1 New Events".
- **UI — New Subtitles says once that a subtitle manager could not do a request.** When a request to
  Bazarr fails, the toast says why, and the same sentence no longer repeats in red above the list.
- **UI — An Events row says each fact once and leaves the request to the log file.** A row about a
  connection that did not answer says it once, with the address and the reason, and the log file
  keeps the request's details.
- **Tasks — Lock and Unlock Titles and Summaries in Media Servers say one outcome in one wording.**
  The first series or movie the run could not finish is named in its Events row, and the counts say
  "not locked" or "not unlocked" in every place.
- **Tasks — Rename from MediaInfo's dry run says only what is true for a file that keeps its name.**
  The dry run says that the file keeps its name and why, and where to turn on Allow Changing File
  Qualities, rather than speaking of a new name.
- **UI — An Auto Tagging rule's conditions read as a sentence.** The rule editor and its previews
  say the conditions as a person says them, such as "it has no subtitle track in English that is not
  forced".
- **UI — The Column picker in a rule's conditions shows the whole column name.** A long column name
  wraps onto a second line in the picker, and the Track box beside it shows No Track whole.
- **Tasks — A step that left part of its work undone is marked as a step with errors.** When a step
  could not do all of its work, such as reading one account of a server, it shows the mark of a step
  with errors rather than a green check.
- **Connections — A message about a permission names the connection and the page.** A message that
  needs a permission says, for example, to open Lab Sonarr on the Connections page of Settings and
  turn on Allow Changing File Qualities under Sonarr Permissions.
- **Connections — A file task asks Sonarr, Radarr, or Lidarr again once it answers.** A task that
  met a media manager that did not answer asks it again once it answers, and its closing message
  names only the titles the manager was not told about.
- **Diagnostics — The idle release's debug line says what its figure counts.** The debug line about
  the idle memory release says how many workers released their caches and that they restart to give
  memory back to the system.
- **Deploy — A silent Windows install from an SSH session or a remote management tool finds its
  account.** A silent install from an SSH session or a remote management tool sets Tabularr up for
  the person signed in at the screen and needs no extra option.
- **Processing — Sync to Audio no longer takes out a line that runs over a join.** A long line that
  runs past the join of two parts moves with its part, rather than being taken out.
- **UI — The alerts of New Subtitles line up.** The chips and buttons of the Alerts column are one
  height and line up when the column wraps.
- **Tasks — Read Audio for Subtitle Checks no longer floods the Task Dashboard.** When checks still
  wait, the next run waits a minute, and longer each time, so the Task Dashboard no longer fills
  with rows that found nothing to do.
- **Connections — A request held for an unavailable Bazarr says so.** Delete and Blacklist while
  Bazarr is unavailable says the request was not sent and since when Bazarr has been unavailable.
- **UI — An Auto Tagging rule's preview gives no reason for unknown titles when none is unknown.**
  The preview no longer gives a reason for unknown titles beside a count of 0 unknown.
- **UI — Send to Connections lists a starter rule's new tag.** After Start From picks a starter
  whose tag does not exist yet, such as 4K, the dialog lists that tag with each connection, and Save
  Rule makes the tag and sends it where you checked.
- **Tasks — A message about connections left out says what happened before their times.** A message
  about connections that were left out says what happened first and their times last.
- **Tasks — Lock Titles and Summaries in Media Servers counts series and movies, and says what
  happened to those it left.** The closing line counts series and movies, such as "4 of 961 series
  and movies failed and 957 were not locked", and a series on a server that did not answer is left
  with that reason rather than counted as failed.
- **Tasks — A step that failed says failed, never nothing to do.** A step whose work was not done
  says failed with a red mark, rather than nothing to do.
- **Tasks — A system task that completed with errors has no bar the color of success.** A system
  task that completed with errors draws its bar in the color of Completed with errors.
- **Tasks — A library scan whose connection stopped answering partway no longer says nothing was
  read from it.** The line says that a later scan reads what this scan could not, rather than that
  nothing was read.
- **Tasks — Show Custom Format Score and Find Upgradable Format Score write one warning for each
  connection.** When Sonarr or Radarr leaves titles unread, the run writes one row on the Events
  page for each connection, saying how many titles and why.
- **UI — The Events page shows each warning and error as whole sentences.** A warning the log writes
  on two lines, or with its cause after it, reads as whole sentences on the Events page.
- **Processing — Rename from MediaInfo says which quality a file name keeps and which one Sonarr or
  Radarr holds.** The line under a file whose quality stays names the connection and says to open it
  on the Connections page of Settings, and it names the quality the connection holds.
- **UI — A dialog about one title keeps one header whether its pictures load or not.** A dialog
  about one title always draws the poster's frame in its header, so the header no longer shrinks
  when a poster does not load.
- **Settings — The On This Page list follows the scroll into the next section.** The On This Page
  list marks the section you have scrolled into as soon as the one above it has left the screen.
- **Diagnostics — A web worker that restarts after the idle memory release writes no "Tabularr
  started" row.** The Events page writes one Tabularr started row for each start, rather than one
  after every idle period.
- **Tasks — A script task whose #[ReadsConnections] mark cannot be read is refused when it loads.**
  A script task with a mark that cannot be read is refused when it loads, rather than failing after
  it changed its files.
- **Connections — A library scan and Get Latest name each connection they could not read.** These
  runs open their message with one sentence that names each connection that did not answer, and why,
  and end Completed with errors. A connection that did not answer is asked nothing more in the same
  scan.
- **Tasks — Set Episode Order in Media Servers and Lock Titles and Summaries in Media Servers name
  the server and why.** The dialog and both tasks name the connection, such as "Lab Jellyfin did not
  answer at 192.168.1.20:8096", and ask nothing of a server known to be unavailable.
- **Tasks — A run over files asks a media manager that did not answer nothing more.** Every task
  that tells Sonarr, Radarr, or Lidarr about its files stops asking a manager once it did not
  answer, and names it once, with why, at the start of its message.
- **Connections — The media manager webhook setup, the cover read, the Plex metadata provider setup,
  and the scan's root folder read write one line in Events for a failed request.** Each of these
  writes one line that names the connection, the request, and why.
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name the connection on
  each row.** A row says, for example, "The watch history was not saved, because Lab Jellyfin did
  not answer."
- **Tasks — Rename from MediaInfo's dry run names the connection that keeps a file's quality.** The
  heading of a file whose quality stays names the connection, such as "The name keeps the quality
  Lab Sonarr holds".
- **UI — A subtitle whose check against the audio found nothing sure loses the green check.** A row
  whose check came back No sync found or a similar answer no longer shows the green check, because
  the check confirmed nothing.
- **Processing — A check against the audio you ask for is never dropped.** A check against the audio
  that you ask for is never dropped, and an answer is always kept for the right audio track.
- **Processing — A video replaced while its audio is read keeps no speech profile.** The read checks
  the file again when FFmpeg ends, and the next library scan reads the new file first.
- **Performance — The read of the audio never runs FFmpeg above Tabularr itself.** FFmpeg now always
  runs at Tabularr's own priority or lower.
- **Processing — A part's speed change also changes how long each VobSub picture shows.** Syncing a
  VobSub subtitle in parts changes how long each picture shows, so a picture of a stretched part no
  longer leaves the screen too early.
- **UI — The line after Delete and Blacklist or Ask Bazarr to Sync says what happened.** The line
  names the connection while Tabularr asks, and says how the requests ended once they have.
- **Processing — Sync Subtitles from Bazarr to the Audio syncs the subtitle Bazarr just wrote.** The
  sync now runs on the file Bazarr just wrote, where it put the file off as recently changed and
  never ran.
- **UI — Spoken Lines in Sync to Audio says over the whole video when the cues run past its end.**
  For a subtitle of a longer cut, Spoken Lines says that its lines run over the whole video, where
  it showed a share above 100%.
- **UI — An Audio Sync alert stands beside the timing alerts, and May be forced says the few lines
  once.** The Audio Sync alert comes after the timing alerts, as the Alerts filter lists them, and a
  subtitle that may be forced no longer shows a second alert about its few lines.
- **UI — The toast of a subtitle manager that did not answer says only what a person reads.** The
  toast says only what a person needs, and the request Tabularr sent stays in the warning on the
  Events page.
- **Processing — Delete and Blacklist sees that Bazarr deleted a subtitle on a network mount.**
  Tabularr now opens the file to check that Bazarr deleted it, because a network mount can answer
  from its cache, which made New Subtitles say the file was not deleted.
- **UI — The line of a row that waits for Bazarr names the connection and ends with the line above
  the list.** The line names the Bazarr connection and ends when the line above the list says the
  request has ended.
- **UI — A full subtitle beside one that may be forced is not compared with it.** A full subtitle
  compares its timing with a subtitle that may be forced only when the two line up, so it no longer
  shows Too few lines beside the green check.
- **UI — A row that waits for its subtitle manager's history keeps its check against the audio.**
  The row keeps its alert and the green check while it waits for the history.
- **UI — Each part's Best Place in Sync to Audio says what it is compared with.** Each part's Best
  Place reads, for example, "3.6 times as good as the next best place".
- **UI — The Video switch and The Video Shows in Sync to Audio always show the chosen item.** After
  you change the audio track or the speeds, both switches keep showing your choice while the check
  answers.
- **UI — Going back to Changes to and from 25 fps in Sync to Audio checks those speeds.** Choosing
  the 25 fps speeds again after a check of No Change Only runs a check of those speeds.
- **Processing — The subtitle sync to the audio keeps an episode's opening where it is.** The first
  minute of an episode is no longer moved to a later stretch of dense dialogue by chance.
- **UI — Set Episode Order counts a file two Plex libraries hold once.** A file that two Plex
  libraries hold is counted once, and libraries that hold files of their own say which library each
  count covers.
- **UI — A segmented control changes its chosen item at once.** A segmented control shows its new
  choice at once, without a fade between the two colors.
- **UI — Custom Color stands apart from the swatches above it in every title tag dialog.** The
  Custom Color button stands apart from the swatches above it in every title tag dialog.
- **UI — The Icon library tab leaves no blank cells.** A cell shows once its icon has loaded, and an
  icon that cannot be fetched gets no cell.
- **UI — Set Episode Order says which episode list a Jellyfin or Emby order lacks, and what to do.**
  The dialog names the TMDB or TVDB order that Tabularr has no list of, and says to turn that
  provider on or choose another order.
- **UI — Metadata Matches names the provider to turn on.** The links under Compare Providers and
  Title Matching say which provider to turn on, such as "Turn on TMDB".
- **UI — The Filter Preset Builder's column box ends a shortened source in an ellipsis in Firefox.**
  Firefox shows a shortened source such as File with an ellipsis, rather than clipping it into the
  column's name.
- **Settings — An idle web worker gives its memory back to the system.** When Tabularr has been idle
  for the time set in Idle Timeout, each web worker restarts and gives nearly all of its extra
  memory back to the system. A page that loads during the restart is still answered.
- **UI — The result of a task the page waited on shows in the corner, not beside the last button
  pressed.** The result of such a task, such as a restore from the trash or Set Episode Order, shows
  in the corner of the window rather than over the last button pressed.
- **UI — The websites write the version as the release is named, such as 0.1.0-beta.** The home
  page, the download page, and the changelog write the version as the release is named, such as
  0.1.0-beta, as the preset website does.
- **UI — Edit Tracks names every regional language and writes its tag the same way everywhere.** The
  language picker, a track's Language field, and the Select bar name each regional tag, such as
  en-US English (United States), and write it the same way.
- **Library — The refusals for a Media Type, a media_type in config.json, and a title folder
  exception name their path as Show Paths As says.** With Show Paths As set to Client Paths, these
  refusals name the path as your computer does.
- **UI — Edit Tracks shows every Info chip whole in windows from about 1140 to 1400 pixels wide.**
  In a window from about 1140 to 1400 pixels wide, each track takes two lines, so the chips of a 4K
  Dolby Vision video show whole.
- **Library — The Add Library Path dialog names every path as Show Paths As says.** With Show Paths
  As set to Client Paths, every line of the dialog names a path as your computer does.
- **Library — The messages about a library path listed twice, a media server bound to a path, and a
  path that overlaps a work folder name their paths as Show Paths As says.** With Show Paths As set
  to Client Paths, these messages name each path as your computer does.
- **Internal — The title of the GitHub release writes the version as the release is named.** The
  title of a GitHub release writes the version as the release is named, such as Tabularr 0.2.0-beta.
- **UI — A media server's cell on an Episode Matching card says what Set Episode Order read.** After
  Set Episode Order reads a series, the server's cell counts from that read, such as All correct or
  3 wrong, rather than saying Not read yet until the next sync.
- **UI — Set Episode Order keeps a line for each series in its stored log.** The log of a run has a
  line for each series, and its warnings name a series by its title.
- **UI — Order Now names the order a media server shows.** Order Now shows the order's name rather
  than an internal key.
- **UI — The message after Set in Plex names both Matches areas.** The message names the page of
  Media Server Matching where the series is listed, as it names the page of Episode Matching.
- **UI — The CSV files of Media Server Matching and Episode Matching are written the same way.** The
  CSV files of both areas write their columns, dates, and file names the same way.
- **Tasks — Finish Media Server Reads makes one task history row for each run.** While media servers
  have not shown a series in its new order yet, the task waits in one run, rather than adding a row
  every minute.
- **Processing — A waiting subtitle whose video changes is read again.** A waiting New Subtitles row
  whose video changed is checked again against the new video.
- **Docs — The guide to episode names says where a media server's wrong episodes are listed, and
  that Plex still lists TVDB's orders.** The guide says that Media Server Matching lists the series
  a media server shows wrong, and that Plex still lists TVDB's orders, which get no new data in
  Plex.
- **UI — A Delete and Blacklist that Bazarr refuses says Bazarr's answer in plain words.** The toast
  says, for example, that Bazarr cannot find the subtitle file or is not allowed to change it. The
  log keeps Bazarr's full answer.
- **UI — Set Order no longer moves the Episode Matching page.** After you set an order in a media
  server, the page stays where it was when the dialog closes.
- **Connections — Undo writes back the .plexmatch hints that Set in Plex emptied.** Undo writes back
  the .plexmatch hints that Set in Plex emptied and has Plex scan the folder, so the files they
  fixed show as the right episode again.
- **UI — A card drawn again above the screen no longer moves the card you are reading.** A card
  above the screen that is drawn again taller or shorter no longer moves the cards you are reading.
- **UI — A card of Media Server: No Match says when its series moved.** After Set in Plex, Jellyfin,
  or Emby, a card says when its series now belongs in the other half, or when it leaves the page at
  the next load.
- **UI — The counts of Episode Matching and Media Server Matching follow every change.** The counts
  in the heading and in the switch between the halves change after a Set Order, a sync, or a Hide in
  another tab.
- **UI — The icon of an app under a season table opens the series in that app.** When the order an
  app uses has no row in the table, the app's icon under the table opens the series in that app.
- **Processing — Restyle Punctuation and Capitals adds no bracket where a brace stands in for one.**
  With Repair Text Errors off, a cue such as "- {Heyman] Speed." no longer gains an extra bracket at
  its start.
- **UI — New Subtitles keeps a subtitle's language whole in a narrow window.** In a narrow window,
  the row cuts a long file name and writes the subtitle's language in full.
- **Processing — A line Keep Every Line places shows with at most one other line.** A kept line of a
  scene the video lacks starts when the line before it ends, so no more than two lines show at once.
- **UI — Sync to Audio shows each line's own new times when parts cross.** When parts cross, each
  row shows the new times of its own line.
- **UI — Delete and Blacklist on New Subtitles answers at once when Bazarr is slow.** The row says
  at once that it waits for Bazarr, so the page no longer looks idle and the button cannot be
  pressed twice.
- **UI — A Fix row whose styling changed shows what changed.** When a fix removes a bold, underline,
  or font tag, the row shows both sides with their tags, so you can see what changed.
- **UI — Move to Trash on New Subtitles takes the trashed rows off the page at once.** The trashed
  rows leave the list at once and the selection clears, and a file that could not be moved comes
  back when the run ends.
- **UI — Fix in Edit Subtitles shows text between angle brackets that a player shows.** Before and
  After hide only the styling tags a player hides, so text such as "Is 5 < 6 and 7 > 3 true?" shows
  whole.
- **Processing — Fix keeps every word when it repairs a brace or a tag.** A stray brace becomes the
  bracket it stands in for, or is removed with its words kept, so no line loses its words to a
  repair.
- **Processing — Restyle Punctuation and Capitals keeps a line that repeats.** A cue such as "No!"
  repeated on three lines keeps all three, where it kept only one.
- **UI — The Flags button of Label stands on the line of the other controls.** The Flags button
  stands on the same line as the Language box, the Role buttons, and the File name box.
- **Processing — A line taken out in Sync to Audio stays out while Keep Every Line is on.** Retime
  Subtitle Files and Retime Embedded Subtitles leave out every line you took out, as the step shows.
- **Processing — Sync to Audio writes the kept lines in the order they start.** With Keep Every Line
  on, a synced subtitle lists every line by the time it starts, so a player shows them in order.
- **UI — The video in Sync to Audio plays the audio track the check listened to.** The player starts
  on the audio track the check listened to, and a track you pick in the player stays.
- **UI — The strip of Sync to Audio draws speech only for the audio track the check listened to.**
  The Speech row shows the speech of the track the check compared, and it is left out when Tabularr
  holds no speech for that track.
- **UI — Metadata Matches keeps its place after an action draws cards again.** After Set Episode
  Order, Hide, Confirm, or a live update, the card you acted on stands where it stood, or the card
  that took its place does, where the page scrolled to the top.
- **UI — The Tracks Preset Builder's Result shows what Apply writes for a language cleared by hand
  in Edit Tracks.** When you cleared a language by hand, the Result shows the track's own language,
  as Apply keeps it.
- **UI — The Tracks Preset Builder's Result shows the hand edits of a file the preset skips.** A
  file that a hand edit brings back into the run shows its hand edits in the Result.
- **UI — The Tracks Preset Builder opens from Edit Tracks when many files hold a hand edit.** The
  builder opens even when a few hundred files hold a track order moved by hand.
- **Tasks — Find Tracks Longer Than Video skips a file in which no compared track has a duration.**
  A file in which no compared track has a duration is skipped with "No track to compare has a
  duration", and the tracks it could not check are named.
- **UI — A library path chosen with Add Anyway whose save is refused for another reason says that
  reason beside Save.** When a path chosen with Add Anyway is refused for another reason, the line
  beside Save says why.
- **UI — Closing a dialog whose row is gone puts the focus on the next row.** When the row that
  opened a dialog is gone by the time the dialog closes, the focus goes to the next row.
- **Tasks — A rescan held past the 12-hour limit waits as one run while the media manager does not
  take it.** While Sonarr or Radarr does not answer, the run goes back to Queued and says which
  manager did not answer, rather than adding a row every 30 minutes. It sends the rescan once the
  manager answers again.
- **Library — Renamed files no longer count twice while a media server lists their old file names.**
  After Rename in Sonarr and before the server scanned again, an Episode Matching cell counted each
  renamed file both as missing and as not known. Each file now counts once, and the dialog lists a
  file the server holds at a path no longer on disk as Not on disk, with Scan the library in the
  server as the fix.
- **UI — A tooltip closes when a live update changes what it describes.** A tooltip open over an
  Episode Matching cell went on showing the old words after the cell changed in place. It now
  closes, and the next hover shows the new words.
- **Processing — Every check against the audio kept from before an update is checked again.** A
  subtitle checked before Tabularr's latest rules for the check could keep a green check that the
  rules now read otherwise. The update checks each kept subtitle again, from the audio Tabularr
  already read where it kept it, and its New Subtitles row waits for that check.
- **Processing — Keep Every Line keeps a line Sync to Audio moves before the start of the video.** A
  sync that moved a subtitle earlier took out each line that would end before the video starts,
  though Keep Every Line says the sync takes out no line. Such a line is now kept at the start of
  the video for its own length.
- **Library — A library scan leaves a person's file in a `.tmp` folder.** A scan could delete a
  day-old file in a folder named `.tmp` when its file name looked like an unfinished output of
  Tabularr's, even when Tabularr had not written it. A scan now deletes only Tabularr's own
  unfinished outputs there and leaves every other file where it is.
- **Processing — Sync to Audio and New Subtitles check a subtitle whose every line shares time with
  another.** A subtitle in two languages, one that keeps each original line as a comment, or one
  with a credit on screen over the whole video was refused as having no spoken lines. Such a
  subtitle is now checked and synced by its lines.
- **Diagnostics — Two faults with the same cause keep a row each on the Events page.** When several
  files failed for one cause, each file's row took the place of the one before it, so the Events
  page kept only the last file's fault. Each fault now keeps its own row, and a fault that several
  parts of Tabularr report in turn shows as one row that says all of it.
- **UI — A media server still applying a new episode order shows no count until it is done.** After
  Set Episode Order changes an order, the server's cell on an Episode Matching card shows a spinning
  icon and Updating until a read finds the server done, and then shows its counts by itself.
  Tabularr reads the series again 5, 15, 30, and 60 seconds after the change, and 5 and 15 minutes
  after it while the server still moves files, and an open Episode Matching page draws the card
  again after each read. A server that stops answering, or files the server never moves, such as
  files it has not scanned since a rename, no longer keep the cell saying Updating, and a second Set
  Episode Order starts at once.
- **UI — A media server's panel on an Episode Matching card says Set where the order is set but not
  every file is right.** Such a panel showed only its sentence. It now has a Set chip, and Done
  still means that every file is right.
- **UI — An Episode Matching card says only what it checked about Plex and the next episode.** The
  Set in Plex panel no longer warns that Plex would show fewer files right, which it took from
  Tabularr's own count rather than from Plex's list. The warning about the next episode names only
  the media servers that show the series in Tabularr's order.
- **Connections — A file Sonarr renamed or moved stays a file Sonarr manages.** Get Latest from
  Media Managers counted a file Sonarr renamed or moved since the last library scan as one Sonarr no
  longer lists, so until the next scan it was matched by its old file name. Such a file now stays on
  the episode Sonarr has it on, also when Sonarr moved a whole series to another folder.
- **Connections — A file Sonarr no longer lists counts as one Sonarr does not manage.** Tabularr
  kept treating a file Sonarr had dropped, while the file stayed on disk, as one Sonarr manages, so
  Choose Episodes could not offer it. Get Latest from Media Managers now forgets such a file once it
  has read the whole series from Sonarr, and changes nothing for a series it could not read
  completely.
- **Performance — An Episode Matching card of a long series opens at once.** The card of a long
  series took seconds to open, and longer for each library and media server that showed it. It now
  reads the series' episodes once and opens in a fraction of a second.
- **Processing — Sync to Audio moves every subtitle New Subtitles shows early or late, and keeps the
  signs with their lines.** Sync to Audio now checks a subtitle the way New Subtitles does, so a row
  that says its lines are early or late leads to a sync that moves them. A sign or a song moves with
  the line nearest it in time, and lines less than a quarter of a second early stay as they are.
- **Tasks — A canceled or stopped run no longer leaves its unfinished output beside the file.** A
  run canceled or stopped while it remuxed a file left a half-written copy as large as the file in
  the hidden `.tmp` folder beside it for a day. Tabularr now removes it when the run is canceled,
  when it finds a run whose worker is gone, and when it starts, and it removes only the files it
  wrote.
- **Tasks — A run that may not write its files says why.** A run that skipped every file because
  Tabularr could not write to them said only that library access is read only. The run and its row
  on the Events page now give the reason, such as a library folder Tabularr cannot write to, a
  library set to read only, or the Library Access setting.
- **UI — The dialog of the files a media server shows wrong reads the server again after a rename.**
  After Rename in Sonarr, or a sync that finds a series' files at new paths, Tabularr kept what it
  had read of the series under the old file names, so the dialog matched no file and the card could
  call every file missing. Tabularr now forgets that read.
- **Library — A scan sizes its progress by each metadata provider's fetches.** A scan counts the
  titles each metadata provider will fetch before that provider's pass, so the progress bar shows
  how long the pass takes, also on a library that still owes thousands of titles. A scan that takes
  up the merge of an interrupted scan sizes its memory by the files in the library.
- **Settings — Status offers Keep and Remove for a held removal whose record lost its file total.**
  When Tabularr stopped while it wrote down a removal the Bulk Delete Guard holds, Status offered
  only Open Events, so the libraries stayed on hold. Status now shows the hold with Keep Held
  Libraries and Remove Held Libraries, and either one ends it.
- **Settings — The Connections page says when it could not read the library paths.** The Bound To
  column said Not bound for every connection when the library paths could not be read. It now says
  Could not read, with why in its tooltip.
- **Tasks — A media server sync names a missing API key.** A Plex, Jellyfin, or Emby connection
  saved without its API key, or still holding the replace-me placeholder of an older config.json,
  made Get Latest say that the server could not be read completely. The sync now asks the server
  nothing and says that the connection has no API key, which you add on the Settings → Connections
  page.
- **Processing — The audio check no longer finds a subtitle half a second off in sync.** The check
  against the audio called a subtitle in sync when it was up to half a second early or late, and a
  sign or a song beside the dialogue could sway it. It now judges a subtitle by the lines that show
  alone and calls it in sync only within a quarter of a second of the speech.
- **Processing — Fix no longer fails on a cue that starts with a line break code.** A cue that
  started with a line break code before a styling code stopped Wrap Long Lines, and the whole
  subtitle was left unfixed. Fix now takes the spaces beside the line break code with it.
- **Processing — Fix closes a styling code after every shape of its values.** Fix could show a
  styling code as words on screen, such as one cut by a wrap or by the end of the subtitle, one
  whose tag nothing closes, or one whose values it spaced out. It now closes each tag after its
  codes and leaves a code's values as they are, so a player hides every code again.
- **Processing — Fix and Clean Subtitle Files keep a number below one cue's text.** Both removed a
  last row holding only a number close to the cue's own, so a count or a score on screen went. They
  now remove such numbers only when most cues of the subtitle carry one, as a broken subtitle that
  repeats each cue's number does.
- **Processing — Fix keeps the words after a font tag that has no color.** With Restyle Text or
  Restyle Punctuation and Capitals on, a font tag without a color, a half-written tag, or a
  formatting tag that nothing closes could make Fix hide the words after it, or a number after an
  ellipsis. Fix now removes only the tag itself and leaves every word where a player shows it.
- **Library — A file whose episode title and air date prove its episode stays matched when TVDB
  lists the series in a random order.** TVDB marks a few series as listed in a random order, and
  Tabularr then sent every file of such a series to review. Now only a file that nothing but its
  episode number matches waits for you, and the card says that TVDB lists the series in a random
  order only while such a file waits.
- **Processing — Fix keeps two words apart when only a styling code or a tag stands between them.**
  With Restyle Punctuation and Capitals on, Fix could join two words when only a code, a tag, a
  stray brace, or an empty pair of brackets stood between them, and it joined a number written with
  a leading dot, such as .45, to the word before it. Fix now keeps the space a player shows between
  them.
- **Processing — Fix IsStreamable no longer logs an error for every file it fixes.** Each file it
  made streamable added an error to the task log and a row to the Events page, although the file was
  fixed. It now logs no error.
- **UI — A New Subtitles row shows a speed change that its checks agree on once.** A row whose
  checks all found the same speed change showed its label once for each check. It now shows one
  label, whose tooltip names each check that found it, and the strip of Edit Subtitles shows the
  same.
- **Processing — New Subtitles compares a subtitle only with one that the audio found in sync.** Two
  subtitles off by the same amount lined up with each other, so the timing comparison could call a
  new subtitle right or offer a Basic Sync that copied the other's error. Another subtitle is now
  used for the comparison only once the check against the audio found it in sync, and the video is
  read for its tracks only then.
- **Processing — Keep Company Credits keeps the credits of Scripps Networks and Closed Captioning
  Services, Inc.** Clean Subtitle Files with its default options removed their captioning credits as
  ads.
- **UI — The heading row of Run Task's folder step looks like a heading.** In the tasks that run on
  library folders, the row that names Folder and Library was as tall as a folder row, and its
  select-all box looked turned off although it worked. The row is now a heading's height, and its
  box looks as it works.
- **UI — The Width box of the column builder writes every width one way.** Every width now reads
  like 80 px, where a width from the list and a typed width were written differently.
- **UI — The media panel opens on an older SQLite.** On an older SQLite, such as the one Ubuntu
  24.04 ships, the media panel failed to open, and a filter on a person, the Actors column's folder
  value, and folder values under such a filter could fail. Each now works there, and the runtimes
  Tabularr ships run a current SQLite.
- **UI — An Episode Matching card's panels no longer repeat the note above them.** Where the note
  says that files of an order wait for you, the panels of that order no longer say it again.
- **UI — Set Episode Order counts a file right only where the server shows the episode ID Tabularr
  matched.** Its dialog and the Set panels counted a file right by its episode number or title
  alone. Such a file now counts as not known, as on the server's cell, and the dialog says in one
  sentence why Tabularr cannot check it.
- **UI — The Set panel of an Episode Matching card says why Set Episode Order refused an order.**
  Where Set Episode Order refused an order, such as because Plex now matches the series to another
  show, the panel said that Tabularr could not read the list. It now says why the order is not set,
  and it counts from the Set dialog's read as soon as the dialog has it.
- **UI — Each panel of an Episode Matching card says what Tabularr cannot tell yet.** Panels that
  held only a Not known badge now say what Tabularr cannot tell about the clicked order. The Files
  on Disk panel asks you to set the order in a media server too only where that server's own panel
  offers it.
- **Processing — Set Episode Order works again on a series Plex gives a new ID of the same show.**
  When Plex gave a series a new ID with another year, Tabularr refused it as matched to another
  show. A sync of Plex now takes the new ID where its list holds the series' episodes, so the order
  can be set and undone again.
- **Docs — The manual says that a match Sonarr's episode title or air date confirms counts as
  known.** The help for a media server's All correct cell and the Set Episode Order in Media Servers
  page say that Tabularr knows a file's episode when Sonarr's episode title or air date agrees with
  TMDB's or TVDB's.
- **UI — The overview counts every episode your media servers show wrong.** The Media Server
  Matching card of the overview now counts the files you hid and the files a server shows as no
  episode, and says so, rather than call the rest right.
- **UI — Every server cell of an Episode Matching card's season table lines up as its column.** A
  count that opens a dialog stood at the left of its cell while the column's other cells stood at
  the right. It now stands at the right as well.
- **UI — The Files on Disk panel offers Rename Files to Episode Order only where the task would
  rename.** Where the task would leave every file as it is, such as when two files would take the
  same episode number, the panel offered the rename and the run renamed nothing. The panel now says
  Not possible with the reason, and otherwise counts the files the task renames.
- **Connections — Will Show names an episode that only another order of a provider lists.** Such an
  episode showed only its number in Set Episode Order. Tabularr now keeps its title with the order
  the next time it fetches the order.
- **Connections — Set Episode Order names the provider whose order it could not fetch.** Where
  Tabularr does not know whether a Jellyfin or Emby server reads a series from TMDB or TVDB, the
  note now says so and names the provider that did not answer.
- **UI — An Episode Matching card is fetched once after Set Order.** The tab that started Set
  Episode Order drew the card of each series two or three times when the run ended, and now draws it
  once.
- **Diagnostics — Settings → Status says No problems detected only when every check answered.** A
  check that could not read what it looks at, such as missing library folders, the Trash folder's
  size, or the record of failed tasks, now shows a gray Not checked row that says what Tabularr
  could not check, where the page said No problems detected. The top bar keeps a gray badge for such
  a row, and the Storage section says when the Trash size could not be read.
- **Tasks — A subtitle the audio could not line up is counted as blocked.** Retime Subtitle Files
  and Retime Embedded Subtitles, with the Sync Method Against the Audio, counted a subtitle the
  audio did not line up as a skipped file that needed nothing. The task monitor now lists it under
  Blocked, and so do Check Actual Subtitle Language for a file it could not judge and Find Tracks
  Longer Than Video for a track with no duration.
- **Library — Libraries stay on hold when the Bulk Delete Guard's record does not read.** A hold
  whose record Tabularr could not read, or that was only partly written, counted as no hold, so a
  scan could go on to remove what the guard held back. The libraries now stay on hold, and Settings
  → Status shows the guard as Not checked.
- **Tasks — No task acts on a value a fast MediaInfo read can get wrong.** A File Filter that a fast
  read could pass or fail, such as one on DTS-HD Master Audio that a fast read stores as DTS, now
  makes the file wait for its Detailed MediaInfo, and the run lists it as waiting. Remove Audio
  Tracks, Extract Audio, and Edit Tracks wait for it as well where they choose a track by its codec
  or its role, and Retry Deferred then edits the file from its Detailed MediaInfo.
- **Tasks — Settings says a media tool an antivirus removed is not available.** After an antivirus
  emptied or deleted a program that Install External Tools installed, Settings → Media Tools still
  said the tool was ready, and Settings → Status listed no problem. Both now say the tool is not
  available as soon as its program is gone or empty, Tabularr no longer runs such a program, and
  Install External Tools puts it back. For a program installed with the system's packages, Media
  Tools gives the command that installs it again.
- **Connections — Library paths that cannot be read are never taken for no library path.** When the
  library paths linked to the media managers or media servers did not read, Tabularr kept the empty
  answer, and a media server sync went on as if no path named the server. The next read now asks
  again, the sync reads nothing from that server and says why, and Settings → Status shows the check
  as Not checked.
- **UI — A cut Media Table cell always ends with an ellipsis.** Where a column's edge fell on the
  divider between two values or on a space, the cell showed no ellipsis and read as whole. It now
  ends with an ellipsis wherever it is cut.
- **UI — The keyboard focus stays on its button when a New Subtitles row is drawn again.** When a
  live update or a row's own button drew a row again, the focus fell to the top of the page. It now
  stays on the same button, and when a row leaves the list, it moves to the same button of the next
  row. A row drawn again later no longer takes the focus back from where you moved it.
- **Connections — Set Episode Order in Media Servers leaves a series whose server item now belongs
  to another show.** When a series in Plex, Jellyfin, or Emby was matched to another show after
  Tabularr last read the server, the task set the order on that other show. It now sets nothing on
  such an item and says that the server matches the series to another show, naming the connection.
  Where Plex's list of the order holds none of the series' episodes, Set Episode Order stops and
  says so, while a list that holds only some seasons is still set.
- **Connections — A media manager sync releases titles only on a complete answer.** The one title of
  a Sonarr, Radarr, or Lidarr connection that holds one title is now released when the manager no
  longer lists it, and an answer that failed in part releases no title.
- **Processing — A subtitle that waits is read again when a Tabularr task cuts its video.** When a
  task such as Split Multi-Episode Files or Join Video Parts rewrites a video, a subtitle of it
  still waiting on the New Subtitles page has its alerts read again against the new video, as when
  the video is replaced from outside Tabularr.
- **UI — An Auto or Fit Content column widens when a live update changes a row.** With Auto-expand
  Columns on, a row that a live update replaces widens its columns as newly loaded rows do, so a
  file that gained subtitle tracks shows its new formats.
- **UI — Set Episode Order no longer warns about episodes Jellyfin or Emby shows right.** An episode
  that Jellyfin holds with only an IMDb ID, or that Emby holds with no ID, now counts as the episode
  the order lists when its ID, title, or air date agrees. The warning after the change names only
  the files the server shows otherwise.
- **UI — A media server's cell on an Episode Matching card says All correct only when it is.** The
  cell now counts the files the server shows as no episode, or that Tabularr cannot tell, as N
  wrong, N missing, or N not known, and the server's panel reads the same count. A file counts as
  not known where its match waits for you, where Tabularr knows it only by the number in its file
  name, where the server shows another episode ID than the one Tabularr matched, or where the server
  holds no episode IDs for the series at all.
- **UI — Write .plexmatch Files says plainly why it wrote no file.** Where each line would give a
  file an episode number another file already has, the card's tooltip and the task's row say that no
  .plexmatch file was written for that reason.
- **Tasks — A queued run says when it starts in the app's time format.** The card of a queued run
  says when it starts the way its log line does, such as Starts at 9:01 PM.
- **UI — A name with no spaces stays inside its Episode Matching card.** A long name with no spaces,
  such as the file name of a file without an episode number, ran under the buttons beside it and
  past the card. It now breaks at the card's edge.

### Security

- **Desktop — The desktop window is built with serde_json 1.0.157 and serde 1.0.230.** serde_json
  1.0.157 fixes three advisories against the version before it, and serde 1.0.230 replaces a version
  its authors withdrew, so the crate audit of composer security names neither.

## [0.1.0-beta] - 2026-12-03

The first public release, and a beta. 0.0.1 was everything before GitHub.

### Added

- **UI — The Media Table shows every file of your libraries with the columns you choose.** Flat
  View lists every file, Folder View and Tree View follow your folders, and Posters View shows a card
  with its poster for each movie, series, and album. A click on a row opens the detail panel, with the
  file's tracks and what each connected service says about its title. There are more than 800 columns
  to choose from, and a click on a column's header sorts the table by it.
- **UI — Filters find files by anything in them.** A filter tests the file, its audio, video, and
  subtitle tracks, and what every connected service knows about its title. Save one as a preset, or
  apply it for the moment.
- **UI — Styles mark a value with a color, an icon, or a bar.** A lossless track or a missing
  subtitle stands out as you scroll. A style draws a number as a bar, stars, or a meter, or colors it
  on a scale of two or three colors.
- **UI — Presets start from templates and from presets.tabularr.com.** More than 270 templates come
  with Tabularr for column, filter, style, and track presets. The column, filter, and style builders
  show them as cards that look like the preset itself, and Online in the same list shows the presets
  on presets.tabularr.com. Each preset exports to a file that another Tabularr imports.
- **UI — New Subtitles lists every subtitle that nobody has checked against its video.** A subtitle
  that a scan finds, or that Bazarr downloads, waits on the New Subtitles page with what asks for a
  look, such as a subtitle that stops before its video ends or one made for another frame rate. Edit
  Subtitles plays the video beside the subtitle, compares its timing with another subtitle of the
  same video, and marks it as checked.
- **Library — Libraries are scanned, watched, and kept in step with the disk.** A scan finds what
  changed and fills in everything new. A title, a season, and an episode keep their records when a
  drive is missing or a folder is renamed, and only a purge you confirm removes them.
- **Library — Auto Tagging tags your titles by rules.** A rule tags each movie, series, or album
  whose files match it, and a new title gets its tags when the scan that found it ends. Twelve
  starter rules, such as 4K, Dual Audio, and No English Subtitles, show the titles they would tag
  before you turn them on, and a rule can send its tags to Sonarr, Radarr, and Lidarr.
- **MediaInfo — Every file's tracks are read and kept.** Codecs, languages, flags, channels, and
  bitrates come from MediaInfo and FFmpeg, and each is a column, a filter, and a task condition. A
  scan that finds many new files reads them quickly, and Read Detailed MediaInfo reads the rest of
  their details in the background afterward.
- **Connections — Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby join their data to your files.**
  Each connection is optional. The managers rescan what Tabularr moves or renames, and the media
  servers hear of the files it changed. Bazarr is a connection too, and it says where each of its
  subtitles came from.
- **Connections — TMDB and TVDB add what your own services lack.** Episode names, dates, ratings,
  plots, artwork, and cast, found by the IDs a title already has or by its name. Review Matches
  holds the titles that a search could not decide, and Metadata Choices sets a title's first source,
  its language, and its certification country.
- **Connections — Tabularr tells your media servers what your movies and series are.** Write NFO
  Files writes the values the Media Table shows into files that Plex, Jellyfin, Emby, and Kodi read,
  and it leaves a file that someone else wrote alone unless you choose to replace it. For Plex, Set
  Episode Order changes the episode order of one series or hundreds and puts back the watch history
  that the change moved, and the Tabularr Metadata Provider, which is experimental and off at first,
  gives Plex the episode names and summaries it has none of.
- **Connections — Other apps start a task by calling a trigger.** Sonarr, Radarr, Lidarr, or Bazarr
  hands over a file and the task runs on it, with the options of a preset.
- **Processing — Tasks fix, edit, and convert files.** Subtitles are cleaned, synced, converted,
  embedded, and extracted. Audio and subtitle tracks are reordered, renamed, flagged, and removed.
  Files are remuxed, renamed, moved, split, joined, and checked for damage. FFmpeg, MediaInfo, and
  MKVToolNix do the work on the files, and Tabularr browses your libraries without them.
- **Tasks — A task lists what it would change before it changes anything.** A dry run lists every
  file and why. A run can hold each new file on the Staged Files page until you accept it. Options
  save as presets, and a task runs by hand, on a schedule, from a trigger, or from the API.
- **Tasks — A script task is one PHP file of your own.** It runs like a built-in task. Script tasks
  are off until someone with access to the server turns them on.
- **Library — A new install changes no file until you allow it.** Library Access starts at Read
  Only. A file that a task replaces, or that you delete, goes to the trash, and File History
  restores an earlier version while its copy is kept.
- **Settings — A guided setup takes a new install to its first scan.** It covers sign-in, safety,
  connections, libraries, the features to turn on, and what runs by itself. The search on the
  settings pages finds every section, setting, and button, also by the words that other apps use.
- **Security — A new install answers its local network only.** A password, the networks that may
  connect, and trusted proxies are set on the Security page in Settings, and each program gets an
  API token with its own scopes.
- **Backup — Backups, settings files, and watch history.** The database is backed up on a schedule,
  downloaded from the Backups page in Settings, and restored in place. A settings file moves your
  setup to another install, with an encrypted part for its secrets. A library list names every title
  and file, to rebuild from. What people watched on Plex, Jellyfin, and Emby can be saved and put
  back, and each file is found again by the episode it holds.
- **API — A public API reads the library and runs tasks.** It is described by OpenAPI and stays a
  preview until 1.0.
- **Diagnostics — Notifications, events, and health.** Discord, ntfy, Apprise, a webhook, or a script
  hears of a failed task, a new title, or a health issue. The Status page in Settings lists what
  needs your attention, and Tabularr's guides and manual are part of it.
- **Deploy — Packages for Windows, macOS, Linux, and Docker.** An installer for Windows 10 and 11, a
  disk image for a Mac with Apple silicon, a `.deb` for Debian and Ubuntu, an `.rpm` for Fedora,
  Rocky, and openSUSE, a package for Arch Linux, and an image for amd64 and arm64. A desktop window
  comes with the Windows, macOS, and Linux packages. Each download can be checked against a signed
  list, and a packaged install checks tabularr.com once a day for a newer release.
