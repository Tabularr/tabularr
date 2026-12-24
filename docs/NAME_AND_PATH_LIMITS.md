---
covers:
  - setting:library.long_names
  - setting:library.windows_path_limit
  - src/Core/Files/FittedFileName.php
  - src/Core/Files/FileNameShortener.php
  - src/Core/Files/FileNameTitle.php
  - src/Core/Files/ReleaseNameWords.php
  - src/Core/Files/NameLengthUnit.php
  - src/Core/Files/WholeWordShortener.php
  - src/Core/Files/TitleCutRules.php
  - src/Core/Files/LongNamePolicy.php
  - src/Library/Rename/RenamedNameFitter.php
  - src/Tasks/Plans/FileOperationNamePlanner.php
  - src/Tasks/Batch/Results/ShortenedNameReport.php
  - src/Core/Files/TitleFolderCut.php
  - src/Tasks/User/Rename/TitleFolderShortening.php
  - tests/Unit/Core/Files/FileTransferNamePolicyTest.php
---

# Name and path limits

Every file name the app writes passes through one policy before it reaches the disk. The
policy fits the name to the name limit of the folder it goes to, 255 UTF-16 units on a local
Windows drive and 255 bytes on a network share and on every other host, and to the Windows Path
Limit when the user asks for it, by cutting only the title. It
never shortens a folder. Shorten the Title Folder of Shorten Long Paths for Windows and Shorten Long
Titles of the two tasks that rename title folders do, when a person turns them on. Restore, Undo, and put back bring back the exact name and are refused
only past the name limit.

## Reasons

- A name past the name limit can never be written, and the OS says so only after the work is done.
  A version tag that stamps a 253-byte name to 259 bytes fails the final rename after a whole
  remux, so every producer fits its name before any tool runs.
- Folder names belong to Sonarr, Radarr, and the user, so the policy never shortens one. The
  exceptions are Shorten the Title Folder of Shorten Long Paths for Windows and Shorten Long Titles of
  Rename Title Folders to Match Media Manager and Rename Title Folders from Template. A person turns
  each on for a run, preset, or schedule, and each cuts only the title part of a title folder's name.
  Sonarr or Radarr moves the folder of a title it holds, so it holds the new path too. A title that
  no Sonarr or Radarr holds keeps its folder in the first, and Rename Title Folders from Template
  renames it on the disk.
- The Windows path limit is a Windows client's problem. The default never applies it on a host
  that is not Windows, and the app never assumes a Windows client.
- Restore and Undo exist to put back what was there, so they bring back the exact name.
- A name that is not UTF-8 is written as it is when it fits and refused when it does not, because a
  cut needs whole characters.
- Each limit is measured in the unit its file system counts. NTFS counts a name in UTF-16 units
  and ext4, XFS, Btrfs, and APFS count bytes, so a name in a three-byte alphabet reaches the limit
  at 85 letters on Linux and at 255 on a local Windows drive, and a Windows client counts a path
  in UTF-16 units.
- A Windows host that writes to a network share counts a name in bytes, because the server behind
  a Samba share often keeps its names on ext4 and refuses a name of more than 255 bytes that NTFS
  would hold. Nothing on the host says what file system the server has, and a byte count is never
  smaller than a unit count, so bytes are right for every server.

## Limits

| Limit | Value | Measured as | Applies |
|---|---|---|---|
| Name | 255 | UTF-16 units of the final component on a local Windows drive, and UTF-8 bytes on a network share and on every other host | Always |
| Windows path | 259 by default, 64 to 32767 | UTF-16 code units of the client path | Only under Fit Windows Paths |

- `FittedFileName::MAX_LENGTH` is the one constant for 255, and `FittedFileName::length()` is the
  one measure of a name, which every producer, refusal, and fit uses. It takes the
  `NameLengthUnit` of the folder the name goes to, which `NetworkShareLookup::nameLengthUnit()`
  gives: bytes on a host that is not Windows, bytes for a UNC path or a drive `GetDriveTypeW`
  calls remote, and UTF-16 units for any other Windows folder. A long-path spelling such as
  `\\?\UNC\nas\tv` is read as the path it names. A name that is not UTF-8 is measured in bytes in
  either unit, because only a Linux file system holds one.
- `FittedFileName::measure()` names a length in the folder's unit, as bytes or as characters, for
  a message. A text the settings search reads must be a literal, so the File Naming page names
  both units.
- A working name that `FittedFileName::fit()` makes, such as a temp or staging name, is fitted in
  bytes on every host, because it may be written to a share and nobody keeps it.
- A name that `TempDirectoryNames::waitingName()` gives leaves 16 bytes free, because a tool adds an
  ending to it, such as the splitter's `_segments.csv` and the joiner's `.chapters.xml`, and a name of
  255 bytes with one more ending is a file that cannot be created.
- `WindowsLongPath::MAX_USABLE_LENGTH` is the path default, MAX_PATH less its terminating NUL.
- The client path is the real path on a Windows host. On any other host it is the path mapped
  through `path_mappings` by `MountMapResolver::clientPathForMeasurement()`. A path no mapping
  covers is measured as it is, and the resolver logs that once per root at debug.
- `MountMapResolver::utf16Length()` counts a supplementary character as two units.
- A scan reads what is already on disk, where Linux refuses a path of 4,096 bytes or more,
  `FileChangeClassifier::LINUX_PATH_MAX`. A folder past it is reported as too long rather than
  as a permissions problem, in the scan's closing sentence and its warning, and its indexed rows
  are kept. A file past it gets the same reason in its log line.

## The setting

Settings, File Naming, Long Name Handling is the first section of the page. Its key is
`library.long_names`, stored in the database, and the path limit is
`library.windows_path_limit`.

| Option | Name over the name limit | Path over the Windows limit |
|---|---|---|
| Automatic | As the option it resolves to | As the option it resolves to |
| Refuse | Refused before any work | Not checked |
| Fit File Names | Title cut to fit | Not checked |
| Fit Windows Paths | Title cut to fit | Title cut to fit |

- `AutomaticSettings::longNames()` resolves Automatic to Fit Windows Paths on Windows and to
  Fit File Names on every other host. The row shows the derivation, such as "Fit File Names,
  because Tabularr runs on Linux", and the option's description in the open menu says it too.
- The Windows Path Limit row shows only while the resolved option is Fit Windows Paths.
- `LongNamePolicy` reads both settings on every call, so a long-lived FrankenPHP worker
  follows a saved change on its next decision. Nothing latches the resolved mode.

## The shortener

`FileNameShortener` in `App\Core\Files` is a pure class that fits one name and never touches
the disk. `LongNamePolicy` is its only caller and supplies the mode, the limits, the mapped
client folder, and the Sonarr or Radarr layout.

### Protected tokens

The title is the only part that is cut. `FileNameTitle` finds it.

| Protected | Example |
|---|---|
| Episode marker | `S01E04`, `S01E04E05`, `1x04`, `E04`, `Ep04`, `Episode 4`, a number after a spaced hyphen such as ` - 04`, ` - 104`, or ` - 104-105`, a daily air date such as `2024-03-15` or `2024.03.15` |
| Part index of a split video | `cd1`, `pt2`, `Part 1`, `disc a` |
| Year and numbers in parentheses | `(2020)`, `(1)` |
| Bracketed and braced tags | `[WEBDL-1080p]`, `[CMv2]`, `{tmdb-603}`, `{edition-Extended}` |
| Release group | ` -SubsPlease`, `]-Group`, and `-GRP` at the end of a name with no space |
| Release words and what follows them | `WEBDL-1080p Proper`, `Bluray-1080p`, `1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb`, `2019.1080p.BluRay` |
| Extension | `.mkv`, or a compound one such as `track3.en.mka` a caller names |

- When the format of the Naming Formats that the file takes is set and matches the name, its title
  token marks the title. An episode takes the format of its series' type in Sonarr, as
  [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md#the-series-type) says, and a movie the Standard Movie Format. Otherwise the title is the longest unprotected span
  after the episode marker.
- The episode marker covers every notation a scan reads an episode from, and the part index
  every part word `MediaKind::partTokens()` lists, because a cut that dropped either would leave
  a file the next scan can place in no episode, or two parts of one video with the same name.
  `ShortenedNameKeepsItsEpisodeTest` has `EpisodeParser`, `AbsoluteEpisodeName`, and
  `MediaPartParser` judge each cut, so a notation the scan learns to read fails there until the
  marker covers it.
- `ReleaseNameWords` lists the words that are not a title: every quality name Sonarr, Radarr, and
  Lidarr write, copied from each project's `Quality.cs`, and the resolutions, sources, codecs,
  audio formats, and flags a scene release puts after its title. Sonarr's and Radarr's default
  formats end with `{Quality Full}` without brackets, so everything from the first such word to
  the next ` - `, or to the end of the name, is protected. A word inside brackets is passed over,
  because the brackets are protected anyway and a layout may put the title after them.
- A word that is also English, such as "WEB" or "PROPER", counts only in a scene release's
  capitals, "Unknown" only as the last word, and a year only when dots or underscores join it, so
  a title keeps its own words. A title that holds a release word keeps the words from it on, so a
  cut there drops less, never more.
- A name with no recognizable structure, such as a music file, is cut at the end of its stem.

### Cut rules

- The cut lands on a UTF-8 character boundary through `mb_strcut`.
- Trailing spaces, dots, underscores, and dashes before the cut are trimmed, then `...` is
  appended. A title that already ends in `...` loses it first, so a fitted name carries one
  marker and fitting it again changes nothing.
- An episode title keeps at least `SettingsRegistry::FILE_NAME_EPISODE_MIN_TITLE` characters
  and a movie title `FILE_NAME_MOVIE_MIN_TITLE`. A name that does not fit at the minimum is
  refused.
- A name a template wrote for two or more episodes, such as `S01E01E02` or the absolute numbers
  ` - 107-108`, whose format names the title with `{Episode Title}` or `{Episode CleanTitle}`, holds
  the episodes' titles joined with ` + ` or ` and `, as Sonarr joins them. `FileNameTitle::episodeTitles()`
  splits them, and the shortener tries the forms of Sonarr 5.0.0.3119's `FileNameBuilder.GetEpisodeTitle`
  in its order: the first and the last title around `...`, then the first title before `...`, then
  a cut of the first title, trimmed of spaces and dots only. Two titles skip the first form, because
  the first and the last title with the dots are as long as the joined titles. So a name that has the
  room Sonarr gives it gets the name Sonarr gives it, while the room it keeps for the names of
  subtitle files stays as "Sidecar allowance" says. The episode numbers are read outside the title
  token, so a title of one episode that holds ` + `, or one that starts with a number range such as
  `1-800-Collect`, is cut at its end as before. `FileNameTitle::$episodes` counts the episodes those
  numbers name, a range from its first to its last, and a title that splits into more pieces than
  that holds the joiner itself, as the clean title `Pride and Prejudice` does, so the name cannot say
  where one title ends. A rename that wrote the titles knows them, so it hands them along:
  `TemplateContextLoader` keeps a file's titles and clean titles in `TemplateContext::$episodeTitles`,
  an `EpisodeTitles`, Rename from Template passes the context's to `RenamedNameFitter::fit()` with the
  name it wrote, and the preview's `bulkRenameFittedNames()` loads them when the dialog's mode is a
  template, so the preview and the run cut alike. `FileNameTitle::aroundTitles()` finds the titles
  joined in the stem, wherever they stand and whatever template wrote it, and the shortener cuts by
  them as Sonarr cuts its own. A name that does not hold them joined, and a name Tabularr did not
  write, such as one a media manager wrote or one a person typed, is cut as before, so its joined
  titles are cut at their end as one title is. Sonarr 5.0.0.2742 and 5.0.0.3119 have the same
  `FileNameBuilder`, and Sonarr 5.0.0.2742 on a lab guest wrote the same names as Long Name Handling
  with the titles known for every case the private `verify/six-picks-and-episode-texts-2026-12-16`
  lists, those whose titles hold ` and ` or ` + ` among them.

### Whole-word cuts for Shorten Long Paths for Windows

`WholeWordShortener` in `App\Core\Files` is a second pure fitter, which only
[Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) reaches,
through `LongNamePolicy::shortenAtWholeWords()` and `RenamedNameFitter::shorten()`. Every other
producer keeps the character cuts above, because their names come from Sonarr, Radarr, or a
template and a person never chose how far they may be cut.

- It finds the title with `FileNameTitle`, so it protects the same tokens, and `FileNameTitleKind`
  says whether the title is an episode's, a movie's, a show's, or a plain name's.
- A word ends at a space, the wide space U+3000, a dot, or an underscore, and holds a letter or
  a digit, so a lone `-` is not one. A cut keeps whole words, drops the spaces, wide spaces, dots,
  dashes, underscores, commas, colons, and semicolons after the last of them, and appends `...`.
- A title with none of these is one word, and it is cut after a whole character instead, a
  character being a grapheme cluster (`\X`), so a Thai vowel mark or a joined emoji stays whole.
  `WholeWordFit::titleInCharacters` tells the report that the title was cut after a character.
- A scene name such as `Show.S01E01.Title.1080p.WEB.x264-GRP.mkv` keeps its quality, source,
  codec, and release group outside the title, so its title is cut at a dot between the title's
  words, as `Show.S01E01.The.Very...1080p.WEB.x264-GRP.mkv`, whose three dots stand for the dot
  that followed the last word kept.
- A cut is made only when it gives a name shorter than the current one, in UTF-16 units and in the
  folder's unit. When the cut at the fewest characters is not shorter, as in `Alpha Beta Gamma I`, the
  title keeps every word, `fewestWouldNotBeShorter` says why, and the name at its fewest is the
  current name, so the folder advice never asks for more than the whole title needs.
- `TitleCutRules` carries the task's three options. The episode or movie title loses words while
  it keeps at least `fewestTitleCharacters` characters, so the shortest cut keeps the fewest
  whole words that reach that count, and a title no longer than that is never cut. The show's title
  that `FileNameTitle::beforeIdentity()` finds loses words only when `shortenShowTitle` is on,
  only once the episode title is at its fewest, and while it keeps `fewestShowTitleCharacters`.
  `seriesShowTitle` is the show's title Shorten Long Paths for Windows decided for every episode of
  a season folder before the run renames any file. A name whose show's title is a longer form of
  the same words starts from that one, so every episode of the folder carries the same show's
  title and its episode title is cut only as far as its own path still needs. That show's title is
  never cut further for one episode, so an episode it does not fit fails as too long rather than
  carry a show's title, cut inside a word, that no other episode of the folder has.
  `WholeWordCut` counts the characters as graphemes. The character minimums in `SettingsRegistry`
  do not apply, because the task's own floors replace them.
- A sidecar and a name that is not UTF-8 are never cut.
- A name within the folder's name limit whose path is within the limit is kept, even when it leaves
  no room for the sidecar suffix, because the task shortens paths and a name in an alphabet of two
  or three bytes a letter is close to 255 bytes while its path is short. A name that is cut keeps
  the room in the name as well as in the path.
- It returns a `WholeWordFit` rather than a refusal: the fitted name or none, the words each title
  kept, and the client lengths a report needs. `lossForWholeName()` and `lossAtFloors()` say
  how many characters the folders would have to lose, and the task names the longest folder under
  the library root as the one to shorten.

### Title folder cuts for Shorten the Title Folder

`TitleFolderCut::parts()` reads a title folder's name as the tags that open it, its title, and
everything from the first year or tag after the title on, and `TitleFolderCut::cut()` cuts only the
title, at whole words with `...`, and keeps the rest whole, whatever stands between its tags, such as
` - ` or `_`. A tag is anything in brackets or braces, such as `{tvdb-349109}`, and an ID tag in
parentheses, such as `(tmdbid-603)`, which Jellyfin 12 reads. A name with nothing after its title is
cut without the three dots, because they would end the name and Windows keeps no folder name that
ends in a dot. The title keeps at least Fewest Characters Kept in the Folder's Title, by the rule of
the file name floors.

A name with no year in parentheses can hold the year Replace Special Characters wrote when "(" and ")"
are among its extra characters: four digits with the same text on both sides, as `_2024_`, a dot and
the year after a space or a sign, as ` .2024` or `_.2024` at the end of a name, or a year from 1800 to
2199 that stands alone, as a space or a blank replacement writes it. Such a year counts only at the end of the title,
with nothing but signs before the first tag, and the three dots of an earlier cut never stand after
it, so `Blade Runner 2049 _2017_` keeps 2049 in its title.

The separator that a naming puts before the year belongs to the title, and a cut drops it, as it does
before a year in parentheses. Where the separator is the replacement too, `Starship!_(2026)_{tvdbid=1}`
becomes `Starship!__2026__{tvdbid=1}`, so a text that stands on both sides of the year and is one text
twice is the separator and the replacement. That holds only where the year touches the title and a tag:
a space beside it, the end of the name, or two tags with nothing between them says that the naming has
no such separator. Two readings stay open, because the name alone cannot settle them. A replacement of
two equal characters, such as `--`, in a naming with no separator and one tag loses one of the two
before the year, and a blank replacement beside a separator such as `_` reads as `_` on both sides. The
year and every tag stay in both.

The name alone cannot tell a year that a digit as the replacement, or a blank one with no space before
the year, joins to the title, as `Eighty Six2021` or `Eighty Six020210`, from the title, nor a name
whose naming writes no year, as `Wonder Woman 1984 {tmdb-464052}`, from one that ends in its year.
`TitleFolderShortening` therefore passes the title's years in the library to `TitleFolderCut::cut()`,
the title's own year and each media manager's, through
`MediaTitleFolderChoiceRepository::yearsOfTitleAt()`, and with them the year is that year where it
ends the title, with nothing but signs after its four digits or with the same text on both sides of
them, and no other number is. `Eighty Six2021` keeps `2021`, and the 1984 of `Wonder Woman 1984`,
whose year in the library is 2020, is cut as the title. A year in parentheses is the year as before,
and a title that is only its year's number, as `1984`, stays the title. A title that the library holds
no year for is read by the name alone, as above, and then keeps its title's last number as a year.

Shorten Long Titles uses the same parts of the name through `TitleFolderNameOptions`, from the name
the media manager or the folder format gives with the year still in its parentheses, and cuts the
title with `TitleFolderCut::toMostCharacters()` to Most Characters in the Title, the three dots
included, whatever the length of any path. A title written without spaces is cut after a whole
character. With nothing after the title, the cut ends without the three dots. Both cuts work from
these parts, so a second run of either changes nothing, and Shorten the Title Folder gives the name
Shorten Long Titles gives when it needs the same room, but for the two readings above. A cut of Shorten Long Titles never ends inside
braces or brackets, so it keeps or drops a group such as `{Rail Zeppelin}` whole.

A title that holds braces or brackets, such as Sonarr's `Lord El-Melloi II's Case Files {Rail
Zeppelin} Grace note`, would end at its first brace, and the rest would be read as tags. Rename Title
Folders to Match Media Manager therefore passes the title the media manager holds, the
`managerTitle` of `MediaManagerFolderSuggestion`, and when the suggested name starts with that title,
as written, in another case, or with its colon written in any of the ways Sonarr and Radarr offer
under Colon Replacement, the title runs to its end and is cut there, while the year
and every real tag after it stay. A title no media manager holds, as in Rename Title Folders from
Template, which renames only the titles no Sonarr or Radarr manages, ends at its first brace or
bracket as before: the part from there on is kept whole, so the folder keeps its name when the part
before the brace is no longer than the limit, and only that part is cut when it is longer.

Neither option asks whether the folder's name holds an ID. A person who turns one on gets the
shorter name, and the option's description says that a media server could match a name without an ID
to another work. CONNECTIONS.md "Folder IDs" lists the spellings each server reads.

`TitleFolderShortening` uses it only for a file whose name, cut to its floors, still leaves the
path too long. It measures every video below the title folder, so the folder is cut once, by the
most any of its files needs, and asks the title's Sonarr or Radarr to move the folder with
`moveFiles`, as Rename Title Folders to Match Media Manager does. Before it asks, it marks the new
name as kept on purpose in `media_title_folder_choices` with the reason `shortened`, so a run
stopped at any point leaves the folder either moved and kept or not moved, with a mark that matches
no folder and so holds nothing back. When the media manager refuses the move, or holds the title at
another folder, nothing moved, so the title gets back the mark it had before, or none. A request
it accepted keeps the mark even when the run stops waiting, because the media manager can still
finish the move. A folder whose new name a folder or file beside it already has keeps its name,
and nothing is asked, because Sonarr and Radarr move a folder onto one that is there by moving its
files into it and replacing any file of the same name. `ServarrFolderRenameProcessor` refuses that
move for Rename Title Folders to Match Media Manager too, in a dry run as well, unless the two
names differ only in letter case. Two titles of one run whose shorter names would be the same
cannot both take it, so the second keeps its name. The run holds the folder and its files from before
it asks until the move is done, as TASK_ENGINE.md "Files that move along" says. `MovedTitleFolder`
waits for the move and moves every stored path under the old folder to the new one with `MediaLocationMoveRepository::rewrite()` in one
transaction, so the title and its files keep their IDs, their history, and the kept mark. It does
that before it tells the media servers, because a media server's answer about a folder the library
does not hold yet would add a second title there. A run stopped between the move and that write
leaves the rows at the old folder, and the next library scan, or the next task that works on a file in
the new folder, moves the title and its shortened file names to the folder its media manager lists, as MEDIA_IDENTITY.md "A title folder moved
outside the app keeps its title" describes. When the media manager took the request and its
command could not be read to the end, the run looks at the folder itself, and a folder this host
sees at its new path is followed as a finished move, because a move the media manager made
without saying so still leaves the title's rows at a folder that is gone. When another title already
stands at the new folder, the rows stay and a warning says so, and when a library scan has moved the
title there itself, there is nothing left to move. A media manager that has not finished a move in 10
minutes is asked for no other folder in that run, and the files that need one are deferred.
The run then follows the files to the new folder and tells the media servers. Each name the task
gives a file is recorded in `media_file_shortened_names`, by the file's path, so Rename Files in
Media Manager leaves it alone until something else renames the file.

A file that fits only because the folder is shorter keeps its
own name and counts as changed, because its path changes.

### Sidecar allowance

A video's budget is the limit less the longest sidecar suffix beyond its own extension. The
suffixes are those of the sidecars that move with it and a standard `.en.forced.srt`, so a
subtitle saved later still fits. The allowance applies under every mode, so Refuse also
refuses a video whose name fits the name limit but leaves no room for that suffix.

A sidecar is never cut, because a cut sidecar no longer pairs with its video. A caller passes
`pairedSidecar`, and a sidecar whose paired name does not fit is refused.

### Refusals

A refusal is a `Result::fileSystemFailure` that names the length the name needs and the limit,
in bytes or, on a local Windows drive, in characters.
Under Fit Windows Paths it also names the client path length, the limit, and the folder
length. It ends with a sentence pointing to what chose the mode. It carries
`LongNameFailure::Refused` as its failure reason, which is how a batch tells a refusal from a
failure.

| Reference | When |
|---|---|
| `LongNamePolicy::SETTINGS_REFERENCE` | The setting chose the mode |
| `LongNamePolicy::TASK_OPTION_REFERENCE` | A task's Long Name Handling option overrode it |

The reference is plain text because task logs and file reports render text, and the Core and
domain callers may not depend on the Web presenter. `FileNamingLongNamesViewTest` pins the
setting reference to `AppLink::text(SettingsDestination::FileNaming)`.

## Policy entry points

| Method | Use |
|---|---|
| `LongNamePolicy::fit()` | Fits a path's name to the current mode, or to a task's override |
| `LongNamePolicy::shortenAtWholeWords()` | Cuts whole words to fit Windows paths of a caller's own limit, whatever the setting says, for Shorten Long Paths for Windows |
| `LongNamePolicy::exactNameRefusal()` | Checks a name restored exactly against the name limit only |
| `FileInstaller::planNewVersionPath()` | Plans a new version's name before a tool runs |
| `RenamedNameFitter::fit()` | Fits a rename's new name, shared by a task and its preview |
| `RenamedNameFitter::shorten()` | Shortens a file's current name at whole words, with room for its sidecars, for Shorten Long Paths for Windows |
| `FileOperationNamePlanner::fit()` | Fits a move, copy, import, or upload destination with its sidecars |

A name the write does not change is never fitted or refused. A version tag bump, a container
change, or a rename changes it, so a file edited in place under its current name is exempt.

Names that differ only past the cut fit to one name. `planNewVersionPath()` refuses a fitted
name another file already holds, so the second copy fails before its tool runs rather than at
the install.

## Scope

| Write | Under the policy |
|---|---|
| A new version installed by a task, and a version tag bump-rename | Yes, through `FileInstaller` |
| Sidecars following a video | Yes, as paired sidecars, through `SidecarFiles::renameWith()` for a rename and `FollowingSidecars` for a move or copy |
| Accepted staged output | Yes, through `StagedOutputInstaller` |
| A rename task, the bulk rename, and their previews | Yes, unless the task's option overrides it |
| A move, copy, import, or upload into a folder | Yes. Only the file name changes. |
| An extracted track, a split part, an uploaded or received subtitle | Yes |
| A folder the app creates | Checked against the name limit by `FileTransfer` and never shortened |
| Restore, Undo, and put back from the trash | Exempt. Exact name, refused only past the name limit. |
| Temp, staging, trash, and other app-internal names | Exempt. `FittedFileName::fit()` hashes them to fit. |
| A scan | Exempt. It reads and never writes. |

The app renames no folder itself. [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md) asks Sonarr or Radarr to rename.

## Task options

`LongNamesTaskOption::FIELD` is one shared option, Long Name Handling, with File Naming Setting,
Refuse, Fit File Names, and Fit Windows Paths. File Naming Setting is every task's default and
follows the setting. Any other choice decides for that run alone, under the three-tier precedence in
CODING_STANDARDS "Task options — three tiers, one owner".

| Task | Long Name Handling |
|---|---|
| [Rename Files](../site/content/manual/manage-tasks/rename-files.md), [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md), [Rename from MediaInfo](../site/content/manual/rename-tasks/rename-from-mediainfo.md), [Rename Files to Episode Order](../site/content/manual/rename-tasks/rename-files-to-episode-order.md), [Replace Special Characters in Filenames](../site/content/manual/rename-tasks/replace-special-characters-in-filenames.md) | Declares the option |
| [Rename Temporary Episode Titles](../site/content/manual/rename-tasks/rename-temporary-episode-titles.md), [Rename Files in Media Manager](../site/content/manual/rename-tasks/rename-files-in-media-manager.md) | Declares the option, and a shortened suggestion is written by the app |
| Bulk Rename dialog | The same choice, neither saved with a preset nor remembered |
| [Rename Subtitle Files](../site/content/manual/subtitle-tasks/rename-subtitle-files.md) | Follows the setting and refuses rather than cuts, because it writes sidecars |
| [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) | None. It always fits Windows paths to its Maximum Path Length, at whole words, and a file that cannot fit fails with the folder to shorten, unless Shorten the Title Folder is on and Sonarr or Radarr can move the title folder to a name that fits |
| [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md), [Rename Title Folders from Template](../site/content/manual/rename-tasks/rename-title-folders-from-template.md) | None, because they rename folders. Shorten Long Titles is their own option |

An undo of a rename is never fitted, because it restores names exactly.

## Reporting

- A task whose name was shortened adds "Name shortened to fit" with both names to its file
  report, through `ShortenedNameReport` or `DestinationReport::withShortenedName()`.
  `FileReplacement::requestedPath` carries the name asked for.
- Shorten Long Paths for Windows reports what each title kept and the new path length, under the code
  `FileReport::CODE_WHOLE_NAME`, so the task monitor shows the whole name, wrapping, with the cut
  words struck through. A file it cannot fit fails under the same code, with the lengths and the
  folder to shorten, and the run's closing note names at most three such folders, the ones that
  must lose the most, and counts the rest. A sidecar of a
  video is no row of its own, because the task carries sidecars as every renaming task does,
  and the video's row names each one under Sidecars. Two files of one folder whose shorter names
  would be the same both fail before either is renamed, because the folder's shorter names are
  measured once before the run renames any of its files.
- A refusal skips the item with the refusal as its reason, before any tool runs.
  `AbstractBatchProcessor` skips any item whose failure cause chain holds
  `LongNameFailure::Refused`, with the summary `LongNameFailure::SUMMARY`, so a processor
  that wraps the planning failure still reports a skip.
- The bulk rename preview asks `POST /partials/ctx-dialog/bulk-rename/fitted-names` for each
  new name. It marks a shortened row and shows a refused row as skipped, with the reason on
  hover, and the run writes the names the preview showed.
- The Move to Folder and Copy to Folder dialogs ask
  `POST /partials/ctx-dialog/path-operation/fitted-name` for the name of a single file, which
  the `FileOperationNamePlanner` of the run fits. The To line shows the fitted name with a
  note, and a refused name shows its reason. A selection of several files or of folders shows
  only the destination folder, and the run fits each name.

## Guards

- `FileTransfer` refuses any destination component past the name limit before the OS sees it, for
  every operation and with no exemption. Only a producer defect reaches it.
- `FileTransferNamePolicyTest` lists every `FileTransfer` caller in `src/` with its class:
  fitted, exempt restore, or exempt internal, and a reason. A new caller with no class fails.
  It follows typed properties, parameters, aliases, traits, parents, closures, and methods
  that return a transfer.

## Adding a producer

1. Fit the final name through `LongNamePolicy::fit()`, or through `RenamedNameFitter` or
   `FileOperationNamePlanner` when the write is a rename or a destination folder.
2. Pass the video's sidecar suffixes, or `pairedSidecar` for a sidecar, and a compound
   extension for a name whose tail must stay whole.
3. Fit before any tool runs, and skip the item with the refusal when it fails.
4. Classify the new `FileTransfer` caller in `FileTransferNamePolicyTest` with its reason.
