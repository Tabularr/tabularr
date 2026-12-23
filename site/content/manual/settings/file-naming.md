---
title: File Naming
description: File Naming decides what a task does with a name too long for the disk or for Windows, how it marks a file it changed with a version tag that survives a Sonarr or Radarr rename, and the naming formats files and folders are renamed with.
order: 7
where:
  - Settings → File Naming
covers:
  - page:Settings.FileNaming
  - src/Web/Views/pages/settings/file-naming.php
  - src/Web/Views/partials/settings/file-naming
  - web/assets/js/app/settings-version-tag.js
  - src/MediaProcessing/Metadata/VersionTagEditor.php
  - setting:library.long_names
  - setting:library.windows_path_limit
  - setting:tasks.version_tag.enabled
  - setting:tasks.version_tag.prefix
  - setting:tasks.version_tag.wrap
  - setting:tasks.version_tag.placement
  - setting:library.sonarr_layout_source
  - setting:library.sonarr_episode_filename_layout
  - setting:library.radarr_layout_source
  - setting:library.radarr_movie_filename_layout
  - setting:library.sonarr_daily_episode_format
  - setting:library.sonarr_daily_episode_format_source
  - setting:library.sonarr_anime_episode_format
  - setting:library.sonarr_anime_episode_format_source
  - setting:library.sonarr_series_folder_format
  - setting:library.sonarr_series_folder_format_source
  - setting:library.sonarr_season_folder_format
  - setting:library.sonarr_season_folder_format_source
  - setting:library.radarr_movie_folder_format
  - setting:library.radarr_movie_folder_format_source
  - src/Config/Model/NamingFormat.php
  - src/Library/Rename/NamingFormats.php
  - setting:tasks.version_tag.servarr_format_count
help:
  - page:Settings.FileNaming
---

Come here when a task refuses a file because its new name is too long, or when you want the files a task changed to have a mark you can find and filter on. Every task that writes or renames a file follows these settings.

## Long Name Handling

| Setting | What it does |
|---|---|
| {setting:library.long_names} | What happens to a new name longer than a file name can hold, which is 255 characters on a local Windows drive and 255 bytes on Linux, on macOS, and on a network share. *Refuse* stops the task before it writes. *Fit File Names* shortens the episode or movie title, or the end of a name with no title, until it fits, and marks the cut with three dots. A video's name leaves room for its sidecars. *Fit Windows Paths* also shortens until the whole path fits the limit below. *Automatic* is *Fit Windows Paths* on Windows and *Fit File Names* elsewhere, and the menu and the row say which it chose. |
| {setting:library.windows_path_limit} | The longest path a Windows computer that opens your library can handle, counted from its drive letter. When Tabularr runs on another system, *Client Path Translation* supplies that letter. 259 suits Windows without long path support. It only shows while names are fitted to Windows paths. |

Shortening never touches the episode number, the year, the bracketed tags, the release group, the extension, or the folder names. Once the title is as short as it can go, the show name is shortened too, and a name that still doesn't fit is refused.

The titles of a file that holds two or more episodes are shortened as Sonarr shortens them: the first and the last title stay with `...` between them, or the first alone when both are too long. A title can hold the word that joins the titles, as `Pride and Prejudice` holds "and", and then only the rename that wrote the titles knows where one ends. {task:edf12298} knows them, so it shortens such a name where the first title ends, as Sonarr does. Any other name whose titles hold the joining word is shortened at the end of its titles.

## Version Tag

A version tag is a short token in a file's name, such as `TBv1`, that marks the file as changed by Tabularr. A later change raises the number, so `TBv1` becomes `TBv2`.

| Setting | What it does |
|---|---|
| {setting:tasks.version_tag.enabled} | When this setting is on, new runs add the tag unless a run turns it off. It is off on a new install, and each run can still turn it on. |
| {setting:tasks.version_tag.prefix} | The letters before `v` and the number, so `TB` gives `TBv1`. After you change the prefix, Tabularr no longer recognizes a tag written with the earlier one, so that tag stays as it is and the next change adds a tag with the new prefix beside it, as in `[TBv1][CMv1]`. Choose the prefix before the first run. |
| {setting:tasks.version_tag.wrap} | How the tag is written: *Brackets* as `[TBv1]`, *Parentheses* as `(TBv1)`, *Dotted* between two dots, *Space* on its own, or *Automatic*, which follows the *Custom Formats* token of the file's format below. |
| {setting:tasks.version_tag.placement} | Where a new tag goes: the *Custom Formats Slot*, before or after the quality, before the release group, or at the *End of Filename*. *Automatic* follows the file's format below. A tag already in the name stays where it is, and only its number goes up. |

The *Sample* under *Placement* shows an episode's file name with the tag, written as these settings and the *Standard Episode Format* below say, so a change to *Wrap* or *Placement* shows right next to it. It includes changes you haven't saved yet.

## Naming Formats
<!-- earlier name: filename-layouts -->

These are the formats Sonarr and Radarr name files and folders with, one row each, under the names they have there. {task:edf12298} names files with them when the run has no template of its own, {task:dc7f9e6d} names the folders of the titles Sonarr and Radarr do not manage, and the format of a file also says where the version tag goes and helps *Long Name Handling* find the title in its name.

| Format | What it names |
|---|---|
| {setting:library.sonarr_episode_filename_layout} | An episode file of a series whose *Series Type* in Sonarr is Standard, or of a series no Sonarr manages. |
| {setting:library.sonarr_daily_episode_format} | An episode file of a series whose *Series Type* in Sonarr is Daily. A special takes the *Standard Episode Format*, as it does in Sonarr. |
| {setting:library.sonarr_anime_episode_format} | An episode file of a series whose *Series Type* in Sonarr is Anime. An episode Sonarr has no absolute number for, such as a special, takes the *Standard Episode Format*, as it does in Sonarr. |
| {setting:library.sonarr_series_folder_format} | The folder of a series. |
| {setting:library.sonarr_season_folder_format} | A numbered season folder inside a series folder. |
| {setting:library.radarr_movie_filename_layout} | A movie file. |
| {setting:library.radarr_movie_folder_format} | The folder of a movie. |

Tabularr reads each series' type from Sonarr by itself, with every sync and each time *Prune History and Logs* runs. Until it has read the type of a series, the version tag and *Long Name Handling* use the *Standard Episode Format* for it, and {task:edf12298} asks Sonarr before it names a file. When two Sonarr connections manage the same series, the one whose root folder holds the file decides.

Each format has its own *Automatic* checkbox. While it is checked, Tabularr copies the format from your first usable Sonarr or Radarr connection when the connection is saved and each time *Prune History and Logs* runs, and *Copy Formats from Sonarr* or *Copy Formats from Radarr*, at the top of the section, fills every format of Sonarr or Radarr at once. Typing into a format unchecks its box, and the others keep following Sonarr or Radarr.

Without Sonarr or Radarr, the folder formats and the daily and anime formats start from the [TRaSH guides](https://trash-guides.info/) formats for Plex, so each folder name holds an ID tag Plex reads, such as `{tvdb-{TvdbId}}`. The two *Standard* formats start empty, because the version tag and name shortening read them, and a rename then uses the TRaSH format that the empty box shows in gray.

The *Preview* at the end of the section shows four sample names with the tag, as the *Version Tag* settings and the *Standard* formats write it:

- a Sonarr episode
- a TRaSH movie name
- a scene name
- a plain Plex name

It includes changes you haven't saved yet. A name with no quality and no brackets only gets a tag with *Before Release Group* or *End of Filename*.

## Custom Formats

Both settings are advanced, and need a Sonarr or Radarr connection.

| Setting | What it does |
|---|---|
| {setting:tasks.version_tag.servarr_format_count} | How many custom formats to create, one per version number, from `TBv1` up. A file tagged with a number up to this one keeps its tag when Sonarr or Radarr renames it. |
| *Create the Formats* | Its button adds those custom formats to every Sonarr and Radarr connection, with the setting that includes them in a rename. A format that already exists gets that setting, and nothing else in it changes. |

## Pitfalls

### Sonarr or Radarr renamed the tag away

The custom format for that version number is missing, or the file's format has no *Custom Formats* token. Create the formats again after raising {setting:tasks.version_tag.servarr_format_count}, and add `{Custom Formats}` to the naming format in Sonarr or Radarr.
