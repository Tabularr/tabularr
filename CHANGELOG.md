# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow the standard in
[docs/VERSIONING.md](docs/VERSIONING.md).

## [Unreleased]

### Before You Update

- **Tasks — Two subtitle tasks have new names, and a script that starts one by its handle uses the
  new one.** Convert Embedded ASS to SRT is now Convert ASS Subtitles to SRT Tracks, and Convert
  Embedded VTT to SRT is Convert VTT Subtitles to SRT Tracks. Each keeps its key, so your presets,
  schedules, triggers, and API calls that name its key need nothing. A command line or a script that
  starts one by its handle, such as `--run convert-embedded-ass-to-srt`, uses the new handle, such
  as `convert-ass-subtitles-to-srt-tracks`.
- **Tasks — Extract Audio extracts only English tracks by default.** A new run of Extract Audio
  works on English tracks, `en` and `enm`, rather than on every language. Your presets, schedules,
  and triggers of this task keep doing what they did. A script that starts it through the API
  without naming Track Languages to Extract gets English, and one that wants every language sends an
  empty list.
- **Tasks — A script task that starts FFmpeg itself names the format of its output.** The path Tabularr
  gives a script's output ends in `.tabularr-part` after the output's own extension, such as
  `.Movie.a1b2c3d4.mkv.tabularr-part`, so no media server reads the file while it waits. A script that
  runs FFmpeg or mkvmerge through `CommandRunner` needs no change. A script that starts FFmpeg in
  another way adds the format, such as `-f matroska`, because FFmpeg chooses it by the last extension.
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
  counted in `tasks.queued` of `GET /api/v1/system/summary` only once that time comes, so a Homarr,
  Dashy, or Homepage tile that shows the field no longer says a task waits all day. A run that waits
  for another run to finish is counted as before.
- **Library — Metadata Matches no longer lists moved titles.** The Title: Moved view, Keep as One
  Title, and Keep Both are gone, because a scan merges a title whose folder moved by itself. A pair
  that waited on Title: Moved is merged by the first scan after the update when its old title lost
  its files in the last 7 days and the files are at the new folder, and an older one stays two
  titles. A pair you kept apart with Keep Both is never merged.
- **Tasks — Seven tasks no longer do extra work by default.** A new run of Check Actual Subtitle
  Language copies no flagged track to the trash, Convert ASS Subtitles to SRT Tracks and Convert VTT
  Subtitles to SRT Tracks clean nothing, Fix Embedded Subtitles and Fix Subtitle Files neither clean
  nor remove advertisements, Remove Words from Track Titles leaves the title of the file itself, and
  Replace Special Characters in Filenames keeps accented letters. Your presets, schedules, and
  triggers of these tasks keep doing what they did, and so do a run waiting in the queue during the
  update and Retry or Run for Real of a run from before it. A schedule or trigger without a preset
  gets one that turns the extra work on. A settings file or a preset JSON exported before the update
  is imported the same way, while one exported after it cannot be imported by an earlier version. A
  script that starts one of these tasks through the API without naming the option gets the new
  default.
- **Processing — Saved language lists at an English default gain `enm`.** The update adds `enm`
  beside `en` to every preset, schedule, and waiting run whose language list was exactly the old
  default of a task that keeps or works on English tracks, Subtitle Languages to Clean of every task
  that cleans subtitles included, and every other list stays as it was. A subtitle file named
  `.enm.srt` and an embedded subtitle tagged `enm` now count as Middle English rather than as
  undetermined, so a Subtitle Languages to Clean list of your own that holds `und` but not `enm` no
  longer cleans them: add `enm` to such a list to keep cleaning them.

- **Connections — After the update, the tags in Tabularr decide the tags of each linked connection.**
  The update keeps every title's tags as they are. The first Sync Title Tags after it reads every
  tag linked to Plex, Jellyfin, or Emby on every title there, which takes a minute or two on a
  library of 50,000 titles, and then gives each linked connection the tags each title has here,
  unless its link only pulls: a tag the connection lacks is added there, and a tag it holds that
  the title does not have here is taken off there. On a large library this is a few dozen tags. A tag you add or remove in a
  connection reaches Tabularr only through a sync, so if you changed tags in a connection since it
  last synced, run Get Latest from Plex, Jellyfin, or Emby for a media server, and then Sync Title
  Tags, before you update.
- **Settings — config.json no longer holds your libraries and connections.** Tabularr keeps them in
  its database, and the first start after the update moves them out of config.json by itself, so
  config.json keeps only the settings of this machine, such as the database folder. After every
  change of a library or a connection, Tabularr writes a copy of them to
  `libraries-and-connections.json` in the data folder, which a new database reads when you start a
  new one or lose the old one. A change you make by hand to either file changes nothing, so make
  every change on the Settings → Libraries and Settings → Connections pages. If moving them would
  have taken more files out of the Media table than the bulk deletion guard allows, Tabularr keeps
  the libraries it had, saves config.json as it was in `config.before-one-store.json`, and says so on
  the Settings → Status page.
- **Connections — Unlinking a connection tag and deleting a rule leave the titles their tags.**
  Before the update, unlinking took off the tags the link had brought in, and deleting an Auto
  Tagging rule took off the tags it had given. Now the titles keep them, so remove the tag from
  the titles when you want it gone.

- **Processing — Split Multi-Episode Files splits files it left whole before.** It now also cuts at
  a nearly black screen and at a scene change during a silence, and such a cut can lie inside an
  episode. At Finished Output's default for this task, Always Wait, the parts wait in Staged Files as
  before. If a preset of yours, or a script that calls the API, runs this task with Install, set it
  to Wait When Unsure to check these parts before they replace the original.
- **Settings — Tabularr needs at least 1 GB of memory, and Settings, Status says so on a server with
  less.** With 512 MB of memory, a first library scan of 2,000 videos runs out of memory and fails. A
  server or container with less than 1 GB, which the pages called enough before, shows the warning
  "Less memory than Tabularr needs" after the update. Give it 1 GB, or 2 GB to be comfortable.

### Added

- **Tasks — Split Multi-Episode Files cuts each part exactly at its cut.** A part copied without
  re-encoding can only start on a keyframe, so a part used to start up to several seconds from its
  cut, inside the next episode or the end of the last. The new Exact Cuts option, on by default,
  starts each part on the frame at its cut and ends the part before on the frame before it, and
  re-encodes only the few seconds from each cut to the next keyframe, with the video's own codec,
  profile, level, pixel format, colors, and HDR10 metadata. It cuts H.264 and H.265 video, and a
  file of another codec, or with interlaced video, is cut on keyframes as before, with the reason on
  its row. The row says how many seconds each cut re-encoded. Join Video Parts' Trim at the Joins
  cuts at its marks the same way, with the same option. The first part of an MP4 whose edit list
  hides its first frames, as an MP4 cut without encoding has, starts on the first picture the file
  shows, with the seconds up to its first keyframe re-encoded and counted on the row. The split
  checks for the room it needs before it writes anything: the size of the file, and its largest part
  once more for the pieces of video it joins. Each part keeps every track's title, language, and
  flags, and the file's covers and fonts.
- **UI — Adjust Cuts, Choose Where to Cut, and Trim at the Joins say how a part starts.** Each has an
  Exact Cuts switch beside the legend that starts as the run had the option and that Apply sends, and
  a callout below that says where the part after the selected cut starts and why: exactly at the cut,
  with the seconds re-encoded said first, or on a keyframe, because a copy can only start there. Purple
  diagonal lines on the strip of the selected cut mark what is re-encoded, from the cut to the next
  keyframe with the few frames before the cut that need it, and Trim at the Joins marks only what the
  Keep boxes leave to re-encode at the mark. Where a cut has no keyframe within 15 seconds on one
  side, the run cuts the whole file on keyframes, and the callout of every cut says so and names that
  cut. With Exact Cuts off,
  a cut snaps to a keyframe, and the callout says where a snap moved it. A legend under the strips
  names each mark with a sample of it, and the preview plays with the player's own controls inside
  the video, whose seek bar follows the blue playhead.
- **Tasks — Exact Cuts keeps Dolby Vision in the seconds it re-encodes.** In a Dolby Vision profile
  8 file, whose metadata lies over an HDR10, SDR, or HLG picture, each re-encoded frame keeps the
  Dolby Vision metadata of the frame it replaces, and each part keeps the Dolby Vision record a
  player reads, which a part of such a file lost before, so the whole part played as plain HDR10.
  Every re-encoded frame was measured on files of profile 8.1, 8.2, and 8.4. A
  profile 5 file, which has no HDR10 picture beneath its metadata, a profile 7 file, whose
  enhancement layer a re-encode cannot hold, and a file with HDR10+ metadata, which FFmpeg passes
  to no encoder, are cut on keyframes, with the reason on their row.

- **UI — Set Episode Order for one series has Dry Run.** The dialog that a series' card
  under Episode Matching opens, and the one Edit Options opens again from a dry run of one series,
  has Dry Run beside Set Order, as the dialog for several series has. It compares the series with the
  order you chose, writes the result to the task's log, and changes nothing.

- **Tasks — Convert Image-Based Subtitles to SRT Files and Convert Image-Based Subtitles to SRT
  Tracks leave no image-based track behind.** Convert Image-Based Subtitles to SRT Files writes the
  SRT files as Add SRT Files from Image-Based Subtitles does, and when you accept them in Staged
  Files, it removes the image-based tracks they were read from, with the video's original in the
  trash. Reject leaves the video as it was. Convert Image-Based Subtitles to SRT Tracks puts each SRT
  track in the place of the image-based track it was read from, in the copy of the video that waits
  in Staged Files. A task named Convert leaves no original behind, and a task named Add keeps it.

- **Tasks — Run Task labels a task that removes or replaces tracks, or removes files, in red.**
  Removes Tracks sits beside the effect of a task whose run can leave a video without some of its
  tracks, such as Remove Subtitle Tracks and Edit Tracks, Replaces Tracks beside that of a Convert
  task that puts SRT tracks or SRT files in the place of the subtitle tracks it takes out, and
  Removes Files beside that of a task whose
  run can take files out of the library with nothing in their place, such as Move to Trash, Join
  Video Parts, and Convert to MKV. Each tooltip says what happens. The Irreversible label is red now
  too.

- **Tasks — Run Task's search finds a task by words its name does not hold.** A search for OCR finds
  the tasks that read image-based subtitles, demux finds Extract Audio and Extract Subtitles, and
  hardsub finds Cover Burned-in Subtitles. The task lists of Schedules, Triggers, and Task Presets
  and the website's search find them the same way.

- **UI — Edit Options reopens the dialog that starts a dry run's task, and the Delete dialog has a
  Dry Run switch.** A dry run of Set Episode Order in Media Servers, Restore Watch History, Move to
  Trash, or Delete Title offers Edit Options in its Task Monitor, which opens the task's own dialog
  on the dry run's choices: the media server, the series and the order each was to follow, and
  Preserve Watch History; the save, its accounts, titles, and Clear Marks Not in the Save, on any
  page; or the files or titles with the Delete dialog's choices. Nothing runs until you press the
  dialog's button. The Delete dialog's new Dry Run switch, off by default, lists what would go to
  the trash and moves nothing, and opens the dry run's Task Monitor.

- **Library — A file named by its air date finds its episode in a series Sonarr doesn't manage.** A
  daily series' file such as `Show - 2024-03-06 - Title.mkv` goes on the episode that TVDB or TMDB lists
  on that date, in the episode order Tabularr numbers the series by, so it gets that episode's title and
  air date and Rename from Template names it like any other file. When two or more episodes aired on that
  date and the episode title after the date doesn't tell which, Tabularr is not sure which episode the
  file holds, so its match is marked Review, and you choose its episode in Choose Episodes. Files already in your library go on their episodes in the
  background after the update, while Rebuild Episode Matches runs.
- **UI — Four columns say what a file holds, and find files by it.** They are in Calc: File,
  and each is a filter, a sort, and a column of a style too. Episodes in File counts the episodes or
  tracks one file holds, so Episodes in File > 1 finds every file that holds more than one episode,
  with the subtitles beside it. File Versions counts the versions a file has had, the current one
  included, so 1 means it was never replaced. Part Number says which part a file is when an episode
  or a movie is split into several files. Belongs to Video shows the file name of the video that a
  subtitle, an NFO file, or an image is named after. Point at one of them in the column list or at
  its header to read what it counts and when it is empty.
- **Processing — Edit Subtitles edits the subtitle tracks inside a video.** The Edit step opens an
  SRT, ASS, SSA, or WebVTT track of an MKV, MP4, M4V, or MOV video, and saving writes your cues into
  the track with the new Edit Embedded Subtitles. The track keeps its name, language, flags, and
  place, every other track, attachment, and chapter stays as it was, and the original video goes to
  the trash or stays in place while the new one waits in Staged Files, as Finished Output says. One
  save writes every track you edited in one pass, and files, tracks, and waiting copies can be saved
  together. When a save fails or is stopped, Edit shows your edits again the next time you open the
  subtitle. A subtitle with no text left is not saved, because Move to Trash is what removes one.
- **Processing — Edit Subtitles edits WebVTT and SSA subtitles.** The Edit step opens them as files
  beside a video, as tracks inside one, and where they wait in Staged Files. A subtitle keeps its
  format, and everything you did not change stays as it was, such as the styles, the notes, and each
  cue's position. An ampersand, a less-than sign, an arrow, or an empty line you type into a WebVTT
  cue shows in the player as you typed it. While an edit of an ASS or SSA subtitle is not saved yet,
  the video beside the cues shows it with the subtitle's styles, as the saved file will.
- **Processing — A subtitle track in a copy that waits in Staged Files is edited before you accept
  it.** Edit on the track's row in Staged Files, or in the Files menu of its run in the task
  monitor, opens Edit Subtitles at the Edit step with the track's cues as the run left them. Saving
  writes your cues into the waiting copy with the new Edit Subtitle Tracks in Staged Files, so the
  row then holds the edited copy, Accept places it, and Reject deletes it, while the video in your
  library stays as it is until you accept. The other steps of Edit Subtitles say they work on the
  track once you accept the output. A video whose clock starts far from 0, such as one cut out of a
  longer recording, shows the track's cues on the clock the player and the waveform show, as its
  library file does, its Compare beside the track it was made from shows each cue at one time, and
  saving moves no cue you left.
- **Tasks — Every task that writes subtitle tracks into a video lists them for View, Compare, and
  Edit.** Convert ASS Subtitles to SRT Tracks, Convert VTT Subtitles to SRT Tracks, Clean, Fix,
  Sync, and Trim Embedded Subtitles, Remove ASS Tags from Embedded SRT, Fix ASS Subtitle Playback,
  and Add Blank Forced Subtitle Tracks now name each track they wrote in Staged Files and in the
  task monitor's Files menu, as the Add SRT Tracks tasks do. Compare shows a rewritten track beside
  the same track of the video the run read, while that video or its copy in the trash is there.
- **Tasks — A subtitle file that waits in Staged Files is compared from the task monitor.** The
  Files menu of a run of Clean, Fix, or Retime Subtitle Files, or of Remove ASS Tags from SRT Files,
  offers Compare Before and After for a subtitle file that waits, which shows the same diff as the
  file's Changes panel in Staged Files.
- **Library — Rename Title Folders from Template and Rename Title Folders to Match Media Manager keep
  watch history.** Their new Keep Watch History option starts on, as in Rename Files to Episode
  Order. Before the first folder moves, the watched state, play count, and position of every
  account on each media server that shows a series of the run are saved, and Restore Watch History
  After Renames puts each mark back on its own episode once the server lists the new folder, because
  Jellyfin and Emby take a series whose folder was renamed as a new series with no marks. Movies keep
  their marks without a save.

- **Tasks — Add SRT Tracks from ASS or VTT Subtitles adds an SRT track and keeps the original.** It
  converts each ASS or VTT subtitle track inside an MKV or MP4 to SRT, as Convert ASS Subtitles to
  SRT Tracks and Convert VTT Subtitles to SRT Tracks do, and adds the SRT track right after it, with
  its language and a title that says it was converted, so a TV that shows only SRT and a player that
  draws ASS both have a subtitle. The new track is not the Default unless Use as Default Track is
  on, and a second run adds nothing twice. The two Convert tasks keep replacing the track.
- **Tasks — Add SRT Tracks from Image-Based Subtitles puts the text of a PGS, VobSub, or DVB track
  inside the video.** It reads each image-based track as text with Tesseract, as Add SRT Files from
  Image-Based Subtitles does, and adds it as an SRT track beside the image-based track, which stays.
  The new video always waits in Staged Files for you to check the new tracks, and it takes the
  video's disk space a second time until you accept or reject it.
- **UI — A subtitle track a task wrote into a video has View, Compare, and Edit.** The Files menu of
  the Task Monitor and the Outputs panel of Staged Files list each SRT track the two Add SRT Tracks
  tasks wrote. View shows its text, and Compare shows it beside the ASS or VTT track it was made
  from. Edit opens Edit Subtitles on the video once it is in your library, and says so while the
  video waits.
- **Tasks — Run Task names a tool or a model a task needs that is not installed, and a run that
  would be blocked on every file stops at its start.** A task's row in Run Task names a tool or a
  model it needs that cannot run here, with where to install it, as it names a connection with no
  API key: Add SRT Files from Image-Based Subtitles and Set Languages of Undetermined Subtitle
  Tracks name the Tesseract English model, and Set Languages of Undetermined Audio Tracks names the
  speech language model. A run in which every file needs what is missing stops before its first file
  with one sentence that says what is missing and where to install it, and a run in which some files
  need it runs the rest, whose reasons name it.
- **Tasks — A canceled run offers Run Again, and blocked files offer Retry Blocked.** A canceled run
  runs the whole task again on the same files and options from the Task Monitor's footer and from its
  row on the Tasks page. A run with blocked files, canceled or finished, offers Retry Blocked with
  their count beside Retry Failed and Retry Deferred, and a blocked file's row offers Retry, so files
  a missing model blocked run again once the model is installed.
- **Backup — Settings → Backups lists the files Tabularr set aside, each with Delete.** Going back
  to an older version, and a restore or a new database chosen when Tabularr stops at its database,
  move the replaced library database, `runtime.db`, or `config.json` aside under a `.set-aside-`
  name rather than delete it. Under the backups, a list now shows each such file with its date and
  its size, its `-wal`, `-shm`, and journal files counted with it, and Delete asks first and
  deletes only that file and its own `-wal`, `-shm`, and journal files. Tabularr still never deletes
  one itself. The list is a section of its own, Set-Aside Files, which On This Page names, and the
  page has it only while there are such files.
- **Deploy — Install Update installs a new release on the Mac app and the Linux packages.** The
  .deb, the .rpm, and the Arch Linux package install a small updater that runs as root only when
  Tabularr asks it to. It reads the signed release list itself, installs only the newest release on
  the channel and only when it is newer, from the package repository where the system has it turned
  on and otherwise from the checked package file, with apt, dnf, zypper, or pacman, and refuses
  while `updates.feed_url` in config.json is `off`. Removing the package removes what it made. The
  Mac app downloads the disk image, checks that Tabularr's developer signed the app in it and that
  Apple notarized it, replaces itself in one step, so a Mac that restarts in the middle keeps a
  whole app, and opens the new version, wherever you moved the app and whatever you named it. A
  Windows service whose account is not an administrator, such as the one Windows gives a new
  service, asks the Tabularr tray icon of a person signed in to Windows to check the installer
  against the signed release list and start it after Windows asks them, one person at a time and
  only a person at the computer's screen or connected to it, and when nobody does, it says what each
  person answered and names the checked file. Docker, Podman, and Homebrew keep their commands, and
  the Podman guide says how Podman can update Tabularr by itself.
- **Deploy — The Updates card lists what the versions you skip ask before you update.** When a
  version between yours and the new release has a Before You Update entry in its release notes, the
  card lists its title above the install button, oldest version first, and the confirmation asks
  you to read it.
- **Deploy — An update keeps config.json as it was beside its backup.** Before an update changes
  anything, Tabularr keeps a copy of config.json in the backup folder, beside the backup of the
  database, with the same name and `.config.json` at its end, and removes the copy with that backup.
  An older version stops partway through its install when it finds a config.json that a newer
  version wrote. Installing an older .deb now sets the newer config.json aside and puts that copy
  back by itself, and the manual's Go Back to an Older Version gives the commands that put it back
  first for every other kind of install.

- **Deploy — An update that fails at the same step three times stops and says how to go back.**
  The Updating the Database page no longer tries the same step again and again. After the third try
  it says that the update stopped, at which step, and what went wrong, names the version that last
  opened the database with the command or steps that install it again on this kind of install, and
  names the backup from before the update that the older version then offers to restore. A Try
  Again button gives the update three more tries once the cause is gone, such as a full disk. The
  failure and the stop are each a row on the Events page.
- **Deploy — The update log gives each step's time and memory.** Each step of a database update
  writes how long it took and the most memory it used beside the memory PHP lets the update use,
  and a step that uses more than half of it leaves a warning on the Events page while the update
  goes on. When PHP stops an update for running out of memory or time, the log, the Events page,
  and the Updating the Database page name the step and say so in words.
- **Backup — Restore Backup shows its progress, and closing the page does not stop it.** On the
  page an older version shows for data a newer version changed, and on the page shown when the
  database does not open, Restore Backup now restores in the background and turns the page into a
  list of the steps, copying the backup, checking the copy, setting the other database aside, and
  bringing the backup up to date, with a bar that shows how much of the backup is copied. The app
  opens by itself when the restore is done. A second press or a second browser starts no second
  restore, and a restore that fails says so on the page with what to do.
- **Security — The recovery code field gives the command that reads the code.** In a browser on
  another computer, the page that restores a backup gives, under the Recovery Code field, the
  command that reads the code on this install, with its real path and a Copy button: `sudo cat` on
  Linux, a PowerShell command on Windows, the path on a Mac, and `docker exec` or `podman exec` in a
  container.

- **Library — An OptimFROG file has its length, channels, sample rate, and bit depth.** A library
  scan reads them from the file's own header, with its tags and ReplayGain, because MediaInfo and
  FFprobe read nothing from an OptimFROG file, so the Media Table shows its format, bitrate,
  length, and channels as it does for any other music file.

- **Tasks — Undo takes back Move Episodes into Season Folders, Set Languages of Undetermined Subtitle
  Files, Rename Subtitle Files, Rename from MediaInfo, and Replace Special Characters in Filenames.**
  A run of each offers Undo on its row of the Tasks page and in its task monitor. Undo Move puts each
  episode and its subtitles back in its series folder and removes a season folder it leaves empty
  only when the run made that folder, and Undo Rename gives each file its previous name back. Each
  asks Plex, Jellyfin, and Emby for a library scan of the title, never a metadata refresh, when the
  run asked them.

- **Tasks — Undo takes back Move Files, Import Files when it moved the files, and Shorten Long Paths
  for Windows.** A run of each offers Undo on its row of the Tasks page and in its task monitor. Undo
  Move moves each file back to the folder it came from, in another title folder or another library
  too, with the same checks a move takes, and removes a folder it leaves empty only when the run made
  that folder. Undo Rename gives each shortened file its earlier name back wherever the drive can hold
  that name, and for each file it leaves, the run's result names the name and says why, such as a name
  longer than the 255 bytes a file name on a network share can hold. Each Undo asks Plex, Jellyfin,
  and Emby for library scans of the title folders it changed, never a metadata refresh, when the run
  asked them.

- **Processing — Split Multi-Episode Files says when a file may hold fewer episodes than its name
  gives.** When the file runs much shorter than the runtimes Tabularr stores for its episodes, and
  also about as long as fewer of the series' files that hold one episode each, the file's row says
  how many episodes it may hold. The sentence changes no cut.
- **Tasks — Add SRT Files from Image-Based Subtitles.** The task reads the PGS subtitle tracks of a
  Blu-ray copy, the VobSub subtitle tracks of a DVD copy, and the DVB subtitle tracks of a TV
  recording with Tesseract and writes each as an SRT file beside the video, in English, Spanish,
  French, German, Italian, Portuguese, Dutch, Swedish, Polish, Russian, Greek, and Korean. Track
  Languages to Convert is English by default, and an empty list reads every one of them. A DVB track
  is read in any container, such as a transport stream or an MKV file, and a VobSub track of an MP4
  file is first copied alone into an MKV file in the temp folder. A DVB page that a broadcast sends
  again or fades through its colors is one cue, and the first pages of a recording, which name
  colors the broadcast sent before the recording began, are read in the colors the track sends
  later. It repairs a music note that Tesseract read as another sign in every language, Io read as
  lo in Italian, and a hyphen read as a dash in a DVB track, and English text takes every repair of
  letters OCR misreads that Fix Subtitles makes, such as yOu for you and Dont for Don't, and three
  more that only text read from a picture gets. A line between asterisks, as German subtitles write
  a sound, stays as it is, and Greek read with the accents of the polytonic form is written in the
  monotonic form Greek subtitles use. Every file waits in Staged Files, because Tesseract misreads
  some cues, and Edit Cues on its row corrects it in the Edit step before you accept it. The text
  has no italics, and a VobSub track of a VOB or an MPG file is left with its reason, because such a
  file holds neither its language nor its colors.
- **Settings — Tesseract and its language models are on Settings → Media Tools.** Install beside
  Tesseract downloads its English model, and Install beside Other Subtitle Languages downloads the
  models of the other eleven languages, each at a pinned version whose checksum Tabularr checks.
  After a download that stopped partway, the line says how many of them are installed, such as 5 of
  11 installed, and Install downloads the rest. The
  Debian and RPM packages recommend Tesseract, the Arch package lists it as optional, and the
  container image includes it. On Windows and macOS the page says how to install it, and the
  install guide of each system gives its command with the other media tools.
- **Tasks — Set Languages of Undetermined Subtitle Tracks reads the language of a picture
  subtitle.** Once Tesseract and its models are installed, a PGS, VobSub, or DVB track that is
  tagged undetermined is read on a sample of its cues and tagged by the rule a text track is. A
  track whose cues hold another language in more than a third of them keeps its tag, such as a dual
  subtitle or one whose cues take turns in two languages, while a track with a few cues of another
  language, such as a song, is set.
- **Tasks — Set Languages of Undetermined Audio Tracks hears which language a track speaks, with
  the speech language model you install on Settings → Media Tools.** The model is sherpa-onnx with
  Silero VAD and OpenAI's Whisper, about 200 MB, and Tabularr installs it on Windows, Linux, and
  macOS only when you press its Install. The task then listens to the speech of each undetermined
  track, never its opening music, and a language it hears confirms the track, the title's original
  language or another, such as a dub's. A track where what it hears and the media manager, the
  file name, or the track's title name different languages is left and listed with both. Without
  the model the task works as before, and its run says once that installing it confirms more
  tracks. The Docker image now carries bzip2, which unpacks the model's download.

- **Tasks — Settings, Subtitles holds Strings to Keep and Strings to Remove for every subtitle
  clean.** A cue that holds a string you save there is kept, or removed, by every task that cleans
  subtitles and by the Clean step of Edit Subtitles, in every run, together with the strings the
  run lists itself. Always Keep and Always Remove in Edit Subtitles now add a cue's text there,
  where they added it to the step's Clean Options of that one run before.
- **Tasks — Convert Dolby Vision Profile 7 to 8.1 and Remove Dolby Vision Layer.** Convert Dolby
  Vision Profile 7 to 8.1 rewrites the Dolby Vision of a UHD Blu-ray copy as profile 8.1, which most
  televisions, streaming boxes, and Plex, Jellyfin, and Emby players play as Dolby Vision, and
  leaves out the enhancement layer profile 8.1 has no place for. Remove Dolby Vision Layer takes
  the Dolby Vision data out and keeps the HDR10, HLG, or SDR picture under it, for players that show
  Dolby Vision badly, and leaves a profile 5 file as it is, because its colors are wrong without
  the data. Both copy every picture as it is, in MKV, MP4, M4V, and MOV files, and keep the other
  tracks and the chapters. By default a file whose enhancement layer either task drops, a full one
  for the conversion and any profile 7 one for the removal, waits in Staged Files for you to accept.
- **Settings — Media Tools installs dovi_tool on Windows, Linux, and macOS.** Convert Dolby Vision
  Profile 7 to 8.1 needs dovi_tool, which no package manager carries, so the Media Tools page of
  Settings offers it with an Install button on every system, and the container image includes it.
- **Processing — Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD add a track that more
  players and sound systems play.** Add Stereo AAC Track adds a stereo AAC track made from a video's
  main audio track, for TVs, phones, and browsers that cannot play the main track's format or
  channels, and Add AC3 Track from DTS or TrueHD adds an AC3 track made from a main DTS or TrueHD
  track, for TVs and soundbars that cannot pass those formats to the speakers. Every other track is
  kept as it is, a file that already has such a track keeps its tracks, and Choose New Tracks on a
  file that waits in Staged Files runs the task again with the source tracks you check.
- **Processing — Mark Commentary Tracks sets the commentary flag on commentary audio tracks.** A track
  whose title names a commentary, such as "Director's Commentary", is marked, so a player never picks
  it as the main audio. The Default track, the only audio track, and a title such as "No
  Commentary" are left and listed with the reason.
- **Processing — Set Languages of Undetermined Audio Tracks gives an undetermined track the title's
  original language when Sonarr or Radarr confirms it.** Every other undetermined track is listed with
  the language Tabularr found and why it was left, and Allow Unconfirmed Languages, after a dry run,
  sets a language nothing confirms.
- **Tasks — Trim at the Joins cuts a stretch out of a joined file that waits in Staged Files.** The
  button, beside Choose Parts in the row's Outputs, opens a timeline of the joined file with a blue
  line at each join, where the next part starts. Add a mark on each side of a stretch, such as a
  recap or credits that one part repeats, clear its Keep box, and Apply runs Join Video Parts again
  without it, cutting the same stretch out of the joined subtitles and moving the chapters after it
  earlier. Nothing finds the stretch for you. The new file waits in Staged Files or is installed at
  once, as you choose beside Apply. Choose Parts runs the join again with no stretch cut out, so on
  a join you trimmed it names the stretches beside Apply before you go on.
- **Tasks — Open in Edit Tracks adjusts an Edit Tracks output that waits in Staged Files.** The
  button in the row's Outputs opens the Edit Tracks dialog on the original video with the presets
  of the run and the edits the new file holds, and Apply Edits runs Edit Tracks again, so the new
  file waits in Staged Files in place of the one that waited, which goes to the trash once the new
  one exists.
- **Tasks — Wait When Unsure holds a clean that removed a cue at the threshold, and a weak sync
  against the audio.** Clean Subtitle Files and Clean Embedded Subtitles, and Fix Subtitle Files and
  Fix Embedded Subtitles with Subtitle Cleaning on, hold an output whose cleaner removed a cue with a
  score of exactly the Removal Score Threshold, and the row names the cue by its time and its words. Retime Subtitle Files and Retime Embedded Subtitles hold a sync
  Against the Audio whose match the Sync to Audio step calls Fairly sure, and the row says how much
  better the lines fit the place Tabularr found than anywhere else.
- **Tasks — Write ReplayGain Tags and Embed Cover Art in Music Files are new.** Write ReplayGain
  Tags measures each song, and each album as a whole, with FFmpeg as ReplayGain 2.0 measures them,
  and writes the track and album gains and peaks in FLAC, Ogg Vorbis, Opus, MP3, M4A, WavPack,
  Monkey's Audio, Musepack, TAK, WAV, AIFF, and WMA files, so a player plays every song and every
  album at the same loudness. Embed Cover Art in Music Files writes each album's cover into each of
  its music files, from the image in the album folder or from the artwork sources, scaled down to
  the size you choose, so players and devices that read no image beside the music still show it.
  Both sit under Metadata in Run Task, copy the audio byte for byte, keep every other tag, and can
  wait in Staged Files.
- **Tasks — Remove Release Leftover Files moves the files a release brought that nothing reads to
  the trash.** It takes a release's `.txt`, `.url`, `.exe`, `.lnk`, `.nzb`, `.torrent`, `.sfv`,
  `.md5`, and `.par2` files, and a sample video no longer than Longest Sample, 5 minutes unless you
  change it, that no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists. An NFO file, a subtitle,
  a picture, an audio file, a disc image, a playlist, and a file named after a video or a song beside
  it always stay, because a player or a media manager reads them. You start it yourself, a schedule
  or a trigger cannot, and a dry run lists each file with a check box first.
- **Tasks — Remove Empty Title Folders removes series, season, and movie folders that hold no file.**
  A folder that holds only the files Windows, macOS, or a NAS writes by itself, such as `Thumbs.db`,
  `.DS_Store`, or `@eaDir`, counts as empty, and any other file keeps it. A folder changed in the last
  two minutes stays while Skip Files in Use is on. Each media server gets a library scan of the folder
  that held a removed one, and Sonarr and Radarr are not asked, because a rescan of a title whose
  folder is gone makes the folder again while their Create Empty Folders setting is on. The task
  monitor counts the folders as folders, as in "3 of 3 folders" and "Run for Real on 2 Folders".
- **Tasks — Move Episodes into Season Folders moves each episode that sits loose in its series folder
  into the folder of its season.** The episode keeps its file name and takes its subtitles and other
  sidecars along. The folder the series already has for the season is used whatever its spelling, a
  series Sonarr manages gets a new folder by the Season Folder Format, which follows Sonarr's own, and
  a series Sonarr keeps with Use Season Folders off stays as it is. Sonarr rescans the series and each
  media server gets a library scan of the series folder, never a metadata refresh. A disc image, an
  ISO or IMG file that Sonarr holds as an episode file, moves with its sidecars as a video does.
- **Tasks — Record File Checksums and Check Files Against Checksums find files damaged without a
  word.** Record File Checksums reads every byte of each video, audio, disc, and subtitle file and
  records its checksum with its size and modified time. Check Files Against Checksums reads each file
  again and lists it as Damaged when its bytes changed while its size and modified time stayed the
  same, which a failing disk, a bad cable, or faulty memory does and a program's write almost never
  does. A file
  a program changed, such as an upgrade by Sonarr, is listed as Changed without being read, and its
  row offers Record File Checksums to record it again. A file only a task of Tabularr rewrote since,
  such as Remux, is left with "Rewritten by", the task, and the date, and counted apart. A renamed or
  moved file keeps its checksum. Read Speed Limit leaves a player its share of the disk, and Check
  Again After lets runs with a time limit work through a large library over several nights.
- **Tasks — Four new tasks set the languages of undetermined subtitles and the titles of tracks and
  files.** Set Languages of Undetermined Subtitle Files renames a subtitle file whose name names no
  language with the language its text reads as, such as `Show - S01E04.srt` to
  `Show - S01E04.en.srt`. Set Languages of Undetermined Subtitle Tracks tags each text subtitle track
  of an MKV, MP4, or M4V that is tagged undetermined with the language its text reads as. Both write
  a language only when the text reads clearly as one, and list a subtitle they are not sure of, and
  an image-based subtitle such as PGS, so you choose its language in Edit Subtitles or Edit Tracks. Name
  Tracks from MediaInfo titles the audio and subtitle tracks from what MediaInfo reads, such as
  English 5.1 DTS-HD MA and English SDH, from templates you can change. Set File Titles from Media
  Titles sets the title stored inside a video file, which often holds a release name, to its episode
  or movie title, or clears it.

- **Tasks — Cover Burned-in Subtitles can wait in Staged Files.** With Finished Output at Always
  Wait, the cover waits beside the subtitle and no file changes until you accept it. Accept puts
  the cover at its name, moves an earlier cover to the trash, and with Keep Original Subtitle off
  moves the subtitle there too, and Reject leaves every file as it was. Accept refuses when a file
  came to the cover's name, or the earlier cover changed or is gone, since the cover was staged, and
  says which of the three happened. Open in Edit
  Subtitles, in the row's Outputs, opens the Cover step on the subtitle with the run's options.
- **Tasks — Find Low Bitrate for Resolution, Find Interlaced Videos, Find Duplicate Episode Files, and
  Find Duplicate Movie Files.** Find Low Bitrate for Resolution lists videos whose bitrate is under the
  lowest bitrate set for their resolution, with figures from Apple's streaming guidance for H.264 and a
  smaller share of them for HEVC, AV1, and VP9, which you can change in its options. A video track's
  bitrate far from the file's overall bitrate less its audio, as MediaInfo gives a short clip or a
  file whose statistics tags FFmpeg copied from another file, gives way to the file's. Find Interlaced
  Videos lists videos that MediaInfo reads as interlaced, or as partly interlaced, and counts AV1, VP9, and VP8,
  which have no interlaced form, as progressive. MediaInfo gives no HEVC video a scan type, so a run of it
  over a library says how many HEVC videos it could not check. Find Duplicate
  Episode Files and Find Duplicate Movie Files list the files of an episode or a film that another file
  holds too in the same picture, and leave out a copy at another resolution, in HDR beside SDR, or of
  another edition, such as a director's cut, because you keep those on purpose.
- **Tasks — Keep Tracks, Choose Parts, and Open in Edit Subtitles adjust more outputs that wait in
  Staged Files.** Keep Tracks, in the row's Outputs of Remove Audio Tracks, Remove Subtitle Tracks,
  Remove Audio in Other Languages, and Remove Subtitles in Other Languages, lists each track the task
  removed with the reason, and runs the task again keeping the tracks you check. Changes on such a
  row offers Keep This Track beside each removed track. Choose Parts, on a join, runs Join Video
  Parts again with the parts you check in the order you set. Open in Edit Subtitles, on Clean
  Embedded Subtitles, Fix Subtitle Files, Fix Embedded Subtitles, Retime Subtitle Files, and Retime
  Embedded Subtitles, opens Edit Subtitles on the original, on the task's step with the options of
  the run, and its Apply replaces the output that waits. A run again that fails, is stopped, or
  skips the file leaves the old output as it was.
- **Tasks — Wait When Unsure holds a join with a very short part, an audio delay one reader sees,
  and an MP4 that loses a subtitle or its styling.** Join Video Parts holds a join when one part is
  a fifth of the longest part or shorter, Fix Audio Sync Delay holds a fix when only one of mkvmerge
  and MediaInfo reads a track's delay, and Convert to MP4 holds an MP4 that leaves out a subtitle it
  cannot hold or keeps the words of an ASS or SSA subtitle without its styling. Each says why in
  Staged Files.
- **Tasks — Adjust Cuts moves, adds, or removes the cuts of a split that waits in Staged Files.**
  The button in the row's Outputs opens a timeline of the original with the cuts, each cut's search
  window with the black screens and chapter marks found in it, and the keyframes near the selected
  cut, which show where each part really starts. Drag a cut, step it by a frame, a second, or five
  seconds with the keys, move it to a black screen, a chapter mark, or a keyframe with a click, play
  five seconds on each side of it, and choose the episode each part becomes. Apply splits the file
  again with your cuts, and the new parts wait in Staged Files or are installed at once, as you
  choose beside Apply. The parts that wait now go to the trash only once the new parts exist.
- **Tasks — Choose Where to Cut sets the cuts of a file Split Multi-Episode Files skipped.** A file
  that it leaves whole because it finds no break offers it on its row in the task monitor, and the
  right-click menu of such a video, or of one whose split waits in Staged Files, offers the same
  timeline under Edit as Episode Cuts.
- **Tasks — Run Again with Other Options runs a staged file's task again.** The button in a Staged
  Files row's Outputs opens Run Task on the original with the options of the run that staged it,
  and the bar at the bottom offers it for several files of one task. The new output replaces the one
  that waits only once it exists, so a run that fails, is stopped, or skips the file leaves the old
  one as it was.
- **Processing — Edit Subtitles lets you change a cleaned or fixed subtitle by hand, and edit
  its cues in a step of their own.** In the Fix step, Undo on a change leaves that one change out,
  and the preview runs again without it. In the Clean and Fix steps, the pencil on a cue edits its
  text in place, such as cutting an advertisement out of a cue and keeping its line of dialogue,
  and the run writes the cue as you left it. Always Keep and Always Remove add a cue's text to
  Strings to Keep or Strings to Remove in the step's options. The new Edit button opens a table of
  an SRT or ASS file's cues beside the video, where you change a cue's text and times, split,
  merge, insert, and delete cues, find and replace text, shift cues, and undo and redo, and Save
  writes the file with Edit Subtitle Files and keeps the original in the trash. The chips above a
  Clean or Fix result follow the word Show, each with an eye that is open while its cues show.
  Closing the dialog while a step holds edits you have not applied asks first, with Discard Edits
  and Keep Editing, and Esc in a text box only leaves the box. A save writes a file only while its
  size and modified time are what the dialog read, so a second save a moment after the first is
  written at once, and a file another program changed is left as it is, with a message that names
  it and tells you to open it again.
- **UI — The Edit step of Edit Subtitles measures each cue, selects rows by a click, and sets a
  cue's start and end from the video.** Three new columns show how long each cue shows, the gap to
  the next cue, and the cue's reading speed in characters a second, each tinted past the limits of
  Netflix's subtitle guide, and they change as you type. The columns stand together at the
  left, and a row reaches the right edge of the table. A click anywhere on a row selects it, Ctrl and Shift add a row or a range as in the other
  tables of Edit Subtitles, and a selected row is a checked row. A double-click on a row plays the
  video from the cue's start. Set In and Set Out, or Alt+I and Alt+O, set the start or the end of the
  selected cue to the video's time, in place of the button beside each time. The up and down arrow
  keys in a time change the hours, minutes, seconds, or milliseconds the cursor is on, and the left
  and right arrow keys move the cursor between them. Download downloads the file as it was last saved, a file that waits in
  Staged Files included.
- **UI — The Edit step of Edit Subtitles draws the sound of the video, with a box for each cue to
  drag.** Show Waveform draws the waveform above the cues, and a box for each cue at its times. Drag
  an edge of a box to change the cue's start or end, or its middle to move the cue, and the cue's
  row follows as you drag, with each drag one change for Undo. A subtitle with cues that overlap
  has a second row for them, so both stay whole. Scroll the strip, zoom it from 3 to 60 seconds, or
  drag the frame on the line under it, and click the sound to move the video there. A box dragged
  past the edge of the strip scrolls it, faster the further out the pointer is. The waveform draws nothing for sound more than 42 dB below full scale and rises faster
  near the top, so speech stands out over music. The first time for a video, Tabularr reads its
  sound, which takes a few seconds for an episode, and keeps it under Audio Reading Retention and
  Most Space for Audio Readings.
- **UI — The waveform and the cues of Edit Cues follow the video while it plays.** The blue line stays
  at the center of the waveform, the table keeps the cue being spoken at its center, and that cue has
  a blue mark on its number and on its box. Scroll the waveform or the table to look at another place,
  and they follow again when you press Play or move the video. A click on a row brings its box into
  view on the waveform, and a click on a box brings its row into view in the table. The new Auto
  Scroll switch turns the scrolling off, and Tabularr remembers it. The buttons of Edit Cues stand
  in named groups beside the video, so the waveform and the table have more of the dialog's height.
- **UI — Shift with the up or down arrow key changes a cue's time by ten in Edit Cues.** In the Start
  or the End of a cue, the arrow keys alone still change the hours, minutes, seconds, or milliseconds
  the cursor is on by one. A tip above the table says so until you hide it.

- **Tasks — A finished dry run runs for real on the files it found.** The task monitor of a dry
  run that found files offers Run for Real on 5 Files, which runs the task only on the files the dry
  run would change, failed on, or put off, and judges each one again first, so a dry run over a
  whole library no longer has every file read again for a few changes. A check box beside each file
  the dry run would change leaves that file out of the run when you uncheck it. Run for Real still
  runs on everything the dry run ran on and checks it all again.
- **Processing — Edit Tracks edits an AVI, a MOV, or a WebM by converting it to MKV.** The Edit
  Tracks dialog lists the tracks of these videos and edits them like any other. While the list holds
  one, the check Convert Unsupported Videos to MKV says which formats it is for. With the check on,
  Apply Edits converts each such video you edited, with its edits, in one run, and without it, Apply
  Edits asks first. The video and the audio are not encoded again, a video with no edit stays as it
  is, and the original goes to the trash. An MP4 takes the same way when it cannot hold the edit,
  because the edit leaves it without a Default track. Run Task has the same option for Edit Tracks
  under Advanced, off by default. A preset keeps it under Advanced below the rules in the Tracks
  Preset Builder, so a schedule or a trigger can convert and edit in one run. A WMV, an ASF, or a DV
  video cannot be converted to MKV, so Tabularr does not offer it and says so.
- **Processing — Edit Subtitles embeds into an M4V, a MOV, an AVI, or a WebM.** Embed into the Video
  was refused for these formats, and for an image-based subtitle and an MP4. It now asks whether to
  convert the video to MKV, says which formats and how many videos that is, and says what happens to
  the originals. Going back changes nothing. An MP4 that takes its subtitle as it is stays an MP4 in
  the same run. Label and Move to Trash ask the same for a subtitle track inside a MOV, an AVI, or a
  WebM.
- **MediaInfo — A track tagged `ice` is Icelandic.** Tabularr showed such a track as an unknown
  language, and a language option with Icelandic in it did not cover the track. In a file name, `ice`
  is still read as the word, so `Black.Ice.srt` is not an Icelandic subtitle.
- **Tasks — Save Posters saves the posters of new titles before you open a page.** After a library
  scan or a Get Latest run, Tabularr starts the new system task Save Posters, which saves the
  poster of each title the run fetched, the newest title first, so Recently Added finds its posters
  saved. Its row on the Tasks page says how many it saved of how many, and you can stop it there.
  The scan does not wait for it. After a scan you started it begins within seconds, and after one
  that Tabularr started by itself in its first five minutes, it waits until those are over. It saves
  posters while there is free room in the 2 GB Tabularr keeps for artwork. When that room is full, the
  1,000 newest titles still get their posters saved, and older pictures are dropped for them: first
  the saved posters nobody has opened, then the pictures looked at longest ago. The saved posters of
  the 1,000 newest titles are never dropped before you have opened them. Any other poster loads when
  a page first shows it.
- **UI — New Subtitles can list the newest first.** A Sort menu beside the status menu orders the
  titles by Title, as before, or by Newest First, which lists the title with the newest subtitle
  first. The subtitles of one title stay together in either order. The browser remembers the choice,
  every page of the list follows it, and Review of several subtitles opens them in the order the
  page lists them, so Checked goes to the next subtitle of the list.
- **Library — An album shows its own cover art.** An album that no Lidarr or media server gives a
  cover now shows the `cover.jpg` or `folder.jpg` image in its folder, or else the cover embedded in
  its first music file that has one, on every page that shows the album, in place of a letter. The
  cover is read once and kept by Tabularr, and nothing is written into the album folder. When the
  album's share does not answer, pages do not wait for it: a cover shown before stays, and the
  others appear once the share answers again. The Events page warns once about a damaged music file,
  and once in all, not once for each album, when FFmpeg is not installed. Write Artwork Files writes
  an embedded cover as the album's cover file, and never copies a cover image the folder already
  holds. Behind the library's name, a music library now shows the background of one of its albums'
  artists, where it stretched the album's cover across the band, and a library whose titles have no
  background or banner, as a music library whose albums have only covers, shows one of its recently
  added covers, blurred, in place of the placeholder picture.
- **Library — A title whose folder moved merges by itself, and Title History shows what happened
  to each title.** When a show or film is moved to another drive, which copies its files and then
  deletes the old ones, the next scan makes the title at the old folder and the title at the new
  folder one title, with your tags, matches, choices, and each file's history. Tabularr merges only
  when every video and audio file that left with the move has a copy at the new folder that arrived
  at most 7 days before the old file was deleted, or when Sonarr, Radarr, or Lidarr lists the title
  there, so deleting one of two copies you keep on purpose merges nothing, and nothing merges while
  a drive or share is away. An episode you deleted more than 7 days before the move does not stop
  the merge, and a show that had lost most of its files by then merges only into one with the same
  ID or folder name.
  Title History, beside History on a title folder's menu and on a file's View menu, lists each
  folder move, merge, and choice you made on the title, newest first, and Split Apart on a merge
  gives both titles back as they were.
- **Library — Reorder Files puts each file of a series on the episode it really is and renames
  it in one step.** After TVDB changes the order of a season, the old file names, shuffled, are
  often the right titles, and renaming the files as Sonarr has them would give each a wrong title.
  A series' card under Episode Matching says how many files are named for other episodes, beside
  Rename in Sonarr for a series Sonarr manages and in a notice of its own for a series no media
  manager manages, and Reorder Files stands beside it. The dialog shows each file as a tile, with the
  episode it is on now beside the list of the episode it is set to, opens with every file on the
  episode it is on now, and marks each file whose name gives the title of another episode. Auto
  Match by Title sets each file to the episode whose title its file name gives, and leaves a file
  blank where no one episode has that title, and the button stays off while a file is blank. For a
  series Sonarr manages, Sonarr moves every file to the episode you set in one step, the way its
  Manage Episodes does, so no file is lost, and then renames them by its own naming settings, or
  keeps their file names while Rename Episodes is unchecked in Sonarr. For a series no media manager
  manages, Tabularr renames the files to the episodes you set, and their subtitles follow. Two files
  set to one episode are never renamed without asking, whether Sonarr manages the series or not:
  you keep them as the episode's parts, named ` - part1` and ` - part2` so Plex shows them as one
  episode, join them into one file, or choose again. When the tools a join needs are missing, the
  dialog says that the parts stay two files and which tools to set. Every file of an episode is
  listed, and a later part moves with the first. When a scan, Sonarr, or another tab changed the
  files after the dialog opened, its button moves nothing and the dialog shows the files as they
  are now. For a series no media manager manages, the episodes you set are kept only with the
  rename queued. The Rename in Sonarr dialog gains Open in Sonarr, and a file named
  as one part of an episode, such as ` - part1`, keeps its part ending through Rename Files in Media
  Manager, Rename Temporary Episode Titles, and Rename in Sonarr, and no longer counts as named for
  another episode because of it.
- **UI — A library in Setup can hold more than one folder, and a library you added can be edited.**
  The Add Library dialog of Setup's Libraries step has Add Another Folder under the Folder box,
  and each folder has its own box, folder picker, file count, and Remove. A library you added there
  has Edit beside Remove, which opens the same dialog filled in, so a wrong media type no longer
  means removing the library and adding it again, and its card lists every folder it holds.
- **UI — Each title in Title Matching links to it in Sonarr, Radarr, or Lidarr.** A title that one
  of them holds has the manager's name with its colored dot on the line under the title, before
  the TMDB, TVDB, and IMDb IDs, and a click opens the title there in a new tab.
- **Tasks — Rebuild File Added Dates.** When a Plex, Jellyfin, or Emby server is turned on or off,
  deleted, marked missing, or brought back, this system task gives each of its files the File Added
  date of the media servers still turned on. Tabularr starts it by itself, before Rebuild Title
  Metadata for the server's titles, and a run that stops goes on from where it stopped. You can also
  start it from Run Task. A run that Tabularr starts by itself in the first five minutes after it
  starts waits until then, and the Tasks page shows when it starts, but turning a server on or off,
  a restore, or a settings import starts that run at once.

- **Connections — Edit Title Tags shows what changed each tag, and the title's History.** Each
  tag's tooltip says what changed it last and when, such as "Added by a change in Plex, Dec 12,
  2026", and the History section of Edit Title Tags lists the title's tag changes, newest first,
  each saying what changed, where, and by whom, such as "The tag “4K” was removed by you in
  Tabularr." This library lists every tag that is on for the title, and you can remove any of them.

- **Tasks — Edit Options in a dry run's Task Monitor.** When a dry run's list is not what you
  wanted, Edit Options… opens Run Task on the same task, with the dry run's options, files, and
  folders and Dry Run on, on the page you are on, so you change an option and start a new dry run.
  The new dry run has its own row and its own Run for Real, and the first one stays as it was. A
  file or folder gone since the dry run is left out, and Run Task says how many. A file on a drive
  or network share that does not answer is left out too, and Run Task says so rather than call it
  gone. Reset All there keeps Dry Run on, resets the form alone, and keeps the options Run Task
  remembers from your last run, and Dry Run goes back to the first dry run's task monitor with Edit
  Options… in focus. Edit Tracks chooses the presets the dry run used again, and a dry run a
  schedule, a trigger, or a script started has Edit Options too.
- **Library — Rename Title Folders from Template renames the folders of series and movies that
  Sonarr or Radarr does not manage.** It gives each series folder the name of the Series Folder
  Format and each movie folder the name of the Movie Folder Format, from the Naming Formats on the
  File Naming settings page, with one row for each title in the Task Monitor and a dry run that shows
  each new name first. A title that Sonarr or Radarr manages keeps its folder, and its row names
  Rename Title Folders to Match Media Manager, which renames it there. A folder or file already at
  the new name, or a title the library still holds at that name, fails the title before anything
  moves, a folder name kept on purpose stays, and a new name that would drop
  the ID a media server matches the folder by is refused with how to add the ID to the format. The
  whole folder moves with every file in it, so every file is checked for use first, and Tabularr's
  records and the media servers that show the library follow the folder. Rename Season Folders, in
  the Advanced section and off at first, renames the numbered season folders too.
- **Library — Title folders can get simpler and shorter names.** Rename Title Folders to Match Media
  Manager and Rename Title Folders from Template have two new options, both off at first. Replace
  Special Characters replaces the symbols in the new folder name, as Replace Special Characters in
  Filenames does in a file name. Shorten Long Titles cuts a title longer than Most Characters in the
  Title, 50 at first, after a whole word, with three dots. The year and the tags, such as
  `{tvdb-371980}`, are never cut, and an ID tag never changes. A title that holds braces itself, such
  as `Lord El-Melloi II's Case Files {Rail Zeppelin} Grace note`, is cut where Sonarr or Radarr says
  the title ends, also when the folder name writes the title in another case or writes its colon in
  another of the ways Sonarr and Radarr offer, and a cut never ends inside the braces. When a folder name holds no ID, a media
  server could match the shorter name to another series or movie. Sonarr or Radarr moves the folder of
  a title it manages, so it holds the new name too. The folder keeps the name an option gave it in
  later runs, schedules, and Find Renamed Title Folders, which say which option gave it, and Rename
  Kept Folder Names gives the full name back.
- **Connections — A rule's tags reach Plex, Jellyfin, and Emby too.** Send to Connections in an Auto
  Tagging rule lists every Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection that is on,
  the same connections a tag's own Link a Connection Tag lists. A checked Plex, Jellyfin, or Emby
  box links the tag under its own name, and the server makes the label or tag with the first title
  that gets it. Enable All's question names the media servers a rule sends to.
- **Connections — Edit Title Tags sends a tag you have to Plex and the other connections.** Typing
  the name of a tag you have in a connection's section offers that tag, as Send 4K to Plex, in
  place of a new label of that name. Save links the tag to the connection when no link does, so
  the connection gets it on every title that has it, and the line under the section says how many
  titles that is before you save. A name you create in a connection also becomes a tag here,
  linked to it. A tag you pick in Search tags to add now reaches a Plex, Jellyfin, or Emby link at
  Save even when no title there has the label yet. When the tag is on more than 500 other titles,
  the line says that Save adds it to 500 of them and the next Sync Title Tags run to the rest.
- **Connections — Plex, Jellyfin, and Emby get the tags of your music albums.** A rule's tag, a tag
  you add in Edit Title Tags, and a link's tags now reach the album in Plex, Jellyfin, and Emby, as
  they reach a movie or a series, and a label or tag you give an album there comes back here after
  Sync Title Tags. The album itself carries the tag, so two albums of one artist can carry
  different tags there, also when the tag is linked to Lidarr, which tags the artist: once you
  give the tag to one album of an artist, here or in a server, Lidarr's tag on that artist no
  longer puts it on the artist's other albums, and a tag you add to an artist in Lidarr still
  reaches each of its albums. Edit Title Tags on an album shows a section for
  each of those servers, and a connection that serves only a music library, such as a separate
  Plex for music, syncs and counts its albums' tags on the Tags page. When Plex does not answer which albums carry a label,
  the albums keep the tags they have here, and the sync says that a read failed and reads the
  library again next time.

- **UI — Explore Library's Sources section shows TMDB and TVDB.** Each metadata provider that is
  turned on gets a row after the media servers, with the share of the movies and series it
  matched, and clicking its count shows the ones it has not matched in the table. A row counts
  only the kinds the Movie Matching and Series Matching settings require that provider for, so
  with the defaults a Movies library shows TMDB and a Series library TVDB, the same titles the
  Metadata Matches page asks about, and a saved change to either setting shows there at once. A
  library with only TMDB and TVDB connected listed MediaInfo alone there.

### Changed

- **UI — Staged Files opens one row at a time, and its panel is drawn as part of the row.** Outputs
  or Changes on a row closes the panel open on another, and the row you pressed stays where it is on
  the screen when the panel above it closes. A teal line runs down the left side of the open row and
  its panel, and a gap below the panel shows where it ends, so you see which file a panel is about.
  A checked row keeps its own look while it is open.
- **UI — New Subtitles lists only the subtitles that arrive from outside Tabularr.** A split listed
  the subtitle track inside each part with the alert Video cut, though List Embedded Subtitles was
  off, and an extracted subtitle, a subtitle file a task wrote, and a track a task added were listed
  too. Nothing Tabularr itself writes or changes joins the page now, whatever its settings say, and
  you check that work in Staged Files or in Edit Subtitles. A subtitle that waits still waits after
  Tabularr splits, joins, syncs, fixes, or embeds it, one you marked as checked stays checked, and an
  ignored one stays ignored, so the alerts Video cut and Timing changed are gone. Only a change from
  outside Tabularr puts a checked subtitle back. The page and its count in the top bar also leave out
  the subtitles an earlier version listed that were only Tabularr's own work, where the database can
  tell, and a subtitle your own script task brings says From a script.
- **Performance — Days TMDB cannot list cost one request a title, not one a day.** When TMDB lists
  too many changes on a day to read them all, Get Recent Changes from Metadata Providers fetches each
  of your movies again once, because a movie costs TMDB one request either way, and asks each series
  once for every 14 such days, fetching only the series that changed. Before, it asked every title
  about every such day, one request a title a day. On a test library of 28 movies and 20 series after
  nine such days, a refresh sent 169 requests in 11 seconds where it sent 280 in 18 seconds.
- **UI — The Audio menu of Edit Subtitles stands below the video.** For a video with more than one
  audio track, the menu that chooses the track you hear was drawn inside the video's black box. It now
  has a row of its own below the video, and a Large video is drawn a little larger. Point at the menu
  to see a long track name in full.
- **UI — The text of a subtitle in Edit Subtitles follows the size of the video.** SRT and WebVTT
  subtitles had the same text size on a Small video as on a Large one. The text is now smaller on the
  Small video, so its lines no longer wrap where they should not, about the same on the Large one, and
  larger in full screen.
- **UI — The video player grows with your browser window.** The video player's window takes the
  largest size at which the whole picture fits the window, at the video's own shape, and follows the
  window when you resize it, so on a 4K screen a 16:9 video fills about 3,280 pixels of its width
  where the player stopped at 1,200, with no black band below the picture. The audio player keeps
  its size.
- **Performance — Image-based subtitles read one cue at a time are read faster.** With the task
  concurrency setting at 1, Tesseract reads with one thread, as each Tesseract does when several run
  side by side, because its threads over every core read slower. On a test machine with 2 cores, 400
  cues took 10.5 seconds where they took 35.7, with the same memory and the same text.
- **Tasks — Go to Cut and Move Cut Here sit on one line under the timeline dialog's preview.** The
  buttons that played, paused, and stepped the preview went, because the player's own controls
  inside the video do that now, and the two that remain lost their "the", as Go to Mark and Move
  Mark Here in Trim at the Joins.
- **Docs — A task's default follows what its name suggests.** CODING_STANDARDS "Task names" measures
  an option by what a person who reads the task's name expects: one that makes the task do more than
  its name suggests is off by default, and one that makes it deliver what its name suggests is on,
  even where it costs work the person does not see, as Exact Cuts does.

- **Tasks — A run stopped at its time limit, and a canceled run, count every file they went
  through.** Check Files Against Checksums over files with no checksum ended "Stopped after 15
  seconds, the time limit per run, with 0 of 20,000 files done." after it went through 6,853 files,
  because a skipped file counted as no file done. Both lines now say how many files the run went
  through and what it did, in the task's own words, such as "Stopped after 1 minute, the time limit
  per run, after going through 47 of 247 files, and 3 files were modified." and "Canceled after going
  through 12,603 files, before any file was checked.", for every task that works on files. A file that
  failed counts as one the run went through, and not as one it checked.
- **Tasks — Run Info names the backup copy a restore takes and the run a calibration grades
  again, and counts the lists an option holds.** The Task Monitor's Run Info showed Copy to Restore
  as a copy's ID, Run to Rescore as a number, Title Scope as "sample", "all", or "path:3", and Upgrade
  Records and Selected Trash Rows as JSON. It now shows the copy's file name, "Run #12", "A Sample of
  Titles", "Every Movie and Series", or the library folder, "2 replaced files", and "3 rows".
- **Performance — The end of a large Move Files run holds a page of its changes.** A move that leaves
  its folders in part, as one whose files are moved one by one does, tells Sonarr, Radarr, and the media
  servers about each file a page of its plan at a time, and each of them is sent the same requests as
  before. On a test machine with 1 GB of memory, a move of 88,000 files whose every show folder stayed
  in part peaked at 158 MB in its run, where it took 384 MB before.
- **UI — A video your browser cannot decode leaves a note in the browser's console.** When a video
  does not play with "This browser cannot decode the video in this file.", the browser's console holds
  one line with the codecs the player tried and what your browser answered about each, which you can
  send with a report. Nothing on the page changes.
- **Tasks — Run Info names the series, titles, and files a run's options hold.** The Task Monitor's
  Run Info showed a Set Episode Order run's series as their stored IDs, such as
  "12=order:tmdbGroup-5b29e5d40e0a265fed0027dd". It now names each series by its series title and
  the order by the name the dialog gave it, such as "Dragon Ball Super: The Movie Database (Sagas)",
  and the titles of Restore Watch History, Look for New Orders, and Set Episode Order's Series to
  Preserve, and the file of a restore of a version, by their names.

- **UI — Adjust Cuts, Choose Where to Cut, and Trim at the Joins show the file in a preview of
  their own.** A small video beside the two strips opens paused on the keyframe the part
  after the cut starts on and goes there again each time the cut moves, so you see where the next
  part starts without opening a player. A blue playhead on both strips shows where the preview is,
  and a click on an empty spot of a strip, a drag of its handle below the strip, or the arrow keys on that
  handle move it and leave the cut where it is. The buttons
  under the preview step back and forward five seconds, play and pause, go to the cut, and move the
  cut to the playhead, and they take the place of Play Around the Cut. A file the browser cannot play
  asks first, as the player does, and nothing streams until you allow it, and closing the dialog
  stops the preview. A black screen or a nearly black screen wide enough for its name shows it inside
  its box, the line under the file name says in one sentence what the dialog is for, and the keys of
  the selected cut moved into the tooltip of its marker and the help page.
- **Tasks — The rows of the image-based subtitle tasks say only what is missing.** In Staged Files
  and the Task Monitor, a row of a task that reads image-based subtitles no longer names each SRT
  file or counts its cues, and its reason for a look, that Tesseract can misread a cue, is the
  tooltip of Needs a look rather than a line on every row. A track with a cue Tesseract read no
  text in gets one line, such as "Track 4 [EN]: 1 cue left out, Tesseract read no text in it.", and
  the Outputs table of a row counts the cues of each subtitle in its Cues column.
- **Tasks — Rename from MediaInfo reads only video files.** Its tags describe a video, so a run on a
  folder now takes only the video files in it, through its Required Extensions option `@video`, and
  passes over the music and other files beside the episodes.
- **Library — A subtitle loose on an Other path belongs to the title of its video.** A scan made a
  title of each file directly in a library path of the Other kind or in a work folder, so a
  subtitle, an NFO file, or a picture named after a video beside it, such as `birthday.en.srt`
  beside `birthday.mp4`, became a title of its own. It now joins the video's title, as it does on a
  Movie path, and the next scan moves such a file to its video's title, while the title it had
  stays with no file.
- **Performance — Text subtitle tracks on Windows and VobSub tracks are read without reading the
  whole video.** On Windows, a SubRip, SSA, or ASS track of an MKV that mkvmerge wrote is read from
  the places the MKV's index gives for its lines, as on Linux and macOS, and written with the line ends
  mkvextract writes on Windows. A VobSub track of such an MKV, the picture subtitles of a DVD, is read
  the same way on every system, and its `.idx` and `.sub` files are the ones mkvextract writes. On a
  Windows 11 lab guest the five text tracks of a 4.3 GB MKV took 1.0 second and 71 MB of the disk,
  where mkvextract took 4.5 seconds and read all 4.3 GB. On a Linux lab guest the VobSub track of an
  8.5 GB MKV took 3.2 seconds and 220 MB, where mkvextract took 4.1 seconds and read all 8.5 GB. A
  VobSub track whose language or index header Tabularr cannot write as mkvextract does is read from
  the whole file as before.
- **Performance — A subtitle track inside an MKV is read without reading the whole video.** Every task
  that reads a subtitle track out of a video, the subtitle text Tabularr keeps for a page, and the
  Edit step read a PGS, SubRip, SSA, or ASS track of an MKV that mkvmerge wrote by the places its
  index gives for the track's blocks, and write the same file mkvextract writes. On a lab guest an
  8.5 GB MKV gave its PGS and SubRip tracks in 2.0 seconds from 220 MB of the disk, where mkvextract
  took 7.7 seconds and read all 8.5 GB. A track the index does not place whole and every other codec
  and container are read from the whole file as before.
- **Performance — Reading the text of image-based subtitles runs several Tesseract processes at
  once.** Add SRT Files from Image-Based Subtitles and the other tasks that read pictures of
  subtitles give Tesseract its batches side by side, as many as the number of tasks that may run at
  once allows. On a lab guest with 4 cores the 2,399 cues of one PGS track took 19 seconds rather
  than 62, with the same text for every cue.
- **Deploy — The GitHub build of the macOS and Linux aarch64 runtimes signs what it built in a job of
  its own.** Only that job, which runs no code of the build, may ask for the token that attests a
  file as the workflow's, so no build step, build script, or source it downloads can attest a file
  of its own choosing. The build rig checks each file's attestation as before.
- **Tasks — Remove .plexmatch Files is labeled Removes files.** In *Run Task*, its label read "Adds
  files", whose tooltip says the task writes new files, though it deletes the `.plexmatch` files that
  Tabularr wrote. It now reads "Removes files", with the tooltip "Deletes files that Tabularr wrote and
  leaves the videos as they are."
- **Library — Write .plexmatch Files writes the file of a series Tabularr has not read yet.** When Sonarr
  imports a series that no library scan has read, the run that the import trigger starts first reads
  what a library scan reads for it, its row in Sonarr, its match in TMDB and TVDB, and the episode
  orders TMDB offers, so that run writes the `.plexmatch` file before Plex adds the series, rather than
  skipping it until a run after the next scan.
- **Tasks — The monitor of Restore Watch History lists the marks it could not restore.** Below the counts,
  *Marks Not Restored* lists each mark the server did not keep, with its episode, its account, and why,
  so you can see which episodes to look at. The step's count says how many marks the run went through,
  where it showed where its last batch began, such as 0 / 2 for a run that finished.

- **UI — The Delete dialog's Dry Run is a button of its own.** The dialog that Move to Trash and
  Delete Title open has a Dry Run button beside the red button that trashes or deletes, as Set
  Episode Order and Restore Watch History have, so the red button always runs for real and Dry Run
  always lists what would go to the trash and changes nothing. The Dry Run checkbox among the
  choices is gone, and Edit Options on such a dry run opens the dialog on its choices.
- **UI — A message or a status box at the top or the bottom of a card stands as far from the card's
  edge as from its sides.** The install message of Tool Status on Settings, Media Tools sat against
  the card's top border, and the results on Updates, Storage, Database, and Backups each kept a
  different gap. Every such box now keeps the same room, and the settings rows do not move.
- **Tasks — Edit Tracks treats the Original flag as no MP4, M4V, or MOV keeps it.** An edit that
  turns the Original flag on in such a file makes an MKV while Convert Unsupported Videos to MKV is
  on, and skips the file with the reason while it is off, because FFmpeg writes no Original flag
  into those formats, so the run used to report a change the file did not keep. The track editor
  says so as soon as you check the flag.
- **Tasks — A copy of a MOV that would lose a track's language skips the file with the reason.** A
  MOV that another program wrote can hold a language that QuickTime's own list does not have, such
  as Filipino as `fil`, and every task that writes a MOV again with FFmpeg wrote that track with no
  language. Such a task now skips the file with "A MOV file cannot hold the language code "fil".
  Convert this video to MKV first", and Edit Tracks makes an MKV, which keeps the language, while
  Convert Unsupported Videos to MKV is on.
- **Tasks — A task's row in the Task Monitor says only what is news.** Check Keyframe Gaps and Check
  Browser Stream Skips no longer repeat their limit, which the row's own line says, or count the
  video's keyframes; Find Audio Start Offsets and Find Video Start Offsets no longer repeat the
  minimum; Upload Files and Upload Subtitles say "Uploaded" without the file name the row already
  shows; and Rebuild Frame Count Metadata, Cover Burned-in Subtitles, and Remove Empty Title Folders
  leave out a plain count or a line their summary already says.
- **Tasks — Only Edit Tracks puts the sentence about Convert Unsupported Videos to MKV in a run's
  log.** Mark Commentary Tracks and Set Languages of Undetermined Audio Tracks, which have no such
  option, say why they skip a file in their own words, and the sentence that names the option goes
  to the debug level there.
- **UI — The Task Monitor gives a finder's related files a tab of their own.** A finder that lists
  files beside what it found, such as the Changed files of Check Files Against Checksums or the
  Season peer files of Find Abnormal Episode Size, counts them under a tab named by that word
  rather than under Intact or Normal, as the results grid already shows them.
- **Tasks — A task that goes on from its place ends a run its time limit stopped as Canceled.** Rebuild
  File Added Dates, Rebuild Episode Matches, Save Posters, Fetch Other Orders, Record Trash Moves,
  Mark New Subtitles as Checked, Restore Watch History After Renames, and Find Unrecorded Trash
  Files when it records or deletes say what the run did and that the next run goes on from there,
  such as "Rebuild File Added Dates stopped at its time limit of 30 minutes after the File Added
  date of 153,110 files changed, and the next run goes on from there.", rather than failing.
- **UI — An advanced option a run changed shows with the other options in the Task Monitor.** The
  Settings panel keeps an advanced option under More Options only while it holds its default, so a
  Rename from Template run that renamed title folders shows Rename Title Folders: On at once.
- **Library — The Year a title shows follows the Year field's order in Metadata Priority.** A title with
  no year of its own, from an app, a media server, an NFO file, or its folder name, shows the year of the
  provider the Year field puts first, TheTVDB or TMDB, and the release date beside it comes from the
  same provider. Until now it always took TheTVDB's year first. A provider the Year field does not use
  gives no year. Nothing changes until you put TMDB before TheTVDB, for the Year field or in the main order.
- **Library — The TVDB ID and TMDB ID columns show the ID of a match a search found.** A title that TheTVDB
  or TMDB found by its name, and that has no ID of its own, now shows that provider's ID in the column and
  in the detail panel, as the Year column shows that provider's year. Filters and sorts on the two columns
  still read the title's own ID, and nothing a person did not confirm reaches a rename or an app.
- **Performance — Import Files, Rename Subtitle Files, and Rename Files in Media Manager write down where
  their files go many files at a time.** A moving import and a rename of subtitle files know each new
  path from their plan, so they write down the next 64 files with one wait for the disk, as Move Files
  does, and Rename Files in Media Manager writes down the files of a title together once Sonarr or
  Radarr has suggested their names, rather than waiting for the disk for each file. A rename of 8,000
  subtitle files on a test machine took 45 s instead of 105 s.
- **Diagnostics — A count in the log and on the Events page names its noun in the form the count needs.** A
  line reads "Added 1 library." and "Pruned 12 login attempts." where it read "Added 1 librar(ies)."
  and "Pruned 12 login attempt(s).", in about 430 lines of the log, task logs, and Events messages,
  and a count of a thousand or more is written with commas, as elsewhere in Tabularr.
- **Performance — Move Files and Undo Move write down where their files go 64 files at a time.** Before
  it moved each file, a move waited for the disk twice, once for the run's list that Undo reads and once
  for what Sonarr or Radarr records for the file. It now writes both down for the next 64 files with one
  wait each, and the title folders it owes the media servers with one more, before the first of them
  moves. A move of 51,791 files on a test machine took about 1,390 s instead of 2,240 to 2,720 s, and a
  run that stops still leaves Undo and the records knowing every file it moved.

- **Performance — Undo Move starts at once, however many files it brings back.** The Undo of Move
  Files and Import Files looked up every moved file before its run was queued, which kept the page
  waiting and the web server's memory growing with the files. The run now looks them up itself when
  it starts, a few thousand at a time. What Undo Move brings back and what it refuses stay the same,
  and a refusal that only the lookup finds ends the run with its reason on the Tasks page.
- **Deploy — Removing the Linux package names a command that deletes only what Tabularr made.** After
  `apt remove`, `dnf remove`, `zypper remove`, or `pacman -R`, the message names
  `sudo bash /var/lib/tabularr-removed/delete-data-root.sh` in place of `sudo rm -r /var/lib/tabularr`,
  which deleted the whole folder. The command deletes your library database, settings, logs, backups,
  and the tools Tabularr downloaded, as the Windows uninstaller does, keeps every file you put in
  `/var/lib/tabularr` yourself and lists it, and deletes the folder only when nothing else is left in it.
  It also lists each folder where your settings had Tabularr keep its database, backups, logs, or other
  data outside `/var/lib/tabularr`, and deletes nothing in it.
- **Deploy — Removing Tabularr from a Mac deletes only what Tabularr made.** The Mac guide's and the
  Homebrew guide's steps to remove everything ran `rm -rf` on `~/Library/Application Support/Tabularr`,
  which deleted the files you put there yourself too. They now run the command the Linux packages name,
  from the app or from Homebrew's server before either is removed, which keeps and lists your own files.
  Homebrew's message after the install names the backups and that command.
- **Deploy — The texts about deleting your data name the backups.** The Windows uninstaller, Setup's
  removal, the Linux packages' messages, and the install guides say that deleting your data deletes its
  backups too, as it always did.
- **UI — A click with a key is written with a plus sign.** Edit Subtitles' hint, the manual, and the
  docs write "Ctrl+click", "Cmd+click", and "Shift+click", as the rest of Tabularr does.

- **Tasks — Edit Tracks edits a MOV.** Edit Tracks, Mark Commentary Tracks, Set Languages of
  Undetermined Audio Tracks, Name Tracks from MediaInfo, Set File Titles from Media Titles, and Set
  Languages of Undetermined Subtitle Tracks take a MOV and keep it a MOV, and a MOV keeps the title,
  the language, and the Default flag they set. A MOV holds only the languages of QuickTime's own list,
  so Tabularr writes German as `ger` there, and holds no Forced, Hearing Impaired, Visually Impaired,
  or Commentary flag. An edit that needs a language or a flag a MOV cannot hold makes an MKV while
  Convert Unsupported Videos to MKV is on, and the MOV is skipped with the reason while it is off,
  as an MP4 that would lose its Default track is. The Edit Tracks dialog says so as soon as you make
  the edit. A copy of a MOV that another program wrote keeps a language that FFmpeg reads under its
  other code, such as `deu` for German. A preset or schedule of these tasks that holds the old
  *Required Extensions* takes MOV too, and one whose list you changed keeps it.
- **Tasks — Embed Subtitles embeds into an M4V, and Convert Subtitle Files and Clean Subtitle Files
  take SSA.** Embed Subtitles puts a text subtitle into an M4V as it does into an MP4, and the M4V
  keeps its container. Convert Subtitle Files and Convert in Edit Subtitles turn an SSA file into
  SRT, as an upload already did. Clean Subtitle Files and Clean in Edit Subtitles clean an SSA file
  and write it back as SSA, and the New Subtitles page counts what Clean would remove from one. A
  preset or schedule of these tasks that holds the old *Required Extensions* takes the new one, and
  one whose list you changed keeps it.
- **Tasks — A schedule whose time came in the 15 minutes before Tabularr started runs once the first
  five minutes after the start have passed.** Before, a restart or an update just after a schedule's time,
  such as a daily library scan's, started that task at once, in the minutes when the first pages load. The
  Tasks page shows when the run starts.
- **UI — Run Task labels Compress Update Backups, Save Watch History, and Export Table View as CSV
  "Tabularr's files".** Its tooltip reads "Works on Tabularr's own files, such as its backups, and changes
  no media file." Compress Update Backups was labeled Modifies, whose tooltip promised a way back through
  the trash, an undo, or File History, which it does not keep, and the other two Adds files.
- **Docs — The Autoscan exclude line on the Staged Files page also leaves out the folder that files wait in
  while they trade names.** The line is now `'/\.(tmp|trash|[0-9a-f]{8}\.trading-names)(/|$)'`. With the
  line before, `'/\.(tmp|trash)(/|$)'`, Autoscan still watched that folder, so replace the line in Autoscan's
  `config.yml` and start it again.
- **UI — A Mac says Cmd.** On a Mac, every tooltip, hint, menu, and message that names the Ctrl
  key, the shortcuts dialog, and Settings → Keyboard now say Cmd, the key that works there, because a
  click with Ctrl held is a right-click on a Mac. The computer you open Tabularr on decides it, not
  the one it runs on, and your own keys stay the same on every computer. Settings → Keyboard warns
  a person on a Mac about the keys of the browsers there. Move to Trash also has Ctrl+Backspace,
  which is Cmd+Delete on a Mac, as in the Finder, and a menu on a Mac names the key held with Cmd,
  such as Cmd+R for Reload. Redo in the Edit step of Edit Subtitles is Cmd+Shift+Z on a Mac, as in
  the Mac's own apps, and Ctrl+Y elsewhere.
- **Settings — A tool download that stops goes on where it stopped.** When the connection drops, you
  stop the run, or Tabularr or the computer restarts, the next Install on Settings → Media Tools
  goes on with what is already here, and the tool's line says how much that is. Before, it started
  from the first byte. The whole file is still checked against the hash Tabularr knows before
  anything of it is used. Install External Tools no longer has a time limit of 30 minutes, so the
  Speech Language Model, about 200 MB, also installs over a slow connection, and a download that
  stands still for a minute still ends.
- **Deploy — The download of an update stops only when it stands still.** Install Update stopped
  after an hour, so the Windows installer, the Mac disk image, or a Linux package that came over a
  slow connection was never installed. A download now goes on as long as it moves, and one that
  stands still for a minute stops with a sentence that says so, which the Last Update line on
  Settings → Status shows. The next Install Update downloads the update again from its first byte.
  On Linux, Tabularr waits for its updater as long as the updater says it is still at work, and
  stops waiting after ten minutes in which the updater said nothing.
- **Desktop — On a Mac, Tabularr comes back from an update the way it was.** Install Update always
  opened a window, also when you started it from another computer. Now a window opens only if one was
  open, the menu bar icon comes back alone if only it was there, and nothing shows if you had quit
  the app while its server ran on. If the new server does not start, a window opens and says why.
- **Settings — A Mac says how much memory Tabularr uses.** Settings → Status and the log give
  the memory of the web server and of the background runner as the physical footprint, the figure
  Activity Monitor shows. The background runner also starts again when it holds memory that PHP's own
  count leaves out, as it does on Linux and Windows.
- **Tasks — On a server with little memory, the tasks that run in the background wait while another
  task runs.** Read Detailed MediaInfo, Read New Subtitles, Read Audio for Subtitle Checks, Rebuild
  Episode Matches, and Save Posters run beside every other task. On a server with 1 GB of memory,
  Linux could end Tabularr or a large move that ran beside one of them. There they now wait until the
  other task has ended, and one that works stops after the file it reads, keeps what it read, and goes
  on by itself later. A task you start never waits for one of them, and one that has waited an hour
  gets a few minutes beside the others. On a server with more memory, nothing changes.
- **Tasks — The run that staged a rejected file offers Allow Again on its row.** After Reject with
  Skip on Later Runs, the file's row in the run that staged it offers Allow Again for as long as the
  task passes over the file, so the file can run again without first waiting for a later run to skip
  it. The button leaves that row in every open tab once Allow Again on any run, or Return to Staged
  Files on the Trash page, lets the task process the file again. Reject's question now names that row.
- **Tasks — Staged Files and the top bar read at most once a second while a fast run stages files.**
  While a run stages several files a second, an open Staged Files page reads its list at most once a
  second and once more when the run stops staging, and a hidden tab reads once when it is shown
  again, so many open tabs no longer read the list for every file.
- **Tasks — Staged Files keeps up with a fast run without holding up the page.** A read of a long
  list costs the browser and the server about a third of what it did, and while you turn the wheel,
  scroll, or type, the list waits until half a second after you stop before it reads again, so a
  wheel turn and a typed letter are answered at once.
- **UI — A conversion's report on Staged Files leaves out the sentence about its sizes.** The row
  shows both sizes, so the report of Convert to MKV, Convert to MP4, and Remux there no longer repeats
  them as "4.49 GB to 4.47 GB, about the same size". The task monitor, which shows no sizes, keeps it.
- **UI — The Metadata Matches page reads its counts again when it reconnects.** The heading, the
  views' counts, and the Matches list read again once when a page reconnects to Tabularr, such as
  after a restart, so they no longer show the counts from before. The open card, the place on the
  page, and the focus stay as they are.
- **UI — People Count, Distinct Role Count, and Credited People count the cast a title's page shows.**
  They added up the people of every source, so a title whose cast Plex, TMDB, and TheTVDB each gave
  counted more people than its page shows, and they went on counting the cast of a media server that is
  turned off. They now count the cast of the one source the page shows, and the people credited on the
  file's own episodes or tracks as before. The column, its filter, its sort, and an export give the same
  number, which changes when you turn a connection on or off, change Metadata Priority, or put another
  source first for a title.
- **Processing — Split Multi-Episode Files looks for every sign of a break by itself.** Where it finds
  no black screen and no chapter mark near a cut, it now reads that stretch once more for a nearly
  black screen during a silence, such as a dark gray card or a black screen with a logo, and then for
  a scene change during a silence, and cuts there. A nearly black screen while the sound goes on is
  not taken as a break, because it is most often a dark scene, except in a file with no sound. The
  parts wait in Staged Files unless Finished Output is Install, and the file's row says where it was
  cut and at what, such as "Cut at 11:19, at a nearly black screen." A file in which it finds none of
  these is not split, and its row names the time near which it found nothing, names a nearly black
  screen it did not take because the sound goes on, and says how to cut the file yourself.
- **Processing — Allow Unconfirmed Cuts is now Split Evenly When No Break Is Found.** It decides only
  whether a file in which the task finds no break is split into equal parts, such as in half for two
  episodes. It is off by default, and every preset, waiting run, and settings file that had it on keeps
  it on. Scripts that call the API still name it `allow_unconfirmed_cuts`.
- **UI — A row of Staged Files reads from its top, with the file name first.** The file name, the
  checkbox, the size, the date, and the buttons all start on the row's first line, however tall the
  row is. The file name comes first with more room, and the task, its run, and the tags stand under
  it. The reason a file needs a look now shows in the row, so you no longer open Outputs to read it,
  and a file that Wait When Unsure kept gives only the reason, such as "The cut at 10:28 can be in a
  dark scene.", while the task monitor keeps the whole sentence.
  The percentage and the bar show only where the new file's size differs by more than 1 percent, and
  the date has a column and a heading of its own. A file that a run is installing right now stands above
  the list under Being installed now, so the number on each chip is the number of files under Waiting
  for approval. A task's long name stays inside its column and its chip.
- **UI — Edit Cues stays quick with a long subtitle, and a video keeps its place when you choose another
  of its subtitles.** The table of cues draws only the rows near the screen, so opening it, scrolling,
  typing, and the first edit no longer take longer the more cues a subtitle has. The buttons, the keys,
  the waveform, and the warnings work on every cue as before, while the browser's own search finds only
  the rows near the screen, so use Find Next to search the whole subtitle. In every step of Edit
  Subtitles that shows a video, another subtitle of the same video now shows on the video where it
  stands: it plays on if it played, with your volume, speed, and quality, and a video that is being
  converted for the player is not converted again.
- **UI — Every other list of Edit Subtitles stays quick with a long subtitle too.** Clean, Fix, Convert,
  Cover Burned-in Subtitles, Basic Sync, Sync to Audio, Label, the preview beside the list, and the
  comparisons in Staged Files and File History draw only the rows near the screen when a list is long, so
  a subtitle of 30,000 cues opens, scrolls, and plays with its video as a short one does. The chips, the
  buttons, the keys, and the counts work on every row, and Apply never depends on what is drawn. The
  browser's own search finds only the rows near the screen of such a list.
- **UI — An open Edit Subtitles dialog goes on with the file that replaced its video.** When a task, Sonarr,
  or Radarr replaces a video while the dialog shows it, each subtitle keeps your choices, and a video that
  plays goes on from the same moment. Your edits are saved into the new file as long as the subtitle holds
  the text you edited. When it holds other text, or is gone, nothing is saved over it, and the step shows
  your edits with the reason and a button that copies them.
- **MediaInfo — MediaInfo History keeps the MediaInfo of a video that an upgrade under another name
  replaced.** It kept it only for a file that was replaced at its own path, so Compare had nothing to show
  for such an upgrade.
- **UI — Season / Disc + Episode / Track shows every episode of a file.** A file that holds
  S02E18 and S02E19 showed 2 x 18 and now shows 2 x 18-19, or S02E18-E19 in the style of that name. A
  file of episodes 18 and 20 shows 2 x 18, 20, and one of two seasons names both. The side panel,
  Compare, and Copy show the same, and the sort, the filters, and the column's header stay as they
  were.
- **UI — Three columns name the episode or the track instead of an entry.** Files on This
  Entry is now Files on This Episode / Track, Media Files on This Entry is Media Files on This
  Episode / Track, and Items on This Entry is Items on This Episode / Track. They count what they
  counted before, and every saved preset and header stays as it is.
- **UI — A file that was only moved or renamed keeps its version number.** File History gave
  each place the file had been a number of its own, so a file that was renamed twice and never
  changed was at v3. Its rows now share one number, a version a restore brought back has the number
  it had before, and the number of versions at the top is the one File Versions shows in the Media
  Table.
- **Connections — The connection dialog says what each choice of Scan Requests and Details to Keep
  does in their open menus.** Each option is described under its name, for the connection's own type,
  and Off says what the app misses. The setting Preset Descriptions in Menus describes its options
  the same way.
- **UI — The built-in column preset is called Built-In Columns.** It was Default, which is
  also the badge of the option a setting starts with. The Columns menu, Default Column Preset, and
  the messages about it use the new name, and a preset of your own with that name stays beside it.
- **Settings — Four settings have clearer names.** Parallel Enrichment is Read Connections While
  Reading MediaInfo, and Parallel Enrichment Processes is Connections Read at Once. Auto-Scan Folders
  with Changed Files and the Auto-Trim Limit of Repair Duration Mismatch take a capital letter after
  the hyphen. The settings search still finds each by its earlier name, and no saved value changes.
- **Diagnostics — An Events row about something slow says what was slow.** "A page took longer than
  expected to respond." is now the name of the page, such as "The Staged Files page took longer than
  expected to respond.", or what a page was doing for you, such as "Starting the video player took
  longer than expected." A request that only starts a task says so, such as "Starting to empty the
  trash took longer than expected." What nobody waits for, such as the request a closed player leaves
  behind, stays in the log and is no longer an event.
- **Settings — A dropdown on a Settings page says what each option does in its open menu, and its
  default option shows Default.** Time Display, Long Name Handling, Wrap, Default View Mode, Folder
  Row Style, Working File Location, and Update Channel describe each option under its name, as
  Detailed MediaInfo did, and the settings search still finds a row by those words. Long Name
  Handling's Automatic says what it picks on this computer. The default option of every Settings
  dropdown shows a Default badge, on the line of the option's name, so Detailed MediaInfo's
  Automatic shows Default in place of Recommended.
- **Settings — The Health row of Status names the connections that do not answer.** It reads
  "Lidarr and Bazarr are unavailable" with one sentence of when each stopped answering, and a help
  icon says what fails until they answer. What each check found stays on Settings → Connections.
- **Settings — Copy Formats from Sonarr and Copy Formats from Radarr stand at the top of Naming
  Formats.** They were Pull Sonarr and Pull Radarr on the first format of each, and the section now
  says what a format with Automatic checked does.
- **Settings — The Metadata Enrichment section of Scanning is MediaInfo and Matching**, because it
  decides which files MediaInfo reads and which Tabularr matches. Auto-Expand Columns and Title
  Folder Auto-Expand Depth take a capital E, the Media Panel section says the panel opens above the
  table, and the Updates card puts the sentence about a build newer than the newest release on a
  line of its own.

- **UI — A message about a task, a setting, or a page draws the names it holds as names.** A
  reason on a run's row and in the Task Monitor, an Events message, a health issue, a callout, a
  task's description in Run Task and in File History, an option's description, the list of a
  confirmation, and the purpose of each tool on Settings, Media Tools set the name of a control, an
  option, a page, or a task apart from the sentence around it, as a page's own text does, such as
  Settings → Media Tools → Custom Executable Paths after a tool that cannot run. A tooltip, the
  settings search, a log file, and the command line write the same words plain, and the search of
  Run Task finds a description by the words a person reads.
- **Tasks — Fix Subtitle Files fixes WebVTT files by default.** Required Extensions is `srt` and
  `vtt` at its default, so a run finds the WebVTT files it writes back as WebVTT without a person
  adding the extension. A preset or a schedule saved in 0.2.0 or earlier that holds `srt` alone
  holds it because Run Task saved every value it showed, so it now takes `srt` and `vtt` too. One
  saved with any other list of extensions keeps that list.
- **UI — The Tracklist names each release of an album other than the album's own.** The songs of
  another release, such as a deluxe edition in the same album folder, come under a row that names
  the release by its album tag, or by its MusicBrainz release ID when the songs hold no album tag.
- **MediaInfo — A correction of how Tabularr reads a song's music tags reaches every song by
  itself.** Each song keeps the music tags MediaInfo gave, so when a later version reads them
  differently, the background runner works out the song's values again from what it kept, with no
  new read of the file.
- **Tasks — Picture subtitles are called image-based subtitles.** Every page and guide that said
  picture subtitle, such as the manual pages of Convert to MP4 and Repair Duration Mismatch, says
  image-based subtitle, as Edit Subtitles already did.
- **UI — The waveform of Edit Subtitles reads the sound in the background, in the subtitle's
  language, and says how far it has got.** The first read of a video's sound runs in a process of
  its own, so every other page of Tabularr answers while a long film is read. It reads the audio
  track in the subtitle's language, or the default track when none is in that language, and the
  strip says how many of the video's minutes it has read. Stop, Hide Waveform, closing the dialog,
  or leaving the page stops the read and keeps nothing, while a second tab that waits for the same
  sound shares the one read and keeps it going. A video with no audio track says so, and a read
  that ends on an error says that the sound could not be read rather than wait.

- **Processing — Most Space for Audio Readings holds the speech profiles and the waveforms
  together.** The setting is one space for both, and past it the least recently used of either is
  deleted first, where each had a space of that size of its own.

- **UI — The preview panel of Edit Subtitles marks the cue being spoken in blue.** The line of Sync to
  Audio that the video plays from has the same blue, which marks the place of the video in Edit Cues as
  well, so it no longer looks like the teal of a selected cue.

- **UI — A change in Edit Cues draws again only the rows it changed.** On a subtitle of 3,000
  cues, a change takes about a third of the time it took, because the other rows stay as they are.

- **Tasks — The highlighted reason of a file names its cause.** A file whose tracks were all left
  for one cause shows that cause as its reason, such as "Tesseract's English model is not
  installed", with the step to mend it below, in place of a general line such as "No picture
  subtitle track of the video can be converted". A general reason now stands only where the tracks
  were left for different causes, and it says how many. A file skipped because a tool cannot run
  names the tool, such as "mkvmerge is not installed, or not on this machine's PATH", in place of "A
  tool it needs cannot run", and it is blocked, so Retry Blocked runs it again once the tool runs. A
  subtitle task whose mkvmerge has no file at the path Settings → Media Tools gives for it blocks
  each MKV file as "mkvmerge cannot run" with that reason below, where it failed the file as "Could
  not read the subtitle tracks". Add SRT Files from Image-Based Subtitles, Set Languages of
  Undetermined Subtitle Tracks, Set Languages of Undetermined Audio Tracks, and Mark Commentary
  Tracks read this way.
- **Settings — A tool's version on Media Tools stands beside Up to date, not in its status.** A tool
  Tabularr installed reads "Ready, installed by Tabularr", and its version stands on the right, as
  "Version 2.0.4, up to date.", or above *Update* when a newer version waits, where the status read
  "Ready, installed by Tabularr 2.0.4" as if the number were Tabularr's. A copy whose version Tabularr
  does not read still says "Up to date." alone.
- **Tasks — Names in a task's reasons and in the Tool Status lines are set in semibold.** The
  name of a button, an option, a page, or a task inside a file's reason, a run's closing sentence,
  an Events message, and the lines of Settings → Media Tools reads in the medium weight a dialog
  gives a name, as Install, Tesseract, and Settings → Media Tools are in "Press Install beside
  Tesseract on Settings → Media Tools".

- **Deploy — Install Update on Windows Desktop installs the update after Windows asks.** It used to
  download the installer and leave it for you to run. It now starts it through Windows'
  administrator prompt, and when you choose No, nothing is installed and the Updates card says so.
  Tabularr and its tray icon start again after the update.
- **UI — The Updates card has one Install Update button, with a sentence that says what it does.**
  The sentence under the button says how this installation installs the release before you choose
  it, and the button no longer names the version, which the Latest Release row shows.
- **UI — Install and update commands stand one a line in a block with a Copy button.** Each command
  on the Updates card and on the pages that say how to install tools is a line of its own, the Copy
  button copies all of them, and the notes about them open from the help icon beside them.
- **Processing — Repair Text Errors repairs more of what OCR misreads in English.** Fix Subtitle
  Files, Fix Embedded Subtitles, and the New Subtitles page's Text errors alert now take the same
  list of repairs as Add SRT Files from Image-Based Subtitles, from one place, so a subtitle that a
  person or another program read with OCR gets them too: `[ON TVI:` becomes `[ON TV]:`, `I'l` and
  `I'lll` become `I'll`, `Hey!1l` and `youl!` get their exclamation marks back, `yOu` becomes `you`,
  `S0` becomes `So`, `l1` and `1t` become `I` and `It`, `I'am` becomes `I'm`, `itis` and `ofthe` are
  two words again, `Dont` and `didn . t` get their apostrophe, and `lcan't` becomes `I can't`. Each
  changes only text that no correct subtitle holds, so `li'l`, `Hell!`, `McOwen`, `S0 E1`, `cant`,
  and `Ill` stay as they are.
- **Processing — Repair Text Errors repairs what OCR misreads in French, Swedish, and Spanish, and
  follows the language a subtitle reads as.** Fix Subtitle Files, Fix Embedded Subtitles, the New
  Subtitles page's Text errors alert, and Add SRT Files from Image-Based Subtitles now write the
  French `ll` and `lls` as `il` and `ils`, with a capital where they open a sentence, `Ily a` as `Il
  y a`, `lci` as `Ici`, `Je I'ai vu` as `Je l'ai vu`, `Ca va` as `Ça va`, and `Ft` as `Et`, the
  Swedish `SOm` as `Som`, a zero inside a Swedish or Spanish word, as in `s0y`, as an o, and the
  Spanish `iVamos!` as `¡Vamos!`, while names such as `iPhone` stay. A subtitle gets the repairs of
  the language its text reads as, whatever its name says, so an English subtitle named `.fr.srt`
  gets the English repairs, and the name decides only where the text is too short or too mixed to
  tell. The Text errors alert follows the same rule, so a short subtitle named `.en.srt` shows the
  text errors Fix repairs in it, and the same text named `.fr.srt` shows none. A short subtitle
  whose name says no language gets no repairs of what OCR misreads, where it got the English ones.
- **UI — Timing unclear and Too few lines show only until the subtitle is checked against
  the audio.** On the New Subtitles page, a comparison with a subtitle track inside the video that
  is not sure says nothing once Tabularr has checked the subtitle against the audio, whatever the
  check found, on the row, in the green check's tooltip, and in any alert's tooltip. While the
  check has not run, as when Check New Subtitles Against the Audio is When Asked, the note stays,
  and a comparison that found an offset or a change of speed stays either way.
- **Tasks — Staged Files opens each SRT file that Tesseract read from its own row, and copies where
  a waiting file is.** Under Outputs of an Add SRT Files from Image-Based Subtitles row, Edit Cues
  sits in the row of each SRT file and opens that file in the Edit step of Edit Subtitles, in place
  of Open in Edit Subtitles in the header, while Clean, Fix, Retime, and Cover keep theirs. The copy
  button of a file that waits copies the path where it is now, in the hidden .tmp folder, and its
  tooltip names the path Accept installs it at.
- **Backup — The update after a restore on a gate page starts from the restored backup.** After
  Restore Backup on the This Data Comes from a Newer Version page or on the page of a database that
  does not open, the update that brings the backup up to date makes no second copy of it before its
  first step, as after a restore on Settings, Backups, because the backup it restored is already a
  copy from before the update. On a library of 22,000 files the app opened 5 seconds after the press,
  where it took 10.

- **Tasks — The Live and Dry Run switch of Run Task sits in the footer.** It sits left of Cancel,
  beside the buttons that run, with a thin line between them, so you choose a dry run once you have
  filled in the options without going back to the top of the dialog. A preset still saves it, and
  the preset editor keeps it where it was.
- **Tasks — The recently used tasks of Run Task read as one panel.** Each row on the Recently Used
  tray takes the tray's faint accent wash and its accent edge, in the light and the dark theme, and a
  row under the pointer is still a step stronger.
- **Tasks — Check Actual Subtitle Language tells a blank subtitle apart.** A subtitle with no cues,
  or whose every cue holds only spaces, zero-width spaces, or markup, such as the blank track Add
  Blank Forced Subtitle Tracks adds where the subtitles are burned into the picture, reads "The
  subtitle is blank, so it has no language to check" and is counted under Skipped rather than
  Blocked, and the language of its text is not read. Beside other subtitles, a blank one leaves the
  result the others give and gets a line of its own, such as "Track 2: The track is blank, so it has
  no language to check". The Track Editor counts a blank track any tool made as it counts the one
  Tabularr adds, and New Subtitles shows such a subtitle as Blank subtitle in place of Language
  unclear.

- **Settings — Your libraries and connections are kept in one place, the database.** A change on
  the Settings → Libraries or Settings → Connections page is saved at once and stays saved, and a
  start no longer reads config.json to bring them up to date, which took several seconds whenever
  config.json had changed. Held Libraries on the Settings → Status page and the list of connections
  missing from config.json on the Settings → Connections page are gone, because a library or a
  connection now leaves only when you remove it. A restore brings back the libraries and the
  connections of the backup, and each connection keeps the changes you allow it today. A connection
  an earlier version stopped using without showing it, because it left config.json or its
  connection ID was given to a connection of another service, comes back turned off and with its
  data, so the Settings → Connections page lists it and Delete Connection removes it, and the
  Events page names it.
- **UI — A preset or rule you add from Templates takes each later fix of its template while you leave
  it as it is.** A column, filter, or style preset added from the Templates tab, each starter preset,
  an Edit Tracks preset added from its Templates, and an Auto Tagging rule added from Starter Rules or
  saved unchanged from Start From now take the template's new form when an update ships one. Each one
  takes the template's new name too while it still has the template's name and no other preset of its
  kind, or no other rule, has the new one, and a rule keeps its On switch and its tags. A rule follows
  its starter rule even when an update gives the starter a new name. A preset or
  rule you change in any way, its name or its description included, keeps what you saved from then
  on, even when you set it back by hand, and so does a duplicate of a preset, so an Edit Tracks preset
  you renamed no longer takes the fixes of its template. The update finds the copies you saved before
  it that still match a form their template had, and those follow too.
- **Tasks — A task writes a small file on a nearly full disk, and the message about free space gives
  sizes you can read.** Tabularr keeps 256 MB free beside each output a task writes, but an output
  whose estimate is under a hundredth of that, about 2.6 MB, such as the SRT file of Add SRT Files
  from Image-Based Subtitles or the cover of Cover Burned-in Subtitles, now needs only its own size
  free. An output that holds more than its source is estimated at all it holds, such as a song with
  the cover Embed Cover Art in Music Files adds or a video with the subtitles Embed Subtitles adds,
  so a small estimate never lets a larger output fill the disk. A larger output that does not fit is
  refused with a message such as "The disk of /srv/media/Movie (2020)/.tmp has 299 KB free, and
  Tabularr keeps 256 MB free beside each output it writes, so the output of /srv/media/Movie
  (2020)/Movie (2020).mkv, about 1.2 GB, was not written."
- **UI — A value Tabularr is working out again shows faded, and a filter leaves its file
  out.** After an update that changes how Tabularr works out a file's length, frame count, overall
  bitrate, video bitrate, a track's start, length, or Language Normalized, or an audio track's
  ReplayGain or Bit Rate Mode, Tabularr works the value out again for every file in the background, newest files
  first and never while a library scan runs, without reading the files again. Until then the table
  shows the stored value faded with a tooltip and sorts it after every other value, and a filter, an
  Auto Tagging rule, and a Folder view count leave the file out of the rule and of its opposite, with
  a line under the path bar that says how many files wait, and an Auto Tagging rule's preview says
  how many of its unknown titles wait. A task works the value out on the spot. An Opus track's Bit
  Rate Mode comes from its encoder options, in a Matroska file and in an Ogg file alike, and the fields that a read by a version older than
  0.1.0-beta kept under Misc, such as Bit Rate Maximum and Buffer Size, move to their own columns.
  On a library of 134,000 files the update spends about half a second on these values, where it
  spent about 1.6 seconds.
- **Tasks — Find Low Bitrate for Resolution puts off a file whose bitrate waits for Tabularr to read
  which program wrote its statistics tags.** The file is listed under Deferred with what to do, and
  Retry Deferred checks it once Tabularr has read the writer, where the run used to take the file's
  overall bitrate less its audio in its place.
- **Library — A file's History lists its own versions, then the other files of each episode it
  holds.** Two copies of one episode shared one History, which numbered each copy as a version of
  the other. Each file now has its own line of versions, and below them each other file of the
  same episode, film, or extra has a section of its own, such as Other Files of Episode S01E02,
  without a version number. A file renamed to another episode still lists the other files of the
  episode it left, with a note that an earlier version of it was there. The update gives each file
  its own line once, and the running time of a title, its file counts, Library History, and the
  Episode Matching card still count each episode once.
- **Library — A copy of an episode or a film that Tabularr finds later has a line of versions of its
  own as well.** A second copy a scan finds, a file Sonarr puts on an episode that holds another
  file, the files a merge of two titles brings in, and each part Split Multi-Episode Files cuts now
  start their own line, and their History lists the other copies under Other Files of Episode
  S01E02. A file that replaces another of its episode continues that file's line, and a subtitle
  stays with the copy whose name it starts with.
- **Library — Two copies of a film's trailer or featurette have a line of versions each.** An
  extra, such as `Trailers/Teaser.mkv`, could hold only one line, so a second copy in another
  container, `Trailers/Teaser.mp4`, counted as a version of the first. Each copy now has its own
  line of the one extra, and its History lists the other copy under Other Files of This Extra. A
  copy renamed to another extra's name joins that extra, a copy renamed while the other copy stays
  takes an extra of its new name, and a lone trailer renamed keeps its extra. The update gives each
  copy its own line once.
- **Library — A subtitle, an NFO file, or a poster has a line of versions of its own.** A side
  file rode the line of its video, so a video's History listed its subtitles and its NFO file
  among the video's own versions. Each side file now has a line of its own that goes with its
  video, so a video's History lists the video's versions alone, and the side files under Other
  Files of Episode S01E02. A subtitle whose name starts with neither copy of an episode goes with
  the episode and not with one copy, a subtitle of a video that no episode holds yet, such as one
  named by its air date, moves onto the episode with the video once Sonarr places it, and a
  subtitle that Join Video Parts or Extract Subtitles writes goes with the video it was made for.
  A person's check of a subtitle and its row on the New Subtitles page stay where they were. Two
  identical subtitles of two episodes renamed in the same second no longer make one episode's
  History list the other episode's files. The update gives each side file its own line once.
- **Library — An audio track that Extract Audio writes beside its video has a line of versions of
  its own.** A video or audio file a task added beside its source was listed in the source's History
  as a later version of the source. It now starts a line of its own on the same episodes, the same
  film, or the same extra, and the source keeps its History, its subtitles, and a person's checks.
  On a folder that ignores the case of letters, a subtitle whose file name differs from its video's
  only in case, such as `show - s01e03.en.srt` beside `Show - S01E03.mkv`, goes with that video, as
  a scan already treats it. The update does both once for the files already in the library.
- **Library — A whole album in one audio file holds each track its cue sheet lists.** An album
  ripped to one FLAC or APE file with a cue sheet beside it linked to one track at most, so the
  album showed one song. The file now links each track the sheet lists, in order, the tracks the
  sheet adds take their titles from it, and the cue sheet goes with the file. A cue sheet beside one
  file per track changes nothing. The update links the whole-album files already in the library.
- **Library — Two releases of an album in one folder each keep their own songs.** When an album
  folder holds two releases of the album, such as the original and a deluxe edition, two songs with
  the same disc and track number shared one track, which showed one title for both. The song of the
  release that holds most of the album keeps the track, and the other song gets a track of its own
  with its own title, so the Tracklist lists both. Lidarr still reads the album's own release. The
  update gives each such song its track.
- **Performance — A filter on an episode field that most files match loads faster in Folder
  view.** A rule such as Episode Number is not empty read every episode link again for each folder
  of the page, in an order that made each read slower as later files of old episodes arrived. It
  now reads them in an order that stays quick, about a tenth faster on a large library.
- **UI — The path bar names a title's folder only when another title would read the same.** The last
  part of the path bar shows the folder name rather than the title only when another title of the
  same kind and the same year has that title, as two copies of one movie do. The movie Zodiac (2007)
  reads "Zodiac", where it read "Zodiac (2007) {tmdb-1949}" because an album named Zodiac exists.
- **Library — The Title History leads each line a run wrote to that run's log.** A merge that a library
  scan makes after another app moved the files, such as Lidarr renaming an artist folder, says "Found
  by Library Scan", and a folder that a task renamed or moved names the task, such as "By Rename Title
  Folders to Match Media Manager", each with *View Log* for the run. Every other change Tabularr makes
  during a run, a move of a media location included, names the run the same way. A line whose run was
  deleted keeps its words and says Tabularr where it named the run.

- **Tasks — Accept Staged Output's reasons on the Tasks page are clearer.** A refused Accept names
  the Staged Files row and the first part of a join rather than "the row" and "part 1", and says
  "a file that Accept moves" rather than "a file the install moves". When the trash could not take
  a file, or a file could not be moved into place, the row now says that the Events page says why.
- **UI — In the dark theme, the current page's wash in the top bar is teal.** It read as a blue
  beside the teal wash of the Filters box, and now has the same teal. The light theme is unchanged.

- **Tasks — A name Tabularr gave a preset, a system schedule, or a trigger follows its task's name.**
  A preset saved without a name, such as "Preset - Sync Subtitle Files - 20261217-120000", a system
  schedule, and a trigger that still has the name the trigger wizard offered, such as "Sonarr: Sync
  Subtitle Files 2", now take the task's new name whenever an update renames the task, when
  Tabularr starts. A preset without a name was left with the old name before. A name you typed is
  never changed. A preset or a trigger in a settings file carries the same, so an import of the
  file matches the one here that took the new name.
- **Deploy — The .deb and the .rpm recommend bzip2, and the Arch package lists it as an optional
  dependency.** The speech language model that Set Languages of Undetermined Audio Tracks can use
  comes as a .tar.bz2, which a minimal Debian could not unpack. A normal install now brings bzip2,
  and the report an install prints names it with the command that installs it when it did not
  arrive, as on a system that installs no recommended packages.
- **UI — The Rotten Tomatoes ratings sit on a dark gray square.** The detail panel's RT Critics and
  RT Audience ratings drew their red logos on a dark red square, which the tomato and the popcorn
  were lost on. Both squares are now a neutral dark gray, as Trakt's is.
- **UI — The Filters and Libraries boxes of the media toolbar take a faint wash while they narrow
  the table.** Beside their highlight edge, they take a faint wash of the same color, the amount
  the top bar gives the current page, so a box that narrows the table reads as on. Styles and
  Columns look as before.
- **UI — The Bitrate column of the Video group shows the bitrate Find Low Bitrate for
  Resolution compares.** Where MediaInfo's own figure for a video is not the stream's, such as the
  encoder's target of a short clip or the statistics tags a file kept from the file it was made
  from, the column showed that figure while the task worked out another. The column now shows,
  sorts, and filters by the task's figure, so a sort by it lists the low files the task lists, and a
  cell whose figure is not MediaInfo's own says in its tooltip where the figure comes from. The
  update stores the figure of every video track once, which took under a minute on a library of
  700,000 files, its backup included.
- **Library — A scan takes Musepack, Speex, TAK, OptimFROG, M4B, AIFF-C, and DSF files as music.**
  Files ending in `.mpc`, `.spx`, `.tak`, `.ofr`, `.m4b`, `.aifc`, and `.dsf` are in the built-in
  `audio` group, so a scan of a music library puts each into its album, and Write ReplayGain Tags
  and Embed Cover Art in Music Files reach it. An `audio` group you changed yourself stays as you
  set it. FFmpeg cannot decode OptimFROG or a TAK file that TAK 1 wrote, so every task that decodes
  audio skips such a file with that reason, while the tasks that write tags and cover art still
  change it.
- **Tasks — Write ReplayGain Tags and Embed Cover Art in Music Files write DSF files.** The tag of a
  DSF file goes at its end, where its header points, and the samples are copied byte for byte.
- **Tasks — A system task's count shows under its results bar, as a user task's does.** On the Tasks
  page a system task, such as Library Scan, Save Posters, or Get Recent Changes from Managers and
  Servers, now writes what it did under its results bar in the same words as a user task, as "1 of
  12 titles changed", "32 posters saved", or "No changes needed", and while it runs toward a number
  it knows, as "3 of 12 checked", a count that moves with the run on a page left open. A Library
  Scan counts the files its walk has checked there while the walk runs, and counts new files apart
  once it ends, so a first scan reads "3,181 files added"
  and a scan that finds both reads "3 of 3,181 files added; 5 changed". The line under the task's
  name keeps only what the results do not say, such as which connection did not answer, and no
  longer starts with "Completed". Notifications and the Events page still read the whole sentence,
  and a run that has nothing more to say names its task there, as "'Measure Folder Sizes' finished:
  7 data folders measured.". Runs that finished before this update show as they did.

- **Library — Tabularr asks Plex only about the Plex libraries it reads.** A scan and Get Recent
  Changes from Managers and Servers asked Plex what changed in every Plex library, also in the
  libraries that hold no folder of a Tabularr library, which on a Plex with 20 libraries was 20
  requests or more for each read. They now ask only about the Plex libraries with a folder that a
  library path in Tabularr covers, in whole or in part.
- **Tasks — Choose Parts, Keep Tracks, and Choose New Tracks say what Apply does with an item you
  change.** A part or a track whose box you check or uncheck reads, for example, Joined when you
  apply or Removed when you apply in place of the task's reason, which comes back when you set the box back. The
  line that asks you to change something before Apply is a hint now, and only Keeping every track
  leaves the original as it is is in the warning color.
- **Tasks — The Staged Files page opens however many files wait.** It reads only the files of the
  page it shows, so with 20,000 files waiting it opens in under a second, where it ran out of memory
  and showed no file before.
- **Tasks — Write .plexmatch Files and Remove .plexmatch Files name their option Scan Series in
  Plex.** The option was Refresh Series in Plex, but it sends Plex a library scan of each series
  folder and no metadata refresh, and that library scan puts the episodes at the numbers the file
  gives, for a series Plex already holds and for one it does not hold yet. Its descriptions, the
  reason a series waits with an emptied file, and the run's lines say so, and presets and schedules
  keep their value of the option.
- **Tasks — A title that Check Modification Time put off says why in one sentence.** Its row in the
  task monitor reads, for example, "Deferred: Castle.en.srt is in use, because it was modified 599
  seconds ahead of this server's clock, so it is taken as still being written.", and every reason
  of the check says "seconds" where it said "s".
- **Library — The Library Scan names a folder that is no longer on disk only when it marked files
  missing there.** A folder that held no file Tabularr indexed, such as the old folder of a title
  the library already followed to its new folder name, is no longer named in the closing sentence,
  which said that the files indexed under it were marked missing.
- **Tasks — Clean Subtitle Files can wait in Staged Files, as Fix Subtitle Files does.** With
  Finished Output at Always Wait, it cleans a copy of the subtitle, the copy waits in Staged Files,
  and the subtitle stays as it is until you accept the copy. Open in Edit Subtitles, in the row's
  Outputs, opens the Clean step on the original with the run's options. At Install, the default,
  it cleans the file where it stands as before.
- **Tasks — Fix Audio Sync Delay starts at Wait When Unsure.** If you never set its Finished
  Output, a fixed file whose audio delay only one of mkvmerge and MediaInfo reads now waits in
  Staged Files with a sentence that names the track and the reader, and every other fixed file is
  installed at once, as before. A preset, a schedule, or a run that sets Finished Output keeps its
  value, and Finished Output on Settings, Tasks no longer decides it for this task, as it does not
  for Split Multi-Episode Files and Join Video Parts.
- **Diagnostics — The memory panel names the run each task worker holds.** A task worker's row reads
  "Task worker: Library Scan (run #45934)" where it read "Task worker task #45934", also while the
  worker is still starting its run and for a run of a script task that was switched off while it
  runs, "Task worker: between runs" for a worker that has finished its run and not yet taken the
  next, and "Task worker: run #45934" for a run whose task name cannot be read. Its tooltip says that
  a task worker runs one queued task at a time and ends when no queued task is left for it, and the
  debug line written at the end of each run says that its peak is PHP memory, writes the PHP memory
  limit in the same units as the peak, such as 768 MB, and says that the whole process used more.
- **Tasks — A task worker loads only the task it runs.** Each run's process now reads the definitions
  of the tasks from a file the web server and the background runner write when they start, and loads
  the class of its own task alone, so every run starts with about 11 MB less memory. A task that was
  added or changed, a user task included, still reaches the task list, because those two processes
  read every task class as before.
- **Tasks — A task that only reads files no longer loads the library rows of its whole scope first.**
  The Find tasks and every other task that writes no files look each file up as they reach it, so a
  run over up to 100,000 files uses about 100 MB less memory and finishes a few seconds sooner. A run
  over more files looked each file up already, and uses what it did.
- **Tasks — A task that reports by season or title uses less memory on a large library.** Find Mixed
  Release Groups, Find Mixed Resolution, and the other tasks whose results are grouped by season or
  title now group a run's files without a separate record for each file, so a run over 338,529 files
  takes about 110 MB less memory at its peak, and the grouping takes less time.
- **Library — The Delete, Move, and Copy dialogs list 1,000 files and warn of the rest.** The list
  of the files a dialog acts on named the first 50, or 200 of each folder in the Folders and Titles
  choices of Move and Copy, and counted the rest in a line such as "and 301 more files" inside the
  list, seen only after scrolling to its end and hidden while the list was closed. It now names the
  first 1,000, and a warning below the list, which shows whether the list is open or closed, says
  "301 more files are not listed, and they move to the trash too.", or that they are moved or
  copied too.
- **Tasks — Finished Output replaces Auto-accept Output and adds Wait When Unsure.** Install, the
  default, puts a verified new file in place of the original at once, and Always Wait keeps it in
  Staged Files until you accept or reject it, as on and off did. Wait When Unsure installs a new file
  unless the task is unsure of it, and then keeps it in Staged Files with a sentence that says why.
  Split Multi-Episode Files is unsure of a cut at a nearly black screen, at a scene change during a
  silence, or at an even share of the file's length, or of one whose black screen or chapter mark
  lies far from where the cut was expected. Split Multi-Episode Files and Join Video
  Parts still start at Always Wait.
- **Connections — A library scan that reads a whole library is sent at most once per library in a
  run.** Tabularr no longer asks Plex, Jellyfin, or Emby on its own for a library scan of a
  library's own folder, or of a folder that holds one, each time a task or a scan changes something
  there, because either reads the whole library. Such a library scan is sent once, at the end of a
  run, and only where no
  library scan of a title folder reaches the change, such as for a file that lies directly in a
  library's own folder. A renamed, copied, or changed title folder is still asked for as before. A
  request left out is written to the log with its folder and the work that asked for it. A rescan you
  ask for with Ask Connections to Rescan still reaches the whole library.
- **Diagnostics — A Windows path is named with backslashes.** On a Tabularr that runs on Windows, the
  messages on the Events page, the logs, and the closing lines of a run named a path of Tabularr's own
  with forward slashes, such as `C:/media/Movies`, where Settings shows `C:\media\Movies`, and a
  message that named two paths could write one each way. Every message now names a path as Settings
  does. A library on a Windows share, entered as `\\nas\media`, shows as `\\nas\media` in Settings and in
  messages too, where it showed as `//nas/media`. Paths on Linux and a Mac do not change, and a path
  that starts with `//` there keeps its slashes, because it is a path of its own.
- **UI — The media panel shows what a live update changed.** When a sync or a task changes the row you
  selected in the Media Table, such as a new title or a film Radarr let go, the media panel beside it
  now shows the change without a new click. It keeps its open tab, where it is scrolled to, and the
  focus. When the file is no longer in the library, the panel closes as it does when you close it.
  With several rows checked, the open Files or Totals tab of the panel shows what a live update changed
  in a checked file, such as its size, in the same way, and the size of the checked files above it
  changes at the same moment, so the two always agree.
- **Library — Shorten the Title Folder shortens a folder whatever ID its name holds.** This option of
  Shorten Long Paths for Windows kept a folder's name when it held no ID that each media server reads,
  and it did not know that Jellyfin reads an ID such as `{tvdb-371980}` since 12.0. With the option on,
  such a folder now gets the shorter name too. When a folder name holds no ID, a media server could
  match the shorter name to another series or movie.
- **Tasks — A language option covers every way the language is written.** Remove Audio Tracks and
  Remove Subtitle Tracks now remove a track they kept before: with `pt-BR` in their list of languages
  to remove, a track tagged `pob` goes too, and with `zh-TW`, one tagged `zhtw`. In every other task
  with a language option, `no` now covers Norwegian Bokmål and Nynorsk, which are tagged `nb` and `nn`.
  So with `no` among the languages to keep, Remove Audio in Other Languages and Remove Subtitles in
  Other Languages keep these tracks, where they removed them. With `no` among their languages, Extract
  Audio, Extract Subtitles, Embed Subtitles, Check Actual Subtitle Language, and the tasks that clean,
  fix, convert, retime, or trim subtitles now work on them. A filter by Language = no finds their files
  as well.
- **UI — The columns of the column presets fit their values.** Most columns of the column presets that
  come with Tabularr had a fixed width, which cut the languages, formats, and bitrates of a file with
  several audio or subtitle tracks. They are Auto now, so they widen to show them, up to the column's
  maximum. Only a column that would become very wide, such as the track titles, the cast, and the
  summary, keeps a fixed width. Commercial Name in Audio Review is a little wider than it was, so it
  shows "Dolby Digital Plus with Dolby Atmos" whole. Three more headers are short: FPS Mode, Track #,
  and Max Ch. Series Completion says Seasons in every library, where it said Seasons / Discs, cut off, in a library with
  music. While Auto-expand Columns is off, a column of short values, such as a year or a count, opens
  narrow. A preset saved from one of them and never changed takes the new widths and headers, and one
  you changed or renamed stays as it is.
- **UI — Colorful title tags are softer in both themes.** A tag's color is now a hint behind its
  name, so the name is easier to read and a long list of tags stays calm. The tags on the details
  panel's header are slightly deeper than the others in the light theme, because a pale color looks
  paler on that dark band. The wand that marks a tag Tabularr added is the same quiet shade of the
  text on every tag, in the Simple style too. The colors you picked for your tags are unchanged, and
  so are the Soft pills of your table styles.
- **UI — The column presets have short headers over short values.** A long header made its column
  wide over a single digit, so 67 headers in 23 of the column presets that come with Tabularr are
  shorter: Season and Episode is S & E, Audio Tracks is A:Tracks, Media Manager Status is MM Status,
  and Rotten Tomatoes Critics Rating is RT Critics. Point at a header to see the column's full name.
  A preset saved from one of them and never changed takes the new headers, and one you changed or
  renamed stays as it is. Two Audience columns of different media servers in one table now
  say which server each is from, as Plex:Audience and JF:Audience.
- **UI — New Subtitles compares a subtitle only with a track inside its video.** Another subtitle
  file beside the video no longer judges a subtitle, even one that was found in sync or marked as
  checked, because nothing says that the other file is any good. This holds for Runs late, Speed, and
  Lines missing, which need a track that the check against the audio found in sync, for May be forced,
  which counts the lines of any track in the subtitle's language, and for the offset and speed Basic
  Sync fills in. After the update, Tabularr works out the alerts of every row again in the background,
  so a row says Not read yet until it is done. A row with no track to compare with no longer says
  Timing check waiting, and an answer no longer runs out after an hour.
- **UI — New Subtitles says when the text of a subtitle track cannot be read.** Some videos are
  damaged in a way that keeps Tabularr from getting their subtitle tracks out. The row of such a track
  now says which checks could not run, where it waited for good before, and Tabularr stops reading the
  whole video again after two tries. Opening the track in Edit Subtitles tries once more.
- **UI — A folder you choose in Add Library shows at once, with a line that says its files are
  being counted.** The path is in the Folder box the moment the folder picker closes, and a
  spinner says Tabularr is counting the files while it counts, such as while a network drive
  wakes up. Add Library no longer waits for the count: a folder still being counted goes on the
  library's card, and its count arrives there. A count that runs out of time before it reaches a
  file says "Counting took too long" with a warning, where it said "More than 0 files" with a green
  check.
- **Security — The warning about plain HTTP names the devices it is about.** When you choose
  Anywhere in Setup or on the Security page, the warning says that Tabularr answers over plain
  HTTP, so a password typed on a device outside your network crosses the internet unencrypted.
  It no longer says that the page you are reading is served over plain HTTP, which the desktop
  app's window always is on its own computer, where that is safe.

- **Backup — Compress Update Backups compresses the backup from before an update, on the Tasks
  page.** Five minutes after an update that changed the database has finished, Tabularr starts the
  new Compress Update Backups task, which compresses the backup it made before the update and shows
  how far it is, so the pages you open first after the update are not slowed by it and nothing
  works unseen. Until then the Tasks page lists the run with the time it starts. While Compress
  Backups is off on the Settings → Backups page, no run starts. You can start it from Run Task too,
  as after a run you stopped, and it starts at once. The next run removes the part of the
  compressed backup that a stopped run left, and only that file, and compresses the backup.
- **Tasks — What Tabularr starts by itself for the whole library waits five minutes after it starts.**
  Rebuild Title Metadata, Rebuild Episode Matches, Fetch Other Orders, Read New Subtitles, and Read
  Audio for Subtitle Checks, when Tabularr starts them by itself after a start or an update, wait
  until five minutes after Tabularr started, so the pages you open first are not slowed by them.
  Finish Media Server Reads waits too when it reads the files a scan found, and starts at once for a
  series whose episode order you set. The Tasks page lists such a run with the time it starts. A
  run you start from Run Task, turning a connection on or off, and a check you ask for from Sync to
  Audio start at once, as before.
- **UI — A time past an hour reads the same everywhere.** The Task Dashboard, a running task's
  card, and the runtime of a movie or an episode write the minutes after an hour with two digits,
  as "1h 05m", as the Task Monitor already did. A position in a file that Check Browser Stream
  Skips, Check Keyframe Gaps, or the subtitle preview names reads as a player shows it, "0:21"
  rather than "0:00:21", and the runtime in a chat notification reads "1h 35m" rather than
  "95 min". The length of a file in its details reads "1h 02m 3s", the time a task run took at
  the end of its log reads "2m 5s" rather than "2.08 mins", and how far Sync to Audio moves the
  lines reads as New Subtitles says it, "1 minute" rather than "60 seconds".
- **Connections — A tag is on or off for a title, and every connection follows its last change.**
  A change made in Plex, Jellyfin, Emby, Sonarr, Radarr, or Lidarr since the last sync is brought
  here and sent to every other connection the tag is linked to, and a change made here is sent to
  each of them. When a tag is added on one side and removed on the other between two syncs, the
  addition wins. A rule's tag removed in a connection stays removed on that title, as a removal
  here does. A Pull link brings its connection's changes here and sends nothing back, so a tag you
  remove here stays removed. A send counts as done only once the connection's answer or a read
  shows it, so a change a server accepted and did not make is sent again rather than taken as a
  removal.

- **Tasks — A task does only what its name says unless you turn more on.** The option that does more
  sits in the Advanced section of the task's options and is off: Copy Flagged to Trash of Check
  Actual Subtitle Language, Clean Subtitles After Conversion of Convert ASS Subtitles to SRT Tracks
  and Convert VTT Subtitles to SRT Tracks, Subtitle Cleaning and Advertisements of Fix Embedded
  Subtitles and Fix Subtitle Files, Clean Container Title of Remove Words from Track Titles, and
  Replace Accented Letters of Replace Special Characters in Filenames. The built-in Fix presets
  still clean and remove advertisements. Scan Series in Plex of Write .plexmatch Files, Refresh
  Media Servers of Write NFO Files, and Move to Season Folders of Rename Files to Episode Order stay
  on, because the task's main job needs them, and move into the Advanced section too.
- **Settings — The Naming Formats section of the File Naming page holds every Sonarr and Radarr
  naming format.** It replaces Filename Layouts and holds the Standard, Daily, and Anime episode
  formats, the Series Folder Format, the Season Folder Format, the Standard Movie Format, and the
  Movie Folder Format. Each follows Sonarr or Radarr while its Automatic box is checked, and Pull
  Sonarr or Pull Radarr fills every format of that app at once. Without Sonarr or Radarr, the
  folder, daily, and anime formats start from the TRaSH guides' formats, and the two Standard
  formats start empty, so the version tag and the shortening of long names work as before. Prune
  History and Logs, which refreshes the Automatic formats, says how many media managers it read them
  from.
- **Library — Rename from Template names files with the Naming Formats when no template is chosen.**
  With neither a Template Preset nor a Filename Template, a movie takes the Standard Movie Format
  and an episode the format Sonarr would name it with: the Standard, Daily, or Anime Episode Format
  by the series' type in Sonarr, and the Standard one for a series no Sonarr manages. A special of a
  daily series and an anime episode with no absolute number take the Standard Episode Format, as in
  Sonarr. A file that holds two or more episodes keeps its name when the Daily Episode Format would
  name it by the first air date alone, because Sonarr would then count the other episodes as missing.
  An empty format stands for the built-in one, and a file that is neither keeps its name.
  Rename Title Folders, in the Advanced section and off at first, renames each title folder too
  after its files, as Rename Title Folders from Template does, and Undo Rename then gives the files
  their names back in the renamed folder, which keeps its new name, as Undo's confirmation says.
- **Library — An episode title in a file name ends as in Sonarr.** Rename from Template writes
  `{Episode Title}` and `{Episode CleanTitle}` without the dots, question marks, and spaces at the end
  of the title, so `Let it R.I.P.` becomes `Let it R.I.P` and `Who?` becomes `Who`, where it kept the
  dot and wrote `Who!` before. A file of two or more episodes gets their titles as Sonarr writes them
  too: joined with " + " in `{Episode Title}` and with `and` in `{Episode CleanTitle}`, without part
  endings such as `(1)`, and with a title that comes up again written once. A length such as
  `{Episode Title:40}` keeps the first and the last title. Split Multi-Episode Files ends the titles
  of its new files the same way, and reads the titles in a name at each " + ". A token written all in
  capitals or all in lowercase, such as `{EPISODE TITLE}`, changes accented, Greek, and Cyrillic
  letters too, so `Café` becomes `CAFÉ` and not `CAFé`. Files you named before get the new name the
  next time you rename them.
- **Library — A clean title in a file name has plain letters, as Sonarr 5 and Radarr write it.**
  `{Episode CleanTitle}`, `{Series CleanTitle}`, `{Movie CleanTitle}`, and every other token with "Clean"
  in its name write `Cafe` for "Café" and `Strasse` for "Straße". Rename from Template kept such letters
  before, so it would have given them back to files that Sonarr or Radarr had named without them. In a
  library that Sonarr 4 manages, the clean titles keep the letters, because Sonarr 4 does. The other
  title tokens keep them too. `{Series CleanTitleYear}` and `{Series CleanTitleTheYear}` now write the
  year without parentheses, as `The Show 2015`, which is how Sonarr writes it. A length in a token, such
  as `{Movie CleanTitle:50}`, now cuts a title with accented, Greek, or Japanese letters at the place
  where Sonarr and Radarr cut it.
- **Connections — Add Titles Back to Media Manager gives a series the type it had.** A daily series
  came back to Sonarr as Standard, and an anime series came back as Anime only when its genres
  included Anime. A series now comes back as the Standard, Daily, or Anime series it was. Only a
  series whose type Tabularr never read still goes by its genres.
- **Library — The version tag and Long Name Handling follow the format of each series' type.** An
  episode of a daily or anime series gets its version tag where the Daily or Anime Episode Format holds
  Custom Formats, and a long name of it is shortened by that format, where both followed the Standard
  Episode Format before. Tabularr reads the type of each series from Sonarr by itself, and the first
  Prune History and Logs after the update reads the types of the series you already have.
- **Tasks — A task that counts in its own words reads its result as a sentence.** The closing line
  of a run names what it counts in its first count, as "Completed: 4 title folders checked, 4
  changed." in place of "Completed: of 4 title folders, 4 were checked and 4 changed.", and a Task
  Dashboard row that shows only such counts names them too, as "1,100 title folders blocked".
- **Library — The TMDB links of the episodes Sonarr manages arrive over the first days after the
  update.** Each daily refresh of TMDB asks the links of the series that have none yet, up to half an
  hour of requests a day, rather than waiting until each series is fetched again months later. A new
  series gets its links when it is first filled, as before.
- **Tasks — The Task Monitor lists one row for each season or title of a task that works on whole
  seasons or titles.** Rename Title Folders to Match Media Manager, Find Renamed Title Folders, Ask
  Connections to Rescan, Delete Title, Lock and Unlock Titles and Summaries in Media Servers, Write
  and Remove .plexmatch Files, and Write Artwork Files list one row for each series or movie, and the
  five Find Mixed tasks one row for each season. The Find Mixed tasks put an episode that sits outside
  a season folder in the season your library places it in, beside that season's folder when there is
  one, so they no longer compare every such episode of a series as one season. A row is named by the
  folder, or by the show and its season, takes the outcome of its worst file, and counts the mix of its files, as "19 renamed, 1
  failed". It opens to list its files, each with its own result, and no file says that another
  file's row holds its title any more. Search finds a row by its name or by a file's name, and Retry
  runs the task again on every file of the series or season. The chips, the progress bar, the Task
  Dashboard, and the task results list count these runs in their seasons or titles, as "12 title
  folders renamed", and a canceled run names the seasons or titles it never reached. Runs from before this version keep listing their files. A chip with no
  rows is hidden in every window size, except All and the chip being viewed. The `/api/v1` job adds
  `unit`, which says whether a run reports by file, season, or title, and `unitCounts`, its counts of
  seasons or titles, and `counts` stays a count of files.
- **UI — Jellyfin and Emby tags are called Tags in the Media Table.** The column and the filter of
  the tags on a Jellyfin or Emby title use the server's own word, Tags, and Plex's keep Labels. A
  column a preset saved as Labels shows the new name.
- **UI — The Tags page counts the links of a connection whose sync is Off.** The connection's entry
  in the left column shows how many tags are linked to it, as it does for Review and Automatic, and
  a gray dot that says Sync off marks it, in place of the word Off where the count was.
- **UI — The update reminder's link reads Read the Release Notes.** The link of the reminder that a
  newer Tabularr is available no longer names the website, because its tooltip already says which
  site opens in a new tab. A release with no notes still links Read the Changelog.
- **UI — The Latest Release row of the Updates section says Update available.** The badge beside a
  newer version reads Update available, as the reminder in the Health section does, in place of
  Newer than this installation.
- **UI — The Health section's reminders are shorter and have more room.** The reminders that no
  password is set and that a newer Tabularr is available say in two sentences what to know and do,
  and the line under the Health heading no longer explains dismissals. Every row of the Health list
  has twice the space above and below its text.
- **Settings — The links and the close buttons of the Health list stand apart from the sentences.**
  A link such as Open Library stood close to the end of the sentence beside it and to the button that
  closes the row. Each now has clear space on both sides, and the links of all rows still start in one
  column.
- **UI — Five more Health warnings are shorter.** The warnings about a library or a data folder
  Tabularr cannot write to, a relay on this computer, an icon that could not be loaded, and the
  Linux watch limit say in two or three sentences what happened and what to do.
  Each still names the folder or library, the command to run, and the page to open, and says when
  Tabularr needs a restart.
- **Performance — People Count and Distinct Role Count answer at once on a large library.** A filter
  or a sort by one of them counted the people of every file again for each page. Tabularr now counts
  them once after the library changes, so on a computer with two processor cores and about 690,000
  files, a filter that took 3.6 seconds takes 0.6 seconds the first time and a few milliseconds
  after that.
- **Performance — The web server uses about 70 MB less memory on a large library.** While Library
  Cache Size on the Database settings page is Automatic, each Tabularr process keeps up to 16 MB of
  database pages rather than up to 64 MB, and pages open as fast as before. The web server also no
  longer keeps the comments of Tabularr's code in memory. A Library Cache Size you typed stays as
  it is.
- **Performance — A web worker that restarts no longer repeats the start's database work.** When
  Release Idle Memory restarts a web worker, the worker skips the presets, the task list, and the
  task presets that the first worker of the start already brought up to date, so the pages the
  other workers serve meanwhile no longer wait behind it. Each start of Tabularr, each update, and
  each restore still does all of it.
- **Processing — Tasks that keep or work on English tracks also keep `enm`, which some releases tag
  English tracks with.** `enm` is the code of Middle English, and Tabularr never reads it as
  English, so a track keeps its `enm` tag and is named Middle English wherever Tabularr names a
  language, as Middle English enm in a task's list of languages. Remove Subtitles in Other Languages
  and Remove Audio in Other Languages keep `en`, `enm`, and `mul` by default, Subtitle Languages to
  Clean is `en`, `enm`, and `und`, and Convert ASS Subtitles to SRT Tracks, Convert VTT Subtitles to
  SRT Tracks, Extract Subtitles, and Trim Embedded Subtitles to Video Duration work on `en` and
  `enm`. Fix Subtitle Files and Fix Embedded Subtitles give an `enm` subtitle the English repairs.
  The Edit Tracks templates that keep or order English list `enm` beside `en`, Edit Tracks reads
  `enm` as a language of its own, and a preset that is an unchanged copy of one of those templates
  takes its new form. A subtitle that a cleaning task leaves because its language is outside
  Subtitle Languages to Clean is named Middle English in the run's results when its file name or
  track says `enm`.

### Fixed

- **Tasks — A file or series that needs nothing no longer counts as blocked.** Write .plexmatch
  Files said that a series was blocked when every file was already at its own episode number, or
  when no file had a sure episode, and Set Audio Languages in Media Manager said it of a file it
  left because Allow Partial Language Updates is off. Such a file or series is no longer counted as
  blocked, no longer listed on the Blocked tab, and no longer run again by Retry Blocked, also in a
  run from before the update.
- **Library — An Episode Matching card follows a rename to its end.** After *Rename in Sonarr* or
  *Reorder Files* renamed the files, the card kept saying that they are named for other episodes until
  you loaded the page again, and then counted files as wrong or missing on Plex, Jellyfin, and Emby
  that those servers were only about to list again. The card, in every open tab and after a reload, now
  names the rename while it waits or runs, and draws itself again when it ends. A server's cell says
  *Updating*, with the time of the next read in its tooltip, until Tabularr has read the server again and
  found the renamed files, and the count or *All correct* then appears by itself. A file the server
  still does not list after the last of these reads is counted as missing. The *Order* tab does the same.
- **UI — Reorder Files stays where you are in its list.** Each choice, *Auto Match by Title*, and
  *Choose Again* drew the whole dialog again from the top, so in a long series you had to scroll back to
  the file you were on. The list now keeps its place, *Tab* goes on to the next file, and a choice you
  make before the last one was answered is kept. A blank list opens at the episode the file is on now
  rather than at the first special.
- **Settings — A long task name in a setting's description no longer covers the control beside it.**
  In a window about 960 pixels wide, with *Show Advanced* on, the name Set Languages of Undetermined
  Audio Tracks on Settings → Media Tools ran over the line that says no file is at the tool's path.
  A name wider than its column now continues on a second line.
- **Tasks — A file the time limit stopped is left for the next run, not failed.** When a run's
  *Time Limit Per Run* passed while a file was in work, such as a checksum read of a large file, the
  file was marked failed with "Stopped after 8 seconds, the time limit per run." and logged as an
  error, which made an Events page error. It now reads "Stopped at the time limit per run", is
  logged at Info, and counts with the files the run did not reach. A file that fails for any other
  reason, or that *Time Limit Per File* stopped, still fails, even once the run's time limit has
  passed, and shows its own cause.
- **Tasks — A Stop pressed while a checksum is read makes no error.** Record File Checksums and Check
  Files Against Checksums logged the file they were reading as an error, "Could not read the file's
  checksum", which made an Events page error for a stop you asked for. The file is now logged at Info
  and reads "Canceled while the run was working on it".
- **Tasks — Run Info reads Matcher Calibration's options as the run does.** A Title Scope typed as
  "ALL" or "PATH:3" ran every title or library path 3, but Run Info showed it as typed. It now shows
  "Every Movie and Series" and the folder. Run to Rescore shows "Removed Record" for a run that is
  gone, as every other option does.
- **Library — A copy named for another episode is found where only one provider has the episode.**
  Episode Matching compared a second video of an episode, such as a release sample longer than 5
  minutes, only with the episode's title in the order Tabularr numbers the series by. Where TMDB had
  no such episode, as for season 2 of Naruto Shippuden, nothing was compared, and the match on TVDB
  stayed sure. The copy is now compared with the other provider's title, so its episode waits for you
  as every other such episode does. Rebuild Episode Matches matches every series again after the
  update.
- **UI — The player's title shows the whole file name in a tooltip.** The video and audio players cut
  a long file name, and a portrait video's narrow window cut a short one, with no way to read the
  rest. Point at the title, or reach it with Tab, to read it.
- **Tasks — Run Info names a TMDB episode group the media server no longer lists.** A Set Episode
  Order run's series read, for example, "Black Clover: TMDB Episode Group" when Tabularr kept a read
  of the series that no longer lists the group, though it holds the group's name. It now reads
  "Black Clover: TMDB Arcs".
- **Tasks — A day TMDB cannot list costs nothing until it ended.** While TMDB listed too many
  changes of the current day, each run of Get Recent Changes from Metadata Providers that day fetched
  every movie and asked every series again, so a run every hour did it 24 times. The day is now left
  for the first run after midnight UTC. A series whose answer failed also fetches its episode orders
  again, which it missed until the series changed again.
- **Processing — A subtitle task that leaves a video as it was leaves nothing in the trash.** Clean
  Embedded Subtitles and the other tasks that take subtitle tracks out of a video kept the original,
  cleaned, and converted copies of the tracks in the trash even when they never changed the video,
  because the rewrite failed, changed nothing, or was refused, as a MOV holding a language QuickTime
  cannot hold is, or because the run was stopped or reached a time limit. Those copies are now
  deleted, those of a stopped run by Record Trash Moves. The copies of a video that was replaced, or
  whose new version waits in Staged Files, stay.
- **Tasks — Split Multi-Episode Files finds the break in a video that starts after its sound.** In
  such a file the task counted a black screen, a chapter mark, a nearly black screen, and a scene change
  from the start of the sound, and cut the video that much later, so the first part could hold the first
  pictures of the next episode. It now counts each from the start of the video, so the cut, the times on
  the file's row, and the places Adjust Cuts and Choose Where to Cut show all stand at the break.
- **Tasks — Trim at the Joins puts its first mark on the first picture of the next part.** In a joined
  file whose video starts after its sound, the dialog drew each join, and set the first mark, later than
  the join by the time between the two, usually a frame or two, and showed the preview's times that much
  late until a mark was set. It now reads where the video starts as it opens.
- **Tasks — A copy in a trash whose drive is away keeps its record.** A task that took back a copy it
  had kept in the trash counted a copy it could not see as deleted, so the Trash page never listed it
  once the drive was back.
- **Processing — A MOV whose video track says und is no longer refused by every subtitle rewrite.**
  FFmpeg writes `und` in a MOV as no language, and the check of the rewritten file then failed with
  "track 0 has language  where the plan has und", so Clean Embedded Subtitles and the other subtitle
  tasks failed every such MOV. In a MOV or an MP4 no language now counts as `und`.
- **UI — Picture-in-Picture of the video player no longer opens unstyled.** Shaka's `p` key and the
  browser's media controls opened the player in a Picture-in-Picture window whose styles the page's
  security policy refused, so the console logged two errors and the window's player was drawn
  without the app's styles. Picture-in-Picture now uses the video's own window.
- **Tasks — A Dolby Vision MP4 or M4V keeps its Dolby Vision record in every copy.** A player reads
  the record to show Dolby Vision, and FFmpeg writes it into an MP4 only when told to. A new track
  title, language, or order, an added audio track, a fixed AAC layout, embedded or changed subtitles,
  a split on keyframes, and Convert to MP4 all wrote the file without it, so the video played as plain
  HDR10, and a profile 5 video in the wrong colors. FFmpeg cannot write the record into a MOV, so a
  copy into a MOV still loses it.
- **Tasks — A split keeps the region of each track's language.** A part of an MKV lost the region,
  so a track in `es-419` or `pt-BR` said only Spanish or Portuguese, and a track that is not enabled
  came out enabled, because FFmpeg copies neither. Split Multi-Episode Files now sets both again on
  each part with mkvpropedit.
- **Tasks — A folder an output is about to be written into is no longer removed.** When a task finished
  with one working file, it removed the hidden `.tmp` folder if it was empty, even when another file
  was about to be written there, by the same task or by another one with the same Temp Folder, and
  that file then failed with "No such file or directory". The folder now stays until no file is
  expected in it.
- **Tasks — A split on keyframes follows the edit list of an MP4 that hides its first frames.** In an
  MP4 cut without encoding, the first part showed the frames the file hides, and the row gave each
  part's start later than the file's own time, by as long as the hidden frames last. The first part
  now keeps them hidden, and the row gives the file's own time. A split with Exact Cuts off, and one
  of a file Exact Cuts does not re-encode, is cut this way.
- **Tasks — Trim at the Joins finds the next keyframe however far it stands.** Where a stretch kept on
  keyframes ended at a mark with no keyframe in the 30 seconds after it, the trim took the mark as
  one after the file's last keyframe, so the stretch ran on to the end of the file and what you cut
  out stayed in it. The trim now looks for the keyframe to the end of the file.
- **Tasks — Trim at the Joins keeps a stretch that starts after the joined file's last keyframe.**
  With Exact Cuts off, a stretch kept that starts after the last keyframe now starts on that
  keyframe, which keeps a little more, because a copy can only start on a keyframe and none follows
  the mark. The run used to fail its own length check and leave the join as it was, or, when the
  stretch was shorter than its tolerance, leave the stretch out. A stretch kept that ends after the
  last keyframe runs on to the end of the file, and the joined file's row says which stretch moved.
- **UI — The timeline dialog's preview shows the first picture of the part.** In Adjust Cuts, Choose
  Where to Cut, and Trim at the Joins, the preview at a cut showed the frame before the part's first,
  because the browser shows the frame that holds the time it is sent to and counts from the start of
  the file, while the dialog counts from the start of the video, as in an MP4 whose video starts 21
  milliseconds after its sound. It now goes to the first frame at or after the time, counted from the
  start of the video.
- **UI — The name of a black screen stands beside the cut on the stretch strip.** A cut inside a black
  screen, as the split puts it by default, ran its line through the "Black Screen" written in the box.
  The name now takes the wider side of the box, on one line or two as that side has room.

- **Tasks — A Stop pressed after a run's last file no longer leaves its Process files step
  unended.** A run that works on its files a page at a time asked once more whether Stop was pressed
  after its last file, so a Stop pressed as the run finished showed Process files as stopped, as for a
  run that did not reach every file. The run now asks only before a page it would still work on, so
  such a run keeps the check mark over Process files.
- **UI — A portrait video fits the video player's window with nothing to scroll.** In a window as
  narrow as a portrait picture, the Audio and Subs lists wrap to a second row, which the player's
  window did not count once it reached its largest height, so the picture ran past the bottom of the
  browser window and a scroll bar appeared beside it. The window now counts the second row, so the
  whole picture shows.
- **Tasks — A canceled run whose every file was skipped counts the files it went through.** Cancel
  ends a task worker by its signal, which writes the tally the run held, but a skipped file never
  handed its count on, so Check Files Against Checksums over files with no checksum, canceled after
  thousands of files, read "Canceled before any file was checked." It now reads, for example,
  "Canceled after going through 16,450 files, before any file was checked."
- **Tasks — A run stopped at its time limit no longer checks off its Process files step.** Such a run
  showed a check mark over Process files and Finish, although it did not reach every file. The step
  now stays unended, which the Task Monitor shows as failed, as the run is, and Finish shows as not
  reached, for every task that works on files.
- **Connections — A short release sample beside an episode no media manager lists no longer costs the
  episode its .plexmatch line.** A sample such as `Show.S02E01.sample.mkv` of 5 minutes or less,
  beside a longer file of its episode, made the episode one to review where Sonarr listed neither,
  so Write .plexmatch Files gave neither file a line and Plex placed the episode by its file name. The
  sample is now no copy of the episode, so the episode keeps its line and the sample gets none. A
  sample whose length MediaInfo has not read yet is still counted as a video of its episode, and
  the episode matches are built again after the update.
- **Tasks — A file waiting in Staged Files and a copy in the trash open as the file they are.** Edit
  Cues opens a staged SRT, ASS, SSA, or WebVTT file, where it said "The subtitle must be an SRT, ASS,
  SSA, or WebVTT file.", because a file that waits ends in `.tabularr-part` after its own extension.
  Every place that reads what a file is, for its format, its player, its preview, its icon, and its
  category, reads the extension before that ending and before the `.trashed` of a trash copy.
- **Tasks — A subtitle task skips a MOV whose rewrite would lose a language, and says why.** When a
  MOV holds a track in a language QuickTime's own list does not hold, such as Filipino, a dry run of
  a task that cleans, fixes, retimes, edits, converts, or adds the subtitle tracks inside it said the
  file would change, and the real run wrote the whole copy and then failed. Both now skip the file with
  "A MOV file cannot hold the language code "fil". Convert this video to MKV first", and the file
  stays as it was.
- **Tasks — A MOV skipped for its language adds no error to the Events page.** The skip is logged as
  information at every step that reports it, as it is in a dry run, and a failure for any other reason
  keeps its level.

- **Library — A step of a library scan whose source could not check every title or file ends with
  errors.** When Read MediaInfo could not read some files, or Sonarr, Radarr, Lidarr, a media server,
  or a metadata provider could not be read for some titles or stopped answering, the step's row in the
  Task Monitor showed the check mark. It now shows the warning sign of a step done with errors, on
  a plain scan and on a recheck alike.
- **Tasks — Update Library Statistics keeps a library's figures when it cannot read them.** A read of
  a library's statistics that failed was saved as if the library held nothing, so the Media page
  showed its files and titles as zero, and the run ended with the check mark. The library now keeps
  the figures it had, its step ends with errors, and the run ends with errors and names the library.
- **Tasks — Sync Title Tags' Record connected tags ends with errors when a media server could not be
  read.** The first read of a media server since the update that failed waits for the next run, and
  the step showed the check mark while it waited.
- **Docs — A task's page in the website's search shows the page's own words.** A result for a task
  found by one of its search terms, such as OCR, ended its text with those terms.
- **Tasks — A task's line says what it does when it starts long work.** A line written within a few
  tenths of a second of the line before waited for the next one, so the Task Dashboard kept showing
  the work before, such as "Compacted search indexes." while Optimize Databases vacuumed the main
  database, until the long work reported again. Each line that starts work which reports nothing for
  a while, in the system tasks, the library scan's steps, the media server and Lidarr reads, and the
  metadata refresh, is now written at once.
- **Tasks — A canceled run shows its Process files step stopped.** A run of a task worker that was
  canceled between two groups of files showed a check mark over Process files, although the run did
  not reach every file. The step now stays unended, which the Task Monitor shows as stopped, as it
  does for a run canceled in a console.
- **Tasks — A release sample beside an episode no longer costs the episode its .plexmatch
  line.** A sample such as `Naruto.Shippuden.S02E01.sample.mkv` beside the episode's file made the
  episode one to review, so Write .plexmatch Files gave neither file a line and Plex placed the
  episode by its file name. Where Sonarr lists the episode's file and not the sample, the sample is
  no second video of the episode, so the episode keeps its line and the sample gets none. The episode
  maps are built again after the update.
- **Library — A file that a task adds while a library scan of its folder runs is listed once.** A
  library scan decides that a file is new when it walks the folder and adds the file later, and Write
  .plexmatch Files adds every file of a series that Sonarr just imported while the folder watcher's
  scan of the same folder may run, so the same file could be listed twice. Whichever adds the file
  second now finds it listed and adds nothing.
- **Tasks — Accept of Convert Image-Based Subtitles to SRT Files keeps the subtitles when it cannot
  finish.** Accept now puts the SRT files beside the video before the video loses its image-based
  tracks, and a file waiting in Staged Files that Accept cannot place, such as an SRT file or a cover,
  stays there with any correction you made, so accepting the row again finishes it. Before, an Accept
  that stopped or failed between the two left the video without its image-based tracks and without
  the SRT files, and the row could only be rejected.
- **Tasks — Split Multi-Episode Files keeps every language of a MOV file's parts, or skips the file.**
  A part of a MOV that held a track in a language QuickTime's own table lacks, such as Filipino, lost
  that track's language without a word. The split now skips such a file with the reason, in a dry run
  too, as the other tasks that write a MOV again do.
- **Tasks — A dry run over a MOV file says the file would be skipped when the real run would skip
  it.** When a MOV holds a track whose language QuickTime's own table lacks, such as Filipino, a dry
  run of a task that writes the MOV again, such as Remove Audio in Other Languages, now skips it with
  the reason the real run gives, rather than saying it would change the file.
- **Connections — Get Recent Changes from Metadata Providers no longer fetches the whole
  library again after a day TMDB listed too many changes.** Each day of TMDB's changes is read once,
  for that day alone, where each read also took in the next day, and every page TMDB serves is read,
  up to 1,000 a day. On a day TMDB lists more than it serves, as 1,704 pages of movie changes on
  December 20, 2026, each movie is asked whether it changed that day, one request a movie, and only
  the movies that did are fetched again, where before every movie and series fetched before that day
  was fetched again. A day TheTVDB cannot list in full fetches again only the titles of its own kind.
  While a run checks titles, its line on the Task Dashboard says what it does and how many it has
  asked, such as "Checking 0 of 43 movies for Dec 20, 2026", and the task log keeps one
  warning that says why, with the day's number of pages.
- **Tasks — The task log viewer no longer reads "Last line 3 h ago" while a run works.** It now says
  how long ago the run was last active, by the newest line the run logged, debug lines included, or
  the newest change to its line on the Task Dashboard, so a run that writes only debug lines no
  longer looks stuck, and a run that did nothing for a long time still says so.
- **Tasks — Cancel keeps the results of a run you started in a console on Windows.** Cancel on the
  page of a run started with `bin/run.php` in a console ended the run at once on Windows, so the
  results of the files it had finished and not yet written were lost. Such a run now reads the cancel
  between two groups of files, writes what it holds, and ends canceled, as after a Ctrl+C, and Cancel
  waits for it before it ends the process.
- **Tasks — A step whose work failed in part no longer shows a check mark.** Process Files of every
  file task showed the check mark when files of the run failed, and so did Sync Title Tags' Auto
  Tagging, Send queued changes, Read connected tags, and Send remaining changes when a rule, a send,
  or a connection failed, and Update Library Statistics' step of a library whose figures were not
  saved. Each now ends done with errors, with its count saying how much of its work held.
- **Tasks — A Ctrl+C of a run in a console prints no notices of the query checker.** The sweep that
  marks the files a canceled run did not reach read the rows of every run, and the query checker
  printed three notices about it in the console before the run ended. It now reads only the run's own
  rows.

- **Tasks — Write .plexmatch Files writes a line for every file of a new series before Plex adds it.**
  Sonarr imports the files of a series one at a time and starts the import trigger's run for each, so
  the first run knew only the first file, and Plex added the others by their file names at the library
  scan that run asked for, and kept them there. A run for a series that Plex does not list yet now reads
  every video already in the series folder first, so its file holds every line before Plex adds the
  series.
- **Tasks — A step whose work failed in part no longer shows a check mark.** Restore Watch History
  showed its Restore marks step done, with a check mark and every mark counted, when the server kept
  none of the marks. Such a step now reads done with errors under a warning sign, and its count says
  how many marks the server kept.
- **UI — A video played from the file's own address goes to the time asked while it loaded.**
  Shaka put such a video back at the time it opened at once its first picture showed, so a seek made
  while it loaded was lost, and a player that waits paused, as the timeline dialog's preview does,
  now loads the picture it opens on rather than only the file's header.
- **Tasks — Copy Files of whole folders no longer holds its plan whole.** The Copy Files dialog
  built the plan of a copy of whole folders in the request, and the run held it whole while it
  worked. The dialog now writes the plan a page at a time, and the run reads it a page at a time.
- **Tasks — Retry Failed, Retry Blocked, Retry Deferred, and Run for Real of a large run no longer
  read its whole plan.** Each takes the files it runs again from the run's own list a page at a
  time, so a retry of some files of a move of many folders holds the same memory whatever the size
  of the move.
- **Tasks — Undo of a stopped Rename Files run knows every file it renamed.** Rename Files wrote
  each rename down for Undo after it made it, with a disk sync for each file. It now writes the
  renames of its next 64 files down before it makes them, each file's subtitles first, with one
  sync for the batch, so Undo of a run that stopped in the middle gives every file it renamed its
  old name back.
- **Tasks — Finish Stopped Renames gives a file a stopped case-only rename left behind its new
  name.** A rename that changes only the letter case, on a disk or share that tells no letter case
  apart, passes through a temporary name ending in `.case-rename-in-progress`, and a run that
  stopped between the two steps left the file under that name, where no app found it. Finish
  Stopped Renames now gives it its new name.
- **Connections — Plex lists the subtitles of a title whose folder a stopped run renamed.** When a
  run stopped after it renamed a title folder whole, the background runner sent Plex the library
  scan the run owed but set no folder times, so Plex did not read the subtitles in the folder again.
  It now sets the folder times before that library scan, and where Allow Setting Folder Times is
  off, it asks Plex for a metadata refresh of that one title once Plex lists it at its new folder.
- **Tasks — On Windows a canceled task, a task stopped by a stop of the Tabularr service, and a task
  stopped with Ctrl+C keep every file they finished.** A task writes the results of its quick files
  in groups, and on Windows Cancel, a stop of the service, and Ctrl+C in a console ended it at once,
  so the files it finished in its last moment lost their result, 69 of 4,369 files in one measured
  stop of the service. Each now asks the task to write what it holds first, as on Linux and macOS,
  and a task run from a console that Ctrl+C stops ends canceled, with the files it did not reach
  marked so, as it does on Linux, rather than failed.
- **Connections — A run that restores watch history series by series waits once for a server that keeps
  no mark.** Write .plexmatch Files, Remove .plexmatch Files, Set Episode Order in Media Servers, and
  Restore Watch History After Renames put the marks of each series back on their own, and each waited up
  to a minute for a server that never kept the marks, about 100 minutes for 100 series. Once a run has
  waited the whole minute on a server, its later series read their marks once more without the wait. A
  server that takes marks late is still waited for.
- **Tasks — A canceled Restore Watch History says what it wrote.** A restore you cancel while it waits for
  the marks it wrote to show on the server now ends with a line such as "Canceled after 4 marks were
  written. 4 were not seen on the server yet." on its row and in its monitor, where it kept its last
  progress line. Read Missing MediaInfo, Read Detailed MediaInfo, Rebuild Episode Matches, and Rebuild File
  Added Dates keep the closing line they end a canceled run with too.
- **Connections — A joined file keeps the record of the part Sonarr shows.** Join Video Parts gave the
  joined file the record of the first part Sonarr held any record of, so when you had imported a later
  part for the episode, Sonarr's record of the earlier part, which is on no episode, won and the release
  group and quality you set were lost. The joined file now takes the record of the part Sonarr shows on
  the episode.

- **Tasks — A canceled run's line on the Task Dashboard counts every file the run finished.** A run
  stopped by Cancel, by its time limit, or by a stop it read without the signal could read
  "Canceled after 4 files were checked." while its log and the Task Monitor said 5, because the line
  counted the files of the run's last progress write. The run now writes its final count first.
- **Tasks — The command that deletes Tabularr's data after a Linux removal can run again.** The
  command that the removal of the .deb, the .rpm, or the Arch package prints deleted its own copy
  on its first run, even when it left files you put in the data folder, so running it again after
  you moved them out said "No such file or directory". It now stays until the data folder is gone.
- **UI — Edit Tracks keeps checking a file while a track's language is one Tabularr does not know.**
  A language such as "frzu" made the dialog say its issue checks were unavailable. The dialog now
  names the unknown language as a problem of that track and keeps its other checks.
- **Tasks — Find Unrecorded Trash Files records or deletes at least one file before its time limit
  stops it.** A run whose time limit passed while it looked through a large trash stopped before its
  first file at every run, so a limit shorter than that look recorded nothing.
- **Diagnostics — A log line that refers back to a count of 1 reads in the singular.** Lines such as
  "1 changed file waits on a library ..., so they are not read" now say "it", "its", and "this" for
  a count of 1, as their verbs already did.
- **Tasks — A move of whole folders no longer holds its plan whole, so its memory stays the same
  whatever the number of files.** The Move to Folder dialog built the plan of a move of whole folders
  in the request, so a move of 200,000 videos and 20,000 subtitles ran out of memory before it
  started on a server with 1 GB, and the run and its Undo held the whole plan while they worked, so
  Linux ended the Undo's run. The dialog now writes the plan a page at a time, and the run and its
  Undo read it a page at a time. The run of such a move lists the folders it moves rather than every
  file in them, on the Task Monitor's *Scope* too.
- **Connections — The background runner no longer waits on a share that stopped answering after a
  stopped move.** When a move into a share was stopped, the background runner removed the run's
  unfinished file and read the share's folders to work out what the run still owed the media
  servers, Sonarr, and Radarr, and on a hard NFS mount that stopped answering it waited there, so
  no schedule ran and no folder was watched until the share came back. It now asks the share from a
  separate process, as a page does, and leaves that run for later while the share stays silent.
- **Tasks — The background runner keeps running beside a large move.** It read the whole list of
  files of a running move each time it started, so beside a move of 200,000 files it ran out of its
  memory at every start, and no schedule ran and no folder was watched while the move lasted. It now
  reads the list a file at a time.
- **Deploy — A commit builds for Windows and the Mac after FrankenPHP rebuilt its release.** FrankenPHP
  rebuilds its newest release each night under the same tag, so the runtime a commit pins could be
  found nowhere once its file was replaced and no release of Tabularr carried it yet, and the Windows
  installer build and the macOS build stopped. tabularr.com now keeps the Windows zip and the macOS
  runtime of every pin, and both builds download the pinned file from it after FrankenPHP's release and
  before Tabularr's own, so every commit builds whether or not a release was cut.
- **Deploy — Setup shows the checkbox that deletes your data whole.** When Setup runs on an installed
  Tabularr, the checkbox under Remove wrapped to a second line that the list cut off, so the first
  click on it only scrolled the list. The list is now as tall as its rows, so one click checks the
  box, and Setup says "Tabularr was removed." as the uninstaller does.
- **Deploy — THIRD-PARTY-NOTICES.txt carries Mercure's and Vulcain's COPYRIGHT files.** Each holds a
  statement under section 7(b) of the AGPL that every copy keeps, and Mercure's adds its library
  exception, so the file now prints both whole beside the license text of their Go modules.
- **Library — A file that Rename from Template named is no longer said to be named for another episode.** In a
  series no media manager manages, Rename from Template writes the episode title Tabularr shows, which can be
  TVDB's while TMDB numbers the series. The card's notice, such as "3 files are named for other episodes than
  the ones Tabularr has them on.", and Reorder Files compared each file name with TMDB's title alone, so they
  counted the files the rename had just named right. Both now count a file only where its name gives neither
  title, and they never disagree.
- **Library — A subtitle in a work folder is checked against its video.** A subtitle beside its video in
  a work folder, the folder Tabularr keeps for a task run outside every library, was never linked to the
  video, so New Subtitles showed "Video not measured" and "Audio not checked" for it, and a check
  against the audio did nothing. It now finds its video by its name, as a subtitle in a library does,
  whether the two are in a folder of their own or kept loose in the work folder.
- **Tasks — The Undo of a rename asks the media servers what the rename asked.** Rename from Template,
  Rename Files, and Rename to Episode Order did not write down whether they asked connections to
  rescan when the run took that choice from Settings, so their Undo asked no server, and Plex went on
  listing the names the rename gave. Each run now writes down whether it asked, and its Undo asks the
  same servers.
- **Tasks — Undo Rename finds the files of a run stopped before it renamed their title folder.** Rename from
  Template and Shorten Long Paths for Windows write a title folder's new name down before they rename the
  folder, and a run stopped in between left that name in its list for up to a minute, so an Undo Rename
  started then looked for the files in a folder that did not exist and left them with their new names. Undo
  now follows only the folder renames the disk shows were made.
- **Tasks — Undo gives back every subtitle a stopped rename moved.** Rename Files, Undo Rename, Rename
  to Episode Order, a trade of names between files, and the subtitles that Sonarr or Radarr renames for
  Rename Files in Media Manager wrote each subtitle into the list for Undo only after its video moved,
  so a run stopped in between left the subtitle out. Each subtitle now goes into the list with its
  video, before the video moves.
- **Library — A new copy of an episode no longer takes over the history of a file that is still there.**
  When a library scan found a new copy of an episode while it could not open the folder of another
  copy, it read that copy as deleted and listed the new copy as its next version in File History, so
  two files that both exist shared one history. A copy outside every library or in a work folder was
  read the same way during the scan. The scan now keeps the history of a copy it could not reach with
  that copy, and gives the new copy a history of its own.
- **Tasks — A canceled run lists the files of a season it did not reach as not reached.** When you
  canceled a run that works a season or a title at a time while it worked on one, the files of that
  season after the one in work read as checked with nothing to change and counted as checked, and a
  later run with Skip Processed Files on left them out. Now they read "Not reached before the run was
  canceled", as the files of the seasons the run never started do, and a later run checks them.
- **Tasks — Embed Subtitles and Edit Tracks name the languages they looked for.** A video with no
  subtitle file in the languages asked for read "No subtitle file beside the video is named for en,
  und", and now reads "... is named for English or undetermined", and a Default Track language with
  no two-letter code, such as Middle English, is named in the note that says no track is in it.
- **Tasks — Undo gives back the name of a subtitle that a stopped rename gave a new one.** A rename or
  a move wrote each subtitle that followed a video into its list for Undo only after the video's step
  ended, so a run stopped in between left the subtitle out. Where Replace Special Characters in Filenames
  had cleaned the subtitle's own ending too, Finish Stopped Renames could not find it, its library row
  waited for the next library scan, and Undo did not give it its old name. Each subtitle now goes into
  the list with its video, before the video moves.
- **Connections — A canceled move tells the media servers, Sonarr, and Radarr what it moved.** When a
  run that moves or renames files was canceled or stopped, Plex, Jellyfin, Emby, Sonarr, and Radarr
  were told nothing about the files it had already moved, so a media server went on listing them at
  their old place. Tabularr now writes down each title folder before it moves a file, and after the
  run ends it sends the same library scans of those folders that the finished run would have sent,
  and asks Sonarr or Radarr to rescan each title it moved files into. A run that asks no connection
  to rescan sends nothing.
- **Connections — A canceled run tells the apps about a series it changed but did not finish.** A run
  that changes files in place, such as a conversion or Fix Subtitle Files, asks Sonarr, Radarr, and the
  media servers to rescan a series only once it is done with all of its files, so a run canceled or
  stopped between two seasons of a series asked nothing about the season it had changed. Tabularr now
  sends each app the library scan of that series' folder that the finished run would have sent, under
  each connection's Scan Requests, and asks nothing about a series the run changed nothing in.
- **Library — A move into a work folder deleted from the disk is no longer refused.** A work folder
  that was deleted while the folder it was in still opened and held other folders or files counted
  as a drive that stopped answering, so a move into it was refused with "Cannot continue: the drive
  that holds these destinations is not answering". It now counts as gone, and the move makes its
  folders again. A work folder that still holds files Tabularr lists, one whose nearest folder that
  is there is empty, as the mount point of a network share that is not mounted is, or one whose
  drive truly stops answering, is still treated as a drive that does not answer, so a move never
  copies its files onto the computer's own disk under the mount point of a share.
- **Processing — A DVB track that FFmpeg wrote at 8 bits a pixel is read.** Add SRT Files from
  Image-Based Subtitles read no line from a DVB subtitle track that FFmpeg 7.0 or older had made
  from a picture subtitle with more than 16 colors, because FFmpeg ends each line of such a picture
  in a way the DVB standard does not. It now reads every line.
- **Processing — The lines of a DVB track keep their times.** When the track's first times came just
  before its start, as in a track FFmpeg made, every line after them was timed 26.5 hours late in the
  SRT file. Each line now keeps the time the track gives it.
- **Processing — The word No that OCR misreads gets its comma.** Where Tesseract reads `- No,` or `-
  No.` as `= \[e}`, the repair wrote `No.` before every word. It now writes `No,` before a word in
  lower case and for a closing bracket at the end of the line, and keeps an exclamation or a
  question mark that follows, in Add SRT Files from Image-Based Subtitles and in Repair Text Errors
  of Fix Subtitle Files.
- **Library — A new database keeps every library and connection from the copy.** After *Start New
  Database*, or when the database was damaged or lost, the first start takes your libraries and
  connections from `libraries-and-connections.json`. Because the web server and the background
  runner start together, more than one of them could take the copy at once. And when
  `config.json` still came from an older version, the start could write the copy again from the
  empty database before it took it, so the new database held no library and no connection, and the
  copy was empty too. Now one process takes the copy while the others wait, and a start never writes
  the copy from a database that holds nothing.
- **Deploy — Deleting your data on Windows leaves no folder of a subtitle upload.** When you had
  uploaded subtitle files in Edit Subtitles, the uninstaller's deletion left the folder the upload
  waited in, with the empty `.ignore` file in it, and so kept `C:\ProgramData\Tabularr`.
- **Deploy — The Windows uninstaller's last message says what happened to your data.** It said that
  your data was still in `C:\ProgramData\Tabularr` "unless you chose to delete them", also after you
  deleted it. Now its message says only that Tabularr was removed, and the message right after it says
  that your data was deleted, lists what it kept, or says where the data you kept is.

- **Tasks — The count at the top of the Task Monitor counts each file once.** A run that checks
  files whose reason says the task could not do its work, such as Find Abnormal Episode Size on files
  with no size, counted each of them twice, so a canceled run read "5,000 of 5,000 files" with 35
  more files not reached. It now reads "4,965 of 5,000 files" beside the 35.
- **Processing — A note that lists a run's languages names undetermined tracks.** A file that a run
  limited to English and undetermined tracks left out read "because the run works only on English or
  und tracks.", and "No English SRT subtitle" left the undetermined tracks out. They now read "English
  or undetermined".
- **Processing — The note of a split whose cut you set says where the file was cut.** A cut set at
  1:00.4 that the copy made at the next keyframe read "Cut at 1:00.4, where you set the cut.", while
  the Outputs panel read 1:01.0. The note now reads "Cut at 1:01.0, at the first keyframe after
  1:00.4, where you set the cut.", and the Outputs panel's strip names each cut where its part
  starts, as the Starts column does, where it could read a tenth earlier.
- **Tasks — Remove .plexmatch Files no longer fills the Events page with a warning for each episode.**
  A run took the file lock of one video of each series and recorded the series' change on every video of
  it, so each other video logged a warning that it changed without a lock, 24 for two series of 26
  episodes. The run changes only the `.plexmatch` beside the videos, as Write .plexmatch Files does, so
  it now takes no file lock and logs none of those warnings in any batch mode. A title-tag protection no
  longer refuses it, the folder watcher no longer waits for it, and Run Task labels it Adds files, as it
  labels Write .plexmatch Files.
- **Tasks — Write .plexmatch Files writes the file of a new series before Plex lists it.** It skipped a
  series that no Plex library listed yet with "No Plex library holds the series", so a series Sonarr just
  imported showed its episodes by their file names once Plex added it, until a later run. It now writes
  the file in the order of the Plex library whose folder holds the series folder, once Tabularr has read
  the series' episodes from TMDB, and the library scan of the series folder it asks for adds the series
  with every episode at its line. A Plex library that Tabularr has not read yet still gets no file.
- **Tasks — A run's log line joins whole sentences with a space.** A result with several sentences read
  "(12 files are right by their names.; 12 files move to another season or number in Plex.)", and now
  reads "(12 files are right by their names. 12 files move to another season or number in Plex.)".
- **Tasks — Ctrl+C and a stop of Tabularr keep every file a run finished.** Ctrl+C on a task run
  started on the command line with `bin/run.php` crashed the run on Linux and left it running on a
  Mac, so the run never wrote where it stopped. It now cancels the run as Cancel on the Tasks page
  does. A stop of Tabularr's service, as an update makes, now writes the results a running task held
  in memory, up to 100 files or one second of quick files, which read "Not reached before the run was
  canceled" before.
- **Processing — A rename task that is stopped after it renamed a file has the library list the file by
  its new name within a minute.** When Tabularr, its worker, or the computer stopped after a rename task
  renamed a file and before the library had the new name, the library kept the old name, which pointed at
  no file, and listed nothing at the new name until the next library scan of the folder. This happened to a
  video without subtitles, and to one whose subtitles had already followed it. Finish Stopped Renames now
  reads the list that Undo Rename keeps for the stopped run, and the library lists each file the disk shows
  renamed by its new name, with its media information, its matches, and its checked subtitles, together
  with the subtitles and other files beside it. A rename that did not reach the disk keeps its row. Undo
  Rename of the stopped run still gives every file its old name back, also a subtitle the run renamed and
  did not write down before it stopped.

- **Library — A rename task stopped after it renamed a title folder, or while the share of a library was not
  connected, has the library follow its files.** When Rename from Template or Shorten Long Paths for
  Windows was stopped after a title folder had its new name and before the library had it, the library kept
  the title and its files in the old folder, which was gone, until the next library scan. Finish Stopped
  Renames now has the library list the title and its files in the renamed folder, each file by its new
  name. When the share that holds a library was not connected while Finish Stopped Renames ran, it took the
  empty folder the share leaves behind for the library folder, found none of the renamed files, and left
  them to the next library scan. It now waits until the share is connected again, and Settings, Status
  says why the files wait.

- **Tasks — File History lists a run of a Metadata task once.** A run of Record File Checksums,
  Add Release Group Tags, Write NFO Files, or another task that changed only the records about a
  file showed two lines in the file's File History, the change, such as "Checksum recorded", and
  "Changed" below it, both with the run's sentence, and its database kept a row for each. It now
  keeps the change alone, with the run's sentence, which halves what such a run adds to the database.
- **Tasks — A canceled run keeps the result of every file it finished.** A run that is canceled now
  shows each file it finished with that file's own result, the file it was working on as "Canceled
  while the run was working on it", and the files it never reached as "Not reached before the run was
  canceled", and its counts add up to its files. A finished file of a run that checks files quickly,
  such as Check Video Integrity, read "Not reached before the run was canceled" before. A run started
  on the command line keeps them too when Cancel on the Tasks page stops it. A run whose worker ended
  without a cancel keeps every result it wrote, and a run writes the results of its quick files at
  least once a second. Runs from before the update read as they did.
- **Tasks — A run that a stop of Tabularr's service ends reads as stopped.** When the service was
  stopped on Linux while a task ran, as a package update stops it, the run could read "The task
  stopped unexpectedly. Its worker process is no longer running." and the files it never reached as
  skipped. It now reads "The task stopped when Tabularr was stopped. Run it again to finish it.", with
  those files "Not reached before the run was canceled".
- **Backup — A backup from before an update that stayed uncompressed is compressed after the next
  start.** A backup stayed a `.db` file until the next update or a Run Task when Compress Backups was
  turned on after the update, the run was stopped, or the backup waited beside the database because the
  backup folder could not take it then. Now Compress Update Backups starts by itself five minutes after
  Tabularr starts while such a backup waits and Compress Backups is on.
- **UI — Bulk Rename, Move to Folder, and Move to Trash of many files reach a reverse
  proxy's limit no more.** Their answers named every file they changed in a header, which grew with the
  files until a reverse proxy such as nginx refused the answer, and a Bulk Rename of 5,000 files passed the
  browser's own limit. The run still started, but the dialog stayed open and the table never showed the new
  names or places. The files now come in the answer's body, so its headers stay the same size for any
  number of files, and Save in the Metadata Choices dialog answers the same way.
- **UI — A refused Bulk Rename keeps its reason in view.** When the server refused to start a Bulk
  Rename, the dialog's next preview wrote its count over the reason, so the reason stayed only until the
  preview came back. The reason now stays until you change the rules.
- **Performance — Reorder Files opens quickly for a long series.** Each file's list held its own copy of
  every episode of the series, so a series of 1,417 files drew a dialog of 178 MB. The lists now read one
  shared list of episodes, which made that dialog 2.9 MB and its first open more than twice as fast. Each
  list still opens on the episode the file is on now.
- **Tasks — A canceled run keeps the result of every file it finished.** A run that is canceled, or
  stopped when its worker or the machine stopped, now shows each file it finished with that file's own
  result. A canceled run shows the file it was working on as "Canceled while the run was working on
  it" and the files it never reached as "Not reached before the run was canceled", and its counts add
  up to its files. A finished file of a run that checks files quickly, such as Check
  Video Integrity, read "Not reached before the run was canceled" before. Runs from before the update
  read as they did.
- **Tasks — Staged Files stays quick while a fast run stages files.** Each time a run stages,
  accepts, or rejects a file, the Staged Files page reads only the rows that changed and the counts,
  rather than its whole list, so at four files a second the page is held up for about 1.2 seconds
  in a minute rather than 3. A tab that was hidden or lost its connection reads its whole list once
  when it is shown again.
- **Tasks — A note names the English default "English".** A task's note, report, or option that
  names the languages it works on says "English" for the English default, rather than "English or
  Middle English", as in "Tabularr picked subtitle 1 (English, ASS), because the run works on English
  tracks in ASS." A list with Middle English and no English still names Middle English.
- **UI — Space works after a Ctrl+click.** After a Ctrl+click, a Cmd+click on a Mac, took the check
  off a row or checked a folder, Space and Ctrl+Space checked no row, or the row of an earlier click.
  They now act on the row clicked last, in every table and list whose rows are checked.
- **Deploy — Deleting the data on Windows leaves no tool folder.** When the uninstaller deleted
  Tabularr's data, it left the folders of the Dolby Vision tool, Tesseract and its language models,
  and the Speech Language Model, a download Tabularr kept to go on with later, and the folder of
  any tool a later version adds. It also left four entries of the runtime folder: the locks of the
  folder counts, the records of the scans under way, the saved list of tasks, and the folder the
  service and the tray icon pass an update through. It now deletes every tool, download, and runtime
  file Tabularr put there, and still leaves a folder Tabularr did not install.
- **Deploy — Deleting the data on Windows leaves no file Tabularr wrote.** The uninstaller left the
  pages' read markers and the records of shares that refused a scan in the runtime folder, the sound
  a spoken language check had cut out when it stopped, and the notes of what Tabularr wrote to each
  media server in the watch history folder. Every name Tabularr writes in its data folder now comes
  from one list, which the uninstaller deletes by. Its data page, its other messages, and the removal
  messages of the Linux packages and Homebrew now say that the tools Tabularr downloaded go with the
  database, the settings, and the logs.
- **Deploy — Deleting the data on Windows also deletes the backups from before an update.** The
  uninstaller left the backups an update makes before it starts, with their copies of the settings,
  the working folder beside the database, the scratch folder each process and each scan keeps, six
  files of a stream, the output a Windows port check writes beside a log, and the record of an
  update on a Mac, because the list it deletes by did not name them. The list now names every file
  and folder Tabularr writes in its data folder, and a folder in the temp folder named by digits
  alone is no longer taken for Tabularr's own.
- **Desktop — A second Install Update on a Mac waits for the first.** Install Update chosen again
  while the first one still put the new version in place downloaded it a second time and started a
  second update, which macOS refused, and the run ended as stopped. It now says that the version is
  installed already and starts in a moment, and the app that came back keeps running. When a newer
  release came out meanwhile, Install Update runs again a minute after Tabularr has started on the
  first one and installs the newer release.
- **UI — On a Mac a Ctrl+click on a row opens the row's menu, as a right-click does.** A Ctrl+click
  on a row of the media table, Edit Subtitles, or another list whose rows are checked checked the
  row, and the menu macOS opens for a Ctrl+click closed as soon as it opened. The menu now stays open
  and no row is checked, while a Cmd+click adds a row to the checked ones, as a Ctrl+click does on
  Windows and Linux. Edit Subtitles writes Cmd+click and Ctrl+click with a plus sign, as the rest of
  Tabularr does.
- **Desktop — A second Install Update on a Mac installs nothing again.** Install Update chosen a
  second time while the first ran installed the same version again once the first had finished,
  which closed the window that had just opened again, and macOS could then ask whether to open
  Tabularr. Now the second run says that the version is installed already.
- **Settings — A tool download that stood still says so.** A download from Settings → Media Tools
  that stood still for a minute said that the download server could not be reached, although it
  had been reached.
- **Library — A joined file keeps the details of the part Sonarr or Radarr listed.** Join Video Parts gave
  the joined file the quality, languages, release group, and edition that Sonarr or Radarr had for the
  first part, so where they listed another part, the joined file got new details read from its file
  name. The joined file now keeps the details of whichever part they listed.
- **UI — Reorder Files works for a series of more than about 500 files.** The dialog sent two values for
  every file of the series, and a form keeps at most 1,000 values, so for a long series every button of
  the dialog was refused. It now sends them in one request body that has no such limit.
- **UI — The selection bar of Title Tags works on a full page of 500 links.** A connection's Imported list
  sent two values for each checked link, so with every link of a 500 row page checked, Set Group,
  Set Appearance, Archive, and Direction were refused. Each action now sends only the values it reads.
- **UI — A tab whose live updates were down shows the new file names.** A tab that lost its
  live connection while a rename, a move, or a task ran kept the files' old names, the task's queued and
  running marks on its rows, and the folder totals as they were, until the page was loaded again, because
  nothing replays what a tab missed. When the connection comes back, the table now reads its rows again,
  the rows of a task that ended meanwhile show how it ended, and the folders ask for their totals again.
  A page loaded while a task works also reads its rows once more as soon as its live updates open.
- **Performance — A rename asks Sonarr and Radarr for each title twice.** A run that renamed files read
  the series or the movie of each title four times, to keep the files' details, for the library scan,
  to give the details back, and to read the title into the library. It now reads it once before the files
  move and once after the library scan.
- **Tasks — Emby on Windows lists no file that waits in Staged Files.** Emby running on Windows reads a
  file whose name starts with a dot like any other, so after a library scan of a title's folder it listed a
  file that waited in Staged Files, or one that waited while files traded names, as an episode or a movie
  of its own. Tabularr now puts an empty file named `.ignore` into each folder it makes for a file that
  waits, before the file goes in, which keeps Emby out of the folder, and takes it away with the folder.
  It does so on every system, because the computer Emby runs on counts, not the one Tabularr runs on. A
  folder that already holds a file that waits gets its `.ignore` file when Tabularr starts after the update,
  and ten minutes later each Emby connection that runs on Windows is sent one library scan of that title's
  folder, so Emby stops listing a copy it listed before the update. The scan waits because Windows can go on
  reading a folder on a Samba share as it was for a few minutes after a change made on the server. A later
  start sends nothing.
- **Connections — A library scan of one title on a Windows share reaches only that title in Emby.**
  Tabularr named the folder to Emby and Jellyfin on Windows with forward slashes, such as
  `//nas/media/Shows/Show`, and Emby for Windows took that for no folder it holds and scanned its whole
  library instead. Tabularr now names it as Windows does, `\\nas\media\Shows\Show`, so Emby scans the one
  title.
- **Tasks — A run of Edit Subtitle Tracks in Staged Files names the video of its copy.** The Task Dashboard,
  the task monitor, the task chips, and a chat notification named the copy by the path it waits under, such as
  `.tmp/.Show - S01E08.101188f8.mkv`, and now say "Show - S01E08.mkv in Staged Files". A task event's webhook
  carries the video of each copy in `stagedCopyVideos`.
- **Processing — A new output of a file never takes the name of an earlier one that still waits.** Two outputs
  of one file could draw the same eight characters of a waiting name, and the later output then replaced the
  earlier one in Staged Files, so the earlier output was lost. A name that a file or folder already has is drawn
  again.
- **Tasks — A rejected file's row says it is skipped on later runs only while it is.** The row of
  the run that staged a file you rejected with Skip on Later Runs says "Rejected in Staged Files, and
  skipped on later runs" while the task passes over the file, and only "Rejected in Staged Files" on
  every open page once Allow Again or Return to Staged Files lets the task process it again. A row
  you accepted or rejected no longer says that its output waits in Staged Files.
- **Processing — A split's cut far from where it was expected names the time it was expected at.**
  The row says "Cut at 4:50, at a black screen 0:39 before the expected 5:29." in place of "0:39 from
  where the cut was expected", so the distance can be checked, and a cut later than expected says
  "after". The Staged Files row of such a cut gives the distance once, in its reason.
- **Processing — A cut you set reads as you set it.** A cut set to 5:10.00 in Adjust Cuts read "Cut
  at 5:09.9, where you set the cut." on its row, and now reads 5:10.0.
- **Processing — The Outputs panel of a split gives its cuts and its parts' starts to the tenth of a
  second.** In Staged Files the strip of a split read "Cut at 1:10" and its second part started at
  1:10 for a cut at 1:09.999, and they now read "Cut at 1:10.0" and 1:10.0, as the file's row does.
- **Diagnostics — The message of a split names the file that was split.** File Changed by Task
  said "split Show - S01E25 - Title.mkv", the first part, and now names the file the parts replaced,
  such as "split Show - S01E25-E26 - Title.mkv", in a webhook, a script, and a chat message.
- **Tasks — A file a canceled run was working on says so.** Its row said "Not reached before the
  run was canceled", and now says "Canceled while the run was working on it", for a file, a season,
  or a title in every task. The Task Monitor counts it apart, in a line such as "1 file was canceled
  while the run was working on it", and the files the run never reached keep their own line.
- **Tasks — Undo Move brings back the file a canceled move was in the middle of.** When Move Files
  was canceled just after it moved a file out of your libraries, or into another library, the
  library still listed the file at its old place, and Undo Move left it where the move had put it,
  with a warning that Tabularr had no record of it. Undo Move now brings that file back with the
  others, under its own record.
- **Tasks — Undo Move of files moved out of a work folder makes no work folders.** While Tasks
  Outside Libraries was on, Undo Move of a move out of a work folder added a work folder for each
  folder it brought files back from. Undo Move now brings the files back into the work folder they
  came from and adds no other work folder.
- **Processing — A dialogue line that reads "- No." comes out of OCR as "- No.".** Tesseract reads
  the No of a dialogue line in a large picture subtitle as a backslash and a bracket, as in `= \[e}`
  or `= \\[o}`, and its dash as an equals sign. Add SRT Files from Image-Based Subtitles now writes
  such a line as `- No.`, in every language it reads, and an equals sign that opens a line before a
  word as the dialogue dash. Fix Subtitle Files' Repair Text Errors repairs the same misreading of
  No in English, French, Swedish, and Spanish subtitles, and New Subtitles' Text errors counts it
  after the update. The full stop is a guess where the picture held a comma, which a person who
  checks the subtitle sees.
- **UI — A move, a rename, or the trash counts as a change in File History.** File History
  listed a run that moved a file, renamed it, moved it to the trash, or brought it back as
  *No Change*, hidden behind *Skipped*, while the task monitor's row of the same run said
  *Changed*. Such a run now shows as *Changed* with the other changes, and Get a file's history in
  the API gives its state as `changed`. A run that read the file and changed nothing stays
  *No Change*.
- **UI — Option with a letter and Cmd with an arrow work on a Mac.** A key such as Alt+L, chosen
  on another computer, did nothing on a Mac, where Option types another character, and could not be
  recorded there. Cmd with an arrow key also moves a cue's start and end on the sound of Edit
  Subtitles, where only Ctrl did, which macOS uses to move between its desktops.
- **UI — Save in the Edit step of Edit Subtitles works at the first click.** A cue you typed in and
  did not leave was not saved by a click on Save, which stayed dimmed and then moved, so it took a
  second click. The step now counts what you type at once, so Save is ready where it stands, Ctrl+S
  saves from the box you type in, and leaving the step or closing the dialog asks about it. Undo
  still takes back everything typed in a box at once, not one letter.
- **Desktop — A Mac update that another account's app stands in the way of says what to do.** When
  another account on the Mac installed Tabularr, the update works, but this account cannot delete
  the old version, which stays in a hidden folder. Last Update on Settings → Status now says where
  that folder is and how to delete it, until it is gone.
- **Desktop — A Mac update that could not copy the new app says why.** A full disk is named with the
  space the update needs and the space that is free, also when it fills up during the download, and a
  folder this account may not write to is named with what you can do about it.
- **UI — Edit Subtitles offers Fix for a WebVTT file, and the Fix step previews it.** Fix Subtitle Files
  fixes WebVTT files, but Edit Subtitles turned Fix off for one, saying "Fix reads SRT subtitles only.", and
  the Fix step said "The subtitle must be an SRT file." when an address opened it on one. The step now
  shows the fix as the task writes it, in WebVTT with the file's header, notes, and cue settings, and Fix
  writes what it shows.
- **Tasks — Fix Subtitle Files can leave the fix of a WebVTT file to wait in Staged Files.** With Finished
  Output set to Always Wait, the run failed on a WebVTT file with "Could not write the staged subtitle".
- **UI — The Rename, Release Info, Move, Copy, Bulk Rename, and Delete dialogs act on the file that took
  the place of a replaced one.** When a task replaced a file while one of these dialogs was open, Rename
  said "The file is no longer in the library.", Release Info said "None of the selected files is in the
  library.", Move and Copy said "The library holds no file of this selection.", Bulk Rename found no files
  to rename, and Delete said "There is nothing to delete." They now change the new file, and a task you
  start from such a dialog names the new file too.
- **Library — A converted file keeps its details in Sonarr and Radarr.** When a task installed its new
  file under another extension or another file name, as Convert to MKV installs an MP4 as an MKV,
  Sonarr and Radarr made the new file a record of their own at their next library scan, and its
  quality, revision, languages, release group, and edition were read from the new file name and the
  picture. The new file now keeps the details and the episode or movie of the file it replaced, both
  at Install and when you accept it in Staged Files.
- **Library — Undo Rename gives a file its earlier details in Sonarr, Radarr, and Lidarr.** When the new
  file name of a rename stated a release group, a quality, or an edition, the file took it, and Undo
  Rename gave the old file name back while the file kept the detail the new name had stated. Undo
  Rename now gives each file the quality, revision, languages, release group, and edition it had
  before the rename, unless you or Sonarr changed them after the rename, which then stay.
- **Library — The library shows the subtitles that Sonarr or Radarr renamed at once.** Rename Files in
  Media Manager left the rows of subtitles such as `.en.2.srt` under their old file names until the
  next library scan of the title, because Sonarr and Radarr give such a file a file name of their own
  format. The run now finds each one in the title's folder, so the library lists it under its new file
  name when the run ends.
- **Library — The Status page says what to check for files that wait for Sonarr or Radarr.** Files beside
  a video whose rename Sonarr or Radarr had not finished when a task stopped were listed as if the
  task had renamed the video, with an instruction about disks and folders. The row now says that the
  task waited for that app to rename the video, and to check that the app is running and reachable.
- **UI — Adjust Cuts and Choose Where to Cut keep the focus when they draw again.** A dialog opened
  with the keyboard put the focus on the page behind it as soon as the keyframes near the cut
  arrived, and changing the episode a part becomes did the same, so the arrow keys no longer moved
  the cut. The focus now stays on the cut, the button, or the field it was on.
- **UI — A page that names a replaced file shows the file that took its place.** The player, the download,
  the MediaInfo view, the subtitles, and Edit Tracks answered with nothing, or said that the file is not in
  the library, when a task replaced the file after the page was opened. A subtitle you upload now goes
  beside the new video too.
- **UI — A very long subtitle opens in every step of Edit Subtitles.** Edit ran out of memory with about
  90,000 cues, Fix with about 30,000, and Cover Burned-in Subtitles with about 10,000, and the dialog then
  stayed on the list with no message.
- **UI — The cues of Edit Subtitles stay where you scrolled them when you change an option.** In a step
  with one subtitle, every change of an option moved the cues up by about a third, and Label went back to
  its first cue.
- **Processing — A subtitle track keeps its own check when its video is written again.** Two translations of
  one subtitle have the same number of lines, so a track could get the check of the other language.
- **UI — A folder that a task emptied leaves the table when the task ends.** After Move Files
  took every file of a folder to a place outside your libraries, the open Media Table kept listing the
  folder with "Move Files 10 of 10" until the page was read again. The folder now goes once the task
  has ended, in Folder View, Tree View, and Posters View, and so does one that Move to Trash, a
  rename, an undo, or a library scan finds empty. The table stays where it was, and the keyboard goes
  on from the next row.
- **Tasks — Undo Move brings back files that were moved out of your libraries.** Undo Move on such a
  run of Move Files, or on the undo of an import, answered that no file of the task is in the library
  and moved nothing. Each file now goes back to its folder with its subtitles, as the same file, with
  its File Added date, its MediaInfo, and its history. A file that was changed or replaced meanwhile
  stays where it is, and its row in the task monitor says why.
- **Tasks — Undo Move of an import on Windows moves every file back.** It moved only the subtitles
  back and left the videos and the images in the library, with no word of it in the task monitor. It
  now moves every file back, also for an import that ran before this update.
- **UI — The table stays where you left it when a task adds many files above it.** When an
  undo, an import, or a library scan added more than a few hundred files above the rows on the screen,
  the table showed other rows at the same scroll position. It now keeps the same rows on the screen.
- **Library — A title whose files left every library and came back opens the right folder again.**
  After a title's folder was moved outside your libraries and back by hand, its poster still led to
  the folder outside, which holds no file.
- **Tasks — Copy Files, Move Files, Import Files, and Rename Files no longer skip a file they already
  processed.** A file you copied once was skipped when you copied it to a second folder, with the
  reason "Already processed by this task", and a file you moved out of your libraries and back was
  skipped by its next move.
- **Tasks — No media server lists a file that still waits in Staged Files.** Where a program such as
  Autoscan asks Plex to scan the folder of every file that appears, Plex listed the parts of a split
  that waited in the hidden `.tmp` folder, as versions of the episode or as episodes of their own, and
  Plex showed a subtitle file that waited there as a subtitle of its movie. Tabularr now puts a dot in
  front of the name of every file it has not put in its place yet and `.tabularr-part` at its end, such
  as `.Firefly - S01E01.3f9a1c2e.mkv.tabularr-part`, and Plex, Jellyfin, Emby, Sonarr, Radarr, and
  Lidarr read no file whose name ends in `.tabularr-part`. Each new file is the same as before, and it
  gets its real name when you accept it. A file that was already waiting when you update keeps the name
  it has, and you accept or reject it as before. If Plex still lists one after you reject it, choose
  Scan Library Files in Plex. A double click no longer opens a waiting file, so copy its path in Staged
  Files to open it in another program.
- **Tasks — A file with a name near the limit of 255 bytes can be split and joined.** Tools write a
  few helper files beside the new one, named after it with an ending more. For such a name the
  helper's name was too long for the disk, so the task failed.
- **Processing — *Edit* opens a subtitle track of a waiting video every time.** On Staged Files, *Edit*
  beside a subtitle track of a waiting MKV sometimes said that the track could not be read, because
  the dialog asks for the track twice at once and one answer took the other's file away. The same
  could give one track the text of another when two videos were read at the same moment.
- **Library — A file keeps its versions wherever it is renamed or moved.** A file's History, its
  checked subtitles, and its File Versions belong to the file and go with it. A file that was renamed to
  another episode, moved to another title's folder, or traded names with another file could lose its
  earlier versions or be listed with another file's, depending on whether a task, Sonarr, or a person
  had renamed it and which library scan found it. A file that comes back while another has taken its
  place, as from a backup, has its own versions again, and the other file keeps the ones since. The
  update joins the earlier versions of files that were renamed or moved before it.
- **Library — A library scan leaves the folders of a running move alone.** A library scan that ran while
  Move Files, Rename Files, or Rename Title Folders was working could make a second title of a folder
  that the task was still filling, and then the task could not give the title its new folder. The scan
  now leaves the folders the task is working on as they are and reads every other folder. Its closing
  line says how many folders it left, and Tabularr scans them by itself once the task has ended, also
  after the task was stopped. A title that an earlier move left twice becomes one title again at the
  next library scan, also where the move had emptied its whole library folder.
- **Tasks — One title that cannot take its new folder no longer keeps the others from being updated.**
  When another title held the new folder, the task did not tell Sonarr, Radarr, Lidarr, or the media
  servers about that title's files, and Lidarr's other albums kept their old folders in Tabularr. Every
  app is told now, the task's log names the title, and the next library scan merges the two titles.
- **Tasks — Restore Watch History After Renames no longer says that a media server did not take a mark
  that it took.** A media server can answer with the marks from before for a moment after Tabularr wrote
  the new ones. The task now reads the marks that differ once more, two seconds later, before it lists
  them as marks the server did not take.
- **Settings — Change Media Location moves a library back to a folder where one of its titles was left
  without files.** It refused such a location as one that already holds a title. That title now joins
  the title that moves to its folder, with its history, and Title History says why, so Split Apart can
  take it apart again. A title there that holds files, and a library path there, still keep the
  location from changing.
- **Tasks — A move that is stopped still tells Sonarr and Radarr where its titles went.** A Move Files
  run that was canceled, or that stopped because its worker or Tabularr was closed, did not tell Sonarr
  and Radarr of the titles it had moved whole, so they kept the old folders. Tabularr now tells them
  once the run is over, before it scans the folders, with one request for each title it moved whole. A
  title it moved in part is not told.
- **Tasks — The reads a media server owes after a task are no longer lost on a busy database.** When
  another task, such as Read Detailed MediaInfo, wrote while a task ended, Tabularr could give up on
  writing down which titles each media server had to read again, so it never checked that the server
  showed them. It now waits for the database, as for the task's other writes.
- **Tasks — A task keeps the history of a file that was renamed before any library scan.** A task
  handed a file that was renamed or moved after the last library scan took it as a new file, so the
  library listed it twice, once without its history, until the next library scan. The task now finds
  the file the library knew, by its size and contents, as a library scan does.
- **Library — A library scan that finds many folders gone no longer holds the database for minutes.**
  When a scan finds files gone, it clears the MediaInfo and the other data Tabularr can read again
  for them, and it read every removed file of the library again for each 200 folders it cleared, so
  on a large library each 200 folders held every other write for about 40 seconds. It now finds the
  removed files of those folders by their paths.
- **Library — A library scan that finds many copies of the same episodes is much faster.** For each
  new copy of an episode, a scan asked the disk about every copy of that episode it had found before,
  to see whether one of them was gone, so a folder of 60,000 copies of 20,000 series took longer for
  each copy than for the one before. Tabularr now keeps a count of the files of each version of an
  episode, and a scan asks the disk about none of them. On a test computer the 60,000 copies took 194
  seconds, where they took 3 hours and 49 minutes.
- **Connections — Restoring watch history no longer reports marks as failed that the server took a few
  seconds late.** A restore read each mark again 2 seconds after it wrote an account's marks and called
  every mark that still differed one the server did not take, though a server can take a mark seconds
  after it answers. It now reads the marks that differ again once it wrote every account, at waits that
  grow up to 62 seconds in all, and stops waiting as soon as every mark holds.
- **Library — A library scan that finds many folders gone lets other writes in while it clears them.**
  A scan marked every gone file and cleared its MediaInfo and the other data Tabularr can read again in
  one step, so with 20,000 folders gone every other write, such as a task's or a page's, waited about
  10 seconds. It now clears the folders a part at a time and lets other writes in between, so none
  waits more than a third of a second. A scan that is stopped partway leaves the rest for the next
  library scan.
- **Tasks — A move or rename of many files no longer slows down as it goes.** For each file it moved
  or renamed, a run looked up what it had written down for Sonarr and Radarr about the file, and that
  lookup read every record the run had written before, so the last files of a large run took much
  longer than the first. It now finds the file's record at once. On a test server that lookup took 279
  seconds of a move of 51,791 files.
- **Library — A library scan that merges many titles no longer keeps everything else from writing.** A
  scan that found thousands of folders copied into one folder merged their titles one after another,
  each slower than the one before, and held the database the whole time, so tasks, pages, and the
  background runner failed with "database is locked" and the Media table did not answer. Each merge
  now takes about the same time however large the title it joins, the merges go in batches, and other
  writers write between two batches. A scan stopped between two batches leaves each title merged or
  as it was, and the next scan merges the rest.
- **Settings — Change Media Location no longer refuses a location for a library path you removed.** A
  library path that was removed, and the files of it that are gone, no longer hold a file name at the
  new location.
- **Connections — Jellyfin and Emby get one library scan, not two, for a title folder that is gone.**
  Where a gone title folder was also the own folder of a smaller library, Tabularr asked for that folder
  and for the library that holds it, and Jellyfin then read the whole larger library twice. Tabularr now
  asks for the larger library alone, which reaches the folder too.
- **UI — Compare shows on a version whose next one was renamed or moved later.** In a file's History, a
  version had no Compare once the version after it had been renamed, although Tabularr could still read
  both, and Compare in the Task Monitor opened with a message that the file could not be read. Compare
  now reads the version where it is now and names it by its new name, for a video, a song, and a subtitle
  file, and for the parts of a split.
- **Tasks — The Staged button counts every waiting file while a run still works.** A file that waited
  for your approval was left out of the number in the top bar until its run ended, and the number on
  the Staged Files page counted a file that a split or a join was still putting in place. The button,
  the page, its chips, and the Task Dashboard now count the same files.
- **Tasks — A page that is open shows why a file waits as soon as a stopped install ends.** When a split
  or a join was stopped, failed, or lost its worker while it put its parts in place, an open Staged
  Files page could go on showing the file as being installed, with Accept and Reject turned off, and the
  number on the Staged button was one short until the page was loaded again. Every open page now reads
  again when such a run ends, after a restart of Tabularr too, so the row says why it waits and can be
  accepted or rejected. A file that was installed well now also leaves an open page by itself.
- **Tasks — Reject names the right runs when you reject files of several runs.** With Skip on Later
  Runs, its question spoke of one task and one run whichever files were selected. It now says that
  the files' tasks pass over them, and that you allow them again from each run's Skipped tab.
- **UI — The totals at the top of Staged Files stay on the page with a large browser font.** With a
  larger font set in the browser, the last totals ran past the right edge of a narrow window, where
  nothing could show them. They now go to a second line when they do not fit beside the sentence.
- **UI — A screen reader names the file that Accept installs and the sort that the size heading
  applies.** In Staged Files, each row's Accept said only "Accept", and the heading that holds the
  percentage and size sorts did not say which of the two was applied.
- **UI — A page that updates itself keeps your place.** When a list on a page such as Staged Files
  gained its first or lost its last page controls, the list was drawn anew, so the keyboard focus left
  the button it was on and an open preview started over.
- **Desktop — On a Mac with a nearly full disk, the app starts again once there is room.** The first
  open of a new version copies its server, and macOS could leave out the files there was no room for
  and still say the copy was made. The app then kept that copy, so it never started, even after you
  freed space. It now checks the copy, says at once that there is not enough space, and copies the
  server again when you click Start Server or open the app again.
- **Desktop — On a Mac, the server follows an app you replaced while it was closed.** With Open in the
  Menu Bar When I Sign In on, an app replaced by hand and next started at sign-in showed its menu bar
  icon while the old version of the server went on running, until you opened a window. The app now
  starts its own server in both cases. Opening an app you moved or renamed also points Open in the
  Menu Bar When I Sign In at its new place right away.
- **Library — A file's History no longer lists a file that only had the same path once.** When a file
  was renamed and another file later arrived at the old path, the History of each listed the other as
  a version of its own, as two extras that traded names showed. A file replaced in place still lists
  the file before it.
- **UI — A filter by People Count or Distinct Role Count finds every file whose column passes it.**
  A filter such as People Count > 5 left out some files that the column showed with 6 people or more,
  and Distinct Role Count did the same. Each filter now reads the number the column shows.
- **Backup — Restore Complete shows every note after a restore that the next start applies.** On
  Windows, and after a restore of a backup from an earlier version, the next start of Tabularr applies
  the settings of the backup. With two or more web workers, another worker could close the report
  before its notes were in it, so Restore Complete looked as if nothing needed your attention. When
  the process that applied the settings was stopped, every page went on with the settings from
  before the restore until a later start. Every worker, and the background runner, now waits until
  the settings are applied, and another takes over at once when the one that applies them stops.
  Settings that could not be applied are named in the report.
- **Tasks — The Task Dashboard opens quickly when the history holds very large runs.** To list one
  page of the history, Tabularr read the whole list of files of every run in it. With 5,000 runs in
  a test, 30 of them of 50,000 files, the list took 7 seconds to read and now takes a few
  milliseconds.
- **Performance — The web server gives back the memory that a very large request took.** After Undo Move
  on a run of 50,000 files, the web server kept about 90 MB that nothing used. On a server
  with 1 GB of memory and no swap, the run itself then had no room, Linux stopped the web server, and
  the Undo failed after its first files. The memory now goes back as soon as the request is answered,
  and the same Undo runs to its end.
- **Library — A file that moves while its MediaInfo values are worked out in the background gets them
  in the same pass.** After an update, the background runner works out the new values of every file.
  A file that a task moved or renamed meanwhile was passed over until its next look, up to 6 hours
  later, so a filter or a sort by such a value left the file out until then. Read Detailed MediaInfo
  also leaves a file that a task moves during its read for later. It gave a warning that MediaInfo
  could not read the file, and left the file out from then on unless you ran the task on it.
- **Library — A library scan leaves a file on the episode Sonarr has it on.** A file whose file name
  gives two episodes, such as `S01E05E06`, and that Sonarr has on one of them, went back to both at
  the next library scan of its folder. It now stays where Sonarr has it through every scan, Scan &
  Update, the folder watcher, and a restart, until Sonarr moves it.
- **Processing — Reorder Files renames files that trade names.** When two files each took the name
  the other one had, Sonarr renamed neither, and Rename Files in Media Manager waited a minute for
  each and left both with their old names. Files that trade names, two or more, are now each renamed
  once through Sonarr or Radarr, and their subtitles and other sidecars stay with their videos. The
  subtitles, NFO files, and images that Sonarr deletes when it moves a file to another episode are
  kept. When a file outside the run has the name, the task says so and waits for nothing. Rename Files
  in Media Manager has Undo Rename now.
- **Processing — Every rename lets files trade names.** When two files each take the name the other
  one has, or more files take each other's names in a ring, Rename Files to Episode Order, Rename from
  Template, and Bulk Rename left them with their old names, and the Bulk Rename dialog marked them as
  a conflict. Each file now gets its new name in one run, with its subtitles, NFO file, images, and
  folders beside it, and Undo Rename gives every old name back. When one of the files cannot be
  renamed, all of them keep their names, and the report says which file stopped them and why. Bulk
  Rename marks only a real conflict, and List mode gives such files the names you typed, without a
  number, while Auto Resolve Conflicting Names is on.
- **Connections — A renamed file keeps its details in Sonarr, Radarr, and Lidarr.** After Tabularr renamed
  a file, the media manager read it as a new one, so it lost its release group, its languages, and
  whether it was a proper, and its quality became the one the new file name suggests. Each file now
  keeps them, and only what the new file name says takes their place. This holds for every task that
  renames or moves files and for Undo Rename, and needs no permission in the connection. When the
  media manager does not answer, Tabularr gives the details back once it does, and the Status page
  names what still waits.
- **Tasks — Undo Rename gives every file its name back after a power cut.** When the computer lost its
  power during a run that renames or moves files, Undo Rename could miss the last files that the run
  had renamed, and they kept their new file names. Tabularr now has each rename on the disk before
  it makes it.
- **Tasks — List mode of Bulk Rename keeps the text after a dot.** With Keep Original Extensions on, a
  name such as Mr. Robot lost everything after its last dot. Only an extension is replaced now, so
  Mr. Robot becomes Mr. Robot.mkv, and a name that ends in a number, such as Version 2.0, stays whole.
- **Processing — Rename Files in Media Manager keeps each subtitle with its own video.** After files
  had changed episodes in Sonarr, Sonarr could rename a subtitle along with the video that has the
  episode in the subtitle's file name, so the subtitle ended beside another video. The files beside
  such videos now wait until Sonarr has renamed the videos, and then get the new names.
- **Processing — Undo Rename works for videos that have seek previews.** Rename Files in Media Manager
  could not be undone when Jellyfin kept seek previews in a folder beside one of the videos. Undo
  Rename now gives such a folder its old name back with the video.
- **Tasks — A rename that stopped in the middle finishes by itself.** When Tabularr, its service, or
  the computer stopped while files traded names, or between a video and its subtitles, a video could
  wait in a hidden folder, missing in Sonarr, Radarr, and every media server, until you ran a task
  that changes files. The new system task Finish Stopped Renames now gives those files their names
  within about a minute, at the next start or while Tabularr runs, and your media servers get a
  library scan of the folder. A library scan of Tabularr that runs in between leaves those files as
  they are. When the task cannot finish, such as while the disk is away, the Status page names the
  file, the folder it waits in, and what you can do, and Tabularr tries again by itself. This also
  holds after the computer lost its power.
- **Tasks — A task stopped in the middle of a move on an NFS share is followed up right.** An NFS
  share can show a file under its old name for more than a minute after the task that renamed it was
  killed. In that time, Undo Rename left the file with its new name, Restore said the file could not
  be moved although it was back, the trash did not list a file that was in it, and Reject could delete
  a part of joined episodes that had no other copy. Each now asks the folder which files it holds.
- **Connections — Recent Requests names every episode Plex asked about.** A request for a file of
  several episodes named only the first of them, and now reads as the Media table does, such as
  S02E18-E19. A request from before the update still names the first.
- **Library — An episode counts as removed only while no file holds it.** When a file of two episodes
  was replaced by a file of one of them, List Library File History and the exported library list
  no longer listed the other episode, and when both came back in a file each, they still listed the
  old file. A removed file is now listed until every episode it held has a file, and the list says
  which episode is still missing. Find Untracked Episode Files names the files Sonarr tracks only
  when they hold each episode of the file, and the check that stops a library scan or a cleanup when
  many files are missing counts a file as replaced only when each of its episodes has one.
- **UI — The totals of a season and of a title count each file and each episode once.** The total
  size and the averages of a season or a disc added a file of two episodes twice. Title Total
  Duration added an episode again for each file that held it together with others, Items in Title
  counted episodes whose files are gone, and the three counts of Calc: Episode / Track read only the
  first episode of a file that holds several. Folder View's total duration of a folder counted two
  copies of an episode twice, and the total runtime of a title's panel added every copy and extra.
- **UI — Every text names each episode of a file that holds several.** New Subtitles, Edit
  Subtitles, the messages of subtitle downloads, the chat notifications, the sentence of a title that
  waits for a file, the logs of the Find Mixed tasks, and the sentence about an episode's NFO file
  named only the first episode, or wrote S01E04-E06 for a file of episodes 4 and 6. Set File Titles
  from Media Titles writes the number of each episode too. When only the second episode in an NFO file
  has a wrong number, the sentence compares it with the second episode of the video.
- **UI — The options button of the library band is as high as Explore Library beside it.**
- **Connections — A run names a connection that answered only with errors.** A run in which Sonarr,
  Radarr, Lidarr, Plex, Jellyfin, or Emby answered every request with an error of its own, or with
  an answer that Tabularr cannot read, ended as Completed. It now names that connection first, with
  the reason, and ends Completed with errors, as it does for one that did not answer at all.
- **Deploy — An update on Windows no longer says that you answered No when nobody did.** Windows
  closes its prompt by itself after about two minutes, and Settings > Status then said that you had
  answered No. It now says that the installer was not allowed.
- **Tasks — Lock and Unlock Titles and Summaries in Media Servers name the reason of every server.**
  When a series or a movie is in several media servers and the run changed none of them, its row in
  the Task Monitor gave the reason of one server alone. It now gives the reason when every server
  has the same one, and otherwise counts the servers and the reasons, with a line for each reason
  that names its servers. Such a row is Blocked, because at least one server has something left to
  do, where a run that found everything locked already on one server said No Change.
- **Tasks — Write .plexmatch Files counts the files whose episode Plex lists nowhere.** A file that
  Plex shows as the wrong episode, and whose own episode Plex's list of the order has at no number or
  at more than one, gets no line. The row of its series in the Task Monitor counted it among the
  files that are right by their names, and now counts it in a line of its own.
- **Tasks — Retime Embedded Subtitles, Fix Embedded Subtitles, Check Actual Subtitle Language, and
  Embed Subtitles name every reason they left a subtitle.** When none of a video's subtitles
  changed and they were left for different reasons, the row in the Task Monitor gave one of the
  reasons, or a general one such as "No track synced to the audio". It now gives the reason when
  every subtitle was left for the same one, such as "The language of the text could not be told",
  and counts the subtitles and the reasons when they differ, with a line for each reason that names
  its subtitles. Fix Embedded Subtitles also listed a track the fix would take more than half the
  cues from under No fix needed. It lists such a track under Would lose too many cues, and a video
  with no other change is Blocked, so you find it. Embed Subtitles told an MP4 whose only text
  subtitle file is in another language that an MP4 takes text subtitles only, and now names the
  language it looked for.
- **Library — A renamed video's subtitles and other sidecars keep their whole ending on a Mac.** An accented
  letter can be stored in two ways, and where the video used one and its subtitle the other, a rename
  with Rename Sidecars on cut the subtitle's name in the wrong place, so `Amélie.en.srt` could become
  `New Name1).en.srt` or `New Namen.srt`. The ending is now kept as it is, and the same holds on a
  drive that ignores letter case for a letter that is longer in capitals.
- **UI — An HEVC video in an MKV plays to its end in Safari and in the Mac app, and an H.264 one with
  open GOPs plays in every browser.** An HEVC video made with x265's own settings stopped about two
  seconds after it started, and a seek never found its picture. In another browser that plays HEVC, it
  lost a few pictures at each keyframe. An H.264 video whose keyframes depend on the pictures before
  them, as many recordings of a broadcast have, stopped at its second keyframe wherever Tabularr sends
  it in parts, such as an MKV in Safari or one with Dolby Digital sound in Chrome. Both now play, and a
  seek lands where you ask.
- **Library — Renaming a folder in letter case alone works on Windows, on a Mac, and on a share that ignores
  letter case.** Renaming `the office` to `The Office` ended with "File is already in the destination
  folder" for every file, and the folder kept its name. The folder is now renamed, with everything in
  it, and Undo Move puts the old letter case back.
- **Settings — A tool you install with your system's package manager is found without a restart.**
  Media Tools and the tasks kept saying that Tesseract, FFmpeg, or another tool was not installed after
  you ran the command the page shows, until Tabularr restarted or a setting was saved. Reload the page a
  few seconds after the command is done, and the tool is there.
- **Library — Monitor for Changes starts by itself once you install the tool it needs.** On Linux and on a
  Mac, a Tabularr that started without `inotifywait` or `fswatch` named the command that installs it,
  and then watched no folder until it restarted. It now looks for the tool again every minute.
- **Settings — The sentence under a Settings page's title is shown whole.** It ended in three dots on
  Scanning, Tasks, General, Database, and Desktop in a window 1024 pixels wide, because it was held
  in the column of the title. It now has the whole width of the header, which is no taller, and
  nothing in the header moves when "Settings saved." appears and fades.
- **Library — The last line of a library scan's progress says "MediaInfo and matching done".** It said
  "Enrichment done", a word no setting uses any more. A library scan that reads no MediaInfo says
  "Matching done".
- **Backup — The pages that restore a backup say what happens to your libraries and connections.**
  The page offered after a restart said that a restore leaves them as they are, and the page shown
  when the database does not open and the message after a restore said that config.json holds them.
  The database holds them, so a restore puts back the libraries and connections of the backup, and
  a new database takes them from the copy in libraries-and-connections.json. A backup that cannot
  be unpacked is now named with the reason, and the status lines of the Backups and Database pages
  show the name of a page or a button as a name.
- **Connections — Plex, Jellyfin, and Emby hear of a change in a title whose folder is a library of
  its own.** Where one library holds every series and another holds the folder of a single one of
  them, Tabularr sent Jellyfin and Emby no library scan of that series' folder, and Plex one for
  the smaller library alone, so after a rename they went on showing the old file names, and Restore
  Watch History After Renames waited 30 minutes for them. Tabularr now sends the library scan of
  such a folder to every library that holds it, for a series, for a movie, and for a library over a
  single season. Emby can read that folder in the smaller library alone, so Emby is also sent one
  library scan of the library that holds the series or movie among others, at the end of the run.
  Where no other library holds the title, as with a library that has a single series, Jellyfin and
  Emby are sent one library scan of its folder at the end of the run, where they were sent none.
- **Tasks — Rename Title Folders from Template gives a folder back a name that the same title had
  before.** When a person had renamed a title's folder by hand and a library scan had found it, the
  task could not give the folder its old name back and failed with "The new folder name is taken",
  because Tabularr still kept the old name for the same title. The folder now takes the name, the
  title stays one title after the next library scan, Split Apart still gives both titles back, and
  the Title History says what happened to each folder. Change Media Location likewise moves a
  library back to a location whose names only its own titles had before.
- **Processing — A cue you edit in a waiting MP4 no longer disappears when it overlaps another.** An
  MP4, M4V, or MOV video shows one cue at a time, and when two cues started together, Edit Subtitle
  Tracks in Staged Files wrote one of them with no time on screen. A cue that overlaps the next one
  now ends where the next one starts, and cues that start together become one cue with both texts.
  The Edit step says so on each such cue before you save, and the run says how many cues it
  shortened and joined.
- **Processing — A subtitle track that a task rewrites in an MKV no longer reads as a dubbed track.**
  A rewrite wrote every flag the track never had as off, and a player takes an Original flag that is
  off to mean a dub. A rewritten track now names only the flags it had.
- **Processing — On Windows, a video that plays in Tabularr's own player can be replaced, moved,
  renamed, deleted, and restored.** Windows does not move a file that is being read, so a task, Move,
  Rename, Move to Trash, or Restore could fail with "being used by another process" while the video
  played, or while Tabularr read its subtitles or its waveform for a page. Tabularr now ends its own
  reads of a file just before it moves the file. The player goes on with the video it opened, after a
  short pause when Tabularr converts it.
- **UI — A video goes on playing after a task replaced it.** A video the browser plays without a
  conversion stopped without a word once its next part was read, and one that Tabularr converts
  waited about 30 seconds. Both now go on where they were, and a video that can no longer be played
  says why.
- **Processing — The text subtitles of a MOV video are read.** Extract Subtitles, Fix, Clean, and
  Retime Embedded Subtitles, Remove ASS Tags from Embedded SRT, and Check Actual Subtitle Language
  failed on them or passed them by, because a MOV names its text tracks in another way than an MP4.
- **Processing — An MP4 with chapters keeps its chapter track with FFmpeg 9.1.** With that version, a
  task that wrote a subtitle track into an MP4, M4V, or MOV video with chapters of more than about six
  minutes failed with "The track listing is not JSON", or left the chapter track out.
- **Processing — Fix, Clean, and Convert read every cue of a WebVTT subtitle.** Text after a line that
  holds only spaces was lost, and a cue that follows another with no empty line between them was read
  as text of the one before it.
- **Tasks — A stopped run leaves no track file behind.** A run that writes a subtitle track into an MKV
  and was stopped during the write left a small file in the folder `.tmp` beside the video.
- **Processing — Two tasks that write into one folder at the same moment no longer fail each other.**
  The task that finished first could remove the temporary folder that both use just before the other
  wrote its file there, and the other then failed with "Failed to open stream".
- **Library — A WebVTT track that FFmpeg wrote into an MKV or a WebM is listed as WebVTT.** Edit
  Subtitles called its format Other and offered nothing for it.
- **Connections — Jellyfin and Emby hear of a change in a title whose folder is a library of its
  own.** Where one library holds every series and another holds the folder of a single one of
  them, Tabularr sent Jellyfin and Emby no library scan of that series' folder, so after a rename
  they went on showing the old file names, and Restore Watch History After Renames waited 30
  minutes for them. Tabularr now sends the library scan of such a folder, for a series and for a
  movie. Emby can read that folder in the smaller library alone, so Emby is also sent one library
  scan of the library that holds the series or movie among others, at the end of the run.
- **Tasks — Restore Watch History After Renames no longer waits 30 minutes for a media server that
  Tabularr did not ask for a library scan.** A media server whose connection has Scan Requests set
  to Off, or that refused the library scan, does not read a rename by itself, and the task waited
  for it three times. It now puts back the marks on the other servers, and its closing line names
  the server it left out, the reason, and what to do. The watch history stays saved, and Tabularr
  puts it back by itself after you scan the library in that server.
- **Connections — Restore Watch History After Renames puts back the marks of a series that two Emby
  libraries hold.** The task took such a series for one that the two libraries show in two episode
  orders, looked for its old items, which Emby had replaced, and said that the marks were left out
  because their files were not found. It now puts each mark back on its own file in both libraries,
  also where one of the two still listed the file names from before an earlier rename.
- **Connections — Plex stops listing a title at the folder it left.** When Tabularr renamed or
  moved a title folder and one of its videos had an identical copy elsewhere in the library, Plex
  listed that video at its new path and went on listing it at the old one, and Restore Watch
  History After Renames waited 30 minutes for it. Tabularr now sends Plex one library scan of the
  old folder, only after Plex lists every file of the title at its new path and only while the
  old folder is gone from the disk, which keeps the title's watched marks, added dates, and
  collections. After a rename without Keep Watch History, the next Scan & Update finds such a
  path.
- **UI — Every page loads without counting the albums with no match again.** The Unplaced Albums
  warning counted the albums of every library path on each page, 60 reads a page with 60 library
  paths, which made each page slower on a large music library. Each page now reads one stored
  answer, and a change in the library still brings the warning up to date.
- **Settings — Copy Formats from Sonarr and Copy Formats from Radarr say why a copy failed, and show
  that they are working.** The message says whether the service did not answer or refused its API
  key, and the button is busy until the service answers, which can take half a minute.
- **Settings — The examples of the Wrap menu show your own version tag prefix.** They showed the
  built-in prefix whatever Prefix held, and typing a prefix removed every option's description.
- **Settings — A default whose preset or library was deleted shows what the Media Table opens with.**
  Default Column Preset and Default Filter Preset showed an empty box, and Default Library counted
  libraries that are gone. While the presets or the libraries cannot be read, each default stays as
  you saved it, its row says that they could not be read, and saving the page no longer turns the
  Default Style Presets off.
- **Settings — An open help in the Health section of Status says what the row under it says.** When the
  section was drawn again, such as after the live connection came back, an open help went on naming
  the connections it was opened with, or closed when an item above it came or went. It now takes the
  new words and stays open.
- **UI — A screen reader reads the name, the badge, and the description of a menu's option as separate
  words.** It read them as one word, such as "AutomaticDefaultFollows".
- **Settings — The settings search finds the Scanning, Naming Formats, and Media Table rows by their
  earlier words again**, such as metadata enrichment and side panel.
- **Deploy — On Windows, an update offered to someone who leaves the computer moves to the next
  person.** When Tabularr runs as a service and several people are signed in, its tray icon offers
  Install Update to one of them. When that person switched to another account, locked the screen,
  signed out, or disconnected without answering, the offer stayed with them for up to 10 minutes,
  and the person at the screen was not asked. The icon now takes its offer back, and the icon of the
  person at the screen offers the update. The first person is offered it again if they come back
  before that. When somebody clicks Install Update in the last moments of the 10 minutes, the task
  waits for their answer to Windows' question, so it no longer says that nobody answered while the
  installer runs. Windows closes its own question after about two minutes, and the task then says
  that the person did not allow the installer, where it said that they answered No.
- **Diagnostics — A log no longer fills with the sound of a video.** At the Debug level, reading a
  video for its waveform or comparing its speech with a subtitle wrote the sound itself into the log
  as thousands of unreadable characters, and a task that reads an MKV file's tracks wrote mkvmerge's
  whole description of the file. The log now holds the command, how it ended, how many bytes it
  wrote, and what the program said about a problem.
- **Diagnostics — The text of a subtitle stays out of the logs and messages when reading it fails.**
  Tesseract, which reads the pictures of a PGS, VobSub, or DVB subtitle as text, prints that text,
  and a run that failed partway wrote what it had read so far into the log and the Events row.
- **Diagnostics — A script's message stays readable when it holds a control character or comes in
  UTF-16.** One such character in the output of a program that a script task or a script notification
  started made Tabularr take the whole output for data and leave it out of the log. The words are
  now kept, and output that really is data, such as a picture, stays out.
- **Diagnostics — A connection that is down no longer counts a second time as failed tasks.** While
  Sonarr, Plex, or another connection was unavailable, Settings → Status named it and also counted
  each scheduled run that could not reach it under failed tasks, where the count stayed after the
  connection was back. A run whose only problem is a connection that Status already names is no
  longer counted there. A run that met the outage first, up to about five minutes before Status
  names the connection, is taken off the count once Status names it. The run, its message, and its
  notifications are as before. Runs from before the update stay counted until you dismiss them.
- **Connections — A second connection that becomes unavailable sends an alert of its own.** A Health
  Alert was sent for the first connection only, so a notification named Sonarr, and nothing was sent
  when Plex went down too while Sonarr was still unavailable. Each connection that becomes
  unavailable is now sent once. Nothing is sent when one comes back.
- **Connections — Settings → Status says since when each connection has been unavailable.** The row
  reads "Lidarr has been unavailable since 9:14 PM, and Bazarr since 9:20 PM.", and its help says
  what fails until they are available again. A connection that answers and refuses its API key is
  unavailable too, so the row no longer says that it has not answered.
- **UI — Closing the video player no longer holds the server for up to half a second.** On Linux and
  macOS, Tabularr waited a fixed 200 ms after it asked FFmpeg to stop, and then deleted the converted
  parts of the video, 2 GB for a large film, before it answered. It now waits only until FFmpeg has
  ended and deletes the parts afterwards.
- **Connections — Jellyfin and Emby hear of a renamed file in a series whose season folder is a
  library of its own.** A Jellyfin or Emby library whose own folder lies inside a series' folder,
  such as a library over one season folder, kept Tabularr from sending either server the library
  scan of that series' folder, so a rename of the series' files reached neither server and Restore
  Watch History After Renames waited 30 minutes for them. Tabularr now sends the library scan of a
  series folder that holds another library's folder, which these servers read as that one series.
- **Connections — A change in a Jellyfin or Emby library's own folder no longer scans a library inside
  it.** When a run renamed a series folder directly in a library's own folder, Tabularr sent a library
  scan of the whole library to every library whose folder lies inside that folder too, such as a
  library over another series' season folder, which the run did not touch. It now sends that scan
  only to the libraries whose own folder it is, and a renamed series folder that holds another
  library's folder goes to the library that holds the series.
- **Deploy — On Windows, a start of Tabularr no longer waits up to 12 seconds on a network that
  drops requests.** Each start reads which root certificates Windows trusts, and when Windows' own
  lists of trusted and distrusted roots were out of date, that read waited for Windows to fetch new
  ones from Windows Update, up to 12 seconds on a network whose firewall drops the request. Tabularr
  now waits at most a second for that fetch, and Windows still judges every root as before.
- **Tasks — Embed Subtitles, Clean Embedded Subtitles, Trim Embedded Subtitles to Video Duration,
  and the conversions of embedded subtitles to SRT name why they left a subtitle.** Convert ASS
  Subtitles to SRT Tracks, Convert VTT Subtitles to SRT Tracks, Clean Embedded Subtitles, and Trim
  Embedded Subtitles to Video Duration named only the first reason when they left a video's tracks
  for different reasons, and Embed Subtitles said only that no file beside the video could be
  embedded. Each now names the reason when every track or file was left for the same one, such as a
  VobSub index with no .sub file beside it, and counts the reasons with a line for each when they
  differ. A run from an earlier version that Embed Subtitles blocked can still be retried with Retry
  Blocked.
- **Tasks — Run Again says it runs the task again.** Run Again on a failed or canceled run said
  "Retrying as task #33." and the new run's row said "Retry of #32", the words of Retry Failed and
  Retry Blocked. It now says "Running again as task #33.", and the row and the Task Monitor say
  "Run again from #32", while the run it started from says "Ran again as #33" on the Tasks page and
  in the Task Monitor. A run that retried some files keeps "Retry of", and the run it retried keeps
  "Retried as".
- **Tasks — A run whose files were blocked never reads as clean on the Events page.** A run whose
  every file was blocked, as when mkvmerge cannot run, said "0 files were checked; nothing was
  changed." It now says "nothing was checked, and 3 files were blocked.", and a run that checked
  some files and blocked others names both, for every task. A file that was read and then blocked
  no longer counts as checked.
- **API — A path or a file name that holds U+2061 or U+2062 is answered as it is stored.** The API
  and the notifications took these two characters out of every text they sent, a path included, so
  a script that sent such a path back named another file. Paths, file names, folder names, and
  titles now keep every character, and the sentences Tabularr wrote are still plain words.
- **Tasks — A moved or renamed file keeps its MediaInfo in place of having it read again.** Move
  Files, Rename Files, and every other task that moves a file read the whole MediaInfo of each file
  again at its new path, though the bytes are the same. In a move of short test videos within one
  disk of a test server, that read and what followed it took two thirds of the time of each file, so
  the run now takes about a third of the time. A move to another disk saves the same read, but there
  the copy takes most of the time when the videos are large. A file whose size, time, or extension is not what Tabularr holds
  is read as before, and so is a file whose last read timed out when it moves to another folder.
- **Tasks — A move of a whole library starts in seconds, and runs on every install.** Before a run
  that changes files starts, Tabularr asks whether another run holds one of them. It asked once for
  each file, so a move of 50,273 files took over two minutes to start, and its worker then stopped
  with an error about memory, because the list of files did not fit in the memory a worker starts
  with. Tabularr now asks once for all of the files, a worker takes its full memory limit before it
  reads the list, and Move Files finds the files of each moved folder in one reading of the list,
  which took about a minute before the first file and again after the last one.
  Schedules and the folder watcher go on during such a run, where they stopped because the list
  filled the memory of the process that runs them.
- **Tasks — A large Move Files, Copy Files, Import Files, or Upload Files run checks each new name
  against its own folder alone.** Each file's new name was checked against every destination of
  the run, so each file of a move of thousands of files took longer than a file of a small move,
  from the first file on. Each run now groups its destinations by folder once, and every file is
  given the same name as before.
- **UI — A message, a note, or a description draws each name in it as a name.** An error, a
  warning, a note, a run's reason for a file, and a setting's description showed the names in them,
  such as a task or a setting, as plain words on 135 pages, dialogs, and panels, while the rest of
  Tabularr draws a name in semibold on one line. They now draw each name as every other text does,
  and a tooltip still reads the names as plain words.
- **Tasks — A finished run's sentence on the Events page names the files it skipped.** Fix Subtitle
  Files over an SRT file and an ASS file said "'Fix Subtitle Files' finished: 1 file was checked;
  nothing was changed." while its run line said 1 skipped. It now says "1 file was checked, and 1
  file was skipped; nothing was changed.", and every file task names its skipped files beside its
  changes, failures, blocked files, or a dry run's count, as its run line does.
- **Diagnostics — Every log file and the command line write plain words.** A log line written while
  Tabularr starts, and the output of a task run from the command line, carried the two invisible
  characters that mark a name in the app, which a search of the file then missed.
- **UI — Run Task names a missing model beside a tool that cannot run.** The tile of Add SRT Tracks
  from Image-Based Subtitles, or of another task that reads pictures, with Tesseract's path wrong
  and its English model removed named only the path, so the model's line showed only after the path
  was set. The tile names both, so one visit to Media Tools mends them.
- **Tasks — A run that moves or renames many files stays as fast at its last file as at its
  first.** Move Files and the rename tasks write down each file they move for Undo Rename, and
  every file added to that list wrote the whole list again, so in a run of 6,000 files each file
  took about 45 percent longer at the end than at the start, and a larger run slowed more. Each
  move is now written down on its own, and Undo Rename reads the moves of runs made before the
  update as it did.
- **Tasks — A file a task settles on its own keeps its result on its own row.** In a run of more
  than one batch, the series file of Write NFO Files, `tvshow.nfo`, could have its result written
  on the row of a video of the batch before, so its own row said it was skipped with no reason and
  the video's row showed what the series file got. A run in batches of a folder, which only
  `--batch-mode` on the command line sets, did it most often. Each such file's result now lands on
  its own row in every batch mode.
- **Tasks — A run on a folder typed in another case finds its files on a Linux disk that ignores
  case.** An ext4 folder with the casefold attribute, a CIFS share, and an NTFS disk mounted on
  Linux find a folder in any case, but a run that named such a folder in another case than the disk
  holds read the library under the spelling it was given and found none of the files the library
  stores, and a run that walked the folder listed each of its files as a new file of the library.
  Such a folder now takes the spelling its parent folder lists, when the parent lists no folder of
  the exact spelling and exactly one that differs only in case.
- **Deploy — On Windows, the Tabularr tray icon comes back after an update.** Setup closes the tray
  icon of every person signed in to Windows before it installs, and after an update that the Windows
  service on Local System ran itself, or a silent install by a management tool, no icon came back
  until each person signed in again, nor did the icons of the other people signed in after any
  update. Setup now starts each icon it closed again in its person's session, where that person kept
  the icon.
- **Deploy — On Windows, Tabularr installed In My Windows Account opens its first page without a long
  wait.** Windows Setup starts no Tabularr Server for that choice, so the first time a person opened
  Tabularr after Setup, Microsoft Defender read every new file while the person waited, about a
  minute on a computer with two cores. Setup now starts the Server once while its own progress
  shows, opens the first page, and stops the Server again.
- **Library — A library scan that changes no title still makes the title merges Tabularr owes.** When
  a source's data for a title goes, such as after Clear Connection Data, the title waits for a merge
  of what its other sources say. A scan that changed no title and read no NFO files left that merge
  waiting, so the title kept the value of the source that was gone until a later scan changed a
  title. Every library scan now makes the merges that wait.
- **Connections — A Plex library over one season folder of a series no longer stops the library
  scans of the series' other libraries.** A rename in a series whose season folder is the folder of
  a library of its own asked no library for a library scan of the series' folder, so every library
  showed the old file names until Plex scanned on its own, and Restore Watch History After Renames
  waited three times 30 minutes. Each library is now sent the library scan of the series' folder,
  and the library over the season folder a library scan of its own folder.
- **Connections — Tabularr waits as long as each Jellyfin and Emby server before it reads it again
  after a library scan request.** Tabularr reads the server's Library Monitor Delay, and the first
  read of a file the server has not listed, and Restore Watch History After Renames, wait past it,
  so a server set to wait longer than a minute no longer starts its wait over at Tabularr's read.
- **Connections — Restore Watch History After Renames puts each mark back on its own episode after
  an update from 0.2.0.** A save that 0.2.0 made did not say which library each mark came from, so
  where two Plex libraries showed a series in two episode orders, one episode could get the marks of
  another, as Bushwhacked got the two plays of The Train Job. The library of each saved episode is
  now read from Plex first, and a mark of an episode that Plex gave a new item in the rename, as
  Jaynestown's play, goes to that item rather than being left out.
- **Connections — Restore Watch History After Renames puts marks back on Jellyfin and Emby after a
  series folder is renamed.** Jellyfin and Emby take a renamed series folder as a new series, so
  the put-back looked for the files in the series that was gone and gave up after 30 minutes. It
  now also reads the series each server holds at the new folder.
- **Connections — Restore Watch History After Renames says it asks for a library scan only when it
  asked.** The line "Asking Plex for a library scan of the renamed series again." was written also
  when no request went out, as for a folder Plex is not asked about.
- **Deploy — `bin/install-tool.php` downloads FFmpeg, MediaInfo, and MKVToolNix only on Windows.** On
  Linux it fetched the Windows download, and it now says to install them with the system's own
  packages, as it does for Tesseract.
- **Tasks — Add SRT Tracks from Image-Based Subtitles names a missing Tesseract model.** Its tile in
  Run Task now says when Tesseract's English model is not installed and where to install it, and a
  run whose every video waits for a model stops before its first video with one sentence, as Add SRT
  Files from Image-Based Subtitles does, where the run opened each video only to skip it.
- **Tasks — A missing tool's step stands right after that tool.** Where the tile in Run Task, or a
  run that stops before its first file, names a missing tool and a missing model, each step follows
  the tool or the model it mends, so "Set its location" no longer stands after the model's sentence.
- **API — A webhook and the API carry plain words.** A notification sent to a webhook, a
  chat, or a script, and an answer of the API, no longer carry the two invisible characters that
  mark a name, such as the button Install in a run's sentence about a missing model, and a toast
  shows a name as its words alone.
- **Tasks — A staged output on a drive that does not answer reads Drive not answering.** Staged
  Files showed a red Missing for the output of a run whose drive gave no answer, such as a network
  share that is asleep, as if the file were gone, and offered no way to tell. It now reads Drive not
  answering, without the play button, until the drive answers.
- **Tasks — Image-based in place of picture in the last texts.** The description of Set Languages of
  Undetermined Subtitle Tracks and the manual pages of that task and of Convert to MP4 say
  image-based, as every other text does.
- **Library — A file a task rewrote keeps the File Added date it was first added on.** A file that
  Edit Tracks, Embed Subtitles, a conversion, a rename, or a move replaced with a new version took
  the new version's modified time as its File Added date when no media server dates it, so the
  Recently Added files and the Files view of the Added chart listed it as new. It now reads the
  oldest modified time of the versions that came one after another up to it.
- **Library — A lyrics file goes with its song.** A lyrics file of an album, such as `01 - Tide.lrc`
  beside `01 - Tide.flac` or in a `Subs` folder below it, now goes on its song's line, as a subtitle
  goes on its video's, so the song's History lists it. The update gives the lyrics
  files a library already holds their songs, where the file names match in letter case, and the
  next library scan of an album gives the rest.
- **UI — A dialog opened from a menu gives the focus back to the menu's button.** Closing a dialog
  that a row of a menu opened, such as an entry of the Task Monitor's Files menu, put the focus on
  the dialog under it or the first control of the area, because the menu had closed. The focus now
  goes to the button that opens the menu.
- **Processing — Fix Subtitle Files writes a WebVTT file back as WebVTT.** With `vtt` added to
  Required Extensions, a fixed WebVTT file was written as SRT text under its `.vtt` name, with no
  WEBVTT header and commas in its times, which a player that reads WebVTT refuses, and a cue
  identifier or a NOTE ended up in the text of the cue before it. The file now keeps its header,
  its STYLE, REGION, and NOTE blocks, its times with a dot, and the identifier and the settings of
  each cue the fix kept.
- **Processing — Fix Subtitle Files names the formats it works on when it leaves a file.** A file
  that is neither SRT nor WebVTT, such as an ASS file added to Required Extensions, failed with "The
  fix would leave an empty subtitle". It is now left with "Fix Subtitle Files works on SRT and
  WebVTT files, so the ASS file was left as it is. Convert Subtitle Files makes an SRT file of it",
  and counted as skipped with no Retry button, because running the task again leaves it the same.
  Edit Subtitles and the API name the same formats for such a file, "Fix Subtitle Files works on
  SRT and WebVTT files.", where they said "SRT and VTT files".
- **Processing — A subtitle task no longer drops a track of an MKV that mkvmerge cannot read.** A
  task that changes or adds a subtitle track inside an MKV wrote the video again without any track
  mkvmerge cannot read, such as a DVB subtitle track that ffmpeg wrote, because mkvmerge leaves such
  a track out of its list and says so only in a warning. Tabularr now counts the video's tracks with
  ffprobe as well, and writes a video that holds such a track with ffmpeg, then compares every track
  with its order, flags, language, and title, and every attachment, chapter, and tag with the video's
  before the new file takes its place. A video that would lose any of them is left as it is, with a
  result that names what it would lose.
- **UI — The New Subtitles page shows the Alerts counts and the other rows of a checked video as
  they are now.** The counts in the Alerts menu were read once with the list, so after a subtitle
  arrived or a row was checked they stayed as they were until a reload, such as Audio Not Checked
  at 1 after the check had run. The menu now counts again each time it opens. When a check against
  the audio ends, the page also draws every other row of that video again, because a track the
  check found in sync is the others' reference, so a row of the same video that now says Timing
  unclear says it without a reload.
- **UI — The strip of Edit Subtitles shows what the check against the audio found as soon as it
  ends.** With Edit Subtitles open from New Subtitles, the strip above the steps kept saying Audio
  not checked after the check of its subtitle had ended, until the dialog moved to another subtitle,
  while the row behind it already showed the result. The strip is now drawn again when the check
  of its subtitle, or of another subtitle its Review opened, ends.
- **UI — The waveform takes every press of a held arrow key, and draws at its full width after a
  change.** Shift, Ctrl, or Ctrl and Shift with an arrow key pressed quickly moved a cue only once,
  and after some changes the strip drew its ruler and boxes squeezed into its left edge until it
  was zoomed.
- **UI — Edit Subtitles reads an SRT file that waits in Staged Files in a Custom Folder.**
  While Working File Location is Custom Folder, Edit Cues in Staged Files said the waiting file was
  a link to a file outside every library, and showed no cues, and Save said the file was not in the
  library. The Edit step, the player, and Download now read it there, and Save writes it where it
  waits.
- **UI — Another subtitle in a step of Edit Subtitles opens at its first cue.** A click on another
  subtitle in the list on the left showed its cues scrolled as far as those of the subtitle before. Each
  subtitle now keeps its own place, so you find the first one where you left it.
- **UI — The Column, Filter, and Style Preset Builders keep their name and description inside the
  window.** In a window 960 pixels wide or narrower, the end of the Description field was cut off at the
  edge of the panel. It now gets narrower with the window and then takes a line of its own.

- **UI — Edit Cues says that a cue ends before it starts.** The Duration of such a cue said it
  showed for less than 0.833 seconds.

- **Tasks — Staged Files counts a file a task adds beside its original as added.** A row of Add SRT
  Files from Image-Based Subtitles read like 3.58 GB to 69.35 KB, 0%, and the page's Originals and
  Change counted every video as replaced, although Accept adds the SRT file beside its video and the
  video stays. Such a row now shows the size it adds, such as +69.35 KB Added, with no share or bar.
  Originals, Outputs, and Change at the top count only the rows that replace a file, Added counts
  the new files apart, the sorts by size and by share count only what Accept replaces, and the page
  and the Accept button say that a new file is put beside its original.
- **Deploy — After an install or an update on Windows, the first page opens without the wait.**
  Microsoft Defender reads each new program file the first time it is opened, which made the first
  page after an install or an update take about 15 seconds on a computer with two cores. Setup now
  opens that page itself before it finishes, for up to 90 seconds, so Defender reads the files then.
- **Deploy — The install log of a Windows service no longer says the server did not stay up when
  it is still starting.** Setup gave each request to the new server 5 seconds and stopped asking
  after 30, which a first start on a computer with two cores did not meet, so the log pointed at
  the server's error output although the server was running. Setup now waits up to 90 seconds.
- **Deploy — Install Update does not install while a task that started during the download runs.**
  It reads the running tasks again before Setup starts on Windows and before the package manager
  runs on Linux, and stops the update when one is running.
- **Deploy — A step of an update that is tried again keeps its number.** The Updating the
  Database page and the page of an update that stopped give a step the number its first try gave
  it, such as Step 34 of 37, where a later try counted only the steps left.
- **Deploy — The install report of a Linux package names Tesseract when it is missing.** Its
  command for the missing media tools now installs Tesseract too, as the install guides say, and on
  Rocky Linux, AlmaLinux, and RHEL it takes Tesseract from the system's own repositories.
- **Deploy — A build newer than every release is no longer called the newest release.** Check for
  Updates and the Updates card say that the running build is newer than the newest release on its
  channel, and name that release.
- **UI — The rows of a tab under the title band no longer cover the path bar.** While the sheet
  under the band opened, and for as long as a browser left a tab in the background undrawn, a tab's
  rows reached past the media panel and drew over the path bar and the files under it. They now
  scroll inside the sheet at every window size.
- **Connections — Restore Watch History After Renames puts the marks back where two libraries
  show a series in two episode orders.** Two Plex libraries over one folder that number a series in
  two orders, such as the aired order and the DVD order, show a renamed file as a different episode
  in each for good. The task waited 30 minutes in each of its three tries, put no mark back, and
  asked you to refresh the series, which changes nothing. It now sends the series one library scan,
  and when both libraries still disagree it puts each mark back on the episode it belongs to in
  every library that shows that episode, and its closing line names the libraries and says how many
  marks each one got back. No metadata refresh is sent.
- **Connections — Restore Watch History After Renames waits for every library to read the
  rename.** Where a second library over the same folder was still busy with its library scan, the
  task put the marks back through the library that had read the rename first, before anything could
  tell whether the other library shows the series in another episode order, and so could give an
  episode the marks of the file that held its number before. It now waits until no library lists a
  file under the name it left, and sends one more library scan of the series' folder where a library
  still does.
- **Connections — Restore Watch History After Renames puts back by episode a series that two
  libraries showed in two episode orders when its history was saved.** When a rename brought both
  libraries to one order, the task put the marks back file by file, and gave an episode the plays
  of another, such as Bushwhacked the two plays of The Train Job on Plex. It now goes by each
  episode's own key there. A history saved by an earlier version goes by the item each mark was
  read from, and a mark whose item shows another episode now is counted as not found rather than
  put on that episode.
- **Connections — Restore Watch History After Renames runs again after Tabularr stopped while it
  ran.** A run cut off by an update or a restart was taken for a cancel, so the task did not run
  again and the marks the rename had moved stayed where it left them. Only a cancel a person asked
  for ends it now.
- **Connections — A library scan that finds a title's folder gone asks Plex to scan that folder.**
  When the scan also had another reason to read the title again, as when Read Missing MediaInfo
  read its files after the scan that found them, Plex was sent nothing for it and kept listing the
  title. Plex is now sent a library scan of the folder that is gone, as for any other title whose
  files the scan finds gone.
- **Tasks — The Find Mixed and Find Abnormal Episode tasks compare each file with its own season
  in every batch mode.** A run of a Find Mixed task in batches of a title or of every file, which
  only `--batch-mode` on the command line sets, compared each file with the files of other
  seasons, and in batches of every file it listed every value of the library in each file's
  result. The three Find Abnormal Episode tasks did the same, and in batches of a folder or of one
  file they compared a file with the other files of its folder or with none. These tasks now work
  one season at a time whatever batch mode is asked, and their task log says so.
- **UI — The Status column of Edit Subtitles shows every chip whole.** The column takes the width of
  its widest chips, such as Waiting in Staged Files, where it cut a chip at its left, and two chips
  of one subtitle stack within the column.
- **Library — A library scan started from the command line tells the media servers what it found.**
  `bin/library-scan.php` sends Plex, Jellyfin, and Emby a library scan of each folder it found
  changed, by the rules the Library Scan task follows, for files added and files gone alike, where
  it sent none before. No metadata refresh is sent.
- **Connections — Tabularr keeps knowing that a server holds a title whose files are gone.** A
  read of Plex, Jellyfin, or Emby, such as the ones Scan & Update and Get Latest from Plex make, kept
  the row of a movie, series, or album only through a file Tabularr still tracks, so once the title's
  files were gone its row went while the server still listed it, and the library scan Tabularr sent
  that server next could name the whole library where it could have named the title's folder. The row
  now stays until the server no longer lists the title. No metadata refresh is sent.
- **Tasks — A title run that deferred every file counts the files.** A season or title run in which
  nothing changed and every title was deferred reads "Nothing was processed: 5 files were deferred
  because they are recently modified." for two titles that deferred five files, where it read "2
  files were deferred".
- **Deploy — Each step of an update names only the memory it used itself.** The update log gives
  each step's peak heap beside the memory limit and warns about a step that passed half of it. A
  step after a large one reported the large step's figure, because PHP keeps the memory it was given
  after a step, so every later step could warn under its own name. Each step now reports the most
  memory the update's values held while it ran.

- **Backup — A failed restore on the recovery page says to choose a backup.** After a restore from
  the page of a database that does not open fails, the page says to choose a backup and then Restore
  Backup, rather than to press Restore Backup again, which for a damaged backup fails the same way.

- **Deploy — The command that reads the recovery code works in a folder whose name has a curly
  apostrophe.** On Windows, the command the restore pages give for reading the recovery code, and
  the start of the task worker, failed for a data folder whose path holds a curly quotation mark,
  such as `Pat’s`, because PowerShell reads it as the end of the path.

- **Settings — An open tab no longer keeps the web workers from Release Idle Memory.** A page that
  refreshes itself, such as the task activity during a running task or the library figures' timer,
  and the pictures a page loads no longer count as use, so the web workers restart and give their memory back once nobody has
  opened a page, clicked, or typed for the idle time, even with tabs left open. Each release that
  gives memory back writes its "Idle release" line to the log at the info level, where it was at
  the debug level before.
- **Settings — A video or audio playing in Tabularr, and typing in a dialog, keep the web workers'
  memory.** Release Idle Memory no longer restarts the web workers while a video or audio plays in
  Tabularr's player, or while you type into a dialog, dictate, or do anything else in a page that
  sends nothing to Tabularr for a while, which the restart then made slower to answer. A video
  paused and left in a tab no longer keeps the web workers from their release.
- **Settings — The "Idle release" line in the log says how much memory the release gave back.** It
  gives the web server's memory before the release and once the web workers that restart answer
  again, and says the memory could not be read when they are not back within a minute. Before, it
  added up one reading of the whole web server once for each worker, so four workers that gave back
  82 MB read as 251.80 MB. On Windows, the line finds the web server when the data folder's path is
  written in other capital letters than the ones Tabularr was started with, letters with accents
  included.
- **Library — A new folder on a watched Windows share is scanned once.** A title folder made with
  its file, or a season folder that took a new episode, on a share that Watch for Changes watches
  from Windows started a second Library Scan of the same folder about 16 seconds after the first,
  which found nothing new. Windows reports the folder as changed when the first scan opens it, and
  Tabularr now knows that change is the folder's own and leaves it.
- **Library — A library scan that finds a file gone tells the media servers.** Plex, Jellyfin, and
  Emby are sent the same library scan of the title's folder a scan sends for a file it finds added,
  once per title per run, so a deleted episode or movie no longer stays listed in the server until
  its own scheduled scan. A file directly in a library's own folder is one library scan of that
  folder, and past 25 titles in a run nothing is sent, as for files added. No metadata refresh is
  sent.
- **Tasks — A title run that changed a title and deferred a file says both.** A Delete Title run
  that moved the video to the trash and deferred an NFO file modified a moment before reads "1 title
  changed; 1 file deferred because it is recently modified." rather than "Nothing was processed",
  and so does every season or title run whose titles changed some files before others were
  deferred. The run's row on the Tasks page counts such a title as changed beside the deferred
  one, rather than "Nothing checked".

- **Library — The library band says a library is not counted yet before its first count.** Until
  Update Library Statistics first counts a library, its Recently Added shelf says "Not counted yet"
  rather than "Nothing in the last 30 days", which stated the result of a count that had not run.
  The History section of its drawer says "Not counted yet" too, rather than saying nothing in the
  library carries an added date.
- **Library — A click in the Media Table no longer waits behind the path bar.** The path bar asked
  the server twice for each click whether each folder it shows holds a subfolder, and the server
  asked the disk about every entry of a library folder before it answered, which took almost five
  seconds for a large library on a network share and held both web workers, so the title's detail
  waited. The path bar now asks once per click, keeps each answer while the page is open, and asks
  again about the folder a person opens, and the server stops at the first few entries that hold a
  folder.
- **Tasks — The Task Dashboard shows the leading failure reason of a run by what the run stored.**
  A run keeps whether its message is the sentence that counts its failures, so the dashboard shows
  the run's leading failure reason in place of that sentence without matching its words, and a
  sentence reworded later keeps its runs' reasons. A run stored before the update shows the same
  reason as before.
- **Tasks — The progress card of a queued task says Queued.** The Monitor window of a queued run
  names what it waits for above, such as "Waiting for Library Scan #6000 to finish.", and its
  progress card no longer adds "Waiting for an available worker." whatever it waits for.
- **Library — Title History names a language and a country.** A metadata choice reads as "Provider
  language set to Chinese (Taiwan). Certification country set to South Korea.", as the pickers
  name them, rather than by the codes zh-TW and KR.
- **Library — Split Apart and Merge Again warn when the title cannot be read again.** When the
  merge or the split is made and the Scan & Update that reads the title again cannot be queued,
  the dialog says both in the warning tone rather than as a success.
- **Processing — A subtitle file named with pob or enm keeps its language.** A file such as
  `Movie.pob.srt` reads as Portuguese (Brazil) and one such as `Movie.enm.srt` as Middle English,
  as a track tagged with either code does, so a task that names such a file writes `pt-BR` and
  `enm` rather than `pt` and no language.
- **Processing — Extract Subtitles cleans SRT and ASS files and places a WebVTT file as extracted.**
  With Clean Extracted Subtitles on, a WebVTT track went to the cleaner, which writes SRT and ASS
  only, so it was refused and logged for every such track.
- **Settings — Release Cached Memory reaches the background runner every time.** A press in the same
  second as the runner's answer to the one before only released the web worker.
- **Tasks — A script task's SubtitleFiles lists every subtitle file beside a video.** SAMI, TTML, DFXP, and SBV
  files are listed too, as Tabularr lists them and moves them with their video.
- **Docs — Several pages of the manual and the guides, and two texts in Run Task, say what Tabularr
  does now.** The Mac app's guide no longer asks you to restart the server after you install the
  media tools, because Tabularr finds them by itself. The guide to libraries on network storage says
  how a Windows service on the Network Service account installs an update, the Tasks page of the
  manual names every task whose new files always wait in Staged Files, the Task Dashboard page names
  every task with Undo Move, and the Arch Linux guide says what to answer when pacman asks for a
  language of Tesseract. Set Languages of Undetermined Audio Tracks says that it works on MOV files,
  and Clean Extracted Subtitles that it cleans SSA subtitles.
- **Docs — The texts about a media server's requests say which request it gets.** Look for New
  Orders, Set Episode Order in Media Servers, Write NFO Files, and Lock and Unlock Titles and
  Summaries in Media Servers say metadata refresh or library scan where they said refresh, in
  Tabularr, the manual, and the guides, and the lines Look for New Orders writes after a run are
  the ones its manual page quotes. The Debian and Ubuntu guide names bzip2 and Tesseract with the
  other media tools, and the Add Titles Back to Media Manager page finds Dry Run in the footer of
  Run Task.
- **Docs — A task's page names a 0 default as Run Task does.** The options table of a task page
  gives a default of 0 by the option's own name for it, such as No Limit for Read Speed Limit and
  Every Run for Check Again After, rather than "0 MB/s" and "0 days".
- **Tasks — A copy kept in the trash needs the room its kind of file needs.** The copy of a
  subtitle, a text file, or an image needs only its own size, as the changed subtitle does, so
  Remove ASS Tags from SRT Files changes a 2.8 MB subtitle on a disk with 8 MB free. The copy of a
  video, an audio file, or a disc image keeps the 256 MB margin, as a video output does.
- **Tasks — A copy refused for room leaves no empty folder in the trash.** Every copy kept in the
  trash asks for its room before its folder in the trash is made, so Check Actual Subtitle
  Language no longer leaves an empty `CheckSubtitleLanguages` folder for a title whose copy was
  refused.
- **Tasks — Delete Title leaves an NFO file it deferred where it is.** When the run defers an NFO
  file that may still be open for writing, the title's NFO files that go to the trash leave that
  file for Retry Deferred, so the title waits for it rather than being offered Retry Deferred with
  the file already in the trash.
- **Tasks — Stopping a run names what it removed.** The line reads, for example, "Removed 1 output
  file and 1 folder of pictures the canceled task run #28 left unfinished." in place of counting a
  folder of the pictures Tesseract reads as an output file.
- **Tasks — Staged Files names the ASS tags Remove ASS Tags from SRT Files translated.** The
  output's row reads "2 ASS tags translated to SRT formatting" in place of "2 translated to srt",
  and counts every tag, so an italic line's opening and closing tags are two.
- **UI — The library band has the band options button.** It sits to the left of Explore
  Library on the full band and on the slim line, and shows Full, Slim, and Pin Open Across
  Selections, so a slim band can be made full again without opening a title first.
- **API — Import Files makes a destination folder inside a library that does not exist yet.** A
  script that imports a new series names a folder that is not made yet, and the import makes it. A
  destination outside every library is still refused, with "The destination folder is outside
  every library".
- **Processing — French text read from pictures writes Il where Tesseract read two bars.** No line
  of 400,000 typed French subtitle lines holds a bar, so two bars standing alone as a word are
  written Il.
- **Processing — English text read from pictures keeps the note that opens a lyric line.** A J that
  starts an English line before a word is written as the note again whether or not the line ends
  with one, because Tesseract misreads or drops the closing note of real lyric lines, and so is a
  note before an I that Tesseract read as | or 1. Other
  languages still need the closing note, because their lines start with J as a word.
- **MediaInfo — An Opus track that opusenc encoded with no mode named has the Bit Rate Mode VBR.**
  opusenc encodes with a variable bitrate unless it is told otherwise, so a track whose encoder
  options are opusenc's, such as `--bitrate 192`, shows VBR, and a track whose options name a mode
  keeps it. Tracks already read are worked out again in the background, without reading the files
  again.
- **Connections — Plex adds and takes away a file that lies directly in a library's own folder.** A
  library scan that finds such a file asks Plex for a library scan of the folder that holds it,
  because Plex reaches nothing through a library scan whose path names the file. A task that
  changes such a file asks Plex for one library scan of the library's own folder at the end of the
  run, which walks less than a library scan of the whole library where the library has several
  folders.
- **Library — Turning Monitoring on or off in Setup and importing settings keep a library another
  page adds at the same moment.** Each saves every library, and a library added on the Settings →
  Libraries page in another tab while it ran could be left out of that save and deleted. Both now
  wait for an edit of the libraries on another page to finish, as two edits on the Libraries page
  already did.
- **Connections — A library scan reaches a series that another program moved episodes into through
  its own folder.** When a library scan finds files that another program moved into a title folder
  that already held files, Jellyfin and Emby get a library scan of that title folder, as after a
  task's own move, instead of a library scan of the whole library. A task that changes a file in
  its own folder, such as Convert Dolby Vision Profile 7 to 8.1, sends Jellyfin and Emby that title
  folder even when Tabularr has not yet read that the server holds the title, and Jellyfin still
  reads a movie's folder through its whole library.
- **Tasks — A split part that starts far from its cut says so.** When no keyframe lies within 15
  seconds of a cut, the row of Split Multi-Episode Files says how far after the cut the part
  starts and why, such as "Part 2 starts 24 seconds after its cut, on the first keyframe after it,
  because no keyframe lies within 15 seconds of the cut."
- **Tasks — The pictures that Tesseract reads have room in the temp folder, and Stop deletes them.**
  Add SRT Files from Image-Based Subtitles and Set Languages of Undetermined Subtitle Tracks check
  the temp folder's free space for the pictures of the cues before Tesseract reads them, and say how
  much the pictures need when the disk is too full, where the read failed partway. Stop deletes the
  pictures at once, where they stayed until Clean Up Tabularr Data found them a day later.
- **Tasks — Every copy a task writes checks the free space first.** Copy Files, Import Files, Move
  Files to another drive, and Upload Subtitles check the disk they write to before they copy, and
  Copy Files and Move Files count the subtitles and NFO files that go with the video. The copies
  kept in the trash by Check Actual Subtitle Language, Fix Audio Sync Delay, the subtitle
  conversions, and the NFO writer check the trash disk too, and a copy that is only kept for you to
  read is left out when the disk is full while the task goes on. A refusal names the video whose
  track was copied, and says "1.62 MB free, less than the 1.79 MB" where both figures read 2 MB.
- **Tasks — A refused copy of an image-based subtitle track is logged once.** "Could not extract the
  image-based subtitles" appears once on the Events page and in the log, where it appeared twice.
- **Library — A scan pairs a subtitle with its video in other letters on a drive that ignores
  case.** On NTFS, on an ext4 folder that ignores case, and on other drives that ignore case, a scan
  gives `GOEDAM - S01E02.en.srt` to the video `Goedam - S01E02.mkv` that Sonarr placed, as the
  tasks that rename, move, and trash a video take the subtitle along. A drive that tells case apart
  keeps the two names apart.
- **Tasks — An NFO file that went to the trash with its video says where it went.** In Move to
  Trash and Delete Title, the file button of the NFO file's row says that the file went to the trash
  with the video and that Restore Original on the video's row brings both back. Move to Trash
  claims the NFO file with its video, so no other run changes it while it moves, and the warning
  that it changed without a claim is gone from the Events page.
- **Tasks — An Accept that the trash refuses says so, and the advice fits the trash folder.** When
  the trash folder cannot take the original an Accept moves there, the run says "The trash could
  not take a file that Accept moves there." For a trash folder on a read-only drive the advice is to
  make the drive writable or choose another trash folder on Settings → Trash, and a folder whose
  owner or permissions refuse keeps advice of its own kind.

- **Processing — A subtitle read from pictures has fewer wrong cues.** Add SRT Files from
  Image-Based Subtitles writes the star a French broadcaster sets before a line to show who speaks
  as the star, where Tesseract read an x before a capital, a small letter, or a dash, and keeps a
  cue that shows only dots as "...". The name Ian is no longer written lan in English, while LAN
  stays. In every language but English, a J at the start of a line becomes a music note only when
  the line also ends with one, so a French, Italian, or Portuguese line that starts with a J word
  stays as it is, and the repair of a dash read in a DVB track's word is made only in the languages
  whose subtitles write a hyphen for dialogue, so Russian and Greek keep their dashes. On a public
  French recording, 37 of 43 cues are now right, where 16 were.
- **Tasks — A subtitle written over its original checks the free space first.** Fix Subtitle Files,
  Edit Subtitle Files, and every other task that writes a changed subtitle in place, or keeps a copy
  of the original in the trash, checks the disk first, as an output written beside its file
  does, and says how much space it needs when the disk is too full, instead of failing partway.
- **Tasks — The copy of an image-based subtitle track has room in the temp folder.** Add SRT Files
  from Image-Based Subtitles and Set Languages of Undetermined Subtitle Tracks check the temp
  folder's free space before they copy a VobSub or DVB track there, and Stop deletes the copy at
  once, where it stayed until Clean Up Tabularr Data found it a day later.
- **Settings — An install that fails on a certificate says so.** A tool or a language model on the
  Media Tools page whose download server's certificate could not be checked says that, and asks
  for the computer's list of certificate authorities to be updated, where it said only that the
  download failed.
- **Tasks — Move Files and Import Files leave no empty folder behind for a file they put off.** When
  a file waits because it changed moments ago or another program has it open, the folder made for it
  is removed again, so the next file that goes there makes the folder, and Undo removes it.
- **Connections — Jellyfin and Emby get a library scan of the title folder, not of the whole
  library, when Tabularr removes a folder inside a title folder or moves files into a title folder
  they already list.** When an Undo removes a season folder that its run made, or puts episodes back
  in a series folder that holds other episodes, a server that lists the series gets a library scan of
  the series folder, where it got a library scan of the whole library before.
- **Tasks — An NFO file that goes to the trash with its video says so on its row.** In Move to
  Trash, an NFO file of the run that waits for its video reads "Moved to the trash with" and the
  video's file name, and a dry run reads "Would move to the trash with" it, as Delete Title's rows
  now read too, whichever of the two the run reaches first.
- **Diagnostics — A row about a file that could not be moved, copied, or written says what the drive
  did.** Such a row gives the reason in plain words, such as "The trash folder /srv/trash2 is
  read-only.", in place of the transfer engine's step names and the system call's message, which
  stay in the log file, and no row tells you to look at the Events page, where you already are.
- **UI — An album's crumb in the path bar names its folder only beside an album of the same
  artist.** Two albums of one name and year by different artists show their album names, because the
  artist's crumb before them already tells them apart, and only another album of the same artist with
  that name and year makes the crumb show the folder's name.
- **Library — The Title History says since when Tabularr keeps it.** A title found before the update
  that added the history no longer shows a folder as its first folder, and while nothing has changed
  since, it says "Tabularr keeps a title's history since" that day, "and nothing has changed since
  then."
- **Library — A subtitle or NFO file named in other letters than its video follows the video on a
  drive that ignores letter case.** On Windows, on macOS, and on a Linux folder that ignores letter
  case, `MOVIE.en.srt` and `movie.nfo` go with `Movie.mkv` in every rename and move task, Move to Trash,
  Delete Title, and Restore File Version, and a rename that changes only their letter case goes
  through a temporary name. On a drive that tells letter case apart they stay other files.

- **Tasks — A track's format reads the same on every page.** Staged Files, its Choose New Tracks and
  Keep Tracks dialogs, the Changes panel, a skip that names the main track's format, and the run's
  log name a format as the media table and the task monitor do, such as TrueHD where MediaInfo says
  MLP FBA, while the setting that turns those names on is on.
- **Tasks — A run's Started line on the Events page says what it was started on.** It names a library, a title
  folder, a folder, or a file with its count, as "Started 'Find Low Bitrate for Resolution' on 1
  library.", where it called every target of a task a file. A command-line run on files names the
  files.

- **Tasks — A run records the NFO files it moves to the trash with a video as it ends.** When Move
  to Trash or Delete Title moved a video together with its NFO files, the run left the NFO files for
  Record Trash Moves, and the Tasks page then said the run "ended before it recorded" them, although
  it ended normally. The run now records them itself, so no
  such notice follows, and Trash and Restore File Version list them and put them back with the video.
- **Tasks — A task started from the command line moves its counts on the Tasks page as it runs.** Its
  Active Now card and its task monitor stayed at the counts the page was drawn with until the page
  was drawn again, because the run's progress did not carry its counts. They now move with each file,
  as a task started from the Tasks page does.
- **Library — The Title History row of a title that a purge splits apart names the purge's run.** When
  a confirmed purge deleted a title that another title was merged into, the row that tells of the
  split on the title that stays named no run. It now names the run, with View Log, as the purge's
  other rows do.
- **Processing — A part Split Multi-Episode Files cuts starts on the keyframe nearest the cut.**
  The task asked FFmpeg to cut at the whole second before each cut it found, and a stream copy
  starts a part on the first keyframe after that, which in a release with a keyframe every few
  seconds started the part up to ten seconds into the next episode. It now reads the keyframes near
  each cut and starts the part on the one nearest the cut, before or after it, up to 15 seconds
  away, and otherwise on the first keyframe after the cut. Every keyframe of an HEVC video counts,
  and the times count from the start of the video, so a TV recording whose clock starts hours from
  zero has its keyframes read too. A cut you set with Adjust Cuts is sent as you set it, and in
  Choose Where to Cut and Adjust Cuts the arrow keys move a cut by one frame of the video.
- **Tasks — Two scans started at the same moment queue one Library Scan.** When two launches of a
  scan, such as a schedule and a folder change, found no waiting Library Scan at the same moment, each
  queued one, and both ran. The second launch now joins the scan the first one queued.
- **Library — While the schedule of Get Recent Changes from Managers and Servers is off, its closing
  line says that the next Library Scan reads a connection it could not use.** When a connection answers
  with something Tabularr cannot use, the closing line said that the next run asks it again, though no
  run comes while the schedule is off. It now says that the next Library Scan reads it again.
- **Tasks — Rebuild Track Size Metadata takes an MKV whose copied statistics tags name
  mkvpropedit.** FFmpeg, HandBrake, Tdarr, and Unmanic keep the tags of the file they encode, and
  when mkvpropedit wrote those tags the file looked as if its sizes were its own. Such an MKV, one
  that a program other than mkvmerge wrote, now counts as having wrong track sizes when the video
  bitrate its tags give lies more than a tenth away from the file's overall bitrate less its audio.
- **Tasks — Find Duplicate Movie Files and Find Duplicate Episode Files leave out a release's
  sample.** A short sample video in a title folder, which Remove Release Leftover Files counts as a
  sample by the same rule, is no longer listed as a second copy of the film or episode, and its row
  says that the file is a release's sample.
- **Tasks — Name Tracks from MediaInfo keeps Forced on a track whose old title alone marked it
  forced.** The new title keeps the word, so a player still shows the track as forced.
- **Tasks — The task monitor names a track's format as the media table does.** A report shows
  TrueHD and MP3 where it showed MediaInfo's own names, such as MLP FBA.
- **Tasks — A run from the Tasks page or a schedule replaces the waiting output of a file another
  program changed.** Staged Files then holds one row for the file, the new output, as a rerun from
  Staged Files already did, and the older output goes to the trash.
- **Tasks — The results bar of a run adds up to the whole run.** The part for files left as they
  were no longer leaves a gap beside the failed files.
- **Tasks — Name Tracks from MediaInfo, Set File Titles from Media Titles, and Set Languages of
  Undetermined Subtitle Tracks ask the media servers to read a file they changed.** Each sends Plex,
  Jellyfin, and Emby a library scan of the changed title's folder, as the other tasks that change a
  file in place do, so the servers show the new titles and languages without waiting for their own
  scan.
- **Tasks — The task monitor names the rows of a task that works on folders as folders.** Its empty
  tabs and its page size read "No folders in this tab" and "Folders Per Page" for Remove Empty Title
  Folders, and "Title Folders Per Page" for a task that works on title folders.
- **Settings — Installing the speech language model on a Linux system without bzip2 says to install
  bzip2.** The message names the program to install and says to install the tool again, and tar's
  own words go to the log.

- **Library — A new folder that only Plex, Jellyfin, or Emby names is scanned as soon as that
  server answers again.** When a server gives a run of Get Recent Changes from Managers and Servers,
  or a Library Scan, no answer, Tabularr now runs that task for the server alone as soon as the
  connection check sees it answer again, also while the task's schedule is turned off, so a new
  folder its changes name no longer waits for the next Library Scan. The run's closing line then says
  that Tabularr reads the server again once it answers, where it said that the next run asks it again
  though no run came while the schedule was off. Two reads of one server that save where they read up
  to at the same moment no longer write over each other, so a folder is no longer queued for a scan a
  second time.
- **Library — A folder that changes while a long Library Scan runs is never left unscanned.** The
  folders that the folder watcher, Get Recent Changes from Managers and Servers, Sonarr, Radarr,
  Lidarr, the API, and the scan buttons ask to scan behind a running scan now wait in one list of
  folders that one waiting scan of each kind holds, and the running scan takes from it the folders
  it walked. A folder asked for again in the same second as the running scan read the list could be
  taken without its new change being read, and it now waits for the next scan. The update moves
  every folder a waiting scan held, and the work earlier scans owed, into the new lists, so no
  folder and no owed read is lost.
- **Tasks — In Move to Trash, an NFO file that waited for its video goes to the trash when the video cannot.** When
  the run holds an NFO file before its video, as it does for a video whose name starts with a lower case
  letter after m or a letter outside English, and the video then could not be moved or was deleted by
  another app before the run got to it, the NFO file now goes to the trash on its own, and you restore
  it on its own. When the run reaches its time limit before the video, the NFO file's result says it
  stayed in its folder, where it said that the file would go to the trash with the video.

- **Tasks — A running task's counts move on a page left open.** The count under a running task's
  results bar on its Active Now card, such as "3 of 10 processed", the bar's changed, failed, and
  skipped parts, and the count beside the percent in the task monitor now move as the run works,
  as a running system task's count already did. Before, they changed only when the card or the
  monitor was drawn again.

- **Tasks — The Changes panel of a staged output names a changed HDR format of the video.** A
  staged Convert Dolby Vision Profile 7 to 8.1 or Remove Dolby Vision Layer output said its video was
  unchanged, because the comparison read no HDR format. The panel now lists the video with its
  format before and after, such as "Dolby Vision profile 7 → Dolby Vision profile 8.1" or "Dolby
  Vision profile 8.1 → HDR10", for the staged output of every task.
- **Tasks — Choosing new tracks for a staged file whose original another program changed replaces
  the old output.** When Sonarr, Radarr, or another program had changed the original after a task
  staged its output, a rerun such as Choose New Tracks staged a second output beside the first, so
  Staged Files showed two rows for one file. The rerun now finds the row it replaces by the
  original's path as well, and Staged Files keeps one row for the file.
- **Tasks — Name Tracks from MediaInfo keeps the SDH, Commentary, and AD words of a track.** On a
  system whose MediaInfo is older than 26.05, as most Linux distributions ship, every SDH subtitle
  and commentary of an MKV lost its word, and a track that only its old title named as SDH, a
  commentary, or an audio description lost it under any MediaInfo. The task reads an MKV's flags from
  the file itself and keeps a role its old title names.
- **Tasks — A run's closing sentence counts the outputs it staged.** A run that changed one file
  and staged three read "Completed: 4 checked, 1 changed of 4.", and now reads "Completed: 4
  checked, 1 changed, 3 staged of 4.".
- **Tasks — A run that found one file says "1 match".** Check Files Against Checksums and every
  finder that found one file read "1 matches" in the closing sentence.
- **Tasks — Install External Tools writes dovi_tool with its small first letter.** A run that
  installed it read "Dovi_tool 2.3.4 is new.", and now reads "dovi_tool 2.3.4 is new.".
- **UI — Two rows of the top search that read the same name their library or their folder.** Two
  copies of one series or movie, such as a dub kept in another library beside the original, showed
  the same name, year, and IDs in the top search, so a person took them for one folder. Each such
  row now names its library on its second line, and its folder when one library holds both.
- **UI — The path bar names a title's folder when another title has the same name.** A title that
  shares its name with another title, such as a second copy of a series, showed only that name as
  the last part of the path bar, so both copies read the same. The path bar now shows the folder's
  name for such a title, such as "The Office (US) (2005) (Spanish) {tvdb-73244}", and keeps the
  title's name for every other title.
- **UI — Two rows of one name in the top search say where each is even when their IDs differ.** A
  copy that Sonarr or Radarr does not list shows only the ID in its folder name, while the copy it
  lists shows every ID, so the two rows of one series or movie were not taken as alike and neither
  named its library or folder. Rows of one name now name their place whatever IDs they show, and a
  name that differs only in letter case or accents, as a copy named by its folder can, counts as
  the same name in the top search and in the path bar.
- **Performance — The path bar of a title no longer reads every title's name.** Each fetch of the
  Media Table opened on a title asked whether another title has its name by reading the names of
  all titles, which took about 23 ms on a library of 70,000 titles, and now takes well under 1 ms.
- **Library — An NFO file that Move to Trash meets before its video goes to the trash with the
  video.** On a library that lists NFO files, the Delete dialog's Folders mode hands Move to Trash
  each NFO file as a file of its own, and an NFO file that came before its video, such as
  `movie.nfo` beside `Zodiac (2007).mkv`, went to the trash on its own, so restoring the video did
  not bring it back. It now goes with its video, as an NFO file after the video does, and comes back
  when the video is restored.
- **Library — The Title History says a library scan found a folder that another app or a person
  moved.** A folder that Sonarr renamed or a person moved by hand showed "By Tabularr" in the Title
  History once a library scan found it at its new place, so a person took Tabularr for the app that
  moved it. Such a row now says "Found by Library Scan" with View Log for that scan, and adds
  "Sonarr lists the title at this folder." when Sonarr, Radarr, or Lidarr lists the title there,
  naming that app. A folder Tabularr renamed or moved itself still says "By Tabularr".
- **Tasks — Look for New Orders counts the shows a media server does not hold.** When the server held
  none or only some of the series a run asked about, the run's line said once "Plex does not hold this
  series." however many it missed. It now says how many, as "Plex does not hold 2 of the 3 shows.".

- **Tasks — Read Detailed MediaInfo with nothing to read says so.** A run that found no file waiting
  for its Detailed MediaInfo showed "Completed: no files were found in the selected location." on the
  Tasks page, as if a chosen folder were empty. It now shows "No file waits for its Detailed
  MediaInfo.".

- **Security — Every package runs FrankenPHP 1.14.2 with PHP 8.6.1.** PHP 8.6.1 and FrankenPHP 1.14.2,
  both released on December 17, 2026, fix 15 vulnerabilities in PHP and 13 in FrankenPHP, and Go
  1.27.5, which builds them, fixes 2 in its web server. Two of PHP's reach Tabularr: a web server
  worker could crash while pages load scripts the server has not compiled yet, as right after an
  update, and on a Linux or macOS system set to a Chinese or Japanese legacy character set, a file
  name made for it could break the quoting of one command Tabularr runs. The hub that updates open
  pages is Mercure 1.1.9.
- **Tasks — A second run with Skip Processed Files on no longer runs out of memory on a large
  library.** Before its first file, such a run read every file the task had ever processed, in
  every library, so a second run of Shorten Long Paths for Windows over a library of about 700,000
  files could pass the task worker's memory limit and end with "Worker exited unexpectedly". A run
  now reads what the task processed of its own files, 2,000 at a time, and skips the same files as
  before. A run whose list of files cannot be saved, as when the disk that holds the database is
  full, now stops before working on any file and says why, where it went on before and changed
  files with no record of what it changed.
- **Tasks — An Accept Staged Output run that could not install says why on the Tasks page.** The
  run's row said only "Could not install the staged output", and the reason was only in View Log.
  The row now says why, such as "A file took a name the output goes to after the output was
  staged.", as it already did for an original that changed after its output was staged, and the
  file's details in the run name the file, as in "A file took the name Show - S01E01.en.ass after
  the output was staged."
- **Tasks — A task that changes files reads the library's records of a few thousand files at a
  time.** It read the records of every file in its folders before its first file, up to 100,000
  files, and now reads those of each few thousand files it works on as it reaches them.
- **Tasks — The Find tasks and most other tasks no longer run out of memory on a library of
  millions of files.** A task held every file of its run in memory from the start, so Find Mixed
  Release Groups passed the task worker's memory limit at about 1.6 million files and Find Low
  Bitrate for Resolution at about 2.5 million. A task that works one file, one title, or one season
  at a time now keeps the run's list in a temporary file and holds a few thousand files at a time,
  with the same results, rows, and counts. A run stopped while it is still finding files now keeps
  no file rows, and its Task Monitor says it was canceled while it was finding files. A run that
  was sent back to the queue and is stopped while it finds its files again keeps the rows of the
  files it worked on before, and its Task Monitor shows them.
- **Tasks — Renames, Write NFO Files, and the .plexmatch tasks keep a few thousand files at a time.**
  Rename from Template, Rename from MediaInfo, Rename Files in Media Manager, Move Episodes into
  Season Folders, Remove Release Leftover Files, Write NFO Files, Write .plexmatch Files, and Remove
  .plexmatch Files now keep the run's list in a temporary file, as the Find tasks do, with the same
  files in the same order, and Write NFO Files still asks each connection once a run.
- **Tasks — The tasks that read every title before they start keep a few thousand files at a time.**
  Add Release Group Tags, Add Streaming Service Tags, Lock and Unlock Titles and Summaries in Media
  Servers, Clean, Edit, and Fix Subtitle Files, Set Languages of Undetermined Subtitle Files, Rename
  Title Folders from Template, Rename Title Folders to Match Media Manager, and Rename Files to
  Episode Order now keep the run's list in a temporary file and read one title's files at a time
  before the first file, with the same results.
- **Tasks — Every batch mode keeps a few thousand files at a time.**
  A run in batches of a folder no longer holds the run's whole list of files, and neither do
  Add Titles Back to Media Manager, List Library File History, and Shorten Long Paths for Windows. Repair Files Missing Audio
  or Video now works one title at a time by default, so its task log names each title it works on.
  A run whose batch mode is `all`, which only `--batch-mode all` on the command line sets, works
  every file as one batch, so it holds the list of its files, but it writes the results of each
  500 files it finishes as it goes and no longer holds a report of every file.
- **Tasks — Run for Real on the files a dry run found, and a run limited by title tags, hold no
  list of every file.** Run for Real on N Files now names the dry run, and the real run reads the
  files it found a thousand at a time, so its task worker no longer holds the path of every file
  the dry run found. A run with Required Title Tags or Excluded Title Tags reads the files of its
  tagged titles the same way. The Task Monitor's Target line names the files, as in "5 files that
  dry run #32 found". Retry of such a run is refused once the task history has cleared the dry
  run's list, as Run for Real on N Files is.
- **Tasks — The tasks that make their own list of files work a few thousand files at a time.**
  Rename Files, Upload Files, Upload Subtitles, and Remove Empty Title Folders now keep the run's
  list in a temporary file once the task made it, with the same files in the same order. List
  Library File History and Add Titles Back to Media Manager keep their whole list as before,
  because each holds every file with its library record itself.
- **Tasks — Two rows of one name in a task's list name their library.** A series whose folders of
  one name sit in two libraries, such as an anime library and its dual-audio twin, gave a task that
  reports by season or title two rows such as "Show (2020) {tvdb-1}: Season 01" that a person could
  not tell apart. Each now names its library after the title, as in "Show (2020) {tvdb-1} in Anime
  Shows Dual: Season 01", or the library's folder where one library holds both, and a row whose
  name no other row shares reads as before.
- **Tasks — Rename Title Folders from Template no longer promises a rename it cannot make.** For a
  file directly in a library's folder, which has no title folder, the dry run said "Would rename the
  title folder to …" and the real run failed. Both now leave the file with "The file sits directly
  in the library's folder, in no title folder", and so do Rename Title Folders to Match Media
  Manager, Find Renamed Title Folders, and the folder part of Shorten Long Paths for Windows and
  Rename Files from Template.
- **Library — A Library Scan's line says what it waits for.** Once MediaInfo is read, the line names
  the media managers and media servers the scan still waits for, as in "waiting for Plex and
  Jellyfin; …", where it said "waiting for the satellite lanes". Two other notes of a scan no longer
  use words of the code either.
- **Tasks — A run started from the command line shows its line and its steps on the Tasks page.** A
  Library Scan started by `bin/library-scan.php` kept "CLI task started." as its line and showed no
  steps for its whole run, and a task started by `bin/run.php --run` showed no line while it asked
  the connections to rescan or waited for Plex. Both now write their line and their step list as a
  run of the task worker does, and the command line still prints its own lines.
- **Tasks — Find Low Bitrate for Resolution reads a file that kept another file's statistics
  tags.** A Matroska file that FFmpeg, HandBrake, Tdarr, or Unmanic wrote from a file mkvmerge wrote
  keeps that file's statistics tags, so MediaInfo gives each of its tracks the old file's bitrate.
  The task now takes those track bitrates as unknown and uses the file's overall bitrate, so a
  1.98 Mbps stream with 128 kbps AAC reads 2.12 Mbps where it read 1.67.
- **Tasks — Find Low Bitrate for Resolution and the Bitrate column read an MKV whose statistics
  tags mkvpropedit refreshed by its own bitrate.** Rebuild Track Size Metadata with Rebuild File
  Container off refreshes an MKV's statistics tags with mkvpropedit, which keeps the name of the
  program that wrote the file, so an MKV that FFmpeg, HandBrake, Tdarr, or Unmanic wrote was still
  taken as one that kept another file's tags, and its audio counted as video: a 5.57 Mbps stream
  with a TrueHD track read 9.44 Mbps and was not listed by Find Low Bitrate for Resolution.
  Tabularr now reads with ffprobe which program wrote the tags when it reads a file's MediaInfo,
  and trusts the tags that mkvpropedit or the file's own program wrote. A file already in a library
  gets the same read in the background after the update, never while a library scan runs.
- **Tasks — Rebuild Track Size Metadata refreshes an MKV whose statistics tags another program
  wrote.** An MKV that FFmpeg, HandBrake, Tdarr, or Unmanic made from another MKV keeps that file's
  statistics tags, and the task left such a file alone whenever the copied track sizes happened to
  add up to the file's size. The task now takes every MKV whose tags another program wrote as one
  with wrong track sizes, so Find Low Bitrate for Resolution and the Bitrate column read its own
  bitrate afterwards.
- **UI — A season's or title's row in the task monitor keeps its library and its season whole.** A
  long series name was cut at the end of the row, so two seasons of one series in two libraries
  both read "… in Anime Shows Dual:…". The row now shortens the series name and always shows the
  library and the season, with the whole name in its tooltip as before. A task that finds mixed
  seasons, such as Find Mixed Release Groups, also dropped the library from those two rows, so they
  read alike, and now names it.
- **UI — A season's or title's row in the task monitor shows its shortened series name right
  before the library and the season.** A row too narrow for its name left a gap after the
  ellipsis, as "Learned t… : Season 01", and now reads "Learned t…: Season 01".
- **Library — A scan of new MKV files reads which program wrote their statistics tags as many
  files at once as it reads MediaInfo.** On a computer with two cores, a scan of 400 new MKV files
  that other programs wrote took 17 seconds while it read them one after another, against 7 seconds
  without the read, and now takes 13. A file that ffprobe could not
  read at that moment, such as one on a share that dropped out, is read again later rather than
  taken as one whose tags name no program.
- **Tasks — A task leaves an original alone while another task's new file made from it waits in
  Staged Files.** A second task could change the original, which left the waiting file with nothing
  to replace, and a rerun of the first task from Choose New Tracks or another adjustment then put a
  second row beside the old one. Every task that changes files now skips such a file and says whose
  new file waits, such as "The output of Add Stereo AAC Track is waiting in Staged Files, so accept
  or reject it first", and a restore from File History or Settings, Trash that would replace it
  refuses and changes nothing.

- **Tasks — A split stopped while FFmpeg cuts leaves no half-cut part behind.** The cut part and
  the list of parts stayed in the hidden `.tmp` folder beside the file until the daily cleanup a
  day later. Now the stop removes them, and so does the next run on the file.
- **Tasks — The card says what a run waits for while Plex lists the titles it moved.** Where the
  folder times were not set, the end of a run waits for Plex to list each moved title at its new
  folder before it sends that title's metadata refresh, which can take a minute. The card and the
  task monitor now say "Waiting for Plex to list 10 moved titles at their new folders before it
  refreshes them." with the run's own count, where they showed the last file or the first title's
  folder.
- **Tasks — Join Video Parts joins parts that have subtitle files again.** A join whose parts had
  subtitle files beside them read the subtitle files in place of the parts, so it failed with "The
  joined file does not have the tracks of part 1" and joined nothing. It now reads the parts.
- **Library — Library Scans no longer queue one another without end.** When a media server named a
  file that Tabularr does not hold and then did not answer Tabularr's request for that title, or the
  server's changes named a title outside the folders being scanned, each Library Scan queued another
  scan of the same folders, about two a second, until Tabularr was restarted and the queue emptied by
  hand. Now the first scan, or the first run of Get Recent Changes from Managers and Servers, that reads
  a change queues a scan of the new folder it names right away, and no later scan or run queues that
  folder again for the same change, also when a scan and a run read the server at the same time. When
  the server does not answer, the next run reads its changes again, and while the database does not let
  Tabularr save how far it read them, Tabularr queues no scan.
- **Library — A scan of a new folder finds its movie or series on a media server that names it
  otherwise than the folder.** When a scan read from Plex, Jellyfin, or Emby that a folder Tabularr
  does not hold had changed, the scan it queued for that folder searched the server for the title by
  the folder name, so it found nothing when the server's title differs from the folder name. That scan
  now reads the title by the IDs the server gave for it, as a scan that Get Recent Changes from
  Managers and Servers queues already did.
- **Tasks — Check Actual Subtitle Language checks the text tracks of an MP4 or an M4V.** A timed
  text track was left out of every run, because it was read with no format, and a track that was
  read could be taken from another subtitle stream of the file. Each text track of such a video is
  now read from its own stream, and a timed text track counts as `srt` in Subtitle Formats to Check.

- **Tasks — A run on named files lists a file that was deleted since.** A run started on named files,
  such as Run for Real on the files a dry run found, Retry Failed, or a run a connection starts for an
  imported file, now lists such a file as *File not found* under *Blocked* and counts it, where only
  the run's log said it gave up on the file. A run from the command line names it and fails it, as
  before.

- **Library — The Library Scan dialog's finished rows say what they read.** A Jellyfin or Emby row
  whose read ended while another server still read kept "Finishing up" beside its name until the
  whole scan ended, and it now says what it read, such as "4 titles, 4 files", as soon as its read
  ends. A Sonarr, Radarr, or Lidarr row that read in two passes said, for example, "Radarr read 7
  all but the unfinished libraries, then 162 titles not yet answered.", and it now says "Radarr
  read 7 titles in every library but the unfinished ones, then 162 titles not yet answered."
- **Tasks — A staged split or join that a person adjusts is never lost when the new run fails.**
  Adjust Cuts and Choose Parts with Install at Once, and Run Again with Other Options on a split or a
  join that installs at once, now leave the output that waits in Staged Files as it was until the
  new output is in place, where an install that failed, such as one that found a part's file name
  taken, sent the waiting output to the trash. Run Again on a split that stopped while it installed
  keeps its row while the question about a library's first scan waits.
- **Tasks — A split installed at once names the original's file that stayed in the folder.** When the
  trash does not take a file of the original, such as its subtitle, the run's row now says "Not moved
  to the trash" with the file name, as a join's row does, where it said only how many parts it made.
- **UI — Episode Cuts no longer slows the file menu.** The file menu asks for the one file's waiting
  split, where it read every output waiting in Staged Files on each open, which took 0.9 seconds and
  ran out of memory with 20,000 outputs waiting.
- **UI — Back in Edit Subtitles asks before it drops your edits.** On a step that holds choices,
  edits, an undone change, or edited cues, *Back* asks *Discard your edits?* as closing does, where it
  went back to the list and dropped them.

- **Library — Get Recent Changes from Managers and Servers ends With errors when a media server
  does not answer.** A run in which Plex, Jellyfin, or Emby did not answer some of the requests for
  the titles it reads after the last connection, such as a server that stopped during the reads,
  ended Completed although it had not read those titles. Such a run now ends With errors, and its
  message says, for example, "Lab Jellyfin did not answer 10 of the requests for the titles it read
  by themselves, so the next run reads those titles again." The message of a run whose reads of the
  titles a server's recent changes name failed now says that the server did not answer, as in "Lab
  Jellyfin did not answer 8 of the requests for the 26 titles its recent changes name, so the next
  run reads those changes again."
- **MediaInfo — An MP4 whose edit list starts late counts the frames it holds.** MediaInfo counts the
  frames of such a file from 0 of its clock, as 17,263 frames for two minutes of film that start at
  10:00, and the Frame Count column and a filter on it showed that number. A read now counts the
  frames of the video's own length at its frame rate, 2,877 there, and the update corrects the stored
  files without reading them again. A variable frame rate MP4 keeps the count MediaInfo gives it,
  because MediaInfo counts the frames such a file holds.
- **Tasks — A deferred title says what holds it.** In a task's title list, a title whose folder waits
  for a file in use now names the file and what was found, such as the media server playing it,
  where it named only the file, and a title whose files a task deferred names the first file that
  holds it and why, where it showed only how many files were deferred. The result line of a file or
  title that Skip Files in Use deferred names, in its tooltip, the check that found the file in use
  and that the check is set at Settings → Tasks → File Use Checks.
- **Connections — Plex keeps playing subtitles after a folder rename where the folder's time was not set.** When
  Tabularr renamed or moved a title folder, or asked Sonarr or Radarr to, with the Plex connection's
  Allow Setting Folder Times off, or in a folder that did not let Tabularr set its time, Plex kept
  the subtitle files beside the moved videos at the old folder, where they did not play. Once the
  task is over and Plex lists the title at its new folder, Tabularr now asks Plex to refresh that
  one title's metadata, which reads the subtitles again. A task waits for Plex to list the moved
  titles at most one minute after Plex last listed one of them, so a task that moved 40 titles that
  Plex does not list waits one minute in all rather than one minute for each title.
- **Connections — A movie loose in a library's folder appears in Plex after Write NFO Files.** Plex was not asked
  to read the NFO file of a movie that lies directly in a library's own folder, so the movie appeared
  only at Plex's own next library scan. Once a run of Write NFO Files is over, each such library now
  gets one library scan, however many such movies the run wrote for, which adds the movies with what
  their NFO files say and refreshes the metadata of no other item.
- **Library — A file on a share whose clock runs ahead waits until its copy ends.** A network share
  whose clock runs ahead of the server's gives a file it is still copying a modified time in the
  future, which a library scan and a task took for a finished file, so a scan read the file partway
  through its copy. Such a file now counts as still being written until the server's clock passes
  its time, and the scan after the copy reads it. A time more than an hour ahead counts as a wrong
  time, so no file waits for it.
- **Library — A Library Scan's Plex row shows the full metadata it reads in its count cell.** While
  Plex's titles or episodes are read in full, the count cell of the Plex row in the Library Scan
  dialog shows how many have been read of how many, as Jellyfin's and Emby's rows do, and the row's
  text names what is being read.
- **Connections — A Jellyfin series that Jellyfin no longer holds no longer holds up Get Recent
  Changes from Managers and Servers.** When Jellyfin gave a series a new ID, such as after its
  folder moved, Tabularr asked Jellyfin for the episodes and seasons under the old ID, which
  Jellyfin refuses with HTTP 400, asked again five seconds later, and kept the old series, so every
  run asked for it again at about ten seconds a series, did not mark the titles it read as read,
  and with a few hundred such series stopped at its one-hour time limit. Tabularr now asks for the
  series first and removes a series Jellyfin no longer holds without asking for its episodes and
  seasons. A request Plex, Jellyfin, or Emby refuses is no longer asked for again, and while the
  task reads titles after the last connection, its line on the Tasks page says which titles it
  reads and from which servers, where it kept the last connection's line.
- **Connections — Jellyfin and Emby read a whole library once per task, not once per changed
  folder.** Jellyfin and Emby read a folder they do not hold, such as a new, renamed, or deleted title
  folder or a title they never had, through a library scan of the whole library, and Jellyfin reads
  the folder of any movie that way, because it holds a movie as its video file. A task that renamed
  or copied many title folders sent one such request for each, which on a lab Jellyfin of 935 movies
  read every movie each time. Such a task now sends each library one library scan of the whole
  library when it ends, and still sends the folder of a series, or in Emby of a movie, that the
  server holds at once. Write NFO Files does the same after its last title, and a movie kept loose in
  a library's own folder now reaches Jellyfin and Emby through that one scan. None of these requests
  is a metadata refresh.
- **Connections — Lidarr rescans a root folder once per task for its loose tracks.** A track that lies
  in a Lidarr root folder, outside any artist's folder, makes Lidarr rescan the whole root folder,
  and a task asked for that once for each such track. It now asks once, when the task ends.
- **Connections — A follow-up check past 25 titles is one library scan of the whole library.** When a
  server held more than 25 changed titles and listed none of their new files, Tabularr sent a library
  scan of each title folder. It now sends the first 25 and one library scan of the whole library in
  place of the rest, as a task does.
- **Connections — Sonarr, Radarr, and Lidarr are asked to rescan a title once, however many of its
  folders changed.** A rename, a copy, or a move of files over three season folders of one series sent
  Sonarr three rescans of the whole series, and Move to Trash sent one for each season folder it
  emptied. Each title is now asked once for each change, at its own folder, and the files that moved
  with a title's folder ask nothing more than the move itself.
- **Connections — A library scan never asks Sonarr, Radarr, or Lidarr to rescan a whole library.**
  When a scan found changed files the media manager did not list in more than 25 titles, and those were
  more than a quarter of what the connection held, it asked the connection to rescan every title it
  holds, which on a lab Radarr of 1,048 movies read every movie. With Scan Requests set to All Changes,
  a scan now asks each of those titles in runs of 25, chained until every title has been asked. Only
  the Rescan All item of a connection's menu on the Connections page rescans a whole library.

- **Connections — Tabularr no longer asks Plex for a metadata refresh of a whole library.** A library
  scan and a metadata refresh are two different requests: a library scan reads the disk for files
  that were added, moved, or removed, and is light, while a metadata refresh asks Plex's agents and
  providers again, downloads images, and matches every show again, and is heavy. Since 0.1.0-beta,
  Tabularr asked Plex for a library scan of each title folder with `force=1` after a move or rename
  of a title folder, Rename Title Folders to Match Media Manager and Rename Title Folders from
  Template included, after files took other episode numbers, after a Confirm on Metadata Matches,
  after Watch History was put back, and after a `.plexmatch` or NFO file was written, most of them
  when the Plex connection's Scan Requests took Tabularr's changes, and a Confirm on Metadata Matches
  whatever it said. Plex turns `force=1` into a metadata refresh of
  every show in the library: one such request queued all 230 shows of a lab library on Plex Media
  Server 1.43.6.11212, and a rename of 55 folders queued 55 full passes over a library of about 2,476
  series, which Plex worked through for about ten hours. Add to Plex also asked for Refresh All
  Metadata of each library it gave the agent. All of that is removed, whoever starts it. Tabularr now
  sends a library scan of the changed title's folder, once per title in a run, and one library scan
  of a whole library at the end of a run only where no folder reaches the change: past 25 folders in
  a run, or for a file that lies directly in a library's own folder. The one metadata refresh it
  sends is of the single title you confirmed on Metadata Matches. After Add to Plex, Plex shows the
  text from Tabularr for each title at that title's next metadata refresh.
- **Connections — Subtitles beside the videos of a folder Tabularr renamed play in Plex again.** A
  folder renamed whole keeps its modified time, and Plex reads the subtitle files beside the videos
  again only in a folder whose modified time changed, so after the library scan the subtitles stayed
  listed at the old place and did not play. When Tabularr moves or renames a title folder, or asks
  Sonarr or Radarr to rename one, it now sets the modified time of that folder and of the folders
  inside it to now before the library scan, which the Plex connection's new Allow Setting Folder
  Times, on by default, turns off. A folder that Sonarr or Radarr renames on its own keeps its time.
- **Security — Two Tabularr servers opened in one browser keep a sign-in each.** Every installation
  of the Linux package, and every container that keeps its data in `/config`, gave its sign-in
  cookie the same name, so two of them opened in one browser under one address, at different ports,
  took each other's sign-in. Their pages then had requests refused, and a video playing in one had
  each of its parts refused once before it played. Each installation now names its cookies by a key
  of its own.
- **Library — A file copied over a library file keeps its row until the copy ends.** While a file
  was being copied over one in the library, every check of a page that showed it started a Scan &
  Update that gave the file a new row, ten rows for one copy of eight minutes, and a player open on
  the file stopped. A scan now leaves a file that is still being written as it was, as a task leaves
  one, and queues a scan of its folder that reads it two minutes after the copy ends, unless the
  folder watcher or a page reads it first. A new file still being copied into a library is listed
  once its copy ends. A copy that goes on for long, as a recording does, is looked at less often the
  longer it lasts, at least once every 16 minutes, and a file in a library's own folder is scanned
  alone rather than with its whole library. When a file changes under an open player, the player says
  what happened to it, as in "The file changed on disk after the player opened it. Open it again to
  play it as it is now.", where it went blank or said that a trashed copy was no longer available.
- **Library — Long Name Handling cuts the titles of a file of several episodes as Sonarr does.** When
  the name of a file that holds two or more episodes was too long, Long Name Handling cut the end of
  the joined titles, as in `Pilot + The Second Ti...`, so Tabularr and Sonarr gave the file different
  names. Where a Naming Format names the file, it now keeps the first and the last title around `...`
  when both fit, else the first title before `...`, else a cut of the first title, as Sonarr does. The
  room it keeps for the names of subtitle files stays as it was. Rename from Template, and its preview,
  hands Long Name Handling the titles it wrote, so a name whose titles themselves hold ` + ` or ` and `,
  as a clean title such as `Pride and Prejudice` does, is cut where the first title ends, as Sonarr
  cuts it. A name whose titles Tabularr did not write cannot say where one title ends, so such joined
  titles are cut at their end, and a title that starts with a number range, such as `1-800-Collect`,
  is not read as several episodes.
- **UI — Restoring a file on the Trash page keeps the list.** A Restore button in the list of Settings,
  Trash put the restore's answer, a line of raw data, in place of the whole list until the page was
  loaded again. The list now stays, and the row says it is restored once the restore ends.
- **Library — Move to Trash and Delete Title take NFO files with them.** Move to Trash of a film's
  video left its `movie.nfo` in the title folder, and Delete Title left every NFO file of the title in
  its folders. Move to Trash now takes along the NFO file named for a video, and the folder's
  `movie.nfo` when no other video stays in the folder, while an NFO file beside a video that stays, and
  a `tvshow.nfo` or `season.nfo`, stay where they are. Delete Title takes every NFO file of a folder in
  which no video or audio file of another title stays, as a series' `tvshow.nfo`, its `season.nfo`
  files, its episodes' NFO files, a film's `movie.nfo`, and an album's `album.nfo`, and from a folder
  that holds another title's files, or from a library's own folder, only the NFO files named for a file
  it deleted. A disc image takes its NFO files as a video does, and keeps the folder's `movie.nfo` while
  it stays. Both do so whether Allow Tabularr to Write NFO Files is on or off, and whether the library
  lists NFO files as files of their own, as it does unless Extensions Kept Out of the Library names
  them. Restoring a file,
  or every file of a title, puts its NFO files back, and an NFO file whose path another file took since
  stays in the trash. On Settings, Trash such an NFO file says "Trashed with" and the file name of its
  video, its tooltip says that restoring that file puts it back, and a restore right after the task
  ended puts it back too.
- **Processing — Keep Every Line no longer shows the lines it holds at the start all at once.** Lines
  a sync would move to before the start of the video were each held at 0:00 for their own length, so
  several showed at the same time, and the signs of a cold open, which the check reads as lines of a
  scene the video lacks, showed over the first lines of dialogue. Every such line is now held at the
  start, one after another in their order, before the first line that stays, and each shows for at
  least 1 second, or its own length when that is shorter, so the lines that do not fit before the
  first line that stays show over it. The Keep button of such a line in Sync to Audio says so.
- **Processing — A subtitle track whose text Tabularr failed to read says so.** Its Not all checked
  tooltip in New Subtitles said that Tabularr reads the text when it checks the track against the audio,
  and the row said *Not read yet*, as if no read had been tried. The row now says *Read failed*, and
  that New Subtitles reads the track again once 5 minutes have passed since the read failed, both for a
  track whose length MediaInfo knows and for one whose length it does not.
- **UI — An MKV without Cues whose video starts late shows the right first picture.** With ffmpeg 5.1,
  which Debian 12 ships, the first picture of such a video carried a wrong time in the player. Tabularr
  now reads where the video starts from its first video block, as it reads it from the Cues of other
  files. It looks for that block in the first minute after the file's first cluster, because it reads it
  at every start and every seek, so a file whose video track holds no block for longer starts as before
  and opens in a moment rather than after a read of the whole file.
- **Connections — The Episode Matching card counts a slow server's files within a minute.** After you
  set an order on a media server that moved no file in the first minute and then moved them all, the
  card showed the counts of before the change until the read 5 minutes after it. Tabularr now reads the
  series again 2, 3, and 4 minutes after the change too, each read asking for that one series.
- **Library — A second copy of an episode no longer hides behind the first on an Episode Matching
  card.** The *On Disk* cell under *Matches on Disk* counted the episodes that have a file and called
  them files, and Tabularr read only the first file of each episode, so a second copy was never looked
  at. A series with a copy of S01E03 that held S01E05 said "8 files" and "8 of 8", and a media server's
  cell said *All correct*. The cell now says "8 episodes", and so do its heading's tooltip, the
  *Closest* tooltips, and the line under a card's title in each of its forms, such as "2 episodes
  are to review in TMDB Aired" and "No order has every episode at the same episode number. In the
  closest, TVDB Aired, 5 episodes are at another number, 2 are to review, and 1 is not in this
  order." The tooltips of *Wrong Order*, *No Perfect Match*, and *Matched*, the *Episode Matching*
  lines of the *Metadata Matches* overview, such as "10,273 of 10,748 series have every episode at the
  same episode number in Tabularr.", and the sentence of a provider's panel on a card count episodes
  too. *Compare Episodes* lists each further copy of an episode in a row of its own under the
  episode's file, tagged *Copy*, with the episode title its file name gives and the whole file name in
  the tooltip. A copy whose file name gives another episode's title, or numbers another episode, makes
  its episode one to review in every order, so the order no longer reads "8 of 8" and the server's cell
  counts the copy as not known, also where Sonarr keeps a record of the copy on no episode. A copy of
  an episode Sonarr gives no title, such as "TBA", is compared with the provider's title in the order
  Tabularr numbers the series by. Two copies named alike, a copy whose name gives no title or cuts it
  short, and a second file beside one part of an episode split in parts or beside a file of two
  episodes change nothing. The file Sonarr has on the episode is the episode's file, whichever is
  first. The update matches each series that has two files of one episode again, so a copy there is
  checked at once.
- **UI — A click on an order's name on an Episode Matching card never leaves the panels of
  another order to press.** The order you click under Episode Matching is highlighted at once, and
  the panels of the order shown before now leave at the same moment, so a button pressed while the
  card is drawn again can no longer set or write the order you clicked away from. Two quick clicks
  now open the card as the highlight shows: a second click on the same order closes it, and a click
  back on the order shown before opens it on that order.

- **Tasks — A run that waits for its start time is no longer shown as active all day.** A run set to
  start later, such as a scheduled task that says "Starts at 12:55 AM", had a card in Active Now on
  the Tasks page and was counted in the top bar, the sidebar's Task Activity, the task chips of the
  Media Table, and the Scan Libraries button from the moment it was queued, and a scan set to start
  later kept the scan button in the Media Table's path bar spinning. It now shows in none of them
  until its start time comes, and then shows by itself, without a reload. Its row in the task
  history still says when it starts, so you can find it and cancel it there. A run that waits only
  for another run to finish shows as before, and a run at work keeps its card however many runs
  wait for a later start. A run whose start comes again later, as when Bazarr or a folder's webhook
  reports more files in the same folder, leaves the page at once.
- **UI — An MP4 or a MOV plays from the moment you choose.** When the browser cannot play the sound
  of a video, such as AC-3 or DTS, Tabularr converts the sound and copies the picture. In an MP4, an
  M4V, or a MOV, a click on a subtitle's line or on the time bar could then play the video from
  seconds or minutes away, or not at all near its end. It now plays from the moment you chose, as an
  MKV does. A file that holds no list of the points its picture can start at, such as a TS or an FLV,
  now usually does too, and its time bar shows its real length. When it goes on from another moment,
  the player says so for a few seconds, as in "This video can only start at certain points, so it
  plays from 1:46 instead of 1:21." A click in the last minutes of such a file, or past its end,
  plays the end of the video, where it showed nothing before. While such a file is still being
  copied, a click past what has been copied plays the last part copied so far, and the player says
  so, as in "This video is still being copied, so it plays from 2:50, the last part copied so far."
  A later click plays what has been copied by then, without opening the player again.
- **UI — A video plays at its true times from the first second.** While Tabularr converted only the
  sound of an MKV or a WebM, or converted the picture of a video your browser cannot play, or burned
  a subtitle into it, its picture and sound ran 0.08 seconds late against its subtitles until the
  first time you moved to another moment. They now match the file from the start.
- **UI — A recording whose clock starts late plays from 0:00.** A recording of a broadcast, whose own
  clock can start hours from 0, opened on a black picture that never moved, and an MKV cut out of a
  longer recording or an MP4 whose start is set later in the file played on that clock, so their
  time bar did not start at 0:00 and their subtitles did not meet the picture. Such a file now
  plays from 0:00, as in any other player, also when its MediaInfo was read with a fast read, and
  so does a recording whose clock starts again at 0 in its middle, as one does after about 26.5
  hours. The time bar of such an MP4 shows the length of its film. A transport stream that FFmpeg wrote, whose
  subtitles showed 1.4 seconds early, now meets its subtitles too. Sync to Audio, the check of New
  Subtitles, Edit Subtitles, and Retime Embedded Subtitles read such a file and the subtitles inside
  an MKV on the same clock. The speech and the checks kept from before for such a file, and for a
  video whose MediaInfo does not say where its clock starts, are read
  again the next time something asks for them, so its row on New Subtitles shows Audio Not Checked
  until its check runs again, which happens by itself while Check New Subtitles Against the Audio is
  For Every New Subtitle. An MKV that FFmpeg cut out of a longer recording also keeps the length it
  plays for, where its length counted the recording's start too, so 9:35 of film read 19:35 in the
  Duration column, in Edit Subtitles, in the check of New Subtitles, and in a match, and its bit rate,
  which is its size over its length, was counted over 19:35 too. The update corrects the lengths and
  the bit rates Tabularr already keeps. A task no longer waits two minutes after such a file
  changes, taking it for a file still being copied. Extract Subtitles writes the subtitles of such an
  MKV from 0:00, because Plex, Jellyfin, and mpv show a subtitle file beside a video from 0:00, and
  each line of a file that kept the recording's clock showed 10 minutes late or not at all. An MP4
  whose edit list starts late, as a cutting or remuxing tool writes one that holds 2 minutes of film
  from 10 minutes on, keeps the length of its film too, 2:00 rather than 12:00, and its tracks show
  where they start in their *Delay*, which MediaInfo gives such a file only as the start of its
  source. A video whose fast MediaInfo read gave its picture no *Delay* waits for its *Detailed
  MediaInfo* in a rename by `{general.duration}` and in a filter on its length, as it waits for a
  delay.
- **UI — An MP4 or a MOV with a still picture before its film plays the film.** A video whose first
  video track is a picture, such as a cover stored in front of the film, could not be previewed. The
  player now plays the film, and moves to the moment you choose in it, also when the cover is kept
  in the file's tags in front of the film. A file whose video tracks
  are all pictures, such as an audiobook with its cover, plays its sound.
- **UI — The video player keeps your place when its stream changes.** When you burned a subtitle in,
  a click made at that moment was lost and a playing video stopped, and changing the sound track
  twice in a row sent the video back to its start. The player now goes to the last moment you chose,
  and goes on playing or stays paused as it was.
- **UI — A converted video no longer skips a part when you come back to it.** When you moved to
  another moment and later came back, the video could jump over the part that was being converted
  when you left, which could be half a minute.
- **UI — On Windows, moving through a converted video leaves no conversions running.** Each time you
  moved to another moment, the conversion before it went on to the end of the film in the background.
- **Library — A title folder gets no empty ID tag.** Sonarr and Radarr write an empty tag, such as
  `{tmdb-}`, into the folder name of a title whose ID they do not know, and Rename Title Folders to
  Match Media Manager gave the folder that name. The tag is now left out, and Find Renamed Title
  Folders no longer lists a folder only because the tag is not in its name. A folder that has an empty
  tag today is offered the name without it, and a folder gets the whole tag once Sonarr or Radarr knows
  the ID.
- **Library — The options that shorten a title folder keep the year and every ID tag.** Shorten Long
  Titles and Shorten the Title Folder took a tag such as `(tmdbid-603)` for a part of the title and could
  cut it away. They now keep it whole, as they keep one in brackets or braces. They also keep a year that
  Replace Special Characters wrote without its parentheses, as `_2024_` or `2024`, in the place of the
  year, while a number in the title, such as the 2049 of Blade Runner 2049, is cut as the title is.
  Shorten the Title Folder reads where the year stands by the title's year in the library, so it keeps
  a year that Replace Special Characters joined to the title, as `Eighty Six2021` with a blank
  replacement or `Eighty Six020210` with a digit, and cuts the 1984 of `Wonder Woman 1984 {tmdb-464052}`
  as the title, because that name holds no year.
  Shorten the Title Folder now reads a folder's name as Shorten Long Titles does, so it no longer cuts
  a tag that a dash or an underscore sets apart from the next, or what follows the year, and both give
  the same name. It also shortens a folder whose name holds nothing but its title, which it left as it
  was before.
- **Connections — The albums of an artist you deleted in Lidarr are no longer shown as held by Lidarr.**
  They stayed held however often Tabularr synced. Now they are let go once two full syncs in a row find
  neither the album nor its artist in Lidarr. A sync that Lidarr answered only in part, or a sync of some
  libraries, does not count, and a full sync that holds an album back to read its new files keeps the
  count that album has, so the next full sync that reads it lets it go. The closing line of each full sync counts such an album among the albums
  Lidarr does not have, the first sync included. Tabularr remembers what each album was held with, so
  Add Titles Back to Media Manager can bring the artist back.
- **Connections — A scan while Lidarr is off no longer marks albums as missing from Lidarr.** The scan
  took the artist list it could not read for an empty one, so later scans did not look for a new album
  in Lidarr again until Get Latest from Media Managers ran. The next scan now looks for it again.
- **Tasks — A script task that ends itself no longer fails with a message about something else.** A
  script task that called `exit()` failed with the last warning PHP had kept, such as a file that could
  not be read and did not matter. The run now says that its worker exited unexpectedly.
- **Library — A title keeps its history when a folder rename is stopped partway.** When Rename Title
  Folders to Match Media Manager was canceled just after Sonarr or Radarr had moved a folder, the next
  run of the task added that folder as a second title. The first title was left empty, with the tags and
  the history of its files. The title and its files now follow to the new folder, and a folder that
  Sonarr or Radarr moved into another library takes its files into that library.
- **Tasks — A task on a file and a task on its folder no longer change files at the same time.** A
  task started on one episode could run beside a task that was renaming the episode's whole series,
  so the file could move while the first task was about to work on it. The two now take turns, and
  the waiting run says on the Tasks page which run it waits for. A task on a whole library takes
  turns with the tasks on what is in that library only when it renames, moves, or deletes files, so a
  long conversion of a library holds back no import. A dry run and every task that only reads still
  run beside the others, and so does a library scan.
- **Tasks — A task on a whole library that waits for a long conversion no longer holds back the tasks
  after it.** While a rename of a library waited for a conversion in it, every task you started
  afterward on a file of that library waited for the rename, new imports and their subtitles included.
  Once the conversion has run for 10 minutes, the later tasks go ahead, but a new Convert to MKV or
  Convert to MP4 on the same files still waits, so a line of conversions cannot keep the waiting task
  from starting. The waiting task goes before the later tasks while it only waits for short ones, and it
  starts as soon as no running task holds its files.
- **Tasks — Renaming a title folder waits for a file in it that another task is changing.** While a
  task worked through a whole library, a rename of a title folder could move the file it was
  converting. Rename Title Folders to Match Media Manager, Rename Title Folders from Template,
  Rename from Template, and Shorten Long Paths for Windows now wait for that one file, and keep the
  other files of the title free of other tasks until the folder has moved. When the file is not done
  after the time set as File Lock Wait, the folder keeps its name, and the result names the file.
- **Tasks — A run works on a file that was renamed or moved while the run was going.** A run lists its
  files when it starts. When another task, Sonarr, or Radarr renamed a file or its title folder before
  the run got to it, the run left the file as it was and said "File not found". It now looks up where
  Tabularr has the file, works on it there, and shows it once in the Task Monitor. A file that went to
  the trash, to a read only library, or out of the folders you chose is skipped, and the result says
  where it is.
- **Tasks — Rename Title Folders to Match Media Manager says when Sonarr or Radarr did not finish.** A
  folder that Sonarr or Radarr did not move counted as renamed, and each title after it waited up to
  10 minutes more. That title now fails with the reason, and the later titles of the run are left for
  Retry Deferred. Tabularr's own records follow the folder as soon as it has moved, so no library scan
  is needed first.
- **Tasks — A background runner that stops while it starts is started again soon.** The runner starts
  schedules, checks connections, and watches folders. When it stopped while it was starting, Tabularr
  started no other for 30 minutes. It now starts another after a minute, and after a longer wait each
  time when that one stops too, up to 30 minutes, and the Events page then says that the runner stops
  each time it starts and why. A runner that is only slow to start, as with a large database on a
  slow disk, is left to finish.
- **Tasks — A queued run no longer works on the folders of a command someone typed.** When a system
  task was started with `bin/run.php`, such as a library scan with `--dir`, the same program then took
  the runs that waited in the queue, and each of them got the folders and files of the command line on
  top of its own. A task meant for one file could so rename, change, or delete files in a folder it
  was never given. `--dry-run` carried over too, and a scan of other folders could start again without
  end. Each queued run now works on its own folders and files with its own options, and what you write
  on the command line holds for the run it starts.
- **Connections — Add Titles Back to Media Manager still works after a sync noticed that a title is
  gone.** A sync looks such a title up in Sonarr or Radarr by the ID in its folder name, and the
  answer, which has no quality profile, replaced what Tabularr remembered. The task then skipped the
  title with "Tabularr has no quality profile for this title". Tabularr now keeps the quality profile,
  the monitoring, and the series type a title was last held with, and Details shows them too. It
  remembers them as well for a title without an ID in its folder name, which Tabularr shows as one no
  media manager holds once the title is gone there. A title that lost them before this update has to
  be added by hand, and the task says so.
- **Library — A title folder is never moved onto another one whose folder name differs only in letter
  case.** On a disk that tells upper and lower case apart, as most Linux disks do, a task that renames
  title folders took such a folder for the title's own. Sonarr or Radarr would then have moved the
  files into it and replaced files of the same name. The folder now keeps its name, with the reason.
- **Tasks — A title folder renamed just before Time Limit Per Run is shown as renamed.** A run that
  reached its time limit while it renamed a title folder listed the files of that title under "Not
  reached before the time limit per run", although the folder had its new name. The same held for
  every task that works on a whole title or season at once.
- **UI — A button no longer does the work of the button whose place it took.** When a page updates
  while you watch it, one button can take the place of another. The new button then also sent the
  request of the old one, and did not ask first. In a Task Monitor, Open Task could so ask a second
  time to run a dry run for real or to retry a task. Each button now does only what its label says.
- **UI — The preview plays an AVI whose video it could not copy.** An AVI with HEVC or H.264 video
  and B-frames, as most encoders write it, showed "Cannot read properties of null" in place of the
  video, because an AVI does not store when each picture is shown. The preview now asks to convert
  such a video while you watch, as it does for a video your browser cannot decode. An AVI without
  B-frames still plays with no conversion. When the stream of any file holds no picture, the player
  says that the file cannot be previewed, and it no longer shows errors of its own.
- **Processing — Embed Subtitles no longer loses a track when it converts a video to MKV.** With
  Convert Video to MKV on, a MOV whose own text subtitles cannot be copied into an MKV was replaced
  by an MKV without them. The video now stays as it is, and the run says why and what to do next.
  A VobSub subtitle file with several languages beside the video no longer hides the lost track.
- **Processing — Embed Subtitles treats each language of a VobSub file as a subtitle of its own.** An
  `.idx` with several languages gave its first track the language of the file's name and left the
  other tracks with no title, and a player could turn one of them on by itself. Each track now gets
  its own language, title, and flags, and none is marked as the default. Subtitle Languages to Embed
  picks among the languages of the file, and when it leaves one out, the `.idx` and its `.sub` stay
  beside the video and the run names that language. A later run adds only the languages the video does
  not hold yet. A VobSub file you marked as checked on New Subtitles stays checked as a track.
- **UI — New Subtitles and Edit Subtitles name every language of a VobSub file.** An `.idx` that
  holds several languages was listed with the language of its file name alone, or with none. It is
  still one row with one check, and the row now names each language. Languages to List keeps the file
  when one of its languages is in the list, and the language filters of both find it by any of them.
  Tabularr reads the languages of the files New Subtitles already lists by itself after the update,
  and a subtitle you checked or ignored stays as it was.
- **UI — A language chip in Edit Subtitles says its subtitle again after a filter hid it.** The tooltip
  of a chip beside a video names its subtitle, and it was empty once a filter had hidden the subtitle
  and shown it again.
- **Tasks — A failed run says its reason once on the Events page.** A run that an error stopped listed
  the same "Task failed" row twice, and one of the two did not name the run. It is one row of that run
  now.
- **Tasks — Add Titles Back to Media Manager says that Lidarr holds the artist.** An album you removed
  from Lidarr while its artist stayed was skipped with "Lidarr holds this title already", which was
  not true of the album. The task adds whole artists, so it now says "Lidarr holds this artist
  already".
- **Tasks — Write to Log File decides for a run you start in the browser.** The option did nothing for
  a run started in the browser, by a schedule, or by a trigger, which always wrote a log file. A run
  with it off now writes none, and its warnings and errors stay out of Tabularr's log, while the Task
  Monitor and the Events page still show them. Fifteen Find and Check tasks had the option off by
  default. They now start with it on, and the update turns it on in the presets and schedules of
  these tasks, so they keep their log files. Turn it off there again when you want none.
- **Tasks — A file beside a video that a task moves to the trash is recorded with its run.** Embed
  Subtitles moved each subtitle file it embedded to the trash without recording it, and Tabularr
  started Record Trash Moves afterward to do that. Each subtitle file is now listed with the run
  that moved it, where you can restore it. The same holds for an image that Write Artwork Files
  replaces or removes, and for a file that Rename Subtitle Files, Upload Subtitles, or Upload Files
  replaces.
- **UI — Edit Subtitles shows the lines of a subtitle track inside a WebM.** It could not
  find the track before, so it showed none of its lines.
- **UI — The preview plays a video without sound that it converts.** Such a video did not start when
  your browser needed it converted.
- **UI — The headings of Edit Title Tags have their space again.** This library stood right under the
  search box, and its icon nearly touched the words.
- **UI — A page full of new posters no longer leaves empty frames.** Tabularr fetches one new
  poster at a time, and a page gave up on a poster after asking three times, so Recently Added
  could show a few posters and empty frames for the rest until you refreshed it. Every page now
  keeps asking while Tabularr is busy or starting again, and shows the empty frame only when no
  source has the poster, or when the source that may have it does not answer Tabularr. The same goes
  for the Posters view, the detail panel, Metadata Matches, and the photos of people.
- **Tasks — Read Audio for Subtitle Checks says why it did not read a video.** Its closing line gave
  a dubbed video as the example whatever the reason was. It now counts the videos by their reasons,
  such as "Tabularr could not read the audio of 3 videos: 1 whose audio is only dubbed and 2 whose
  files were not found." New Subtitles and Sync to Audio say too when the video's file was not found,
  where they said that it changed since the last library scan.
- **Settings — Searching Settings for "recalculate" finds Recalculate Now.** The search now lists
  Library Statistics Refresh Interval, which holds the button.
- **UI — Setup's Summary opens Connections for a media server with no API key.** While the Media
  Server Matching line says that a connection has no API key, its button opens the Connections page of
  Settings, where the key goes, rather than the Metadata page.
- **UI — A title with no poster shows its icon in the middle of the frame on the Metadata Matches
  page.** The icon sat in the top left corner of a dark frame in Title Matching, Episode Matching, and
  Compare Providers.
- **UI — A person's photo shows sooner after its source was unavailable.** When Plex, Jellyfin, Emby,
  TMDB, or TVDB did not answer for a photo in the Cast tab, Tabularr showed the person's initials for
  six hours before it asked again. It now asks again after an hour, as it does for a poster. A source
  that answers that it has no photo is asked again after six hours, as before.
- **Library — The picture behind the library's name no longer disappears after it loaded.** When a
  background did not load and the media panel was drawn again in the first seconds, the band could
  drop the next title's picture as well, down to the placeholder or to no picture at all. It now
  shows the first picture that loads.
- **UI — New Subtitles rows no longer stay at Not read yet or Timing check waiting.** When the list
  was drawn again at the moment the page asked for its unread rows, the request was never sent and
  those rows waited until the page was reloaded. The page now asks again for every row that got no
  answer, and after a wait when the server answered with an error. Rows that cannot be read yet no
  longer keep the rows below them waiting. A subtitle that could not be read, such as one on a drive
  that did not answer, is tried again later by itself.
- **UI — The Alerts filter of New Subtitles finds a row by every alert it shows.** A row that waited
  for the subtitle tracks of its video, or whose subtitle could not be read just then, was only under
  Not Read while it showed other alerts too, such as Ads found or Long lines.
- **Tasks — Write Artwork Files writes posters from TMDB and TVDB.** With only TMDB or TVDB
  connected, Write Artwork Files wrote nothing, because it asked only media managers and media
  servers. It now asks TMDB and TVDB after them, as every page does, for posters, backgrounds,
  banners, and season posters, and saves each at its full size. When Sonarr, Radarr, Lidarr, or a
  media server that has the title does not answer, nothing is written in place of its image, and the
  result says that a source did not answer rather than that none has the image. Artwork Source lists
  TMDB and TVDB when they are connected, and lists only the sources you have connected.

- **Tasks — Write Artwork Files leaves an album one cover.** An album whose folder held a
  `folder.jpg` got a `cover.jpg` from Lidarr or a media server beside it, so the folder held two
  covers that could differ. With Existing Artwork Files set to Skip, a `folder.jpg`, `folder.jpeg`,
  or `folder.png` now counts as the album's cover and nothing is written beside it. Replace moves it
  to the trash and writes the new cover, and Replace When Different does so only when the pictures
  differ. The result also names each connection that did not answer, TMDB and TVDB included, and
  names the music file when the cover embedded in it could not be read.

- **Tasks — A run's card no longer says when it starts once it has started.** A run that waited for
  a later start, such as Compress Update Backups after an update, said "Starts at" on its card and in
  the task monitor's Run Info while it ran and after it ended. It now says it only while it waits.
- **Tasks — A queued run names the run it waits for.** On the Tasks page and in its Monitor
  window, a run that waits for another run says which, such as "Waiting for Rebuild File Added
  Dates #6000 to finish.", and the line follows the queue. It said "Waiting for a conflicting task
  to finish." without naming the task, and kept saying so after that task ended while the run still
  waited for an earlier run of its own task.
- **Tasks — Run Task names one file and one folder as "1 file and 1 folder selected".** The
  target line said "1 file in 1 folder selected", which read as a file inside the folder, for a
  file that is outside every folder you chose.
- **UI — The facts under a title in Title Matching stand on one line.** The runtime, the
  language, and the episode count sat a little higher than the TMDB, TVDB, and IMDb IDs beside
  them, and than the "No longer exists" mark of an ID, on every view of Title Matching.
- **UI — A percent sign or an underscore in a search matches only itself.** On the Events page and
  in the list of values a filter offers, `%` matched any text and `_` matched any one character,
  so searching for `%` listed every event.

- **Tasks — A task you start is never held by a run Tabularr delayed.** Starting a task from Run
  Task, or with a schedule's Run Now, while a run of it that Tabularr queued for later still waits
  no longer joins that run and waits with it. Your run starts when its turn comes.
- **Connections — A Plex link made from a label's number sends the label, not the number.** A link
  to a Plex label can be keyed by the label's number when it was made before Plex listed the label,
  such as from an imported settings file. Tabularr sent that number to Plex as the label's text, so
  each title got a new label named after the number. It now sends and reads the label by its name.
  Sync Title Tags also no longer takes the label for a new one when a label named after the
  number is left in Plex. On Automatic it made the label a second tag, and every title Tabularr
  then sent the first tag to got the second tag too, recorded as a change made in Plex.
- **UI — Setup says what Media Server Matching needs while no media server is connected.** The
  list of steps beside each step and the Summary say "Media Server Matching needs a media server",
  or name a media server that has no API key, as the Features step does, instead of calling the
  feature on. Your switches stay as you saved them. A library whose every folder is gone now adds
  one row to the Events page each time its scan comes due, not two.

- **UI — An install with only TMDB and TheTVDB reads as finished.** Work that needs a media
  manager or a media server now says so once, where it lives, and does nothing until one is added.
  On System Schedules, Get Recent Changes from Managers and Servers says "Needs a media manager or
  media server", runs nothing, and offers no Run Now, and its row shows its next run again as soon
  as a connection is added or turned on in any tab. Sync Title Tags applies your Auto Tagging rules
  and ends on a line about them rather than about apps. The Media Server Matching card of Metadata
  Matches says "Needs a media server" and has no button, the notification event Media Server Shows
  the Wrong Episode cannot be checked, and the Title Tags header counts the tags alone. A media
  manager or media server that is set up but holds no API key is named in place of "Needs", as Run
  Task names it. Setup names TMDB and TVDB where it spoke of your apps, and its Connections,
  Libraries, and Automation steps open with what they do without one. The Libraries step opens
  with Add Library, the server-only rows show what they need, and the First Scan step counts the
  files in the folders as the Libraries step did, within the time that step takes for one folder,
  so a slow network share no longer holds the step for minutes. A new install with no library no
  longer adds a warning to the Events page for each scheduled scan.

- **Connections — A tag Plex, Jellyfin, or Emby does not keep names a cause those servers have.**
  When a media server answers a tag change five times without keeping it, the Events line said an
  auto tagging rule there undid it, which only Sonarr, Radarr, and Lidarr have. It now says the
  title usually moved to another library section there since Tabularr last read it.
- **UI — A refusal in Edit Subtitles names every container its task takes.** Edit Subtitles said
  Edit Tracks changes MKV and MP4 files only, and that an embedded track's video must be MKV or MP4,
  while Edit Tracks also changes M4V files and the other track tasks also rewrite M4V and MOV files.
  Each refusal now names the containers its task takes.

- **Tasks — Edit Tracks' description names M4V files.** The Run Task list said Edit Tracks changes
  MKV and MP4 files, while it also changes M4V files.

- **UI — A New Subtitles row promises a clean only where Clean runs.** An SSA subtitle's row
  said how many advertisements Clean in Edit Subtitles removes, while Clean takes SRT and ASS
  subtitles only, so it now says the cleaner was not run on the SSA subtitle, and a row that names
  a format the cleaner does not take names the subtitle's own format rather than WebVTT.

- **Library — A media server that is turned off no longer dates a file.** A file's File Added date,
  which the file panel, the File Added column and its filter, and the API show, still counted the
  date of a Plex, Jellyfin, or Emby server that was turned off or deleted, while the file's title
  already left such a server out. It now counts only the media servers that are turned on. Turning
  a media server off or on, or deleting it, dates its files again in Rebuild File Added Dates, which
  the save starts in the background, and until that run reaches a file the file shows the date it
  had. The update dates again the files of a media server that is already off.
- **Settings — Turning a connection on or off no longer makes the save wait on a large library.**
  A save on the Connections page, in Setup, from an imported settings file, or from a restored
  backup that turned a Plex, Jellyfin, or Emby server on or off took up to 9 seconds on a library of
  700,000 files, because the save itself looked up every title the server holds. The save now
  records only the connection, and Rebuild Title Metadata, which the save starts in the background,
  looks up those titles before it works them out again.
- **Library — A title that no Sonarr, Radarr, Lidarr, or media server dates gets an added date.**
  Such a title takes the oldest modified date of its files, as a file without a media server's date
  already does. A library with only TMDB and TheTVDB now fills the Recently Added shelf of the
  library band, the Added and History charts of Explore Library, and the Title Added column, and
  their counts agree, where before they showed nothing. A date from Sonarr, Radarr, Lidarr, or a
  media server still comes first, while its connection is turned on: a connection that is turned off
  dates nothing, as it gives nothing else, so its titles take their date from the other sources or
  their files until it is turned on again. A file that Tabularr rewrites, such as with Edit Tracks,
  Embed Subtitles, or a conversion, leaves its title's date as it was, so a rewrite never makes a
  title look newly added. The update dates the titles already in your library.
- **Library — A title TMDB or TheTVDB matched by its name shows the year they give it.** With only
  TMDB and TheTVDB connected, a series or a movie whose folder names no year showed a dash in the
  Year column of the Media page while its title page showed the year, and the Release Year chart, a
  filter on the year, and the list of years a filter offers left it out. The Year column with its
  filters and sorting, the Posters view, the title page, Explore Library, both searches, the tag
  editor, the New Subtitles page, and the watch history now show the provider's year for such a
  title, and a search for its TMDB, TheTVDB, or IMDb ID finds it. The year and the IDs are not
  saved to the title until you confirm the match, so Bulk Rename, Rename Episodes, `.plexmatch`
  files, NFO files, and what Tabularr sends to your apps keep using only a year from a confirmed
  match, an app, or the folder name.
- **Library — A release date TMDB or TheTVDB gives through a match on a title's name is not saved
  to the title.** Such a match, which nobody confirmed, gave the title its release date while it gave
  no year, so an NFO file got a `<premiered>` date with no year beside it, and Bulk Rename's
  `{title.release_date}` field held a date while `{title.release_year}` was empty. A title whose
  TMDB and TheTVDB years differ also showed TheTVDB's year beside TMDB's date. The date now stays
  off the title until you confirm the match, as the year does, and the Release Date column with its
  filters, sorting, and styles, the Posters, Tree, and Folder views, and the title page show the
  date of the provider whose year they show. The update takes such a date off every title at the
  next library scan or the next run of Prune History and Logs, while a date from a confirmed match,
  an app, a media server, or an NFO file stays. An NFO file Tabularr wrote before the update keeps
  the date until you confirm the match and Write NFO Files writes it again.
- **Library — A title whose only match is one TMDB or TVDB found by searching its name gets no file
  written from that guess.** Write NFO Files, Write Artwork Files, Rename from Template, Bulk
  Rename's Template mode, Rename Title Folders from Template, and Rename Files to Episode Order
  leave such a title's files as they are, because a wrong guess written into a file name or an NFO
  file reaches Plex, Jellyfin, Emby, and Kodi. Each file's row says that the match must be
  confirmed first, in Metadata Matches, in the Edit menu of the title's right-click menu, and the
  Bulk Rename dialog shows the same on the file. The Files on Disk panel of such a series' Episode
  Matching card offers no rename and says under Not possible that the match must be confirmed
  first, and where, and so does Reorder Files for a series no media manager manages. The Metadata
  Matches dialog has a Confirm button beside a provider matched by search, which confirms that
  match, and the title's files are written again from that click on. The pages still show the plot, the genres, the
  cast, the episode titles, and the artwork such a match gives, and a title an app, a media server,
  an NFO file, a folder ID, or a confirmed match names is written as before.
- **UI — Posters show on every page when TMDB or TheTVDB holds them.** On an install whose
  only artwork came from TMDB or TheTVDB, every poster on the Metadata Matches lists was a broken
  image, while the Posters view and the title page showed the same posters. Every page that shows
  a title's poster, banner, or backdrop, a season's poster, or an episode's still now takes it from
  the same place, so it shows the image of Plex, Jellyfin, Emby, Sonarr, or Radarr where one holds
  it and the image of TMDB or TheTVDB where none does. A series Sonarr holds without a poster, and
  a title whose Plex does not answer, show the image of TMDB or TheTVDB too. The library band's
  backdrop can be a title whose only wide image comes from TMDB or TheTVDB, from the first look
  after the update, because each library's statistics are computed again then. The Posters view also
  reads its posters in a fixed number of database reads whatever the number of titles, rather
  than several for each title.
- **UI — A picture that did not load because its source did not answer shows again an hour
  later.** When Plex, Jellyfin, Emby, Sonarr, Radarr, TMDB, or TheTVDB did not answer the first time
  Tabularr asked it for a title's poster, banner, or backdrop, a season's poster, or an episode's
  still, the picture stayed empty for six hours, even after the source answered again. Tabularr now
  asks again an hour later.
- **Connections — A tag removed in Plex, Jellyfin, or Emby no longer comes back.** Removing a tag
  in one media server took it off here and in the other servers, and the next sync put it back
  in all three, because Tabularr could not tell who had removed it. The removal now stays, here and
  in every server.

- **Library — A library scan removes the files an upload left when Tabularr stopped during it.**
  An upload writes each file into the hidden `.tmp` folder of the destination first, and when the
  server or the upload's task stopped before the upload finished, those files stayed there, as
  large as the part of the file that had arrived. A library scan now removes them once the upload
  has written nothing to any of its files for a day, and it leaves alone every file of an upload
  that is still running or whose task still waits in the queue.
- **Performance — The background runner gives its memory back when it has nothing to do.**
  Idle Memory Release and Release Cached Memory reached only the web workers, and the background
  runner kept the memory its work had grown until it restarted itself about once a day. With Idle
  Memory Release on, once nobody has used Tabularr for the time set in Idle Timeout, the runner now
  empties its cache of library data as soon as no task runs, and when it still holds much more
  memory than when it started, it restarts, as the web workers do, which gives that memory back to
  the system.
  Release Cached Memory does the same when the runner has nothing to do. A task that waits in the
  queue during the restart runs once, and a schedule that falls due then starts on time.
- **Processing — Fix Subtitle Files reads a subtitle's language from its own file name.** It gave a
  subtitle file named for another language, such as `.de.srt`, the repairs of English letters that a
  scan misread, such as `l'm` to `I'm`, when its text read as English, and a file named `.en.srt` or
  `.enm.srt` got them only when its text read as English, because the fixer read the name of the
  working copy, which names no language. Fix Embedded Subtitles already read each track's language.
- **Tasks — A failed run protected by a safety policy whose name has a dot shows why it failed.**
  The Task Dashboard row of a run in which files failed shows the most common reason in place of
  the counts, and a run whose sentence named a policy such as "Keep v2.0 files" showed the counts
  instead.
- **Library — Rename Title Folders to Match Media Manager no longer moves a folder while one of its
  files is in use.** Every file of the title, the ones outside the run's selection included, is
  checked for use before Sonarr or Radarr is asked, and a file in use defers the whole title with a
  reason that names the file. Retry Deferred moves it once the file is free.
- **Library — Rename Title Folders from Template writes a year only once.** A folder format that adds
  the year to a title that already ends in it gave a name such as `Ghosts (2019) (2019)`. Rename Title
  Folders to Match Media Manager already wrote the year once, and both now do.
- **Library — A scan or Get Latest says when Plex, Jellyfin, or Emby did not answer part of its
  read.** The run kept what that part held and read the library again next time, but its result
  said only how many titles it refreshed, and the Task Monitor showed it as a clean run. The result
  now says how many pages the server did not answer, and the run ends with a warning.
- **Connections — Edit Title Tags' Save sends a newly linked tag to as many titles as its line
  says.** When other tag changes were already waiting to be sent, Save sent those first, so fewer
  titles got the newly linked tag at once than the line under the section promised, and when one
  Save linked two tags, the second got none. Save now sends each newly linked tag first, to this
  title and up to 500 others, and the waiting changes follow.
- **Settings — To review on the Tags page says which connection each new tag comes from.** With
  All chosen, two connections that offer a tag of one name, such as Jellyfin and Emby, showed two
  rows that read the same, so you could not tell which one Import or Skip acted on. A Connection
  column now names each row's connection. With one connection chosen, importing or skipping its
  last row left no connection chosen and said that no connection tag waited while another
  connection's tags still did; the connection now stays chosen with 0, and the list says that no
  tag of it waits.
- **Connections — Set Episode Order says what the server shows once its card stops saying
  Updating.** Where the read a minute after the change found the server still showing the same files
  as before, the run's closing line and toast name those files, as the card and Set in Media Servers
  do, rather than saying the server is still applying the order. A run that stops early, because
  another Set Episode Order waits, it was canceled, or its time ran out, has Finish Media Server
  Reads read the series a minute after the change, as its line says, not 90 seconds after it. While
  the run reads the series, an open card says Updating without a reload, in the tab that started the
  run too, and its tooltip names the run's next read.
- **UI — Closing the dialog of the files a server shows wrong puts the focus back on the cell that
  opened it.** Closing the dialog opened from the Jellyfin or Emby cell of a card left the focus on the
  Plex cell.
- **Connections — A series that Plex gave a new ID costs one check, and the Set Episode Order dialog
  says what the check finds.** A series Plex moved to another show had Plex's list of its order read
  again at every sync of Plex. Tabularr now keeps what the check found and reads the
  list again only when Plex gives the series another ID, when the episodes TMDB or TVDB lists for the
  series change, or after a week. The Set Episode Order dialog reads the list
  itself and says whether the new ID is another show, the same show that the next sync takes, or that
  Tabularr could not check and why, where it said the series matched another show even when the check
  had failed. An Episode Matching card says that the series matches another show only once a sync found
  so. A failed check is a warning on the Events page.
- **Library — A file Sonarr manages is on the episode Sonarr has it on, whatever number its file name
  holds.** Where Sonarr keeps a release's own file name and a file was imported onto another episode,
  Tabularr placed the file on the episode its name numbers. Tabularr now keeps which file Sonarr has
  on each episode, a database update that the next Get Latest from Media Managers fills in, places
  the file on Sonarr's episode, and offers Rename in Sonarr for a file whose name numbers another
  episode than the one Sonarr has it on. Reorder Files shows such a file on Sonarr's episode too. A
  Plex, Jellyfin, or Emby server that shows the file as the episode its name numbers is no longer
  counted as showing it right. While Rename Episodes is unchecked in Sonarr, Rename in Sonarr says
  that Sonarr keeps the file names, rather than that it renames the files.
- **Connections — A media server's cell counts the same files as the dialog it opens.** The dialog
  listed each subtitle file beside a video as a file the server misses. A file of two episodes, which
  Jellyfin and Emby show as one, counted as a missing episode in the cell, while its dialog said that
  the file is not in Sonarr. An episode that Jellyfin shows as "Episode 1" with its air date counted as
  missing in the dialog. Each now counts the same in both, and the dialog says why Tabularr cannot
  check a file of two episodes. Two files of one episode count as two in both. Emby showed the second
  one as missing, because Tabularr asked Emby in a way that leaves it out. An episode that Jellyfin
  shows with no ID, no air date, and no title of its own is not known in both.
  A file the server lists and has matched to no episode is now called not matched in both, such as
  "7 not matched", and missing only means a file on disk that the server holds no episode of. After
  Sonarr moves a series to another library folder, the files the server still lists at the old folder
  read Not on disk in the dialog and no longer count in the cell as not known.
  Write .plexmatch Files counts the same files, so it now also gives the right episode to a file that
  Plex plays as a second version of another episode, such as one of two episodes that aired on one day
  and are named by that day.
- **Connections — Get Latest from Media Managers finishes normally when Sonarr, Radarr, or Lidarr does
  not have a title.** One such title ended every run with errors, as "1 could not be refreshed". The
  closing line now says how many titles each connection does not have, such as "3 titles are not in
  Sonarr", which it never said of Lidarr, and the log names them. The run still finishes with errors when
  a connection did not answer or Tabularr could not save what it read. When Sonarr or Radarr has none of
  the titles it was asked about, none of the titles in a library folder of at least ten, or none of the
  titles it manages, but its own list holds them by their TheTVDB or TMDB ID in another folder, the
  line and a warning on the Events page name that folder as Sonarr or Radarr shows it, such as "Radarr
  has the 12 titles in /media/Kids under another folder, /movies/Kids", and say to check its path
  mappings, and the titles stay managed by it. Where Sonarr or Radarr holds such a title by a new ID, as
  after its database was built anew, Tabularr lets go of what it showed of the title's files, episodes,
  and seasons from that connection, because those IDs may name another title's files there, until a
  sync with the right path mapping reads them again. When its
  list does not hold them, because nobody added them there or they were deleted there, no path mapping
  is named and they count as any title it does not have. When none of them has such an ID, and for
  Lidarr, the line and the warning say a path mapping is the usual cause. A series or movie that Sonarr
  or Radarr does not have but finds by the ID in its folder name is no longer shown as managed by it, and
  Add Titles Back to Media Manager still adds it back the way it was. A connection that
  could not be asked in the run no longer counts as having been asked about the whole library.
- **Library — A renamed file moves to the episode its new name gives.** Rename in Sonarr could leave a
  file on the episode of its old name, so a file renamed from S01E02 to S01E03 still counted under
  S01E02 on its Episode Matching card and in the Media Table. Every rename now moves the file to the
  episode of its new number, whether Sonarr, Tabularr, or you renamed it. Its File History, the
  subtitles renamed with it, and the episode you chose for it go along, and another version that keeps
  its name stays where it is. Rename from Template and Write NFO Files use the episode a file is on when
  they come to it, also when a read of Sonarr moved it after the run began.
- **Library — Each file is on the episode Sonarr has it on, in the whole app.** A file whose name says
  S01E02 that Sonarr has on S01E03 was right on its Episode Matching card, while the Media Table showed
  Episode 2, Rename from Template named it as S01E02, and Write NFO Files wrote the title of S01E02 into
  its NFO file. Every read of Sonarr now puts each file on Sonarr's episode, whatever its name says, and
  its File History, its subtitles, and the episode you chose for it go along. A file that replaces it
  under the same name stays there. A file that Sonarr does not have, or that you renamed since Sonarr
  last read it, goes by its name. The first Get Latest from Media Managers after the update puts your
  whole library right, and **Settings → Libraries** offers to run it.
- **Library — A daily episode named by its air date is on its episode when Sonarr has it.** Tabularr
  reads no episode number in such a file name, so the file was on no episode. It is now on the episode
  Sonarr has it on. For a file that it finds before Sonarr has it, Tabularr asks Sonarr again an hour
  and a day later. The dialogs of the *In Plex*, *In Emby*, and *In Jellyfin*
  columns of an Episode Matching card give its air date in place of S01E00, and the episode title its
  file name gives. That title also counts for its match, and the card offers Rename in Sonarr when
  Sonarr has another title for the episode.
- **Connections — Set Episode Order says only what Tabularr checked of a new Plex ID.** A run said that
  Plex now matches a series to another show when Plex had only given the series a new ID, which it also
  does for the same show. It now says that the ID is new and that the next sync checks it, and it names
  another show only once a sync found one. For a series of which Tabularr knows fewer than three
  episodes, no sync can check the ID, so it says that and to look at the series in Plex.
- **Connections — The result of Set Episode Order names only the reads still to come.** After the read a
  minute after the change, it still said that Tabularr reads the series again within a minute. It now
  says 5 and 15 minutes after the change, and then 15 minutes.
- **Connections — The .plexmatch Files panel waits while Plex applies an order.** It offered hints for
  the files Plex showed wrong before the change. It now says Not yet with the reason, and offers Write
  .plexmatch Files again once the Plex cell no longer says Updating.
- **UI — No text says that an episode order fits a series.** Compare Providers, Set Episode Order, and
  two error messages now say which files are at their own episode numbers instead. The notes of
  Compare Providers also said that Tabularr reads only some of the orders, which is no longer so. They
  now say which orders the page compares.
- **Tasks — A task run lists each file once when the file left its path and came back.** After a
  title folder was renamed and renamed back, or a file was moved away and back, the Task Monitor
  listed the file's old record as skipped and the file again at the end of the list with its
  result. The run now lists the file the library holds at that path, once, with its result.
- **UI — The download box of the Updates section no longer touches the card's top edge.** While an
  update downloads and once it is downloaded, the box at the top of the Updates card sits as far
  from the card's top edge as from its sides.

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
  a million files.** On 1,072,115 files and 4 cores, the Media Table answered 144 seconds after the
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
- **Performance — The Posters view after a file changes takes a tenth of a second on a library of a
  million files.** Tabularr brings the Posters view up to date from the files that changed since the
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
