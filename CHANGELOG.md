# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow the standard in
[docs/VERSIONING.md](docs/VERSIONING.md).

## [Unreleased]

### Before You Update

- **Processing — For Every New Subtitle now checks every new subtitle against the audio.** Check New
  Subtitles Against the Audio is For Every New Subtitle unless you changed it, and it used to check
  only a subtitle whose timing check had nothing to compare with or could not say. After the update,
  Tabularr reads the audio of more videos in the background, one video at a time and never during a
  library scan, the videos of the subtitles already on the New Subtitles page included. To check
  only the subtitles you ask for, set it to When Asked on the Scanning settings page.
- **UI — Auto-expand Columns is on unless you turned it off.** If you never changed it, the media
  table's Auto and Fit Content columns fit their rows after the update, and the table opens a
  little more slowly. If you turned it off, it stays off. The switch is under Display in the media
  table's options menu.
- **UI — Folder rows no longer show their values unless you turn them on.** Show Folder Values is
  off by default now, so if you never changed it, Folder View shows each folder row's name alone
  after the update. Turn on Show Folder Values in the Folder View group of the media table's
  options menu to see the values again.
- **Library — Shorten Long Paths for Windows forgets how many words it kept.** *Fewest Words Kept in
  the Title* and *Fewest Words Kept in the Show's Title* are now *Fewest Characters Kept in the
  Title* and *Fewest Characters Kept in the Show's Title*, with 12 characters of the episode's or
  the movie's title and 20 of the show's title by default. A saved run, preset, schedule, or
  trigger that set a number of words takes these defaults, because a count of words is no count of
  characters, so set the new options again where you changed the old ones. One that keeps 20
  characters of the title takes 12, and one that keeps another number keeps it. With the
  defaults, more files may fail than before, because a title keeps more of itself, and *Shorten the
  Title Folder* can make room for them.
- **Deploy — On a Mac that runs Tabularr's server with Homebrew, update it with Homebrew too.** The
  Mac app opens only a server that carries Tabularr's signature, and a Homebrew server from
  0.1.0-beta carries none, so run `brew upgrade tabularr` in Terminal when you update the Mac app.
- **Processing — Split Multi-Episode Files no longer splits a file whose cut nothing confirms unless
  you allow it.** A saved run, preset, schedule, or trigger of the task with Allow Unconfirmed Cuts
  off now skips a file with no black screen or chapter mark near a cut, where it used to cut the
  file at the exact half and hold the parts in Staged Files. To keep splitting such files, turn on
  Allow Unconfirmed Cuts, under Advanced in the task's options, and keep Auto-accept Output off when
  you want to check the parts before they replace the original.
- **API — The health status can read not_checked.** `GET /api/v1/system/health` and the dashboard
  summary answer `not_checked` when no problem was found but a check of Settings → Status could not
  run, and the summary adds a `notChecked` count. A Homarr tile set up from the 0.1.0-beta guide
  shows that status as a red Error, and an Uptime Kuma monitor or a Home Assistant automation that
  expects `ok` alerts on it, so paste the Homarr block again from its guide, and add a
  `not_checked` line to the remap of a Homepage or Dashy widget.

### Added

- **UI — Choose Episodes is where you choose the episode a file holds.** It lists the files Sonarr
  does not manage that Tabularr is not sure of, each with the list Compare Episodes used to have,
  Change, Add an Episode, and Clear My Choices. Choose Episodes beside Compare Episodes on an
  Episode Matching card opens it while such a file waits, as do the buttons under the list of the
  files a media server shows wrong, and it changes no order.
- **Library — Every series is matched to its episodes again after an update that changes how
  Tabularr matches.** Rebuild Episode Matches starts by itself in the background, matches a few
  series at a time from what Tabularr already stores, and asks no provider or server anything, so
  each Episode Matching card, its media server cells, and its warnings show what the new version
  answers without waiting for a scan of the series. It pauses for a library scan and goes on where
  it stopped, also after a restart.
- **UI — Choose Episodes is where you choose the episode a file holds.** It lists the files Tabularr
  is not sure of in the order a media server shows the series in, each with the list Compare
  Episodes used to have, Change, Add an Episode, and Clear My Choices. The buttons under the list of
  the files a media server shows wrong open it, and it changes no order.
- **UI — A dialog lists the files a media server shows wrong for a series.** A server's count on an
  Episode Matching card, such as "21 wrong" or "1 missing", and the server's line in the card's note
  open it over the page, under a title such as Files Jellyfin Shows Wrong, rather than leaving the
  page for Media Server Matching. It lists each of those files with what the server shows for it,
  and says what puts them right where Tabularr knows. It reads that one series from that one server
  and changes nothing, and closing it leaves the card, the scroll, and the filters as they were.
- **UI — Rename in Sonarr renames the files named for other episodes than Sonarr has them under.**
  The Sonarr panel under the order Sonarr uses on an Episode Matching card opens it, beside Open in
  Sonarr. It lists each file with its name now over the name Sonarr would give it, as Bulk Rename
  does, in a dialog as wide as the names, and Rename starts Rename Files in Media Manager on those
  files alone. On Sonarr 4, the card's Used By now puts Sonarr on TVDB
  Aired, the only order Sonarr 4 knows.
- **UI — The Set Episode Order dialog names another Plex server that reads the same .plexmatch file.**
  Setting an order in Plex empties the .plexmatch file Tabularr wrote for the series. When another
  connected Plex server reads the same folder, the dialog now names that server and says that it then
  shows those files as the wrong episode.

- **Docs — The website's home page shows Sync to Audio under New Subtitles.** A row says what Sync to
  Audio in Edit Subtitles does, beside a picture of a real check that moves every line of a subtitle
  22.2 seconds earlier to where people speak.
- **UI — Each change label of a row in Fix says what changed the cue.** Point at a label such as
  *Rewritten*, *Removed*, or *Retimed*, or move to it with the Tab key, and a tooltip gives one
  sentence for each rule that changed that cue, such as "Repair Text Errors closed an italic tag the
  cue opened and never closed." A cue whose Before and After look the same now says why it changed.
- **UI — Label in Edit Subtitles lists the cues of the subtitle you pick.** Under the rows, a list
  shows the number, start time, and text of each cue of the first row, or of the row you click, so
  you can read a subtitle before you set its language. The list changes nothing.
- **UI — Fix writes Empty on the Before side of a cue that shows no words.** A cue that holds
  nothing, only spaces, or only tags a player hides used to leave its Before side blank.
- **Docs — The website's home page has a section on the tracks inside each file.** It comes before
  the section on what every service knows, and shows the Media Tracks column preset on a library of
  movies, each with its own audio formats and languages and its own subtitle languages, with the
  format, channels, language, and default and forced flags of every audio track and the title,
  format, and language of every subtitle track. It says that Tabularr reads each file once, so a
  sort or a filter over the whole library reads no file again, and that Edit Tracks manages what a
  filter finds across a whole season.
- **UI — Each icon in the Used By column of a season table opens the series in that app.** Sonarr's
  icon and each Plex, Jellyfin, and Emby server's icon open the series' page in that app in a new
  tab, and Tabularr's opens the series in Tabularr. Its tooltip still says why the app uses the
  order and adds where a click goes. An app with no address keeps a plain icon.
- **UI — Sync to Audio says how sure it is in a word.** The How Sure fact and the column of the
  parts table say Sure, Fairly sure, or Not sure, instead of how many times better the best place
  is than the next, and the tooltip gives that figure with the one Tabularr needs. Fairly sure
  asks a person to check a few lines first.
- **UI — The strip of Sync to Audio plays the video and finds the line.** A click on a row of the
  strip plays the video from that point and scrolls the lines to the line there: Before the Sync
  finds a line by its current time and After the Sync by its new time. Each row shows the time
  under the pointer, works from the keyboard with the arrow keys, Home, End, and Enter, and stays
  at the top while the lines scroll.
- **Processing — Sync to Audio keeps every line.** Keep Every Line, in the step and as an option
  of Retime Subtitle Files and Retime Embedded Subtitles, on by default, keeps the lines the check
  would take out, each moved with the lines around it and shortened only where it would run into
  the next. A line of a scene the video does not have, which has no place between the lines around
  it, is kept after the line before it and shows for its own length, and the lines of such a scene
  follow one another, so they show one at a time. Its row is marked, and its Take Out button takes
  it out. With the option off, a row the check takes out has a Keep button, which keeps that one
  line.
- **UI — Sync to Audio says how much of the audio it has read.** While the check waits, the step
  says the check reads the whole video file once, which can take a few minutes for a long video, and
  says how many minutes it has read as it reads them, in a sentence such as "It has read 4 of the
  video's 11 minutes."
- **Settings — Check New Subtitles Against the Audio says what a check costs.** Its note says each
  check reads the whole video file once, which can take a few minutes for a long video and keeps the
  processor and the drive busy while it runs, and its description says it checks a new subtitle
  against the audio track.
- **Tasks — A script task can mark itself as reading connections.** `ReadsConnections` joins the
  script tasks' public set, so a script task that reads Sonarr or Radarr through
  `MediaManagerFiles` opens its message, as the built-in tasks do, with one sentence that names
  each media manager it could not read, with why.
- **UI — New Subtitles says May be forced on a subtitle with so few lines that it may be a
  forced subtitle nobody marked as one.** Tabularr compares its spoken lines with another subtitle
  of the same video in its language, and when there is none, with the length of the video, and the
  alert takes the place of Stops at, which pointed the wrong way for such a subtitle. Its tooltip
  says what was counted, and pressing it opens Label in Edit Subtitles, where you mark the subtitle
  as forced. The Alerts filter lists it as May Be Forced.
- **UI — New Subtitles says Lines missing on a subtitle with no lines for a minute or more where
  another subtitle of the same video in its language has many.** The label adds up how long those
  parts last, and the tooltip names the longest of them with their times. The part after the last
  line never counts. The Alerts filter lists it as Lines Missing. Read New Subtitles reads every
  listed subtitle again after the update, so the rows it read before get both new alerts.
- **UI — The New Group and Edit Group dialogs on the Title Tags page show what the group will look
  like.** A Preview row shows the group as the list of groups on the left of the page shows it,
  with its icon or color and its number of tags, beside the chip of a tag that follows the group's
  color and icon. Both change as you type the name and pick the color and the icon, and when the
  tag editor's New Group opened the dialog, the chip carries that tag's name. The dialog is also
  640 pixels wide in place of 900, so its colors and icons no longer leave half of it empty.
- **UI — A tag can be dragged onto a group from every view of the Title Tags page that lists
  tags.** Local only, Archived, and a connection's page, in its Imported and All lists, now drag a
  tag onto a group in the list on the left, as All tags, Ungrouped, a group, and the Media Panel
  views already did. On a connection's page, a checked row drags the tags of every checked row with
  it. A connection tag that is not linked to a tag here has nothing to drag.
- **Tasks — Staged Files lists the subtitle files a split cut for each part.** The Outputs panel
  of a Split Multi-Episode Files row lists the subtitle files cut for each part under that part,
  by file name, or by the path from the part's folder when the subtitle is in the part's own folder
  in `Subs`, so you can see them before you accept the split. A subtitle file that cannot be cut at
  the parts, such as a MicroDVD file, gets a sentence that says it goes to the trash with the
  original.

- **Settings — The Web Server section says how many web workers and PHP threads Tabularr is
  running now.** When a saved number differs from the one the running server started with, a
  sentence under the setting says so, such as "Tabularr is running 2 web workers now, and runs 16
  after it restarts." It appears as soon as the number is saved, and after a hand edit of
  `config.json` too, and it is gone once Tabularr has restarted with the new number.

- **Processing — Tabularr can read the audio of a video for a subtitle check.** One FFmpeg read
  keeps how loud the voices of one audio track are a hundred times a second, from the center
  channel of a surround track, where films put the dialogue, or from a mix of every channel of a
  stereo one. A sync to come compares it with the times of a subtitle's lines, so it needs no
  speech recognition. A read takes from about 10 to 30 seconds for each hour of audio, and about
  two minutes for each hour of a Dolby TrueHD track, whose decoding is the slow part.
- **Processing — The speech is read from the audio track in the original language.** Tabularr
  picks the track in the language TMDB or TVDB gives as the original one, so a Japanese anime is
  read from its Japanese track behind an English dub that plays first. When the original language
  is not known, it picks the track in the subtitle's language. It never picks a commentary or a
  track that describes the picture, and it says so when every track is a dub in another language.
- **Processing — Each video's speech profile is kept, so its audio is read only once.** Tabularr keeps what it
  read in its runtime database, about 255 KB for each hour of audio, and gives it back only while
  the file is unchanged on its drive. Prune History and Logs drops a profile no sync used for 90
  days, and drops the ones used longest ago first when all of them take more than 1 GB.
- **Processing — Read Audio for Subtitle Checks reads the audio a check asks for in the background.** The
  new system task reads the videos one at a time, the one asked for last first, and stops and
  waits while a library scan runs.
- **Processing — Tabularr can line a subtitle up with the audio of its video.** From a video's
  speech profile, Tabularr finds the shift and speed that put a subtitle's lines on the speech,
  without speech recognition. Where a cut, an ad break, or a second disc moved part of the lines,
  it splits the subtitle into pieces that each move alike, and it takes out the lines of a scene
  the video lacks and lists them by number. A subtitle for part of the video, such as one disc of
  two, is lined up when its place is clear, with a note that it covers part of the video. A
  subtitle that is already in sync is left as it is. When no answer is clear, such as for another
  video's subtitle, it refuses and says why. The signs,
  karaoke, and drawings of an ASS file are left out of the search, and a change can move the lines
  of an ASS file stored by style, whose lines of one stretch are scattered through the file.
- **Processing — A subtitle sync can move each stretch of a subtitle by its own offset and speed.**
  The sync tasks and Edit Subtitles write a change in parts, so the lines after an ad break or on a
  second disc move apart from the lines before, and a line of a scene the video lacks is taken out.
  A line never runs past the start of the next part. Picture subtitles take part too: PGS keeps
  each picture whole, and VobSub moves when each picture shows.
- **UI — New Subtitles checks a subtitle against the audio of its video.** When the timing
  check finds no other subtitle to compare with, or cannot say, Tabularr listens to the video and
  the row's Audio Sync alert says how far the lines are off. Check Against Audio asks for a check of one row,
  and Sync to Audio opens the step that writes it. A row whose timing looks wrong while the checks
  are off links to the setting.
- **UI — Edit Subtitles has a Sync to Audio step.** It shows what the check found, a strip
  of the speech and of the lines before and after the sync, each part with a Check button that
  plays it, and the lines taken out by number. The video shows the subtitle before or after the
  sync. Speeds to Try chooses which frame rate changes the check tries, and Sync stays off until
  the check has an answer that changes something. When the check refuses, it says why and offers
  Basic Sync, Ask Bazarr to Sync, or another audio track, such as Use the Spanish Audio Track.
- **Settings — Check New Subtitles Against the Audio.** It chooses when a new subtitle is checked:
  For Every New Subtitle, which is the default, When Asked, or Off. A check reads the whole video
  file once, so Tabularr checks one video at a time and never during a library scan. The setting is
  on the Scanning page and on the Features step of Setup. While List New Subtitles is off, Tabularr
  checks nothing by itself, whatever this setting and the Bazarr setting say.
- **Performance — The audio of a video is read at low priority.** FFmpeg reads the audio under
  `nice` 10 on Linux and macOS, and under `ionice` best-effort level 7 on Linux when it is
  installed, and at below normal priority on Windows, so the read gives way to playback and to
  everything else on the machine. A Tabularr that already runs lower keeps FFmpeg as low as itself.
- **Settings — Subtitles from Bazarr can be checked and synced to the audio.** Check Subtitles from
  Bazarr Against the Audio, on by default, checks each subtitle Bazarr downloads. Sync Subtitles
  from Bazarr to the Audio, off by default, syncs one the check lines up clearly before anyone
  looks at it.
- **Tasks — Retime Subtitle Files and Retime Embedded Subtitles can sync to the audio.** The
  method Against the Audio lines each subtitle up with the audio of its video. A subtitle the
  audio does not line up clearly is left as it was, and the run lists it with the reason. Its
  Audio Track menu starts with the track in the film's original language and then lists the tracks
  by their position, and Speeds to Try chooses which frame rate changes it tries.
- **Connections — Rename from MediaInfo gives a renamed file its new quality in Sonarr or Radarr.**
  When a file's new name carries a quality, such as SDTV, and the Sonarr or Radarr that holds the
  file has another, the task sets the new quality there after the rename, so a rename in Sonarr or
  Radarr no longer puts the old quality back in the name. It does so only when Allow Changing File
  Qualities, a new permission under Sonarr Permissions and Radarr Permissions that is off until you
  turn it on, allows it. A dry run lists the quality it would set for each file, and a run lists the
  quality it set or why the file keeps its quality.
- **UI — A click on a task's chip in the media table says what the task did to that file.** The
  chip in a row's status lane opens a small card beside it, which names the task, says when the run
  ended, and says in plain words what the run did to that file: its old and new name when the task
  renamed it, or why the task left it, could not change it, or failed on it. The card's Open the
  Task Log link opens the run's log, which the click opened before, and the chip's hover text ends
  with "Select to see what the task did."
- **UI — A filter on a year can count back from this year.** A year field, such as Release Year or
  a media server's Year, takes this year, last year, or a number of years before this one, such as
  5 years ago, in a filter, a style, and a tag rule, so a filter of recent years keeps up with the
  date. The value's list in the filter and style builders offers these first, each with the year it
  stands for today. The Recent Movies template, which found movies from 2020 on, is Released in the
  Last 5 Years and counts back from this year, and a filter preset saved from it and never changed
  takes the new name and rule when Tabularr updates.

- **UI — The lists of Compare Episodes are Tabularr's own.** The box that picks the order and each
  file's lists of episodes are Tabularr's own lists rather than the browser's, and a file's list has
  a search field over the order's episodes.
- **Settings — Specials Shown as Another Episode lists the specials a media server shows wrong.**
  The new setting in the Title Matching section of Settings, Metadata lists each special that Plex,
  Jellyfin, or Emby shows as another episode, as Shows Another Episode does for a regular episode,
  in Media Server Matching, on the series' Order tab, and in the Media Server Shows the Wrong
  Episode event, and the series' card under Episode Matching counts them. A special counts only
  when Tabularr is sure which special the file holds and the server's episode ID, name, and date all
  disagree with it. A series whose only wrong file is a special stays under Matched, because no
  episode order fixes a special. It is off unless you turn it on, and while it is off no special
  is listed.
- **Tasks — Fetch Other Orders fetches the episode orders of the whole library.**
  The new Fetch Other Orders task, under Run Task, fetches the episode orders TMDB and TVDB offer
  for every series whose orders Tabularr does not hold yet. Tabularr runs it once by itself in the
  background after an update from 0.1.0-beta, so the series a scan found before the update get
  their orders too, and the task list shows the run. On a library of about 10,900 series it sends
  about 49,000 requests over about 45 minutes, so go on using Tabularr while it runs. It asks only
  the providers whose connections are on, a run that its time limit stops leaves the rest for the
  next run until every series is done, and a new install never runs it. A series that TMDB or TVDB
  did not answer for keeps that run owed, its closing line says how many series wait for which
  provider, and Tabularr asks them again by itself after a wait until every series has had an
  answer. A series whose orders Tabularr holds costs no request.

- **UI — Each TMDB and TVDB order on an Episode Matching card has its provider's mark.** In the
  Episodes in Each Season column, a name that starts with TMDB, such as TMDB Aired, has TMDB's
  small square logo before it, and one that starts with TVDB has TheTVDB's, so the two providers'
  orders can be told apart at a glance. The mark fits in the line, so no row is taller.
- **Tasks — Find Tracks Longer Than Video can compare audio or subtitles alone.** Its new
  Tracks to Compare option offers Audio and Subtitles, Audio, and Subtitles. With Audio, a long
  subtitle track never lists a file, and with Subtitles, a long audio track never does, and the
  library search, the per-file check, and the No duration to check tags all follow the choice.
  Audio and Subtitles is the default, so a schedule, a trigger, or a preset that does not set
  the option lists the same files as before.

- **Connections — Sync Title Tags reaches Jellyfin and Emby.** Title tags link to the tags of
  Jellyfin and Emby as they link to Plex labels, so a tag you add in Tabularr reaches the movie or
  series on the server, and a tag added on the server comes into Tabularr when it syncs. Each server
  has a card on the Title Tags settings page with the same Off, Review, and Automatic modes, and
  the Edit Title Tags dialog shows a section for each. A tag the server holds already is written
  in the server's own spelling. Jellyfin's tags include the keywords it reads from TMDB, so set
  the connection's Tags to Only Matching before you set its Mode to Automatic.
- **Connections — Jellyfin and Emby bring cast and crew with their photos.** Get Latest from
  Jellyfin and Get Latest from Emby read the actors, with their characters and order, and the
  directors, writers, and producers of each movie and series, and the Cast tab shows them with the
  photos the server holds. A plain scan fills in a title that has no cast yet, and Scan & Update
  reads the cast again. Each server's cast stays its own, so turning a server off or clearing its
  data removes only the cast it brought.

- **Processing — New Subtitles works out each subtitle's alerts in the background.** Once a
  subtitle is listed on New Subtitles, whether a scan, the folder watcher, Bazarr, a task, or List
  Existing Subtitles listed it, the system task Read New Subtitles reads it, ten at a time and the
  newest first, so the page already shows its alerts when you open it. An open page draws each row
  again as soon as the task has read it. The task never runs while a library scan runs, and it
  does not count toward the most tasks that run at once.
- **UI — New Subtitles has an Alerts filter.** A menu after Language narrows the list to one kind
  of alert, such as Reads as Another Language, Ads Found, Timing, or No Alerts, each with how many
  subtitles show it, so you can deal with all the subtitles of one kind at once. The menu always
  lists every kind, and a kind no subtitle shows has 0 in a muted color, so a check such as Reads
  as Another Language never looks gone while no subtitle reads as another language. Select All Shown
  then takes every subtitle of that kind on every page, so Move to Trash deletes them all. A
  subtitle Tabularr has not read yet is under Not Read. The address holds your choice, but the page
  does not remember it for your next visit.
- **Connections — Lock and Unlock Titles and Summaries work in Jellyfin and Emby.** The two tasks
  lock and unlock a series' or a movie's title and summary in every Plex, Jellyfin, and Emby server
  that holds it, so a refresh in any of them keeps the text you see in Tabularr. Their names now say
  Media Servers, as in Lock Titles and Summaries in Media Servers, and your presets, schedules, and
  triggers for them take the new names. A Jellyfin or Emby connection has the Allow Locking
  Metadata switch in its permissions, and the question that Unlock asks on a title's Sources tab
  names the media server it unlocks.
- **Connections — Set Episode Order works in Jellyfin and Emby.** An order's panel of a Jellyfin or
  Emby server on a series' card under Episode Matching has Set in Jellyfin… or Set in Emby…, which
  sets the series' Display order on that server through the same dialog, run, Undo, and task log as
  Plex's, and the run reads the series back and fails when the server kept another order. On Emby,
  which keeps watched marks on the episode number, the dialog offers Preserve Watch History, and it
  warns before Absolute on a series whose files carry more than one season. The task
  is now named Set Episode Order in Media Servers, the dialog's title names the server's type, such
  as Set Episode Order in Jellyfin, and the Set in Plex group of Episode Matching is now Episode: Set
  in Media Servers, whose list names the server of each change. The season table has an In Jellyfin
  or In Emby column for each such server that says whether it offers each order, and Jellyfin's
  Alternate DVD order is read by its right name. A Jellyfin or Emby connection has the Allow Setting
  Episode Orders switch in its permissions.
- **UI — Episode Matching lists the files whose names hold no episode number.** A series whose files
  carry no episode number in their names, such as `Season 01/The Lonely Pride.mkv`, waits under
  *Episode: No Episode Number*, with each such file on the series' card beside its path and the name
  to rename it to, and the Overview counts them. Once the file is renamed, the next scan takes the
  series off the view.
- **Docs — The home page shows Set Episode Order in Plex and New Subtitles.** A section of the home
  page shows Set Episode Order in Plex with each file beside the episode Plex shows now and the one it
  will show, and a New Subtitles section shows the list's alerts beside *Fix* in Edit Subtitles
  repairing broken music notes and removing advertisements.
- **Tasks — Run for Real works while a dry run waits or works.** When the first results of a dry
  run already look right, *Run for Real* in the task monitor no longer waits for the dry run to
  finish. Its question says that the dry run stops first and that the real run takes every file the
  dry run was given, including the files it has not reached yet. The dry run then ends as canceled,
  and its monitor has a button that opens the real run. A task that cannot run for real, such as one
  while Library Access is read only, says why and leaves the dry run working. A series that the
  stopped dry run of Lock Titles and Summaries in Media Servers never reached is locked as each
  media server shows it then.

- **UI — Metadata Matches' search finds a title by its ID.** The search field of every view of
  Metadata Matches finds a title by its TMDB, TVDB, or IMDb ID, such as `tmdb-85940`,
  `tvdb-356032`, or `tt9348718`, and a series by the ID of a TMDB episode group Tabularr fetched for
  it, as well as by its name, year, and folder name. The field's placeholder says that IDs work, and
  a link whose address holds a search opens the view already searched.
- **UI — The Order tab opens the place on Metadata Matches that lists the series.** When a series
  waits under Episode: Order Found or Episode: No Match, or a media server shows some of its files
  as the wrong episode, its Order tab has one button, such as *Open Episode: No Match*, that opens
  that view with the series found by its TMDB ID.
- **Docs — The manual says what the Order tab shows and how to search by an ID.** The episode
  orders page describes the Order tab that changes nothing, and the Metadata Matches page lists
  each kind of ID the search field takes.
- **Connections — A development install can send TMDB's requests to a stand-in.** While
  development mode is on, `development.tmdb_base_url` in `config.json` names the address that
  TMDB's requests and its connection test go to, so a test machine can confirm a match and watch
  Plex take the new text without TMDB's key or network. Any other install ignores it.
- **UI — Set in Tabularr lists every series whose episode order you set.** A view of that name
  under *Episode Matching* on *Metadata Matches* lists each series whose order a person set in
  Tabularr, the newest first, with *Undo* on each, and every *Use in Tabularr* button is named *Set
  in Tabularr*.
- **UI — Your Matches lists every title match you chose.** A view of that name under *Title
  Matching* on *Metadata Matches* lists each match a person chose, the newest first, with *Clear
  Decision* on each.

- **Tasks — Add Streaming Service Tags removes duplicate service tags.** With *Remove Duplicate
  Service Tags* on, a title that carries two or more tags from *Streaming Services to Tag* keeps
  the one listed first and loses the rest, as *Remove Duplicate Group Tags* does in *Add Release
  Group Tags*. The option is off by default, and a dry run lists the tags it would remove.

- **UI — The episode order card says when the newest episode does not fit.** On *Metadata
  Matches*, the card of a continuing series whose newest episode does not fit the episode order
  Tabularr uses says so in one sentence under its table. The *Move to Folder* and *Copy to Folder*
  dialogs show the destination under its field, with each folder name read in its own direction.
- **UI — A Library Folder column and condition name the folder of a library that holds each file.**
  The column picker offers Library Folder beside Library, and its cells show the folder of the
  file's library, as the Libraries page lists its folders, that holds the file. The filter builder
  lists every library's folders under the library's name, so you pick a folder rather than type a
  path. A condition keeps working after its folder moves, a condition on a folder no library has
  anymore matches no file and shows Removed Folder, and an exported or shared preset carries each
  folder by its path, as it carries a library by its name. An API search names the folder by its
  path too.
- **Backup — The support exports download from the Logs page.** Once *Create Export* or *Create Log
  Export* has run, the *Support* section of *Settings*, *Logs* has a button for each file it wrote:
  *Download Library* and *Download Task Logs and Events* for the database export, and *Download Logs*
  for the log export. Each opens the *Download Support Export* dialog, which asks for your current
  password while sign-in is on, as a backup's download does, because the file holds the paths and
  titles of your library, and its address works only in your own browser for a minute.

- **Backup — Back Up Database says how far it is.** The task monitor shows the copy of the
  database, the check of the copy, and the compression as they run, such as *Copying the database:
  2.61 GB of 6.30 GB.*, and the backup's row in *Backup History* reads *Creating, 45%* with that line
  as its tooltip, where both said 20 percent for the whole run, three to five minutes on a large
  library.

- **Backup — A backup that was stopped or that failed stays in Backup History for a day.** Its row
  says *Stopped* or *Failed* and why beside the backup's name: *Stopped by a person*, *Stopped when
  Tabularr stopped*, or the reason it failed, such as *The disk was full.* It has no size and no
  *Download* or *Restore* button, because it has no file, retention never counts it, and the list
  removes it a day after the backup ended. A failed backup used to leave no row, and a stopped one a
  row the list hid.

- **Tasks — Run Task's System tiles say what each task changes.** Each tile carries an effect label
  as the other tiles do, *Library data* for the tasks that change no file and only what Tabularr
  knows of your library, *Irreversible* on *Find Unrecorded Trash Files*, whose *Delete* removes
  files for good, and *Adds files* or *Connected apps* where those fit. *Get Latest from TMDB* and
  *Get Latest from TVDB* carry their connection's chip, as the tasks of one media server do.

- **Docs — Install with Docker says how to run Tabularr day to day and how to remove it.** Run It Day
  to Day gives the commands that stop it, start it, and show its log, and Remove It says that
  `docker compose down` keeps the data volume and which command deletes it as well.

- **Docs — Install on Linux names the systems no package fits.** Gentoo, NixOS, and the rest run
  Tabularr with Docker or rootless Podman, and the four package guides say what to do when an NFS
  share's folders belong to a group number this computer has no name for.

- **Library — Shorten Long Paths for Windows can shorten the title folder too.** With the new
  *Shorten the Title Folder* option, off by default, a file that still cannot fit once its own name
  is cut gets a shorter title folder: the title part of the folder's name is cut after a whole word
  with three dots, and the year and the tags in brackets or braces stay, so `The Very Long Show
  Title (2024) {tvdb-1}` can become `The Very Long... (2024) {tvdb-1}`. Sonarr or Radarr moves the
  folder, so it holds the new path and keeps every file's history, and the media servers are told.
  The folder is cut once for the title, by the most any of its files needs, down to *Fewest
  Characters Kept in the Folder's Title*, 20 by default, and no season folder or library folder
  changes. A title no Sonarr or Radarr holds keeps its folder, and so does a folder Sonarr or
  Radarr cannot or does not move, and the result says why. A folder whose name holds no ID tag that
  each media server showing its library reads, such as `{tmdb-603}` for Plex or `[tmdbid-603]` for
  Jellyfin, keeps its name too, because a media server matches a folder without one by its name and
  could match the shorter name to another work, and the result says how to add the ID through the
  folder format in Sonarr or Radarr. Plex also reads an IMDb ID in brackets, such as
  `[imdbid-tt0133093]`, so a folder named that way for Jellyfin is cut on a library both show. The
  title and its files keep their history in Tabularr at the new folder. A dry run lists each folder it would rename once, with the files the shorter folder
  lets fit, and a file that fits only because its folder is shorter counts as one that would
  change, or in a real run as one that was renamed, because its path changes.

- **Library — A folder or a file that Shorten Long Paths for Windows shortened stays shortened.**
  *Rename Title Folders to Match Media Manager* skips a folder it shortened while *Rename Kept
  Folder Names* is off, and *Find Renamed Title Folders* lists the folder as kept, with
  *Kept, Shortened for Windows* in its Kept column. *Rename Files in Media Manager* has a new
  option, *Rename Shortened Files*, off by default, so a file that still has the shorter name the
  task gave it is skipped, with a reason that says so, and Sonarr or Radarr is not asked to give it
  its long name back. A file renamed since by anything else is renamed as usual.

- **UI — The detail band names every source a title's details came from.** The bottom right of the
  band on the Media page says, for example, *Metadata from Radarr, TMDB, and Plex*, the source that
  gave the most details first, where it said *Metadata from TheTVDB* alone for any title TheTVDB
  answered for. Each name links to the title's page in that source where Tabularr knows one, and its
  tooltip says how many of the title's details it gave. NFO files and File tags are named without a
  link. A title whose sources gave nothing shows no line. In a window narrower than 960 pixels, the
  line has a row of its own above the tabs, and the band is one line taller.

- **UI — The Metadata line names the source a media manager's details come from.** A title from
  Sonarr also names TheTVDB, a title from Radarr names TMDB, and an album from Lidarr names
  MusicBrainz, even where that source gave no detail of its own, and its tooltip says, for example,
  *Sonarr's details come from TheTVDB.* TheTVDB's name always links to thetvdb.com.

- **Library — Each title keeps how many of its details each source gave.** The merge that picks a
  title's name, year, genres, and other details from its sources now also records how many each
  source won, which the detail band and the Media Table read. After the update, the next library
  scan or *Rebuild Title Metadata* fills it in for every title from what the sources already sent,
  with no request to any of them.

- **UI — The Media Table has a Metadata Sources column and filter.** *Metadata Sources*, under
  *Title*, lists the sources a title's details came from, the source that gave the most first, and
  its filter finds the titles a source gave anything to, such as every title TMDB gave details to.
- **Desktop — A launch that asks for another port says which port the open Tabularr keeps.**
  Opening Tabularr with `--port=N` while it is already open opens a new window on the server the
  open Tabularr shows, as every launch on Windows does, and a dialog in that window names the port
  it keeps and the one you asked for. It says to close every Tabularr window, or on Linux and macOS
  to quit Tabularr from its icon in the tray or the menu bar, and then to open Tabularr again with
  `--port=N`.
- **Tasks — Run Task's folder step has a Libraries list, where checking a library checks all its
  folders.** The up arrow button above *Library Paths* goes to *Libraries*, which lists your
  libraries in the order *Settings*, *Libraries* shows them. Checking a library checks every
  folder it holds, a library with only some of its folders checked shows a bar in its box, and
  the arrow at the end of its row opens a list of that library's folders alone, with *Libraries*
  above it to go back. A check made on one list shows on the others, and the run still gets the
  folders, so saved runs and the API work as before.

- **Tasks — Two library folders with the same name say which library each belongs to.** On
  *Library Paths*, in Run Task and in the *Browse folders* list of the *Move* and *Copy*
  dialogs, a folder whose name another library's folder shares, such as two folders called
  `Movies`, shows its library after its name, such as “in the Kids Movies library”.

- **Settings — A connection's Imported list on the Title Tags page shows each link's direction and
  sets it for several links at once.** The *Imported* list of a connection on *Settings*, *Title
  Tags* has a *Direction* column that says *Pull* or *Both Ways*. Checking links there shows the
  same selection bar as *All tags*, with *Set Group*, *Set Appearance…*, *Archive*, and *Clear*,
  and adds *Direction*, whose two choices each say what they do, and *Unlink…*, which asks once
  and then unlinks every checked link. The message afterward names what changed.

- **UI — The Templates view of the preset builders links to the page where you share a preset.**
  *Share a Preset on presets.tabularr.com*, beside *Back* at the bottom of *Templates* in the
  column, filter, and style builders, opens presets.tabularr.com's form for sending a preset in a
  new tab, where you can paste a preset's text from *Export*. It is there whether Online Presets is
  on or off, because sharing asks nothing of it.

- **Settings — A library path can move to another library while its files stay where they are.**
  *Move to Library…*, in the menu of each path on *Settings*, *Libraries*, moves the path to the
  library you choose in its dialog. Its files stay live and keep their MediaInfo and their matches
  in Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, the path keeps its own settings and its
  first scan, and no scan or read starts. Nothing changes on disk or in those apps. A config.json
  edited by hand that moves a path from one library to another in one edit is applied at the next
  start too, where the bulk deletion guard held it before.

- **Settings — Each library names the view the Media Table switches to when you pick it.** The
  *Add Library* and *Edit Library* dialogs on *Settings*, *Libraries* have a *Default View* with
  *Last Used*, *Flat*, *Folder*, *Tree*, and *Posters*, each with the icon of its view button on
  the Media Table. Every library starts on *Last Used*, which leaves the Media Table in your own view,
  and the choice is kept in the library's entry in config.json, so a backup of the settings carries
  it too.

- **Library — Setup's *Add Library* sets the new library's *Default View* from its media type.** A
  movie library takes *Flat* and a TV library *Folder*, and any other type takes *Last Used*. A
  library added on *Settings*, *Libraries* starts on *Last Used* whatever it holds.

- **UI — The Media page shows the view a picked library names.** When you pick one library whose
  *Default View* is not *Last Used*, or several libraries that all name the same view, the Media
  page switches to that view, both when you change the libraries and when the page opens with them
  picked. Otherwise it shows your own view, which is the *Default View* on *Settings*, *Media
  Table* when that names a view, or else the view you last picked. A library's view is never
  remembered as yours, and while it shows, the view buttons carry the accent edge that *Filters*
  carries for an active filter, with a tooltip such as *Flat View, set by the Movies library.* A
  view you pick by hand while a library's view shows lasts until you pick libraries again, and it
  leaves your own view as it was.

- **UI — Every ID on Metadata Matches has a button that copies it.** Pointing at an ID on a
  title, in a candidate's *Details*, or in the table after *Confirm* shows a copy button after it,
  and the site's name before the ID still links to the title's page on that site.

- **UI — Metadata Matches marks an ID that its site no longer holds.** An ID that TMDB or TVDB
  answered it no longer holds reads *No longer exists* after it, and pointing at the mark says that
  the site deleted the record or merged it into the record of another title.

- **UI — The Seasons row of a candidate's Details says how many of your episodes the record
  holds.** A line under the record's seasons, such as “Holds 14 of the 15 episodes on disk”, says
  what the row's score measures, so two season counts that read differently but score in full are
  no longer a puzzle.

- **Connections — Plex shows a match you choose on Metadata Matches without a refresh by hand.**
  When a Plex takes a title's text from the Tabularr Metadata Provider, Tabularr asks it to refresh
  the title once the details of the match you confirmed are fetched, and the line after *Confirm*
  says so. When that Plex matched the title to another show or movie, the line says that too, and
  that *Fix Match* in Plex changes it.

- **Tasks — Run Task's list of libraries has an All Library Paths row.** The first row of
  *Libraries* in the folder step goes back to the list of every folder your libraries hold.
- **Docs — README.md thanks the open source projects Tabularr is built on.** Its Thank you section
  lists, as the website's About page does, each project Tabularr is built on and each one that
  inspired it, with its link, its license, and what it does for Tabularr, and gives TMDB's and
  TheTVDB's attribution. `tools/export-site-credits.php` writes the two lists from the app's
  credits, so the README keeps up with the About page.
- **Docs — The website sends a manual page's old address to its new one.** The pages of Shorten
  Long Paths for Windows and Rename Files to Episode Order moved when their tasks were renamed, and
  a bookmark or a link to `/manual/rename-tasks/shorten-long-filenames` or
  `/manual/rename-tasks/rename-to-episode-order` now opens the page at its new address.
- **Docs — The Mac guides say more about Login Items and the local network question.** The
  Homebrew on a Mac guide says that macOS 15 and earlier can show "Item from unidentified
  developer" under Tabularr's name in Login Items, and that the entry is still Tabularr's own
  service. Both Mac guides say that Tabularr is listed under System Settings → Privacy & Security →
  Local Network, where you can turn it on later, and their Login Items picture shows Tabularr's row
  alone.
- **Docs — The manual says how automatic matching weighs each signal.** "How a title gets matched
  by name" on the Metadata Matches page says how much the name, the year, the seasons, the
  runtime, the audio language, and the provider's own order each count, how a near year or
  runtime scores, and the three things a candidate needs to be matched without you: a score of at
  least 85%, a lead of at least 10 points, and a name that scores at least 90%.

### Changed

- **Library — The Updating spinner on an Episode Matching card clears as soon as the media server
  is done.** Set Episode Order now keeps running after its last change while a server is still
  applying the new order, and reads those series again 5, 15, 30, and 60 seconds after the change,
  all of them together, so the card shows its counts at the first read that finds the server done.
  A series still updating after a minute is read again 5 and 15 minutes after the change.
- **Connections — Rename in Sonarr offers every file whose episode title disagrees with Sonarr's.**
  The warning on an Episode Matching card and Rename in Sonarr count each file Sonarr manages whose
  file name gives another episode title than Sonarr's, whatever Tabularr matched it to, where they
  used to count a file only while its match waited for you. Letter case, punctuation, colons,
  spacing, and a title cut short do not count, and the dialog of the files a media server shows
  wrong says Same by the same rule.
- **Connections — Rename in Sonarr never renames a file to a placeholder title.** A file whose
  episode Sonarr titles only "TBA", "TBD", "Episode 5", or the like is not counted in the warning of
  files named for other episodes and is left out of Rename in Sonarr, because renaming it would
  replace a real title. A file whose own name holds such a placeholder is still offered the title
  Sonarr has.
- **UI — Rename in Sonarr says only what renaming does.** The sentence under its list says that
  Sonarr gives each file the file name of the episode it has the file on. A file you chose another
  episode for is renamed like any other, and the dialog of the files a media server shows wrong
  says their file names are out of date.
- **UI — One series' episode order is changed only on its card, and every other place opens the
  card.** The title panel's menu, the right-click menu of one series' rows, the series' Metadata
  Choices, and each series under Compare: Different Seasons offer Open in Episode Matching for every
  series, whether or not a media server has it. It opens the series' card on the Metadata Matches
  page, where you click an order's name and choose an action below the table. Metadata Choices shows the series' order beside the button, a series
  that Episode Matching does not list yet says why in the button's place, and the actions for
  several series at once stay as they were.
- **UI — The files a media server shows wrong are compared with their file names.** The dialog that
  a media server's count on an Episode Matching card opens lists the title in each file's name, then
  Sonarr's and the server's, which say Same where they agree with it, so no cell joins titles with
  "or". Buttons above the table switch between the files with a problem and all files.
- **UI — Each sentence under the files a media server shows wrong ends in a button.** It says in plain
  words what is wrong and opens Rename in Sonarr for the files whose names and Sonarr disagree, and
  Choose Episodes for the files Sonarr does not manage that Tabularr is not sure of. No text says a
  file waits for you any more.
- **UI — Compare Episodes compares only.** It shows each file's episode in the order you choose as
  text, and choosing an episode moved to Choose Episodes.
- **UI — Rename in Sonarr has one scrollbar.** Only its list of files scrolls, so the sentence under
  it and the Rename button stay in view however many files it lists.
- **UI — Compare Episodes opens on no order and changes no order.** It opens with an empty order
  box from every button, the one beside Hide on an Episode Matching card and the one in the Task
  Monitor included, lists each order by its name alone, and shows the files once you choose an
  order. It has no footer and closes from its header, because an order is changed on the series'
  card, by clicking the order's name and choosing an action in a panel below the table.
- **UI — Rename in Sonarr stands beside the warning of files named for other episodes.** The
  warning on an Episode Matching card has Rename in Sonarr beside it whenever it shows, and the
  Sonarr panel below the table offers only Open in Sonarr.
- **UI — Clicking an order on an Episode Matching card changes nothing above its table.** The
  Compare Episodes button, its tooltip, and the warning keep their words whichever order you click,
  and only that order's row and the panels below the table change.
- **UI — A panel's first button stands where another panel's first line of text stands.** On an
  Episode Matching card, a panel that starts with a button, such as Open in Sonarr or Rename Files to
  Episode Order, puts it at the same distance below the heading as a panel that starts with text.
- **Processing — For Every New Subtitle checks every new subtitle against the audio.** A subtitle
  that the timing check lined up with another subtitle of its video is checked too, whether Bazarr,
  another app, a task, or you brought it, because the other subtitle can be off as well. A video
  whose audio Tabularr has read for another of its subtitles is not read again.
- **Tasks — The subtitle tasks you start read their files from the library.** Clean Subtitle Files,
  Convert Subtitle Files, Cover Burned-in Subtitles, Embed Subtitles, Extract Subtitles, Fix
  Subtitle Files, Remove ASS Tags from SRT Files, Rename Subtitle Files, and Retime Subtitle Files
  no longer walk the disk before they start when File List Source is Automatic, so a run on a large
  library starts in under a second instead of half a minute. A run that Bazarr or another trigger
  starts, and one with File List Source set to Disk, still walks the folders.
- **UI — The green check on New Subtitles means that a subtitle has no problems.** A subtitle shows
  it only once every check ran and found nothing, the check against the audio included. A subtitle
  the audio has not checked shows Audio not checked in its place, with why in its tooltip and Check
  Against Audio beside it, and the Alerts filter finds it under Audio Not Checked.
- **UI — Every rating column of the column templates says it is a rating.** People and Ratings
  names its columns IMDb Rating, TMDB Rating, Metacritic Rating, Rotten Tomatoes Critics Rating, and
  Rotten Tomatoes Audience Rating, and Plex Details, Jellyfin Details, and Emby Details name theirs
  Content Rating and Audience Rating. A copy of one of these templates that you never changed takes
  the new names.
- **UI — Set Episode Order only changes an order.** On an Episode Matching card, an order changes by
  clicking its name in the season table and choosing an action in a panel under it. The panel of an
  order a server already shows says so and offers no button. Set Episode Order no longer lists the
  files a server shows wrong on the order it shows now, and no longer offers Rename Files to Episode
  Order, Write .plexmatch Files, or a step in the server for them, because a server's count on the
  card opens a dialog of those files.
- **UI — No Perfect Match under Media Server Matching also holds a series whose order is not read
  yet.** Its definition on the page and in the manual now ends with "or Tabularr has not read which
  order the server shows the series in yet", because such a series is listed there.
- **UI — Auto-expand Columns is on by default.** On a new install, and wherever nobody changed the
  setting, the media table's Auto and Fit Content columns fit their rows as the table opens and as
  rows load, an Auto column up to its maximum, so their values show whole. Where someone turned it
  off, it stays off until someone turns it on under Display in the media table's options menu or
  in Settings, Media Table, Appearance.
- **Processing — Write .plexmatch Files plans from what the last sync of Plex stored.** Each sync of a
  Plex server keeps the episode number Plex lists for each file, and Write .plexmatch Files now plans
  from those numbers instead of reading each series from Plex again. A series that Plex shows in
  another order than the one its last sync stored is still read from Plex.

- **Library — A file Sonarr does not manage keeps its own name as its evidence.** Where its name
  names another episode than the one Sonarr has at its number, nothing else speaks for either, so
  its match is never Sure until you choose its episode in Choose Episodes, and until then the
  Episode Matching card and Set Episode Order in Media Servers count the file as not known.
- **Library — A file Sonarr manages is the episode Sonarr has it on.** Sonarr numbers by TVDB's
  aired order, and its import is where you check which episode a file holds, so a file name that
  names another episode is out of date and never makes the file wait or count as not known. On TVDB
  Aired the match is Sure, also on an order TVDB marks randomized, and every other order follows
  from that episode. Every series is matched again by this rule.
- **Library — In every TMDB order, a file Sonarr manages is the episode TMDB links to Sonarr's.**
  Tabularr asks TMDB which of its episodes is the TVDB episode Sonarr has the file on, and that
  episode is Sure even where TMDB titles or dates it otherwise, as TMDB's "Untitled Draft Ten" for
  one of Frasier's episodes. Such a file waits for you only where TMDB links the TVDB episode to no
  episode or to more than one, and every series is matched again after the update.
- **Library — A file Sonarr manages takes Sonarr's episode title, air date, and plot.** The merge
  gives the file the details of the episode Sonarr has it on, whatever its file name says.
- **UI — Media servers are judged by the episode Sonarr has a file on.** A server that shows the
  episode an out-of-date file name gives shows the wrong episode, so a series named in TMDB's
  Blu-ray order while Sonarr has it in TVDB Aired fits TVDB Aired and counts as wrong in a server
  set to Blu-ray. A file a server shows under IDs Tabularr cannot link is right where the server's
  title is Sonarr's.
- **UI — Set Episode Order says before a set what the card will say after it.** File Holds and its
  CSV file name the episode Sonarr has a file on, or for a file Sonarr does not manage the episode
  its file name gives, and never join two titles with "or".
- **UI — A choice you made for a file Sonarr manages stays stored but no longer counts.** Choose
  Episodes no longer lists such a file, and the choice counts again if Sonarr stops managing it.
- **UI — No panel on an Episode Matching card points at a server's not known count.** Each panel
  says only what its own order would do, and Compare Episodes' filter of files named for other
  episodes is now Named Otherwise.
- **UI — Rename Files to Episode Order stays in view on a series Sonarr manages.** The Files on Disk
  panel turns the button off and says to delete the series in Sonarr with Delete Series Folder
  unchecked to keep the files in the order. The task asks Sonarr once before it renames and skips a
  series Sonarr holds now or that Sonarr does not answer for. Once the series is deleted in Sonarr,
  the next Scan & Update turns the button on, where the task used to skip the series for good.
- **UI — An Episode Matching card warns of files named for other episodes than Sonarr has them
  under.** Rename in Sonarr beside the warning shows the names Sonarr would give those files and
  renames them in Sonarr.
- **UI — The toast of a failed Bazarr request names its subtitle.** When Delete and Blacklist or Ask
  Bazarr to Sync did not end as asked, the toast said why but not which subtitle it was about, so two
  failures at once raised two toasts with the same sentence. Each toast now names the subtitle by its
  language, the end of its file name, and its episode or movie, such as "the English subtitle file
  ending in .en.hi.srt of Copper Valley (2019), Season 2, Episode 3".
- **UI — Sync to Audio says whether its check waits for its turn or reads the audio.** While the
  check against the audio waited behind another video or a library scan, the Sync to Audio step said
  that Tabularr was checking the subtitle and reading the whole video file. It now says that the
  check waits for its turn until the read of the audio begins, and then that Tabularr is reading the
  audio, with how far the read has got.
- **Connections — A sync that would release every title of a connection releases none.** When
  Sonarr, Radarr, or Lidarr lists none of the titles Tabularr holds for it, as after a wrong path
  mapping, Tabularr keeps all of them as managed by that connection and says why in the log and on
  the Events page. The titles one sync releases are released together or not at all.
- **Library — Tabularr never moves a series to an episode order with no file at its number.** A
  scan, a sync, or a media server's order passes over an order that has none of the series' files
  at the same episode number, and the series keeps the order it has. Aired is never passed over.
- **UI — Media Server Matching judges a series by every library of a Plex server that holds it.** A
  series that Plex holds in two libraries is judged by every row, and a series whose order Tabularr
  has not read from the server yet counts as unknown rather than as not shown.
- **UI — Set Episode Order counts Jellyfin and Emby from a fresh copy of the order.** The forecast,
  the message after the run, and the warnings that follow read the provider's order again, and
  where Tabularr cannot tell where a file goes, because the order lists no episode for it, or cannot
  match the episode the order lists to the one the file holds, they say so. The *Will Show* column
  of the dialog writes episode titles.
- **UI — Write .plexmatch Files says why it wrote nothing.** The task checks each series before it
  writes, and when no file gets a line, its row in the task monitor says why, for example that each
  number a line would give belongs to another file. The series' card on Episode Matching then keeps
  its *Write .plexmatch Files* button off, with that reason as its tooltip, until a sync of the Plex
  server changes the series or you say which episode a file holds.
- **UI — A New Subtitles row whose check against the audio waits has no green check.** While the
  check waits, the row shows that it is checking and is not under *No Alerts* in the Alerts filter,
  because the check can still find something.
- **Processing — Sync Subtitles from Bazarr to the Audio changes only a subtitle that still waits.**
  It leaves a subtitle you checked or ignored, and one listed again after its check was asked for.
- **Docs — The website's pictures show this version's screens.** Twenty-six pictures on
  tabularr.com were taken again in both themes: the task icons of Run Task, the selection band, the
  task monitor, File History, and Staged Files, the Metadata line of the media panel, the Plex
  permissions that name the tasks in Media Servers, the date and time fields of Add Schedule, New Auto
  Tagging Rule, the bit rates of the style templates, the Episode Order line of Metadata Choices,
  Title: No Match, Compare Episodes, New Subtitles, Edit Subtitles, Edit Tracks, the Set up step of a Sonarr trigger,
  Run Task in the right-click menu, and a run of Get Latest from NFO Files. The first picture of the
  home page shows the Tabularr Default style pack. The track columns show rows that hold about as many
  tracks as each other. Episode Orders shows Slam Dunk under *Episode: No Match (Wrong Order)*. Set
  Episode Order in Plex shows Slam Dunk moving from TMDB's Netflix order to its Saga Española order,
  which makes 89 files right and none wrong. New Subtitles shows four subtitles with a green check
  among the alerts, from subtitles that read as full ones. Fix shows the music notes that a wrong
  encoding broke repaired, and its text no longer says that the advertisements are removed, which the
  Text errors alert leaves for their own alert.
- **UI — Fix names its last two steps *Overlap Removal* and *Empty Cue Removal*.** The step that
  removes the cues a fix left empty was called *Empty Line Removal*, and the step that removes
  overlaps in an MP4 was written *Overlap removal*, so both now read in the capitals of the steps
  beside them, and the Fix Subtitle Files page names the empty cue step the same way.
- **UI — A subtitle task says in plain words which subtitle it picked and why.** The note under a
  file in Staged Files, the task monitor, and the run's log, which read like *Subtitle 1 selected:
  Track languages: en; Track formats: ass, srt*, now reads like *Tabularr picked subtitle 1
  (English, ASS), because the run works on English tracks in ASS or SRT.* A subtitle the run does
  not pick says which language, format, position, or track role left it out.
- **UI — Fix names a cue it cannot read *Unreadable Cue*.** The label read *Unreadable cue*, in
  other capitals than the steps beside it.
- **UI — Extract Audio, Remove Audio Tracks, and Remove Subtitle Tracks say in plain words which
  track they picked and why.** A note such as *Audio 4 selected: Not in Audio Languages to Keep*
  now reads *Tabularr picked audio 4 (French, AC3) to remove, because its language, French, is not
  in Audio Languages to Keep.*, and a file that keeps every track says which rule would remove each
  one the same way.
- **UI — Remove Audio Tracks and Remove Subtitle Tracks name the setting that keeps a track.** A
  kept track's note such as *Tabularr did not pick audio 1 (English, AAC), because no removal option
  names it.* now reads *Tabularr did not pick audio 1 (English, AAC), because its language, English,
  is in Audio Languages to Keep.*, and a note names the codecs, formats, and channel limits that keep
  a track, Keep Forced Subtitles for a forced subtitle, and Remove Undetermined for a track with no
  language. Only a track no setting names still says that no removal option names it.
- **UI — Remove Audio Tracks says a kept track's channels and the channel limit as two facts.** The
  note reads *it has 6 channels, and Minimum Channels to Keep is 6*, and a mono track's note says
  *it has 1 channel*.
- **UI — Convert Embedded ASS to SRT and Convert Embedded VTT to SRT say which subtitles they pick
  only to clean.** With Clean Subtitles After Conversion on, a note says *Tabularr picked subtitle 2
  (English, SRT) to clean beside the conversion*, and a video with nothing to convert says Tabularr
  did not pick its other subtitles, because it cleans them only beside a conversion, where the notes
  said it picked them and the result then said nothing changed.
- **UI — A series' Order tab and a card that moved name the half of Episode: No Match.** The Order
  tab says *Episode: No Match (Wrong Order)* or *Episode: No Match (No Perfect Match)*, and a card
  whose series moved to the other half says which of the two it now belongs in. *Media Server: No
  Match* names its halves the same way.
- **UI — Set Order says that a media server no longer lists an order.** When Plex, Jellyfin, or
  Emby has stopped offering the order a series was asked to show, the refusal says *Plex no longer
  lists this order.*, with the name of the server that refused.
- **UI — The Add Library Path dialog names the work folder a path is inside.** The line under the
  Path field says *This path is inside the work folder "{name}" at "{path}". Remove the work folder
  first.*, with the path written as Show Paths As says, and a save of such a path is refused at the
  Path field.
- **UI — The Result of the Tracks Preset Builder says when it shows your edits in Edit Tracks.** A
  preset that changes nothing yet says *This preset changes nothing yet. The tracks below show your
  edits in Edit Tracks.* when you edited tracks by hand, and keeps its old note when you did not.
- **UI — The Result of the Tracks Preset Builder shows a track's whole title.** A title too long
  for its line goes on to a second line rather than being cut, and the language and the flags stay
  on the first.
- **UI — Each Plex server that holds a series has its own column in the season table.** With two
  Plex servers, the table of an Episode Matching card and of the Order tab shows *In* and the
  server's name for each, where it showed one *In Plex* column.
- **Processing — Sync to Audio leaves a subtitle alone when its parts cross.** When the audio lines
  a subtitle up in parts that cross one another over more than 1 percent of its lines, Sync to
  Audio and the method Against the Audio of both sync tasks now move no line and say why, such as
  "the audio lines the subtitle up in parts that cross one another, so 18 of its 1,499 lines would
  start before lines that come earlier in the subtitle". Such answers were more often wrong than
  right, and a wrong one could leave a subtitle that was nearly in sync far worse. The New
  Subtitles row shows *No sync found*.
- **UI — Edit Tracks' Flags menu writes each flag's full name, and its Language box writes None.**
  The Flags menu of a selection names Hearing Impaired (SDH) and Visually Impaired (AD) as a
  track's flags do, and is wider so each name keeps its state beside it, while the SDH chip of
  the Select bar stays short. An empty Language box reads None.
- **UI — A flag Tabularr has not read says what that means.** The tooltip of such a flag in
  Edit Tracks now ends "Tabularr has not read whether the file sets this flag, so the flag stays
  as the file has it unless you turn it on or off."
- **UI — The bar of a selection on New Subtitles lists its actions in the order of a row's
  buttons.** The bar now reads Ignore, Review, Move to Trash, and Mark as Checked, so Review, the
  trash, and Checked stand in the order each row shows them.
- **UI — Every row of New Subtitles shows the same buttons in the same places.** A subtitle that
  waits shows Delete and Blacklist, Review, the trash button, and Checked, in that order, so Delete
  and Blacklist now comes before Review. A button that does not apply to a subtitle stays in its
  place, turned off, and its tooltip says why, such as that no subtitle manager offers Delete and
  Blacklist for the subtitle, or that a subtitle inside the video is removed with Edit Tracks, so no
  row leaves an empty space where a button goes. The keyboard still reaches a button that is turned
  off, Ask Bazarr to Sync in the Alerts column and the strip's own Ask Bazarr to Sync and Delete and
  Blacklist in Edit Subtitles included, so a screen reader reads its reason too. While no subtitle
  manager is connected, no row shows Delete and Blacklist. A row drawn again on its own, such as one
  that gains Delete and Blacklist once Tabularr reads Bazarr's history of its subtitle, keeps the
  same places.
- **UI — An alert you can click on New Subtitles is a button.** In the Alerts column of New
  Subtitles and in the strip of Edit Subtitles that repeats a subtitle's alerts, an alert that opens
  a step of Edit Subtitles, such as an alert that the lines run late or that ads were found, has the
  corner, hover, and keyboard focus of the buttons beside it and keeps the color of its alert. A
  label that only reports, such as Timing check waiting, keeps the rounded shape of a label, so you
  can tell what you can click from what only tells you something.
- **UI — A check against the audio that found nothing to change is drawn lighter on New
  Subtitles.** No sync found, Too few lines, Only a dub, and Audio not read now have lighter text
  and a lighter edge in the Alerts column, because they leave nothing to do, so they no longer look
  like the Sync to Audio button of a subtitle whose check found a change. Each still opens Sync to
  Audio when you click it.
- **UI — The strip of Edit Subtitles names a step without the dialog it stands in.** In the strip,
  the tooltips of Ads found, Long lines, Text errors, and May be forced now say "Clean removes it",
  "Fix wraps it", "Fix repairs it", and "Label marks it as forced", where they named Edit Subtitles
  though you are already in it, and the tooltips of Ignore and Checked end with a period. The New
  Subtitles page keeps its own words.
- **UI — The tooltips of the buttons on New Subtitles end with a period.** On a row, the tooltips
  of Review, Checked, Move to Trash, Delete and Blacklist, Sync to Audio, Check Against Audio,
  Ask Bazarr to Sync, Still Fits the Video, Basic Sync, Compare, and Stop Ignoring, and of the
  Always Check Against Audio link, and in the strip of Edit Subtitles, those of Ask Bazarr to Sync
  and Still Fits the Video, now end with a period, as the tooltips of the alerts beside them do.
- **UI — A button that Library Access turns off says where to change it in the banner's words.**
  Its tooltip now reads "Library Access is read only. Change it in Settings → General to allow file
  changes.", where it said "Change it on Settings → General", while the banner above it said
  "Change it in Settings → General."
- **Processing — The Long lines alert on New Subtitles opens Fix with only Wrap Long Lines.** Fix
  opens with Wrap Long Lines and Keep Line Breaks on and every other option off, so its After shows
  the wrapped lines alone. Fix Options shows which options are on, and you can still change them
  there. Fix opened any other way keeps its preset.
- **Processing — Restyle Punctuation and Capitals repairs Greek text that a wrong character set
  broke.** It removed such text, so a cue such as "Ξ“ΞµΞΉΞ± ΟƒΞΏΟ…" lost its words. It now turns the
  text back into the Greek it was, "Γεια σου", and removes only a run that cannot be turned back
  because a byte of it was lost. The change label's tooltip says which it did.
- **UI — Fix in Edit Subtitles writes Empty on the After side of a cue that shows no words.** It
  wrote Empty on the Before side alone.
- **UI — The flags Hearing Impaired (SDH) and Visually Impaired (AD) are written alike everywhere.**
  Label wrote "Hearing impaired (SDH)" and "Visual impaired (AD)", and Edit Tracks wrote
  "Visual Impaired".
- **UI — Label in Edit Subtitles writes None for a subtitle with no language, and lists the cues
  right under the rows.** It wrote "none", and with one subtitle a tall empty band stood between
  the row and the cue list.
- **UI — The change label Empty Line Removal of Fix in Edit Subtitles is written in capitals like
  the others.** It read "Empty line removal".
- **Processing — The Text errors alert on New Subtitles opens Fix with only the text repairs.**
  Fix opens with Repair Text Errors and the text corrections of Subtitle Cleaning on and every
  option that retimes, merges, splits, wraps, moves, restyles, or removes anything else off, so its
  After shows the text repairs alone. Fix Options shows which options are on, and you can still
  change them there. Fix opened any other way keeps its preset.
- **UI — The language list of Label in Edit Subtitles writes each language as Edit Tracks does.**
  An entry writes the language's code and then its name, such as "en English", where it wrote
  "EN (English)".
- **UI — A language alert on New Subtitles opens Label with that language set.** *English, no tag*
  and *Reads as English* set the row's language to English, and *May be forced* sets the row's role
  to Forced. You can still change either, and nothing is written until you apply. Label opened any
  other way starts as before.
- **UI — Episode Matching judges only the order Tabularr numbers a series by.** A series is
  under *Episode: Matched* when that order has every file at its episode number, whatever a media
  server shows. *Episode: Order Found* and the old *Episode: No Match* became one page, *Episode: No
  Match*, with a switch inside the page between *Wrong Order*, where another order of TMDB or TVDB
  has every file, and *No Perfect Match*, where none has. The series are grouped again once after
  the update.
- **UI — Media Server Matching lists each series a media server shows wrong as its Episode
  Matching card.** *Media Server: Wrong Episodes* and *Media Server: Order Pending* became one page,
  *Media Server: No Match*, which judges Plex, Jellyfin, and Emby alike, each on its own, with a
  switch between *Wrong Order*, where an order the server offers has every file, and *No Perfect
  Match*, where none does. The count in a server's column of a card opens *Set Episode Order* with
  the wrong files marked, and *Hide* on a card hides every wrong file of the series, which *Hidden*
  lists with *Unhide*.
- **UI — Every text that names these pages uses the new names.** The Matches list, the *Suggested*
  boxes, the legends, the overview, the line over a card, and the *Order* tab's button say
  *Episode: No Match*, *Wrong Order*, *No Perfect Match*, and *Media Server: No Match*, and an
  *Order* tab button opens the half of the page that lists the series.
- **UI — Title: No Match takes in Title: Potential Match.** Title Matching lists every title that
  Tabularr could not match by itself on a provider it needs on one page, Title: No Match, with a
  switch between With Candidates, where you choose the right one of the candidates a search found,
  and No Candidates, where a search by the folder's name found nothing. The page opens on the half
  that holds titles, and its count and its Suggested box count both halves. The old address of
  Title: Potential Match, with `view=review`, reads as an unknown view.

- **UI — The Matches menu marks the No Match page of each area with an icon.** Title: No Match,
  Episode: No Match, and Media Server: No Match each start with the small person with a check mark
  of the Needs a Match band, in the menu and in the tabs a narrow window shows, and no line
  divides the menu. Title: Moved stays a plain row with its teal count.

- **UI — The view legend, the overview, Settings, and the manual name Title: No Match.** Each text
  that named Title: Potential Match names Title: No Match and the half of its switch, and the
  Metadata Matches manual page has a section about the two halves.

- **UI — The second half of Episode: No Match and Media Server: No Match is named No Perfect
  Match.** It was named No Matching Order. The switch, the line over a card, the legends, the
  overview, the Suggested boxes, the Order tab, and the manual say the new name, and Export Table
  as CSV on that half of Media Server: No Match saves `media-server-no-perfect-match.csv`.
- **UI — The count of Media Server: No Match is teal.** It was orange, and it is now teal like
  the counts of Title: No Match and Episode: No Match, in the menu, the tabs a narrow window shows,
  and the overview.
- **UI — The switch of Episode: No Match and Media Server: No Match leads the line with Compare
  and the search.** The pages are laid out as Title: No Match is, with the same space under the
  heading, and Export Table as CSV stands under Set Episode Order or Undo All at the right of the
  heading.
- **UI — Set Episode Order in Media Servers ends with a short message.** The message counts the
  files a media server's list of the order puts at another episode and leaves their names to the
  log of the run. It names the pages a series is listed on now as the Matches menu names them,
  such as Episode: No Match (Wrong Order) and Episode: Set in Media Servers, and a name that ends
  in a full stop, a question mark, or an exclamation mark gets no second full stop.
- **UI — The language list of Edit Tracks writes each language as "yi Yiddish".** Every language
  in the main list is written as its code and its name, as the other lists of the dialog write it.
- **Processing — The {language_name} token writes the region of a regional language tag.** A
  track tagged pt-BR is named Portuguese (Brazil) and en-US English (United States), by the token
  and by Track Names on Language Name, in the track names that Edit Tracks and a Tracks preset
  write and in the preset builder's example.

- **Library — The Add Library Path dialog says a missing folder or an overlapping path once.** A
  save refused for a folder that does not exist or a path that overlaps a library path leaves the
  line beside Save empty and puts the cursor back in the Path field, where the line under the
  field already says why. Both lines said it before.

- **Library — The line under the Path field of the Add Library Path dialog says which path holds
  which.** For a folder that overlaps a library path it shows the sentence the save refuses the
  folder with, such as This path holds "Q:\Foreign Shows", which is already a library path, and
  one library path cannot hold another., and names the library of a path that belongs to another
  library. It said "Folder exists, but it is already covered by" whichever way the two paths
  overlapped.
- **Library — The message about a missing library folder names the library by its name.** It
  reads, for example, The library "Foreign Shows Q" cannot use the path "Q:\No Such Folder". The
  folder does not exist, though the folder above it (Q:) does., where it named the library by its
  key, as in "for library foreign-shows-q".
- **UI — Regional languages show their names in the Edit Tracks language picker and their
  whole tag in the Tracks Preset Builder's Result.** The picker lists pt-BR as pt-BR Portuguese
  (Brazil) and es-419 as es-419 Spanish (Latin America), as the Language field shows them, and the
  Result shows a pt-BR track as pt-BR and an es-419 track as es-419, where it showed pt and es.
- **UI — The Preset list of the Tracks Preset Builder is as wide as the Preset list of the
  Column, Filter, and Style Preset Builders.** A long preset name is cut there as it is in the other
  builders, and the Name field beside it shows the whole name. The Description field takes a row
  of its own below them, as wide as the header, so a preset's description shows whole.
- **UI — An Episode Matching card no longer says that the newest episode has another number.** The
  blue note under a series' title on Metadata Matches says only why an order could not be fetched
  and what a media server shows that the table has no cell for.
- **UI — The panels of an Episode Matching card no longer repeat the table's counts.** Set in
  Plex, Set in Jellyfin, and Set in Emby say which files the server would show as the right
  episode, such as each file that matches the order, without the count the Matches on Disk column
  shows, until the count from the server's own list of the order arrives. The .plexmatch Files
  panel says its hints give Plex the episode of every file, or of each file Plex shows wrong,
  without the count the In Plex cell shows.
- **UI — A Jellyfin or Emby panel that says what to change in the server says Change in Jellyfin
  or Change in Emby.** Where the server reads the series' episodes from the other provider, or
  already shows the display order the clicked order needs, the panel says Change in Jellyfin or
  Change in Emby beside the step to take there, where it said Not possible. A Plex panel that says
  to choose Refresh Metadata in Plex, because Tabularr has no connection to ask that server with,
  says Refresh in Plex.
- **UI — Different Seasons says matches, not fits.** On TVDB's side of Compare Providers, the view
  says that an episode group on TMDB with the seasons of TVDB gives every Tabularr user an order
  that matches their files.
- **Docs — The website separates parts with a dash, not a middle dot.** The browser tab reads
  Tabularr, a dash, and what Tabularr is on the home page, and a page's title, a dash, and Tabularr
  on every other page, such as "Arch Linux - Tabularr". The home page's badge and the footer use the
  same dash, and so do the page titles of the preset website and the field names in its rule
  descriptions, such as "Video - Format".

- **Library — The message about two overlapping library paths says which path holds which.** It
  reads, for example, This path is inside "S:\Media\Foreign Shows", which is already a library
  path, and one library path cannot hold another., with "holds" for a path that holds a library
  path, where it said the paths "must not be parent/child of each other". The Add Library Path
  dialog, the save of every library, and the check of config.json use the same sentence, and the
  last two name both libraries.
- **UI — The In Plex, In Jellyfin, and In Emby cells say Not updated and All correct.** A TVDB
  order Plex still offers says Not updated, which fits on one line, where it said No longer
  updated, and pointing at it still says since when Plex gets no new data from TVDB. A server that
  shows every file as the right episode says All correct, where it said All right. Set Episode
  Order in Media Servers says Not updated under such an order too.
- **UI — An Episode Matching panel no longer repeats a media server's count.** The sentence such as
  "Plex shows 2 files as the wrong episode" is gone from the Plex, Jellyfin, and Emby panels,
  because the server's cell in the season table says the same. That cell opens Set Episode Order
  in Media Servers on the order the server uses now, and pointing at it says so.
- **Tasks — Write .plexmatch Files writes the hints where Plex lists another order that fits.** A
  series is no longer skipped with "Set that order on the series in Plex instead" when Plex lists
  another order that has every file at its own episode number. The run writes the hints of the
  order Plex shows the series in, whether it starts from Run Task or from an Episode Matching card.
- **Docs — The home page's headings say what Tabularr does.** The section on the data of other apps
  is labeled Sources, is headed "Every source, on the same row", and says "Tabularr reads the data from your media
  managers, your media servers, TMDB, and TVDB, so any of it can be a column beside the file's own
  tracks." The New Subtitles section is headed "Every new subtitle read against its video when it
  arrives", because only a person marks a subtitle checked, and its Fix picture is headed "Repaired in
  one step". The list of alerts in that section stands off the sentence above it, where it ran
  straight on.
- **Docs — The website's pages on matching say what matches instead of what fits.** The Plex after
  TVDB guide says "If no group numbers the episodes the way your files do, set the order back to
  Library default.", the Episode orders page leaves out the *Aired* order of "a series whose files are
  all at the same episode number in it", and the Metadata Matches page says "a name that matches
  moves the score nine times as far" and that another title "can match the year, the runtime, and the
  seasons as well". Fetch Other Orders says "whose files were not all at the same episode number in
  the *Aired* order", "to show which order has them at the same episode numbers", and "whose files
  are all at the same episode number in it". Matcher Calibration says the title, year, seasons,
  runtime, and original language "match your files best" and that "your file's runtime matches the
  accepted title", and the Libraries settings page says "a file that matches nobody, or more than
  one".
- **UI — Matcher Calibration names the cause File matches another.** The developer page's cause of a
  wrong pick whose file's runtime matches the accepted title reads File matches another, where it
  read File fits another.
- **Docs — Picture captions on the website show no asterisks.** The captions of the Episode orders
  and Views pages write *Wrong Order*, *Episode: No Match*, and *Tree View* as plain text, where they
  showed the asterisks around them.
- **Docs — The website's home page leads with the MediaInfo of every track.** The line under the
  headline reads "Tabularr reads the MediaInfo of every track in your files and the data from your
  media apps, and puts it all at your fingertips." It names no app, because the Works with logos
  below the picture name them.
- **Docs — The home page's description for search engines leads with the MediaInfo of every
  track.** It reads "Tabularr reads the MediaInfo of every track in your files and the data from
  Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, and puts it all at your fingertips. Find and
  manage your media from one table." It names Lidarr, Jellyfin, and Emby, where it named Sonarr,
  Radarr, and Plex.
- **Docs — The README leads with the MediaInfo of every track.** Its first sentence reads "Tabularr
  reads the MediaInfo of every track in your files and the data from Sonarr, Radarr, Lidarr, Plex,
  Jellyfin, and Emby, and puts it all at your fingertips." The first item of What it does describes the track
  columns, with a link to the manual's page on columns.
- **Deploy — The descriptions of the Debian and RPM packages and of the Linux app lead with the
  MediaInfo of every track.** They open with the README's first sentence, "Tabularr reads the
  MediaInfo of every track in your files and the data from Sonarr, Radarr, Lidarr, Plex, Jellyfin,
  and Emby, and puts it all at your fingertips.", so they name Jellyfin and Emby beside the apps they
  named, and they say cleaning subtitles where they said fixing subtitles.
- **UI — Read New Subtitles says what it read in plain sentences.** Its message on the Task
  Dashboard reads "Read 1 new subtitle. Its alerts show on the New Subtitles page."
- **UI — An alert in Edit Subtitles says only what a click opens.** The tooltip of an alert at the
  foot of Edit Subtitles ends with "Click the alert to open Sync to Audio.", without naming Edit
  Subtitles, which is already open.
- **Processing — Sync to Audio refuses one shift where a stretch of lines has a place of its own.**
  When one shift fits most of a subtitle far better than any other but a long stretch of its lines
  fits a place of its own much better, as in a subtitle timed for a copy with ads or another cut,
  the check now says No sync found instead of moving every line by the one shift. On the subtitle
  sync corpus this refuses 45 of the 76 wrong answers that took that path, and none of the right
  ones.
- **UI — The Media Tracks column presets show each track's format.** Media Tracks, Video Tracks,
  Audio Tracks, and Subtitle Tracks show the audio and subtitle Format, such as AAC or VobSub,
  where they showed the codec ID, show no Codec column for the video track, and head the video
  track's ID column ID. A copy of one of them that you saved from its template and never changed
  takes the same columns when you update, and a copy you changed keeps what you chose.
- **UI — Codec ID columns start wider and grow to three codec IDs.** Every Codec ID column, of the
  video, audio, and subtitle tracks and of the container, starts at 120 pixels, and with
  Auto-expand Columns on an Auto Codec ID column grows to 300 pixels, so a file with three
  subtitle codec IDs, such as S_TEXT/UTF8, S_TEXT/ASS, and S_HDMV/PGS, shows them whole.
- **UI — A track edit you put back in Edit Tracks no longer holds off a preset.** Clicking the
  trash twice, setting a flag and clearing it, or typing a title or a language back to what the
  track had leaves the track to the presets, so a preset you choose afterwards changes it as the
  Tracks Preset Builder's Result shows.
- **Connections — Tabularr sets a series in Plex to every order Plex lists for it, TheTVDB's
  included.** Plex still offers "Deprecated - TheTVDB (Aired)", "(DVD)", and "(Absolute)", but
  Set Episode Order, Set in Plex on an Episode Matching card, and Write .plexmatch Files treated
  them as gone after December 3, 2026. Whether Tabularr sets an order now comes only from the
  orders the server lists for the series when Tabularr reads it, for Plex, Jellyfin, and Emby
  alike. Where you choose one of TVDB's orders for a series that has not ended, Tabularr warns that
  Plex gets no new data from TVDB, so new episodes and changes at TVDB do not reach Plex in that
  order.
- **UI — The speech alerts name the lines.** New Subtitles, Edit Subtitles, and the step say
  Lines 2.8 s late, Lines 2.8 s early, Lines drift 1.2 s, and Lines in 5 parts instead of naming
  the audio, and a check that found no place to move the lines says No sync found, with a tooltip
  that says what that means and that you can still move the lines yourself with Basic Sync.
- **UI — Sync to Audio says Before the Sync.** The strip's middle row and the step video's switch
  say Before the Sync instead of Now, beside After the Sync.
- **UI — The Video Shows hides with the video.** In Sync to Audio, while Video is Hidden, the
  switch is hidden too, and it keeps its choice for when the video shows again.
- **Settings — Keep Speech Profiles is now Audio Reading Retention, and Most Space for Speech
  Profiles is now Most Space for Audio Readings.** The first says how many days Tabularr keeps what
  it read from a video's audio for the subtitle checks, and the second how much space those audio
  readings may take. Both settings keep their stored values.
- **UI — Only a person marks a subtitle as checked.** Sync to Audio, Basic Sync, a retime,
  and a saved timing change leave the subtitle waiting on New Subtitles, shown as it is after the
  change, and only Checked, Mark as Checked, or Mark New Subtitles as Checked mark it as checked.
- **UI — The rule and policy dialogs on the Title Tags page are named after their sections.** They
  read New Auto Tagging Rule, Edit Auto Tagging Rule, New Safety Policy, and Edit Safety Policy.
- **UI — Preview in an Auto Tagging rule's menu opens a dialog.** The dialog is titled with the
  rule's name and shows the counts, the conditions as one sentence, and the matching titles, as
  Preview Matches does, and the table no longer opens a row under the rule. Adding a starter rule
  opens its preview dialog, and adding a tag set says that Preview in each rule's menu shows the
  titles it would tag.
- **Connections — A connection that has never answered is held unavailable too.** After the same
  two failed checks in a row that hold a connection that answered before, Settings → Connections
  shows it as Unavailable with the monitor's reason, and tasks stop asking it and waiting for its
  timeout until it answers.
- **Tasks — Rename from MediaInfo keeps the quality Sonarr or Radarr holds while Allow Changing
  File Qualities is off.** The new name carries the quality the media manager holds, so its rescan
  of the renamed file never changes the quality, and the dry run says the quality stays and why,
  naming the connection where the permission can be turned on. A file whose only change would be
  its quality is left alone with a heading that names the connection, such as "The name keeps the
  quality Sonarr 4K holds".
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name each media
  server they could not read.** The run's message names the servers with why, once, and the run
  ends Completed with errors. A server the connection monitor holds unavailable is left out and
  sent nothing, and the message says since when.
- **Processing — The subtitle sync to the audio refuses fewer subtitles it can line up.** A subtitle
  whose lines are each a little early or late, so that no stretch of a few minutes is sure of its
  shift, is lined up when the shift of the whole file stands far above every shift far from it,
  which another video's subtitle never does. A subtitle timed for 23.976 frames a second against a
  video at 24, or the other way round, gets that exact speed. On the test set it refuses 197 of
  6,650 subtitles where it refused 402, and it still refuses every subtitle of another video.
  Nothing runs it yet, so nothing changes until Sync to Audio lands.
- **Processing — The subtitle sync to the audio no longer moves a subtitle that is already right.** A
  song or signs listed after the last line of dialogue are no longer taken for a second disc, and
  a fine step that would move a subtitle whose best shift is no change by more than half a second
  is not taken. An answer within half a second of no change, rather than three tenths, leaves the
  subtitle as it is.
- **Processing — The subtitle sync to the audio finds more of the ad breaks of a television
  recording.** Each two minutes of a subtitle propose a shift of their own, so the stretch between
  two ad breaks close together gets its own piece, and a piece that stands far above chance is
  kept though a shift a few seconds away scores nearly as well. On the test set, 47.8% of the
  subtitles with ad breaks come out right where 38.8% did.
- **UI — An embedded text track is a timing reference only once the audio agrees with it.**
  While Check New Subtitles Against the Audio is For Every New Subtitle, New Subtitles compares a
  new subtitle with a track inside the video only after the track was checked against the audio
  once and found in sync, and uses the audio itself when the track is off.
- **Settings — Audio Reading Retention and Most Space for Audio Readings are on the Scanning page.**
  They show while Show Advanced is on.

- **UI — Set Episode Order shows one fact at a time.** For one series held by two or more media
  servers, the Media Server menu is the first cell over the list, and it works while the series
  reads and after the read fails. "No file on your disks changes." stands beside Cancel and Set
  Order. A file in two libraries counts once, the note that Set Order changes every library shows
  only once New Order differs from Order Now, and every warning looks alike.
- **UI — The Episode Matching card and Set Episode Order say only what a person needs.** Each panel,
  callout, and note says one fact, a warning says only the problem with its fix as a button or a
  short instruction, and the reasons are in tooltips and the manual. Write Files on a card reads
  Write .plexmatch Files.
- **UI — Text calls an episode's title its episode title.** Metadata Choices, the File Naming
  settings, task descriptions, and the manual say episode title, file name, and folder name where
  they said a bare name.
- **UI — Every icon picker finds icons by what they show, not only by their names.** Each Font
  Awesome icon carries the search words Font Awesome publishes for it, each symbol carries its
  Unicode name and more words, and Tabularr keeps one list of synonyms for the words people type,
  so searching for block finds a cube, a square, a ban sign, and a stop sign. The closest icons come
  first: an icon whose name holds the word, then one whose own search words hold it, then one a
  synonym finds. Recommended and Automatic use the same synonyms. When the Icon library tab finds
  few icons for one word, it also searches for up to four of the word's synonyms and says which
  ones above the results.
- **Tasks — The first part of a split plays its last 10 seconds in Staged Files.** The button in the
  Outputs panel of a Split Multi-Episode Files row reads Last 10 s and plays the last 10 seconds of
  part 1 before the cut, where it played the last 30, because a few seconds show whether the part
  ends well at its cut.
- **Connections — Choices for Every Connection in setup is proved to set Jellyfin and Emby.** Allow
  Writing Watch History, Allow Setting Episode Orders, and Allow Locking Metadata each set Plex,
  Jellyfin, and Emby when turned on or off, and Allow Changing Library Agents sets Plex alone.
  Tests now cover each one, and a server added before the step is saved takes the switches.
- **Connections — Choices for Every Connection are the starting permissions of a server added
  later.** A Jellyfin, Emby, or Plex added after the Connections step is saved, in setup or on the
  Connections page, starts with the permissions the step's switches hold, so the switches read On
  or Off again rather than Differs by connection. On an install whose step was saved before, a new
  server starts with each permission every server that offers it has on.
- **Tasks — Rename Temporary Episode Names is now Rename Temporary Episode Titles.** The task, its
  manual page, and the links to it use the new name, and the old manual address leads to the new
  page. A saved run, preset, schedule, or trigger of the task keeps working, and a preset or trigger
  named after the task takes the new name.
- **UI — Title Matching, Media Server Matching, and Compare Providers say one fact in each line.**
  The line under a view's name, each empty view, and each note say one thing, and what a view lists
  and how its rows are ordered is in a tooltip.
- **UI — Recommended in the icon picker also finds icons by Font Awesome's search words.** It
  searches the words Font Awesome publishes for each icon, as the Icon library tab does.
- **UI — Merge into Another Tag, Link, and Set Appearance in Title Tags are 640 pixels wide.** Each
  holds one to three fields, so it is as wide as the group dialog, and each description shares its
  row with its field. The other large dialogs keep 900 pixels, because what they hold fills them.
- **UI — Set Episode Order's strip over the list is one panel.** It names the server's library, gives
  Order Now its order's whole name with *The library's default* on the line under it, and points
  with an arrow from Order Now to New Order.

- **Settings — Web Workers says when a worker uses its memory.** A new worker uses little memory
  until it answers pages, and up to about 100 MB once it has answered pages of a large library,
  most of which goes back to the system when the worker restarts after Tabularr sits idle. The
  setting's description, the manual's General page, and the More web workers guide say so.

- **UI — Shipped column templates head their columns in whole words.** `SE` is Season and Episode,
  a `#` over a track count is Audio Tracks or Subtitle Tracks, `V:ID`, `V:Format`, and `V:Title` are
  Video ID, Video Format, and Video Title, and Series Completion's percents are Title Percent
  Complete and Season Percent Complete in columns wide enough to show them. The filter AAC Video is
  Video with Only AAC Audio, which is what it finds. A preset saved from one of these templates and
  never changed takes the new headers or name when Tabularr updates, through schema step 315.
- **UI — A toolbar's combo box is as wide as the name it shows.** The Styles, Columns, Filters, and
  Libraries boxes of the media toolbar, and the Alerts and Status boxes of New Subtitles, were as
  wide as their longest name, so a short name such as Default sat before a wide empty gap while the
  boxes beside it were cut. Each box now takes the width of the name it shows, with the same gap
  before its arrow as at its left edge, and changes width when another name is picked. Its open
  list is still as wide as its longest name, and a combo box in a form, a dialog, or the settings
  keeps the width of its longest name.
- **Connections — A connection that did not answer says why, in one sentence, everywhere.** The
  Test button, the line on the Connections settings page that says why a connection is
  unavailable, and the tasks name the connection, the address Tabularr asked at, and what went
  wrong: nothing accepting connections there, a name that could not be found, a request that ran
  out of time, a secure connection that failed, a refused API key or token, an error of the
  service's own, or an answer Tabularr could not read. For example, "Sonarr did not answer at
  127.0.0.1:8989; nothing is accepting connections there."
- **Connections — A task names the connections that did not answer first, and only once.** Get
  Recent Changes from Managers and Servers, Sync Title Tags, Prune History and Logs, the media
  server syncs, and Finish Media Server Reads open their closing line with one sentence that names
  together every connection that did not answer and what that leaves for the next run, followed by
  why, rather than one sentence per connection after the counts, where the Tasks page cut it off.
  A connection the connection monitor already holds unavailable is not sent a request, and the
  sentence says it was left out, since when, and why.
- **Connections — Fetch Other Orders, Look for New Orders, and Ask the Subtitle Manager name the
  connections that did not answer first, and only once.** Their message opens with one sentence
  that names TMDB, TVDB, the media server, or the subtitle manager that did not answer, and why,
  and a connection that did not answer is not asked again for the series or the requests after it.
  A connection the connection monitor holds unavailable is not asked at all, and the sentence says
  since when. Fetch Other Orders and Look for New Orders end Completed with errors, because what the
  other connections answered was still done.

- **UI — The task chips in the media table are calm to look at in both themes.** A chip that a
  task drew in its updated, waiting, working, or put-off state is a white icon on a mid-tone fill,
  as a failed chip already was, so a renamed file no longer shows a black icon on the bright
  highlight color. A blocked or unchanged chip keeps a pale fill with text that is easy to read.
  The same colors draw the chip, the label that grows out of it, and the chip on a Posters view
  card, in the light and the dark theme, and a working chip no longer spins.
- **UI — Each task has an icon of its own that says what it does to a file.** No two tasks share
  an icon any more, so the chip in the media table names the task that ran, and tasks of one kind,
  such as the rename tasks, use icons from one family. Rename from MediaInfo shows a pen and ruler
  rather than the tag Add Release Group Tags now shows, and the chip shows the task's icon in every
  state, waiting, working, and failed included, with the state in its color and its hover text.
  The new icons show in the media table, the Run Task dialog, the task monitor, and the Task
  Presets page.
- **UI — Library Links, Metadata Compare, and Release Dates Compare show Jellyfin and Emby beside
  Plex.** Each of the three column templates shows the same Jellyfin and Emby columns beside each
  Plex column, under headers that name the server, such as Jellyfin Title and Emby Release, and
  leaves out a column a server never fills, such as whether Emby can read a file. A column preset
  saved from one of them and never changed takes the new columns when Tabularr updates.
- **UI — People and Ratings writes Rotten Tomatoes in full.** The headers RT Critic and RT Audience
  are Rotten Tomatoes Critics and Rotten Tomatoes Audience, in columns wide enough to show them.
- **UI — Three filter templates are named for what they find.** Added This Month is Added in the
  Last 30 Days, Changed This Week is Changed in the Last 7 Days, and Truncated / Damaged Files is
  Truncated Files, which says that MediaInfo marks such a file as truncated. A filter preset saved
  from one of them and never changed takes the new name when Tabularr updates, unless another
  filter preset has that name already.
- **UI — Yes and No Marks and Yes and No Dots mark an answer that is neither good nor bad in blue
  and gray.** TheTVDB's Is Movie, TMDB's Video, In Production, Own Key, Explicit, and Has Trailer
  show yes in blue and no in gray, where they showed yes in green and no in red, and every other
  field keeps its green and red. A style preset saved from either one and never changed takes the
  new colors when Tabularr updates.
- **UI — Media Tracks and Video Tracks head the container column Container.** It read Format beside
  the video track's V:Format. A column preset saved from either one and never changed takes the new
  header when Tabularr updates.
- **UI — A bitrate in Mbps or Gbps shows one decimal.** A Bitrate column in the Mbps style, or in
  the Mbps and Gbps steps of the Auto Scale style, shows one decimal, such as 24.5 Mbps, where it
  showed two.

- **UI — The Delete dialog's buttons say what they trash, and each mode lists its files.** Trash
  Selected and Trash All are gone. Files mode's button says how many files it trashes, such as
  Trash 15 Files, and Folders mode's red button says how many folders and files, such as Trash 5
  Folders (66 Files). Under the question, a list you can open names the files the button acts on,
  grouped by folder, and in Folders mode it marks each file the filters hide, and a line says how
  many there are and of what kind, such as "The 5 folders also hold 51 files the filters hide, 12
  of them videos." A long list names its first 50 files and counts the rest.
- **UI — Move to Folder and Copy to Folder follow the table's filters as Delete does.** Files moves
  or copies exactly the checked files the table shows, and Folders takes the selected folders and
  the folders the selected files are in, each whole with the files the filters hide, from a title
  folder down. The dialog opens on Files whenever the selection holds files. Its button says what
  it acts on, such as Move 15 Files or Move 5 Folders (66 Files), with the Folders button in red,
  and Folders marks each file the filters hide and says how many there are and of what kind.
- **UI — The folder picker's header row checks every row it shows.** Every list in the folder
  picker starts with a header row whose box checks every row the list shows, shows a bar when
  only some of them are checked, and clears them when all are, so the Select All button under the
  list is gone, and the line under the list keeps the count of what is checked and Clear at the
  size of its sentence. A switch beside the path goes between Libraries and Library Paths, in
  place of the All Library Paths row. The picker of Run Task, of the destinations of Move and
  Copy, and of Scan This Path all work this way.
- **UI — Every library path in the folder picker names its library.** On Library Paths, the list
  has a Folder column and a Library column, so each folder names the library it belongs to, such
  as Kids Shows, and a folder in two libraries names both.
- **UI — Delete's Titles mode lists the files of each title.** Under each title's name and file
  count, the list you can open under the question names every file the Delete Title button moves
  to the trash, grouped by folder as Files and Folders group them, and marks each file the table's
  filters hide with Hidden by filters. A long list names its first 50 files across every title and
  counts the rest.
- **UI — Scrolling the cue list turns Follow video off.** In the subtitle preview of Edit Subtitles,
  of New Subtitles' Review, and of each step's preview, a scroll of the cue list with the wheel, a
  touch, the scroll bar, or a key turns Follow video off and its switch shows Off, so the list stays
  where you put it while the video plays. Turning the switch on again jumps back to the cue that is
  playing.
- **UI — A bitrate in Kbps shows whole kilobits.** A Bitrate column showed kilobits with two
  decimals, such as "4,000.25 Kbps", and now shows "4,000 Kbps", in the Kbps style and in the Kbps
  step of the Auto Scale style.
- **UI — Template names and descriptions say what each one shows.** The filter template English
  Audio No Subs is English Audio Without English Subtitles, Plex Title Mismatch says it finds titles
  that Tabularr names differently from Plex, and the Starter Rules tag set names its rule for a
  wrong media server match, which covers Plex, Jellyfin, and Emby. Movie Browser and TV Episode
  Browser name the resolution among what they show, and Metadata Compare and Release Dates Compare
  write TVDB in their headers, such as TVDB Year, where they wrote TheTVDB.
- **UI — Every list Tabularr shows is its own combo box, the same in every browser.** The lists
  that the browser drew before now open as Tabularr's own menu, which follows the theme, opens
  upward near the bottom of the window, and answers the arrow keys, typing, Enter, Escape, and
  Tab as every other list does. A long list, such as a list of languages or of episodes, has a
  search box at its top. This covers the Media Server list and the order lists of Set Episode
  Order, the episode lists of Compare Episodes, the season picker of Title Matching, the lists
  of Edit Title, Long Name Handling in Bulk Rename, Quality in Release Info, the local folder of
  a path mapping, the lists of the Tracks Preset Builder, the lists of the Upload step and the
  video list of a received subtitle in Edit Subtitles, and the Format of the MediaInfo, mkvmerge,
  and FFprobe viewer. Each list posts the same value as before.
- **UI — Every date and time field opens Tabularr's own calendar and list of times.** The Library
  Scan time in Setup, the start date and time of a schedule, the dates of Export Library List,
  the As-of Date of List Library File History, and the dates of a filter condition open a
  calendar or a list of times that follows the theme and opens upward or to the side where the
  window is short of room. A date can still be typed, a date outside the field's earliest or
  latest day is marked as wrong, and each field posts the same format as before.
- **UI — The local folder list of a path mapping says when it has nothing to suggest yet.** Until
  the connection reports its folders, the open list says that Tabularr has no folder to suggest
  and that the folder can be typed, rather than open as an empty strip.
- **Docs — The coding standards and the style guide say that Tabularr draws its own menus.** They
  name the combo box and the date field each list or picker uses, and give the reason: a menu the
  browser draws ignores the theme, opens where the browser chooses, and differs between browsers.
- **Performance — Get Recent Changes reads a Jellyfin or Emby library once a run while the server
  still saves new items or a TV library's count of episodes differs.** A flood of changes larger
  than one part of 1,000 titles read such a library again for every part, because a read that
  waited for items the server had not saved yet, or that checked a TV library show by show, did
  not count as a read of the library. Both read every change the server lists up to their start,
  so they count now, and the later parts read only the titles they name in other libraries. A
  title of such a library that the server saved again after the read passed it is read by the next
  run, because Jellyfin and Emby give no time for a change to tell it from one the read answered.

- **API — A trigger report that joins a waiting rescan says when that rescan starts.** When a
  report from Sonarr or Radarr names files missing from disk and joins a rescan already waiting,
  `startsInSeconds` is the seconds until the soonest of the named runs starts, from the joined
  run's own start time, rather than the settle time of a new run. The field is left out when no
  named run has a set start time, such as a run that is already under way.
- **Docs — The manual says when Tabularr reads a media server again after a scan.** The
  Connections topic, the Plex, Jellyfin, and Emby guide, and the Library Scan page say that Finish
  Media Server Reads reads each changed title 1, 5, and 15 minutes after the scan, and that Get
  Recent Changes from Managers and Servers reads it after that, rather than six reads over about
  two hours.
- **Internal — A running worker brings an older database copy swapped in up to its schema.** On a
  data root that holds `shared-copy.json`, a started worker that finds the database copy at an
  older schema than its code brings it up as its own boot would, the main checkout's code with
  every step and a worktree's only with the steps develop has. A data root without the file, which
  is every install, gets no new check.
- **UI — An Episode Matching card shows what each media server shows in the server's own column.**
  On the row of the order a media server shows the series in, its column in the season table, In
  Plex, In Jellyfin, or In Emby, says how many files it shows as the wrong episode and as no episode,
  such as 20 wrong and 1 missing, each on a line of its own, or All right, or Not read yet, and a
  count opens that server's Set Episode Order in place. The blue note under the title now says only
  what the table cannot show, such as why an order could not be fetched or what a server shows
  whose order has no row, and a card with nothing of that kind has no note.
- **UI — TMDB shows its square logo everywhere, at the size of TheTVDB's.** TMDB's wide logo is
  gone, and TMDB has a square logo for a light ground, one for a dark ground, and one in a single
  color, as every other service has, so the dark theme shows TMDB's logo for a dark ground. Settings
  → About, the connection cards and the Add Connection dialog, Metadata Priority, the media panel's
  ratings and Links pane, and the website's home page and About page all show the square logo
  beside TheTVDB's at one size.
- **UI — Unlinked Records shows TMDB's and TheTVDB's logos at one size.** The headings of the Links
  to TVDB and Links to TMDB columns show both providers' square logos, large enough to recognize
  TheTVDB's, and the heading row keeps its height.
- **UI — Title Matching's comparison shows TMDB's and TheTVDB's logos at one size.** The headings of
  the TVDB and TMDB columns show both providers' square logos, centered on the heading's text.
- **UI — The media panel's Metadata line has no shadow.** The line that names where a title's
  details came from, such as "Metadata from Sonarr, Plex, and TMDB", is drawn without the dark
  shadow around its letters.
- **Settings — The starter rule Wrong Media Server Match looks at every media server.** It takes
  the place of Wrong Plex Match, which looked at Plex alone, and tags a series where Plex, Jellyfin,
  or Emby shows a file as another episode than the one its name says. A Wrong Plex Match rule you
  added and never changed looks at every media server after the update and keeps its name and its
  tag, and one you changed stays as you left it.
- **Tasks — A canceled run says on the Task Dashboard what it did before it stopped.** The line
  under the task's name reads "Canceled before any file was renamed." or "Canceled after 3 files
  were renamed.", in the task's own words, a dry run says how many files it found that would
  change, and a finder says how many files it checked, where the row said only Canceled before.
- **UI — Compare Episodes names a file Sonarr has no record of by the title its file name holds.**
  Such a file was listed by its whole file name, so a row read "Pokemon (1997) - S21E01 -
  [HDTV-1080p][8bit][x265][AAC 2.0] - A Dream Encounter.mkv" beside episodes named by their
  titles. It reads "A Dream Encounter" now, and a file name that holds no title still names the
  file.

- **UI — Settings lists draw again only the rows an action changed.** The Notifications, Script
  Tasks, Task Presets, Triggers, Trash, Backups, Library Lists, and Watch History lists, the
  Events history, the Updates section, and the status of the tools now change only the rows that
  changed after an action, so a fold you opened, the control that has the focus, a selection, and
  the text you typed stay as they were. The Task Monitor's footer changes in place the same way,
  so its buttons keep the focus while the run's counts change.
- **UI — The Status page's Health section and the Title Tags page's app cards change in place.** A
  refresh changes only what changed in them, in the top bar's health badge, and in the page's
  header line, so the place you were on stays where it was.
- **UI — The button on the library access notice is named Open Library Access.** It opens the
  Library Access page, and its link and its menu item carry the same name. The button on the
  notice that new subtitles arrived is named Open New Subtitles, because it opens the New
  Subtitles view.
- **UI — An Episode Matching card says why its series is in its group in a blue note under its
  title.** It says what keeps the series out of an order that fits, by kind, such as "In the
  closest, TVDB Aired, 5 files are at another number and 1 matches no episode", or that 4 files are
  to review in an order that has every other file at its number, and for a series TheTVDB lists in a
  random order, that TVDB lists it so and a person checks each file. A media server that shows files
  wrong is named in the same note, and the note replaces the line that said it under the facts.
- **UI — An Episode Matching card is drawn again in its own place after an action.** A Set, a Hide
  or Unhide, a finished task, or a live update patches the one card where it stands, keeping the
  page's scroll and the focus, and the counts in the menu follow. A card whose series now belongs
  in another group stays where it is and says where its series moves when the page is loaded again.
- **UI — The name column of an Episode Matching card's season table is as wide as a name of about
  30 characters with its Closest tag.** A longer order name ends in an ellipsis and shows in full
  when you point at it, and the tag beside it always shows whole.
- **UI — A badge holds a short word, and a sentence stands beside it as text.** The Result column
  of Set in Media Servers on Metadata Matches shows Set or Warning in a small badge and the outcome
  as ordinary text below it, which wraps at whole words, such as "Plex's list of this order puts 2
  files at another episode or leaves them out: S06E06, S06E07." A managed tool that cannot run on
  the Managed Tools section of Settings says Not available in its badge and names the programs
  Tabularr cannot find in a line below it. A badge that wraps a long value, such as a path, takes a
  small corner instead of a round end.
- **UI — Setup's comparison of the apps' settings and the guides name Jellyfin and Emby where a rule
  holds for every media server.** An order set for a show in Plex, Jellyfin, or Emby comes before a
  library path's Episode Order, and the names and episode numbers guide, the Scan & Update guide,
  and Split Multi-Episode Files say so for all three servers.
- **Tasks — Find Tracks Longer Than Video names the kind of track it compared.** A file listed
  as Within video now reads, for instance, "Every audio track ends within 10.0 s of the video",
  or "Every audio and subtitle track" when the run compares both, rather than "Every track".

- **Connections — A Sonarr, Radarr, or Lidarr that never answers holds a task for 30 seconds on
  each title, not two minutes.** A read of one title or one setting, such as a series, its
  episode files, or its tags, now waits 30 seconds for the answer, so a manager that accepts the
  connection and never answers, as a frozen one does, costs Add Release Group Tags and every other
  task 30 seconds for each title it asks about. A manager that is slow but working still answers
  in time: the slowest read measured on a small machine took 3.4 seconds. A lookup the manager
  forwards to its metadata service, a rename preview, and a command still wait two minutes,
  because each does long work before it answers.
- **Processing — Split Multi-Episode Files says how far apart two cuts that fall too close are.**
  A file left whole because two cuts fall less than a minute apart now says the gap in seconds and
  both times to the tenth of a second, such as "Two cuts fall 59.96 seconds apart, at 11:40.0 and
  12:39.9", where it said the same time twice for cuts a fraction of a second apart.
- **UI — Live updates patch more of the page in place.** The notice that the first library scan
  runs, the Libraries page's notices about MediaInfo still to read and refreshes still owed, the
  library statistics panel, the Title Tags page's list of groups and its list of tags, and Setup's
  webhook and add results now change only what changed when a live update arrives, so a fold you
  opened, the place you scrolled to, and the control that has the focus stay as they were.
- **UI — A notice with a button keeps its message readable.** When the button's label is long
  beside a short message, the button moves under the message instead of squeezing it into a
  narrow column.

- **Processing — Split Multi-Episode Files follows Allow Unconfirmed Cuts as its name reads.**
  With the option off, which is the default, a file whose cut no black screen or chapter mark
  confirms is no longer cut at the exact half and held in Staged Files. It is left as it is, and
  the task monitor lists it under Blocked with the time and what would cut it, such as "No black
  screen or chapter mark near 11:47, so the file is not split" and "Turn on Allow Unconfirmed Cuts
  to cut it at the exact half." With the option on, the cut is made at the exact share of the
  runtime and the parts follow Auto-accept Output like any other split, and the task monitor says
  that the cut is at the exact half because no black screen or chapter mark was found. A cut at a
  chapter mark, and a cut at a black screen far from where it was expected, follow Auto-accept
  Output too, and the file's row in the task monitor, and in Staged Files when the split waits
  there, says why the cut is where it is. Only a subtitle file whose times cannot be moved still
  holds the split in Staged Files for a look. Allow Unconfirmed Cuts decides only a cut that
  nothing confirms, so a file a black screen or a chapter mark confirms is cut at the same place
  with the option on or off.
- **Docs — The website's home page shows a Split Multi-Episode Files run in the task monitor.** The
  picture beside "Check what a task made" is a run over four files of two episodes of SpongeBob
  SquarePants, each split into two parts that wait in Staged Files, with each part's name and where
  it starts, in place of the dry run of Convert Embedded ASS to SRT.
- **Library — A series whose episode order comes from Sonarr is numbered by TVDB's order.** Sonarr
  numbers your files in TVDB's order, so Tabularr now numbers such a series by TVDB's order of the
  same kind, such as TVDB Aired, where it used TMDB's before. An order you chose yourself, and an
  order a Plex server sets through a TMDB episode group, stay as they are, and a series without
  TVDB's episodes stays on TMDB's order. The icon of Tabularr in a card's Used By column, the
  warning about the next episode, Next Episode at Same Number, and Rename Files to Episode Order all
  follow the order Tabularr numbers the series by, of either provider.
- **UI — Episode Matching compares every order of TMDB and TVDB, on every media server.** A series is
  Episode: Matched when the order Tabularr numbers it by, of TMDB or of TVDB, has every file at its
  episode number and no media server shows a file as the wrong episode. It is in Episode: Order
  Found when an order of either provider has every file at its number but is not set yet, and in
  Episode: No Match only when no order of either provider has. Plex, Jellyfin, Emby, and a series
  on no media server are judged alike, so Episode: Kept on TVDB is gone, and Pin to TVDB… stays in
  the right-click menu of several series. A series matched on TVDB alone now has its card, Episode:
  Missing TMDB is now Episode: Missing a Match and holds a series with neither provider's episodes,
  and you can hide a series matched on TVDB alone. A card lists every TVDB order a scan or Fetch
  Other Orders stored, such as DVD, Absolute, and the alternate orders, beside TMDB's, Fetch Other
  TMDB Orders is now Fetch Other Orders and asks both providers, and Closest is the order of either
  provider with the most files at the same episode number. The In Plex column and every line about
  Plex show only where a Plex server holds the series.
- **UI — Set in Tabularr sets any order of TMDB or TVDB.** The Tabularr panel of an order on a
  series' card under Episode Matching offers Set in Tabularr for every order the card lists, TVDB
  Aired, DVD, Absolute, and TVDB's alternate orders included, so you can number a series the way
  Sonarr numbers its files. It saves the order as the series' Episode Order in Metadata Choices:
  it takes back an order chosen for the other provider, makes
  the order's provider the series' first source, and fetches the series' episodes from it again,
  and Undo puts back the order and the first source the series had before. Episode: Set by You
  lists TVDB's orders you set beside TMDB's.
- **UI — Title Matching asks about TMDB only when Series Matching does.** Title: Potential Match,
  Title: Missing TMDB, and the top bar no longer ask about a TMDB match for every series while
  Series Matching, on the Metadata page of Settings, is TVDB alone, because Episode Matching needs
  no TMDB match. Episode Matching works while TMDB or TVDB is turned on.
- **Library — Tabularr names Norwegian Bokmål with its ring.** Every list, filter, and alert
  that said Norwegian Bokmal now says Norwegian Bokmål, and a subtitle or a track named Norwegian
  Bokmal, Bokmal, or Bokmål is still read as Bokmål.

- **Performance — Get Recent Changes reads a Jellyfin or Emby library at most once a run, also
  when it read only what changed.** A library read by its changes since the last read counts as
  read for the rest of the run, as a library read whole does, so a later part of the same changes
  does not read it again.

- **UI — Show Folder Values is off by default.** Folder rows in Folder View show their folder's name
  across the row and no longer show what the files inside them share, because the table looks
  neater without the values. To see the values, turn on Show Folder Values in the Folder View group
  of the media table's options menu, or under Appearance on the Media Table page of Settings. If you
  turned the setting on or off yourself, or saved the Media Table page of Settings, Tabularr keeps
  the value you have.
- **Internal — Tabularr is analyzed with PHPStan 2.3.** Every finding the new version reports is
  fixed in the code or its test, and the custom rules and their tests run as before.
- **Internal — The bulk-read rule reads the bound a list of IDs gives.** `SqlBoundList::in()` and
  `SqlBoundValues::of()` build a list of bound values that the rule reads as a bound when its column
  names a few rows, and the rule now reads SQL built in steps and a hole of another kind as text it
  cannot vouch for, so a read it passed before because of a hole is now bounded or marked.
- **Performance — A page reads the database's change marks once.** A page load or a list that asks
  for several kept counts reads the marks that say whether a table changed once and gives them to
  each kept count, until the request writes, so the Media page runs 66 statements where it ran 87,
  and the top bar's alerts 22 where they ran 40.
- **Docs — The website draws the default of an option the page fills in as Filled in by the
  page.** The options table of Keep as One Title showed Title Pair to Join with the default 0, a
  value the option refuses, and the restore tasks did the same.
- **UI — An Episode Matching card shows one episode order at a time.** A card opens with one
  sentence that says which order has every file at the same episode number, or that none has and
  which comes closest, and whether the series already shows right in Tabularr and on every media
  server. Clicking an order's name in its season table gives that row a highlight and shows what
  the order would do in Tabularr, on each media server, in the .plexmatch files, in the files on
  disk, and on TMDB or TVDB, each place saying Done, Not needed, or Not possible with its reason, or
  offering the button that does it. Clicking the name again closes them. This replaces the list under the card in 0.1.0-beta, which mixed several orders and
  ranked one of them first, and the menus on the names of the orders. The order Tabularr uses is no longer in bold, because its
  icon in Used By marks it, and the On Disk row is the only bold row of the table, because every
  order is compared with it.
- **UI — Each media server's panel on an Episode Matching card says what the server shows.** What
  Each Media Server Shows under the card and the line about TVDB's orders in Plex
  are gone, and each server's panel says how many of the files it shows as the right episode, with
  the media servers' panels together after Tabularr's. Set in Plex says how many files Plex would
  show as the right episode in the order, and warns first when that is fewer than Plex shows now. A
  Jellyfin or Emby server that reads a series' episodes from TVDB says that its display orders are
  TVDB's and where to change it, and the .plexmatch Files panel says when Tabularr has not read the
  order Plex shows the series in yet.
- **UI — Every panel on an Episode Matching card holds its state or its button beside its name.**
  Done, Not needed, and Not possible are badges, green with a check, gray, and blue, so none looks
  like a button, and the panels of a row line up. The buttons are named for what they do, because
  the panel names the place: Write Files, Rename Files, and Open on TMDB or Open on TVDB. A panel's
  sentence is in the text's color, which reads clearly in the dark theme too.
- **UI — Episode Matching offers Write .plexmatch Files only where the task would write a file.**
  The card offered it where the task then wrote nothing, such as for an order Plex does not show
  the series in or when Plex lists an order that has every file at its own episode number. The
  panel and the task now ask the same rule, and the panel says why the task would not write one.
- **UI — The .plexmatch tasks say every file is at its own episode number.** Write .plexmatch Files
  and Remove .plexmatch Files said that every file fits an order, and now say "Every file is at its
  own episode number in" the order Plex uses, and that Plex lists another order "which has every
  file at its own episode number".
- **Tasks — Finish Media Server Reads reads a file again at most three times.** A file a media
  server has not listed yet after a scan is now read again 1, 5, and 15 minutes after the scan,
  where it was read up to six times over almost two hours, so the scans the folder monitor starts
  as the episodes of a season arrive no longer bring a task every few minutes. Reads that fall due
  within 2 minutes of each other run as one task, where the window was 30 seconds. After the third
  read the file waits for the server's next scan of its library, and Get Recent Changes from
  Managers and Servers reads it once the server lists it. A file that an earlier version left
  waiting for a fourth or later read gets none and waits for the library scan instead.
- **UI — New Subtitles tells a subtitle with no language apart from one with the wrong language.**
  A subtitle whose name gives no language, and whose text reads as French, now shows French, no tag
  beside the green check, where it showed Reads as French, the alert of a subtitle whose name gives
  another language than its text. So a row under No Language Tag no longer looks like one under
  Reads as Another Language.
- **UI — The preset builders say which fields of the preset need a source you have not set up.** The
  Style, Column, and Filter Preset Builders now say that the preset uses fields from that source,
  such as NFO Files or Sonarr, then what stays inactive, stays empty, or matches nothing, and then
  how to set up each source, such as turning on Read NFO Files for a library path or adding a
  Sonarr connection on the Connections settings page. A preset you did not make, such as Tabularr
  Default, can hold fields of a source you never set up, and the note read as if you had turned it on.

- **Performance — A library scan no longer waits on the track extractions Read New Subtitles started.**
  While a library scan runs, the extractions of embedded subtitle tracks that Read New Subtitles asked
  for wait, and they go on once the scan ends. An extraction that Edit Subtitles or an open page asks
  for still runs during a scan and goes before them, because a person waits for it.
- **Performance — New Subtitles draws its list without waiting for the Alerts menu's counts.** The
  list is drawn first, and the Alerts menu asks for how many subtitles show each kind of alert once
  the list is on screen, so counting a large list no longer holds the page back.
- **UI — Edit Subtitles says which subtitles Move to Trash left where they were, and when they can
  go.** Tabularr leaves a file that a program wrote less than 2 minutes before, in case it is still
  being written. When Move to Trash leaves a subtitle for that reason, Edit Subtitles now names it and
  says the time from which it can move to the trash, so you know when to apply Move to Trash again.
- **UI — The reasons under Ask Connections to Rescan say where a library path's media servers are
  chosen.** When no media server is asked to rescan, each reason is a whole sentence that says what is
  missing and where to change it, under Media Servers in the settings of the library path.
- **UI — An episode order's name stands out inside a sentence.** Every episode order's name inside a
  sentence, such as TMDB Absolute from Aired on an Episode Matching card's header line and its ways
  out, *Write .plexmatch Files*, the Order tab, *Compare Episodes*, and *Set Episode Order in Plex*,
  is drawn at a medium weight, so it no longer blends into the words around it. The names in the
  season table stay as they were.
- **UI — The season table heads its counts Matches on Disk.** The season table on an Episode
  Matching card and on the Order tab heads the column of counts *Matches on Disk*, whose tooltip says
  it counts the files on disk that have the same season and episode number in the row's order, and
  On Disk's cell in that column says how many files on disk every order is counted against, such as
  60 files.
- **UI — A movie's Video cell on New Subtitles tells two videos apart by their codec and their file
  name.** When two videos of a movie show the same release group, each adds its video codec after
  the group, such as Bluray-1080p NCmt x265. A video that nothing gives a quality or a resolution
  shows its file name, with the whole name in its tooltip, and shows its resolution once MediaInfo
  reads the video, without a reload.
- **UI — Empty Trash's question says what it deletes in words.** The question says how many files it
  deletes from the trash and their size, and that a file already gone from the disk is marked as
  gone.
- **UI — Edit Subtitles' Move to Trash step draws its icon in red.** The step's icon is red in the
  stepper and over its list, as its row in the More menu and its button are, because it moves files
  to the trash.
- **UI — The Order tab shows the season table of the series' card and changes nothing.** A series'
  Order tab in the media panel draws the same season table as the series' card under Episode
  Matching on Metadata Matches, with the On Disk row, how many files each order has at the same
  episode number, In Plex, Closest, and the Used in Tabularr tag, and says in a sentence when no
  order is compared yet or no Plex server shows the series. Its two Automatic choices, In Use, Set
  in Tabularr, Set in Plex…, and Compare are gone from it, because Metadata Matches offers each of
  them.
- **UI — Fetch Other TMDB Orders and the next episode's warning move to the series' card.** The card
  of a series under Episode Matching offers *Fetch Other TMDB Orders* until TMDB's other orders are
  fetched, and shows the warning that the next episode will have another number with *Hide for This
  Series* beside it. The Order tab still shows the warning.
- **UI — Each view of Metadata Matches is named by a short term for its state.** Title Matching's
  views are *Potential Match*, *No Match*, *Missing TMDB* and its siblings, *Moved*, *Matched TMDB*
  and its siblings, *Set by You*, and *Hidden*. Episode Matching's are *Order Found*, *No Match*,
  *Kept on TVDB*, *Missing TMDB*, *Not Fetched*, *No Episodes*, *Matched*, *Hidden*, *Set by You*,
  and *Set in Plex*. The area Media Server Episodes is *Media Server Matching*, with *Wrong
  Episodes* and *Order Pending*, and Compare Providers' Missing Titles is *Only on TVDB* or *Only on
  TMDB*. Each area's page has *Show What Each View's Name Means*, which lists its terms with what
  each one means, and the manual lists them all. Outside its own list a view is named with its
  area's short name, such as *Title: Missing TVDB* or *Episode: Order Found*, so the Suggested
  boxes' buttons read *Open Title: Potential Match* and the like. A series' card and its Order tab
  name its view by the same term, and a note beside it says what the term leaves out, such as that
  Plex does not offer the order that matches. The addresses of the views are unchanged.
- **UI — Move to Trash, Delete Title, and Shut Down are red again.** Every menu row and button that
  removes something is red, whether or not what it removes comes back: *Move to Trash* in the Media
  table's menus, the subtitle manager, and the Delete dialog, *Trash All*, *Delete Title…*, *Shut
  Down* and its question, *Empty Trash* and *Forget Files* on the Trash settings page, and *Reject*
  on the Staged Files page. Orange stays for an action that removes nothing but has a cost to weigh,
  such as a dry run or a restart.
- **UI — Look for New Orders runs as a task, and the dialog shows each series it is at.** *Look for
  New Orders* in *Set Episode Order in Plex* starts the task of that name, which fetches each
  series' orders from TMDB again and asks Plex to refresh it, and the line under the list says
  which series it is at, such as "Looking for new orders of 3 of 20 series…", so the rest of
  Tabularr answers while it works on many series.
- **UI — A movie's Video cell on New Subtitles names the release group when two videos look
  alike.** When another video of the same movie shows the same edition and release, each cell adds
  its release group, such as WEBDL-1080p TURG, so the two can be told apart.
- **UI — Two filters and a column name the episode number they compare.** The filter *Newest
  Episode Fits* is *Newest Episode at Same Number*, and the column *Next Episode Fit* is *Next
  Episode at Same Number*. Saved presets and filters that use them keep working.
- **UI — Dialogs that describe each field are large.** The path, library, schedule, notification,
  tag, opening rule, title, and metadata choice dialogs give each description room for two or three
  lines rather than a narrow column. *Default View* says it changes only how the *Media Table*
  shows a library, because what a folder holds is its path's own *Media Type*.
- **UI — A row on New Subtitles starts with its video and names its subtitle by its language.**
  The first column, *Video*, shows an episode's number over its title, as before, and for a movie
  its edition over its release, such as Extended Cut over Bluray-1080p, from Radarr or the
  file's name, or its resolution when neither is known, so two videos of one movie are told apart
  and a movie's row no longer starts blank. The *Subtitle* column shows the language with its flag,
  and under it the end of a file's name after its video's name, such as `.en.sdh.srt`, or a
  track's own title, with a track's number before the language. The file icon, the file box, and
  the words External Subtitle are gone, the copy button shows only while the pointer is over the
  file's name, and a row reads the same whether *List Embedded Subtitles* is on or off.
- **Docs — The Mac guides say to choose Allow when macOS asks whether Tabularr may find devices on
  local networks.** The Mac app and Homebrew on a Mac guides say macOS asks this once, soon after
  Tabularr first starts, and that without it Tabularr cannot reach Sonarr, Radarr, Plex, or any
  other app on another computer.
- **Docs — The Mac app and Homebrew guides show pictures of Tabularr's Mac app as it is now.** The
  menu bar menu, the question before Stop Server, the window, Login Items, the folder question, and
  Finder's replace question were taken again on macOS 27 in dark and light.
- **Desktop — A run nobody started raises a desktop notification only when it brings news.** A
  scheduled or automatic run, such as the nightly Check for Updates, raises one only when it finds
  something to tell, such as a new version, while a run a person started still raises one whatever
  it found. This holds in the window on Windows, Linux, and macOS.
- **Desktop — Sign In with Plex in the desktop window leaves plex.tv on its own page after the
  approval.** The window opens plex.tv in the computer's web browser, which holds no Tabularr
  session, so the sign-in no longer asks plex.tv to send that browser back to Tabularr. Sign In
  with Plex in a browser tab still returns to Tabularr.
- **Desktop — Sign In with Plex in the desktop window says when to come back.** plex.tv's page
  after the approval says only that you signed in and may close the window, and never names
  Tabularr. Before the browser opens, the Plex Account row of the connection dialog, the line under
  a Plex that Setup found, and the dialog's status line say that plex.tv opens in your web browser
  and that you come back to this window once plex.tv says that you signed in.
- **Performance — Set Episode Order in Media Servers ends a series without waiting for the server.**
  After it sets the order of a series in Plex, Jellyfin, or Emby, Tabularr reads the series once
  and records what the server shows, rather than waiting until the server has applied the order,
  so a run ends in seconds. A file the server has not moved yet is reported as waiting for the
  server and not as an error, and Finish Media Server Reads reads the series again after 1, 5, and
  15 minutes, with the Episode Matching card following each read. Only a file the server still
  shows otherwise after those reads is reported as wrong. A file the server's own list of the order
  gives another episode or none is named in the result and is no error, because the order sets it
  so. Under Episode: Set in Media Servers, the column that says what a Set did is now named Result,
  because it says what the server showed as well as what became of the watch marks.
- **UI — Set in Plex, Set in Jellyfin, and Set in Emby say what the server's own list of the order
  gives.** Once Set Episode Order has read the order from the server, the panel on an Episode
  Matching card says how many files the server would show as the right episode in it, and names
  each file it would show as another episode or as none, such as S01E11. A card asks the server
  nothing, so until the dialog has read the order the panel says that Tabularr has not read it yet.
- **UI — A busy button keeps its look.** Search Match, Check Again, Refresh, Try Again, and Set in
  Plex, Jellyfin, and Emby keep their color, edge, and place while they work, with a spinning icon
  and the busy cursor, rather than looking pressed in.
- **UI — Wrong Episodes says which series it leaves out.** Its definition under What Each View's
  Name Means on Metadata Matches says that it lists the files of a series that waits for nothing
  under Episode Matching, and that Order Pending lists the files of a series that waits there, so
  an Episode Matching card can count files a media server shows wrong while Wrong Episodes counts
  none of them.
- **Performance — The put-back reads the accounts' watch history together.** After *Set Episode
  Order in Plex* changes a series, the watch history of several accounts is read a few at a time,
  as the save reads it, and each account's once.
- **UI — Set Episode Order in Plex for several series starts with one series at a time.** Each
  row of the list ends in *Review*, which opens the series' page with every file before and after,
  and that page's *Review* leads to the review and *Set Order* for that series alone. *Review* in a
  row is off, with the reason when you point at it, when Plex shows the series in the order chosen
  already. *Choose Several* above the list shows a box before each series, for a run of many
  series. Opened for one series with no order chosen, the dialog starts on the series' closest
  order where Tabularr counted one.
- **UI — Episode Matching counts the files at the same episode number instead of saying an order
  fits.** An order reads "143 of 144 at the same episode number, 1 to review" on its card, in
  *Compare Episodes*, and on the *Order* tab, a file to review at its own number counts as at the
  same number, the view of series Plex shows right is named *Shows Right*, and the order with the
  most such files is named *Closest*. The long headings of the *Order* tab wrap, so its table keeps
  beside the provider choices.
- **UI — Title Matching names where Tabularr's own values came from.** The column of what Tabularr
  knows of a title is headed, for example, *In Tabularr (from Sonarr)*, after the source that gave
  the most of the title's details, and pointing at the heading lists how many each source gave.
- **UI — Set Episode Order in Plex holds the whole count in its chip and names each order as Plex
  does.** The result of a series reads as one chip, such as "12 not right of 89", the reason a
  series cannot be set is muted text, and the *New Order* menu names each order by Plex's own name,
  "Deprecated" included. The *Changed in Plex* view of *Episode Matching* is named
  *Set in Plex*.

- **UI — A note that explains how something works has an X that hides it.** The notes above the
  schedule lists of the Desktop install, about the drive of the trash folder, about the copies of
  the media tools for each system, about the files of a library list, and about access to watch
  history are tips, so a person who has read one can hide it, and it comes back when its text
  changes.
- **UI — Check Again, Refresh, and Try Again show that they ran.** Each of these buttons stays
  pressed with a turning icon until the answer arrives, and for one second at the least, so a
  check that answers at once, such as Check Again under the warning that a library path cannot be
  opened, no longer looks as if the button did nothing.
- **UI — The Settings side list keeps its place from one Settings page to the next.** A person who
  scrolled down the list and chose a page finds the list where it was, and a page opened from
  elsewhere brings its own entry into view.

- **UI — One press of Save and Continue on Setup's Automation step sets up every app's webhook.**
  The button waits while Tabularr adds the webhook in each app that is checked, names the apps it
  still waits for, and moves on once every app answered. When an app failed, the step stays, a
  message names the app and the reason, and the next press asks that app again. *Skip* leaves the
  step at any time, and the webhooks are still added.
- **Connections — The webhook of a trigger that runs a task leaves On Rename unchecked.** The
  webhook Tabularr adds in Sonarr, Radarr, or Lidarr for a trigger that starts a task other than
  *Library Scan* checks only *On File Import* and *On File Upgrade*, or *On Release Import* and *On
  Upgrade* in Lidarr, because a renamed file is a file the library already holds. Its name is
  *Tabularr:* and the task's name, without the app's name a second time. A Rename event that still
  reaches such a trigger starts nothing, and the trigger's *Activity* says so and what to uncheck.
- **UI — The trigger wizard's Set up step shows its two ways apart, and a webhook that was added
  shows as done.** *Add to Sonarr*, *Add to Radarr*, and *Add to Lidarr* carry a wand, and a line
  that reads *Or Set It Up Manually* separates the button from the numbered steps. Once the webhook
  is added, the step shows a confirmation alone, with a line for each app. An add that failed keeps
  the button and the steps, with the reason and *Try Again*.
- **UI — The Source column of Settings, Triggers shows each app's logo before its name.**
- **Settings — The tag sync dialog of an app Tabularr never read offers Read Tags Now.** The dialog
  of an app whose tags were never read, such as before the first scan, has *Read Tags Now*, or *Read
  Labels Now* for Plex, which reads the app's tags and lists them, or says the app has none. *Sync
  Title Tags* reads the labels of every enabled Plex connection, whatever its sync mode, so the
  Plex dialogs list them after one run.

- **Performance — The Library Folder condition answers at once.** A filter on *Library Folder*
  finds the files of each chosen folder through the index of the folders the files are in, so an
  empty *Media Table* with the condition answered in about 0.2 seconds against about 25 seconds on
  a library of a million files, with the same files as before.
- **Performance — Set Episode Order in Plex asks plex.tv for the accounts once a run.** The save of
  the watch history, each read just before a change, and the put-back share one list of the
  accounts, so a run asks plex.tv three times rather than nine. An account that left the server
  during the run is still named as gone.
- **UI — The Library Folder values name their library.** In the *Filter Preset Builder*, the value
  list of a *File > Library Folder* condition shows each library folder's library beside its path,
  and a search for a library's name finds its folders. A path typed by hand still works.
- **Internal — runtime.db drops two columns nothing reads.** Step 103 drops the `accounts` and
  `marks_json` columns of the kept episode order reads.
- **Internal — A development server's answer memo names the time the server started.** A new
  `php -S` server that is given an old one's process ID reads none of its answers.
- **UI — An empty list keeps its heading and the line under it together.** Every empty list and
  panel, such as the empty Media Table in each view, the task monitor, and the dashed box of a
  dialog, sets its picture, its heading with the line under it, its filter chips, and its buttons
  apart by one even gap, and the line under the heading stays close under it.
- **UI — A library chip shows only its name.** When the library list of *Settings → Libraries*
  becomes a row of chips on a narrower window, every chip, the selected one and *All Libraries*
  included, shows the library's name alone, so the rows of chips stand evenly apart. The list at
  the left of a wider window keeps the paths, files, and size under each name.
- **Tasks — Seven system tasks say what failed in a sentence.** A failed run of *Back Up
  Database*, *Export Library List*, a library scan, *Read Missing MediaInfo*, *Rebuild Title
  Metadata*, a media server sync, or *Measure Folder Sizes* says in a whole sentence what went
  wrong, and *Run Info* keeps the system's own message. A support download whose file is gone says
  so and names the button that makes a new one, and a kind whose newest export failed shows no
  *Download* button.
- **UI — No dot sets two parts of a line apart.** A line of parts, such as a size, a date, and a
  count, sets them apart by a gap, and parts inside one sentence read as words. The top bar's
  *Tasks* shows its name at all times, as *Settings* does, with the count beside it while tasks
  run, so the bar no longer shifts when a task starts or ends. The row of the episode order Tabularr
  uses on an episode order card is bold in every cell, with its tag in normal weight. The first
  scan's notices and the search options say *Media Table* where they said Media page.
- **Performance — The Set Episode Order in Plex and Pin to TVDB dialogs read a series without
  reading anyone's watch history.** The preview read the series once for every account on the
  server, one account after another, which took 24.7 seconds on a server with 64 accounts while
  other pages waited. The dialog now reads no account, so it has no Watch History column and no list
  of accounts, and Watch History Mixes and the badges count the files whose marks would mix or move
  if someone had watched them. Preserve Watch History for This Series still saves the watch history
  and puts it back, and Set Order reads the accounts when it saves them, four at a time. Pin to TVDB
  saves no watch history for a series in one library, because a pin moves no episode. The seasons of
  an order are read from Plex's metadata service four at a time too.
- **UI — The waiting line of Set Episode Order in Plex says when a long series takes a while.** After
  four seconds of reading, it adds "Tabularr is still reading the series from Plex. A series with
  many episodes takes longer to read."
- **UI — Edit on TMDB and Edit on TVDB are quieter on Metadata Matches.** The button after a
  candidate's title and in the last column of the table of differences is in the muted text color
  until you point at it or move to it with the keyboard, when it takes the normal text color, so
  the candidates' titles and facts stand out first.
- **UI — A confirmed match looks like the candidate you confirmed.** After Confirm on Metadata
  Matches or in a title's Metadata Matches dialog, the result keeps the candidate's layout in a
  green box: the record's poster on the left, its name and year in the same place and size, the
  confirmation under them in green, and the candidate's table of Signal, In Tabularr, the
  provider, and Match with only the rows that differ and their Edit on buttons. The confirmation
  no longer repeats the title, as in "Confirmed as this title's TMDB record.", and names the title
  Tabularr knows only when its name or year differs from the record's.
- **UI — The episode order card on Metadata Matches says less, in one place each.** The chips under
  a series' name are gone, and the line under it says whether the series continues, how many
  seasons and episodes it has, and its TMDB and TVDB IDs with their links and copy buttons. The
  row of the order Tabularr uses is in bold, and its Used in Tabularr tag says where that order
  came from, as in "Used in Tabularr (from Sonarr)" or "(your choice)". The In Plex cell of one
  of TVDB's orders reads "No longer updated", and its tooltip says that Plex has gotten no new data
  from TVDB since December 3, 2026. The row of the TVDB order Plex shows the series in says it too,
  under All right or the count of wrong files, and its Plex panel says why under Done. The two Compare dropdowns start blank, the Baseline and Compared tags, the blue
  seasons, and the captions under the dropdowns show once both are chosen, only a chosen pair is
  remembered, and the captions are in the normal text color with only Baseline and Compared in
  color.
- **UI — Metadata Matches separates the parts of a line with space.** The facts
  under a title, a file's folder line, and a candidate's original title, language, and ID are set
  apart by a gap rather than a middle dot.
- **UI — Undo takes the place of the button you pressed on an episode order card.** After you use an
  order in Tabularr, with the button on the card or from an order's menu, Undo stands where you pressed, and the result
  shows in a message beside the button rather than in a line under the series' name. Undo brings
  the Use button back with its own message beside it.
- **UI — The Compare Episodes dialog keeps every row the same height.** Its rows are the app's
  usual height, tall enough for two lines, so a row whose episode title wraps is as tall as the
  rest, and the file's column and the provider's episode column share the width alike.
- **UI — The "Try searching for" names on Metadata Matches are spaced evenly.** The names have a
  wider gap between them and a small one between lines, and every line is the same height whether
  its names are in Latin, Japanese, Arabic, or another script.

- **UI — An empty Media table of fewer than all libraries says how many files its filters match in
  the other libraries.** When the Libraries menu names fewer than all libraries and a filter preset
  or a filter leaves the table empty, Tabularr counts the same filters in all your libraries, and
  the empty table says so in two short lines, "No files found in this library." and, under it, "212
  files in other libraries match these filters.", with the Show All Libraries and Clear All Filters
  buttons side by side. When no library has a match, it says "No files match your filters." as
  before. A table with rows costs nothing more.

- **Performance — A scan reads MediaInfo faster while it reads the media servers.** A scan wrote each
  file's MediaInfo in a transaction of its own, and each one waited while a media server step
  wrote, with no new read started in the meantime. It now writes fifty files at once, or the files
  read in one second when fewer, and while another step writes it keeps what it read and goes on
  reading, up to 500 files. In a lab Scan & Update of 10,000 changed files beside Plex, Jellyfin, and Emby,
  the MediaInfo step took 513 s rather than 796 s, and the time spent waiting to write fell from
  481 s to 165 s.
- **Tasks — The closing lines of the system tasks say what happened in plain words.** A run names
  the task and what it did, such as *Prune History and Logs found nothing to clean up.*,
  *Updated the statistics of the library Movies: 1,204 titles, 1,377 files.*, or *No Plex
  connection is enabled, so nothing was read.*, where they read *System maintenance finished*,
  *Library statistics computed for library #1*, or *No enabled Plex connections configured.*

- **Processing — Task messages name their options as the options read.** Clean Subtitle Files
  stops with *Cleaning stops, because it would remove every line of the subtitle. Check the cleaning
  options.*, which named a regular expression no one set. The messages of Cover Burned-In Subtitles,
  Embed Subtitles, Fix Audio Delay, and Extract Audio name *Font Name*, *Convert Video to MKV*, and
  *Extract Commentary Tracks* as the options do, and say FFmpeg and task monitor as the rest of
  Tabularr does.

- **Processing — Remove Subtitles in Other Languages lists only the languages it keeps.** *Subtitle
  Languages to Keep* starts on `en` and `mul`. It held `und` too, which changed nothing, because
  *Remove Undetermined Subtitles* decides a track with no language before the list is read. A saved
  run, preset, schedule, or trigger that held the old default takes the new one, and one you set
  keeps its list.

- **Processing — Remove Audio in Other Languages lists only the languages it keeps.** *Audio
  Languages to Keep* starts on `en` and `mul`. It held `und` too, which changed nothing, because
  *Remove Undetermined Audio* decides a track tagged `und`, or with no language, before the list is
  read. A saved run, preset, schedule, or trigger that held the old default takes the new one, and
  one you set keeps its list.

- **Diagnostics — The actions on the Status page read as buttons do.** Each item's action is in
  title case, such as *Review Library Paths*, *Edit Path*, *Open Security Settings*, and *Read the
  Changelog on tabularr.com*, where they read *Review library paths* and *Edit path*.

- **UI — The Libraries menu on the Media Table ends with Edit Libraries…** It read *Edit
  libraries…*, while the preset menus beside it end with *Edit Column Presets…* and the others.

- **Backup — Back Up Database's closing line and a failed backup's line read as sentences.** A run
  ends with *Back Up Database made a backup of 1.32 GB, compressed, and keeps the newest 4
  backups.*, where it read *Database backup created (1.32 GB, compressed); retention applied.* A
  failed backup's line on the *Backups* page and in the task monitor says what failed and what to
  do, such as *The backup failed, because a disk was full, so no backup file was kept. Free some
  space, then run Back Up Database again.*, and the system's own message stays in the run's *Run
  Info* and in the log.

- **Docs — The website's pictures show Tabularr as it is now.** The pictures of the task monitor,
  the Run Task dialog, the detail band, Episode Matching, the Libraries page, the Help page, and
  the others that changed since the release are taken again, and the detail band's pictures show
  its Metadata Sources line. *Your First Hour* shows Setup's own *Add Library* dialog in its
  *Choose your libraries* step, where it showed the *Add Library Path* dialog of the *Libraries*
  settings page, which a person in Setup never sees.

- **UI — The switch at the top of a settings page reads Show Advanced.** It read *Show advanced*.

- **UI — Menu items and choices take one name each.** The preset menus end with *Edit Column
  Presets…*, *Edit Filter Presets…*, and *Edit Style Presets…*, the style builder's choice is *Show
  As*, the media panel's *Location* offers *Library and Title Folder*, *Full Folder Path*, and *Off*,
  the file tags source is *File Tags* in every place, and the Title Tags tag menu's checkbox is *All
  Styles*.

- **Settings — A beta build offers no Stable update channel.** *Update Channel* on *Settings*,
  *General* offers *Automatic* and *Beta* until 1.0, because no stable version exists yet to update
  to.

- **Docs — The README counts the templates as presets.tabularr.com does.** More than 260 templates
  for column, filter, and style presets come with Tabularr and the preset website lists each, while
  more than a dozen for track presets come only with Tabularr. It also says that a task set to *Dry
  Run* lists what it would change, where it said every task does, while *Live* is Run Task's
  default. The guide, the manual, and the changelog call the page a library's *Default View* opens
  the Media Table, and the manual has a page of its own for the *Edit Tracks* dialog.
- **Deploy — Tabularr drops the steps it took for installs made before 0.1.0-beta.** Windows Setup
  no longer offers to move a kept service off Local System, a Desktop install that stores no
  network setting is no longer moved to this computer alone with a notice, an Events row, and a
  Status item, and a claim code nobody entered is removed without a notice. Every supported install
  went through 0.1.0-beta, which made those changes already.

- **Docs — The Tracks Preset Builder is described on the manual's Edit Tracks page,** with every
  setting, how each one treats a track, and *Result*, and the Task Presets guide links there.

- **Performance — The Posters view opens sooner the first time for a filter.** The browser asks
  for the first two blocks of the Posters view at once, and each of Tabularr's two workers worked
  out the filter's titles on its own. Now one worker works them out and keeps them, with the values
  of the column they are sorted by, where both workers read them, while the other waits and reads
  what it kept. On a library of a million files, the first visit of the Posters view filtered to
  files with no subtitles took 298 to 577 ms and now takes 207 to 249 ms, and one filtered to
  duplicate files 683 to 907 ms and now 488 to 536 ms.

- **Performance — The first visit of a filter on a calculated field is quicker.** Tabularr keeps
  the values of a calculated field, such as Duplicate Group Size, where both of its workers read
  them, and now writes them once, in the order the table reads them, rather than as a table and an
  index of it. On a library of a million files, working out Duplicate Group Size took 485 to 510 ms
  and now takes 303 to 318 ms, so the first visit of the Folder View filtered to duplicate files
  took 707 to 753 ms and now takes 483 to 524 ms.

- **Performance — The Preview of the styles Problem Marks, Release Flag Marks, and Collection Health
  finds its files sooner.** These styles read a file's general track, its release, its tracks, its
  Sonarr, Radarr, or Lidarr rows, and the completion of its title, and their Preview tested every
  file of the library against every condition. It now reads the files each condition names from
  that condition's own table and stops once it has found more than a thousand. On a library of a
  million files, Problem Marks finds its files in 31 to 97 ms instead of 242 to 334 ms, Release Flag
  Marks in 26 to 29 ms instead of 34 to 35 ms, and Collection Health in 0.66 to 0.74 s instead of
  1.5 s the first time and in 4 ms instead of half a second after that.

- **Tasks — A run's sentence stays short however many folders, files, or servers it names.** A
  run of *Shorten Long Paths for Windows* that failed on 212 folders listed every one of them in the
  sentence on its Task Dashboard row. Now each list in a run's sentence names at most three, the
  ones that matter most, and says how many there are in all, as in "Shorten the names of 212
  folders, such as ... by at least 17 characters; Run Info lists each one." The same holds for the
  `.plexmatch` files *Rename Files to Episode Order* leaves alone, the media servers *Write NFO Files*
  asks, and the titles *Ask Connections to Rescan* asks about. A run in which files failed now
  counts them as the progress column beside it does, as in "3,346 of 65,642 files failed, 62,296
  were checked, and 3,171 would change." The Task Dashboard row shows a run's sentence in at most
  two lines, with the whole sentence in its tooltip and in the task monitor, and a chat
  notification and the desktop app's notification cut a sentence longer than 600 characters.
- **Docs — The getting-started guides state facts rather than test reports.** The Docker Desktop
  pages name the versions their steps are for, the rootless Podman table gives the version each
  system installs, and More Web Workers gives its figures as facts. Both Docker Desktop pages word
  Docker's terms the same way, and the Mac page's commands show their `$` prompt as every other
  page's do.

- **Docs — Your First Hour is easier to follow.** Its install step has a tab for the Mac, what
  Setup does when you leave a step or come back later is in a fold, the Add Library paragraph is
  shorter, and the Automation step names *Back Up Database* and *Check for Updates*, says that a
  network share does not report changes made by another computer, and the scan step says what
  *Fast Scan Only* does.

- **Docs — The Windows installer guide moves Windows Firewall's details into a fold,** and its
  extras table uses the labels Setup shows. The optional claim code page says how to open
  PowerShell in a folder on Windows 10 too, has a one-sentence description, and its table says that
  the Mac app's own window enters the code itself.

- **Docs — The Mac guides say where Shut Down is,** in the menu under the power button at the top
  right of Tabularr, and mark *Open in the Menu Bar When I Sign In* as the name the app shows.

- **Docs — The rootless Podman guide explains its `Network` line in a fold below the table,** and
  Sign In and Secure It says that only Podman's slirp4netns network, not the pasta network the
  guide sets, hides who a visitor is.

- **Docs — Install with Docker says why a rollback needs `.local` and `.config` deleted,** because
  the container can otherwise restart over and over on the web server's certificate store.
- **Docs — The manual's task pages are shorter and say what a newcomer needs.** The rename pages
  give the long pitfalls about a stopped run and the folders beside a video in two sentences and
  link to the whole text on Rename from Template, and Edit Tracks, Shorten Long Paths for Windows,
  Rename Files to Episode Order, Fix Audio Sync Delay, Check Browser Stream Skips, Write NFO Files, and
  Rename from MediaInfo say the same in fewer, plainer words. The pages write FFmpeg and FFprobe
  as Settings does, put another program's labels in quotes, and say what Tabularr does rather
  than what a test once showed.
- **Performance — A filter you used before is quick again on every request of the Media table.**
  Tabularr answers the browser with two workers, and the browser asks for the first two blocks of
  the table at once, so each worker worked out a filter on its own. Tabularr now keeps what the
  Media table works out for a filter, its matching files, the values of a calculated field, the
  folders of a Folder View, and the order of a Folder View sorted by a column, where both workers
  read it, and when both need the same one at once, one works it out while the other waits for it.
  On a library of a million files, going back to a Folder View filtered to series took 176 to 193
  ms and now takes 43 to 57 ms, and to one filtered to files with no subtitles 176 to 187 ms and
  now 44 to 49 ms. The first visit of a filter on a calculated field, such as Duplicate Group Size,
  takes about 0.1 seconds longer, 0.5 seconds rather than 0.4, because Tabularr stores its values
  for both workers. A Flat View filtered on a calculated field now keeps its order for its later
  blocks as well.
- **UI — The Media Table's Metadata Sources column names a media manager's source right after it,
  as the media panel's Metadata line does.** Sonarr's details come from TheTVDB, Radarr's from TMDB,
  and Lidarr's from MusicBrainz, so a series from Sonarr reads "Sonarr, TheTVDB, Plex" in the
  column as in the panel, drawn as the other names are. A filter on TheTVDB, TMDB, or MusicBrainz
  also finds the titles whose details came from Sonarr, Radarr, or Lidarr, and the filter's values
  now offer MusicBrainz. A title whose sources already name TheTVDB, TMDB, or MusicBrainz keeps them
  where they were.
- **Internal — Every index of the media, MediaInfo, media server, and metadata provider tables
  that a statement reads is held by a test of that statement's plan.** 67 of them now have a test
  that plans the statement the app runs on a large library's statistics and fails when the index
  leaves the plan, and two that serve only a foreign key's cascade are kept with that reason, so
  the list of indexes no plan test names lost 69 rows. Five more that no statement of the app reads
  on a large library are kept with the reason each is not read, because no index is removed, so the
  list lost 74 rows and names only indexes still owed a plan test.
- **UI — An Episode Matching card says which order Plex shows a series in and which order Tabularr
  numbers it by.** The line under a series' name reads, for example, *Plex: the library's default,
  The Movie Database (Aired) · Tabularr: TMDB Aired, from Sonarr*, naming where Tabularr's order came
  from, and *your choice* for one you chose. A library set to Alternate reads *Alternate, which is
  TVDB Aired*. The row of the order Tabularr uses is tagged *Used in Tabularr*, and *In Plex* says
  *Offered (Current)* on the order the series is set to in Plex, *Offered (Library Default)* on its
  library's order where the series follows its library, and *No longer updated* on one of
  TVDB's orders Plex still lists, because Plex has gotten no new data from TVDB since December 3,
  2026, as the warning of Set Episode Order in Plex now says too.

- **UI — Set Episode Order in Plex calls TMDB by the name the rest of Tabularr uses.** The
  tooltip of *Look for New Orders*, the line it shows when it is done, and the note over a series
  whose TMDB orders Plex has not listed yet say TMDB where they said The Movie Database. The note
  now reads *Plex lists only TMDB's aired order for this series*. The orders in the menus keep the
  names Plex gives them, such as *The Movie Database (Aired)*.

- **UI — The selection bar of the Title Tags page stays in reach down a long list.** *Set Group*,
  *Set Appearance…*, *Archive*, *Direction*, *Unlink…*, and *Clear* stay pinned under the page's
  title while the list of tags or a connection's *Imported* list scrolls, as the toolbars of the
  Events, Logs, and Trash pages do, where the bar scrolled away with the list and could stop
  half under the title.

- **UI — The comparison of Episode Matching names its Baseline and Compared choices, and stays in
  sight.** A line under each menu of *Compare* says how its choice shows in the season tables, in
  the color of its tag: the first menu's row is tagged *Baseline*, where it said *Compared Against*,
  and the second menu's row *Compared*, where it said *Marked*, with its seasons that differ from
  the baseline in blue rather than teal. The toolbar that holds *Compare* stays pinned under the top
  bar while the page scrolls, on every view of Metadata Matches, and the filters of New Subtitles
  and the chips, *All Runs*, and the search box of Staged Files stay pinned the same way. On the
  Events, Logs, and Trash pages of Settings, the list's filters, search box, and column headings
  stay pinned under the page's title and *Save* while the list scrolls.

- **Tasks — Rename to Episode Order is named Rename Files to Episode Order.** Presets, schedules,
  and triggers that Tabularr named after the task take the new name, a settings file exported
  before takes it when imported, and its manual page moves to
  `/manual/rename-tasks/rename-files-to-episode-order`.

- **UI — Set Episode Order in Plex for several series goes in two steps.** You choose each series'
  order in the first step, where *Result* sums up each series in rows 50 pixels tall and *Order
  Now* takes up to two lines, and *Review*, which names how many series are checked, lists only the
  checked series with their new order, their libraries, and their watch history before *Dry Run*
  and *Set Order*. The arrow before a series' name opens its episodes in place of the list, under
  *All Series > the series' name*, with the series' *New Order* menu above them, so you can try an
  order and see what it does, and *Back* returns to the list at the same place with every check
  and choice kept.

- **Library — Shorten Long Filenames is now Shorten Long Paths for Windows.** Its key stays
  `180674e4`, so saved runs, schedules, triggers, and the API keep working, and the system schedule,
  presets, and triggers Tabularr named after the old name take the new one, while a name you gave
  stays. The manual page moved to `/manual/rename-tasks/shorten-long-paths-for-windows`, and the
  Events page lists the task's older events under the new name too.

- **Library — Shorten Long Paths for Windows keeps a number of characters of a title rather than of
  words.** *Fewest Characters Kept in the Title* and *Fewest Characters Kept in the Show's Title*,
  20 characters by default, replace the word counts. A cut still ends after a whole word, or after a
  whole character in a title without spaces, with three dots, and a title no longer than its floor
  is never cut. The result of a file that cannot fit counts its figures in characters, such as
  *To keep the first 24 characters of the episode title, it would have to lose 17 characters.*
- **Performance — The counts of Media Server Episodes no longer read every media server file on a
  database that has no statistics of its tables yet.** The counts of the files a media server shows
  as the wrong episode, which Metadata Matches shows and the task worker and your own hides and
  unhides count again, read only those files whatever SQLite knows of the tables. Before, a
  database whose media server files had not been analyzed yet, as on a new install whose media
  server is read outside a library scan until the night's maintenance, read every file of each
  media server for each count.

- **Performance — A library scan's check of the files a media server has not listed yet takes
  seconds where it took minutes.** The *Unlisted files* step of a scan keys the folders a media
  server holds once and looks each changed file up among them, where it compared every file with
  every folder, and it records the reads it owes the server 500 to a transaction. The state of
  each media server library it reads keys the library's folders once too, where it compared every
  title with every library again under every library path. On a lab copy of a library of
  690,831 files read by Plex, Jellyfin, and Emby, the step took 15 s for Emby where it took 252 s
  on a scan that changed no file, the scan of 10,000 changed files went from 1,090 s to 742 s,
  and the first scan after a busy week went from 1,818 s to 1,276 s, with Jellyfin's part of it
  from 479 s to 5 s.

- **Connections — A change to a Plex music library is read by its album.** Get Recent Changes from
  Managers and Servers, and a scan's later pass over the titles it changed, read the tracks of the
  changed albums by Plex's ID for each album, 200 albums in a request. Before, they read every
  album of each artist folder that changed, and the whole music library once more than 50 artist
  folders changed. A Plex that does not answer with exactly the albums asked for is read by artist
  folder as before.

- **Tasks — The Monitor dialog of a scan shows each step's state, its own count, and what it waits
  for on lines of their own.** Each step's row has a column for its state, which is waiting,
  running, done, nothing to do, stopped, or failed, and a count of the step's own work only, such
  as the titles the merge step merged of the titles it has to merge, which stays empty until the
  step starts. A step that waits for another is drawn as waiting and says in a sentence under its
  name what it waits for, as in "TVDB waits for Sonarr to answer first.", where TVDB and
  TMDB showed 938 of 938 while they waited, and a note about a step's work has a line of its own
  under its name rather than sharing the row with the count.

- **Performance — Automatic MediaInfo Workers reaches its number of reads within the first seconds
  of a read.** When MediaInfo Workers is Automatic, the measuring that doubles the reads at the
  start of a scan's MediaInfo step or of Read Detailed MediaInfo takes steps of a second rather
  than four, so a fast disk reads at its full number a few seconds in. A slow disk or a network
  share, which finishes the files of a step more slowly, measures as before.

- **Deploy — The Linux runtime build refuses a SQLite that cannot make the index the search of file
  names reads.** The build's check of the runtime makes a trigram FTS5 table through SQLite3 and
  through PDO, as the Windows build's check does, so a runtime whose SQLite lacks the trigram
  tokenizer stops the build rather than failing an install's update to the search index.
- **Desktop — The desktop window runs on Tauri 2.12.** The window on Windows, Linux, and the Mac
  moved from Tauri 2.11 to Tauri 2.12.7, with the plugins, WebView2, and windowing crates of that
  release. The five unic crates, which nobody maintains any longer and which Tauri 2.11 used to
  read the addresses a window's permissions name, left the window with it, so the crate audit of
  `composer security` warns of six crates rather than eleven. Building the window needs Rust 1.90
  or newer, which the pinned Rust 1.99.1 is.

- **Desktop — On Windows the plugin that keeps the window to one process follows Tauri 2.12.**
  Tabularr's copy of it moved to 2.5.5, the release made for Tauri 2.12, and keeps the two fixes
  that "On Windows a later launch reaches the open Tabularr whole" under Fixed describes: an
  argument that holds a `|` arrives as one argument, and a launch made while Tabularr is still
  opening waits for it. With 2.5.5, the open window may come to the front when a later launch asks
  it to, and lets go of its lock when Tabularr exits.

- **Security — The desktop window's pages still cannot open the Open and Save dialogs.** The dialog
  plugin's release that goes with Tauri 2.12, 2.8.4, still adds every file or folder picked in
  those dialogs to what the window may read, which CVE-2026-95627 describes, and no release fixes
  it yet. The window's pages keep only the message dialog, and the folder and program pickers of
  Settings stay Tabularr's own.

- **UI — News, a person's own choices, and limits are drawn in blue rather than amber.** Amber now
  means only that something is wrong or needs care before acting. A newer release on Settings,
  Status, in the Updates section, a newer build of a media tool, the developer-only Settings
  sections and their Dev badge, a file that moved or was renamed in a title's folder history, an
  extension group you overrode, the New Subtitles line that says List New Subtitles is off, and
  Edit Subtitles' note that it lists only its first videos now show in the blue information color
  with the information icon. Failed update checks, Experimental, Deprecated, Lossy, Removes
  Tracks, and the questions before an action that cannot be taken back stay amber. Edit
  Subtitles' note also reads as one sentence again, where its words stood in three columns.
- **UI — Each page of Tabularr's own shows in the top bar at every count, and a button with three
  dots holds what the bar has no room for.** *Staged*, *Matches*, and *Subtitles* show only their
  icons while nothing waits there, and their names and counts while something does, so the
  *Pages* button is gone. When the window is too narrow, the icons where nothing waits fold into
  the button with three dots first and the pages where something waits last, and its menu lists
  each folded page with its count or *None waiting*. Once every page has folded, the button shows
  the sum of their counts, and its tooltip lists what waits on a line each. *Tasks* shows only its
  icon while nothing runs, and its name and count while something does. *Tasks* and *Settings*
  never fold, and every icon shown alone keeps its name as its tooltip.

- **Security — The Mac app opens a Server only when it carries Tabularr's own signature.** The
  window checks the program on Tabularr's port against the Developer ID signature of Tabularr's
  team, which it reads from its own signature, rather than against the folder the program runs from.
  A program that Tabularr did not sign, even one put in the folder of a stopped Server, gets no
  request, and the start screen names it and the file it runs and says why the window does not open
  it.

- **Deploy — The Tabularr server that Homebrew installs carries Tabularr's signature.** Its
  FrankenPHP and the server bundle it runs from carry Tabularr's Developer ID signature, as the Mac
  app's server does, so the Mac app opens a Homebrew server. A Homebrew server from 0.1.0-beta
  carries no signature, so the Mac app's start screen says to run `brew upgrade tabularr` in
  Terminal. macOS asks once more about each protected folder after that update, and keeps your
  answers at later updates.

- **Desktop — The startup problem on Windows names each program that holds the port on a line of its
  own.** The report under *Show Startup Problem* in the tray icon's menu, on the start screen, and in
  the notification starts with the sentence that says the port is taken, and then the program's full
  path and its process ID on a line of its own, where the sentence went on with "It is" before. More
  than one program is each named on a line of its own. The tray icon shows it, and every other message
  of the tray icon, in its own dialog, like its questions, wide enough that a program's path stays on
  one line and with no paragraph ending in one word alone. The start screen's message is wider too,
  so a typical program path and its process ID stand on one line.

- **UI — The notices inside the Media table are tinted strips with no border.** The notice of a
  filter that was refused, of a column preset, of a filter, and of the styles each spans the
  table's card under the path bar with its tint and text and no border or rounded corners, so two
  of them read as one strip.
- **Tasks — The list of every library folder says *Library Paths*.** The path above the list in
  Run Task's folder step and in the *Browse folders* list of the *Move* and *Copy* dialogs said
  *Libraries*, although the list holds folders rather than libraries.

- **Tasks — The line under Run Task's folder list names the checked libraries.** It says what is
  checked in a sentence, such as “The Movies library and 1 other folder are selected.”, and
  *Select All* there checks everything on the list that is open, the libraries included.

- **Library — Setup shows each new library's *Default View*, which you can change before it is
  added.** Setup's *Add Library* dialog has the *Default View* of *Settings*, *Libraries* under
  *Media Type*, and choosing a media type chooses its view: *Flat* for a movie library, *Folder*
  for a TV library, and *Last Used* for any other. Each library Setup suggests from Sonarr, Radarr,
  Lidarr, or a media server shows its *Default View* too, chosen the same way, and the step adds
  each library with the view its card shows.

- **Settings — *New Group* on the Title Tags page starts with no color, as *New Tag* does.** A group
  gets a color only when you choose one, and *No Color* takes a chosen color away again.

- **Settings — The tags in the lists of the Title Tags page sit on a fainter gray in the light
  theme.** A column of tags reads as tags rather than as buttons, and its names are easier to read.
  The dark theme keeps its gray.

- **Settings — Every list of tags on the Title Tags page has the same menu for a tag.** The menu
  of a tag in *All tags* is now the menu of a tag in every list of the page, and a row of a
  connection's *Imported* list holds it too, with *Direction* and *Unlink…* for the link in place of
  the lone *Unlink* button. An action from a connection's list answers with that list, and its
  counts and the left column stay current.

- **Settings — The Title Tags page calls Sonarr, Radarr, Lidarr, and Plex connections, as
  *Settings*, *Connections* does.** The left column's heading, the page header, the rule dialog's
  *Send to Connections*, the tag editor's *Linked connection tags*, and the other texts of the
  page and its manual page say connection where they said app.

- **Settings — Four connection cards fit on a row of the Title Tags page, and a card's footer shows
  the Sync Now icon in place of the word Synced.** A card that syncs reads *50 minutes ago* after
  the icon, and its tooltip and a screen reader still say *Synced 50 minutes ago*. A card's footer
  stays on one line at every supported window width.
- **Performance — A click on a row and the title page no longer read every NFO file.** Each click
  on a row of the Media page and each title page asked whether any NFO file had been filled by
  reading every NFO file Tabularr lists, two or three times. A new index of the filled files answers
  that at once, so the panel of a file took 0.07 s warm on a library of 1,072,115 files instead of
  0.31 to 0.37 s, and 0.22 s instead of 2.1 s the first time, and the title page 0.11 s instead of
  0.34 to 0.46 s.
- **UI — The Active Now cards on the Task Dashboard show after 2 seconds and go oldest first.** A
  run's card shows once the run has existed for 2 seconds instead of 5, and stays 3 seconds after
  the run ends instead of 10. The cards now go in the order the runs were queued, so the run that
  has been going longest has the first card on the left, a new run's card is added at the end, and
  when a card goes, the cards after it move left. A burst of short runs, such as several updates of
  the library statistics, still shows no card.
- **Performance — The file count on the Scanning page, the Preview of a style or filter, and the
  list of extensions in the filter builder no longer count the library each time.** Each kept a
  count of the whole library that Tabularr counted again on every load. They now read stored counts,
  which every change to the library brings up to date, as the top bar's counts do, so the list of
  extensions took 8 ms the first time instead of 0.87 s on a library of 1,072,115 files.
- **Performance — The Search box of the Media page finds files without reading every file.** A
  search tested each file's name and title in turn, so `batman` took 0.65 to 0.77 s to show its
  rows on a library of 1,072,115 files, *the office* 1.1 s, and *dark knight* 1.5 s, and the first
  search after a while took several seconds. Tabularr now keeps an index of the parts of every
  file's name and looks a word up there and in the index of the titles' names, so those searches
  took 0.10 s. A word most files hold, such as `x265`, still walks the table in its order, which
  fills a page of them at once. The index takes about 240 bytes for each file, 254 MB for that
  library, and the update builds it in about 20 seconds there. A scan that adds a file writes
  about 14 more pages to the database's journal for it, and a scan of files Tabularr already
  knows writes nothing more. A scan that adds more than 20,000 files writes them without the
  index and builds it once when its walk ends, and a search meanwhile still finds every file. On
  a lab guest running the package, a first scan of 1,072,115 files in three parts took 1,268
  seconds, against 1,401 when each new file went into the index as it was written, and building
  the index of all of them takes about 9 seconds. A scan that stops, fails, or whose process dies
  leaves the index to the next scan or to the next start of Tabularr, which builds it.
- **Settings — The paths card on *Settings*, *Libraries* has no *Paths* title in its head.**
  *Select Multiple* stands at the left of the head and *Add Path* at the right, both for one
  library and for *All Libraries*.

- **Performance — After an update, a browser fetches only the files of the Media page that changed.**
  Each stylesheet and script address now carries a hash of the file's own contents instead of the
  time the file was written, so the files an update leaves as they were keep their addresses and
  stay in the browser's cache. Over a local network, the first Media page after an update fetched
  573 of its 580 files again, 2.6 MB, and now fetches only the files that changed.

- **Performance — The Posters view after a file changes takes a tenth of a second on a library of a
  million files.** The Posters view's titles are now brought up to date from the files that changed
  since the last scan rather than matched again from every file, which takes 0.06 s instead of
  0.23 s on a Linux server and 0.1 s instead of 0.35 to 0.57 s on Windows. A filter on a title's
  own fields, such as its kind, still matches every file.

- **Performance — The Preview of a style on duplicates, genres, or another field of a title takes a
  fraction of a second.** On a library of a million files, the Preview of *Duplicate Marks* now
  finds its files in 0.1 to 0.2 s instead of 1.6 to 9 s, and the Preview of *Genre Mood Dots* in
  0.03 to 0.06 s instead of 2.3 to 4 s, because each now reads the copies of a file from their own
  index and the titles of a genre from the table of titles instead of testing every file. Styles
  such as *Bitrate Bars*, *Country Flags*, and *Release Year Scale* gain the same way.

- **UI — The notices above the Media table have square corners, and a media manager that cannot be
  used is named once.** A notice that sits flush against the edges of the table, such as the notice
  that a filter or the styles read a media manager that cannot be used, no longer leaves gaps at
  its rounded corners. When both the filter's notice and the styles' notice about the same media
  manager apply, they become one notice on one line, such as *Not connected: Sonarr Main. The
  filter's conditions on the media manager columns match none of its files, and the styles on those
  columns mark none of them.*

- **Desktop — The start screen's message about a port another program uses is laid out in short
  paragraphs.** Each paragraph wraps at the width of the text, the ways to start Tabularr are one
  bulleted list in which each choice is said once, and the path of `config.json` and the command to
  run each stand on a line of their own in a monospace font. The same message reads in paragraphs in
  the startup problem dialog of the Windows tray, in Setup, and in the log.

- **Performance — A Flat View that the table's indexes cannot page scrolls in milliseconds after its
  first 200 rows.** Tabularr keeps the order of such a view, such as one filtered to series or sorted
  by Audio Bit Depth, and brings it up to date from the change journal, so each later block reads 200
  files by their place in it instead of sorting the view again. On a library of a million files a
  later block of the series took 0.2 to 0.5 seconds and now takes 8 to 21 ms, and one sorted by Audio
  Bit Depth took 0.6 to 4.6 seconds and now takes 10 to 38 ms. The first block is read as before and
  Tabularr builds the order once that block is sent, so the first block takes as long as it did
  before: about 0.2 seconds for the series and 0.6 seconds by Audio Bit Depth.

- **Performance — Tabs that open the same page at once get its rows and panels together.** Chrome
  sends a request for an address only after an earlier tab's request for the same address has its
  answer, unless the request asks it not to keep the answer, so six tabs of the Media page got their
  rows and each of their panels one tab after another. Tabularr's pages now ask that way for their
  rows, their panels, and their other reads, whose answers Tabularr never lets a browser keep, so
  the tabs get them at the same time. The pages themselves still arrive one tab after another.
- **Performance — A task run no longer reads the default Folder View before its first write unless
  someone opened it that day.** The count Tabularr makes of the default Folder View when a run ends
  counted as the view being opened, so every run read that view before its first write, as it does
  for the views people opened in the last day. That count no longer does.
- **Performance — Three indexes an earlier update removed are back, because Tabularr reads with
  them on a large library.** They serve a scan's check of whether a file it finds is already known
  with the same size and time, the audio tracks of one file, and the presets of one kind. The update
  adds them, and a test of the database now fails when an index that no test shows in use is added
  or one that a test shows in use is removed.
- **Performance — A Folder View sorted by Path shows its folders in milliseconds.** Its first block
  read through the index of every path in the library, about 5 seconds on a library of a million
  files, and now reads each folder from its own place in an index, in under 20 ms. A sort by a column
  Tabularr no longer knows, which falls back to Path, reads the same index.
- **Performance — MediaInfo starts the next files before it saves what it read.** A library scan
  saved the answers of the reads that ended before it started new reads in their place, so a
  save that waited for another step of the scan left those places empty for the wait. It now
  starts the next reads first. On a lab guest running the package, a scan that read 10,000
  changed files of a library of a million read 25.3 files a second, against 24.4 before, and
  27.2 against 26.4 when the copy was laid in again.
- **Performance — A new worker of the web server reads its list of pages while it starts.** It
  built that list on its first request, which held a new worker's first page on Windows. The list
  is now built before the worker takes requests. On a lab guest running the
  package, which starts its workers before they answer, a new worker's first request took a median
  of 2 ms, as before. The log also says how long the start spent on `config.json`.

- **UI — Every list with bullets or numbers stands at the same indent.** The gate pages, dialogs, help
  pages, confirmations, and notes in Settings each set their own room before a list's markers, from
  10 to 24 pixels, so the bullets of one page stood elsewhere than another's. Every such list now
  stands two characters in from its text.
- **Backup — A data root of throwaway data can skip the backup before an update.** The new
  `skip_update_backup` key in `config.json` makes an update skip the backup it takes before it
  changes the database, which saves minutes on a large test database. It counts only while
  `development_mode` is on too, so an ordinary install always backs up, and only a person editing
  `config.json` can set it. An update that skips the backup writes the reason to the log, and the
  Updating the Database page says that no backup was made. The development tools' scratch data
  roots and a preview's new private data root turn it on.
- **Backup — The page that offers the backup from before an update is wider.** When this version
  of Tabularr finds data that a newer version changed, the page that offers to restore the backup
  from before the update showed the backup's file name and its folder broken over two lines. The
  page is wider now, so a usual name and folder fit on one line each, and a longer one wraps inside
  the page with the backup's size kept whole.
- **Performance — The first scan of a large library takes about half as long.** A library scan
  wrote each new file it found in a write of its own, so the first scan of a large library spent
  most of its time saving. It now writes the new files of a folder together, up to 100 at once,
  and a group that fails to save is written again one file at a time, so one bad file costs only
  itself. On a large test library the first scan took half the time it did. While such a scan
  runs, a setting saved or another change can wait up to about a second and a half for the
  group being written.

- **UI — The Episode Matching area of Metadata Matches names the order a series follows through its
  Plex library.** A series that sets no order of its own in Plex follows its library's default, and
  its card now says which one, such as *Plex: the library's default, The Movie Database (Aired)*, as *Set
  Episode Order in Plex* does. Tabularr reads each Plex library's default order when it reads the
  server's libraries, so the name appears after the next scan of the library that reads Plex.

- **UI — *Set Episode Order in Plex* for several series sums each series up on one line.** The
  Episodes column says how many files are not right afterward and of how many, such as *12 not right
  of 89*, and Order Now gives the order's name first. The toolbar's *Read Again from Plex* is the one
  button that reads the series again, a read more than a week old shows *Out of Date* beside the
  series' name, the note on what happens when the task runs stands at the top of the dialog, the
  progress keeps to the toolbar's line, and an opened series stands inset under its row.

- **UI — Four long tooltips say what the control does, and a help popover beside it gives the
  reason.** The sort buttons in the Column Preset Builder, the *Kept* badge on the Backups page of
  Settings, and *Keep Held Libraries* and *Remove Held Libraries* on the Status page of Settings
  now say in one short sentence what they do. The help icon over the sort buttons says how a sort
  works in Folder View, the one beside *Kept* says why that backup stays, and the one beside the two
  held-library buttons says which to press when.

- **UI — Help on buttons, badges, and headers shows in Tabularr's own tooltip.** About 440 hints
  that the browser showed late, in its own font, on one long line, such as the Column Builder's
  sort button, now open in Tabularr's tooltip after a short pause, at once on a keyboard focus,
  and wrapped to fit. The browser's own hover stays only for a value cut off at its edge, such as
  a long file name, and a test fails when a page shows one anywhere else.
- **Tasks — A Bazarr trigger of Edit Tracks plans its files when its run starts, 135 seconds after
  the call.** The plan used to be made at the call, so a video that landed in the named folder
  during the wait was left out of the run, and a file that changed during the wait was edited from
  a plan of how it was before. The call is now *Accepted* once the checks that need no plan pass,
  such as whether the folder is in a library, and a problem only the plan finds, such as a folder
  with no video in it, ends the run with that reason in its task log and on the *Tasks* page
  rather than *Rejected* under the trigger's *Activity*.

- **Docs — Every install guide's compose file is the compose file that comes with Tabularr.** The
  compose files of Install with Docker, Behind a Reverse Proxy, and the two Docker Desktop guides
  now carry every line of `deploy/docker/compose.yaml` in its order, with `init: false`, the
  `user:` line turned off with a `#`, and the volume `tabularr-data` for `/data`, and a fold under
  each file says what the lines a newcomer would not know do. A line a guide changes, such as the
  image, the media folder, or Docker Desktop's `127.0.0.1`, says why in the guide.
- **Deploy — The feedback website and the preset website send their mail through Hostinger's mail
  server as noreply@tabularr.com.** The mail is signed with tabularr.com's DKIM key, so it passes
  DMARC, where PHP's `mail()` sent it with the host's own address and no signature. Each website
  reads the mailbox's password from `mail.password` in its `private/config.json`, and its host
  check fails with a sentence that names that key until it is filled, so an upload waits for it.
  The feedback website's host needs PHP's `openssl` and no longer `mail()`.
- **Internal — The media manager's own cover address, `/MediaCover/`, is gone.** No page reached it,
  because a file without a title has no Sonarr or Radarr title either, and every cover is drawn
  through the artwork address of its title.
- **Performance — The top bar's memory figure on Windows answers in milliseconds.** Tabularr read
  its processes' memory on Windows by starting PowerShell, which took most of a second and kept a
  web worker busy while it waited. It now reads them from Windows directly, so the figure took 9 to
  22 ms on a new Windows 11 machine instead of 0.8 to 1 s, and starts no program.
- **Performance — The first page after Tabularr starts waits for no media tool.** Every newly
  started process of Tabularr asked each of the six media tools for its version again before it
  ran one, so the first page from a web worker after a restart waited for six programs. Each tool
  that answers is now remembered for every process of Tabularr, by its file's path, size, and
  modification time, and asked again only when that file changes. The first Media page after a
  restart took 607 to 634 ms on a Debian machine instead of 906 to 936 ms.
- **Performance — Title Matching opens faster after Tabularr starts.** A web worker now prepares
  the conversion of titles written in Chinese, Japanese, Korean, and Cyrillic to Latin letters
  while it starts, before it takes a request, rather than during the first Title Matching page.
  That page took 122 to 162 ms after a start instead of 210 to 264 ms.
- **Desktop — Every build of the desktop window uses one pinned Rust version and refuses a
  warning.** `desktop/rust-toolchain.toml` names Rust 1.99.1, which rustup installs on Windows and
  on a Mac and which the Linux build image reads from the file. The Windows, macOS, and Linux
  builds now stop on a warning in Tabularr's own code, as the Linux build already did.
- **Diagnostics — A newer release shows as a reminder in the top bar on every page.** While the
  last update check found a newer release, the health badge in the top bar shows a reminder that
  names the new version and the one you run, says what the Updates section of the Status page in
  Settings offers for it, and links to the release notes, or to the website's changelog when the
  feed names none, in a new tab. The Media Table, the Tasks page, and other pages without the
  Settings sidebar showed no sign of an update before. A dismissed reminder comes back when a newer
  release is found, and installing the update clears it. The dot beside the version in the
  Settings sidebar and the update card stay as they were.
- **UI — An alert on New Subtitles opens the step of Edit Subtitles that fixes it.** Pressing
  *Ads found* opens *Clean*, *Long lines* and *Text errors* open *Fix*, a language alert opens
  *Label*, and a timing alert such as *Ends 44 s late* opens *Basic Sync*, on the subtitle and with
  any offset or speed the alert names filled in, and each alert's tooltip names the step it opens.
  *Review* highlights every step that fixes one of the subtitle's alerts in the bar under the list,
  and *More* with them when *Basic Sync* is one, and each highlighted step's tooltip names the
  alerts it answers. The alerts in the strip of *Edit Subtitles* open their steps too.
- **Performance — The Posters view opens in about a second the first time after an idle spell.**
  On a library of a million files, the first visit to the Posters view read the whole table of
  files from the disk and took 5 to 10 seconds, and the grid's first block, served by Tabularr's
  other worker, built the same list of titles again. The list now reads an index of a few
  megabytes, and Tabularr stores it once for every worker, so the other worker, a restart, and an
  idle spell read the stored list until a file changes. The update adds the index, which takes a
  few seconds on a large library.
- **Performance — A decision on Metadata Matches while a library scan runs, and the counts of the
  Metadata Matches pages, take less time.** A decision you make while a scan runs counts again only
  the counts that read what your decision changed, and leaves the rest of the counts the scan left
  out of date to the scan, which counts them as it ends, so hiding a title during a scan takes about
  300 milliseconds on a large library instead of about a second. The counts of titles that lack a
  match, of matched titles, and of the titles missing for each reason read the fetched records of
  each provider once, from a new index, so counting them all again takes about 560 milliseconds
  instead of about a second.
- **Tasks — Active Now on the Task Dashboard waits a moment before it adds or removes a card, and
  can be turned off.** A run shows its card once it has existed for 5 seconds, so a burst of short
  runs no longer makes cards appear and vanish several times a second or the history under them jump
  up and down, and a run whose card showed keeps it for 10 seconds after it ends, with how it ended
  and how long it took. The *Active Now* switch beside *Run Task* hides the cards, and the browser
  remembers it. The history, its *Active* filter, the *Task Activity* list, the task chips, and the
  top bar's count still count every run from the moment it starts.
- **UI — Every Suggested box on Metadata Matches opens the view it names.** The sentence on the
  overview, in the head of each area, and on Compare Providers ends with a button such as *Open
  Ready to Switch* or *Open To Decide*, so "Set the 135 series that fit a TMDB order in Plex" leads
  to those series rather than leaving you to find them.
- **Docs — Two pictures on the website's home page show new examples.** The Metadata Matches
  picture shows Tom and Jerry waiting under *To Decide* with three close candidates and the details
  of the first one open, so you see what its score is made of, and the Episode Orders picture shows
  Slam Dunk, an anime whose sources number its episodes differently.

- **Docs — The website's picture of Compare Episodes shows an anime whose files no TMDB order fits.**
  It shows The Prince of Tennis II in TMDB Aired, whose first season fits, so the *State* column
  marks each later file that has a different number, needs a review, or is not in the order.

- **Docs — The website's Episode Orders picture shows Slam Dunk's card as Episode Matching draws it
  now,** with how many files each order holds at their own numbers and whether Plex offers it. The
  Metadata Matches picture keeps Tom and Jerry, which its scenario now finds by the title's own
  heading, so a later run shows it too.

- **Docs — The website's Style Preset Builder picture shows the side where the styles are,** each
  style's *When*, its *Style*, and the preview of a cell, and the Filter Preset Builder picture shows
  the column picker of its last row open under the two rows above it.

- **Docs — The website's pictures of the Custom Metadata Provider for Plex section, the preset
  menu, and Edit Subtitles read more easily.** The section is taken in a narrower and taller window,
  so its text reads without opening the picture, the preset menu shows *Share…* as a pointer over
  it shows it, and the player of Edit Subtitles shows the episode's video.

- **Docs — The home page's "Tabularr Metadata Provider" links to its guide,** as the other links of
  the home page do.
- **Docs — The website's own pages say what Tabularr does today.** The home page lists the task
  categories Run Task shows, finds *Templates…* in the menu beside Preset, and names movies beside
  TV shows for the Tabularr Metadata Provider, and its timeline is the one the About page links to.
  The download page shows the compose file that comes with Tabularr, the systems the Docker image
  was tested on, each platform's install guide, the browsers and memory Tabularr needs, how each
  install gets the media tools, and links to LICENSE and NOTICE. A version shows all three of its
  numbers, such as 0.1.0 beta. The changelog shows what to do before you update first and open,
  and the next version has highlights. The About page says where a question, a bug, a message, and
  a security problem go, and that AI assistance was used to build Tabularr. The Reference pages,
  the preset website's rules and report pages, and the Brand page are clearer, and the preset
  website sends a security problem to GitHub's private reporting, as every other page does.
- **Docs — The manual's menu marks Task categories with an icon,** so the heading lines up with
  the group headings around it.

- **UI — The Episode Matching card shows what each order can do, and Set Episode Order in Plex keeps its settings over its list.**
  The name of each order in a series' season table opens a menu with *Use in Tabularr*, *Set in
  Plex…*, and *Compare Episodes*, and a note that you can close says so. The table says how many
  files each order holds at their own number and whether Plex offers it. When several orders fit
  equally well, Tabularr chooses the one Plex offers and names the others. *Use* keeps the card
  with a line that says what changed and an *Undo* that puts back the order and the first source.
  An action the series doesn't need says *Not needed* and why. For one series, Set Episode Order
  in Plex puts its libraries, its order now, and *New Order* over the columns they change, only its
  list scrolls, each file takes one line, *Read Again from Plex* shows that it is reading, and
  *Look for New Orders* says when Plex didn't take the refresh instead of blaming a permission.
- **Internal — Running `land` again for a branch that waits in the line keeps its place.** The
  second `php tools/gate.php land` checks the new tip for conflicts and docs, gives the waiting place
  the new tip and options, and exits, and the command that first submitted the branch lands the new
  tip on its turn, so renumbering a schema step while queued no longer sends the branch to the end
  of the line.
- **Internal — A rejected landing names every failure of its first phase.** When a landing
  confirms a failure as the branch's while the guards, the changed tests, and the tools still run,
  it lets them finish, and the rejection names each other failure among them with its output and
  whether the target branch is known to fail it, so a branch with two broken guards is rejected
  once, naming both.
- **Internal — A check and a landing say when a branch in the line takes the same schema number.**
  `php tools/gate.php check` and `land` name the branch in the line that raises the same schema
  version and the files the two would conflict in, so a session renumbers its step before the wait
  rather than after a rejected landing.
- **Internal — A check runs the tests that list every table when a branch changes the schema.**
  A branch that adds or changes a table now runs, in `php tools/gate.php check`, every test that
  checks a rule against the whole schema, such as the names of tables and the list of what a new
  database starts over, so a problem a landing would find shows in the check first.
- **Internal — A worktree's preview updates the shared database copy only with develop's schema
  steps.** On the main checkout's data root, `tools/preview-server.php` compares each schema step's
  file with develop's and refuses to start a worktree with a step develop does not have, a copy newer
  than the worktree's code, or another database at another schema in `TABULARR_DB_PATH`, naming both
  schemas and the private data root to use instead. A worktree level with develop still brings an
  older copy up, as the main checkout would. While the preview runs, the app holds to the steps the
  tool compared and shows a page that says why, instead of starting a migration, when a merge
  changes them.
- **Docs — The guides say how a worktree's preview treats the shared database copy.**
  docs/RUNNING_LOCALLY.md "A worktree on the shared copy", the developer guide, and
  CLAUDE.md say which worktree may update the copy, what the tool refuses, and how to try a worktree
  with its own steps on a private data root that holds a copy of the database.
- **Internal — The main checkout's data root names the checkout whose code owns its database copy,
  so a script a worktree runs there is held as its preview is.** `tools/preview-server.php` writes
  `shared-copy.json` into the main checkout's data root, naming the main checkout, and every start
  on a root with that file, web or command line, holds code from any other git checkout to the
  schema steps develop has before anything opens the database. A worktree's `bin/migrate.php` or
  `bin/run.php` run with `TABULARR_DATA_DIR` at that root exits with code 1 and the reason when the
  worktree holds a step develop lacks, the copy is newer than its code, or `TABULARR_DB_PATH` names
  another database at another schema, and writes no backup and runs no retention there. A data
  root without the file, which is every install's, is checked by nothing.
- **Internal — A started worker preview notices when the main checkout brings the shared copy past
  its code.** A worktree's `tabularr-worker` preview reads the copy's two schema versions at every
  request and shows the page "This preview leaves the shared database copy alone" from the next
  request on, as a `php -S` preview does, and compares the schema steps again only when those
  versions or the step files' modification times change.
- **Performance — A Folder View opened while a library scan runs opens in about 300 ms.** Each
  batch of files a scan saves used to make Tabularr count the whole view again, so on a library
  of a million files a filtered Folder View, such as one that shows only series, took 1 to 2.5
  seconds a page for as long as the scan ran. Tabularr now keeps the files and folders of each
  Folder View opened during a scan and counts again only the files that changed since, so every
  page after the first opens in about 300 ms and shows the same counts a full count does. A task
  run that starts reads, before its first write, each Folder View opened in the last day, so the
  first page of those views opens in about 300 ms too, and only a view nobody opened that day
  takes 1 to 5 seconds on its first page during a scan. A view whose filter reads a file's general
  MediaInfo, such as one of the files with no subtitles, is kept the same way rather than counted
  in full for each batch.
- **UI — The slim band covers the library band too, so the media table stays where it is.** With
  Band Height set to Slim, the band above the media table was one 44 px line for a file or a
  selection but went back to the 122 px library band whenever nothing was selected, so the table
  jumped 78 px each time you clicked a row or went back to the library. The library band is now a
  44 px line too, with the library's name, its titles, files, and size on disk, the titles added in
  the last 30 days, and Explore Library, which still opens the drawer under it. The shelf of recent
  posters shows only with Full.

- **UI — Edges read more clearly in the dark theme.** A panel's edge is a little stronger, and
  the edge of a field, a button, a chip, a pill, or a badge, a divider inside a menu or a combo
  menu, and the rule under a table's head are a step stronger than a panel's, so each control
  reads as one thing while cards and containers stay quiet. The light theme looks as it did.
- **UI — The Recently Used section of the Run Task dialog stands apart in the dark theme.** Its
  task rows take a faint teal ground and a faint teal edge, so the section reads as set apart
  from the categories below it, and a row still lights up under the pointer.
- **Internal — The development tools keep their temp files under the system temp directory.**
  The visual suite's browser profiles, table benchmark snapshots, the private preview's data root,
  the dev server's rendered files, a gate check's output, and Infection's working files no longer
  land in the checkout. The table benchmark removes a snapshot nothing has used for 30 days, and a
  test fails when a tool names a new throwaway folder under the checkout.
- **Internal — The license notices describe only the macOS runtime this project builds.** The
  notices' inputs no longer hold a second description of FrankenPHP's own macOS release, which no
  package ships, nor the sources of its libraries, so the sources archive is the Windows runtime's
  alone and the notices build refuses a pin of that release. The notices and the archive are the
  same as before.
- **Desktop — Opening Tabularr again while its window is open brings that window to the front.**
  On Windows and Linux, opening Tabularr from the Start menu, the desktop icon, or the app menu
  while its window was open opened a second window exactly over the first, on the home page. The
  window that is open now comes to the front, restored if it was minimized, and a window opens only
  when none is open, as on a Mac. Ctrl+N, the window's New Window command, opens a second window.
- **UI — Tabularr says folder where it said directory.** The settings call their folders Backup
  Folder, Temp Folder, Trash Folder, Transcode Folder, Log Folder, Database Folder, and Data
  Folder, the Settings → Tasks page has a Working Folder section with a Custom Folder choice, the
  folder buttons say "Choose a folder", and the messages, the Events page, the Storage section of
  the Status page, the command-line tools, and the manual say folder too, as Windows, macOS, and
  the library pages do. Every name a program reads stays as it was, such as `trash_dir`, the keys
  of config.json, the environment variables, the API, and the addresses of the settings pages, so
  no configuration, script, or saved link changes.
- **Desktop — On Linux, opening Tabularr again while its window is open brings that window to the
  front.** Opening Tabularr from the app menu or a dock while its window was open opened a second
  window exactly over the first, on the home page. The window that is open now comes to the front,
  restored if it was minimized, and a window opens only when none is open, as on a Mac. The tray
  icon's New Window and Ctrl+N open a second window.
- **Desktop — On Windows, the tray icon and the taskbar button's menu have New Window.** Every
  launch of Tabularr on Windows opens a new window, from the Start menu, the desktop icon, or
  Shift+click on the taskbar button, as Chrome, Edge, and File Explorer do, while a plain click on
  the taskbar button switches to the open window. The tray icon's menu and the menu that a
  right-click on the taskbar button opens now offer New Window as well, which the Linux and macOS
  tray icons already did, and windows opened from the Start menu and from the desktop icon share
  one taskbar button.
- **Performance — The preset website draws its previews sooner.** A preview frame on
  presets.tabularr.com loaded the whole stylesheet of Tabularr, 357 KB, and each card was asked
  for again on every visit. A frame now loads only the rules a preview uses, about 130 KB, which
  the page starts loading before the first frame asks for it, and a browser keeps each card until
  the website draws that preset anew.
- **Performance — Two different Folder views opened at once seldom wait for each other.** The page
  that counts a view holds one of 256 locks rather than one of 16, so a page of another view
  rarely waits for that count. Prune History and Logs also deletes the counts Tabularr stores for
  the top bar and the pages that nothing has counted again for 30 days.
- **Connections — Setup's save and Update Webhooks ask each app in the background.** Saving
  Setup's *Automation* step and choosing *Update Webhooks* on the Status page used to wait for
  every Sonarr, Radarr, Lidarr, and Bazarr before the page answered, so three apps that never
  answered held it for about two minutes. Both now end at once and ask every app at the same
  time, and each app's result shows on the page as soon as that app answers or its 40-second wait
  ends. Leaving the page does not stop them, and the page shows the results when you come back.
- **Backup — An older version offers the backup from before the update.** When Tabularr starts on
  a database or a settings file that a newer version changed, it no longer only refuses. It shows
  *This Data Comes from a Newer Version*, which names the backup Tabularr made before that update,
  says when it was made, and that everything recorded since then is lost and your media files are
  not touched. It restores the backup only when you confirm, moves the newer files aside rather than
  deleting them, and asks a browser on another computer for the recovery code from the data folder.
  The newest backup made before an update is now kept outside *Retention Count* until the next
  update makes another, and Settings → Backups marks it *Kept*. Windows Setup no longer refuses to
  install an older version over newer data. It says whether such a backup is there, names it by when
  it was made, by which update, and by its folder, says what is lost, and asks. This works when you go back to 0.2.0 or any later version.
- **Deploy — A release of bug fixes is a patch release.** A version whose last number moves, such as
  0.2.1, now holds bug fixes of any size, and still never changes the database or the settings file,
  so you can go back from it by installing the version before it. A new feature or a change to the
  database or the settings file moves the middle number.
- **Performance — The first Folder View page after a scan that added files opens as fast as any
  other.** A scan that adds files now counts the files and folders of the Folder View that shows
  every library with no filter as it ends, so the first page after it reads that count rather than
  counting them, which took about 300 ms on a library of a million files. A task run from the
  command line counts again the counts the top bar and the pages show as it ends, as a run that
  Tabularr starts does, so the first page after it does not count them either. The "Slow request
  detail" line in the log now says how long a request waited for a busy worker before Tabularr
  started on it, and a page that a person waited for that long counts as slow.
- **Performance — The Preview of the styles Recently Added and Missing IDs opens in a fraction of
  the time.** A style's Preview tab in the preset browser counts the files the style marks. For
  these two styles it read every file of the library and tested each one against every condition,
  which took about 2 s on a library of a million files. It now reads the rows each condition names
  from that condition's own table, such as the Plex episodes added this week or the series with no
  TVDB ID, and counts the files those rows belong to, with the same count as before. The update
  adds an index on the date each media server and Sonarr, Radarr, or Lidarr added a title, a season,
  an episode, or a file, which takes a few seconds on a large library. A series episode's details
  still open in about a third of a second, because the lookup of an episode's media server rows
  reads them by the episode rather than by that index, which on a database without statistics for
  the new index read every Plex episode for each one and took about a minute.
- **Deploy — The third-party notices no longer name libedit and ncurses as part of the Linux
  runtime.** Neither library is inside the runtime the Linux packages carry, because only MIT
  Kerberos used them and it already left that runtime, so the build no longer makes them and the
  notices, and the License tag of the .rpm, credit only what the runtime holds.
- **UI — Media Server Episodes on Metadata Matches lists each file under its series.** The table of
  *Wrong Episodes*, *Waiting for Episode Matching*, and *Hidden*'s files names each series once, in
  a heading row with how many of its files the view holds and, outside *Hidden*, a *Hide All*
  button that hides them all. Each file is one row of the same height: its episode number, the episode the file holds over
  the file's name, and the episode the media server shows, in orange, after the server's logo. The
  file's name gets about four times the width it had at 1280 pixels, and *Open* and *Hide* are icon
  buttons at the end of the row.
- **UI — The advice of a gone ID's warning on Metadata Matches is in the text color.** On *Missing
  Titles*, the warning of a title whose ID TMDB or TVDB no longer holds keeps its orange for the
  sentence that says what happened, and the advice after it, from "Search TMDB for the title it
  was merged into" on, follows in the same paragraph in the ordinary text color. The *Record Gone*
  line of a confirmed match, on the *Missing TMDB* and *Missing TVDB* views and on a provider's
  source in the detail panel, is orange only for "TMDB no longer has this record." in the same way.
- **Desktop — The menu of the Windows tray icon follows the Windows theme.** It is dark when Windows
  uses the dark app mode and light when it uses the light one, as the Start menu and File Explorer
  are, and a theme changed while the icon runs shows the next time the menu opens. It was always
  light.
- **Security — A page in the Tabularr window may call the window, and a page in a browser still may
  not.** The window carries out a page's calls, such as opening a file or starting a drag, through
  an address of its own, which the page's security policy refused, so each call was refused once and
  sent another way, and the window's console logged every refusal. A page that Tabularr serves to
  its own window on the same computer now allows that address, `http://ipc.localhost` on Windows
  and `ipc:` on macOS and Linux, and a page that Tabularr serves to a browser, on the same computer
  or another one, allows no address but Tabularr's own, as before.

- **UI — The line after Confirm on Metadata Matches names the record and the title.** It reads,
  for example, “Confirmed TMDB's Severance (2022) for Severance (2022).”, so after several decisions
  each line says which title it is about. The table under it leaves out an ID the provider has no
  field for on that kind of title, such as a TVDB ID on a TMDB movie.

- **UI — Each view of Metadata Matches keeps its own Details choice.** Turning *Details* off on one
  view leaves the others as they were, and every *Matched* view starts with *Details* on.

- **UI — Hide, Hide All, and Unhide on Metadata Matches draw the page again in place.** The rows
  after the one that left move up, the page stays full and scrolled where it was, and the count and
  the pages follow. When the last row of the last page leaves, the page before it opens.

- **UI — A tooltip that runs past one line starts each sentence on a line of its own.** No line of
  a tooltip ends with one word alone, because the tooltip widens a little or moves a word down.

- **Tasks — Run Task's folder step opens on Library Paths each time.** It no longer opens on the
  library or the list you left it on the last time.

- **Tasks — Run & Monitor shows no message that the run was queued.** The task monitor it opens
  shows the run from the start.

- **Settings — The Development section is drawn as every other section.** It no longer carries a
  blue Dev mark in the list of sections or a blue icon.
- **Docs — README.md is rewritten for a person deciding whether to try Tabularr and for a person
  installing it.** It now links the website at the top, says where Tabularr fits beside Sonarr,
  Radarr, Plex, and the rest, lists what it needs, shows a quick way to try it with the promise
  that a new install changes no file, and has a Help section and two more pictures. The install
  table gains openSUSE and Homebrew on a Mac, the media tools table gains the Mac, openSUSE, and
  Arch Linux, and the README now says which installs answer only their own computer and that the
  Windows uninstaller can delete the data when you check its box. Building the packages, a
  package updated from a checkout, and the reasons behind running it on a NAS moved to
  `docs/PACKAGING.md`, and the README points a NAS owner to the Install with Docker guide.

- **Docs — The manual's scan pages say once what every scan shares.** *Include All Libraries*,
  *Libraries to Cover*, and *Worker Memory Limit*, and the two pitfalls every Get Latest task
  shares, are on How the scan tasks work, and the twelve scan pages link there. That page names a
  scan's steps as the task monitor does, and the System group lists its pages by what they do:
  scans, connections, metadata, MediaInfo, watch history, the trash and restores, maintenance,
  exports, and updates.
- **Docs — The manual's task pages are shorter where they explained Tabularr's inner workings.**
  Library Scan, Get Recent Changes from Managers and Servers, Set Episode Order in Plex, Get Latest
  from TMDB and from TVDB, and Prune History and Logs keep what a person needs, and long
  paragraphs on Accept Staged Output, Split Multi-Episode Files, Join Video Parts, Library Scan,
  and Back Up Database are lists. Pitfalls that several Manage pages repeated are written once on
  Move Files, Rename Files and Move Files link to the stopped run and the folders beside a video on
  Rename from Template as the rename pages do, and the right-click menu is written once on the Task
  Dashboard, and the other pages link there.
- **Docs — The manual's task pages say what to press instead of a command to run.** The pages of
  the system tasks that Run Task does not offer point to *Run Now* on the Schedules or System
  Schedules page, and the descriptions of thirteen system tasks lead with what the task does for
  you.
- **Docs — The manual's task pages no longer report what somebody once tried.** Timings and
  results read as facts of the task rather than as a test, the pages say run instead of job,
  links between manual pages are written so the site checks them, and the pages drop the history
  of upgrades that no installation of the released version went through.
- **Docs — The manual's Media Table and Settings pages are easier to find your way in.** Episode
  orders and Compare providers sit under Metadata Matches in the menu, the table's own pages come
  first, and Metadata Matches opens on its overview. The Views page describes the table options
  menu, Columns lists the title's own fields and the columns Tabularr works out, Filters keeps the
  rules about empty values together, and New subtitles says which subtitles it lists before how to
  read a row. The settings pages open with what you come to them for and end with their pitfalls,
  the settings rows give their default and their range, and long paragraphs on Backups,
  Connections, Scanning, Status, Title Tags, and New subtitles became lists and tables. The pages
  name tasks, pages, and settings as links, the Edit Subtitles page links to Checking a subtitle
  rather than repeat it, and the history of changes made before the first release is gone.

- **Docs — The guides on connections, your library, tasks, and scripts are easier to follow.**
  Triggers from Sonarr and Radarr is now Triggers from other apps, because Lidarr, Bazarr, and
  scripts call triggers too, and Names and Episode Numbers in Each App is now Names and episode
  numbers in each app, with the same addresses as before, and the Connections step of Setup names
  the guide by its new title. On the triggers page, Let Setup add it for you follows the steps for
  a script or another app. The rules for which changes ask Sonarr
  to rescan are told once, on the Sonarr page, and Scan and update links to them. Long paragraphs
  on Tabularr Metadata Provider and Libraries on network storage became lists, the Sonarr page
  says that Metadata Priority needs Show Advanced, and the Bazarr page asks for the API key after
  the step that opens the connection dialog. The guides name tasks and the Media Table as links,
  and the history of changes made before the first release is gone.

### Fixed

- **Library — Renamed files no longer count twice while a media server lists their old file
  names.** After Rename in Sonarr and before the server scanned, an Episode Matching cell counted
  each renamed file as missing under its new file name and as not known under its old one, and the
  dialog listed the old file names as files Tabularr was not sure of. Each file now counts once:
  the dialog lists a file the server lists at a path no longer on disk as Not on disk, with Scan
  the library in the server as the fix, and lists each file on disk the server holds no episode of
  as Missing, so its rows always match the cell's counts.
- **UI — An Episode Matching cell that says Updating no longer says Not updated under it.** While
  Plex was still applying one of TVDB's orders after Set Episode Order, the In Plex cell read
  "Updating" over "Not updated", two words that say opposite things. The cell now says Updating
  alone until Plex is done.
- **Library — A card stops saying Updating once the media server moves no more files.** Files a
  media server never moves, such as files renamed on disk that the server has not scanned yet, kept
  an Episode Matching cell saying Updating for 15 minutes after Set Episode Order. From the read a
  minute after the change, a series whose waiting files are the same as at the read before shows
  its counts, and its row under Set in Media Servers names those files in a warning. Tabularr still
  reads the series 5 and 15 minutes after the change.
- **Processing — A second Set Episode Order starts at once.** A run that was still waiting for a
  media server to show its new order held back the next run for up to a minute, because the task
  runs one at a time. It now stops waiting as soon as another run is queued, and Finish Media Server
  Reads reads the series the server has not moved yet.
- **UI — A tooltip closes when a live update changes what it describes.** A tooltip open over an
  Episode Matching cell went on showing the old words after the cell changed in place, such as
  "still applying the new order" over "15 missing". It now closes, and the next hover shows the new
  words.
- **Library — A media server that stops answering after Set Episode Order no longer leaves its card
  saying Updating.** Tabularr kept reading such a server again every 10 minutes for good, so its
  Episode Matching card said the server was still applying the order long after the change. The
  last of the reads 1, 5, and 15 minutes after the change now ends the wait, as it does when the
  server answers, and the card shows its counts again.
- **UI — A card whose next read of a media server is late no longer names a time that has
  passed.** While Finish Media Server Reads waits behind other work, the Updating cell, its
  dialog, and the card's line said Tabularr reads the series again at a time already gone. They
  now say Tabularr reads it when Finish Media Server Reads runs.
- **Processing — Every check against the audio kept from before an update is checked again.** A
  check is kept once it ran, so a subtitle checked before Tabularr's latest rules for the check could
  keep a green check that the rules now read as a third of a second early, or Too few lines on a
  subtitle in two languages. The update checks each kept subtitle again, from the audio Tabularr
  already read where it kept it, and its New Subtitles row waits for that check.
- **Processing — Keep Every Line keeps a line Sync to Audio moves before the start of the video.**
  A sync that moved a subtitle earlier took out each line it would end before the video starts, such
  as the Comment events that mark an episode's chapters at 0:00 or a spoken line in its first second,
  though Keep Every Line says the sync takes out no line. Such a line is now kept at the start of the
  video for its own length, and with Keep Every Line off it can be kept one by one like any other line.
- **Library — A library scan leaves a person's file in a `.tmp` folder.** A scan deleted a file a
  day old in a folder named `.tmp` when its file name held eight letters and digits the way Tabularr
  names an unfinished output, such as `Show - S01E02.7be41a0c.mp4`, even when Tabularr had not
  written it. A scan now deletes only the unfinished output of a file in the folder that holds the
  `.tmp` folder, and leaves every other file where it is.
- **Processing — Sync to Audio and New Subtitles check a subtitle whose every line shares time with
  another.** A subtitle in two languages, one that keeps each original line as a Comment event, or one
  with a credit on screen over the whole video was refused as having no spoken lines, at any shift. Such
  a subtitle is now checked and synced by each of its lines once, without the line over them all.
- **Diagnostics — Two faults with the same cause keep a row each on the Events page.** When the
  failures of several files carried one cause, such as safety policies a run could not read, each
  file's row took the place of the one before it, so the Events page kept only the last file's
  fault. Each fault now keeps its own row, and one fault that several parts of Tabularr log is still
  one row.
- **UI — A media server still applying a new episode order shows no count until it is done.** A
  server needs from under a minute to a few minutes to move a series' files after Set Episode Order
  changes its order, and the card counted files on their way as wrong and not known while its dialog
  read the server again and said otherwise. Until a read finds the server done, the cell shows a
  spinning icon and Updating, its tooltip, the server's line on the card, and the dialog say when
  Tabularr reads the series again, and the counts then appear by themselves, the cell always
  showing the dialog's own read.
- **UI — A media server's panel on an Episode Matching card says Set where the order is set but
  not every file is right.** Such a panel had no chip, only its sentence. It now has a Set chip
  with an episode order's icon, without a count, on Plex, Jellyfin, and Emby alike and while the
  server is still updating, and Done still means that every file is right.
- **UI — An Episode Matching card says only what it checked about Plex and the next episode.** The
  Set in Plex panel no longer warns that Plex would show fewer files right, which it took from
  Tabularr's own count of the order rather than from Plex's list, and the warning of the next
  episode names only the media servers that show the series in Tabularr's order.
- **Connections — A file Sonarr renamed or moved stays a file Sonarr manages.** Get Latest from
  Media Managers counted a file that Sonarr renamed or moved since the last library scan as one
  Sonarr no longer lists, because Sonarr gave it a path Tabularr had not seen yet. Until the next
  scan, such a file was matched by its old file name instead of by the episode Sonarr has it on,
  and a whole series Sonarr moved to another folder lost every file this way.
- **Library — A media server cell says All correct only where the server shows Sonarr's whole episode
  title.** A file Sonarr manages that a server shows under an ID Tabularr cannot link counted as
  right when the server's title was only the start of Sonarr's, such as "Day 1" for "Day 10", or
  when both titles were placeholders such as "Episode 3". Such a file now counts as not known.
- **Connections — A file Sonarr no longer lists counts as one Sonarr does not manage.** Tabularr kept
  counting a file Sonarr had dropped while the file stayed on disk as a file Sonarr manages, so it
  stayed on Sonarr's old episode and Choose Episodes could not offer it. Get Latest from Media
  Managers now forgets such a file once it has read the whole series from Sonarr, and changes
  nothing for a series it could not read completely.
- **Performance — An Episode Matching card of a long series opens at once.** The card of a long
  series that Set Episode Order had read from a media server took seconds to open, and longer for
  each library and each media server that showed the series, because Tabularr read every episode the
  providers list for the series once for each episode its files hold. It now reads them once for the
  card, so the card of a series with 2,700 episodes opens in a fraction of a second and shows what
  it showed before.
- **Processing — Sync to Audio moves every subtitle New Subtitles shows early or late, and keeps the
  signs with their lines.** Sync to Audio checked a subtitle with every spoken line and half a second
  of room, so a row that read Lines 0.3 s early led to a sync that moved no line, and a subtitle with
  signs could be moved by minutes or given a wrong speed. It now checks as New Subtitles does, moves a
  sign or a song with the line nearest it in time, and leaves lines less than a quarter of a second
  early as they are, which the green check's tooltip says.
- **Tasks — A canceled or stopped run no longer leaves its unfinished output beside the file.** A
  run that was canceled, or whose worker was stopped, while it remuxed a file left the half-written
  copy, as large as the file, in the hidden `.tmp` folder beside it until the daily cleanup a day
  later. Tabularr now removes it when the run is canceled, when it finds a run whose worker is gone,
  and when it starts, and it removes only the files it wrote there.
- **Diagnostics — One fault is one row on the Events page.** A fault that several parts of
  Tabularr report in turn, each adding what it was doing, such as Fix IsStreamable on a file with no
  readable index, showed one Error row for each part. The Events page now shows one row that says
  all of it, and the log files keep every line.
- **Tasks — A run that may not write its files says why.** A run that skipped every file because
  Tabularr could not write to the library folder ended with "library access is read only", and its
  row on the Events page said only that 0 files were checked. Both now say that Tabularr may not write
  to the files and give the reason each file reports, such as a library folder Tabularr cannot write
  to, a library set to read only, or the Library Access setting.
- **UI — The dialog of the files a media server shows wrong reads the server again after a rename.**
  After Rename in Sonarr, or a sync that finds a series' files at new paths, Tabularr kept using what
  it had read of the series before, under the old file names, so the dialog matched no file and the
  server's count on the card could call every file missing. Tabularr now forgets that read then.
- **Library — A scan sizes its progress by each metadata provider's fetches.** A scan now counts
  the titles each metadata provider will fetch before that provider's pass and sizes the progress bar
  by them, and a scan that takes up the merge an interrupted scan left sizes the memory of the
  scanning process by the files in the library. Both were built and tested but never turned on in an
  installed Tabularr.
- **Library — A Library Scan sizes a metadata provider's pass by the owed titles it fetches.** A
  Library Scan fetches at most a thousand of the titles a metadata provider still owes, besides the
  titles it found, and leaves the rest for later scans. Its progress bar counted every owed title,
  so a scan of a library that owed thousands showed the provider's pass as many times longer than it
  ran.
- **Settings — Status offers Keep and Remove for a held removal whose record lost its file total.**
  When Tabularr stopped while it wrote down a removal the Bulk Delete Guard holds, Status said it
  could not check whether libraries were on hold and offered only Open Events, so the libraries
  stayed on hold. Status now shows the hold with Keep Held Libraries and Remove Held Libraries, and
  either one ends it. A start also ends a hold whose removal config.json no longer makes, as the page
  already said it would.
- **Settings — The Connections page says when it could not read the library paths.** The Bound To
  column said Not bound for every media manager and media server when the library paths could not be
  read. It now says Could not read, and its tooltip says why and where to look.
- **Tasks — A media server sync names a missing API key.** A Plex, Jellyfin, or Emby connection
  saved without its API key ended Get Latest with "1 server could not be read completely", which
  blamed the server. The task now says that the connection has no API key and that it is added on the
  Settings → Connections page.
- **Tasks — A media server sync treats the replace-me placeholder as a missing API key.** A Plex,
  Jellyfin, or Emby connection whose API key was still the replace-me placeholder of an older
  config.json was asked with it, and Get Latest said the server could not be read completely while
  the Status page said the key was missing. The sync now asks the server nothing and says that the
  connection has no API key, as the Status page does.
- **Processing — The audio check no longer finds a subtitle half a second off in sync.** The check
  left any answer within half a second of no change as no change, so New Subtitles showed a subtitle
  half a second early or late in sync, and a sign or a song shown beside the dialogue swayed it, so a
  subtitle made from an anime's own track often read as *No sync found*. It now judges a subtitle by
  the lines that show alone and calls it in sync only within a quarter of a second of the speech.
- **Processing — Fix no longer fails on a cue that starts with a line break code.** A cue such as
  `\N {\clip(0,0,320,240)} 1,000 …` stopped Wrap Long Lines with a division by zero, and the whole
  subtitle was left unfixed. Fix now takes the spaces beside a line break code with it.
- **Processing — Fix closes a styling code after every shape of its values.** Repair Text Errors hid a
  word that touched a code, as the Hello of `{\kfHello`, showed the values of a transform that holds a
  clip or of a code the subtitle ends inside, as `{\pos(320,`, and showed a code whose row break
  follows its brace. Fix now closes each after its codes, and writes a space where the codes stood
  between two words.
- **Processing — Fix keeps two words apart beside a brace that pairs with nothing.** With Restyle
  Punctuation and Capitals on, `Hello }{ world` became `Hello}{world`, and `Wait! </u> }{ 1,000`
  became `Wait!1,000` on screen. Fix now removes the space beside a brace only inside the block it
  opens or closes.
- **Processing — Fix keeps the space before a number written with a leading dot.** With Restyle
  Punctuation and Capitals on, `a .45 caliber` became `a.45 caliber` and `go .5` became `go.5`. Fix
  still removes the space before a period or a comma that ends a word.
- **Processing — Fix and Clean Subtitle Files keep a number below one cue's text.** Repair Text Errors
  and Remove Stray Cue Numbers removed a last row holding only a number near the cue's own, so a
  count or a score a player showed went. They now remove such numbers only when most cues of the
  subtitle carry one, as a broken subtitle that repeats each cue's number does.
- **UI — The dialog of a media server's count says when nothing is wrong.** It opens with a title
  such as Plex Shows Every File Right, Files Missing in Plex, or What Plex Shows when it lists no
  file, where it used to say Files Plex Shows Wrong above a sentence that Plex shows every file right.
- **Settings — Media Tools names a media tool program that is an empty file, as Status does.** When
  an antivirus left a program as an empty file, the Media Tools page said it was found, or not on the
  PATH, and the install command it gave does nothing for a package already installed. The program's
  field now names the empty file, and the page gives the command that installs it again, such as
  `sudo apt install --reinstall mediainfo`.
- **Tasks — Retry Deferred edits the files Edit Tracks planned from a fast MediaInfo read.** Once
  the Detailed MediaInfo of such a file was read, Retry Deferred and Read Detailed MediaInfo and Run
  Again still refused it and asked for Edit Tracks to be run again. They now plan the file again from
  its Detailed MediaInfo and edit it.
- **Processing — Fix keeps the words after a font tag that has no color.** With Restyle Text on,
  a cue such as `<font>Hello</font> there` lost Hello, and one with a half-written `<font` lost every
  word up to the next tag, because the restyle took the words up to a later tag's `>` as part of the
  font tag. Fix now removes only the font tag itself.
- **Processing — Fix leaves the values of a styling code as they are.** With Restyle Text on, a code
  that places, moves, fades, or clips a line, such as `{\pos(320,50)}`, got a space before its
  values and after each comma, which a player no longer reads as the code. Fix now leaves every such
  code as it is.
- **Library — A file whose episode title and air date prove its episode stays matched when TVDB
  lists the series in a random order.** TVDB marks a few series, such as Great Pretender, as listed
  in a random order, and Tabularr then sent every file of the series to review, so each media server
  on the series' Episode Matching card said Not known. Now only a file that nothing but its episode
  number matches waits for you, and the card says that TVDB lists the series in a random order only
  while such a file waits.
- **Processing — Fix keeps a styling code that runs over two rows hidden.** Repair Text Errors broke
  a code that a wrap split over two rows, such as `{\pos(320,` with `50)}` on the next row, into
  `{\pos}` and the values after it, which a player showed as words. Fix now leaves such a code as it
  is.
- **Processing — Fix keeps a color or transparency code hidden when nothing closes its tag.** Repair
  Text Errors removed the opening brace of a tag such as `{\4a&H00& 1,000 now` or
  `{\1c&HFFFFFF& Hello`, whose first code has a number in its name, and a player then showed the code
  as text. Fix now closes the tag, as it does for every other code.
- **Processing — Fix keeps two words apart when only a styling code or a tag stands between them.**
  With Restyle Punctuation and Capitals on, a cue such as `Hello{\an8} [laughs]` became
  `Hello[laughs]` and `Hello{\an8}<i> world</i>` became `Helloworld` on screen, because the restyle
  removed the only space a player shows between the words. Fix now keeps that space.
- **Processing — Fix IsStreamable no longer logs an error for every file it fixes.** Each file it
  made streamable added an error line to the task log and a row to the Events page, which named the
  temporary file the task had just written, although the file was fixed. The task now reads that
  file from the disk and logs no error.
- **Processing — Fix keeps the words after a font tag that has no color.** With Restyle Punctuation
  and Capitals on, a cue such as `<font>Hello</font> there` lost Hello, and one with a half-written
  `<font` lost every word up to the next tag, because the restyle took the words up to a later tag's
  `>` as part of the font tag. Fix now removes only the font tag itself.
- **Processing — Fix leaves the values of a styling code as they are.** With Restyle Punctuation and
  Capitals on, a code that places, moves, fades, or clips a line, such as `{\pos(320,50)}`, got a
  space before its values and after each comma, which a player no longer reads as the code. Fix now
  leaves every such code as it is.
- **UI — The keyboard focus stays on New Subtitles when a live update removes its row.** When the
  subtitle whose row held the focus was no longer listed, as when Bazarr deleted it, the focus fell
  to the top of the page. It now moves to the same button of the next row, or of the row before
  when the removed row was the last.
- **Tasks — A subtitle or video task reads the disk where the library does not list the files yet.**
  Convert ASS to SRT and the other tasks that run their own search of the library found nothing in a
  work folder outside every library, or in a library whose first scan had not finished, when File
  List Source was Automatic. They now read those folders from the disk, as the other subtitle tasks
  do, and check each file they find there themselves.
- **Processing — New Subtitles no longer reads a whole video to compare a subtitle with tracks it cannot use.**
  A subtitle is compared only with one the audio check found in sync, but the comparison still
  extracted the subtitles inside the video first, for a picture subtitle no check can hear and a
  text track whose check had not run. It now extracts them only for a track the audio check found
  in sync.
- **Processing — Fix keeps a number after an ellipsis on screen.** With Restyle Punctuation and
  Capitals on, a cue such as `{\i1 ...42`, whose formatting tag nothing closes, lost the number,
  because the restyle removed the space after the tag and the repair then closed the tag around the
  number. Fix now leaves such a cue's space where it is.
- **UI — A New Subtitles row drawn again no longer takes the keyboard focus back.** When a live
  update drew nothing in place of the row that held the focus, the page remembered that row, and
  the next update of it moved the focus there from wherever you had moved it since.
- **UI — A subtitle track inside a video shows the green check only once its text is checked.**
  The cleaner, the checks for long lines and text errors, and the language check never ran on a
  track, yet its row showed the green check. The row now shows Not all checked until Tabularr has
  read the track's text, which it does when it checks the track against the audio, so the video is
  read only once.
- **UI — A subtitle whose language Tabularr could not tell no longer shows the green check.** A
  subtitle whose text was too short or mixed to tell its language, or whose tag names a language
  Tabularr cannot recognize, now shows Language unclear or Language not checked, and the Alerts
  filter finds it under Not All Checked.
- **UI — A New Subtitles row shows a speed change that its checks agree on once.** A row whose
  video length, timing comparison, and check against the audio all found Speed 23.976 to 25 showed
  that label three times. It now shows one label, whose tooltip names each check that found the
  change, with Basic Sync and Sync to Audio beside it, and the strip of Edit Subtitles shows the same.
- **Processing — New Subtitles compares a subtitle only with one that the audio found in sync.** Two
  subtitles off by the same amount lined up with each other, so the timing comparison called the new
  one right or offered a Basic Sync that copied the other one's error. Another subtitle file or a
  text track inside the video is now used for the comparison only once the check against the audio
  found it in sync, and an image subtitle, which that check cannot read, is no longer used.
- **Processing — Keep Company Credits keeps the credits of Scripps Networks and Closed Captioning
  Services, Inc.** Clean Subtitle Files with its default options removed "Closed Captions provided by
  Scripps Networks, LLC." and "Captioned by Closed Captioning Services, Inc." as ads.
- **UI — The heading row of Run Task's folder step looks like a heading.** In Clean Subtitle Files and
  the other tasks that run on library folders, the row that names Folder and Library was as tall as a
  folder row, and its select-all box looked turned off although it worked. The row is now a heading's
  height, and its box looks like the working box it is.
- **UI — The Width box of the column builder writes every width one way.** A width from its list
  read "90 px" while any other width read "80px", and every width now reads like "80 px".
- **UI — The media panel opens on an older SQLite.** Clicking a file in the Media Table said
  "Failed to load media panel." when Tabularr ran on an older SQLite, such as Ubuntu 24.04's 3.45 in a
  checkout started with the system's PHP, because the read that picks the provider whose cast a title
  shows named the title inside an `ORDER BY`, which SQLite 3.50 and earlier refuse. The read now
  picks the provider in a form SQLite 3.45 accepts, and the runtimes Tabularr ships run SQLite 3.54.1.
- **UI — A person filter and the Actors column's folder value work on an older SQLite.** A filter on a
  person, such as Actors is not empty, and the Actors column's value on a folder row in Folder view
  could fail on SQLite 3.45 with "parser stack overflow", because the rule that picks whose cast a title
  shows read the saved Metadata Priority 17 times. It now reads it once.
- **UI — Folder rows show their values under a person filter on an older SQLite.** With a filter on a
  person and Show Folder Values on, the folder rows of Folder view showed no values on SQLite 3.45, which
  refused the statement of a MediaInfo column such as Video Codec with "parser stack overflow". That
  statement now works the folders' files out once, so a page of such values also loads in about half
  the time under a filter on a person.
- **Processing — Fix keeps the words after a half-written tag on screen.** A cue with an `<i` or a
  `</i` that has no `>` of its own, before a later `>`, lost the words between the two when Restyle
  Punctuation and Capitals removed an underline or a font tag between them, or a repair removed a brace
  there, because the two became one tag that a player hides. Every repair and restyle now leaves such a
  cue's words where a player shows them.
- **UI — A media server's cell says All correct only when Tabularr knows each file's episode.** On
  an Episode Matching card, a file whose match waits for a person, a file with no match, and a file
  Tabularr knows only by the episode number in its file name, which the server read too, count as
  not known, and so do the files a person hid and the kinds turned off in Settings. The server's
  panel says Done, and Write .plexmatch Files says every file is at its own episode number, only
  where the cell says All correct, and a panel says Not needed only where no file of its order waits
  for a person.
- **UI — A media server's cell counts a file right only where the server shows the episode ID Tabularr
  matched.** On an Episode Matching card, a file the server shows under another TMDB or TVDB episode ID
  than the one that tells Tabularr its episode, even by the same episode title, now counts as not known,
  as it does for the .plexmatch tasks and the dialog of the files a server shows wrong. That dialog is
  named Files Tabularr Cannot Check in Plex when it lists only such files, says why Tabularr cannot
  check each, and its last sentence names only the files it was worked out for. Where only such files
  could make a server show fewer files right after Set in Plex or Rename Files to Episode Order, the
  panel's warning says that it may.
- **UI — An Episode Matching card's panels no longer repeat the note above them.** Where the blue note
  says that files of an order wait for you, the Files on Disk, .plexmatch Files, and provider panels of
  that order no longer say it again, and a card drawn again asks for its order and group once.
- **UI — Rename in Sonarr asks Sonarr again before it renames.** A file another tab listed is left as
  it is when Sonarr would no longer give it a new name, and a series
  Sonarr no longer holds says so in the dialog. The Media Server Matching card of the overview counts the
  episodes your media servers show as the wrong episode, rather than claim the rest right.
- **Connections — A sync no longer hides a Plex item matched to a remake of the same title.** A Plex
  item matched to a show Plex has not read yet keeps the show it held until Plex reads the new one, also
  when the new show has the same title and only another year, so Set Episode Order sees that the item
  moved.
- **UI — Set Episode Order counts a file right only where the server shows the episode ID Tabularr
  matched.** Its dialog and the Set in Plex, Set in Jellyfin, and Set in Emby panels counted a file
  right by its episode number or episode title alone. Such a file now counts as not known, as on the
  server's cell, and the dialog says in one sentence why Tabularr cannot check such files.
- **UI — The Set panel of an Episode Matching card says why Set Episode Order refused an order.**
  Where Set Episode Order read a server's list of the order and refused it, such as because Plex now
  matches the series to another show, the panel said that Tabularr could not read the list. It now
  says only why the order is not set.
- **UI — The Set panel of an Episode Matching card counts from the Set dialog's read at once.** After
  Set in Plex, Set in Jellyfin, or Set in Emby read the server's list of the order, the panel kept
  saying that Tabularr had not read the list until the card was drawn again. It now counts from that
  read as soon as the dialog has it.
- **UI — Each panel of an Episode Matching card says what Tabularr cannot tell yet.** The .plexmatch
  Files, Files on Disk, and provider panels that held only a Not known badge now say what Tabularr
  cannot tell about the clicked order. The Files on Disk panel asks you to set the order in a media
  server too only where that server's own panel offers it.
- **UI — The dialog of the files Emby shows wrong says why it cannot check them.** Where Emby shows no
  episode ID for a file, as with its metadata downloaders off, the dialog says so above the list.
- **Processing — Rename Files in Media Manager leaves a file whose episode you chose since.** Rename
  in Sonarr says how many files it left out because they changed since its list was drawn, and the
  task checks each file again when it runs, so a file you gave another episode in Compare Episodes
  keeps its name.
- **Processing — Set Episode Order stops when Plex matches a series to another show.** Where Plex's
  list of the order holds none of the series' episodes, Set Episode Order now stops and says that
  Plex matches the series to another show, with the step in Plex if that show is wrong. A list of the
  series' own show that holds only some seasons, as a DVD order can, is still set. Before, a rematch
  to a show with the same title and year kept the old show's IDs and the order was set on the wrong show.
- **Processing — Set Episode Order works again on a series Plex gives a new ID of the same show.**
  When Plex gave a series a new ID with another year, Tabularr kept the old ID and refused the
  series as matched to another show. A sync of Plex now reads the list of the series' order for the
  new ID, and where it holds episodes of the series, Tabularr takes the new ID, title, and year, so
  the order can be set and undone again.
- **Docs — The manual says that a match Sonarr's episode title or air date confirms counts as
  known.** The help for a media server's All correct cell and the Set Episode Order in Media Servers
  page now say that Tabularr knows a file's episode when Sonarr's episode title or air date for it
  agrees with TMDB's or TVDB's, although Sonarr took the episode from the number in the file name.
- **UI — The overview counts every episode your media servers show wrong.** The Media Server Matching
  card now counts the files you hid and the files a server shows as no episode, and says so.
- **UI — An Episode Matching card is drawn again after Rename in Sonarr.** The card kept its
  warning of files named for other episodes after the rename ran. The Sonarr panel now says the
  rename is queued, and the card is drawn again by itself when the task ends.
- **UI — Every server cell of an Episode Matching card's season table lines up as its column.** A
  count that opens a dialog, such as "8 wrong" over "1 missing", stood at the left of its cell while
  every other cell of the column stood at the right. It now stands at the right as well.
- **UI — The Files on Disk panel keeps Not possible beside its name.** The badge and the Rename
  Files to Episode Order button were too wide together, so both moved under the panel's name. The
  badge now stands at the right of the name, as on the other panels, and the button on a line of its
  own under it.
- **UI — The Files on Disk panel offers Rename Files to Episode Order only where the task would
  rename.** Where the task would leave every file of the series as it is, such as when two files
  would both be S01E09 in the order, the panel offered the rename and the run renamed nothing. The
  panel now says Not possible with the reason, and otherwise counts the files the task renames.
- **Connections — Will Show names an episode that only another order of a provider lists.** Such an
  episode, as TheTVDB's DVD episode The Beginning of 12 Monkeys, showed only its number in Set Episode
  Order, such as S04E10. Tabularr now keeps its title with the order the next time it fetches the
  order, which the dialog does each time it reads a series from Jellyfin or Emby.
- **Connections — Set Episode Order names the provider whose order it could not fetch.** Where
  Tabularr does not know whether a Jellyfin or Emby server reads a series from TMDB or TVDB, the note
  said it could not fetch the order from TMDB beside TheTVDB's error. It now says that Tabularr does
  not know which provider the server reads from, and names the provider that did not answer.
- **UI — An Episode Matching card is fetched once after Set Order.** The tab that started a run of
  Set Episode Order in Media Servers drew the card of each series the run set two or three times
  when the run ended, and now draws it once, in its place.
- **Diagnostics — Settings → Status says No problems detected only when every check answered.**
  A check that could not read what it looks at, such as the record of lost connections or of failed
  tasks, now shows a gray row that says what Tabularr could not check, where the page said No
  problems detected with nothing in the top bar. The top bar keeps a gray badge for such a row, and
  the page says how many items you dismissed are hidden.
- **Tasks — Install External Tools puts back a tool whose program is gone.** A copy of FFmpeg,
  MediaInfo, or MKVToolNix that Tabularr installed counted as up to date while its version file was
  there, so a program an antivirus removed was never put back. The task now installs the copy again
  when one of its programs is missing.
- **Tasks — A subtitle the audio could not line up is counted as blocked.** With the Sync Method
  Against the Audio, Retime Subtitle Files and Retime Embedded Subtitles counted a subtitle the audio
  did not line up, one with no video to listen to, and one whose read was stopped as a skipped file
  that needed nothing. The task monitor now lists each under Blocked, and Check Actual Subtitle
  Language does the same for a file it could not judge every subtitle of.
- **Tasks — File Filters no longer leave out a file only because of a fast MediaInfo read.** A filter
  on a value a fast read can store differently, such as DTS-HD Master Audio stored as DTS, now makes
  such a file wait for its Detailed MediaInfo, and the run lists it as waiting, where it was excluded
  by the filter.
- **Diagnostics — Every check of Settings → Status says when it could not look.** The checks of
  missing library folders, title folders, Series paths, albums no media manager answered about, the
  Trash folder's size, Plex as the first source, NFO files of other programs, script tasks, and the
  webhook port showed nothing when their own read failed, so the page could say No problems
  detected. Each now shows its gray Not checked row, beside anything it did find.
- **Library — Libraries stay on hold when the Bulk Delete Guard's record does not read.** A hold
  whose record Tabularr could not read counted as no hold, so a scan could go on to remove what the
  guard held back. The libraries now stay on hold, the Health panel says the hold could not be read,
  and Settings → Status shows a Not checked row.
- **Tasks — Install External Tools puts back a program an antivirus emptied.** A program file that
  is there but holds nothing now counts as missing, as a deleted one does, so the task installs the
  tool again.
- **Tasks — No task acts on a value a fast MediaInfo read can get wrong.** A File Filter that a fast
  read lets a file pass, such as one that leaves out DTS-HD Master Audio from a track stored as DTS,
  now makes the file wait for its Detailed MediaInfo too, and so does a scheduled run's first pass
  over the library. Remove Audio Tracks and Extract Audio wait for it as well when they choose a
  track by its codec or by a role such as commentary.
- **Tasks — Settings says a media tool an antivirus removed is not available.** After an
  antivirus emptied or deleted a program that Install External Tools had installed, Settings → Media
  Tools still said the tool was ready and up to date and offered no Install button, and Settings →
  Status listed no problem, until a setting was saved. Both now say the tool is not available as soon
  as its program is gone or empty, and the Install button puts it back.
- **Tasks — Tabularr no longer runs a media tool program that was emptied after it was checked.** A
  program on the system path or at a path typed in Settings → Media Tools that an antivirus emptied
  still counted as the tool until a setting was saved. It is now checked again as soon as its size or
  date changes. Settings → Status and Settings → Media Tools call a program that is there but empty an
  empty file, and a copy Tabularr installed that lost a program names the programs missing from it.
- **Connections — A failed read of the media managers' library paths is never kept.** When the
  library paths linked to Sonarr, Radarr, or Lidarr did not read, Tabularr kept the empty answer until
  something changed, as if no media manager covered a library. The next read now asks again, the
  failure is a row on the Events page, and Settings → Status shows the albums check as Not checked.
- **Connections — Library paths that cannot be read are never taken for no library path.** When the
  library paths did not read, a media server sync went on as if no path named the server, which
  cleared the warning that a server matched no files, and the owed reads ended the files they were
  waiting on. A sync now reads nothing from that server and its result says that Tabularr could not
  read its library paths, the owed reads stay as they were, the folder monitoring status is unknown,
  and Settings → Status shows the media server check as Not checked.
- **Diagnostics — The Storage section says when the Trash size could not be read.** A folder size
  measurement that Tabularr could not read showed the Trash as not measured yet. The Trash tile and
  the line under the tiles now say it could not be read, as the Health section's row above them does.
- **Tasks — Find Tracks Longer Than Video counts a track it could not compare as blocked.** A file
  with a track that carries no duration counted as one whose every track ends with the video. The
  summary now says every track that has a duration does, and the task monitor lists the file under
  Blocked.
- **Tasks — Edit Tracks never applies a plan made from a fast MediaInfo read.** Edit Tracks plans its
  edit when the run starts, so a run a trigger started, and Read Detailed MediaInfo and Run Again,
  read a file in detail and then applied the plan made from its fast read, which could remove a
  DTS-HD Master Audio track that the fast read stored as DTS. Such a run now reads the file in detail
  before it plans, and a file whose plan came from a fast read is left unedited with a line that says
  to run Edit Tracks on it again.
- **Diagnostics — The Trash size check says when it has no measurement to judge by.** With a warning
  size set, a Trash folder that was never measured, and a measurement that stopped short under the
  warning size, showed nothing on Settings → Status. Each now shows a gray Not checked row, which for
  a folder never measured points at Measure Now.
- **Library — A Bulk Delete Guard record that was only partly written keeps the libraries on hold.**
  A record of a held removal that lacked the library's file count read as no hold. The libraries now
  stay on hold, and Settings → Status shows the guard as Not checked.
- **Processing — Fix keeps two words apart when it repairs a brace between them.** An override tag
  that nothing closes right after a word, as in `now{\an8 go`, a stray brace beside a tag, and an empty
  pair of brackets between two words, as in `Hello[ ]there`, now leave the space that parted the words,
  where Repair Text Errors joined them into one, such as "nowgo".
- **UI — A cut Media Table cell always ends with an ellipsis.** Where the edge of a column fell on the
  divider between two values, or on a space, the cell showed no ellipsis and read as whole, such as
  "ASS | SRT" for a file with eight subtitle tracks. The cell now ends with an ellipsis wherever it is
  cut.
- **UI — The keyboard focus stays on its button when a New Subtitles row is drawn again.** When a live
  update or a row's own button drew the row, or the strip of Edit Subtitles, again, the focus fell to
  the page, and the next Tab started from its top. It now stays on the same button, or on the button in
  the same place.
- **Connections — Set Episode Order in Media Servers leaves a series whose server item now belongs to
  another show.** When a person matched a series in Plex, Jellyfin, or Emby to another show after
  Tabularr last read the server, the task set the order on that other show and kept the change, and its
  Undo, under the series. It now sets nothing on such an item and says in the task's result that the
  server now matches the series to another show.
- **Connections — Set Episode Order in Media Servers also leaves a series matched to another show
  before the last sync.** A Plex server that cannot read the show a person matched the series to keeps
  the IDs of the show before, so a sync stored the other show and the dialog planned the order on it.
  The sync now keeps the show it last read until Plex reads the new one, the task sets nothing, and its
  reasons name the connection by its own name.
- **Tasks — A media server is read again one minute after Set Episode Order, as promised.** When a set
  added a read while a run of Finish Media Server Reads waited in the queue, the read waited for that
  run, up to about 10 minutes. The waiting run now starts when the new read falls due.
- **Connections — A media manager sync releases titles only on a complete answer.** The one title of a
  Sonarr, Radarr, or Lidarr connection that holds one title is now released when the manager no longer
  lists it, and an answer that failed in part releases no title. A sync that keeps every title logs
  one warning instead of two.
- **UI — A media server that shows a series by its file names alone is Not known, never All correct.**
  When Plex, Jellyfin, or Emby holds no episode ID for any episode of a series, Tabularr cannot tell
  which episode it shows for each file, yet its cell on the Episode Matching page said All correct. The
  cell now counts those files as not known.

- **Processing — A subtitle that waits is read again when a Tabularr task cuts its video.** When a
  task such as Fix Audio Sync Delay, Split Multi-Episode Files, or Join Video Parts rewrites a video, a
  subtitle of that video that still waits on the New Subtitles page now has its alerts read again
  against the new video, as it already does when the video is replaced from outside Tabularr. Before,
  it kept the alerts it had shown for the video before the cut.
- **UI — An Auto or Fit Content column widens when a live update changes a row.** With
  *Auto-expand Columns* on, a row that a live update replaces, such as a file that gained subtitle
  tracks, now widens its columns as a page of rows that arrives does, an *Auto* column up to its
  maximum, where before *Subtitle Format* kept its width and cut the file's new formats.

- **UI — Set Episode Order never calls a file right when the server will show another episode.** Where
  a file's own name names its episode and Sonarr numbers another, as in a series whose files carry the
  Blu-ray order's numbers, the window named Sonarr's episode under *File Holds* and counted both
  episodes as right, so a change said *Stays right* for files that it showed as other episodes. It now
  reads what a file holds the way the Episode Matching cards do, so it counts the same files wrong
  that a card counts after the change. A provider's ID no longer proves a file right when the episode
  name the server shows is that of another episode of the series. When no watch marks move, the window
  says that each file keeps its own watch marks, rather than that no file becomes a different episode.
- **UI — An Episode Matching card follows a media server that shows the new order a minute late.**
  When a server shows a series in its new episode order only after Set Episode Order has finished,
  Tabularr reads the series again 1, 5, and 15 minutes after the change, and an open Episode Matching
  page now draws that series' card again after each of those reads. Before, the card kept the count from
  before the server caught up, such as 12 wrong, until the page was reloaded.
- **UI — Set Episode Order no longer warns about episodes Jellyfin or Emby shows right.** An episode
  that Jellyfin holds with only an IMDb ID, or that Emby holds with no ID, now counts as the episode
  the order lists when its ID, its title, or its air date agrees, so the warning 15 minutes after the
  change names only files the server shows otherwise, and the dialog's *Shows Now* says the same.
- **UI — A media server's cell on an Episode Matching card says All correct only when it is.** The
  cell said *All correct* where the server showed files as no episode or Tabularr could not tell
  which episode it showed. It now counts them, as *N wrong*, *N missing*, or *N not known*, and the
  server's panel under the table reads the same count, so it never says *Done* or *In use* beside
  them, and repeats no count the table shows.
- **UI — Write .plexmatch Files says plainly why it wrote no file.** Where each line would take a
  number that another file has, the card's tooltip and the task's row say "No .plexmatch file was
  written, because each line would give a file an episode number that another file already has."
- **Tasks — A queued run says when it starts in the app's time format.** The card of a queued run,
  such as Finish Media Server Reads, said "Starts 2026-12-11 21:01:26", and now says "Starts at 9:01
  PM", as its log line does.
- **UI — A media server's cell on an Episode Matching card says what Set Episode Order read.** After
  Set Episode Order in Media Servers read a series, the cell of the order the server shows it in
  said *Not read yet* until the next sync. It now counts from that read, as *All correct*, *N wrong*,
  or *N missing*, for Plex, Jellyfin, and Emby alike.
- **UI — Set Episode Order keeps a line for each series in its stored log.** The log of a run
  named only its totals, and its warnings named a series by its server's GUID instead of its title.
- **UI — Order Now names the order a media server shows.** It could show a key such as
  `tmdbAiring` instead of the order's name.
- **UI — The message after Set in Plex names both Matches areas.** It names the page of Media
  Server Matching where the series is listed, the same way it names the page of Episode Matching.
- **UI — The CSV files of Media Server Matching and Episode Matching are written the same way.** The
  Media Server CSV has a Group column and writes its dates in one format, the Compare CSV writes its
  Aired dates as days, and the file names of both areas are made the same way.
- **Tasks — Finish Media Server Reads makes one task history row for each run.** It made a row
  every minute while media servers had not shown a series in its new order yet, and now waits in one
  run for the next read.
- **Processing — A waiting subtitle whose video changes is read again.** A New Subtitles row that
  still waited kept the alerts of the old video, so the Alerts filter could list it under Audio
  Sync. The row is now listed again and checked against the new video, as a checked row is.
- **Docs — The guide to episode names says where a media server's wrong episodes are listed, and that
  Plex still lists TVDB's orders.** Names and episode numbers in each app said that *Episode
  Matching* lists the series a media server shows wrong, which *Media Server Matching* lists, and
  that Plex offers only TMDB's orders. Plex also still lists TVDB's orders, which get no new data
  from TVDB in Plex.
- **Processing — A check against the audio kept from before an update meets the rule on parts that cross.**
  A check kept from before Sync to Audio refused answers whose parts cross could still offer such an
  answer. The update checks every kept answer that moves the lines in several parts again, from the
  audio Tabularr already read where it kept it, and the New Subtitles row waits for that check. It
  forgets a kept answer whose video or subtitle file changed since, instead of checking it again,
  makes all its changes or none, and the checks it leaves waiting finish in one run.
- **UI — Sync to Audio writes a refused answer's times as unchanged.** The New Start and New End of
  an answer that moves no line were in the color of a change.
- **UI — A Delete and Blacklist that Bazarr refuses says Bazarr's answer in plain words.** The toast
  wrote Bazarr's address and "HTTP 500", broken in the middle of a word, and now says, for example,
  that Bazarr cannot find the subtitle file or is not allowed to change it. The log keeps the full
  answer.
- **UI — Set Order no longer moves the Episode Matching page.** After Set in Plex, Jellyfin, or
  Emby, the page jumped to the card's first button when the dialog closed, because the button that
  opened it is turned off while the order is set. The page now stays where it was.
- **Connections — Undo writes back the .plexmatch hints that Set in Plex emptied.** Setting a
  series to another order in Plex empties the .plexmatch file Tabularr wrote for it, because its
  hints number the files in the old order. Undo now writes the hints back when it returns the
  series to their order, and has Plex scan the folder, so the files they fixed show as the right
  episode again.
- **UI — A card drawn again above the screen no longer moves the card you are reading.** When a
  task ends or Set Episode Order finishes, a card above the screen that comes back taller or shorter
  leaves the cards on the screen where they stood, and a card you click keeps its place while it
  opens, with no jump a moment later.
- **UI — A card of Media Server: No Match says when its series moved.** After Set in Plex, Jellyfin,
  or Emby, a card whose series now belongs in the other half says so, and one the media servers no
  longer show wrong says that it leaves the page when the page is loaded again. Hide for This Series
  keeps the card on its page, and a decision under Title Matching in another tab no longer takes
  the card away.
- **UI — The counts of Episode Matching and Media Server Matching follow every change.** The counts
  in the heading and in the switch between the halves of No Match change with the Matches menu after
  a Set Order, a sync, or a Hide in another tab.
- **UI — The icon of an app under a season table opens the series in that app.** When the order an
  app uses for a series has no row in the table, the app's icon under the table is a link to the
  series there, as the icons in the Used By column are.
- **Processing — Restyle Punctuation and Capitals adds no bracket where a brace stands in for
  one.** A cue such as "- {Heyman] Speed." no longer gains a "[" at its start, and "{sighs) I
  can't" no longer gains a "(", when Repair Text Errors is off, because the brace typed in the
  bracket's place already pairs it, and Repair Text Errors is what turns that brace into the bracket.
- **UI — New Subtitles keeps a subtitle's language whole in a narrow window.** When the window is
  narrower than 960 pixels and a subtitle file is named differently from its video, the row now cuts
  the file name and writes its language in full, where it wrote the whole file name and cut English
  to "En...". The file name's tooltip still gives it whole. The file name also stands on the
  language's line, where it sat a few pixels lower.
- **Processing — A line Keep Every Line places shows with at most one other line.** A line of a
  scene the video lacks now starts when the line before it ends in the synced subtitle. Before, a
  line kept after a line that runs past the next part's start began with that next part, so three
  lines showed at once.
- **UI — Sync to Audio shows each line's own new times when parts cross.** A subtitle whose parts
  cross is written with its lines in the order they start, and the step showed the times of
  another line on every row after the crossing. Each row now shows the times its line gets.
- **UI — Delete and Blacklist on New Subtitles answers at once when Bazarr is slow.** The page
  waited for Bazarr before it drew the waiting row, so for as long as Bazarr took to answer, the
  page showed nothing and the button could be pressed again. The row now says at once that it
  waits for Bazarr, whatever Bazarr does.
- **UI — A Fix row whose styling changed shows what changed.** When Restyle Punctuation and
  Capitals or another fix removes a bold, underline, strikethrough, or font tag, such as the red
  color of "Red means stop.", the row shows both sides with their tags, so the two sides no longer
  read the same while the row says it was rewritten.
- **UI — Move to Trash on New Subtitles takes the trashed rows off the page at once.** After
  the Delete dialog sends a selection or a row's subtitle to the trash, the rows leave the list
  in their place, the selection clears, and the list is drawn again when the run ends, so a
  file the run could not move comes back. Before, the rows stayed on the page, still selected.
- **UI — Fix in Edit Subtitles shows text between angle brackets that a player shows.** Its Before
  and After removed every span between `<` and `>`, so "Is 5 < 6 and 7 > 3 true?" showed as "Is 5 3
  true?". They now hide only the styling tags a player hides, such as `<i>` and `<font>`, and the
  `{...}` blocks of ASS.
- **Processing — Fix keeps every word when it repairs a brace or a tag.** Repair Text Errors closed a
  stray `{` with a `}` at the end of the cue, which hid every word after it, so a line such as
  "{Heyman] Speed." showed only its dash. A brace that opens no ASS tag now becomes the bracket that
  closes it, as in "[Heyman] Speed.", or is removed with its words kept, an ASS tag left open is
  closed right after its codes, and a repair no longer leaves a line that holds only a dialogue dash.
- **Processing — Restyle Punctuation and Capitals keeps a line that repeats.** A cue such as "No!"
  three times on three lines kept only one of them.
- **UI — The Flags button of Label stands on the line of the other controls.** It sat a little above
  the Language box, the Role buttons, and the File name box.
- **Processing — A line taken out in Sync to Audio stays out while Keep Every Line is on.** The
  step showed the line taken out, but Retime Subtitle Files and Retime Embedded Subtitles wrote it
  into the subtitle anyway. Both tasks now leave out every line a person took out, as the step
  shows.
- **Processing — Sync to Audio writes the kept lines in the order they start.** With Keep Every
  Line on, a run of kept lines between two parts could be written after lines that start later,
  so a player showed them out of order. A synced subtitle now lists every line by the time it
  starts.
- **UI — The video in Sync to Audio plays the audio track the check listened to.** It started on
  the track in the subtitle's language, such as a dub, while the check had listened to another
  track. The player now starts on the track the check listened to, a part's Check button and a
  click on the strip move it there, and a track a person picks in the player stays.
- **UI — The strip of Sync to Audio draws speech only for the audio track the check listened
  to.** Its Speech row showed the speech of whichever track Tabularr read last for the video,
  which could be another track than the one the check compared. The row is now left out when
  Tabularr holds the speech of no track or of another track.
- **UI — Delete and Blacklist keeps the buttons of the New Subtitles page in line.** When a row
  that gained Delete and Blacklist was drawn again on its own, its Review button moved out of line
  with the Review buttons of the other rows. The page now keeps room for the button on every row.
- **UI — Metadata Matches keeps its place after an action draws cards again.** After Set Episode
  Order, Set in a media server, Hide, Confirm, or a live update, the card acted on stands where it
  stood on the screen, and when it left the list, the card that took its place stands there. The
  page scrolled to the top before.
- **UI — The Tracks Preset Builder's Result shows what Apply writes for a language cleared by
  hand in Edit Tracks.** Apply keeps the track's own language, and the Result showed the language
  the preset gives the track instead.
- **UI — The Tracks Preset Builder's Result shows the hand edits of a file the preset skips.**
  A hand edit in Edit Tracks brings such a file back into the run, and the Result numbered its
  tracks as the file holds them and said that nothing in the file changes.
- **UI — The Tracks Preset Builder opens from Edit Tracks when many files hold a hand edit.** A
  track order moved by hand on a few hundred files kept the builder from opening.
- **Tasks — Find Tracks Longer Than Video skips a file in which no compared track has a
  duration.** It said that every track ends within the tolerance of the video, which is true of
  no track, and now skips the file as "No track to compare has a duration", with the tracks it
  could not check named.
- **UI — A library path chosen with Add Anyway whose save is refused for another reason says
  that reason beside Save.** The line beside Save stayed empty, and the line under the Path field
  offered Add Anyway again.
- **UI — Closing a dialog whose row is gone puts the focus on the next row.** When a row's
  Delete or Remove opened a confirm and the row was gone by the time it closed, the focus went to
  the first row of the list.
- **UI — A media server that shows a series in an Episode Matching card's order says In use,
  even while it shows some files as the wrong episode.** Its panel said Check in Plex, Check in
  Jellyfin, or Check in Emby with a note to refresh the series in the server. It now says In use
  and that the server shows the series in this order, the panel of a TVDB order Plex uses still
  says that Plex has gotten no new data from TVDB since December 3, 2026, and the server's cell in
  the season table still counts the files it shows wrong.
- **UI — The result of a task the page waited on shows in the corner, not beside the last button
  pressed.** Set Episode Order's result, a restore from the trash, the history, or the watch
  history, emptying the trash, and a moved library path or title folder showed their result beside
  whatever was pressed last, such as over the season table of an Episode Matching card.
- **UI — The .plexmatch Files panel says Not possible on every Episode Matching card whose order
  Plex does not show the series in.** A card whose order has every file at its own episode number,
  such as TMDB Aired of Last Resort while Plex shows TVDB Aired, said Not needed. It now says "Plex
  does not show this series in this order.", as the card of an order with files at other numbers
  already did.
- **UI — The websites write the version as the release is named, such as 0.1.0-beta.** The home
  page, the download page, and the changelog pages wrote "0.1.0 beta", while the preset website
  wrote "0.1.0-beta".
- **UI — Edit Tracks names every regional language and writes its tag the same way everywhere.**
  The language picker, a track's Language field, and the Select bar name each regional tag, such
  as en-US English (United States) and es-MX Spanish (Mexico), as they named es-419 and pt-BR. A
  tag Tabularr has no name for is written as tags are, such as en-AU, where the Select bar wrote
  en-au.
- **Library — The refusals for a Media Type, a media_type in config.json, and a title folder
  exception name their path as Show Paths As says.** With Client Paths, the refusal for a Media
  Type its connection does not hold, for an invalid media_type in config.json, and for each kind
  of invalid title folder exception named the path as the server holds it.
- **Docs — CHANGELOG.md holds each entry once and whole.** A copy of the entry about the green
  check of a subtitle whose check found nothing sure stopped after two lines, and the check of
  CHANGELOG.md refuses an entry that stops partway through a sentence.
- **UI — Edit Tracks shows every Info chip whole in windows from about 1140 to 1400 pixels
  wide.** A list narrower than 1313 pixels puts each track on two lines, as it already did in a
  1024 pixel window, so the chips of a 4K Dolby Vision video no longer read "4… 2… 1… D…".
- **Library — The Add Library Path dialog names every path as Show Paths As says.** With Client
  Paths, the line under the Path field and the Folder layout line named the typed path and the
  folder above a missing path as the server holds them, while the message under them named them as
  your computer does.
- **Library — The messages about a library path listed twice, a media server bound to a path, and
  a path that overlaps a work folder name their paths as Show Paths As says.** With Client Paths
  they named them as the server holds them.
- **UI — Only the card of the TVDB order Plex shows says what Plex gets from TVDB.** On an
  Episode Matching card opened on another order, such as TMDB Aired, the Plex panel no longer says
  that Plex has gotten no new data from TVDB, because that is about the order Plex shows the series
  in, whose own card still says it.
- **UI — The tooltip of a media server's count of wrong files ends with a full stop.** Pointing
  at the count in the In Plex, In Jellyfin, or In Emby column, or at a server's line in a card's
  note, shows a sentence that ends like every other tooltip.

- **Processing — Sync to Audio refuses one shift where most lines belong elsewhere.** When no
  part of a subtitle was sure enough to take and Sync to Audio fell back on one shift for the whole
  file, it now refuses that shift when the parts it found put most of the lines somewhere else, or
  when a stretch it is sure of has a place of its own, as in a subtitle with ad breaks or steps of a
  second or two. The subtitle then stays as it was instead of having every line moved wrongly.
- **Processing — The Sync to Audio summary counts every line it writes.** With Keep Every Line on,
  the sentence above the parts counts the lines a sync writes, the kept ones included, and says how
  many of them have no place in the video. It counts again when a line is taken out.
- **UI — The Keep and Take Out tooltips end with a full stop.** In Sync to Audio, the tooltips of a
  kept line's buttons end like the step's other tooltips.
- **UI — An Auto Tagging rule's sentence joins its file groups with or.** The rule's preview says
  "any of its @video or @disc files", and lists three or more with commas and "or".
- **Tasks — A system task that ends with errors offers Run Again.** A row of a task that works on
  something other than files, such as Fetch Other Orders, which works on series, now offers Run Again
  on the Task Dashboard instead of "Retry failed files".
- **UI — Every Episode Matching panel is about the order you clicked.** Where Plex, Jellyfin, or
  Emby shows the series in the clicked order with files as the wrong episode, its panel offered
  Set in Plex, Set in Jellyfin, or Set in Emby for another order that has every file at its own
  episode number, and the .plexmatch Files panel said to set that other order in Plex first. The
  server's panel now says Check in Plex, Check in Jellyfin, or Check in Emby with what to do
  there, and the .plexmatch Files panel offers Write .plexmatch Files for the clicked order. A
  server being set to another order now says it is being set to another order, without its name,
  and the warning before Set in Plex says it empties the .plexmatch file Tabularr wrote for the
  series.
- **UI — A date and its time stay on one line.** The time a connection became unavailable, in a
  New Subtitles tooltip, on the Status page, and in a task's message, no longer breaks between the
  date and the time or inside the date.
- **UI — Take Out sits inside its row.** In Sync to Audio, the Take Out button of a kept line
  stays at the end of the line's row instead of adding a line under its text.
- **UI — The marked line follows the video after a click on the strip.** In Sync to Audio, a click
  on the strip plays the video from that point, and the marked line now keeps moving with the video
  instead of staying on the line that was clicked.
- **Tasks — Waiting for an audio reading adds no Task Dashboard row each time.** A check of a track
  inside a video that waits for the video's tracks to be extracted now waits within its own run, as
  Read New Subtitles does, instead of starting a new Read Audio for Subtitle Checks run, each a
  Completed row, every time it looks again.
- **Processing — A timing change Tabularr makes adds no subtitle to New Subtitles.** A sync, a
  retime, a saved timing change, or Ask Bazarr to Sync on a subtitle the New Subtitles page never
  listed, such as one that was there before the page was turned on, no longer adds it to the page.
- **Processing — Sync to Audio writes the parts that cross.** When the parts of a subtitle in parts
  put a few lines at a join before the line before them, Sync to Audio, Retime Subtitle Files, and
  Retime Embedded Subtitles refused with "the parts would put the lines out of order." Now a few
  lines at the join move to the part they belong with, and lines that still cross keep their times,
  written in the order they start in an SRT or WebVTT file. On the subtitle sync corpus no answer is
  refused this way any more, where 166 were, 88 of them right.
- **UI — Auto and Fit Content columns fit every row you scroll to.** With Auto-expand Columns on,
  Flat View and Folder View fitted their Auto and Fit Content columns to the first 200 rows alone,
  so a column such as Subtitle Format stayed as narrow as those rows needed and cut values such as
  VobSub | ASS | VobSub further down. They now widen to each block of rows that loads, to the
  values a folder row shows, and to text a font draws wider once it has loaded, and a window
  narrower than 1,600 pixels no longer shrinks an Auto column below the rows it was fitted to.
- **UI — The Tracks Preset Builder's Result shows your edits in Edit Tracks.** A track you kept or
  removed by hand, and a language, title, or flag you set by hand, show in the Result as Apply to
  These Tracks and Apply Edits leave them, and the track's tooltip says it was your edit, where
  the Result showed the preset alone.
- **UI — Edit Tracks says when your edit keeps a preset from changing a track.** A notice above
  the file's tracks names each track your edit holds back and what the preset would do to it, and
  Let the Preset Change It drops those edits as one step Undo takes back.
- **Library — Libraries save again after a path moved back into a library that had removed it.**
  When Move to Library on the Libraries page moved a path into a library that had held the path
  before and removed it, the library kept both records of the path, and every later save of the
  libraries, such as adding a library, failed with "The database reported an error." A save now
  keeps the path's current record and never revives the old one, the same when the two spell the
  path in different letter cases.
- **Library — Move to Library keeps one record of a path in the library it moves to.** A path moved
  into a library that had removed it before keeps the record it brings, with its first scan and its
  media servers, and the library's old record of the path is folded into it, so the library never
  holds the path twice.
- **Library — Updating folds the old record of a path that a library holds twice.** The update
  folds each old record of a path into the current record of that path in the same library, so a
  library that a move left with both saves again. The current record keeps its first scan, its
  media servers, and every file under it, and it takes the old record's first scan when it had none
  and Tabularr still holds files under the path, so the library does not wait for Start First Scan.
- **Library — The update that folds a path a library holds twice counts one folded record as
  one.** Its line in the log said "Folded 1 retired library path rows" where it folded one.
- **Library — A library save that fails says which library and path it could not save.** The
  dialog names the library, and the path when one path failed, says when the reason is that the
  database already holds that path, and says that nothing was saved, where it said only that the
  database reported an error. The log line names them too, and the database's own reason stays in
  the log.
- **Library — Messages about a library path spell it as the Libraries page does.** On Windows, a
  failed library save, Move to Library's notice, the Add Library Path dialog's note that another
  path already covers the folder, the message that a path overlaps another, and the message that a
  library's folder is missing show the path with backslashes, such as S:\Media\Shows, where they
  showed it with forward slashes. Move to Library's notice now reads Moved the path "S:\Media\4K"
  to the library "Films".
- **UI — The Tracks Preset Builder's Result shows a track order you dragged in Edit Tracks.** The
  Result lists the tracks in the order Apply to These Tracks and Apply Edits write them, and the
  track's tooltip says your edit moved it, or kept it in its place where the preset's Order would
  move it, where the Result showed the preset's order alone.
- **UI — The Tracks Preset Builder and Edit Tracks show a preset's whole name.** The Preset field
  of both grows to the name beside the Modified mark, the Tracks Preset Builder's header moves the
  Name and Description fields to a second line when the name needs the room, the chip of an
  applied preset in Edit Tracks wraps its name, and a long name in the list of presets wraps
  beside its badge, where each of them cut the name short.
- **UI — The Tracks Preset Builder's Name field shows a preset's whole name.** The field grows to
  the name it holds wherever the header has room, and the Description field beside it takes what
  is left, where the Name field kept a fixed width and cut a long name short.
- **UI — Edit Tracks shows the whole name of a track's language.** The Language column fits a
  regional code beside its name, such as pt-BR Portuguese (Brazil) and es-419 Spanish (Latin
  America), where it cut the name short. The column takes its room from the Title column, so a long
  title scrolls inside its field sooner, and the Info column keeps the room that a 4K Dolby Vision
  video's facts need in a full window 1440 pixels wide.
- **Library — With Show Paths As set to Client Paths, messages about a library path name it as
  your computer does.** A failed library save, the message that a library's folder is missing,
  with the folder above it, and the message that two library paths overlap name each path as the
  Libraries page shows it, such as Z:\Shows, where they showed the path as the server holds it.
- **UI — The Media Tracks column preset tells its two Language columns apart.** While the audio
  and the subtitle language columns both show, their headers read A:Language and S:Language, as
  the format columns beside them read A:Format and S:Format, where both read Language. A header
  you named yourself keeps your name.
- **UI — The Plex panel of an Episode Matching card no longer says a series left the server when
  only its connection cannot be used.** With the connection turned off or missing its address or
  token, the panel says what the last read found, such as "Plex shows all 60 files as the right
  episode.", where it went on to say "That series is no longer on the media server."
- **UI — The Events page counts one new event as one.** Its button reads "1 New Event" where it
  read "1 New Events".
- **UI — New Subtitles says once that a subtitle manager could not do a request.** When Delete
  and Blacklist or Ask Bazarr to Sync on one subtitle fails, such as when Bazarr does not answer,
  the toast says why and the line above the list goes away, where the line said the toast's
  sentence again in red.
- **UI — An Events row says each fact once and leaves the request to the log file.** A row about a
  connection that did not answer reads "Lab Jellyfin did not answer at 192.168.1.142:8096; nothing
  is accepting connections there." where it said that Lab Jellyfin did not answer, then said it
  again with the address, and then showed the request's method, its address, and the transfer
  library's own words. The log file keeps all of it.
- **Tasks — Lock and Unlock Titles and Summaries in Media Servers say one outcome in one
  wording.** The first series or movie the run could not finish is an Events row that names it,
  where the row said "The series or movie could not be finished." without saying which. The run's
  message says what the run did about a server that did not answer in the words its counts use, as
  "Lab Jellyfin did not answer, so the run locked nothing more on it.", and the counts say "not
  locked" or "not unlocked" on the Task Dashboard, on the command line, and on the Events page,
  where they said "left unchanged" beside a message that said every series was left as it was.
- **Tasks — Rename from MediaInfo's dry run says only what is true for a file that keeps its
  name.** It reads "The file keeps its name, with WEBDL-720p in it, and Lab Sonarr keeps
  WEBDL-1080p, because Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection.",
  followed by where to turn the setting on, where it spoke of a new name the file was not given.
- **UI — An Auto Tagging rule's conditions read as a sentence.** The rule editor, the rule's
  Preview dialog, and Preview Matches say the conditions as a person says them, such as "it has a
  video track whose Width is 3840 or more and whose Format is not PNG, V_MJPEG, or JPEG" and "it has
  no subtitle track in English that is not forced", for every track choice and every comparison,
  where they showed the builder's words and symbols.
- **UI — The Column picker in a rule's conditions shows the whole column name.** A long name wraps
  onto a second line in the picker at the dialog's width, where the picker cut it in the middle, and
  the Track box beside it shows No Track whole in a narrow window, where it cut the words short.
- **Tasks — A step that left part of its work undone is marked as a step with errors.** When Save
  Watch History could not read one account of a server, the server's step shows the mark of a step
  with errors and "done with errors" in the Task Monitor, where it showed a green check and
  "done". An account the server deleted while the run read it is said to be gone, as "The server
  no longer has this account.", where the run said the server answered with an error of its own.
- **Connections — A message about a permission names the connection and the page.** A task or a
  dialog that needs a permission turned on reads "Open Lab Sonarr on the Connections page of
  Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.", where it said
  "Turn it on under Sonarr Permissions in Settings → Connections".
- **Connections — A file task asks Sonarr, Radarr, or Lidarr again once it answers.** A task such
  as Rename from MediaInfo that met a media manager that did not answer stopped asking it for the
  rest of the run. It now asks again once the connection monitor has seen the manager answer, and
  its closing message names only the titles the manager was not told about.
- **Diagnostics — The idle release's debug line says what its figure counts.** It reads "Idle
  release: 4 of 4 worker(s) released their caches, the allocator trim freed 0 B before the restart,
  and 4 worker(s) restart to give the rest back to the system", where "released 0 B" read as
  nothing given back.
- **Deploy — A silent Windows install from an SSH session or a remote management tool finds its
  account.** The Desktop shape runs for the person signed in at the computer's screen, or for the
  account running Setup as Windows names it, so an install from such a session no longer stops
  with "WORKGROUP\lab is not an account" and needs no /LOGONUSER.
- **Processing — Sync to Audio no longer takes out a line that runs over a join.** When two parts
  of a subtitle moved a second or so apart, a long line at the end of the first part that ran past
  the start of the second was taken out as a line of a scene the video lacks, though it was in its
  right place. It now moves with its part.
- **UI — The alerts of New Subtitles line up.** The chips and buttons in the Alerts column and in
  the New Subtitles strip of Edit Subtitles are one height and line up when the column wraps, and
  pointing at an alert no longer draws a second border around it. An alert that opens something
  takes the hover of a button, and the focus ring shows only from the keyboard.
- **Tasks — Read Audio for Subtitle Checks no longer floods the Task Dashboard.** A run that left a
  check waiting, such as one whose subtitle track still had to be extracted, was followed at once by
  runs that found nothing to do, each a Completed row. The next run now waits a minute from then,
  longer each time the same checks stay waiting, and a run that found nothing to do adds no row to
  the Events page.
- **Connections — A request held for an unavailable Bazarr says so.** Delete and Blacklist on a
  subtitle while Bazarr is unavailable says the request was not sent, because Bazarr has been
  unavailable since the time the monitor first held it, and to check it on the Connections page and
  try again once it is available.
- **UI — An Auto Tagging rule's preview gives no reason for unknown titles when none is unknown.**
  A title with a file MediaInfo has not read matches a rule once another of its files does, and the
  preview said "0 unknown" beside "MediaInfo has not read every file of the title yet".
- **UI — Send to Connections lists a starter rule's new tag.** After Start From picks a starter
  whose tag does not exist yet, such as 4K, the New Auto Tagging Rule dialog lists that tag with
  each Sonarr, Radarr, and Lidarr connection and says what each box does, and Save Rule makes the
  tag and then sends it where you checked. It said "Choose output tags to send them to a
  connection."
- **Tasks — A message about connections left out says what happened before their times.** A run
  that left out connections the connection monitor holds unavailable says what it did about them
  first, as "Lab Radarr and Lab Sonarr were left out, so nothing was read from them, because they
  have been unavailable, Lab Radarr since …", so the two lines the Task Dashboard shows end with the
  consequence rather than with the times.
- **Tasks — Lock Titles and Summaries in Media Servers counts series and movies, and says what
  happened to those it left.** Its closing line reads "4 of 961 series and movies failed and 957
  were not locked" where it counted files that "were blocked", and a series on a server the
  run asks nothing more, because it did not answer earlier or the connection monitor holds it
  unavailable, is left as it was with the reason "Lab Jellyfin was not asked" rather than counted as
  a failure. Unlock Titles and Summaries in Media Servers counts the same way, and Ask Connections to
  Rescan says "not rescanned" where it said "blocked". A run that completes says it the same way, as
  "Completed: of 18 files, 14 were checked and 4 were not rescanned.", and so does a run started
  from the command line, which said "blocked", and the run's row on the Events page, which said "0
  files were checked; no changes were needed".
- **Tasks — A step that failed says failed, never nothing to do.** Save Watch History's row for a
  server that did not answer or was left out said "nothing to do" beside "The watch history was not
  saved". A step whose work was not done says "failed" with a red mark, in Save Watch History,
  Prune History and Logs, Clean Up Tabularr Data, Optimize Databases, and Install External Tools.
- **Tasks — A system task that completed with errors has no bar the color of success.** Save Watch
  History, Get Latest from Jellyfin, and the other system tasks drew a full success bar on the Task
  Dashboard when they completed with errors, as when their server did not answer and nothing was
  done. The bar, and the Progress bar of the task's dialog, take the color of Completed with errors.
- **Tasks — A library scan whose connection stopped answering partway no longer says nothing was
  read from it.** Another lane, or an earlier step of the scan, may have read from it, so the line
  says a later scan of the same folders reads what this scan could not. Get Latest from Jellyfin,
  Get Latest from Media Managers, Scan & Update, and the other runs that do more than a plain scan
  say that what they could not read stays as it was, because a later plain scan refreshes nothing.
- **Tasks — Show Custom Format Score and Find Upgradable Format Score write one warning for each
  connection.** When Sonarr or Radarr leaves titles unread, the run writes one row on the Events
  page for each connection, which says how many titles and why, such as "The custom format scores of
  12 titles could not be read, because Lab Radarr has been unavailable since 2026-12-10 20:03:36.",
  in place of a row about "this title" with " | cause: " in it.
- **UI — The Events page shows each warning and error as whole sentences.** A warning the log writes
  on two lines, or with its cause after it, no longer runs together, as in "the release group of this
  file Lab Radarr gave no answer.", and never shows "| cause:". The log files keep their lines as
  they were.
- **Processing — Rename from MediaInfo says which quality a file name keeps and which one Sonarr or
  Radarr holds.** While Allow Changing File Qualities is off, the line under a file whose quality
  stays names the connection by the name you gave it and says to open it on the Connections page of
  Settings. When Sonarr or Radarr holds another quality than the one in the file name, the reason
  reads "The name keeps its own quality, not the one Lab Sonarr holds", and the line names the
  quality the connection holds and says its quality can change to the one in the name.
- **UI — A dialog about one title keeps one header whether its pictures load or not.** Set Episode
  Order, Edit Title, Metadata Choices, Compare Episodes, and Delete, Move, Copy, and Rename of one
  title always draw the poster's frame in their header, so a poster that does not load leaves its
  glyph in the frame rather than shrinking the header a few seconds after the dialog opens, and a
  title with no poster gets the same header.
- **Settings — The On This Page list follows the scroll into the next section.** On the settings
  pages, the list on the right marks the section the reader has scrolled into as soon as the one
  above it has scrolled away, the last sections and those Show Advanced shows included, rather than
  keeping a section that is no longer on the screen.
- **Diagnostics — A web worker that restarts after the idle memory release writes no "Tabularr started"
  row.** The Events page said Tabularr started after every idle period, because each restarted
  worker recorded the start again. One row is written for each start of Tabularr.
- **Tasks — A script task whose #[ReadsConnections] mark cannot be read is refused when it loads.**
  The runner read the mark when the run ended, after the script had changed its files, so the run
  failed at its end.

- **Connections — A library scan and Get Latest name each connection they could not read.** Library
  Scan, Scan & Update, and Get Latest from Media Managers, TheTVDB, TMDB, or a media server open
  their message with one sentence that names each Sonarr, Radarr, Lidarr, provider, or media
  server that did not answer, or that the connection monitor holds unavailable, by its own name and
  with why, and the run ends Completed with errors. A connection that did not answer is asked
  nothing more in the same scan, and what the scan fills in is unchanged. Get Recent Changes from
  Managers and Servers no longer asks a media manager it left out for the titles owed a read.
- **Tasks — Set Episode Order in Media Servers and Lock Titles and Summaries in Media Servers name
  the server and why.** The Set Episode Order dialog and both tasks name the connection, such as
  "Lab Jellyfin did not answer at 192.168.1.20:8096", and ask a server the connection monitor
  holds unavailable nothing, where the dialog said only "Jellyfin did not answer." The lock task
  no longer writes an Events row for each series a held server left as it was.
- **Tasks — A run over files asks a media manager that did not answer nothing more.** The 17 file
  tasks that tell Sonarr, Radarr, or Lidarr about the files they changed, Ask Media Managers to
  Rescan, Find Untracked Episode Files, Find Upgradable Format Score, Show Custom Format Score,
  Add Release Group Tags, Add Streaming Service Tags, Update Media Manager File Languages, and
  Title Folder Report stop asking a media manager once it did not answer, leave out one the
  connection monitor holds unavailable, and name it once, with why, at the start of their message.
  The two format score tasks name the connection on each title that could not be read and write
  one warning in Events for each connection, where they wrote "The media manager" for every title.
- **Connections — The media manager webhook setup, the cover read, the Plex metadata provider
  setup, and the scan's root folder read write one line in Events for a failed request.** The line
  names the connection, the request, and why, where they wrote the HTTP client's notice or nothing.
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name the connection on
  each row.** A row says, for example, "The watch history was not saved, because Lab Jellyfin did
  not answer." rather than "Not saved: The server did not answer", an account that could
  not be read on a server that answered is named in the same sentence as the servers with why, and
  the Events row names the connection rather than its type.
- **Tasks — Rename from MediaInfo's dry run names the connection that keeps a file's quality.** The
  heading of a file whose quality stays reads "The name keeps the quality Lab Sonarr holds" rather
  than naming Sonarr or Radarr together.

- **UI — A subtitle whose check against the audio found nothing sure loses the green check.** A
  row whose check came back No sync found, Too few lines, Only a dub, or Audio not read showed
  the green check, which says nothing asks for a look, though the check confirmed nothing.
- **Processing — A check against the audio you ask for is never dropped.** Opening Sync to Audio
  on a video whose read was still waiting from an ask Tabularr made by itself dropped that read the
  first time, and an answer for another audio track asked in the same second could be kept for
  the wrong one.
- **Processing — A video replaced while its audio is read keeps no speech profile.** The read now
  checks the file again when FFmpeg ends, and the next library scan reads the new file first.
- **Performance — The read of the audio never runs FFmpeg above Tabularr itself.** On Linux, a Tabularr
  that ran at a niceness above 10 or at the idle disk priority had FFmpeg raised to 10 and to
  best-effort, and on Windows a Tabularr at idle priority started FFmpeg at below normal.
- **Processing — A part's speed change also changes how long each VobSub picture shows.** Syncing a
  VobSub subtitle in parts changed when each picture showed but not how long, so a picture of a
  stretched part left the screen too early.
- **UI — The line after Delete and Blacklist or Ask Bazarr to Sync says what happened.** It said
  "Bazarr is asked to delete and blacklist 1 subtitle" even when the request failed or was left out
  because the connection monitor held the connection, and it named the type rather than the
  connection. It now names the connection while Tabularr asks, and says how the requests ended
  once they have, also when the list was drawn again while it waited.
- **Processing — Sync Subtitles from Bazarr to the Audio syncs the subtitle Bazarr just wrote.**
  The sync it started deferred that file as recently modified, and nothing ran it again.
- **UI — Spoken Lines in Sync to Audio says over the whole video when the cues run past its end.**
  It said a share above 100% for a subtitle of a longer cut of the video.
- **UI — An Audio Sync alert stands beside the timing alerts, and May be forced says the few lines
  once.** The Audio Sync alert comes after the timing alerts and before Lines missing, as the Alerts
  filter lists them, and a subtitle that may be forced shows no second alert that it has too few
  lines, from the timing comparison or from a check against the audio.
- **UI — The toast of a subtitle manager that did not answer says only what a person reads.** It
  ended with the request Tabularr sent, such as "GET http://…: Failed to connect", which stays in
  the warning on the Events page.
- **Processing — Delete and Blacklist sees that Bazarr deleted a subtitle on a network mount.** It
  asked the mount whether the file was still there, which can answer from its cache with the file
  Bazarr had just deleted, so New Subtitles said Bazarr blacklisted the subtitle but did not delete
  its file, and the row said Not blacklisted. Tabularr now opens the file to ask.
- **UI — The line of a row that waits for Bazarr names the connection and ends with the line above
  the list.** It said "Waiting for Bazarr to delete and blacklist this subtitle", and it kept
  waiting after the line above the list said the request had ended.
- **UI — A full subtitle beside one that may be forced is not compared with it.** The timing
  comparison took a subtitle that may be forced as the reference for the full subtitle beside it,
  so the full subtitle showed Too few lines beside the green check. Such a subtitle now counts only
  when the full subtitle lines up with it.
- **UI — A row that waits for its subtitle manager's history keeps its check against the audio.**
  Its alert and the green check went missing until the history arrived.
- **UI — Each part's Best Place in Sync to Audio says what it is compared with.** It read "3.6 times
  as good as the next", and now reads "3.6 times as good as the next best place".
- **UI — The Video switch and The Video Shows in Sync to Audio always show the chosen item.** After
  a change of the audio track or the speeds, the check answered in place with neither switch
  showing a choice for a moment.
- **UI — Going back to Changes to and from 25 fps in Sync to Audio checks those speeds.** After a
  check of No Change Only, the step showed that answer under the 25 fps choice.
- **Processing — The subtitle sync to the audio keeps an episode's opening where it is.** The first
  minute of an episode could line up by chance with a later stretch of dense dialogue where the
  rest of the subtitle already was, so the sync moved the opening lines there and took out the
  lines between.

- **UI — Set Episode Order names a file Jellyfin or Emby shows as no episode by its file name's number.**
  The File column, the CSV, and the list of files that wait read S01E09 where they read S00E00.
- **UI — Set Episode Order counts a file two Plex libraries hold once.** Its summary said 8 stay right
  and 20 become right for a series of 14 files in two libraries over one folder, and libraries that
  hold files of their own now say which library each count covers.
- **UI — A segmented control changes its chosen item at once.** The fade between the two colors
  showed a filter of Set Episode Order for a moment as dark text on teal.
- **UI — Custom Color stands apart from the swatches above it in every title tag dialog.** The New
  Group dialog put the button right under the swatches of Same in Every Theme.
- **UI — The Icon library tab leaves no blank cells.** A cell shows once its icon has loaded, and an
  icon that cannot be fetched has no cell.
- **UI — Set Episode Order says which episode list a Jellyfin or Emby order lacks, and what to do.**
  It names the order of TMDB or TVDB that Tabularr has no list of and asks to turn that provider on
  when it is off, or to choose another order, or says that TMDB has more than one order of that kind.
- **UI — Metadata Matches names the provider to turn on.** The links under Compare Providers and Title
  Matching read "Turn on TMDB and TVDB" and "Turn on TMDB" on the Connections page of Settings.
- **UI — The Filter Preset Builder's column box ends a shortened source in an ellipsis in Firefox.**
  Firefox no longer clips a source such as File to a few letters that run into the column's name.
- **UI — The Edit submenu's Title in Sonarr row reads as one phrase.** The connection's name no
  longer stands apart from the words around it with a wide gap on each side.
- **UI — An Episode Matching card names only the media servers its season table and Compare
  Episodes show.** A server that matched the series to another work, or holds its episodes under no
  series row of its own, is no longer counted in the card's note as showing files as the wrong
  episode while it has no column and no Set button.
- **Tasks — Staged Files names a subtitle that goes to the trash once.** The sentence after a
  split's parts no longer names a subtitle the Needs a look line already names.
- **UI — The Filters button keeps Temporary Filters, Task Results, and Work Folder in title case.**
  The button drawn again after a live update read them in sentence case, where the page draws
  them in title case.
- **UI — The Icon library keeps the icons it found when a synonym search fails.** A synonym search
  that fails no longer empties the results, and the line above them names the typed word without
  its collection prefix.
- **UI — A tag dropped on the group it is already in is named as the tag.** The message reads "The
  tag was already in" the group, or counts the tags dropped, where it counted the selected tags.
- **UI — A chip's value edited in place keeps editing on a click in its text.** In the Filter
  Preset Builder, the Style Preset Builder, and Temporary Filters, a click inside the value being
  edited places the cursor and a drag selects text. Only a click outside it, Enter, or Escape ends
  the editing.
- **UI — A task chip's card says when what the task did could not be read.** The card stayed open
  and empty when its request failed.
- **UI — The Delete dialog reads its files again after a live update.** A scan or task that adds or
  removes files under an open Delete dialog updates its counts and folder coverage a second after
  the changes stop, and the dialog keeps its mode, checks, open lists, scroll, and focus.
- **UI — Closing a dialog opened from a row's menu gives the focus back to the row.** A right-click
  left the focus on the page's main area, so after Delete or another dialog closed, the arrow keys
  no longer moved through the table.
- **Docs — Shorten Long Paths for Windows says folder name and file name.** Its option text and
  manual page said a bare name.
- **Connections — Release Info shows the new file ID and quality right after a rename.** Once
  Sonarr or Radarr has rescanned a title whose file a task renamed, moved, or changed, Tabularr
  reads that title again, so Release Info no longer shows the old file until Get Latest from Media
  Managers runs.
- **Settings — An idle web worker gives its memory back to the system.** When Tabularr has gone the
  time set in Idle Timeout without a page or an action, each web worker now restarts, where it only
  cleared its caches and kept most of the memory: on Linux, four workers that had grown by 78 MB
  gave back 10 MB, and four that grew by 73 MB now give back 56 MB in the Debian package and 57 MB
  in the Docker image, and on Windows four that grew by 75 MB give back 76 MB. A page that loads
  during the restart is answered, and nothing a page needs is lost. Idle Memory Release, Idle
  Timeout, Web Workers, the manual, and the More web workers guide say so.
- **Connections — A connection a firewall drops is said to have run out of time.** Settings →
  Connections, Events, and a task's message said the server "accepted the connection and sent
  nothing back" when the connection was never made, which sent a person looking at a stuck service
  rather than at the network between the two.
- **Connections — A connection that does not answer is named by its own name.** Test Connection
  and the connection monitor's reason say, for example, "Sonarr 4K did not answer at
  192.168.1.20:8989" rather than naming only the type.
- **Connections — One failed request to a media server writes one line in Events.** Artwork, cast
  photos, Plex's metadata and account requests, and Plex's clock write the sentence, the request,
  and the transfer's own words in one line, where a failure wrote two.
- **Tasks — Ask the Subtitle Manager says a held subtitle manager was left out for every
  request to it.** A subtitle manager that failed and then was held is named once, and two
  connections refused for different credentials each get their own sentence.
- **UI — Follow Video stays off in the review of a subtitle when you move to the next
  track of the same video.** It turned on again when the next column took the video's player.

- **UI — The Episode Matching orders table keeps every row the same height.** Each row of the
  orders table is at least 28 pixels, and the Closest tag stands on the same line as the order's
  title in every row. The head of the Set Episode Order list now covers the rows scrolled under it.
- **UI — The Filters menu's first option reads No Preset every time.** The Media Table page draws
  it as No Preset, but the menu drawn again after the page loads, and after each change of filter
  preset, read "No preset", so the option changed case. It now keeps the page's name.

- **Deploy — Restart in Tabularr's menu applies the web server's settings on Linux, on a Mac, and in
  a container.** A restart from the menu under the power button started the server again with the
  web server's settings of its last start, so a change to Web Workers, PHP Threads, the port,
  Reachable From, the memory limit, the time limit, or worker mode waited for a restart of the
  service or the container. Every restart now writes them from `config.json` before the server
  starts, as it already did on Windows. A container's first start keeps what its start script
  wrote.

- **Library — Delete, Move, and Copy open at once under Also Show.** With a filter preset that shows
  whole folders or whole titles, opening Delete for one file took about 5 seconds on a large
  library, because the dialog asked the filters three times which of its files they show, and each
  question read every file the filter matches in the library. Delete now asks once about every file
  it lists, Move and Copy ask once, and the question reads only the folders and titles of the
  selection, so each dialog opens in a few hundredths of a second.
- **UI — The Delete dialog opens with the focus on the dialog.** The focus went to the button that
  trashes the files, so Enter or Space trashed them at once. The dialog itself now takes the focus,
  as a dialog with no text box does, and Tab goes on to its first control.
- **UI — A date and time in a filter shows a space and no seconds.** A date picked or typed in the
  Filter Preset Builder's date and time field was written as `2025-01-05T09:07:00` under a
  placeholder of `YYYY-MM-DD HH:MM`. The field and the value it adds now read `2025-01-05 09:07`.
- **UI — The Styles, Columns, and Libraries boxes of the media toolbar have names.** A screen reader
  read only the preset each box showed. Each box is now named for what it chooses, as the Filters box
  was.
- **UI — The Filter Preset Builder's Also Show box wraps under the description at a narrow
  window.** At 1024 pixels the Description box ran under the Also Show label. A gallery card's long
  preset name now wraps rather than ends in an ellipsis.
- **UI — The 4K filters find every picture the Resolution column calls 4K.** 4K Video, 4K Without
  HEVC or AV1, and Mono or Stereo Only on 4K asked for a width of at least 3840 pixels, so a 3600 by
  2160 picture that the Resolution column shows as 4K was left out. They now ask for the resolution
  itself. Yes and No Marks and Yes and No Dots show no on Proper and Repack in gray rather than red,
  because a release that is neither is no fault. A preset saved from one of these templates and never
  changed takes the fix when Tabularr updates.
- **MediaInfo — A video whose only track is Motion JPEG has a resolution.** Every video track in a
  still image format such as JPEG or PNG was read as a cover image, so a file whose only video is
  Motion JPEG, such as an old camera clip, showed no resolution and Rename from MediaInfo failed it.
  Such a track is now a cover image only when it is an attached picture, holds one frame, or sits
  beside a track in a video format such as HEVC or a track with more frames, so a poster beside the
  video stays a cover image even when MediaInfo gives neither track a frame count.
- **MediaInfo — A frame size too large to add gives the highest resolution.** A video track with a
  side of billions of pixels stopped the resolution with an error, and a Sonarr or Radarr quality
  whose name carries no resolution, such as Raw-HD, was read as SDTV. The first now gives the highest
  resolution and the second keeps its own name.
- **Connections — A dry run of Rename from MediaInfo says when the quality stays.** With Allow
  Changing File Qualities on, a dry run promised to set a quality that Sonarr or Radarr has no
  quality of that name for, and the real run then left the quality as it was. The dry run now says
  that the quality stays and why, as it does when the permission is off or the qualities cannot be
  read.
- **Connections — Prune History and Logs no longer fails when Sonarr or Radarr is down.** A media
  manager that did not answer while the run refreshed the filename layouts ended the whole run as
  Failed with "Filename layouts." as its only reason, though every pruning step had run. The run
  now ends Completed with errors, names the managers that did not answer and why, and says what it
  pruned. A step of its own that fails still fails the run, and the message says why.
- **Connections — A failed request to a connection writes one row on the Events page.** A request
  to Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, Bazarr, Tdarr, Unmanic, or FileFlows that did not
  answer wrote two rows, one from the transfer and one from the client, in two wordings. It now
  writes one, which says why in the same sentence as the Test button, followed by the request's
  method, its address, and the transfer library's own words.
- **Connections — Fetch Other Orders no longer says that every series holds its orders while TMDB
  and TVDB are down.** A run whose requests to TMDB and TVDB all went unanswered ended Completed
  with "Every series holds the episode orders its metadata providers offer, so nothing was
  fetched." It now names the providers that did not answer and why, and ends Completed with errors.
  A small library whose few requests went unanswered names them too.
- **Connections — The connection monitor on Windows says that nothing is accepting connections at
  a closed port.** Windows takes about two seconds to refuse a connection to a port nothing listens
  on, which was as long as the monitor's quick check waited, so the Connections settings page said
  the request ran out of time. The check now waits three seconds to connect, which a connection
  that answers never needs.

- **MediaInfo — Every frame size has a resolution, and one rule names it everywhere.** Several rules
  turned a width and height into a resolution, and they disagreed: Rename from MediaInfo failed
  square-pixel DVD encodes such as 720 by 540 and 704 by 528, and wide frames such as 800 by 450,
  with "Could not read the video resolution", which left 2,583 files of a large library without
  an answer. One rule now names the resolution in the Resolution column, its filters and styles,
  track titles, the track editor, the statistics, and Rename from MediaInfo. It takes the label
  nearest the picture's lines, judged by both sides, so a cropped 1920 by 804 film is 1080p, a 720
  by 540 DVD encode is 480p, or 576p at the 25 frames a second of a PAL source, and 960 by 540 is
  the new 540p. Rename from MediaInfo now fails a file over its resolution only when MediaInfo gives
  the video no width or height, and says so.
- **MediaInfo — A cover image is never read as the video.** A file that holds a cover picture as a
  video track, such as a 3840 by 2160 PNG beside a 1080p episode, was marked by 4K Highlight and
  Height Colors as if the picture were the video. The Video section's columns, filters, and styles
  now read the main video stream and leave cover images out, as the Resolution column does.
- **Library — A quality in a renamed name follows Sonarr's and Radarr's own rule.** Rename from
  MediaInfo wrote Tabularr's resolution into a quality such as [HDTV-720p], so an HDTV episode of
  576 lines became [HDTV-576p], a quality Sonarr does not have. The quality now becomes the one
  Sonarr gives that source at the file's size for a series, and the one Radarr gives for a movie,
  so that episode becomes [SDTV] and a WEB-DL under 720 lines [WEBDL-480p].
- **Library — Numbered repacks are read as repacks.** The release name reader missed REPACK2,
  Repack3, RERIP, and the like, so the Repack Releases filter found 1 file in a library where 37
  are repacks. It now reads a repack or a rerip with or without one digit after it, the forms
  Sonarr and Radarr read. Re-read Release Facts brings existing files up to date. A numbered
  PROPER2 stays no proper, because Sonarr and Radarr do not read it as one either.
- **UI — A folder in the folder picker shows a bar when a folder inside it is checked.** A folder
  row whose own box was clear showed nothing when a folder deeper inside it was checked, though a
  library row showed a bar, so on Library Paths a library path with two checked shows inside it
  looked unchecked. Its box now shows the bar on Libraries, on Library Paths, and inside a library
  or a folder.
- **UI — A checked folder in the folder picker covers the folders inside it.** Checking a folder
  kept the checks made inside it before, so with every library path checked the line under the list
  said "All 4 libraries and 2 other folders are selected." Checking a folder now clears the checks
  inside it, the folders inside it show as checked with a box that cannot be cleared on its own,
  and the line under the list and the run name each chosen folder once.
- **Connections — Get Recent Changes from Managers and Servers no longer reads a Jellyfin or Emby title
  twice after a flood.** A walk of a library now notes which version of each item it read, so the next
  run passes over a change the walk already read and reads only a title the server saved again after
  the walk passed it. On a lab library flooded with 1,100 saved episodes, the next run named 39 and 26
  titles where it named 149 before.
- **UI — A menu or a calendar stops following its field once both have left the page.** Closing a
  dialog while one of its menus or its calendar was open left the page following a field that was no
  longer there, on every frame, until the page was reloaded.

- **UI — The date popover in the filter builder stays beside its value.** The popover with the date
  field and the Now, Today, and Add buttons stayed where it opened when a row above the value grew,
  and covered the value. It now moves with the value, and closes when the value scrolls out of the
  rows.
- **UI — Older Video Codecs no longer counts VP9.** VP9 came out with HEVC, so the filter template
  finds MPEG-4 Visual, which DivX and Xvid use, MPEG Video, and VC-1 alone, and its description names
  each one. A filter preset saved from it and never changed takes the fix when Tabularr updates.

- **UI — A checked folder the filters show part of no longer stands for the files they hide.** A
  folder row in the Media Table counted as checked whole even while a filter, a search, or a
  task's results hid some of its files, so an action on the selection reached files the table did
  not show. Checking such a folder, checking each file of it the table shows, or checking every
  row now checks the files the table shows and gives the folder row a bar in its box, and Delete,
  Move to Folder, Copy to Folder, Run Task, and the other actions on the selection take those
  files.
- **UI — The Delete dialog's Files mode never trashes a file the filters hide.** Files is exactly
  the checked files the table shows, and the dialog opens on Files whenever the selection holds
  files, and on Folders only when the selection is whole folders.
- **UI — Compare Episodes and Set Episode Order keep up with every Set in a media server.** Compare
  Episodes follows the end of every run, not only the first, and keeps the Undo of Set in Tabularr.
  A run marks only its own server's cells on a series' Episode Matching card. A server that does
  not answer is named once, by its connection's name, rather than once for each series. Set Episode
  Order opened from Compare Episodes closes back to Compare Episodes with the focus on the button
  that opened it. While a server is being set to one order, every order of the series shows it
  busy, so a second Set cannot race the first.
- **UI — The tooltip of an icon in a combo box shows above the box's open list.** Pointing at an
  app's icon at the right end of Compare Episodes' order box showed its tooltip behind the list.
- **UI — Wrong Episodes names the episode a file is matched to under On Disk.** A special held at
  the number of another episode showed that other episode's name in the On Disk column.
- **UI — Episode Matching counts series under a card that names a server's wrong files.** The pager
  below such a card said "1–1 of 1 file" where it means one series.
- **UI — Set Episode Order names an episode by its number when the new order lists it without a
  name.** The Will Show column, and the same column of its CSV export, was blank for such an
  episode, even on a row whose result says it becomes right.
- **UI — A closed combo box is as wide as its longest choice, and its text never runs under the
  arrow.** A box such as Set Episode Order's Closest Order of Each Series was as narrow as the
  choice it showed, so a longer choice was cut with an ellipsis while the row had room. Every box
  that sizes itself to its choices now takes the width of the longest one, and its text stops
  before the arrow by the same gap the field keeps at its left edge. A box in a column that cannot
  grow cuts its text before that gap.
- **UI — A menu or calendar stays against its field when the page moves the field.** A list or a
  calendar that was open while the page moved its field without a scroll or a resize, such as a
  row above it growing, stayed where it was and covered the page. It now follows its field.
- **UI — The column picker of the builders shrinks to the columns a search finds.** Searching in
  the column picker of the Filter, Column, and Style Preset Builders kept the picker at its full
  height, so a picker opened above a low row showed its results at the top and an empty area down
  to the field. It now shrinks to its results and stays against its field, above or below it.
- **UI — A Review of a selection on New Subtitles selects every subtitle it opened.** Review in the
  bar opened Edit Subtitles with only the first subtitle selected, so Fix or Clean acted on one of
  them. Every subtitle New Subtitles names is now selected, and none of their videos' other
  subtitles, such as an embedded track or an older subtitle file, so a step acts on all of them at
  once. A row's own Review selects that row's subtitle alone. Checked and Ignore in the strip still
  move the preview on to the next subtitle that waits, and they no longer change what is selected.
  The steps the bar highlights for an alert now answer the alerts of every selected subtitle.
- **Processing — Repair Text Errors keeps a closing bracket that a stray opening bracket stood
  before.** Fix turned `[tense orchestral music[]` into `[tense orchestral music`, taking the
  stray bracket for a pair around nothing. The stray opening bracket now goes and the closing one
  stays, giving `[tense orchestral music]`, and the same holds for a parenthesis. No text rule of
  Fix leaves a bracket or a parenthesis open that the subtitle closed, so a doubled parenthesis that
  closes two, as in `(sighs (quietly))`, and a smiley inside one, as in `(laughs :)`, stay, and a
  closing note and the next song's opening note, as in `♪ First ♪ ♪ Second ♪`, stay two notes.
- **UI — Movie Browser and TV Episode Browser show each file's resolution under Resolution.** The
  two column templates labeled the Width column Resolution, so a 4K film cropped to 3840 by 1600
  showed 3840 there. They now show the Video section's Resolution column, such as 4K or 1080p, and a
  column preset saved from either one and never changed since takes the fix when Tabularr updates.
- **UI — Five filter templates find what their names say.** Large Audio Tracks compares 200 MB, as
  its description says, where it compared 200 MiB. Mono or Stereo Only on 4K and Low Bitrate 1080p
  read the width or the resolution on the same video track as their other rules, so a cover image
  stored as a video track no longer counts as 4K or 1080p video. DTS-HD Audio finds DTS-HD High
  Resolution Audio as well as DTS-HD Master Audio, Lossless Audio finds every audio track MediaInfo
  calls lossless, DTS-HD Master Audio, PCM, and ALAC among them, and Sidecar Subtitles finds SUP
  files. A filter preset saved from one of them and never changed since takes the fix when
  Tabularr updates.
- **UI — Every column template shows its whole headers, in title case.** Nineteen column templates
  wrote their headers in sentence case, with some words cut, such as "Season avg size", and
  sixteen gave a column too narrow for its header, so the table cut it to an ellipsis. The headers
  are now in title case and written out, such as Season Average Size, and each column is wide
  enough for its header. A column preset saved from one of them and never changed since takes the
  new headers and widths when Tabularr updates.
- **Connections — The In Jellyfin and In Emby strip of Set Episode Order counts the series' own
  episodes.** Where Jellyfin or Emby matched several folders to one show, the strip counted every
  episode of that show on the server rather than the episodes the dialog read for the series.
  It now counts the episodes the dialog read.
- **UI — Set Episode Order keeps the focus on its Media Server list after a pick.** Choosing
  another media server draws the dialog again for that server, and the focus now returns to the
  Media Server list rather than to the dialog itself.
- **UI — The Details tables of Title Matching keep their headings at the height of the text.**
  Opening Details on a Title Matching card showed the TMDB and TVDB marks in the table's heading
  row two pixels taller than the text, so that row stood taller than the others. The marks now
  fit in the line.
- **Connections — Every series holds every episode order TMDB and TVDB offer.**
  Tabularr fetched a series' other orders, such as TVDB's DVD and Absolute, only when its files did
  not fit the Aired order, so a series such as Cowboy Bebop (1998) had no row for TVDB Absolute on
  its Episode Matching card while Plex showed it in that order. A scan now fetches every order of
  each series it finds and of each series a media server shows in an order Tabularr does not hold,
  asking only for what Tabularr does not hold, and fetches a series' orders again only on a day
  TMDB or TVDB lists the series as changed. The Aired order of a series whose files fit it is not
  stored a second time, because its episodes are stored already. A card offers Fetch Other Orders
  until its series' orders are fetched, and its note says why an order failed in every view.

- **UI — Compare Episodes offers Set in Tabularr on the other provider's order.**
  For a series Tabularr numbers by TMDB, Compare Episodes on TVDB's Aired order said Tabularr
  numbered the series by it already and turned Set in Tabularr off, and the same for TMDB's order
  of a series Tabularr numbers by TVDB. It now says so only for the order Tabularr numbers the
  series by.

- **Connections — Every series Jellyfin or Emby matched to the same show keeps its server data.**
  When the server matched two or more series folders to one show, it listed only one of them to
  Tabularr, so the others had episodes from the server but no series, and their Episode Matching
  card did not name the server under Used By. Set Episode Order in Jellyfin also listed the
  episodes of every such folder for each of them. Tabularr now reads each of those series by
  itself and keeps only its own episodes, so each folder shows the server's data, the card names
  the server, and the dialog lists only the series' own files.

- **Connections — Set Episode Order offers to fetch a series' other orders where it cannot list them.**
  On Jellyfin and Emby, for a series whose other orders Tabularr had not fetched, the dialog could
  not tell where the series' files go. The dialog now says so and offers Fetch Other Orders, the
  same fetch as on the series' card, which runs only when you press it, and then draws the series
  again in place.

- **Connections — Set Episode Order on Jellyfin and Emby lists Aired for a series whose files all fit it.**
  Such a series has no stored order of its provider, so the dialog said that Tabularr cannot tell
  which episodes the server shows in Aired, and Set could not be reviewed, which was the common case
  on these servers. The dialog now lists Aired from the provider's episodes Tabularr already holds,
  with no request to the provider, marks the files the server shows wrong, and lets Set be reviewed.

- **UI — Set Episode Order's Media Server menu is as wide as the longest server name.**
  The menu ran across the whole dialog, though it holds only the name of a server. A field that
  fits its value now keeps its own width wherever it stands.

- **UI — An Episode Matching card says when a media server shows only specials as the wrong episode.**
  Tabularr counts no special in an episode order, so no order puts one right, and a server whose only
  wrong files were specials got no line on the card. The card now says how many specials the
  server shows as the wrong episode and that Fix Match in Plex, or Identify in Jellyfin and Emby,
  matches them again, and it offers no Set Episode Order for them.

- **UI — A Hide or an Unhide on Metadata Matches reads the page once.**
  After a Hide, a Hide All, or an Unhide, the view's heading fetched the same page the list had
  just fetched to draw itself again, so every such action read the page twice. The list's redraw
  now carries the heading and its count, and a change made in another tab still draws the heading
  again.

- **UI — Set Episode Order names Jellyfin or Emby in its waiting lines and its step two.**
  The dialog for a Jellyfin or Emby server said "Reading the series from Plex…", "Checking Plex
  for changes", "Not read from Plex yet", and "Plex sets these series to the new order". Each of
  these sentences now names the media server the dialog is for.

- **Connections — Write .plexmatch Files writes the hints of a series that goes on and fits only TheTVDB's order.**
  Plex has gotten no new data from TheTVDB since December 3, 2026, but the task still counted a TVDB
  order Plex listed as one that fits, so it skipped such a series and said to set that order in
  Plex, where the series' next episodes would not arrive. A TVDB order now counts only for a series
  that ended, so the task writes the hints of a series that goes on, says why when it skips one
  that ended, and the .plexmatch panel of an Episode Matching card offers them.

- **Tasks — Find Tracks Longer Than Video skips a file with no track of the kind it compares.** With
  Tracks to Compare at Audio or Subtitles, a file with no such track read "Every subtitle track
  ends within 10.0 s of the video", which is true of no track. It is skipped now as "The file has
  no subtitle track" or "The file has no audio track".
- **Library — A file whose title two episodes share takes the one beside its neighbors.** Jersey
  Shore: Family Vacation's S09E05 "Back to School" names TheTVDB's and TMDB's S08E01 and S08E23,
  and stayed without a match while the file before it took S08E22. It now takes S08E23, and a
  title whose neighbors point to none of its episodes still waits for you in Compare Episodes.
- **UI — A long file name in the Task Monitor ends before the Files button.** A name a rename
  changed near its start, such as one whose special character was replaced, lost its beginning
  and ran under the Files button at 1024 pixels. It now starts at its beginning and ends in an
  ellipsis before the button, as every other long name does.
- **Tasks — A run that waits in the queue shows every stage it has not finished as waiting.** A
  run that went back to the queue to wait for a file in use kept the Stages list of its last look,
  such as "Process files: running 1/30", while its header and footer said Queued. Each stage it
  had not finished reads waiting now, and a finished stage stays done, for every task.
- **Connections — A Sonarr or Radarr report of a file missing while it is on disk joins the rescan
  that already waits for its title.** The rescan it queued started a run of its own, which ended at
  once saying "Task run 12 already waits for the title". The report now adds the title to the
  run that waits, as a library scan's request does.
- **UI — Retry Deferred Files on a Task Dashboard row is drawn with the retry icon.** It was drawn
  with the pause icon, and it now has the icon the Task Monitor's Retry Deferred button has.
- **UI — A folder picker says when the share that holds every library path does not answer.** The
  top of a folder picker said "No library paths are configured." or "No accessible root paths.",
  which sent a person to Settings for a path that was already there. It now says that the drive
  or share that holds the path did not answer, and names the path, as a folder inside it does.

- **Docs — The manual and the guides say what Tabularr does in eleven places where they did not.**
  Scan and Update says a media server is read again 1, 5, and 15 minutes after a scan, and then
  through Get Recent Changes from Managers and Servers. Dry Runs names the *Blocked* tab. The notes
  on a title's language or original title say that Rename Title Folders to Match Media Manager
  names a folder as Sonarr or Radarr does, so the choice renames files, not folders. Filename
  Tokens and Rename from MediaInfo name every token and option that waits for Detailed MediaInfo,
  Move Files shows an example the dialog allows, Embed Subtitles counts the three files of its
  example, Names and Episode Numbers in Each App says that Set Episode Order in Media Servers sets
  the order in Jellyfin and Emby too, and Triggers says when a Bazarr call waits. The topic docs
  for developers have the same kind of fixes, among them the cast rules of Jellyfin and Emby, the
  data folder on a Mac, and the tag sync of every media server.
- **UI — Saving or deleting a library keeps the Libraries page as it was.** The list of
  libraries changes only the library that changed, so a library you opened stays open and the
  focus stays where it was, which a finished Change Media Location keeps as well.
- **UI — The focus stays near the place of a control a dialog took away.** When a dialog's action
  removes the control that opened it, as Delete Group, Delete Library, and moving a path to
  another library do, the focus moves to the next item of its list, else the previous one, else
  the list itself, rather than to the top of the page.
- **UI — The top search box shows Scan This Path for a library path.** Typing a path inside a
  library now shows the suggestions, so Scan This Path appears and scans that folder.
- **UI — The Events history no longer refreshes into the save status of the Events settings.**
  The history draws again in its own place after an action, as do the other lists that sit inside
  a settings form.
- **Connections — Set Episode Order in Media Servers empties the .plexmatch hints Tabularr wrote for another order.**
  Plex keeps the episode a hint gave a file after the series' order changes, so the hints of one
  order showed files as the wrong episode in the next one. The task now empties the .plexmatch
  file Tabularr wrote for the series and asks Plex to scan its folder, and the Plex panel of an
  Episode Matching card says so before *Set in Plex…*. A .plexmatch file Tabularr did not write is
  never touched.

- **Connections — Closest Order of Each Series counts the orders of the provider each server reads the series from.**
  A Jellyfin or Emby series that its server reads from TVDB was offered a TMDB order, or none,
  because only TMDB's orders were counted. *Set Episode Order in Media Servers* now offers the
  TVDB order that fits such a series best, keeps TMDB's for a series read from TMDB, and when no
  order of that provider is counted yet, it says which provider and which media server. On
  Jellyfin and Emby the New Order menu now shows Aired where it showed Library Default, which those
  servers do not have, and the dialog for several series names its server on *Read Again* and in its
  tooltips rather than Plex.

- **UI — Metadata Matches keeps every other row as it was after a Hide, a Hide All, or an Unhide.**
  The rows below move up into the place of the row that left, while each other title and card
  keeps its open Details and the order it was opened on, and the focus moves to the same button
  of the next row, or of the row before when none follows, so one row after another can be
  hidden from the keyboard.

- **Connections — A title is managed by Sonarr, Radarr, or Lidarr only while that manager holds it.**
  Once Sonarr answers that it no longer lists a series, Tabularr forgets Sonarr's hold on it, so an
  Episode Matching card offers Rename Files to Episode Order and the task renames the series,
  whether or not its folder sits under one of Sonarr's root folders. A manager that did not answer
  changes nothing.
- **UI — The .plexmatch Files panel on an Episode Matching card offers hints for the files Plex shows
  as the wrong episode.** Where every file has its episode number in the order Plex shows and Plex
  still shows some of them wrong, the panel offers Write Files with hints for exactly those files,
  and it says Not needed only while Plex shows every file right. Where Plex lists another order that
  has every file at its number, the panel names that order first, with its Set in Plex.
- **UI — The panels on an Episode Matching card give no advice from counts an order does not have.**
  An order whose files are not counted yet says so in each panel, and Tabularr's panel offers Fetch
  Other Orders, which counts them. A series with only specials on disk says that no order counts
  them, and no panel says "all 0 files" or advises a Set, a rename, or a correction.
- **UI — The Files on Disk panel waits for Tabularr before it offers a rename.** While Tabularr
  fetches the episodes of the order you set, the panel says Not yet, and that Rename Files is
  offered once Tabularr has them, rather than to set the order in Tabularr first.
- **UI — Rename Files to Episode Order names the media servers it would leave showing fewer files
  right.** Before its button, the Files on Disk panel names each server that shows the series in
  another order and would show fewer files as the right episode after the rename.
- **UI — Plex's panel on an Episode Matching card offers Refresh in Plex.** Where Plex has not
  listed TMDB's orders for the series yet, the panel asks Plex to refresh the series itself, and
  says what to do in Plex only where Tabularr cannot ask.
- **Tasks — Ask Connections to Rescan says what holds a title back, and no longer counts its free
  files as in use.** While Tdarr or a copy wrote into a series folder, each run counted every file
  of the title as deferred and in use for no reason it named. The run now skips the title once,
  with a sentence such as "The Voice (2011) waits for S26E07, which is still being copied into its
  folder, and for 23 files Tdarr has staged to replace. Tabularr asks Sonarr to rescan it once they
  are done.", which names each file that holds the title, why, and the program when Tabularr knows
  it, and names a folder only when no file in it is in use. Only the files in use are deferred,
  each with its own cause.
- **Tasks — A title Ask Connections to Rescan waits for is one run on the Tasks page.** Each copied
  file made a scan queue another run, and each run found the title still held and queued one more,
  so the Tasks page filled with orange Nothing done rows. The run now waits as the same run: its
  row goes back to Queued, says what the title waits for and when the run looks again, and shows
  the run's result once the files settle. A scan that asks for the same title meanwhile joins that
  run, the 12-hour limit still sends the rescan, and the row offers no Retry deferred files button,
  because the run looks again by itself. A run of the task whose files were all in use, such as a
  dry run during a copy, is no longer an orange Nothing done row, and its result ends with the
  sentence that says what holds the title.
- **Tasks — A rescan held past the 12-hour limit waits as one run while the media manager does
  not take it.** When Sonarr or Radarr did not answer, the run ended with errors and queued a new
  run for the same title, so a media manager that stayed down added a row to the Tasks page every
  30 minutes. The run now goes back to Queued as itself, its row first says which media manager did
  not answer, and it sends the rescan once the media manager answers again.
- **Library — A file's own episode title decides which episode it holds.** Where a file's name
  names one of the provider's episodes, by the same name or one very like it, such as "The End"
  for "The End?", Tabularr matches the file to that episode, even when Sonarr, Plex, Jellyfin, or
  Emby put it on the episode at its number. Baywatch (1989) was under Episode: No Match because its
  files follow the DVD order: the file named "Panic at Malibu Pier" is now the special it names,
  and "In Deep" through "The End" are season 1's first 21 episodes, on TVDB and TMDB alike. The
  episode's name, date, and plot in Tabularr then come from the provider rather than from a media
  server that shows the episode at the file's number. A title that names another episode by chance,
  such as "Pilot Program" beside an episode named "Pilot", still leaves the file on its own number,
  and so does a title that is Sonarr's name for the episode at that number, such as Food Wars' "The
  New Totsuki Elite Ten", which TMDB names otherwise. "AP vs. Disastro II" is the second of its name,
  not "AP vs Disastro".
- **Library — A file whose title names an episode elsewhere is matched to it.** A file whose title
  names an episode in another season, a special, or a season numbered by year is matched to that
  episode where its own number names none, as in Pokémon, Horizon, and Jersey Shore: Family
  Vacation, and two files that hold the two halves of one episode are both matched to it, as
  Survivor's season 33 finale is, even with no "(1)" and "(2)" in their names. A title such as
  "Episode 5" names nothing.
- **Library — Episode Matching follows the new matches after the update, with nothing to start.**
  Each series is matched again by the daily Prune History and Logs task, or sooner by the next
  library scan, so every series' orders count its files again and it moves to the group those
  counts give. An order's sentence in Compare Episodes, and Tabularr's panel on a series' card,
  say how many files are at another number and how many of those are specials. A media server
  that shows a file as the episode at its number while the file's title names another is counted
  as showing it wrong, and so is one that shows a second copy of an episode, which waits for
  review, as another episode, as Jellyfin shows 42 of Pokémon's Season 21 copies.
- **Connections — Look for New Orders names the media server it asked to refresh, and the series
  each problem is about.** A run on a Jellyfin or Emby connection said it asked Plex to refresh the
  series and pointed to Read Again from Plex, and a problem such as "Jellyfin matched this series to
  nothing" named no series. The closing sentence now names the connection's server, each problem
  starts with its series' name, and the task's option is called Media Server Connection.
- **Library — A library scan no longer waits for a share already marked as not answering.** When
  Tabularr has already found that a library's share does not answer, a scan of a folder there goes
  on without it at once, says so in the scan's progress, and treats nothing indexed there as
  deleted. Once the share answers again, Tabularr scans each folder it passed over while the share
  was silent.
- **Library — Norwegian Bokmål is spelled with its å everywhere.** A title's original language, or a
  language Sonarr or Radarr lists for a file, stored as "Norwegian Bokmal" is rewritten to
  "Norwegian Bokmål" when you update, so a filter offers the language once and New Subtitles names it the way
  the rest of Tabularr does. The Original Language Audio style template lists it once.
- **UI — Save Tags for a title removed while its dialog was open says the title is gone.** Saving
  the tags of a title that a purge removed from the library while the Tags dialog was open now
  says "This title is no longer in the library." and keeps the dialog open, where it said the tags
  were saved, closed the dialog, and saved nothing.
- **UI — A primary button's keyboard focus is as easy to see as any other button's.** A primary,
  warning, or danger button reached with the keyboard now shows an outline that stands clear of
  its fill, in light and dark, where the ring blended into the button's own color.
- **UI — A folder picker that cannot list a folder keeps its crumbs above the error.** The path
  you were in stays at the top of the picker with the reason below it, so you can step back to a
  folder above, where the error replaced the whole picker. A folder on a share that stops
  answering while the picker lists it now says that the drive or share did not answer, where it
  said the folder had no subfolders.
- **UI — Creating or revoking an API token no longer reloads the Security page.** The list of
  tokens is drawn again in place, the new token's card scrolls into view, and after a revoke the
  focus moves to the next token's Revoke button.
- **UI — A finished Change Media Location no longer reloads the Libraries page.** The list of
  libraries is drawn again with the new paths, and the rest of the page stays where it was.
- **UI — Deleting a title tag group no longer leaves the Title Tags page.** The dialog closes, the
  group leaves the list, and the pane shows the ungrouped tags, where the group's tags went.
- **UI — Scan This Path no longer takes you to the media table.** The scan starts and a notice
  beside the search box says which folder Tabularr is scanning, with an Open in Media Table button
  for when you want to see it there.
- **UI — Allowing or dismissing a refused host name no longer redraws the Security page.** The
  host name leaves the notice, Allowed Host Names shows the added name while keeping any edit you
  made to it, and the focus moves to the next host name's button.

- **UI — A media server's panel on an Episode Matching card is no longer Done while the server shows
  files as the wrong episode.** Where the server shows the series in the card's order but shows
  some of its files wrong, the panel points to another order the server lists that has every file
  at its episode number, with that order's Set in Plex, Set in Jellyfin, or Set in Emby, and where
  the server lists no such order, it says Check in Plex, Check in Jellyfin, or Check in Emby and
  what to do there.
- **UI — An Episode Matching card of a series Plex holds keeps its In Plex column when the card
  lists only TheTVDB's orders.**
- **UI — The tip that says to click an order's name stands once before the first card of the
  page.**
- **Connections — Get Recent Changes reads each Plex section once when it finishes a read in
  parts.** A part no longer asks again the sections before the one the last part stopped in.
- **Library — Choosing the episode order a series' episodes are stored in already takes effect.**
  When you chose an order in Metadata Choices, or with Set in Tabularr under Episode Matching, and
  the series' episodes were already stored in that order, for example TMDB Aired, Tabularr asked
  the provider nothing, which is right, but it also kept numbering the series as before, and the
  spinner in the Used By column never cleared. Tabularr now numbers the series by the order you
  chose as soon as the fetch it starts has finished, still without asking the provider again.
- **Tasks — Staged Files keeps what you are looking at when a run stages another file.** Every
  file a run staged redrew the whole Staged Files page, so an open Outputs or Changes panel
  closed, an open run menu closed, and the button you had last used lost its focus.
  The page now changes only what changed: a new file arrives as a new row, the totals and the
  task filters update, a file accepted or rejected elsewhere leaves with its panel, and every
  other row keeps its open panel, what its Changes panel showed, and the focus. When the row that
  holds the focus leaves, or you press its Accept, the focus moves to the same button of the next
  row. A filter, a sort, or a page you choose fetches the page as before.

- **Connections — Add Release Group Tags tags a file Sonarr or Radarr has only just imported.** A
  run that Sonarr's or Radarr's import trigger started reached the new file before any scan had
  stored Sonarr's or Radarr's record of it, so it said "Sonarr records no release group for this
  file" and tagged nothing. When Tabularr holds no group for a file, the run now asks Sonarr or
  Radarr for the title's files in one request a title and tags the group recorded there, and it
  skips a file only when Sonarr or Radarr itself records no group. A file whose group Sonarr or
  Radarr did not answer for, because it was stopped or failed, fails and says so, so a later run
  tags it. A title whose tags Sonarr or Radarr did not answer for fails the same way, once for the
  title rather than after a wait for each of its files, where it was read as a title with no tags,
  which passed over its Opt-Out Tag. Add Streaming Service Tags does the same, and a dry run of
  either task counts a tag it would add to a title once, as a real run adds it, where each of the
  title's files said it would add the same tag.

- **Library — A busy disk no longer shuts its files out of Edit Subtitles and playback.** A
  library disk that answered one question slowly, such as a busy ZFS disk that took a third of a
  second, was taken for storage that is not reachable for five minutes, so every step of Edit
  Subtitles said "The storage holding the file is not reachable." and the video stayed black. A
  disk or a share that answers is now never taken for unreachable, and only a share that gives no
  answer in time is, which is still refused at once. A folder picker that opens a library folder
  on such a share says that the drive or share did not answer, where it said the folder was
  outside the allowed paths, and the warning on the Events page says that the share gave no
  answer in the time it waited, where it said the share answered in that time.

- **Connections — Get Recent Changes reads a title whose metadata Plex refreshed.** Plex leaves a
  library's own times as they were when it refreshes an item's metadata, so Get Recent Changes
  from Managers and Servers missed that refresh until the next scan. It now asks each Plex movie,
  TV, and music library which items Plex updated since its last run, at one request a library
  when nothing changed.

- **UI — The Tags pane shows the tags Save Tags saved.** After Save Tags in a title's media panel,
  the Tags pane reads the title's tags again, as it does after a change of columns, so it no longer
  shows the tags from before the save.

- **UI — A Metadata line name's tooltip opens beside the name.** The tooltip of a name on the
  Metadata line of a title's detail band opened at the band's far left, and now opens centered on
  the name, at every width and in the narrow media panel.

- **Processing — Repair Text Errors turns lost music notes back into notes.** A subtitle saved in
  an encoding with no music note gets a question mark wherever a `♪` was, so its sung cues read
  `?if it told that i love`, and Fix Subtitle Files used to leave the question mark there. In an
  English subtitle where at least three lines start with a question mark before a word, no cue
  holds a music note, and no question mark stands inside a word, Repair Text Errors now writes
  those question marks as `♪` again, and the Fix step of Edit Subtitles shows the change under
  Repair Text Errors. Real question marks, such as the one in `What?!`, stay, and so does every
  question mark of a subtitle in another language, where it may be a lost `¿` or a lost capital
  with an accent. New Subtitles counts such cues in its Text errors alert, and it reads every
  listed subtitle again after the update to find them.
- **Processing — Repair Text Errors and Repair Broken Characters repair an ellipsis that a wrong
  encoding broke.** Text such as `â€¦that's` or `â¦that's` now becomes `…that's` in Fix Subtitle
  Files, Clean Subtitle Files, and the conversions, and New Subtitles counts it in its Text errors
  alert.
- **Connections — Set Episode Order in Plex no longer waits on a series whose title only starts
  with the title of the series it set.** Plex names the series it updates by title, and the task
  took an update of Dragon Ball Z for one of Dragon Ball, or of Doctor Who from 1963 for the one
  from 2005, and waited up to three minutes on it. It now waits only on an update Plex names by the
  series' own title, alone, with its year, or with a season.
- **UI — A click anywhere on a subtitle in the list of an Edit Subtitles step opens it.** In a step
  such as Clean, only a click on a subtitle's name opened it in the panel beside the list, and a
  click on the line below the name, which holds results such as "1 removed" and "134 corrected",
  did nothing. A click anywhere on the subtitle's card opens it now, except on its checkbox, which
  still only includes the subtitle or leaves it out, and a subtitle that is left out opens nothing.
- **UI — New Subtitles says that no subtitle matches the filters when a search or a filter finds
  none.** A search or a filter that matched no subtitle said "No new subtitle has arrived yet." and
  told you how to list the subtitles your libraries already hold, although other subtitles were
  waiting. It now says that no subtitle matches the filters and how to see the others.
- **Connections — Set Episode Order in Plex no longer waits three minutes for each series while
  Plex updates something else.** After it set a series' order, the task waited for Plex to finish
  every metadata update on the server, so a library refresh or another series' update held each
  series for the full three minutes. It now waits only while Plex updates that series, and the
  task's log names each update it waited for. The Task Monitor also no longer names every account
  in turn while the task saves the watch history first, which read as if each person had watched
  the series. It now says "Reading what each account has watched of this series: 12 of 64".
- **UI — The tip before an Episode Matching card's season table is back.** The small
  tip that says to click an order's name, which you can hide for good, had turned into a plain line
  under the table that could not be hidden. It stands before the table again and says to click an
  order's name to see what it would do in Tabularr, Plex, your files, and TMDB.
- **Tasks — A run that waited behind a stopped run starts as soon as the stop ends it.** When Stop
  or Run for Real had to force a run's worker to end, the run that waited behind it, such as the
  real run that Run for Real starts, said "Waiting for an available worker" for up to half a
  minute, until Tabularr next looked at the queue. It now starts at once.
- **UI — The labels on the Run Task tiles explain themselves in Tabularr's own tooltip.** Pointing
  at a label such as Adds files or Lossy showed the browser's plain tooltip, which in development
  mode also logged an error to the browser console for every label, and now shows the tooltip
  every other help text uses.
- **Library — A Linux folder name with a backslash stays one name when Sonarr or Radarr renames it.**
  Rename Title Folders to Match Media Manager and Rename Files in Media Manager read a
  backslash in a suggested name as a folder separator on every system, so a series folder such as
  AC\DC on Linux was cut in two and refused. A backslash now separates folders only when Sonarr,
  Radarr, or Tabularr runs on Windows.
- **UI — Run for Real moves the Task Monitor to the real run every time.** Now and then the monitor
  stayed on the stopped dry run with no message, because the footer that held the button was drawn
  again while the request ran, by a live update or by the file list's refresh, and the answer was
  handed to no part of the page.
- **UI — A canceled run's Task Monitor counts only the files it reached.** A run stopped partway
  said "20,000 of 20,000 files" at 32%, and now counts the files it never reached apart.
- **Tasks — A canceled purge's kept line counts its last batch.**
- **Library — A Linux or macOS folder whose name holds a backslash is scanned as one folder.** A
  scan passed such a folder or file by with a warning that the library cannot store its name, and
  the Scope card drew the backslash as a slash. On Linux and macOS a backslash is now part of the
  name everywhere a path is split, joined, compared, or shown, and on Windows every backslash still
  separates names.
- **UI — The detail band's TVDB and IMDb chips cut a long ID.** An ID over ten characters shows its
  first ten with the whole ID in its tooltip, as the Links pane shows it, so it leaves room for the
  title.
- **UI — Episode Matching lists nothing while no TMDB connection works.** The menu counted every
  group as 0 while each group still listed the series stored in it, and each list is now empty with
  a note that says TMDB has to be connected, as Compare Providers does.
- **UI — A New Subtitles address that names a kind of alert opens that kind.** Opening
  `/new-subtitles?alert=reads_as` while the page remembered a view, such as Shows, opened the whole
  list in the remembered view. An address now keeps the alert, the status, the show, and the
  languages it names, and the remembered Show, Origin, and Language fill in only what it leaves out.
- **UI — A season table marks which app uses which episode order.** A Used By column puts the icon
  of Tabularr, Sonarr, and each Plex, Jellyfin, and Emby server on the row of the order it uses,
  and its tooltip says why. It replaces the Used in Tabularr tag, which said "from Sonarr" when
  Sonarr named only a kind of order: Tabularr's tooltip says "matches Sonarr", and "from Plex" only
  when Plex named the TMDB order itself, as the Episode Order column and Metadata Choices now do.
  In Plex says only Offered, Not offered, or No longer updated.
- **UI — The Used By icons no longer run into the next column.** At a narrow width, the season
  table's Used By icons ran into the Matches on Disk counts beside them. Each row now shows only the
  apps that use its order, side by side in the middle of the column, Tabularr first, then the media
  manager, then the media servers, with no empty place kept for an app that uses another order, and
  the column is as wide as its row with the most apps, so even a row with every app at once stays
  clear of the next column.
- **UI — TVDB Aired says how many files it has at their own episode numbers.** Its Matches on Disk
  cell was always empty, and now gives TheTVDB's own count, such as "100 of 100", in teal
  when that is every file.
- **UI — Set in Tabularr and Set in Plex move the marks of the order in use at once.** The icons
  followed only after the fetch or the change in Plex, and now move when the choice is saved, with
  a spinner in place of the Tabularr or Plex icon until the work has finished, a red mark if it
  failed, and the card drawn again by itself when it ends. Episode: Set by You says the same of each
  order.
- **UI — An Episode Matching card stays in its place after anything you do on it.** Set in
  Tabularr, its Undo, the end of the fetch or of Set Episode Order in Plex, and the live update
  that follows it loaded the whole list again, so the card could leave the page or jump while you
  read it. The card is now drawn again in its own place, open on the order it was open on, with the
  page's scroll and every other card kept, and a series moves to the group it now belongs to when
  you load the list again. Hide and Unhide still take a card off the page. A card left open and
  shown again with the browser's Back or Forward button opens with no order chosen, as on any load.
- **UI — A Jellyfin or Emby icon in Used By stands on the order the server shows.** A server that
  reads a series' episodes from TVDB stood on TMDB's order of the same kind, because the first row
  of the kind was taken, so on Aikatsu Stars! it marked TMDB Aired, which has 50 of the 100 files at
  their numbers, while the server shows all 100 right in TVDB's order. The icon now stands on the
  order of the provider the server reads the episodes from.
- **UI — A media server's count on an Episode Matching card leaves the specials out, as the table
  does.** A series with a special said that the server shows all 61 files, under a table that counts
  60 files on disk.
- **UI — The Rename dialog shows a safety policy's refusal as the policy's own words.** A name
  that a safety policy refuses was reported as a name that is not allowed, and the dialog now says
  which policy refused it and why.
- **Tasks — Get Recent Changes from Managers and Servers reads a library whole at most once a
  run.** When Plex, Jellyfin, or Emby changed thousands of titles in one library, as Plex does
  after a library is switched to another metadata agent, each part of 1,000 changed titles read
  the whole library again, so one run read a library of 21,560 movies 8 or 9 times, used its
  whole 10 minutes, and left the next run to start from the same place. The first read of the
  library now answers every change the server made there before it began, the later parts read
  only the titles they name in other libraries, and the next run asks only for what the server
  changed after that read began. A change the server made in the same second as the read began is
  read again by the next run, because a server's times count whole seconds, so the read may have
  passed that title before the server saved it.
- **Docs — The website calls each view of Metadata Matches by the name the app gives it.** The
  manual still said Not Found where the app says Title: No Match, the home page named the Media
  Server Episodes step, which is Media Server Matching, Compare Providers named an Open Missing
  Titles button, which is Open Compare: Only on TVDB, and the manual of Keep as One Title and of
  the two .plexmatch tasks still said the Moved Titles view and an order that fits every file. A
  test now fails on each name a view or an area no longer has, in the website and in the app's
  own text.
- **Docs — The website names what the app shows on a page and in a picture.** The Bazarr guide
  names the From Bazarr line of a subtitle's row, the caption of Setup's Add Library picture names
  the Libraries step, and the home page describes its pictures as they are: The Office under
  Title: Potential Match, four of nine new subtitles with a green check, and Slam Dunk's Episode
  Matching card. The guide to adding a library says that Purge Scanned Data runs as a task on the
  Tasks page, Shorten Long Paths for Windows names the Folder View of the Media Table, and the two
  Media Server Matching rows of the Metadata settings page end their first sentence before saying
  that they start on.
- **UI — A name with no spaces stays inside its Episode Matching card.** A long name with no spaces
  on an Episode Matching card, such as the file name of a file without an episode number, ran under
  the buttons beside it and past the card. It now breaks where it meets the card's edge.
- **Tasks — A dry run runs for real once.** Run for Real pressed twice, from two tabs, or as the
  dry run finished could start two real runs over the same files. A dry run now runs for real
  once, a second press is refused with a sentence that says so, and the tab it came from then
  offers Open Task for the real run. A finished dry run that ran for real offers Open Task in
  place of Run for Real.
- **Tasks — Two runs of a task that allows one run at a time no longer start together.** Two
  purges of one library pressed at the same instant both started and each removed part of it.
- **Tasks — Shorten Long Paths for Windows gives every episode of a season one show's title.** It
  could cut the show's title of one episode inside a word, so a folder held two forms of the
  title. That episode now fails as too long and says why.
- **Tasks — The first line a task writes after its worker starts always shows.** Remove Empty
  Titles and Remove Albums Without Audio or Video said only Worker started while they worked.
- **Settings — Remove Albums Without Audio or Video removes every checked album when thousands
  are checked.** The web server reads only the first 1,000 fields of a form, so a larger
  selection was cut short. The dialog now sends the albums in one request, and a form the web
  server may have cut short is refused with a message rather than acted on in part.
- **UI — A purge's Task Monitor names its choices in words and counts the checked titles.** Run
  Info showed the purge's settings as raw values and the checked titles as a long list of numbers.
- **UI — A canceled run keeps saying how far it got.** A purge stopped partway lost its progress
  line, and its monitor said it had no stages.
- **UI — The questions of Purge Scanned Data, Delete Library, and Delete Path name the library or
  the path they act on.**
- **UI — A long library name in the detail band is cut with an ellipsis inside the band.** The
  name ran past the band's edge and pushed the folder out of sight. Resting the pointer on it
  shows the whole name.
- **UI — A working run's Task Monitor counts its deferred files as done.** A run whose files were
  all deferred so far read 0 of its total while it worked.
- **UI — A message a Task Monitor footer button answers with stays on screen while the run
  works.** The footer is drawn again with each update of a working run, which removed the message
  before it could be read.
- **Internal — The timed speed run times the page of the first title the Media Table lists.**
  `tools/speed-run.php` looked for that title under a name the Flat view's rows do not use, so it
  timed the page of title 1 in every run. It now reads the title of the first row that has one,
  and it stops with a message when the first block lists no title rather than time another page.
- **UI — A long order name in a right-to-left script keeps its first words.** The season table of an
  Episode Matching card cut a long order name written in a right-to-left script, such as a TMDB group
  named in Hebrew, at its start. It now cuts the name at its own end, so the name keeps its first
  words.
- **UI — Edit Subtitles' preview goes back to its hint after a subtitle is moved to the trash.** When
  the refreshed list held no subtitle, the preview column still showed the cues of the trashed file.
  It now shows its hint to click a subtitle.
- **UI — A movie's possible matches no longer list a Seasons signal.** Each possible match of a movie
  on Metadata Matches and on the movie's own page listed *Seasons unknown* among its signals, though
  a movie has no seasons. The signal is now left out for a movie.
- **Performance — Remove Empty Titles and Remove Albums Without Audio or Video run in the
  background too.** On the *Settings → Database* page, both removed their titles inside the
  page's request while every other purge ran as a task. Each now runs as the *Purge Scanned Data*
  task with the titles you checked in its dialog, and shows its progress in the dialog and on the
  *Tasks* page as the other purges do. A dialog closed while the removal runs leaves the page's
  banner following it.
- **Performance — The message at the end of a run takes the same memory for any number of
  files.** A Discord, ntfy, or Apprise target receives one message for the files a run changed,
  and to name the title they all belong to, Tabularr kept the ID of every changed file until the
  run ended, which for a run over a whole library was hundreds of thousands of IDs. It now reads
  the title of each thousand files as they change and keeps only the titles it found, and the
  message says what it said before.
- **Performance — Metadata Matches finds a title by its ID as fast as by its name.** A search of
  Metadata Matches by a TMDB, TVDB, or IMDb ID read every provider record Tabularr keeps, so on a
  library of 90,000 records it took 52 to 57 ms where a search by name took 20 ms. The records are
  now indexed by the IDs they name, and an ID search takes 19 to 21 ms. Updating adds the indexes
  in a fraction of a second.
- **UI — The slim selection band shows a task's message beside Choose Task.** With the media
  panel's band set to Slim, the message a task launch writes beside *Choose Task...*, such as
  "Queued Rename Files for 2 files.", was hidden, and no toast said it either. It shows on the
  slim band as on the full one, in the band's own colors in every tone, and a message too long
  for the band ends in an ellipsis.
- **Connections — Set in Plex reads the order Plex shows a series in when you press it.** In
  *Compare Episodes*, Set in Plex stayed disabled while the last sync said Plex already showed
  the series in that order, so an order changed in Plex itself since then kept it off. Opening
  *Compare Episodes* asks Plex nothing, Set in Plex is pressable wherever Plex can be set to the
  order, and pressing it reads the order from Plex first and acts on what Plex shows. The footer
  says when Tabularr last read the series' order from Plex, and a sync or Set in Plex keeps that
  time. Updating adds the column that holds it.
- **Performance — Purging a library's scanned data starts at once, however large the
  library.** Before *Purge Scanned Data* removed anything, it listed the files and titles to
  remove by reading every file Tabularr keeps, which took about 20 seconds on a library of a
  million files whichever library it purged. It now reads only the files and titles under the
  library's own folders, which takes under a quarter of a second for 535,000 files. The purge of
  TV Shows took 62.7 and 75.2 seconds against the 72.2 and 72.7 seconds the purge inside the
  page took before it ran in the background, and Music 64.5 seconds twice against 62.1 and 65.6,
  while the purge's memory stayed near 100 MB.
- **UI — The detail band's Metadata line gives way at narrow widths, and Links keeps its columns
  apart.** The "Metadata from Sonarr, Plex, TheTVDB, and TMDB" line beside the tabs wrapped
  upward toward the IDs from 960 pixels to 1,450 pixels wide, and below 960 pixels it took a line
  of its own over the tabs. It now takes two lines at most beside the tabs, and where it needs
  more it moves under the tabs to the top of the open sheet as one line, so the band keeps the
  same layout and height at every width. It is a touch fainter, in the band's muted text color.
  On the *Links* tab, an ID longer than 10 characters, such as a Jellyfin item's, shows its first
  10 and an ellipsis, with the whole ID in its tooltip and its copy button, and *Connections*
  takes the room *Sites* does not need, so no column runs over another and the library names
  stay readable at 960 and 720 pixels.
- **Performance — A purge runs in the background, so a large library's purge no longer stops the
  page.** *Purge Scanned Data*, *Delete Library* and *Delete Path* with their purge, a work
  folder's *Remove*, and *Purge Orphaned Files* ran the whole purge inside the page's request, which
  kept the page waiting for minutes and held every file of the library in memory, nearly 200 MB of
  the web worker's 256 MB for a library of 535,000 files. Each now runs as the *Purge Scanned Data* task, which deletes a batch at a time with the
  same memory for any size of library, shows its progress in its dialog and on the *Tasks* page,
  and waits for a scan of the library that is running. A purge stopped partway keeps every title
  it had not reached whole, and leaves the library or the path in place to purge again.
- **Performance — The event at the end of a run reads only the files it names.** A run's end
  event, which a webhook or a script receives, read the output of every file the run wrote to
  find the few it sends, so the end of a run over a whole library read hundreds of thousands of
  rows. It reads the outputs of the files it names and sends the same event as before.
- **UI — The status beside Choose Task reads on the selection band in every theme.** The line on
  the Media table's selection band that says how a task launch went, such as "Renaming 12 files...",
  took the page's dark text and tone colors in the light theme, which could not be read on the
  band's dark artwork. It now takes the band's light text, and a light shade of each tone, with its
  spinner and icons, in every theme.
- **Library — Shorten Long Paths for Windows cuts the show's title the same in every episode of a
  season folder.** With *Shorten the Show's Title* on, the episodes of a season folder in the run all
  get the same show's title when each of them needs it cut, as short as the one that needs the most,
  so the episode numbers line up and the episodes sort in their order. When only some episodes need
  it cut, those fail and keep their names, and the result says how to make room for the whole show's
  title, rather than giving one episode a show's title the others do not have. An episode whose
  show's title an earlier run cut shorter than the others end up with fails too, and the run's
  closing note names it, while one an earlier run cut less than the others is cut further to match.
- **Docs — The home page's three preset builder pictures line up at one size.** The picture of the
  Style Preset Builder shows the whole right side of the builder, with the preview of how each cell
  looks and the buttons at its foot, at the same size as the Column Preset Builder and Filter Preset
  Builder pictures beside it, and the three start at one height.
- **Docs — The home page's pictures of Episode Matching show it as it is now.** The Episode Orders
  picture shows the card's current words, Compare Episodes shows Batman: The Brave and the Bold with
  its three files at another number among the rest, and the preset menu picture shows the Filter
  Preset Builder with nothing behind it.
- **Connections — Every TMDB episode order of a series has a name of its own.** Tabularr's own order,
  which numbers TMDB's aired seasons in one run, is named *Absolute from Aired*, so it is no longer
  listed beside an episode group named Absolute as if they were one order, and when two of a
  series' episode groups have the same name, the second has a number after its name.
- **UI — A card of Episode Matching leaves every open tab once its series is set in Plex.** After
  *Set Episode Order in Plex* sets a series, its card leaves *Ready to Switch* in each tab that
  shows it, not only in the tab that set it.
- **Performance — A Folder view opened while a library scan fills in new titles no longer stops
  the page.** After a library is purged, its first scan fills in a year, its ids, and its added
  date on thousands of new titles at once, and a Folder view kept across the scan read every file
  of those titles into memory, so the web worker ran out of memory and every later open of the
  view failed the same way. A Folder view or a Flat view's order now counts the files a change
  stands for, builds itself again when more than 100,000 files changed, and brings itself up to
  date in the database, using no more memory for a large change than for a small one.
- **Diagnostics — `/api/health` reads the disk each time it is asked.** A data folder whose disk
  filled after Tabularr started answers that storage is full, with status 503, rather than the
  free space it had at the start.
- **UI — Names that read right to left keep their own direction in more places.** The *Title Tags*
  page, each subtitle step's video and file names, the file heading of *Edit Tracks*, the sample
  file of the track preset builder, the names in option lists, and the episode menus of *Compare
  Episodes* show a Hebrew or Arabic name that ends in digits, such as "4K", with the digits at its
  end rather than split from it.
- **UI — Compare Episodes keeps an episode's number with its long name.** A provider's episode
  name of many characters with no spaces wraps inside its column with the episode number on its
  first line, rather than leaving the number alone on a line above it.
- **UI — A button that shows a name stays inside its row and its dialog.** The *Check from* and
  *Waiting for* buttons on the *Automation* step of *Setup*, the *Open* button of an NFO file,
  *Merge and Delete*, *Set in*, and the connection buttons of the tag editor cut a long name with
  "…" inside the button and show the whole name as the button's tooltip, rather than run off the
  row or past the edge of the dialog.
- **UI — A callout keeps its distance from the text and the buttons around it.** The warning in
  the *Name Preview* of the *Title Tags* sync dialog after a failed read stands apart from the
  sentence above it and from *Read Tags Now* below it, the message of the *Help* page that it has
  no help pages stands apart from the *Online* section, and an error above a table in a card
  stands inside the card's edges.
- **UI — Metadata Matches no longer says no media server is connected while one waits for its
  first sync.** Until Tabularr had read the series of a Plex, Jellyfin, or Emby that is connected,
  the Media Server Episodes card said that no media server is connected and offered to connect
  one, and Episode Matching said it works without one. The card now says that a media server is
  connected and that it counts the episodes once the first sync ends.
- **Desktop — On macOS, opening Tabularr while its window is already open always brings that
  window forward.** The second launch handed its request over and closed at once, and macOS drops
  a request whose sender has gone before the open window takes it, so on a busy Mac the open
  window sometimes never heard of the launch.
- **Desktop — The desktop window opens a link in the web browser only when it leads to another
  site.** A link to an address of this computer is refused, so the window's own pages are never
  opened outside it.
- **UI — The Title Tags dialog of a connection whose last read failed says so.** It said the app
  had no tags, while Tabularr had read none, and it now gives the reason and offers Read Tags Now
  again.
- **Docs — Running Tabularr by hand with Podman shows as healthy.** The podman run command in the
  rootless Podman guide carries the health check options, because Podman reads no health check
  from the published image.
- **Connections — A put-back no longer lets the marks of two files meet.** When a series is in
  two libraries, the put-back waits until both show each file as one episode, and asks Plex to
  refresh the series, before it writes a mark.
- **Connections — Marks a media server refused during a put-back stay owed.** A mark Plex refused
  while *Set Episode Order in Plex* put the watch history back is kept, so the next put-back or
  *Restore Watch History After Renames* writes it.
- **UI — The card's Set in Plex stays pressed while its run goes on.** After *Set in Plex* on an
  *Episode Matching* card, the button stays pressed and busy through a redraw of the card, and once
  the run ends the card leaves a view it no longer belongs to, in every open tab.
- **UI — A long episode name no longer pushes Compare Episodes' columns out of view.** A provider
  episode name with a long word breaks inside its column, so *Change*, the dates, *State*, and
  *Proofs* stay in view.

- **Tasks — A run that cannot start because the disk is full says that the database or disk is
  full.** It said that a rollback found no transaction, because the failed write's error was
  replaced by the line Tabularr logged about it.
- **Security — A visitor gets the page that says the disk is full while every block of the disk is
  used.** That page showed only while the disk had no free inodes, so a disk with free inodes and
  no free space let a visitor in to pages that could not save anything.
- **Backup — A backup, working, or app folder on a full disk is told to free some space there.**
  The message said to check its ownership and permissions, which were right.
- **Library — A copy whose destination share stopped answering names that share when the
  destination folder has a right-to-left name.**
- **Diagnostics — The Events search finds a row by a right-to-left path pasted from a file
  manager, or by words that run across a name.**
- **Tasks — Emptying a task preset's description clears it, and emptying its name is refused.**
  Both kept the stored text before.
- **Tasks — A failed Update Library Statistics run says what failed in a sentence.**
- **UI — The empty Media Table's heading speaks of one library**, since the Libraries menu chooses
  one.
- **UI — An out-of-date library panel reads itself once per refresh, not twice.**
- **UI — A name in a right-to-left script keeps its own order in the library list of Settings,
  the media detail, Setup's Automation step, and the Title Tags sync settings.** A library named
  "סרטים בעברית 4K" read "4 סרטים בעברית K" in the library list, and the folder path of a file in
  the media detail could turn around at a folder with such a name.
- **UI — The toolbar of the Logs, Events, and Trash pages of Settings passes under the bar that
  holds Save** as its list scrolls away, instead of covering the page's title and Save in a
  narrow window.

- **Security — The page you get while sign-in is on and no account exists says how to get in.** It
  gives the steps to turn sign-in off in config.json and restart Tabularr, and links to *If you
  are locked out* in the guide, which gives the place of config.json for each kind of install.
  Tabularr also writes the steps to the system's log once each time it starts.
- **Desktop — Sign In with Plex opens Plex's sign-in page in your web browser.** In the Tabularr
  desktop app the button always said that the browser blocked the sign-in window, and the window
  has no pop-up setting to change. *Sign In with Plex* on *Settings*, *Connections* and in Setup now
  opens Plex's sign-in page in your default web browser, and the dialog says so. When you come back
  to Tabularr's window after signing in, the dialog lists your servers, and *Continue* stays for a
  sign-in Plex has not confirmed yet. A browser tab still opens the page in a window of its own.
- **UI — Setup's Automation step no longer waits on an app whose webhook was already added.** When
  several apps answered at the same moment, the step could keep waiting for the last of them until
  the job limit passed.

- **UI — *Undo* after *Use in Tabularr* puts back the series' first source.** On an episode
  order card of *Metadata Matches*, a *Use* that made TMDB the first source of a series whose first
  source was the default kept TMDB first after its *Undo*, so the series kept TMDB's name, season
  names, episode names, genres, and certification. *Undo* now puts the default back.
- **UI — *Undo* after *Use in Tabularr* says when its refetch could not be queued, and the toast of
  the *Use* leaves.** The toast of an *Undo* said that the series' episodes were fetched again even
  when the refetch could not be queued, and the toast of the *Use* it reversed stayed beside it. The
  *Undo*'s toast now says that the refetch could not be queued and why, and the toast of the *Use*
  leaves when the *Undo* answers.
- **UI — A long record name stays inside its card on *Metadata Matches*.** A TMDB or TVDB record
  whose name holds a long word with no spaces ran past the card in *To Decide* and in the card
  *Confirm* draws, and gave the page a sideways scrollbar. The name now breaks at the card's edge.
- **Library — A Jellyfin or Emby library with thousands of items of one sort name is read in
  full.** A Jellyfin walk sorts by sort name, name, and date added, and an Emby walk by sort name
  and item id, so a music library of 7,000 tracks with one sort name is stored and counted rather
  than left partial at every scan.
- **UI — A full disk gets a page that says so.** While the disk that holds Tabularr's data is full,
  a visitor who has not signed in yet reads a page that says the disk is full and what to do, in
  place of an error, and with development mode on no warning of PHP is printed into an answer.
- **UI — The Result column of Set Episode Order in Plex keeps a pill on one line.** The column is as
  wide as its longest pill, such as "No TMDB order is counted for this series yet".
- **UI — Name and path fields read in their own direction.** A field that holds a name or a path,
  such as a library's name, a destination folder, or a path translation, shows a name written right
  to left in its own direction while a person types it and after, and the saved value is unchanged.
- **UI — A long name breaks instead of running off the page.** A library name of hundreds of
  letters with no space breaks inside the empty Media Table's message and the library list of
  *Settings → Libraries*.
- **UI — A popover places itself again when it grows or shrinks.** A folder picker that opens a
  folder near the bottom of the window moves above its button when it no longer fits below, keeps
  its side while it fits there, and keeps its header and *Choose This Folder* in the window while
  only its list scrolls.
- **UI — Status messages on settings pages have room above them.** The messages under *Support
  Export* and *Support Logs* on *Settings → Logs*, and the status lines of backups, database
  maintenance, and media tools, stand a clear gap under the text above them, and the list of
  support downloads is hidden while it is empty.
- **UI — The Groups heading of Title Tags stands as far down as the other headings.** On
  *Settings → Title Tags*, the side list's *Groups* heading has the same space above it as
  *Connections*, *Media Panel*, and *Automation*, in the wide list and in the narrow menu.
- **Diagnostics — Names in the log read in their own direction.** Every name and path a log line
  or an error message joins is isolated, so a name written right to left no longer turns the
  words around it on the *Events* page and in the log files.
- **UI — Names read in their own direction, and small tables keep even rows.** Every name a page
  shows, such as a library, a title, a tag, or a file, and every name a task's log line joins, is
  isolated, so a name written right to left no longer turns the words around it. The small tables
  of the History, report, Watch History, Plex provider, and task option dialogs keep one line a row,
  cut with an ellipsis and shown whole in a tooltip. At 960 pixels, a settings page whose header
  buttons take two lines shows *Save*'s status on *Save*'s line. In *Compare Episodes*, *Change*
  stands in the middle of a row whose title takes two lines. A toast after *Use in Tabularr* or
  *Undo* from an order's menu sits under the season table and its notes, where it covers neither
  them nor the side bar.
- **Library — A library folder whose name holds an underscore or a percent sign holds only its own
  files.** Tabularr read an `_` or a `%` in a library folder's path as a wildcard when it worked out
  which library and which Library Folder hold a file, so with folders such as `TV_Shows` and
  `TV Shows` side by side the files of one could be counted in the other, shown under its library and
  its Library Folder, and taken with it when that library was purged. A folder's name is now matched
  as it is written.
- **Backup — A support export or a support log export that fails says what failed in a sentence.** The
  Support section of the Logs page showed the system's own message, such as "Support export failed:
  Failed to create the support export folder" and a path. It now says, as a failed backup does,
  whether a disk was full or a folder or a file could not be used, and that the run's Run Info names
  the folder.
- **Tasks — Updating Tabularr leaves the saved options of a task as they were written when it has
  nothing to change in them.** The schema steps that move the defaults of Shorten Long Paths for
  Windows, Remove
  Subtitles in Other Languages, and Remove Audio in Other Languages wrote every saved run of those
  tasks again in their own spelling, so a list written by hand lost its spacing and a `1.0` became
  `1`. They now write only a run whose options they change.
- **Docs — The website's list of the app's button names holds Task Monitor.** The list that the
  website checks its pages against held pieces of the code that draws four buttons, such as the Task
  Monitor button of a task card, rather than their names.
- **Performance — The Media Table answers at once while another process writes runtime.db.** A
  Folder view waited about two minutes and a Posters view failed with an error while another
  process held runtime.db, because each bookkeeping write of the table's caches waited out the
  whole 30 s busy timeout, and a failed write to runtime.db reopened the main database's
  connection. Those writes now wait at most a quarter of a second and are left out after it, so the
  views answer in about a second, as they do with runtime.db free.
- **UI — The Folder view shows a file moved to another folder in its new folder after runtime.db
  was busy.** When another process held runtime.db while a file moved to another folder, the Folder
  view's later pages still showed the file under its old folder, and an emptied folder stayed
  listed, as long as the number of files was the same. Those pages now read the folders the view
  keeps only when that kept view is up to date, and count them afresh otherwise.
- **Performance — The Media page and a new worker no longer wait for a busy runtime.db.** While
  another process held runtime.db, the Media page waited more than two minutes, because the counts
  it shares with other pages waited out the whole 30 s busy timeout each time they were stored or
  settled, and a worker that had just started waited about three and a half minutes before its
  first page, because it recorded each data folder's write check the same way. Those writes now
  wait at most a quarter of a second, a count is still answered from its own query, and a write
  check that was left out is stored at the next start. A shared filter set whose read time was left
  out is written again at its next read, so it is no longer cleared as unused while a page uses it.
- **Performance — A page no longer waits for the Events page's record while runtime.db is busy.**
  A page that logged a warning while another process held runtime.db, such as one that took longer
  than expected, held its worker for 31 s while it recorded the warning for the Events page, and the
  next page waited behind it, and the warning was then lost. A worker now waits at most a quarter of
  a second and keeps the warning for a later record, which it tries again after 5 seconds, and so
  does a running task. The last record a process makes before it stops still waits as long as it
  must.

- **Performance — A scan's MediaInfo reads no longer wait for a media server step's write to move
  the progress bar.** The progress a scan writes between its milestones waited for the database
  while a media server step wrote, and held the next file's MediaInfo read for up to 5 seconds. It
  now waits at most 100 ms and leaves that write to the next one.

- **Performance — The scan's progress bar keeps pace with the check of the files the media servers
  did not list after a scan that was cut off.** The bar priced that check by the scan's changed
  files alone, while the check also asks each media server about every file of a library an
  earlier scan left unsettled, so a catch-up scan's bar stood still for that time. It now counts
  those files before the scan starts and prices each one.

- **Backup — The Backups page lists the backup from before an update once.** The backup an update
  makes before its first schema step could be compressed while a list of the backups moved it into
  the backup folder, so the folder held both the plain copy and its archive, listed twice. Only a
  copy already in the backup folder is compressed now.

- **UI — Set Episode Order in Plex names each of TVDB's orders the same way in every column.** On a
  Plex signed in to plex.tv, Order Now showed Plex's name "Deprecated - TheTVDB (Aired)" while the
  New Order menu said "TheTVDB (Aired)". Both now say Plex's name, and a note under Order Now says
  "No longer updated".
- **UI — Every row of Set Episode Order in Plex for several series keeps one height.** A long reason
  why a series cannot be set, such as that Plex holds it as the same show as a series in another
  library, wrapped to three lines and made its row taller than the others. It is cut after two lines
  now, and pointing at it shows the whole reason. A long series name was already cut on one line.
- **Backup — Create Export finishes on a database whose API tokens already read redacted.** On
  such a database, such as a copy made for checking, the export failed with *The database reported
  an error*, because the pass that removes stored secrets from text gave every token one value.
  The tokens keep their own values, and every secret is still removed from the file.

- **Internal — A `php -S` server keeps its folder checks and the Windows version between
  requests.** It wrote and read back a file in each of the app's folders and asked the registry
  for the Windows version on every request, about a second a page on Windows under load, while a
  FrankenPHP worker asks once. A server now keeps each answer that holds for its later requests,
  and FrankenPHP checks what it did.
- **UI — The warning icon beside the Filters menu shows only when the preset can match no file in
  the libraries chosen.** It warned whenever a preset's Library condition named other libraries,
  even ones that overlap the chosen libraries, read only the first File Path condition, took File
  Path contains as a folder, so contains "Anime" warned against a library at /media/Anime, and never
  read Folder Path. It now reads every Library, Library Folder, File Path, and Folder Path condition
  of each OR group, takes only "is" and "starts with", and its tooltip names the condition and the
  libraries.

- **Library — An update no longer leaves files out of the Media Table's search.** A library scan
  that adds many files builds the index of the file names once when it ends, and an update that
  stopped such a scan made the index's triggers again without building it, so the files that scan
  had added were never found by name. The update now leaves the index to be built when Tabularr
  starts again or by the next library scan.
- **Backup — A backup that two compressions reach at once keeps its archive.** The compression
  that ended second found the plain copy already removed and then removed its own archive too, so
  the backup made before an update could be left with no copy at all. It now keeps the archive.
- **UI — The notes about first scans, the line that says the index of the file names was
  built, and the update step that indexes the file names say the Media Table, as the page is
  called.**
- **Connections — Finish Media Server Reads no longer stops on a Jellyfin or Emby library whose
  items share one sort name.** A walk asks for a larger page while the items at the end of a page
  share one sort name, and a library of thousands of episodes with one sort name made pages of
  tens of megabytes that ended the task at its memory limit, again on every run. A larger page now
  stays under 8 MB as well as under 32 times the page size, and a page that would pass it is
  counted as failed with a warning on the Events page, and the other libraries are still read.
- **UI — Live updates start at once where the browser's shared connection cannot reach Tabularr.**
  In the Claude desktop app's browser pane and in the Tabularr desktop window on Windows, the shared
  worker that carries live updates for every tab never connected, so each page waited 3 to 6 seconds
  before it opened a connection of its own and missed what Tabularr sent in that time. A page now
  opens its own connection at once when the shared worker is missing or silent, and every page that
  shows a state reads it again when its live connection opens or comes back. A page that was open
  while Tabularr restarted, such as Script Tasks with a row at Checking, now connects again and shows
  the row's result, where it stayed at Checking until a reload.

- **UI — A right-to-left name or path no longer turns its sentence around.** Every library, title,
  folder, file, tag, and connection name a sentence carries, and every path a page shows as the disk
  has it, such as the path under a Task Dashboard row, the folders in Run Task, and the From and To
  of Move, now stands apart from the words around it. A name in Hebrew or Arabic, or one that holds
  a direction mark such as U+202E or U+2067, reads as it is, and the rest of the sentence and the
  path read left to right around it. A path still copies exactly as it is on disk.

- **UI — A toast no longer covers the head of a page.** The toast a failed run raises, such as after
  Run Again on the Task Dashboard, rose over the page's Run Task button, and a toast in the corner
  could sit over the Save button of a settings page. A toast now stays below the head of every page.

- **UI — A filter whose rules share stored results matches the files it should.** The Media Table
  keeps the files that a rule matched to answer the next request sooner, and storing the files of
  one rule of a request could remove the stored files of another rule of the same request before it
  was read, so that rule matched no file. Each rule's stored files are now looked up just before
  they are read.

- **Processing — An SRT cue whose timing line joins its times with a tilde keeps its own timing.** A
  timing line such as `00:00:51,500 ~ 00:00:53,200` was read as text of the cue before it, so the
  cleaner and Fix Subtitle Files joined the two cues. A tilde in place of the arrow on a timing line
  of its own is now read as the arrow, and two times joined by a tilde inside a line of text stay
  text. Of 3,349 subtitle files read before and after, only the two files that hold such lines are
  read differently.

- **Desktop — The Linux start screen calls a renamed link to Tabularr's own server program what it
  is.** When the port was held by the package's FrankenPHP started under another name, the start
  screen called it another copy of Tabularr, but the account can run that file with a site of its
  own. It now says that a copy of Tabularr's server program is using the port.

- **Docs — SECURITY.md says what the Mac signature check proves.** The desktop window on a Mac checks
  that the program on Tabularr's port is the release's signed FrankenPHP, which proves the program is
  Tabularr's and not that the site it serves is. A program of the signed-in account can run that
  file with a site of its own and get the window's commands, which is an accepted limit, because
  that account can already do what the commands do.

- **UI — A decided title leaves Metadata Matches in every open tab.** When a person confirmed a
  match or hid a title on Metadata Matches in one browser tab, another tab of the page kept the
  title's card while its count read 0, so the card waited there for a second decision. The
  decision's live update now names the title, and every open tab takes its card away.

- **Connections — A second Confirm of the same match sends nothing again.** A Confirm from a second
  tab, or a second click, of the match a title already has queued another fetch and asked the media
  server to refresh the title's folder a second time. It now changes nothing, queues nothing, and
  says that the match was already confirmed, so nothing was sent again.

- **Library — Find Mixed Release Groups no longer takes an episode's title for its release group.**
  In a name in Sonarr's default format, such as `Show (2019) - S02E04 - Return [HDTV-1080p].mkv`,
  the title after the last dash read as the group, so every episode had a group of its own and every
  season was listed. A group after a spaced dash now counts only after a source or a resolution, and
  the files read before are read again.

- **Tasks — Rename Files in Media Manager says why it skips a Lidarr title.** The reason read that
  Lidarr offers no rename preview, which is not so. It now says that Tabularr renames files through
  Sonarr and Radarr only.

- **Tasks — Run Task no longer shows an empty band above a task's options.** The row that holds
  the task's presets reads *Presets* while they load, where it stood empty for as long as the
  request took.

- **Settings — The Title Tags selection bar stays on one line.** Where the pane is too narrow for
  the buttons' words, as a connection's list of tags is in a window 1,280 pixels wide, *Set Group*,
  *Set Appearance*, *Archive*, *Direction*, and *Unlink* show only their icons and name themselves
  in their tooltips, where *Unlink* or *Clear* went alone onto a second line.

- **UI — A long library name no longer squeezes the Media Table's toolbar.** The *Libraries* control
  takes a share of the toolbar and cuts a longer name short, with the whole name in its tooltip,
  where a long name squeezed *Styles*, *Columns*, and *Filters* until their words ran over their
  icons.

- **Backup — A stopped backup or support export says what became of it.** The status line under the
  buttons read *Job canceled.* It now reads *The backup was stopped, so no backup file was kept.*,
  and for the support exports that the export was stopped and wrote no new file. A backup that fails
  without a reason of its own says that no backup file was kept.
- **UI — The Folder View filtered to a File Extension that is not two or more extensions lists
  every other file.** A rule such as File Extension is not srt, jpg was counted from the index of
  file extensions as if it named those extensions, so the Folder View said that no files matched
  its filters while 672,080 files of a large library did. Only a rule that names the extensions a
  file has reads that index now.
- **UI — A Flat View sorted by a column the table works out shows every row after the first 200 in
  that order.** Sorted by a title's year or kind, a calculated field such as Duplicate Group Size,
  or another column that is not stored with the file, the rows after the first 200 came in another
  order, so some files showed twice and others not at all. The order Tabularr keeps for the next
  rows now sorts by the same value as the first 200.
- **Tasks — A task's new name reaches only the triggers that the trigger wizard named.** When a
  task was renamed, an update also renamed a trigger a person had named after the task with a
  number and more words, such as `Sonarr: Rename to Episode Order 10 seconds later`. Such a trigger
  now keeps its name, and a trigger the wizard named, with or without its number, takes the new
  one.
- **UI — A control that Shift+Tab or Tab reaches is never hidden under a pinned row.** A list's
  pinned toolbar, the Title Tags selection bar, the Settings action bar, and a table's pinned
  column headings stay at the top while the page scrolls, and the browser left a control just
  under them hidden behind them. The page now scrolls back far enough that the control shows just
  under the lowest pinned row, and a control in a dialog or an open menu stays where it is.

- **UI — A help tooltip no longer comes back with the page after Back or Forward.** A tooltip open
  on the link that was followed, such as Next page under a list, came back with the page and hung
  over the list with nothing under the pointer. Help that is open when the page changes now closes
  first, so the page comes back as it was without it.

- **UI — A tooltip keeps a name whole where the name holds a period.** A tooltip that runs past one
  line starts each sentence on a line of its own, and it took the period of "Mr.", "Dr.", "St.",
  or initials such as "U.S." for the end of a sentence, so it broke names such as Mr. Robot over
  two lines. A period after an initial or after such a short form now leaves the name together.
- **Docs — The guides were followed step by step on real systems, and the steps that did not work
  as written were corrected.** The openSUSE guide says what `zypper` asks when the signing key is
  missing and shows the folder listing as SELinux prints it. Home Assistant's restart names the
  choice in the window that opens. The uptime monitor guide gives the address a monitor uses under
  rootless Podman 4. The Homebrew guide says when Homebrew asks nothing, which versions record and
  check the trust in a formula, and that uninstalling forgets it. Both Docker Desktop guides name
  the versions they were followed with, and say in one sentence that the first start asks you to
  accept Docker's Subscription Service Agreement and which companies pay for Docker Desktop.

- **Docs — Links to the triggers guide and the episode numbers guide use the pages' current
  titles,** and a button the app fills in with a value, such as *Update to* and a version on
  Install Update's page, or a name the app builds as it runs, such as *Media managers*, now reads
  as the app draws it.

- **Docs — The guides and the manual say the Media Table where they said the Media page,** which is
  the name the app shows, such as on the Trash, Staged Files, Library Scan, and System Schedules
  pages and in Your First Hour.

- **Docs — The Trash page names the buttons of a row as the app shows them.** Its table said View and
  Log, which the app never shows. It now names the play or preview button, *Delete This Copy*, and
  *Open the task log for this file*, and the guides and the manual may name any button that the app
  shows as an icon alone, by the name its tooltip gives it.

- **Library — A title folder is never moved onto a folder or file that is already there.** Rename
  Title Folders to Match Media Manager and the Shorten the Title Folder option of Shorten Long Paths
  for Windows asked Sonarr or Radarr to move a title folder even when a folder of the new name was
  already beside it, and the media manager then moved the title's files into that folder and
  replaced any file of the same name. Such a folder now keeps its name, nothing is asked, and the
  run's result says which folder is in the way. Two titles of one run whose shorter names would be
  the same no longer both take it either.

- **Library — A title folder that Sonarr or Radarr moved is followed even when the run could not
  ask whether the move finished.** When the media manager took the request and then stopped
  answering, Shorten the Title Folder said the folder kept its name while it was already at its
  new name, and the title stayed at its old path until the next scan. The run now looks at the
  folder itself, so the title and its files follow it at once. A reason quoted from the media
  manager also no longer ends a sentence with two periods.

- **Tasks — A name that holds a direction override no longer turns a run's sentence around.** A
  folder or file whose name holds a right-to-left override, or a similar invisible direction
  character, reversed the rest of the sentence on the Task Dashboard row, in Run Info, in a toast,
  and in a desktop notification. Those characters are now shown as their escape, such as
  `\u{202e}`, as the Events page and the logs already show them.

- **Backup — A backup's download address is written to the log without its ticket.** The line the
  log writes for a slow request named a backup download's one-minute ticket in full, and it now
  shows it as hidden, as it shows the other secrets an address can carry.

- **Desktop — A desktop notification never cuts a character in half.** The notification shortens
  a long sentence to 600 characters, and it counted an emoji or another character outside the
  Basic Multilingual Plane as two, so a cut there left half a character at the end. It now counts
  and cuts whole characters, as the Task Dashboard row does.
- **Connections — A match confirmed on Metadata Matches right after Add to Plex reaches Plex.**
  Add to Plex now keeps which libraries hold the Tabularr Metadata Provider in their agent as soon
  as it gives them the agent, so a title confirmed on Metadata Matches in such a library is
  refreshed in Plex once its details are fetched, and the line after *Confirm* says so. Until
  Plex's next sync, such a title was fetched again but never refreshed in Plex, and the line named
  no Plex.

- **Tasks — The Monitor dialog of a scan drops a step the scan drops.** A scan that finds no folder
  for a media manager or media server once it has walked the files leaves that step out of its
  plan, and the Monitor dialog, opened before then, kept the step's row waiting to the end. The
  row now leaves the list when the scan drops the step.
- **Processing — Fix Subtitle Files and Clean Subtitle Files keep a time that dialogue reads out
  and remove a timing line written with a tilde.** A line such as "At 00:00:10,000 we leave." lost
  its time, because a whole time alone was taken for a stray timing line, and a timing line written
  as "00:01:02,000 ~ 00:01:04,000" left its tilde in the cue's text. A time inside a sentence now
  stays, and a timing line joined by a tilde is removed whole, as one joined by an arrow is.
- **UI — The video preview draws one subtitle track after a quick change of bitmap track.** Choosing
  a VobSub track while a PGS or DVB track was still loading left both drawing over the video, one
  on top of the other. Only the track chosen last is drawn now, and a track that finishes loading
  after the preview closed draws nothing.
- **UI — Pages that follow live updates catch up after the connection drops and comes back.** A
  restart of Tabularr drops the connection for a moment, and the browser reconnects on its own, but
  the pages were never told, so what changed meanwhile, such as a check of a script task, waited for
  a reload. Each page now reads what it shows again when the connection comes back, and Settings →
  Script Tasks also reads its list when the connection first opens, so a row no longer stays at
  Checking after its check has ended.
- **Tasks — The Task Dashboard keeps a finished run's results in its Results cell.** A run sends its
  last update twice as it ends, and the second one replaced the counts the dashboard had drawn, such
  as "6 checked" and "No samples", with the word Completed until the page was loaded again. With
  Active Now off, a run that ended showed Completed without its counts. The row now keeps what the
  server drew, and a run that ends while its row shows its progress has its results drawn.
- **UI — Run Task's folder step keeps a long or right-to-left library name in its place.** A library
  name of 300 characters pushed the folder's own name out of its row, ran the line under the list
  under Select All, and ran a crumb past the edge of the picker, and a right-to-left name turned the
  rest of its sentence around. The note after a path now stops at half the row, a crumb and the line
  under the list break a long name, the line stops at two lines with the whole sentence on hover,
  and each library name keeps its direction to itself.
- **UI — An exported episode list's file name loses a backslash and the characters that turn text
  around.** A series named "AC\DC" was offered as "AC\DC - Aired.csv", which Windows does not save
  under that name, and a right-to-left override in a name showed the saved file's name back to front.
  Both are left out of the name now.
- **UI — The top bar's More Pages menu closes when its button leaves the bar.** Widening the window
  while the menu was open hid the three-dot button but left an empty menu hanging under the bar.
  The menu is also named More Pages for a screen reader, as its button is.

- **Settings — The Title Tags page's lists fit long names in a window 1280 pixels wide.** A long
  tag name from a connection or a long group name ends in an ellipsis and shows its whole text on
  hover, so the tag here, the direction, the title count, and each row's menu stay in view, and a
  linked tag's name shows in full on hover when it is cut short.

- **Settings — The Set Group and Direction menus of the Title Tags selection bar stay inside the
  window.** The Direction menu ran past the window's right edge in a window 1280 pixels wide and
  cut off what each choice does.

- **UI — With the Slim band height, a long library name gives way to Explore Library.** The name
  now ends in an ellipsis rather than pushing the Explore Library button past the band's edge.

- **Settings — The Default View help in the Add Library and Edit Library dialogs names the Media
  Table.** It said the Media page, in Settings and in Setup.

- **Tasks — Run Task's folder step lists Library Paths again each time it opens.** After a run
  moved a title folder, such as one *Shorten Long Paths for Windows* shortened, the folder step went
  on listing the folder by its old name until the page was loaded again. It now reads the list
  again each time the step opens, and a folder picker that lists a folder that is gone opens on the
  nearest folder above it that is still there.
- **Library — A media server connected after the first library scan no longer leaves its tables
  without database statistics until the night's maintenance.** A media server sync that writes
  many rows outside a library scan, such as the first sync of a newly connected Plex, Jellyfin, or
  Emby, now refreshes the statistics of the tables it grew, as a library scan does, so the pages
  that read them stay fast on a new install.
- **Docs — The getting-started guides no longer describe installs from before the first release.**
  The Windows installer guide, Sign In and Secure It, the rootless Podman guide, and the optional
  claim code page dropped the steps for older installs, which no released version needs.

- **Docs — The Linux guides match what the packages do.** The install report puts the command that
  adds the missing media tools above the lines that say where to open Tabularr, a service waiting
  for its port moves to a new one within seconds of the save without a restart, and the commands
  that edit the settings file name `EDITOR=nano`, because Rocky and RHEL otherwise open it in `vi`.
  Fedora's guide says that `dnf` prints a signature error before it imports the key, and Arch's
  window command installs `polkit`, which the tray icon needs to start and stop the server.

- **Docs — Your First Hour counts nine steps,** shows the lines `systemctl status tabularr` prints
  today, and names the switch *List New Subtitles* as Setup shows it.

- **Docs — Every page that sends a container's Sonarr, Radarr, or Bazarr to another address links
  to Choose the Address,** which lists the address for each kind of install.

- **Docs — macOS settings are named by the path System Settings shows,** such as System Settings →
  General → Login Items & Extensions, and Windows share paths show their two backslashes.

- **Docs — The Docker Desktop guides say what `127.0.0.1:7676:7676` allows.** This computer and
  other containers reach Tabularr, nothing reaches it at the computer's network address, and the
  caution under Reach It from Another Computer says why a password comes first.

- **Docs — Install with Docker matches the image.** The last start line names the volume, the
  paragraph about publishing on IPv6 is gone, the `stop_grace_period` row says that the 45 seconds
  cover Tabularr's 30-second wait for tasks and its shutdown, and the sample `stat` output matches
  the compose file's account.

- **Docs — Sign In and Secure It edits a Docker install's settings inside its volume,** which the
  Docker guide makes, by copying `config.json` out and back with `docker cp`, and says that *Local
  Network Only* needs a password on *In My Windows Account* and in the Mac app as well.

- **Docs — Behind a Reverse Proxy tells Arch Linux's nginx to read its `conf.d` folder,** with the
  `include` line its `nginx.conf` lacks.
- **Docs — The guides on connections, your library, tasks, and scripts say what the app does.**
  The field tables for Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby now list *Enabled* and
  *Use SSL*, the Plex permissions are listed in the dialog's order, and the Sonarr page gains the
  address for a container on host networking. The Sonarr page gave the wrong reason why the
  rename tasks skip music: Lidarr has file names to offer, and the tasks work on Sonarr and Radarr
  titles only. TVDB and TMDB said where the credits are, which is Settings, About, and gave an old
  time for a full refetch. The triggers page now names the wizard's third choice, for a script or
  another app, and says that a new Webhook in Sonarr starts with every event checked. Libraries on
  network storage wrote a Windows share with one backslash, Add a library mentions the optional
  *Description* and *Move to Library…*, and Scan and update lists *Inactive*, the fourth value of
  the *Watch* column. Dry runs names the *Deferred* and *All* tabs, Schedules names *Monitor for
  Changes*, Notifications marks each event's name, and Your first API call shows all three tasks
  the search for `release` finds, under a tab named Linux and macOS.
- **Desktop — The Mac app checks the server's signature as strictly as macOS's own codesign does.**
  A server program whose file holds anything its signature does not cover is refused like a
  program that Tabularr did not sign, and the start screen names it.

- **Desktop — Tabularr refuses a launch whose arguments are not text, and says so.** A first
  launch with such an argument showed nothing and ended at once, on every system, and now it shows
  the message that names the argument, as it does for any option it does not know. On Windows, a
  message that hands the open app arguments that are not text no longer opens a window, as on a Mac
  and on Linux.

- **Desktop — On a Mac, a later launch of Tabularr is answered even while another program holds
  its way in.** The open app reads each later launch for at most five seconds and refuses one
  longer than any launch can be, so a program that connects to it and keeps sending can no longer
  keep every later launch from bringing Tabularr to the front.

- **Desktop — The Linux start screen calls a program another copy of Tabularr only when it runs the
  package's own file.** A program of your account that runs its own file where its own view of the
  folders puts the package's path is now called another program, as any other program of the
  account is.

- **Deploy — A release's Homebrew server is signed by the same team as its Mac app.** The release
  check reads each Mac signature's team from its Developer ID certificate, and refuses a Homebrew
  tarball signed by another team than the Mac app's disk image, because the Mac app would refuse
  that server.

- **Docs — The manual's Media Table and Settings pages say what the app does.** Schedules said the
  scheduler rules were on System Schedules, which are on Settings, Tasks. Filters and Title Tags
  named a General source the column picker calls Container. The media panel page said Settings,
  Status credits TMDB and TVDB, which Settings, About does, and Compare providers named the
  Episodes area, now Episode Matching. File Naming read as if the version tag were on by default,
  the Database pitfall named a button *Optimize*, which is *Optimize Databases*, General gave
  Stable as an update channel, and Triggers said to paste a password where the calling app takes
  the token in its Password field. The Keyboard page now lists *Copy Rows as Text*, and Media
  Tools says how a Mac gets its tools and where `config.json` is.
- **Docs — Seven task pages of the manual give the right names and examples.** Find Mixed Audio
  Language quotes the line the task writes, Find Renamed Title Folders filters on `ID changed`,
  Add Titles Back to Media Manager names the *Files to List* option, Fix AAC 5.1 Channel Layout's
  second example uses a layout the task fixes at its defaults, Rename from MediaInfo's first
  example names the *Language-Tag Folders* it needs, Fix Subtitle Files' French example is in
  French, and Convert Embedded VTT to SRT shows its own VTT track.
- **Backup — Backup History shows a backup while it runs.** While Back Up Database ran, the list on
  the Backups page of Settings left the backup out until its file was written, so a person who
  reloaded the page saw the previous backup on top and could take it for the new one. The running
  backup now shows on top as Creating, also when another tab or a schedule started it, and the
  list changes it to Created by itself when it finishes.

- **Backup — A download manager can save a backup.** Internet Download Manager and other download
  managers fetch a file again a moment after the browser, often in several parts at once, and each
  of those requests was refused, because the address of a backup download opened the file only
  once. The address now opens the file for every request of the signed-in browser that asked for
  it during its minute, so a download manager and a resumed download save the whole file, while it
  still opens only that backup, only for that browser, and only after the password check.

- **Desktop — On KDE Plasma, opening Tabularr again brings its open window to the front.** A second
  launch from the application menu or from a terminal left the window behind the one in front and
  only marked its button in the taskbar, because the window was raised without the launch's
  activation. The later launch now hands its activation to the running window, which raises
  itself with it, as GNOME and the Mac already did.

- **Desktop — The search box keeps its room in a narrow desktop window with large counts.** In a
  window about 1024 pixels wide with a count in the thousands on every page in the top bar, the
  search box shrank below 280 pixels once every other control had given way. Back, Forward, and
  Reload now leave the top bar last, as they do in a window under 960 pixels, and Alt+Left,
  Alt+Right, and F5 still go back, go forward, and reload.
- **UI — A group of Episode Matching lists the series it counts while Tabularr regroups many
  series.** Just after a connection was turned on or off, or during a first scan, a group counted
  the series it held before while its list left out each series that had moved, so Ready to Switch
  could count 135 series and say that no series was in the group. The list now holds the series
  the count counts until the background runner has stored the new groups.
- **Connections — A card names the order a Plex library follows right after a first scan.**
  Tabularr read a library's default order only when it read every library of the Plex server, which
  a first scan and a scan of selected folders don't do, so a card said only *the library's default
  order* until the next such reading. A first scan and a scan of selected folders now read the
  default order of each Plex library of shows they reach whose order Tabularr does not know yet, one
  request a library, so a later scan asks nothing new. Reading a series in Set Episode Order in Plex
  stores the order of each library that holds it too.

- **UI — The button that copies a title shows wherever the pointer is beside the title.** On the
  detail band of the Media page, the copy button showed only while the pointer was on the title's
  words, so moving the pointer to the empty space where the button appears hid it again. The whole
  space from the title to its alternate titles icon, or to the end of the title's line when it has
  none, now shows the button, and focusing the button with the keyboard shows it as before.

- **UI — A provider's credit stays readable under the pointer.** The link in a *Candidates from
  TheTVDB* or *Metadata from TheTVDB* line, on Metadata Matches, Compare Providers, and the detail
  panel, took the accent color under the pointer and disappeared into the band over artwork. It now
  keeps the text color and is underlined.
- **UI — The Share dialog of a preset gives a too-large preset's message a line of its own.** "The
  preset is too large to carry in an address" stood in a narrow column beside the buttons, where it
  took many lines, and now takes the dialog's width under its other text, in two lines at most. The
  note under the checks, "Continue opens the website's form in a new tab", keeps the gap the
  dialog's fields keep, where it touched the checks before.
- **Tasks — "Task queued" after Run on the Run Task dialog shows in the corner of the window.**
  The message no longer appears at the top left of the window, over the task monitor's header,
  or moves while the task monitor loads. A message pinned beside a button that is then hidden or
  replaced moves to the corner too, rather than staying where the button was.
- **Deploy — A command run on a data root that no Tabularr of its own serves sends nothing to
  another Tabularr on the same computer.** A command such as `bin/migrate.php` on a development
  data root or on a copy of a database published its live updates to port 7676, the port of the
  Tabularr installed on that computer, which refused them, and its background runner asked that
  Tabularr's workers to release memory. Both now use only the port of the server the data root's
  own rendered Caddyfile names, and a data root without one publishes nothing unless
  `MERCURE_HUB_URL` names a hub.
- **Docs — The settings and style guides name the color tokens the stylesheets define.**
  `docs/SETTINGS_UI.md` named `--accent-10`, `--border-color`, and `--border-color-subtle`, and
  the style guide's token table named `--warning-text-muted`, none of which exists. A test now
  fails when a topic doc names a CSS custom property that no stylesheet, script, or view defines
  or reads.
- **Internal — The visual suite's Setup tests finish on Windows.** The suite's fixture server
  starts PHP with FFI on, as the preview server does, so a page no longer asks PowerShell for the
  machine's memory twice, which made each page take over a second and every test of
  `setup-titles.spec.js` pass its time limit. Those tests, which open nine pages each, also get the
  time of three tests.

- **Desktop — The Linux start screen calls a program another copy of Tabularr only when it is.**
  When a program of your own account holds Tabularr's port, the start screen says another copy of
  Tabularr holds it only when that program is the package's own FrankenPHP, and calls any other
  program another program, even one that is also named frankenphp. Each program stands on a line of
  its own.

- **Desktop — On Windows a later launch reaches the open Tabularr whole.** An argument that holds a
  `|` arrives as one argument, where it arrived as two, and a launch made while Tabularr was still
  opening waits for it and opens its window there, rather than exiting with nothing opened.

- **Settings — Below 960 pixels a section's buttons stand under its description.** On a window
  narrower than 960 pixels, the buttons in the header of a section, such as *Measure Now* under
  *Storage* on *Settings*, *Status*, stood in the middle of the header. They now stand on a line of
  their own under the description, lined up with its text.

- **Connections — Moving the webhooks to a new port waits long enough for a slow Sonarr, Radarr, or
  Lidarr.** Moving a webhook reads the app five times and sends two tests, which can take up to
  105 seconds, but the step's time limit allowed for four reads, so a slow app could have the
  step ended before it answered. The limit now allows for all five reads.
- **Settings — The tag dialogs show no color or icon that nobody chose.** The sync settings of a
  connection on *Settings*, *Title Tags* showed violet and the tag icon as selected while *New Tag
  Color* and *New Tag Icon* said *None*, *Random*, or *Follow Group*, and a color or an icon you
  selected stayed marked after you chose one of those again. The grids now show a selection only
  while *Color* or *Icon* is chosen, and choosing another option clears it, so a save stores no
  color or icon. *New Tag* starts with no color, *Set Appearance* shows no color under *Choose*
  until you select one, and *No Color* beside *Custom Color…* removes a color as *No Icon* removes
  an icon. Editing a tag still shows its saved color.

- **Settings — The files of a path moved to another library are moved with it after a restart.**
  Move to Library on Settings, Libraries answers first and then points the files under the path at
  the library they joined. When Tabularr stopped in between, as at a restart of its service, those
  files stayed in the library they left on the Media page and in its figures until a scan was
  started from the page. The next start of Tabularr now points them at their library.

- **Settings — Two changes to the libraries saved at the same moment are both kept.**
  When Settings, Libraries was open in two browser tabs, or on two computers, and a change was
  saved in each at nearly the same moment, such as a path moved with Move to Library in one and
  another path moved in the other, both pages said that their change was saved, but the later save
  put back what the earlier one had changed. A save now waits for one that is under way and starts
  from the libraries it saved.
- **Backup — The Posters view shows the restored files right after a restore.** A Posters view, a
  Folder view, or a sort that was open when a backup was restored could show the titles of the
  replaced database for up to five minutes, when the restored files happened to give the same
  stamp. A restore now moves every library's stamp past any the replaced database reached, so the
  next page reads the restored files.

- **Desktop — On Windows, the start screen names the program that holds Tabularr's port now.** When
  that program ended and another one took the port while the start screen was open, the screen kept
  naming the first one. It now reads the report again while it waits and names each new program.
- **Deploy — On Windows, a request never finds the file of trusted roots missing while Tabularr
  writes it again.** Windows PowerShell removed the old file before it moved the new one into its
  place, so a request or a live page update that started in that moment failed its secure
  connection. The new file now replaces the old one in a single step.
- **Security — A picture your browser kept keeps its own protections when Tabularr says it has not
  changed.** That answer carried the policy of a page, which the browser then kept with the picture
  in place of the stricter policy the picture was served with.
- **Security — A folder path with a NUL byte encoded twice is refused.** The folder events, the
  detail panel's folder reads, and a tree row's folder decode the path they are given once more,
  after the check every request goes through, so a NUL byte encoded twice reached them as a real
  NUL. Each now checks the text it decodes, refuses it, and writes a line to the log, as the
  request's own check does.

- **Backup — A backup whose settings or jobs hold a backslash followed by the text u0000 can be
  restored.** A restore refuses a backup that holds a path with a NUL byte, which JSON writes as
  `\u0000`, and it also refused a backup whose path held a backslash followed by the letters u0000,
  which holds no such byte. It now counts the backslashes before each match and refuses only the
  real byte.
- **Library — Deep Scan & Update leaves an unchanged NFO file alone where its values are not
  read.** In a library path that does not read NFO files, Tabularr still notes a file it wrote that
  somebody changed, and every Deep Scan & Update wrote that file's record again and counted it as
  corrected, thousands of files on a large library in each run. Such a file is now written and counted
  only when its content changed. The first Deep Scan & Update after the update writes each one
  once more.
- **Performance — An update that changes the database opens Tabularr again sooner.** Before it
  changes the database, an update copies it and checks the copy, and it then compressed the copy
  too while Tabularr showed its update page, which took minutes for a large database. Tabularr now
  compresses that backup once the update has finished and its pages are open again. The backup is
  still made and checked before the update changes anything.
- **Performance — Moving a large library path to another library no longer holds up other
  changes.** After *Move to Library…* answers, Tabularr points every file under the path at its
  new library, and it did that in one write, so another change made meanwhile, such as a setting
  saved or a task started, waited for the whole write, which takes seconds for a path that holds a
  large share of a library. It now writes the files in parts of at most 500 folders, and such a
  change waits at most about 0.3 seconds.
- **Library — The progress bar times the Lidarr step by how fast that Lidarr answers.** A scan
  that found new albums, or had albums to read again from Lidarr, priced that step at the pace
  of a Lidarr with thousands of artists, so on a small Lidarr the bar ran far behind the time
  and then jumped to the end: 46 new albums were priced at 3.3 seconds and took half a second.
  Each scan that reads a Lidarr connection's artists now measures that connection's own pace,
  per artist, per album, and for its artist list, and the next scan's bar uses it. A connection
  that has no earlier scan keeps the old estimate.
- **Library — The progress bar of Deep Scan & Update keeps to the time while TMDB and TheTVDB are
  asked again.** Deep Scan & Update asks TMDB and TheTVDB about every movie and series in its
  scope, but its bar priced those steps by the new titles the file scan found, which in a library
  with nothing new is none. Over a large library of movies the bar read about half when the file
  scan ended and then crept to 98% for the rest of the run, most of its time. The bar now prices
  each of those steps by every title in scope and the requests each title takes.
- **Library — The progress bar of Deep Scan & Update no longer waits at 99% while the merge catches
  up.** A connection turned on or off leaves every title it touches owing a merge, and the next
  scan pays those merges after its own, but the bar priced none of them. On a lab guest running the
  package, a Deep Scan & Update of two series folders whose copy owed about 69,500 merges held the
  bar at 99% for about 110 seconds. The bar now counts the owed merges into the merge step and
  prices a merge by what the providers changed and by the files of each changed title, so on the
  same run it climbed from 70% to 99% through those seconds.
- **Library — The progress bar of a scan with no media server no longer waits on the check for
  unlisted files.** That check was priced at 3.7 seconds whatever it opened, which is what it takes
  when it asks three media servers, so a Music scan with Lidarr and no media server read 42% when
  the check began and then jumped, though the check took 5 ms on that lab guest. It is now priced
  at 1.23 seconds for each media server the scan reads.
- **Library — A sidecar renamed with its video takes the place of a record whose file is gone.**
  When Rename Files in Media Manager or Rename Temporary Episode Names ran again on an episode or a
  movie, or a run that was stopped before it finished was carried on, a sidecar such as an `.edl`
  or a subtitle could land on a name that the library still listed for a file that was no longer
  there. The library now sets that record aside as missing, as a library scan does, and the
  sidecar's own record follows it to the new name with its MediaInfo, so the next scan finds
  nothing missing. When the file at the new name is the one the library lists there, both records
  stay for the next library scan, as before.
- **Performance — TMDB and TheTVDB are read at the whole 20 requests a second.** A provider pass
  sends its requests in batches, and two batches of 12 never fit one second under the limit of 20,
  so every pass, those of Scan & Update and Deep Scan & Update included, sent 12 requests a second.
  A pass now sends batches of 10, so a Deep Scan & Update checks a library of 35,000 movies against
  each provider in about 30 minutes rather than 47.

- **UI — A media manager column in the Media Table is read for each file by the file's own
  manager.** While one media manager can be used and another one is turned on but cannot be,
  because its API key or address is blank, the other manager's files take no style marks and match
  no filter condition from what it stored earlier, and a notice above the table names it, as in
  "Not connected: Sonarr. The styles on the media manager columns mark none of its files." The
  files of the manager that can be used keep their marks, and a style and a filter read the same
  values.
- **UI — *Set Episode Order in Plex* counts the episodes of the library it shows.** For a series
  in two libraries, the filters over the list counted both libraries' episodes, such as *All 46*
  over a list of 23. Each filter now counts the library chosen beside it, and its count changes with
  that choice.

- **UI — The library header on the Media page keeps Explore Library at its top right when it shows
  no posters.** A library with no file yet, or with nothing on its shelf, drew *Recently added* and
  *Explore Library* halfway down the header, and started the recent line in the middle of it. They
  now sit at the top right, with the recent line right after the library's name, as they do over a
  shelf of posters.

- **Internal — The container image passes its install check again.** The check's artifact row
  expects the status line sender the image keeps on purpose, and its PUID and PGID rows turn on
  Merge and Split Cues, which Merge Duplicate Cues needs, so the three rows no longer fail an image
  that writes into its media correctly.
- **Tasks — Edit Tracks changes the flags and names of a track with no track UID in place.** An
  MKV file whose tracks carry no UID, such as one written by an old muxer, used to be copied whole
  to change a track's *Default* or *Forced* flag or its name, which took as long as a conversion
  and failed when the disk had no room for a second copy. Tabularr now addresses such a track by
  its number in the file and edits it where it is, as it already did for a track with a UID, and
  File History can still undo the edit.

- **Tasks — A second run of the same Edit Tracks preset that starts while the first is still
  planning no longer fails with "other tracks".** When a schedule and a trigger start the same
  preset a moment apart, the second run made its plan before the first edited the file, then found
  tracks it did not expect. Each run now looks at the file again just before it edits it, and skips
  a file a run since its plan already changed, with the reason the task monitor gives for a preset
  that changes a file only once.

- **Tasks — A run started for a file or folder whose name ends in a space finds it.** A script, a
  trigger, or *Run Task* that named such a path had the space cut off, so the run looked for a
  name that does not exist and found no file. Only the line break at the end of a pasted path is
  removed now.

- **Processing — A subtitle file that is rewritten no longer keeps the cached facts of its older
  versions.** Each time a subtitle file changed, the facts New Subtitles compares were stored for
  the new version while the rows of every earlier version stayed in the runtime database until
  the night's maintenance. Storing a new version now deletes the rows of the file's other
  versions, and their comparisons with it.

- **Connections — A restart of the background runner no longer makes New Subtitles ask a failing
  Bazarr again at once.** After a pass in which Bazarr answered nothing, Tabularr leaves it alone
  for five minutes, and the row's tooltip says when it last tried. That time was kept only in the
  runner's memory, so a restart within the five minutes asked again straight away and the tooltip
  lost the time. It is now kept in the runtime database until a pass stores an answer.

- **Performance — Pages are fast right after an update, without a restart.** The web workers that
  showed the "Updating" page kept the database statistics they read before the update, so after an
  update from 0.1.0-beta on a large library a file's detail panel in the Flat view took 7 to 25
  seconds, and some reached the 15-second limit, until Tabularr restarted. The update now tells
  every open connection to read the statistics it wrote, and the panel opens in under a quarter of
  a second.
- **Library — A title split by two scans gives its confirmed match to neither part.** When a new
  library inside a removed one split a title into two, and one scan was stopped or the two halves
  were scanned apart, the last part a scan relinked took the whole title's TMDB or TheTVDB record,
  the match a person confirmed, and the media server's row. A part now takes them only when it
  holds every file of the title, as when one scan relinks them all.
- **Backup — Counts are right after a restore.** A restored backup could reach again a count of
  changes that the replaced database had already passed, and a stored count of the replaced
  database, such as the moved titles that wait for a decision, then showed until a later write.
  The restore now moves the restored database's counts past every count the replaced one reached.
- **UI — The feedback website's notice of one message says "Read it in the Inbox:".** It said
  "Read them" for one message too.
- **Backup — A restore refuses a backup that holds a path with a NUL byte anywhere.** A restore
  read only the columns a library move rewrites, so a backup whose settings snapshot, waiting
  tasks, token path mappings, scripts, or list of backups held such a path was restored, and its
  libraries were written into the settings file. Every column of the database that holds a path or
  a file name is now read, and such a backup is refused with nothing changed.
- **Backup — A backup keeps the copy that a restore still running is using.** A backup, such as the
  scheduled one, deleted the copy of a backup that a restore had put beside the database once the
  copy was an hour old, even while that restore still ran. It now deletes only a copy that no
  running restore holds, which is one a stopped restore left.
- **Backup — The restore offer and Setup's downgrade check name the folder a waiting backup is
  in.** When an update left its backup waiting in the `.backup-working` folder beside the database,
  because the backup folder is on another disk, the page of an older version that offers to restore
  it and Setup's message on Windows both said it was in the backup folder. Both now name the folder
  it is in.
- **Library — A video's `.trickplay` folder and its folder in `Subs` follow it in every task that
  renames or moves it.** Rename Files, Rename from Template, Rename Files in Media Manager, Rename
  Temporary Episode Names, Shorten Long Filenames, Rename from MediaInfo, Replace Special Characters
  in Filenames, Move Files, and the tasks that install a new version of a file under a new name now
  take the folder named after the video with `.trickplay` after it, and the folder named after the
  video inside `Subs`, as Rename to Episode Order did, so a rename no longer leaves Jellyfin's seek
  previews or a release's subtitles under a name no video has. Move Files takes them only to a
  folder on the same disk, because a folder is only ever renamed, and the next run of a task that
  changes files renames a folder a stopped run left behind. A run no longer lists the files inside
  those folders as files of its own, which it then reported as not found once the folder had moved.
- **Library — After Rename Files in Media Manager, the library follows the files Sonarr or Radarr
  renamed itself.** Sonarr renames every file named after the video that it knows of, such as a
  subtitle, an EDL file, and a thumbnail, and the library kept those files at their old names until
  the next library scan, which counted each one as missing. Their library rows now follow them as
  soon as Sonarr or Radarr answers.
- **Library — Two runs that start at once after a stopped rename no longer take each other's
  subtitles as files of their own.** A run that finds the subtitles and other files of a stopped
  run being moved by another run, or still waiting for a later run, leaves them out of its own
  files, so it never renames one under the old name of its video.
- **Library — A dry run after a stopped rename shows the files beside the video as the real run
  would leave them.** It names in its log each file the real run would move beside its video
  first, and leaves those files out of its own list, rather than treating a thumbnail or a subtitle
  that waits at the old name as a file of its own with a name the real run would not give it.
- **Library — The run that finishes a stopped rename tells the media servers and the open Media
  Table.** With Ask Connections to Rescan on, the media servers are asked to read the folder of the
  video and its subtitles, as a finished rename asks them, so they no longer show the files at the
  old name until their own scan, and an open Media Table shows the new names at once.
- **Library — A rename task that fails partway no longer leaves its subtitles waiting for its worker
  to end.** When a task stops with an error between writing down a video's subtitles and other files
  and moving them, it hands them to the next run of a task that changes files at once, or forgets
  them when the video never moved, rather than leaving them under a worker that may run other tasks
  for a long time.

- **Backup — The next start deletes the copy of a backup that a stopped restore left.** A restore
  that was stopped after it copied the backup beside the database, such as by a power cut or a
  killed process, left a file named like `tabularr.db.restore-<hex>.tmp`, the size of the whole
  database, until the next restore or backup an hour later. The next start of Tabularr now deletes
  it, and never a copy that a running restore still uses.
- **UI — The log line of a task's popover wraps between words.** In the popover a running task's
  chip opens, a narrow popover broke a word of the log line in the middle, as "r" and "eads". The
  line now wraps between words, and a word wider than the popover ends in an ellipsis.
- **Processing — The timing line of another cue left inside a cue's text is removed, not
  wrapped.** A subtitle whose blocks were malformed can hold the number and timing of another cue
  in a cue's text, such as `299 00:15: 00:15:14,145`. *Fix* wrapped the line as a long one, and New
  Subtitles showed it as *Long lines*. The new text correction *Remove Malformed Timing Lines*, on
  by default in the Clean and Fix tasks, removes the number and the timing before any line is
  wrapped or measured, so New Subtitles counts such a cue as a *Text error* and *Fix* proposes no
  wrap for it. A cue that only mentions a time or a number, such as "Meet me at 10:30" or "Room
  299", keeps its text.
- **Performance — An update that adds an index no longer slows metadata merges until that night's
  maintenance.** The database upgrade analyzes each table that gained an index, so the merge a
  scan runs for each title it changed plans from true figures at once. On a large library whose
  upgrade added 13 indexes, merging one title took about two minutes until Prune History and
  Logs ran, and now takes under a second.

- **Backup — A restore from *This Data Comes from a Newer Version* that is stopped partway no longer
  leaves Tabularr without a database.** A power cut or a killed process between moving the newer
  database aside and putting the backup in its place left no database, and the next start showed
  *The database is missing*. The restore now records each step first, so the next start either
  finishes it, with the newer databases kept beside the restored one, or puts the newer databases
  back and offers the backup again.
- **Deploy — Windows Setup names the same backup the older version offers when you install it over
  newer data.** Setup's question could name a backup from a version too old for the one being
  installed, or say there was none while a backup made before the update still waited beside the
  database because the backup folder is on another disk.
- **Backup — Retention Count keeps the backup that an older version offers to restore.** Of the
  backups made before an update, Tabularr kept the one with the newest row, so a backup you named
  by hand like one, with an older date in its name, took its place and the offered backup could be
  deleted. It now keeps the newest by the date in its name, as the offer picks it.
- **Library — The scan's progress bar no longer runs ahead while MediaInfo reads files from a slow
  network share.** After a slow walk of the folders, the bar priced each fast MediaInfo read at a
  ninth of a full read, but over a slow share a fast read waits on the network as long as a full
  one, so the bar reached 89% at 70% of the scan's time. It now counts those reads as full reads,
  and a scan of a fast disk keeps its pace.
- **Performance — Metadata Matches opens at once after a restart and while a library scan runs.**
  The counts that the Metadata Matches pages, their Matches list, and the top bar's Matches count
  show were kept in the memory of each of Tabularr's web workers, so after a restart, and after each
  write a library scan made, every worker counted them again, which took 1.5 to 2.9 seconds a page
  on a large library, and a page whose Matches list then refreshed in another worker took about 5
  seconds in all. The counts are now stored once for every worker and counted again by the task
  that changed what they count as it ends, or by your own decision as you make it. While a scan
  runs, the pages show the counts from before it until it ends. The counts also read two new
  indexes, so the episodes each media server shows add up in a few milliseconds instead of more
  than a second.
- **Backup — Tabularr no longer stays on *Database from a newer release* once the database reads
  again.** When the record of the last database update said a newer version wrote the database
  while the database itself was one this version reads, every page answered that the database comes
  from a newer release until Tabularr was restarted. The next request now finds the record wrong,
  clears it, and opens the database.
- **UI — The video preview no longer says "This browser draws them" beside the badge that says
  this browser could not draw the subtitles.** When the browser cannot draw a bitmap subtitle
  track, the Bitmap Subtitles hint is hidden while the badge shows the error, and it shows again
  once another track draws.
- **Library — A movie collection's folder split into a title per film no longer gives every film
  the TMDB or TVDB match you confirmed for the collection.** A match you confirmed on the Metadata
  Matches page, and a title you marked as not on TMDB or TVDB there, now go to a new title only
  when all of the old title's files went to that one title, as the matches TMDB and TVDB found do,
  so TMDB and TVDB search for each film. Hiding a title and the episode order you chose still go to
  every new title.
- **Library — A movie collection's folder split into a title per film no longer gives every film
  the collection's TMDB or TVDB match.** When a library added inside a removed library's folder
  makes a title of each folder one level deeper, the new titles take the old title's matches. A
  TMDB or TVDB match names one show or film, so a new title now takes it only when all of the old
  title's files went to that one title, and TMDB and TVDB search for each film otherwise.
- **Library — A Library Scan that stops before the new titles take an old title's matches leaves
  them to the next scan.** The new titles used to stay without the old title's tags, choices, and
  matches when the scan was stopped, or the computer shut down, between placing the files in their
  new titles and passing the matches on, and no later scan passed them on. Each scan now writes
  down which files it moved, so the next scan passes the matches on before it reads the
  connections. Files a scan found changed while it ran pass the matches on too.
- **Library — The cast a title shows comes from its first provider in Metadata Priority also when
  the saved order lacks TMDB or TVDB.** A saved Metadata Priority that did not list both providers
  ranked them in their built-in order for the cast, while the title's name and poster came from the
  provider the merge put first, so a title could show TVDB's cast beside TMDB's name. The cast now
  follows the order the merge uses.
- **Connections — A path with a NUL byte that a connection sends is logged wherever Tabularr leaves
  it out.** Plex, Jellyfin, Emby, Bazarr, Tdarr, Lidarr, and the other connections already mapped such
  a path to no file, because no file name can hold the byte, but most of them left it out without a
  word. Each now writes one Warning on the Events page for each such path, with the byte shown as
  `\0`. Playing, streaming, or downloading a file whose stored path holds the byte now answers that the
  file is not on disk before asking the disk, and logs the same Warning.
- **Backup — A backup that holds a path with a NUL byte is not restored.** No file name can hold
  the byte, and a restore cannot leave out one file of a backup, so Restore on Settings → Backups,
  the recovery at startup, and the offer to restore an older version's backup now refuse such a
  backup before it replaces the database, name where the paths are, and change nothing. A backup
  Tabularr made holds no such path unless a connection sent one before Tabularr refused them.
- **Security — A path with a NUL byte is refused where Tabularr takes it in.** A request, a file
  imported with Import from File, a settings file, the online presets, and a command line's
  `--option` can each carry a path or a name that holds a NUL byte, which no file name can hold.
  Tabularr now leaves such a text out where it takes it in, goes on with the rest, and writes a
  Warning on the Events page that says where the text came from, with the byte shown as `\0`. A
  settings file, config.json, that holds such a setting is refused as one that cannot be read, and
  the message names the setting to correct.
- **Desktop — The folder picker of the desktop app is titled "Choose a folder".** The picker that
  the folder button beside a path field opens, as in Add Library Path, was titled "Choose
  directory", with no article and with a word the operating system's own picker does not use.
- **UI — The video preview draws DVB subtitles, and the Bitmap Subtitles badge says why when
  this browser cannot draw a track.** A DVB subtitle track drew nothing in the browser renderer,
  because the renderer cannot read DVB from the Matroska stream Tabularr sent it. Tabularr now
  sends a DVB track in the layout the renderer reads. When the renderer cannot read a track, or
  the track holds no picture, the badge beside Bitmap Subtitles now gives the reason and suggests
  *Burn in at 480p* or *Burn in at Full Quality*, where it said "Drawn by this browser". After a
  seek back to a moment between two VobSub subtitles, the later subtitle no longer stays on screen.
- **Library — The scan bar keeps to the time on a slow network share.** On a share slow enough
  that the file walk took 4.5 times its estimate, the bar read 89% when the walk ended at a fifth
  of the scan's time and then crept through the MediaInfo step. A walk that runs one and a half
  times or more slower than its estimate now makes the MediaInfo step's estimate slower by the same
  factor, up to four times, so the same scan read 64% when its walk ended.

- **Library — After a metadata provider is turned on, later Library Scans reach every title it
  still owes.** A plain Library Scan asks the provider about at most 1,000 of the titles it still
  owes, the ones that waited longest first. A title it could not answer, such as one no source
  gives an ID for while Match Titles by Name is off, kept its place at the front, so once 1,000
  such titles waited there, every later scan asked about the same titles and never reached the
  rest. A title a scan could not answer now goes to the back, so the next scan reaches the titles
  behind it.
- **Security — A trigger's token goes to Bazarr only at an address that leads to this Tabularr.**
  Bazarr sends no test message, so before Setup's Automation step or Set in Bazarr in the trigger
  wizard writes Bazarr's webhook, Tabularr sends its own check message to the address and writes the
  webhook only when it received that message itself. A mistyped address gets no token, and the step
  says why. Deleting a Bazarr trigger now says that Bazarr's webhook still calls it and where to
  clear it in Bazarr, because Tabularr leaves Bazarr's one webhook as it is.
- **UI — The list of what Setup adds under an app shows the new trigger's own URL as soon as its
  save ends**, instead of a placeholder for its ID until the page is reloaded. A page drawn while a
  webhook job writes its result no longer shows the run as missing for a moment, and a job that
  starts more than a minute late ends without asking its app, so it never asks the app beside a
  newer save.
- **Deploy — Deleting the data root on Windows when Tabularr is uninstalled also deletes the
  receipts of the address check**, which it used to keep and list as a folder that is not
  Tabularr's.
- **Security — A trigger's token goes to Sonarr, Radarr, or Lidarr only after this Tabularr received
  the app's test message at that address.** Setup's Automation step, Add to Sonarr in the trigger
  wizard, and Update Webhooks on Settings, Status ask the app to send a test with a check code first,
  and the app reports that test as passed when any server answers it, so an address where a server
  other than Tabularr answers every request now reads as a server that did not answer as Tabularr, and
  gets no token and no webhook.
- **Library — Keep Both on a moved title stays kept, and a moved title a scan finds stays offered,
  when another page counts the moved titles at the same moment.** The count could write over a
  decision made or a pair found while it read, so a kept pair came back on the Moved Titles view of
  the Metadata Matches page with buttons that both said it was no longer offered, or a new pair was
  never offered. The count now writes only when nothing it read has changed, and the next page counts
  again otherwise.
- **Performance — Every page answers a few milliseconds sooner on a library with many folders bound
  to a media manager.** Each stored count a page shows read every table's change count again, which
  took about a millisecond each time and twenty times a page with twenty library folders bound to
  Sonarr, Radarr, or Lidarr. The change counts are now read again only when something could have
  changed them.
- **Library — A title that both TheTVDB and TMDB give a cast keeps both casts, and a Deep Scan &
  Update no longer writes them again every time.** Each provider replaces only the cast it gave, so a
  second Deep Scan & Update of a title that did not change writes no credit. The title shows the cast
  of its first provider in Metadata Priority, or of the next provider when the first has no cast.
- **Deploy — A root certificate removed from Windows stops being trusted within a minute.** The
  file of trusted roots that an installed Tabularr on Windows reads was written only at a start,
  so a root removed from Windows stayed trusted until the next start, and one added was not trusted
  until then. While Tabularr runs, it now writes the file again within a minute of a change. A
  Windows certificate store that cannot be read is named in a warning in the log, where it was left
  out without a word.
- **Deploy — A root certificate added to or removed from Windows reaches the real-time updates
  within two minutes.** The connection that sends live page updates to a Mercure hub at an https
  address is used for many requests, and it kept the trusted roots it read at its first request for
  24 hours, so a change to the file of trusted roots reached it only a day later. It now reads the
  file again every 60 seconds, as often as Tabularr writes it.
- **Deploy — A Mercure hub whose root certificate was removed from Windows stops being trusted
  within about a minute.** The connection that sends live page updates to a hub at an https
  address stays open and resumes its encrypted session, and neither is checked against the trusted
  roots again, so a hub whose root was removed stayed trusted for as long as Tabularr kept sending.
  Tabularr now opens a new connection to the hub as soon as it writes the change to its file of
  trusted roots, which it does within a minute, and at least every minute, and the new connection
  checks the hub's certificate in full.
- **UI — A VobSub subtitle inside a video shows in the video player.** The player drew nothing for
  a VobSub track when it drew picture subtitles in the browser, because Tabularr sent every picture
  subtitle in the form that holds only PGS subtitles. Tabularr now sends a VobSub track in a
  Matroska file, which the player reads, and sends a PGS track as before.
- **Performance — Folder View opens a filter faster on a large library.** A filter on a file
  extension that few files have, such as srt, opens in a few milliseconds, because it reads only the
  files with that extension rather than every file. A filter with a rule such as Library is TV Shows
  reads only the folders of that library, and on a large library it opens about 15 times faster. A
  filter that matches most of a library, such as Series, opens more than twice as fast the first
  time. The two pages a view opens with are often asked for at the same moment, and one of them now
  waits up to 5 seconds for the other's count rather than counting the same files again.
- **Desktop — Opening the Mac app again brings its window to the front instead of starting a second
  copy.** A second launch handed nothing to the running app when another account on the Mac had
  used Tabularr, so it opened a second window and a second menu bar icon. The Mac app now keeps its
  lock in the account's own temporary folder, and the running app comes to the front.
- **Desktop — The Mac app opened from its disk image says at once to move it to the Applications
  folder.** It showed its moving logo for a minute and a half before it said so, and it now says
  in its first seconds to quit Tabularr, drag it into the Applications folder, and open it from
  there.
- **Security — A visit from this computer that names no port counts as this computer only on port
  80 or 443.** The desktop window and the install summary now write their port, as a browser does,
  so on any other port a Host of `localhost` with no port is a relay's mark, which is what a proxy
  on this computer that passes no X-Forwarded-For sends.
- **UI — Folder View shows its first page before it has counted the files.** On a large library a
  filter that matches many files, such as Series, held the page for seconds while Tabularr counted
  every folder. The page now shows its first rows at once, the footer says that Tabularr is
  counting the files, and the count and the length of the scroll bar fill in when the count is
  ready. The count is kept, so the next time the same view opens it shows the count at once.
- **Deploy — The check of the Mac runtime refuses an extension nobody asked for again.**
  `deploy/macos/check-runtime.php` looked for extensions only among the symbols the program
  exports, which in the PHP 8.6 runtime held one extension of thirty, so a build that carried an
  extension `composer.json` does not name would have passed. It now reads every extension the
  program links, and leaves out only an entry that belongs to one file alone, such as the
  command-line server's.
- **Library — A title left with no file by a new title depth hands its matches to the titles that
  took its files.** When a library is added inside a removed library's folder and makes a title of
  each album folder where the removed library made one of each artist folder, every new album title
  takes the artist title's Lidarr, Sonarr, or Radarr match, its TMDB and TheTVDB matches, its
  choices, and its tags, where the album title holds none of its own. A media server's match moves
  when all the files went to one title. The artist title keeps everything it held, so nothing is
  lost, and the scan's connections still read each new title and replace a copied match with what
  they answer.
- **Library — The progress bar of a scan with connections follows MediaInfo reads that are slower
  than expected.** MediaInfo that reads beside the connections now sizes what is left by its own
  pace, as it already did as a step of its own, so a scan of new files on a slow share no longer
  reads 96% with a third of its time still to go.
- **UI — Every column template's Size column holds a size such as "1,016.31 MB" whole.** Episode Anomalies, Folder
  Review, Music Browser, Playback Summary, Quality Review, Season Consistency, Storage Review, and TV Episode Browser
  give their Size column 110 pixels rather than 100, as Movie Browser does, so the last digits of a size are no
  longer cut. A TV Episode Browser preset that a new install made and nobody changed takes the new width.
- **UI — The tables of Media Server Episodes fit a window of 1280 pixels.** Wrong Episodes and Waiting for Episode
  Matching no longer scroll sideways at 1280 pixels, the File column is wider at 1366 pixels, so more of a long file
  name shows, and in a wide window a long series name such as "My Magic Pet Morphle (2023)" stays on one line.
- **UI — The chevron of a series in Set Episode Order in Plex turns when its episodes open.** The button that shows
  a series' episodes points down while they show and to the right while they are hidden, as other rows that open do.
- **UI — Clean in Edit Subtitles counts the lines a cue loses.** A cue of a notice, a credit, and a request for a
  donation said "The cue holds an ad line, which is removed" although it loses two lines. It now says "two ad lines,
  which are removed", and a cue that loses one line reads as before.
- **Connections — A path that holds a NUL byte no longer stops a sync or a page with an error.**
  Such a path names no file. When Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby sends one, or a
  stored row holds one, Tabularr leaves it out and says so in the log, where PHP 8.6, which Tabularr
  runs on, threw an error at the first check of the disk.
- **Processing — Clean Subtitle Files and Fix Subtitle Files leave a UTF-16 or UTF-32 subtitle that needs
  nothing as it is.** Both tasks write such a subtitle back in its own encoding, but they still counted
  reading it as a change, so Clean Subtitle Files rewrote a clean UTF-16 subtitle and said its encoding
  was converted to UTF-8, and Fix Subtitle Files rewrote one whose cues it kept as they were. Both now
  leave it as they leave the same subtitle in UTF-8, and the subtitle preview still says it is not UTF-8.
- **Desktop — A drag from File Explorer onto the Tabularr window on Windows no longer writes a log
  line that says the page held no drop target.** A drag crosses the window's invisible resize
  border before it reaches the page, and the window took that border for a page that had lost its
  drop target, so nearly every drag wrote the line and registered the targets again. Only a drag
  that really meets a page without a drop target now writes a line.
- **Desktop — Notifications on Windows name Tabularr as their sender from the first start.** A
  notification raised soon after Tabularr was installed named its sender
  `com.tabularr.tabularr.shell` until Windows had indexed the Start menu shortcut. Setup now
  registers the name and the icon for that ID itself. The window that waits for a port another
  program holds says only that Tabularr does not share its port and that the program should be
  closed.
- **Desktop — On a Mac, the Tabularr window trusts a Server installed by Homebrew only in Homebrew's
  own folders.** The window took any program under a folder named `Cellar/tabularr` for a Server
  that Homebrew installed. It now trusts one only under `/opt/homebrew/Cellar/tabularr` and
  `/usr/local/Cellar/tabularr`, the two folders Homebrew installs into.
- **Desktop — On Linux, the start screen says that another copy of Tabularr holds the port when it
  does.** When the program that holds Tabularr's port is a Tabularr Server of the same account, the
  start screen says that another copy of Tabularr is using the port, and that you should open that
  copy or stop it first, in the same words as on a Mac.
- **Deploy — The toolchain record of the Mac runtime names the version of the macOS SDK it was built
  with.** It asks `xcrun` for the version of the macOS SDK by name, and reads the SDK's
  `SDKSettings.json` when `xcrun` names none. On macOS 27.2, whose `xcrun` names no version unless
  it is asked for an SDK by name, the record held no version.
- **Docs — The manual's task pages say what Tabularr does today.** How the scan tasks work counts
  twelve scan tasks and names the steps the task monitor shows. Install Update says how the Mac
  app updates and names its button, Clean Up Tabularr Data names the files its second step
  deletes, Find Unrecorded Trash Files names the Trash Folder setting on the Trash page, and the
  Get Latest from Jellyfin and Emby pages say tags where they said labels. Export Support Database
  says where the `support` folder is on each kind of install and how to copy a file out of it,
  Set Episode Order in Plex says what changed for Plex on December 3, 2026, and Matcher
  Calibration names the option behind each level and explains each name style.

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
