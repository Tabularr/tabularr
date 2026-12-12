# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow the standard in
[docs/VERSIONING.md](docs/VERSIONING.md).

## [Unreleased]

## [0.2.0-beta] - 2026-12-08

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
- **Performance — The update keeps Tabularr closed for about two and a half minutes on a library of
  a million files.** On 1,072,115 files and 4 cores, the Media Table answered 144 seconds after the
  start, 128 of them for the backup the update makes first.

### Added

- **Processing — New Subtitles works out each subtitle's alerts in the background, and each alert
  opens the step that fixes it.**
- **Tasks — Run for Real works while a dry run waits or works.**
- **UI — Metadata Matches' search finds a title by its ID.**
- **UI — The Order tab opens the place on Metadata Matches that lists the series.**
- **Docs — The manual says what the Order tab shows and how to search by an ID.**
- **UI — Compare Episodes ends in Set in Tabularr and Set in Plex.**
- **UI — Set in Tabularr lists every series whose episode order you set.**
- **UI — Your Matches lists every title match you chose.**
- **Tasks — Add Streaming Service Tags removes duplicate service tags.**
- **UI — The Move to Folder and Copy to Folder dialogs show the destination under its field.**
- **UI — A Library Folder column and condition name the folder of a library that holds each file.**
- **Backup — The support exports download from the Logs page.**
- **Backup — Back Up Database shows in Backup History while it runs, and says how far it is.**
- **Backup — A backup that was stopped or that failed stays in Backup History for a day.**
- **Tasks — Run Task's System tiles say what each task changes.**
- **Library — Shorten Long Paths for Windows can shorten the title folder too.**
- **UI — The detail band names every source a title's details came from.**
- **UI — The Media Table has a Metadata Sources column and filter.**
- **Desktop — A launch that asks for another port says which port the open Tabularr keeps.**
- **Tasks — Run Task's folder step has a Libraries list, where checking a library checks all its
  folders.**
- **Tasks — Two library folders with the same name say which library each belongs to.**
- **Settings — Every list of tags on the Title Tags page has one menu for a tag, and a connection's
  Imported list sets each link's direction.**
- **UI — The Templates view of the preset builders links to the page where you share a preset.**
- **Settings — A library path can move to another library while its files stay where they are.**
- **Settings — Each library names the view the Media Table switches to when you pick it.**
- **UI — Every ID on Metadata Matches has a button that copies it.**
- **UI — Metadata Matches marks an ID that its site no longer holds.**
- **UI — The Seasons row of a candidate's Details says how many of your episodes the record holds.**
- **Connections — Plex shows a match you choose on Metadata Matches without a refresh by hand.**
- **Docs — The website sends a manual page's old address to its new one.**
- **Docs — The Mac guides say what macOS asks, where Shut Down is, and show the Mac app as it is
  now.**
- **Docs — The manual says how automatic matching weighs each signal.**
- **Internal — A development install can send TMDB's requests to a stand-in.**
- **Connections — Sync Title Tags reaches Jellyfin and Emby.**
- **Connections — Jellyfin and Emby bring cast and crew with their photos.**
- **Connections — Lock and Unlock Titles and Summaries work in Jellyfin and Emby.**
- **Connections — Set Episode Order works in Jellyfin and Emby.**
- **UI — Episode Matching lists the files whose names hold no episode number.**
- **Docs — The home page shows Set Episode Order in Media Servers, New Subtitles, and Sync to
  Audio.**
- **UI — The New Group and Edit Group dialogs on the Title Tags page show what the group will look
  like.**
- **UI — A tag can be dragged onto a group from every view of the Title Tags page that lists tags.**
- **Tasks — Staged Files lists the subtitle files a split cut for each part.**
- **Settings — The Web Server section says how many web workers and PHP threads Tabularr is running
  now.**
- **Processing — Tabularr can read the audio of a video for a subtitle check.**
- **Processing — The speech is read from the audio track in the original language.**
- **Processing — Each video's speech profile is kept, so its audio is read only once.**
- **Processing — Read Audio for Subtitle Checks reads the audio a check asks for in the
  background.**
- **Processing — Tabularr can line a subtitle up with the audio of its video.**
- **Processing — A subtitle sync can move each stretch of a subtitle by its own offset and speed.**
- **UI — New Subtitles checks a subtitle against the audio of its video.**
- **UI — Edit Subtitles has a Sync to Audio step.**
- **Settings — Check New Subtitles Against the Audio.**
- **Performance — The audio of a video is read at low priority.**
- **Settings — Subtitles from Bazarr can be checked and synced to the audio.**
- **Tasks — Retime Subtitle Files and Retime Embedded Subtitles can sync to the audio.**
- **Connections — Rename from MediaInfo gives a renamed file its new quality in Sonarr or Radarr.**
- **UI — A click on a task's chip in the media table says what the task did to that file.**
- **UI — A filter on a year can count back from this year.**
- **UI — Compare Episodes sets the order in every media server that holds the series.**
- **Settings — Specials Shown as Another Episode lists the specials a media server shows wrong.**
- **Tasks — Fetch Other Orders fetches the episode orders of the whole library.**
- **Tasks — Find Tracks Longer Than Video can compare audio or subtitles alone.**
- **UI — New Subtitles says May be forced on a subtitle with so few lines that it may be a forced
  subtitle nobody marked as one.**
- **UI — New Subtitles says Lines missing on a subtitle with no lines for a minute or more where
  another subtitle of the same video in its language has many.**
- **Docs — The website's home page has a section on the tracks inside each file.**
- **UI — Sync to Audio says how sure it is in a word.**
- **UI — The strip of Sync to Audio plays the video and finds the line.**
- **Processing — Sync to Audio keeps every line.**
- **UI — Sync to Audio says how much of the audio it has read.**
- **Settings — Check New Subtitles Against the Audio says what a check costs.**
- **Tasks — A script task can mark itself as reading connections.**
- **UI — Each change label of a row in Fix says what changed the cue.**
- **UI — Label in Edit Subtitles lists the cues of the subtitle you pick.**
- **UI — Fix writes Empty on the Before and After sides of a cue that shows no words.**

### Changed

- **UI — The Order tab shows the season table of the series' card and changes nothing.**
- **UI — Each view of Metadata Matches is named by a short term for its state.**
- **UI — Move to Trash, Delete Title, and Shut Down are red again.**
- **UI — Look for New Orders runs as a task, and the dialog shows each series it is at.**
- **UI — A movie's Video cell on New Subtitles tells two videos apart.**
- **UI — Two filters and a column name the episode number they compare.**
- **UI — Dialogs that describe each field are large.**
- **UI — A row on New Subtitles starts with its video and names its subtitle by its language.**
- **Desktop — A run nobody started raises a desktop notification only when it brings news.**
- **Performance — Set Episode Order in Media Servers ends a series without waiting for the server.**
- **Performance — The put-back reads the accounts' watch history together.**
- **UI — Set Episode Order in Plex for several series sums each series up on a row, and reviews one
  series or the checked ones.**
- **UI — Title Matching names where Tabularr's own values came from.**
- **UI — A note that explains how something works has an X that hides it.**
- **UI — Check Again, Refresh, and Try Again show that they ran.**
- **UI — The Settings side list keeps its place from one Settings page to the next.**
- **UI — The trigger wizard's Set up step shows its two ways apart, and a webhook that was added
  shows as done.**
- **UI — The Source column of Settings, Triggers shows each app's logo before its name.**
- **Settings — The tag sync dialog of an app Tabularr never read offers Read Tags Now.**
- **Performance — Set Episode Order in Plex asks plex.tv for the accounts once a run.**
- **Internal — runtime.db drops two columns nothing reads.**
- **Internal — A development server's answer memo names the time the server started.**
- **UI — An empty list keeps its heading and the line under it together.**
- **UI — A library chip shows only its name.**
- **Tasks — Eight system tasks say what failed in a sentence.**
- **UI — No dot sets two parts of a line apart.**
- **Performance — The Set Episode Order in Plex and Pin to TVDB dialogs read a series without
  reading anyone's watch history.**
- **UI — The waiting line of Set Episode Order in Plex says when a long series takes a while.**
- **UI — Edit on TMDB and Edit on TVDB are quieter on Metadata Matches.**
- **UI — A confirmed match looks like the candidate you confirmed.**
- **UI — An Episode Matching card on Metadata Matches shows one order at a time and what it would do
  in Tabularr, on each media server, and in your files.**
- **UI — The Compare Episodes dialog keeps every row the same height.**
- **UI — The "Try searching for" names on Metadata Matches are spaced evenly.**
- **UI — An empty Media table of fewer than all libraries says how many files its filters match in
  the other libraries.**
- **Performance — A scan reads MediaInfo faster while it reads the media servers.**
- **Tasks — The closing lines of the system tasks say what happened in plain words.**
- **Processing — Task messages name their options as the options read.**
- **Diagnostics — The actions on the Status page read as buttons do.**
- **UI — The Libraries menu on the Media Table writes *Edit Libraries…* in the capitals of the menus
  beside it.**
- **Backup — Back Up Database's closing line and a failed backup's line read as sentences.**
- **Docs — The website's pictures show Tabularr as it is now.**
- **UI — The switch at the top of a settings page reads Show Advanced.**
- **UI — Menu items and choices take one name each.**
- **Settings — A beta build offers no Stable update channel.**
- **Deploy — Tabularr drops the steps it took for installs made before 0.1.0-beta.**
- **Docs — The Tracks Preset Builder is described on the manual's Edit Tracks page.**
- **Performance — The Posters view opens sooner the first time for a filter.**
- **Performance — The first visit of a filter on a calculated field is quicker.**
- **Performance — The Preview of the styles Problem Marks, Release Flag Marks, and Collection Health
  finds its files sooner.**
- **Tasks — A run's sentence stays short however many folders, files, or servers it names.**
- **Docs — The install guides were followed step by step on real systems and say what each step
  does.**
- **Performance — A filter you used before is quick again on every request of the Media table.**
- **Internal — Every index of the media, MediaInfo, media server, and metadata provider tables that
  a statement reads is held by a test of that statement's plan.**
- **UI — Set Episode Order in Plex calls TMDB by the name the rest of Tabularr uses.**
- **UI — The toolbars of long lists stay in sight while the page scrolls.**
- **Tasks — Rename to Episode Order is named Rename Files to Episode Order.**
- **Performance — The counts of Media Server Matching no longer read every media server file on a
  database that has no statistics of its tables yet.**
- **Performance — A library scan's check of the files a media server has not listed yet takes
  seconds where it took minutes.**
- **Connections — A change to a Plex music library is read by its album.**
- **Tasks — The Monitor dialog of a scan shows each step's state, its own count, and what it waits
  for on lines of their own.**
- **Performance — Automatic MediaInfo Workers reaches its number of reads within the first seconds
  of a read.**
- **Deploy — The Linux runtime build refuses a SQLite that cannot make the index the search of file
  names reads.**
- **Desktop — The desktop window runs on Tauri 2.12.**
- **Security — The desktop window's pages still cannot open the Open and Save dialogs.**
- **UI — News, a person's own choices, and limits are drawn in blue rather than amber.**
- **UI — Each page of Tabularr's own shows in the top bar at every count, and a button with three
  dots holds what the bar has no room for.**
- **Security — The Mac app opens a Server only when it carries Tabularr's own signature.**
- **Deploy — The Tabularr server that Homebrew installs carries Tabularr's signature.**
- **Desktop — The startup problem on Windows names each program that holds the port on a line of its
  own.**
- **Settings — The tags in the lists of the Title Tags page sit on a fainter gray in the light
  theme.**
- **Settings — The Title Tags page calls Sonarr, Radarr, Lidarr, and Plex connections, as
  *Settings*, *Connections* does.**
- **Settings — Four connection cards fit on a row of the Title Tags page, and a card's footer shows
  the Sync Now icon in place of the word Synced.**
- **Performance — A click on a row and the title page no longer read every NFO file.**
- **Tasks — Active Now on the Task Dashboard waits a moment before it adds or removes a card, goes
  oldest first, and can be turned off.**
- **Performance — The file count on the Scanning page, the Preview of a style or filter, and the
  list of extensions in the filter builder no longer count the library each time.**
- **Performance — The Search box of the Media page finds files without reading every file.**
- **Settings — The paths card on *Settings*, *Libraries* has no *Paths* title in its head.**
- **Performance — After an update, a browser fetches only the files of the Media page that
  changed.**
- **Performance — The Posters view after a file changes takes a tenth of a second on a library of a
  million files.**
- **Performance — The Preview of a style on duplicates, genres, or another field of a title takes a
  fraction of a second.**
- **UI — The notices inside the Media Table are tinted strips, and a media manager that cannot be
  used is named once.**
- **Performance — A Flat View that the table's indexes cannot page scrolls in milliseconds after its
  first 200 rows.**
- **Performance — Tabs that open the same page at once get its rows and panels together.**
- **Performance — A task run no longer reads the default Folder View before its first write unless
  someone opened it that day.**
- **Performance — Three indexes an earlier update removed are back, because Tabularr reads with them
  on a large library.**
- **Performance — A Folder View sorted by Path shows its folders in milliseconds.**
- **Performance — MediaInfo starts the next files before it saves what it read.**
- **Performance — A new worker of the web server reads its list of pages while it starts.**
- **UI — Every list with bullets or numbers stands at the same indent.**
- **Performance — The first scan of a large library takes about half as long.**
- **UI — Four long tooltips say what the control does, and a help popover beside it gives the
  reason.**
- **UI — Help on buttons, badges, and headers shows in Tabularr's own tooltip.**
- **Tasks — A Bazarr trigger of Edit Tracks plans its files when its run starts, 135 seconds after
  the call.**
- **Deploy — The feedback website and the preset website send their mail through Hostinger's mail
  server as noreply@tabularr.com.**
- **Internal — The media manager's own cover address, `/MediaCover/`, is gone.**
- **Performance — The top bar's memory figure on Windows answers in milliseconds.**
- **Performance — The first page after Tabularr starts waits for no media tool.**
- **Performance — Title Matching opens faster after Tabularr starts.**
- **Desktop — Every build of the desktop window uses one pinned Rust version and refuses a
  warning.**
- **Diagnostics — A newer release shows as a reminder in the top bar on every page.**
- **Performance — The Posters view opens in about a second the first time after an idle spell.**
- **Performance — A decision on Metadata Matches while a library scan runs, and the counts of the
  Metadata Matches pages, take less time.**
- **UI — Every Suggested box on Metadata Matches opens the view it names.**
- **Docs — The website's own pages say what Tabularr does today.**
- **Internal — Running `land` again for a branch that waits in the line keeps its place.**
- **Internal — A rejected landing names every failure of its first phase.**
- **Internal — A check and a landing say when a branch in the line takes the same schema number.**
- **Internal — A check runs the tests that list every table when a branch changes the schema.**
- **Performance — A Folder View opened while a library scan runs opens in about 300 ms.**
- **UI — The slim band covers the library band too, so the media table stays where it is.**
- **UI — Edges read more clearly in the dark theme.**
- **UI — The Recently Used section of the Run Task dialog stands apart in the dark theme.**
- **Internal — The development tools keep their temp files under the system temp directory.**
- **Internal — A data root of throwaway data can skip the backup before an update.**
- **Internal — The license notices describe only the macOS runtime this project builds.**
- **UI — Tabularr says folder where it said directory.**
- **Desktop — On Linux, opening Tabularr again while its window is open brings that window to the
  front.**
- **Desktop — On Windows, the tray icon and the taskbar button's menu have New Window.**
- **Performance — The preset website draws its previews sooner.**
- **Performance — Two different Folder views opened at once seldom wait for each other.**
- **Connections — Setup's Automation step and Update Webhooks add every app's webhook in the
  background, all at once.**
- **Backup — An older version offers the backup from before the update.**
- **Deploy — A release of bug fixes is a patch release.**
- **Performance — The first Folder View page after a scan that added files opens as fast as any
  other.**
- **Performance — The Preview of the styles Recently Added and Missing IDs opens in a fraction of
  the time.**
- **Deploy — The third-party notices no longer name libedit and ncurses as part of the Linux
  runtime.**
- **UI — Hidden on Metadata Matches lists each file a media server shows wrong under its series.**
- **UI — The advice of a gone ID's warning on Metadata Matches is in the text color.**
- **Desktop — The menu of the Windows tray icon follows the Windows theme.**
- **Security — A page in the Tabularr window may call the window, and a page in a browser still may
  not.**
- **UI — The line after Confirm on Metadata Matches names the record and the title.**
- **UI — Each view of Metadata Matches keeps its own Details choice.**
- **UI — Hide and Unhide on Metadata Matches draw the page again in place.**
- **Tasks — Run & Monitor shows no message that the run was queued.**
- **Settings — The Development section is drawn as every other section.**
- **Docs — README.md is rewritten for a person deciding whether to try Tabularr and for a person
  installing it.**
- **Docs — The manual's task pages are shorter and say what Tabularr does today.**
- **Docs — The manual's Media Table and Settings pages are easier to find your way in.**
- **Docs — The guides on connections, your library, tasks, and scripts are easier to follow and say
  what the app does.**
- **Processing — Split Multi-Episode Files follows Allow Unconfirmed Cuts as its name reads.**
- **Docs — The website's home page shows a Split Multi-Episode Files run in the task monitor.**
- **Library — A series whose episode order comes from Sonarr is numbered by TVDB's order.**
- **UI — Episode Matching compares every order of TMDB and TVDB, and judges only the order Tabularr
  numbers a series by.**
- **UI — Set in Tabularr sets any order of TMDB or TVDB.**
- **UI — Title Matching asks about TMDB only when Series Matching does.**
- **Library — Tabularr names Norwegian Bokmål with its ring.**
- **Performance — Get Recent Changes reads a Jellyfin or Emby library at most once a run, also when
  it read only what changed.**
- **UI — Show Folder Values is off by default.**
- **Internal — Tabularr is analyzed with PHPStan 2.3.**
- **Internal — The bulk-read rule reads the bound a list of IDs gives.**
- **Performance — A page reads the database's change marks once.**
- **Docs — The website draws the default of an option the page fills in as Filled in by the page.**
- **UI — The .plexmatch tasks say every file is at its own episode number.**
- **Tasks — Finish Media Server Reads reads a file again at most three times.**
- **UI — New Subtitles tells a subtitle with no language apart from one with the wrong language.**
- **UI — The preset builders say which fields of the preset need a source you have not set up.**
- **UI — Edit Subtitles says which subtitles Move to Trash left where they were, and when they can
  go.**
- **UI — The reasons under Ask Connections to Rescan say where a library path's media servers are
  chosen.**
- **UI — An episode order's name stands out inside a sentence.**
- **UI — Empty Trash's question says what it deletes in words.**
- **UI — Edit Subtitles' Move to Trash step draws its icon in red.**
- **Internal — The GitHub release's text ends with a link to every change since the release
  before.**
- **Connections — A connection that has never answered is held unavailable too.**
- **Tasks — Rename from MediaInfo keeps the quality Sonarr or Radarr holds while Allow Changing File
  Qualities is off.**
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name each media server
  they could not read.**
- **UI — Set Episode Order shows one fact at a time on the order a server shows now.**
- **UI — Text calls an episode's title its episode title.**
- **UI — Every icon picker finds icons by what they show, not only by their names.**
- **Tasks — The first part of a split plays its last 10 seconds in Staged Files.**
- **Connections — Choices for Every Connection in setup is proved to set Jellyfin and Emby.**
- **Settings — Web Workers says when a worker uses its memory.**
- **UI — Shipped column templates head their columns in whole words.**
- **UI — A toolbar's combo box is as wide as the name it shows.**
- **Connections — A connection that did not answer says why, in one sentence, everywhere.**
- **Connections — A task names the connections that did not answer first, and only once.**
- **Connections — Fetch Other Orders, Look for New Orders, and Ask the Subtitle Manager name the
  connections that did not answer first, and only once.**
- **UI — The task chips in the media table are calm to look at in both themes.**
- **UI — Each task has an icon of its own that says what it does to a file.**
- **UI — Library Links, Metadata Compare, and Release Dates Compare show Jellyfin and Emby beside
  Plex.**
- **UI — People and Ratings writes Rotten Tomatoes in full.**
- **UI — Three filter templates are named for what they find.**
- **UI — Yes and No Marks and Yes and No Dots mark an answer that is neither good nor bad in blue
  and gray.**
- **UI — Media Tracks and Video Tracks head the container column Container.**
- **UI — A bitrate in Mbps or Gbps shows one decimal.**
- **UI — The Delete dialog's buttons say what they trash, and each mode lists its files.**
- **UI — Move to Folder and Copy to Folder follow the table's filters as Delete does.**
- **UI — The folder picker's header row checks every row it shows.**
- **UI — Every library path in the folder picker names its library.**
- **UI — Delete's Titles mode lists the files of each title.**
- **UI — Scrolling the cue list turns Follow video off.**
- **UI — A bitrate in Kbps shows whole kilobits.**
- **UI — Template names and descriptions say what each one shows.**
- **UI — Every list Tabularr shows is its own combo box, the same in every browser.**
- **UI — Every date and time field opens Tabularr's own calendar and list of times.**
- **UI — The local folder list of a path mapping says when it has nothing to suggest yet.**
- **Docs — The coding standards and the style guide say that Tabularr draws its own menus.**
- **Performance — Get Recent Changes reads a Jellyfin or Emby library once a run while the server
  still saves new items or a TV library's count of episodes differs.**
- **API — A trigger report that joins a waiting rescan says when that rescan starts.**
- **Docs — The manual says when Tabularr reads a media server again after a scan.**
- **Internal — A running worker brings an older database copy swapped in up to its schema.**
- **UI — TMDB shows its square logo everywhere, at the size of TheTVDB's.**
- **UI — Unlinked Records shows TMDB's and TheTVDB's logos at one size.**
- **UI — Title Matching's comparison shows TMDB's and TheTVDB's logos at one size.**
- **UI — The media panel's Metadata line has no shadow.**
- **Settings — The starter rule Wrong Media Server Match looks at every media server.**
- **Tasks — A canceled run says on the Task Dashboard what it did before it stopped.**
- **UI — Compare Episodes names a file Sonarr has no record of by the title its file name holds.**
- **UI — Settings lists draw again only the rows an action changed.**
- **UI — The Status page's Health section and the Title Tags page's app cards change in place.**
- **UI — The button on the library access notice is named Open Library Access.**
- **UI — A badge holds a short word, and a sentence stands beside it as text.**
- **UI — Setup's comparison of the apps' settings and the guides name Jellyfin and Emby where a rule
  holds for every media server.**
- **Tasks — Find Tracks Longer Than Video names the kind of track it compared.**
- **Connections — A Sonarr, Radarr, or Lidarr that never answers holds a task for 30 seconds on each
  title, not two minutes.**
- **Processing — Split Multi-Episode Files says how far apart two cuts that fall too close are.**
- **UI — Live updates patch more of the page in place.**
- **UI — A notice with a button keeps its message readable.**
- **UI — A busy button keeps its look.**
- **Internal — A worktree's preview updates the shared database copy only with develop's schema
  steps.**
- **Docs — The guides say how a worktree's preview treats the shared database copy.**
- **Internal — The main checkout's data root names the checkout whose code owns its database copy,
  so a script a worktree runs there is held as its preview is.**
- **Internal — A started worker preview notices when the main checkout brings the shared copy past
  its code.**
- **Connections — Choices for Every Connection are the starting permissions of a server added
  later.**
- **Tasks — Rename Temporary Episode Names is now Rename Temporary Episode Titles.**
- **UI — Title Matching, Media Server Matching, and Compare Providers say one fact in each line.**
- **UI — Recommended in the icon picker also finds icons by Font Awesome's search words.**
- **UI — Merge into Another Tag, Link, and Set Appearance in Title Tags are 640 pixels wide.**
- **UI — Set Episode Order's strip over the list is one panel.**
- **UI — Different Seasons says matches, not fits.**
- **Docs — The website separates parts with a dash, not a middle dot.**
- **Library — The message about two overlapping library paths says which path holds which.**
- **Tasks — Write .plexmatch Files writes the hints where Plex lists another order that fits.**
- **Docs — The website's home page leads with the MediaInfo of every track.**
- **Docs — The home page's description for search engines leads with the MediaInfo of every track.**
- **Docs — The README leads with the MediaInfo of every track.**
- **Deploy — The descriptions of the Debian and RPM packages and of the Linux app lead with the
  MediaInfo of every track.**
- **UI — Read New Subtitles says what it read in plain sentences.**
- **UI — An alert in Edit Subtitles says only what a click opens.**
- **Processing — Sync to Audio refuses one shift where a stretch of lines has a place of its own.**
- **UI — The Media Tracks column presets show each track's format.**
- **UI — Codec ID columns start wider and grow to three codec IDs.**
- **UI — A track edit you put back in Edit Tracks no longer holds off a preset.**
- **Connections — Tabularr sets a series in Plex to every order Plex lists for it, TheTVDB's
  included.**
- **UI — The speech alerts name the lines.**
- **UI — Sync to Audio says Before the Sync.**
- **UI — The Video Shows hides with the video.**
- **UI — Only a person marks a subtitle as checked.**
- **UI — The rule and policy dialogs on the Title Tags page are named after their sections.**
- **UI — Preview in an Auto Tagging rule's menu opens a dialog.**
- **Library — The Add Library Path dialog says a missing folder or an overlapping path once.**
- **Library — The line under the Path field of the Add Library Path dialog says which path holds
  which.**
- **Library — The message about a missing library folder names the library by its name.**
- **UI — Regional languages show their names in the Edit Tracks language picker and their whole tag
  in the Tracks Preset Builder's Result.**
- **UI — The Preset list of the Tracks Preset Builder is as wide as the Preset list of the Column,
  Filter, and Style Preset Builders.**
- **Internal — The check of CHANGELOG.md refuses an entry that stops partway through a sentence.**
- **UI — Media Server Matching lists each series a media server shows wrong as its Episode Matching
  card.**
- **UI — Title: No Match takes in To Decide.**
- **Connections — A sync that would release every title of a connection releases none.**
- **Library — Tabularr never moves a series to an episode order with no file at its number.**
- **UI — Media Server Matching judges a series by every library of a Plex server that holds it.**
- **UI — Set Episode Order counts Jellyfin and Emby from a fresh copy of the order.**
- **UI — Write .plexmatch Files says why it wrote nothing.**
- **UI — A New Subtitles row whose check against the audio waits has no green check.**
- **Processing — Sync Subtitles from Bazarr to the Audio changes only a subtitle that still waits.**
- **UI — Fix names its last two steps *Overlap Removal* and *Empty Cue Removal*.**
- **UI — A subtitle task says in plain words which subtitle it picked and why.**
- **UI — Fix names a cue it cannot read *Unreadable Cue*.**
- **UI — Extract Audio, Remove Audio Tracks, and Remove Subtitle Tracks say in plain words which
  track they picked and why.**
- **UI — Convert Embedded ASS to SRT and Convert Embedded VTT to SRT say which subtitles they pick
  only to clean.**
- **UI — A series' Order tab and a card that moved name the half of Episode: No Match.**
- **UI — Set Order says that a media server no longer lists an order.**
- **UI — The Add Library Path dialog names the work folder a path is inside.**
- **UI — The Result of the Tracks Preset Builder says when it shows your edits in Edit Tracks.**
- **UI — The Result of the Tracks Preset Builder shows a track's whole title.**
- **UI — Each Plex server that holds a series has its own column in the season table.**
- **Processing — Sync to Audio leaves a subtitle alone when its parts cross.**
- **UI — Edit Tracks' Flags menu writes each flag's full name, and its Language box writes None.**
- **UI — A flag Tabularr has not read says what that means.**
- **UI — The bar of a selection on New Subtitles lists its actions in the order of a row's
  buttons.**
- **UI — Every row of New Subtitles shows the same buttons in the same places.**
- **UI — An alert you can click on New Subtitles is a button.**
- **UI — A check against the audio that found nothing to change is drawn lighter on New Subtitles.**
- **UI — The strip of Edit Subtitles names a step without the dialog it stands in.**
- **UI — The tooltips of the buttons on New Subtitles end with a period.**
- **UI — A button that Library Access turns off says where to change it in the banner's words.**
- **Processing — The Long lines alert on New Subtitles opens Fix with only Wrap Long Lines.**
- **Processing — Restyle Punctuation and Capitals repairs Greek text that a wrong character set
  broke.**
- **UI — The flags Hearing Impaired (SDH) and Visually Impaired (AD) are written alike everywhere.**
- **UI — Label in Edit Subtitles writes None for a subtitle with no language.**
- **Processing — The Text errors alert on New Subtitles opens Fix with only the text repairs.**
- **UI — The language list of Label in Edit Subtitles writes each language as Edit Tracks does.**
- **UI — A language alert on New Subtitles opens Label with that language set.**
- **UI — The Matches menu marks the No Match page of each area with an icon.**
- **UI — The switch of Episode: No Match and Media Server: No Match leads the line with Compare and
  the search.**
- **UI — Set Episode Order in Media Servers ends with a short message.**
- **UI — The language list of Edit Tracks writes each language as "yi Yiddish".**
- **Processing — The {language_name} token writes the region of a regional language tag.**
- **Docs — The home page's headings say what Tabularr does.**
- **Docs — Picture captions on the website show no asterisks.**

### Fixed

- **Performance — The message at the end of a run takes the same memory for any number of files.**
- **UI — The slim selection band shows a task's message beside Choose Task.**
- **Connections — Set in Plex reads the order Plex shows a series in when you press it.**
- **UI — The Links tab of the detail band keeps its columns apart.**
- **Performance — A purge runs in the background, so a large library's purge no longer stops the
  page.**
- **Performance — The event at the end of a run reads only the files it names.**
- **UI — The status beside Choose Task reads on the selection band in every theme.**
- **Library — Shorten Long Paths for Windows cuts the show's title the same in every episode of a
  season folder.**
- **Connections — Every TMDB episode order of a series has a name of its own.**
- **UI — A card of Episode Matching is drawn again in every open tab once its series is set in a
  media server.**
- **Diagnostics — `/api/health` reads the disk each time it is asked.**
- **UI — A long episode name stays in its column in Compare Episodes.**
- **UI — A button that shows a name stays inside its row and its dialog.**
- **UI — A callout keeps its distance from the text and the buttons around it.**
- **UI — Metadata Matches no longer says no media server is connected while one waits for its first
  sync.**
- **Desktop — On macOS, opening Tabularr while its window is already open always brings that window
  forward.**
- **Desktop — The desktop window opens a link in the web browser only when it leads to another
  site.**
- **Connections — A put-back no longer lets the marks of two files meet.**
- **Connections — Marks a media server refused during a put-back stay owed.**
- **UI — The card's Set in Plex stays pressed while its run goes on.**
- **Security — A visitor gets the page that says the disk is full while every block of the disk is
  used.**
- **Tasks — Emptying a task preset's description clears it, and emptying its name is refused.**
- **UI — The empty Media Table's heading speaks of one library.**
- **UI — An out-of-date library panel reads itself once per refresh, not twice.**
- **UI — The toolbar of the Logs, Events, and Trash pages of Settings passes under the bar that
  holds Save.**
- **Security — The page you get while sign-in is on and no account exists says how to get in.**
- **Desktop — Sign In with Plex in the desktop window opens Plex's sign-in page in your web browser
  and says when to come back.**
- **UI — *Undo* after *Use in Tabularr* puts back the series' first source.**
- **UI — *Undo* after *Use in Tabularr* says when its refetch could not be queued, and the toast of
  the *Use* leaves.**
- **UI — A long record name stays inside its card on *Metadata Matches*.**
- **Library — A Jellyfin or Emby library with thousands of items of one sort name is read in full.**
- **UI — A full disk gets messages that say so.**
- **UI — The Result column of Set Episode Order in Plex keeps a pill on one line.**
- **UI — A long name breaks instead of running off the page.**
- **UI — A popover places itself again when it grows or shrinks.**
- **UI — Status messages on settings pages have room above them.**
- **UI — The Groups heading of Title Tags stands as far down as the other headings.**
- **UI — Small tables keep even rows.**
- **Library — A library folder whose name holds an underscore or a percent sign holds only its own
  files.**
- **Backup — A support export or a support log export that fails says what failed in a sentence.**
- **Docs — The website's list of the app's button names holds Task Monitor.**
- **Performance — Pages no longer wait for a busy runtime.db.**
- **Performance — A scan's MediaInfo reads no longer wait for a media server step's write to move
  the progress bar.**
- **Backup — The Backups page lists the backup from before an update once.**
- **UI — Set Episode Order in Plex names each of TVDB's orders the same way in every column.**
- **UI — Every row of Set Episode Order in Plex for several series keeps one height.**
- **Backup — Create Export finishes on a database whose API tokens already read redacted.**
- **Internal — A `php -S` server keeps its folder checks and the Windows version between requests.**
- **UI — The warning icon beside the Filters menu shows only when the preset can match no file in
  the libraries chosen.**
- **Backup — A backup that two compressions reach at once keeps its archive.**
- **UI — The notes about first scans, the line that says the index of the file names was built, and
  the update step that indexes the file names say the Media Table, as the page is called.**
- **UI — Live updates start at once and catch up after the connection comes back.**
- **UI — A name or a path written right to left keeps its own direction and no longer turns its
  sentence around.**
- **UI — A toast no longer covers the head of a page.**
- **UI — A filter whose rules share stored results matches the files it should.**
- **Processing — A timing line written with a tilde is read as a timing line, and a time that
  dialogue reads out stays.**
- **UI — A decided title leaves Metadata Matches in every open tab.**
- **Connections — A second Confirm of the same match sends nothing again.**
- **Library — Find Mixed Release Groups no longer takes an episode's title for its release group.**
- **Tasks — Rename Files in Media Manager says why it skips a Lidarr title.**
- **Tasks — Run Task no longer shows an empty band above a task's options.**
- **UI — A long library name no longer squeezes the Media Table's toolbar.**
- **UI — The Folder View filtered to a File Extension that is not two or more extensions lists every
  other file.**
- **UI — A control that Shift+Tab or Tab reaches is never hidden under a pinned row.**
- **UI — A help tooltip no longer comes back with the page after Back or Forward.**
- **Library — A title folder is never moved onto a folder or file that is already there.**
- **Backup — A backup's download address is written to the log without its ticket.**
- **Tasks — The Monitor dialog of a scan drops a step the scan drops.**
- **UI — The video preview draws one subtitle track after a quick change of bitmap track.**
- **Tasks — The Task Dashboard keeps a finished run's results in its Results cell.**
- **UI — Run Task's folder step keeps a long or right-to-left library name in its place.**
- **UI — An exported episode list's file name loses a backslash and the characters that turn text
  around.**
- **Settings — The Title Tags page's lists fit long names in a window 1280 pixels wide.**
- **Tasks — Run Task's folder step lists Library Paths again each time it opens.**
- **Library — A media server connected after the first library scan no longer leaves its tables
  without database statistics until the night's maintenance.**
- **Desktop — Tabularr refuses a launch whose arguments are not text, and says so.**
- **Desktop — On a Mac, a later launch of Tabularr is answered even while another program holds its
  way in.**
- **Backup — A download manager can save a backup.**
- **Desktop — The search box keeps its room in a narrow desktop window with large counts.**
- **UI — A group of Episode Matching lists the series it counts while Tabularr regroups many
  series.**
- **UI — The button that copies a title shows wherever the pointer is beside the title.**
- **UI — A provider's credit stays readable under the pointer.**
- **UI — The Share dialog of a preset gives a too-large preset's message a line of its own.**
- **Tasks — "Task queued" after Run on the Run Task dialog shows in the corner of the window.**
- **Deploy — A command run on a data root that no Tabularr of its own serves sends nothing to
  another Tabularr on the same computer.**
- **Docs — The settings and style guides name the color tokens the stylesheets define.**
- **Internal — The visual suite's Setup tests finish on Windows.**
- **Desktop — The Linux start screen names the program that holds Tabularr's port for what it is.**
- **Desktop — On Windows a later launch reaches the open Tabularr whole.**
- **Settings — Below 960 pixels a section's buttons stand under its description.**
- **Connections — Moving the webhooks to a new port waits long enough for a slow Sonarr, Radarr, or
  Lidarr.**
- **Settings — The tag dialogs show no color or icon that nobody chose.**
- **Settings — Two changes to the libraries saved at the same moment are both kept.**
- **Backup — The Posters view shows the restored files right after a restore.**
- **Desktop — On Windows, the start screen names the program that holds Tabularr's port now.**
- **Security — A picture your browser kept keeps its own protections when Tabularr says it has not
  changed.**
- **Library — Deep Scan & Update leaves an unchanged NFO file alone where its values are not read.**
- **Performance — An update that changes the database opens Tabularr again sooner.**
- **Library — The progress bar of a scan keeps to the time.**
- **Library — A sidecar renamed with its video takes the place of a record whose file is gone.**
- **Performance — TMDB and TheTVDB are read at the whole 20 requests a second.**
- **UI — A media manager column in the Media Table is read for each file by the file's own
  manager.**
- **UI — *Set Episode Order in Plex* counts the episodes of the library it shows.**
- **UI — The library header on the Media page keeps Explore Library at its top right when it shows
  no posters.**
- **Internal — The container image passes its install check again.**
- **Tasks — Edit Tracks changes the flags and names of a track with no track UID in place.**
- **Tasks — A second run of the same Edit Tracks preset that starts while the first is still
  planning no longer fails with "other tracks".**
- **Tasks — A run started for a file or folder whose name ends in a space finds it.**
- **Processing — A subtitle file that is rewritten no longer keeps the cached facts of its older
  versions.**
- **Connections — A restart of the background runner no longer makes New Subtitles ask a failing
  Bazarr again at once.**
- **Performance — Pages are fast right after an update, without a restart.**
- **Library — A title split by two scans gives its confirmed match to neither part.**
- **Backup — Counts are right after a restore.**
- **UI — The feedback website's notice of one message says "Read it in the Inbox:".**
- **Backup — A backup keeps the copy that a restore still running is using.**
- **Library — A video's `.trickplay` folder and its folder in `Subs` follow it in every task that
  renames or moves it.**
- **Library — After Rename Files in Media Manager, the library follows the files Sonarr or Radarr
  renamed itself.**
- **Library — Two runs that start at once after a stopped rename no longer take each other's
  subtitles as files of their own.**
- **Library — A dry run after a stopped rename shows the files beside the video as the real run
  would leave them.**
- **Library — The run that finishes a stopped rename tells the media servers and the open Media
  Table.**
- **Library — A rename task that fails partway no longer leaves its subtitles waiting for its worker
  to end.**
- **Backup — The next start deletes the copy of a backup that a stopped restore left.**
- **UI — The log line of a task's popover wraps between words.**
- **Processing — The timing line of another cue left inside a cue's text is removed, not wrapped.**
- **Performance — An update that adds an index no longer slows metadata merges until that night's
  maintenance.**
- **Performance — Metadata Matches opens at once after a restart and while a library scan runs.**
- **Backup — Tabularr no longer stays on *Database from a newer release* once the database reads
  again.**
- **UI — The video preview no longer says "This browser draws them" beside the badge that says this
  browser could not draw the subtitles.**
- **Library — A movie collection's folder split into a title per film no longer gives every film the
  collection's TMDB or TVDB match.**
- **Library — A Library Scan that stops before the new titles take an old title's matches leaves
  them to the next scan.**
- **Library — The cast a title shows comes from its first provider in Metadata Priority also when
  the saved order lacks TMDB or TVDB.**
- **Connections — A path with a NUL byte that a connection sends is logged wherever Tabularr leaves
  it out.**
- **Backup — A backup that holds a path with a NUL byte is not restored.**
- **Security — A path with a NUL byte is refused where Tabularr takes it in.**
- **Desktop — The folder picker of the desktop app is titled "Choose a folder".**
- **UI — The video preview draws DVB subtitles, and the Bitmap Subtitles badge says why when this
  browser cannot draw a track.**
- **Library — After a metadata provider is turned on, later Library Scans reach every title it still
  owes.**
- **UI — The list of what Setup adds under an app shows the new trigger's own URL as soon as its
  save ends.**
- **Deploy — Deleting the data root on Windows when Tabularr is uninstalled also deletes the
  receipts of the address check.**
- **Security — A trigger's token goes to Sonarr, Radarr, Lidarr, or Bazarr only at an address that
  leads to this Tabularr.**
- **Library — Keep Both on a moved title stays kept, and a moved title a scan finds stays offered,
  when another page counts the moved titles at the same moment.**
- **Performance — Every page answers a few milliseconds sooner on a library with many folders bound
  to a media manager.**
- **Library — A title that both TheTVDB and TMDB give a cast keeps both casts, and a Deep Scan &
  Update no longer writes them again every time.**
- **Deploy — On Windows, a root certificate added to or removed from Windows reaches Tabularr within
  a minute.**
- **UI — A VobSub subtitle inside a video shows in the video player.**
- **Performance — Folder View opens a filter faster on a large library.**
- **Desktop — Opening the Mac app again brings its window to the front instead of starting a second
  copy.**
- **Desktop — The Mac app opened from its disk image says at once to move it to the Applications
  folder.**
- **Security — A visit from this computer that names no port counts as this computer only on port 80
  or 443.**
- **UI — Folder View shows its first page before it has counted the files.**
- **Deploy — The check of the Mac runtime refuses an extension nobody asked for again.**
- **Library — A title left with no file by a new title depth hands its matches to the titles that
  took its files.**
- **UI — Every column template's Size column holds a size such as "1,016.31 MB" whole.**
- **UI — Clean in Edit Subtitles counts the lines a cue loses.**
- **Processing — Clean Subtitle Files and Fix Subtitle Files leave a UTF-16 or UTF-32 subtitle that
  needs nothing as it is.**
- **Desktop — A drag from File Explorer onto the Tabularr window on Windows no longer writes a log
  line that says the page held no drop target.**
- **Desktop — Notifications on Windows name Tabularr as their sender from the first start.**
- **Desktop — On a Mac, the Tabularr window trusts a Server installed by Homebrew only in Homebrew's
  own folders.**
- **Deploy — The toolchain record of the Mac runtime names the version of the macOS SDK it was built
  with.**
- **Library — Choosing the episode order a series' episodes are stored in already takes effect.**
- **Tasks — Staged Files keeps what you are looking at when a run stages another file.**
- **Connections — Add Release Group Tags tags a file Sonarr or Radarr has only just imported.**
- **Library — A busy disk no longer shuts its files out of Edit Subtitles and playback.**
- **Connections — Get Recent Changes reads a title whose metadata Plex refreshed.**
- **UI — The Tags pane shows the tags Save Tags saved.**
- **UI — A Metadata line name's tooltip opens beside the name.**
- **Processing — Repair Text Errors turns lost music notes back into notes.**
- **Processing — Repair Text Errors and Repair Broken Characters repair an ellipsis that a wrong
  encoding broke.**
- **Connections — Set Episode Order in Plex no longer waits on a series whose title only starts with
  the title of the series it set.**
- **UI — A click anywhere on a subtitle in the list of an Edit Subtitles step opens it.**
- **UI — New Subtitles says that no subtitle matches the filters when a search or a filter finds
  none.**
- **Connections — Set Episode Order in Plex no longer waits three minutes for each series while Plex
  updates something else.**
- **Tasks — A run that waited behind a stopped run starts as soon as the stop ends it.**
- **UI — The labels on the Run Task tiles explain themselves in Tabularr's own tooltip.**
- **Library — A Linux folder name with a backslash stays one name when Sonarr or Radarr renames
  it.**
- **UI — A canceled run's Task Monitor counts only the files it reached.**
- **Library — A Linux or macOS folder whose name holds a backslash is scanned as one folder.**
- **UI — The detail band's TVDB and IMDb chips cut a long ID.**
- **UI — Episode Matching lists nothing while no TMDB connection works.**
- **UI — An Episode Matching card stays in its place after anything you do on it.**
- **UI — The Rename dialog shows a safety policy's refusal as the policy's own words.**
- **Tasks — Get Recent Changes from Managers and Servers reads a library whole at most once a run.**
- **Docs — The website calls each view of Metadata Matches by the name the app gives it.**
- **Docs — The website names what the app shows on a page and in a picture.**
- **Tasks — A dry run runs for real once.**
- **Tasks — Two runs of a task that allows one run at a time no longer start together.**
- **Settings — Remove Albums Without Audio or Video removes every checked album when thousands are
  checked.**
- **UI — The questions of Purge Scanned Data, Delete Library, and Delete Path name the library or
  the path they act on.**
- **UI — A long library name in the detail band is cut with an ellipsis inside the band.**
- **UI — A working run's Task Monitor counts its deferred files as done.**
- **UI — A message a Task Monitor footer button answers with stays on screen while the run works.**
- **Internal — The timed speed run times the page of the first title the Media Table lists.**
- **UI — A long order name in a right-to-left script keeps its first words.**
- **UI — Edit Subtitles' preview goes back to its hint after a subtitle is moved to the trash.**
- **UI — A movie's possible matches no longer list a Seasons signal.**
- **Internal — The GitHub release's Downloads table has a row for the container image.**
- **Connections — Release Info shows the new file ID and quality right after a rename.**
- **Connections — A connection a firewall drops is said to have run out of time.**
- **Connections — A connection that does not answer is named by its own name.**
- **Connections — One failed request to a media server writes one line in Events.**
- **Tasks — Ask the Subtitle Manager says a held subtitle manager was left out for every request to
  it.**
- **UI — Follow Video stays off in the review of a subtitle when you move to the next track of the
  same video.**
- **UI — The Episode Matching orders table keeps every row the same height.**
- **UI — The Filters menu's first option reads No Preset every time.**
- **Deploy — Restart in Tabularr's menu applies the web server's settings on Linux, on a Mac, and in
  a container.**
- **Library — Delete, Move, and Copy open at once under Also Show.**
- **UI — The Delete dialog opens with the focus on the dialog.**
- **UI — A date and time in a filter shows a space and no seconds.**
- **UI — The Styles, Columns, and Libraries boxes of the media toolbar have names.**
- **UI — The Filter Preset Builder's Also Show box wraps under the description at a narrow window.**
- **UI — The 4K filters find every picture the Resolution column calls 4K.**
- **MediaInfo — A video whose only track is Motion JPEG has a resolution.**
- **MediaInfo — A frame size too large to add gives the highest resolution.**
- **Connections — A dry run of Rename from MediaInfo says when the quality stays.**
- **Connections — Prune History and Logs no longer fails when Sonarr or Radarr is down.**
- **Connections — A failed request to a connection writes one row on the Events page.**
- **Connections — Fetch Other Orders no longer says that every series holds its orders while TMDB
  and TVDB are down.**
- **Connections — The connection monitor on Windows says that nothing is accepting connections at a
  closed port.**
- **MediaInfo — Every frame size has a resolution, and one rule names it everywhere.**
- **MediaInfo — A cover image is never read as the video.**
- **Library — A quality in a renamed name follows Sonarr's and Radarr's own rule.**
- **Library — Numbered repacks are read as repacks.**
- **UI — A folder in the folder picker shows a bar when a folder inside it is checked.**
- **UI — A checked folder in the folder picker covers the folders inside it.**
- **Connections — Get Recent Changes from Managers and Servers no longer reads a Jellyfin or Emby
  title twice after a flood.**
- **UI — A menu or a calendar stops following its field once both have left the page.**
- **UI — The date popover in the filter builder stays beside its value.**
- **UI — Older Video Codecs no longer counts VP9.**
- **UI — A checked folder the filters show part of no longer stands for the files they hide.**
- **UI — The Delete dialog's Files mode never trashes a file the filters hide.**
- **UI — Compare Episodes and Set Episode Order keep up with every Set in a media server.**
- **UI — The tooltip of an icon in a combo box shows above the box's open list.**
- **UI — Episode Matching counts series under a card that names a server's wrong files.**
- **UI — Set Episode Order names an episode by its number when the new order lists it without a
  name.**
- **UI — A closed combo box is as wide as its longest choice, and its text never runs under the
  arrow.**
- **UI — A menu or calendar stays against its field when the page moves the field.**
- **UI — The column picker of the builders shrinks to the columns a search finds.**
- **UI — A Review of a selection on New Subtitles selects every subtitle it opened.**
- **Processing — Repair Text Errors keeps a closing bracket that a stray opening bracket stood
  before.**
- **UI — Movie Browser and TV Episode Browser show each file's resolution under Resolution.**
- **UI — Five filter templates find what their names say.**
- **UI — Every column template shows its whole headers, in title case.**
- **Connections — The In Jellyfin and In Emby strip of Set Episode Order counts the series' own
  episodes.**
- **UI — Set Episode Order keeps the focus on its Media Server list after a pick.**
- **UI — The Details tables of Title Matching keep their headings at the height of the text.**
- **Connections — Every series holds every episode order TMDB and TVDB offer.**
- **UI — Compare Episodes offers Set in Tabularr on the other provider's order.**
- **Connections — Every series Jellyfin or Emby matched to the same show keeps its server data.**
- **Connections — Set Episode Order offers to fetch a series' other orders where it cannot list
  them.**
- **Connections — Set Episode Order on Jellyfin and Emby lists Aired for a series whose files all
  fit it.**
- **UI — Set Episode Order's Media Server menu is as wide as the longest server name.**
- **UI — An Episode Matching card says when a media server shows only specials as the wrong
  episode.**
- **UI — A Hide or an Unhide on Metadata Matches reads the page once.**
- **UI — Set Episode Order names Jellyfin or Emby in its waiting lines and its step two.**
- **Connections — Write .plexmatch Files writes the hints of a series that goes on and fits only
  TheTVDB's order.**
- **Tasks — Find Tracks Longer Than Video skips a file with no track of the kind it compares.**
- **Library — A file whose title two episodes share takes the one beside its neighbors.**
- **UI — A long file name in the Task Monitor ends before the Files button.**
- **Tasks — A run that waits in the queue shows every stage it has not finished as waiting.**
- **Connections — A Sonarr or Radarr report of a file missing while it is on disk joins the rescan
  that already waits for its title.**
- **UI — Retry Deferred Files on a Task Dashboard row is drawn with the retry icon.**
- **UI — A folder picker says when the share that holds every library path does not answer.**
- **Docs — The manual and the guides say what Tabularr does in eleven places where they did not.**
- **UI — Saving or deleting a library keeps the Libraries page as it was.**
- **UI — The focus stays near the place of a control a dialog took away.**
- **UI — The top search box shows Scan This Path for a library path.**
- **UI — The Events history no longer refreshes into the save status of the Events settings.**
- **Connections — Set Episode Order in Media Servers empties the .plexmatch hints Tabularr wrote for
  another order.**
- **Connections — Closest Order of Each Series counts the orders of the provider each server reads
  the series from.**
- **UI — Metadata Matches keeps every other row as it was after a Hide or an Unhide.**
- **Connections — A title is managed by Sonarr, Radarr, or Lidarr only while that manager holds
  it.**
- **UI — The .plexmatch Files panel on an Episode Matching card offers hints for the files Plex
  shows as the wrong episode.**
- **UI — The panels on an Episode Matching card give no advice from counts an order does not have.**
- **UI — The Files on Disk panel waits for Tabularr before it offers a rename.**
- **UI — Rename Files to Episode Order names the media servers it would leave showing fewer files
  right.**
- **UI — Plex's panel on an Episode Matching card offers Refresh in Plex.**
- **Tasks — Ask Connections to Rescan says what holds a title back, and no longer counts its free
  files as in use.**
- **Tasks — A title Ask Connections to Rescan waits for is one run on the Tasks page.**
- **Library — A file's own episode title decides which episode it holds.**
- **Library — A file whose title names an episode elsewhere is matched to it.**
- **Library — Episode Matching follows the new matches after the update, with nothing to start.**
- **Connections — Look for New Orders names the media server it asked to refresh, and the series
  each problem is about.**
- **Library — A library scan no longer waits for a share already marked as not answering.**
- **Library — Norwegian Bokmål is spelled with its å everywhere.**
- **UI — Save Tags for a title removed while its dialog was open says the title is gone.**
- **UI — A primary button's keyboard focus is as easy to see as any other button's.**
- **UI — A folder picker that cannot list a folder keeps its crumbs above the error.**
- **UI — Creating or revoking an API token no longer reloads the Security page.**
- **UI — A finished Change Media Location no longer reloads the Libraries page.**
- **UI — Deleting a title tag group no longer leaves the Title Tags page.**
- **UI — Scan This Path no longer takes you to the media table.**
- **UI — Allowing or dismissing a refused host name no longer redraws the Security page.**
- **UI — A media server's panel on an Episode Matching card is no longer Done while the server shows
  files as the wrong episode.**
- **UI — An Episode Matching card of a series Plex holds keeps its In Plex column when the card
  lists only TheTVDB's orders.**
- **UI — The tip that says to click an order's name stands once before the first card of the page.**
- **Connections — Get Recent Changes reads each Plex section once when it finishes a read in
  parts.**
- **UI — Set Episode Order names a file Jellyfin or Emby shows as no episode by its file name's
  number.**
- **UI — The Edit submenu's Title in Sonarr row reads as one phrase.**
- **UI — An Episode Matching card names only the media servers its season table and Compare Episodes
  show.**
- **Tasks — Staged Files names a subtitle that goes to the trash once.**
- **UI — The Filters button keeps Temporary Filters, Task Results, and Work Folder in title case.**
- **UI — The Icon library keeps the icons it found when a synonym search fails.**
- **UI — A tag dropped on the group it is already in is named as the tag.**
- **UI — A chip's value edited in place keeps editing on a click in its text.**
- **UI — A task chip's card says when what the task did could not be read.**
- **UI — The Delete dialog reads its files again after a live update.**
- **UI — Closing a dialog opened from a row's menu gives the focus back to the row.**
- **Docs — Shorten Long Paths for Windows says folder name and file name.**
- **Processing — Sync to Audio refuses one shift where most lines belong elsewhere.**
- **Processing — The Sync to Audio summary counts every line it writes.**
- **UI — The Keep and Take Out tooltips end with a full stop.**
- **UI — An Auto Tagging rule's sentence joins its file groups with or.**
- **Tasks — A system task that ends with errors offers Run Again.**
- **UI — A date and its time stay on one line.**
- **UI — Take Out sits inside its row.**
- **UI — The marked line follows the video after a click on the strip.**
- **Tasks — Waiting for an audio reading adds no Task Dashboard row each time.**
- **Processing — A timing change Tabularr makes adds no subtitle to New Subtitles.**
- **Processing — Sync to Audio writes the parts that cross.**
- **UI — Auto and Fit Content columns fit every row you scroll to.**
- **UI — The Tracks Preset Builder's Result shows your edits in Edit Tracks.**
- **UI — Edit Tracks says when your edit keeps a preset from changing a track.**
- **Library — Libraries save again after a path moved back into a library that had removed it.**
- **Library — Move to Library keeps one record of a path in the library it moves to.**
- **Library — Updating folds the old record of a path that a library holds twice.**
- **Library — A library save that fails says which library and path it could not save.**
- **Library — Messages about a library path spell it as the Libraries page does.**
- **UI — The Tracks Preset Builder's Result shows a track order you dragged in Edit Tracks.**
- **UI — The Tracks Preset Builder and Edit Tracks show a preset's whole name.**
- **UI — The Tracks Preset Builder's Name field shows a preset's whole name.**
- **UI — Edit Tracks shows the whole name of a track's language.**
- **Library — With Show Paths As set to Client Paths, messages about a library path name it as your
  computer does.**
- **UI — The Media Tracks column preset tells its two Language columns apart.**
- **UI — The Events page counts one new event as one.**
- **UI — New Subtitles says once that a subtitle manager could not do a request.**
- **UI — An Events row says each fact once and leaves the request to the log file.**
- **Tasks — Lock and Unlock Titles and Summaries in Media Servers say one outcome in one wording.**
- **Tasks — Rename from MediaInfo's dry run says only what is true for a file that keeps its name.**
- **UI — An Auto Tagging rule's conditions read as a sentence.**
- **UI — The Column picker in a rule's conditions shows the whole column name.**
- **Tasks — A step that left part of its work undone is marked as a step with errors.**
- **Connections — A message about a permission names the connection and the page.**
- **Connections — A file task asks Sonarr, Radarr, or Lidarr again once it answers.**
- **Diagnostics — The idle release's debug line says what its figure counts.**
- **Deploy — A silent Windows install from an SSH session or a remote management tool finds its
  account.**
- **Processing — Sync to Audio no longer takes out a line that runs over a join.**
- **UI — The alerts of New Subtitles line up.**
- **Tasks — Read Audio for Subtitle Checks no longer floods the Task Dashboard.**
- **Connections — A request held for an unavailable Bazarr says so.**
- **UI — An Auto Tagging rule's preview gives no reason for unknown titles when none is unknown.**
- **UI — Send to Connections lists a starter rule's new tag.**
- **Tasks — A message about connections left out says what happened before their times.**
- **Tasks — Lock Titles and Summaries in Media Servers counts series and movies, and says what
  happened to those it left.**
- **Tasks — A step that failed says failed, never nothing to do.**
- **Tasks — A system task that completed with errors has no bar the color of success.**
- **Tasks — A library scan whose connection stopped answering partway no longer says nothing was
  read from it.**
- **Tasks — Show Custom Format Score and Find Upgradable Format Score write one warning for each
  connection.**
- **UI — The Events page shows each warning and error as whole sentences.**
- **Processing — Rename from MediaInfo says which quality a file name keeps and which one Sonarr or
  Radarr holds.**
- **UI — A dialog about one title keeps one header whether its pictures load or not.**
- **Settings — The On This Page list follows the scroll into the next section.**
- **Diagnostics — A web worker that restarts after the idle memory release writes no "Tabularr
  started" row.**
- **Tasks — A script task whose #[ReadsConnections] mark cannot be read is refused when it loads.**
- **Connections — A library scan and Get Latest name each connection they could not read.**
- **Tasks — Set Episode Order in Media Servers and Lock Titles and Summaries in Media Servers name
  the server and why.**
- **Tasks — A run over files asks a media manager that did not answer nothing more.**
- **Connections — The media manager webhook setup, the cover read, the Plex metadata provider setup,
  and the scan's root folder read write one line in Events for a failed request.**
- **Tasks — Save Watch History, Restore Watch History, and Put Watch Back name the connection on
  each row.**
- **Tasks — Rename from MediaInfo's dry run names the connection that keeps a file's quality.**
- **UI — A subtitle whose check against the audio found nothing sure loses the green check.**
- **Processing — A check against the audio you ask for is never dropped.**
- **Processing — A video replaced while its audio is read keeps no speech profile.**
- **Performance — The read of the audio never runs FFmpeg above Tabularr itself.**
- **Processing — A part's speed change also changes how long each VobSub picture shows.**
- **UI — The line after Delete and Blacklist or Ask Bazarr to Sync says what happened.**
- **Processing — Sync Subtitles from Bazarr to the Audio syncs the subtitle Bazarr just wrote.**
- **UI — Spoken Lines in Sync to Audio says over the whole video when the cues run past its end.**
- **UI — An Audio Sync alert stands beside the timing alerts, and May be forced says the few lines
  once.**
- **UI — The toast of a subtitle manager that did not answer says only what a person reads.**
- **Processing — Delete and Blacklist sees that Bazarr deleted a subtitle on a network mount.**
- **UI — The line of a row that waits for Bazarr names the connection and ends with the line above
  the list.**
- **UI — A full subtitle beside one that may be forced is not compared with it.**
- **UI — A row that waits for its subtitle manager's history keeps its check against the audio.**
- **UI — Each part's Best Place in Sync to Audio says what it is compared with.**
- **UI — The Video switch and The Video Shows in Sync to Audio always show the chosen item.**
- **UI — Going back to Changes to and from 25 fps in Sync to Audio checks those speeds.**
- **Processing — The subtitle sync to the audio keeps an episode's opening where it is.**
- **UI — Set Episode Order counts a file two Plex libraries hold once.**
- **UI — A segmented control changes its chosen item at once.**
- **UI — Custom Color stands apart from the swatches above it in every title tag dialog.**
- **UI — The Icon library tab leaves no blank cells.**
- **UI — Set Episode Order says which episode list a Jellyfin or Emby order lacks, and what to do.**
- **UI — Metadata Matches names the provider to turn on.**
- **UI — The Filter Preset Builder's column box ends a shortened source in an ellipsis in Firefox.**
- **Settings — An idle web worker gives its memory back to the system.**
- **UI — The result of a task the page waited on shows in the corner, not beside the last button
  pressed.**
- **UI — The websites write the version as the release is named, such as 0.1.0-beta.**
- **UI — Edit Tracks names every regional language and writes its tag the same way everywhere.**
- **Library — The refusals for a Media Type, a media_type in config.json, and a title folder
  exception name their path as Show Paths As says.**
- **UI — Edit Tracks shows every Info chip whole in windows from about 1140 to 1400 pixels wide.**
- **Library — The Add Library Path dialog names every path as Show Paths As says.**
- **Library — The messages about a library path listed twice, a media server bound to a path, and a
  path that overlaps a work folder name their paths as Show Paths As says.**
- **Internal — The title of the GitHub release writes the version as the release is named.**
- **UI — A media server's cell on an Episode Matching card says what Set Episode Order read.**
- **UI — Set Episode Order keeps a line for each series in its stored log.**
- **UI — Order Now names the order a media server shows.**
- **UI — The message after Set in Plex names both Matches areas.**
- **UI — The CSV files of Media Server Matching and Episode Matching are written the same way.**
- **Tasks — Finish Media Server Reads makes one task history row for each run.**
- **Processing — A waiting subtitle whose video changes is read again.**
- **Docs — The guide to episode names says where a media server's wrong episodes are listed, and
  that Plex still lists TVDB's orders.**
- **UI — A Delete and Blacklist that Bazarr refuses says Bazarr's answer in plain words.**
- **UI — Set Order no longer moves the Episode Matching page.**
- **Connections — Undo writes back the .plexmatch hints that Set in Plex emptied.**
- **UI — A card drawn again above the screen no longer moves the card you are reading.**
- **UI — A card of Media Server: No Match says when its series moved.**
- **UI — The counts of Episode Matching and Media Server Matching follow every change.**
- **UI — The icon of an app under a season table opens the series in that app.**
- **Processing — Restyle Punctuation and Capitals adds no bracket where a brace stands in for one.**
- **UI — New Subtitles keeps a subtitle's language whole in a narrow window.**
- **Processing — A line Keep Every Line places shows with at most one other line.**
- **UI — Sync to Audio shows each line's own new times when parts cross.**
- **UI — Delete and Blacklist on New Subtitles answers at once when Bazarr is slow.**
- **UI — A Fix row whose styling changed shows what changed.**
- **UI — Move to Trash on New Subtitles takes the trashed rows off the page at once.**
- **UI — Fix in Edit Subtitles shows text between angle brackets that a player shows.**
- **Processing — Fix keeps every word when it repairs a brace or a tag.**
- **Processing — Restyle Punctuation and Capitals keeps a line that repeats.**
- **UI — The Flags button of Label stands on the line of the other controls.**
- **Processing — A line taken out in Sync to Audio stays out while Keep Every Line is on.**
- **Processing — Sync to Audio writes the kept lines in the order they start.**
- **UI — The video in Sync to Audio plays the audio track the check listened to.**
- **UI — The strip of Sync to Audio draws speech only for the audio track the check listened to.**
- **UI — Metadata Matches keeps its place after an action draws cards again.**
- **UI — The Tracks Preset Builder's Result shows what Apply writes for a language cleared by hand
  in Edit Tracks.**
- **UI — The Tracks Preset Builder's Result shows the hand edits of a file the preset skips.**
- **UI — The Tracks Preset Builder opens from Edit Tracks when many files hold a hand edit.**
- **Tasks — Find Tracks Longer Than Video skips a file in which no compared track has a duration.**
- **UI — A library path chosen with Add Anyway whose save is refused for another reason says that
  reason beside Save.**
- **UI — Closing a dialog whose row is gone puts the focus on the next row.**
- **Tasks — A rescan held past the 12-hour limit waits as one run while the media manager does not
  take it.**

### Security

- **Desktop — The desktop window is built with serde_json 1.0.157 and serde 1.0.230.**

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
