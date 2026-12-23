---
title: Names and episode numbers in each app
description: Plex, Jellyfin, Emby, Sonarr, Radarr, and Tabularr each decide for themselves what a title is called, how its episodes are numbered, and in which language. See where each app decides it, and change the right setting.
order: 8
where:
  - Setup → Connections
  - Settings → Connections
  - Settings → Libraries
  - Media Table
covers:
  - src/Web/Setup/MatchingSettings.php
  - src/Web/Views/partials/setup/matching-settings.php
  - src/Web/Views/partials/setup/matching-apps.php
  - src/Library/MetadataChoices
  - setting:metadata.source_precedence
  - setting:metadata.provider_language
  - setting:metadata.certification_country
  - setting:metadata.use_original_title
---

The same show can have one name in Plex or Jellyfin, another in Sonarr, and a third in Tabularr, with its episodes numbered differently in each. Nothing is broken when that happens, because each app looks a title up for itself, with settings of its own, and a choice in one does not reach the others.

This page asks five questions and says where Plex, Jellyfin, Emby, Sonarr, Radarr, and Tabularr each answer them, so you know which setting to change. Most people change none of them. The *Connections* step of *Setup* shows the same answers when you open *Compare with the Settings of Your Other Apps*, with the apps you connected first.

<!-- fold What does looking a title up mean? -->
A file only has a name, such as `Frieren - S01E05.mkv`. To show a poster, a summary, and the episode's title, an app asks a database on the internet what that show is. TVDB and TMDB are the two that these apps ask. Both are written by volunteers, and they do not always agree on a name or on where a season ends.
<!-- /fold -->

## Where each app decides

### Where names come from

| App | Where it is decided |
|---|---|
| Plex | The "Agent" setting, in the *Advanced* section of a library's settings in Plex. |
| Jellyfin | The lists of metadata downloaders in a library's settings in Jellyfin, such as "Metadata downloaders (Movies)". The downloader at the top of a list is asked first, and those below it only fill in what is missing. |
| Emby | The lists of metadata downloaders in a library's settings in Emby, such as "Movie Metadata Downloaders". The downloader at the top of a list is asked first, and those below it only fill in what is missing. |
| Radarr | Radarr has no setting for it, because it always asks TMDB. |
| Sonarr | Sonarr has no setting for it, because it always asks TVDB. |
| Tabularr | The *First Source* setting of a library path or a title. Where none is chosen, the order in the *Metadata Priority* section of *Settings → Metadata* decides. |

### How episodes are numbered

| App | Where it is decided |
|---|---|
| Plex | The "Episode Ordering" setting, in the *Advanced* section of a library's settings in Plex. A show has the same setting in the *Advanced* section of its own settings. |
| Jellyfin | The "Display order" setting of a show, in the dialog that Edit metadata opens from the show's menu in Jellyfin. A library has no setting for it. |
| Emby | The "Display order" setting of a show, in the dialog that *Edit Metadata* opens from the show's menu in Emby. A library has no setting for it. |
| Radarr | Radarr holds movies only, so it has no episodes to number. |
| Sonarr | Sonarr 4 uses TVDB's aired order. Sonarr 5 has an "Episode Order" setting for each series, which you choose when you add the series. The *Edit* button on the series' page changes it only while the series has no episode files. |
| Tabularr | The *Episode Order* setting of a library path or a title. An order the series has of its own comes before a library path's: the order Sonarr keeps for it, then an order set for the show itself in Plex, Jellyfin, or Emby, then the episode order its NFO file names, where the path reads NFO files. |

### Which language

| App | Where it is decided |
|---|---|
| Plex | The "Language" setting in a library's settings in Plex, next to the library's name. A show or a movie has a "Metadata language" setting in the *Advanced* section of its own settings. |
| Jellyfin | The "Preferred download language" setting in a library's settings in Jellyfin. A show or a movie has the same setting in the *Metadata Settings* section of the dialog that Edit metadata opens. |
| Emby | The "Preferred metadata download language" setting in a library's settings in Emby. A show or a movie has the same setting in the *Metadata Settings* section at the end of the dialog that *Edit Metadata* opens. |
| Radarr | The "Movie Info Language" setting, in the *Language* section of Settings → UI in Radarr. |
| Sonarr | Sonarr 4 uses English. Sonarr 5 has a language for each series, which the *Edit* button on the series' page changes. |
| Tabularr | The *Language* setting of a library path or a title. Where none is chosen, the *Provider Language* setting in the *Metadata Providers* section of *Settings → Metadata* decides. |

### Which country's age rating

| App | Where it is decided |
|---|---|
| Plex | The "Certification Country" setting, in the *Advanced* section of a library's settings in Plex. |
| Jellyfin | The "Country/Region" setting in a library's settings in Jellyfin. A show or a movie has the same setting in the *Metadata Settings* section of the dialog that Edit metadata opens. |
| Emby | The "Certification country" setting in a library's settings in Emby. A show or a movie has a "Country" setting in the *Metadata Settings* section at the end of the dialog that *Edit Metadata* opens. |
| Radarr | The "Certification Country" setting, in the *Options* section of *Settings → Metadata* in Radarr. |
| Sonarr | Sonarr has no setting for it. |
| Tabularr | The *Certification Country* setting of a library path or a title. Where none is chosen, the setting of the same name in the *Metadata Providers* section of *Settings → Metadata* decides. |

### Original or translated titles

| App | Where it is decided |
|---|---|
| Plex | The "Use original titles" setting, in the *Advanced* section of a library's settings in Plex. A show or a movie has a "Use original title" setting in the *Advanced* section of its own settings. |
| Jellyfin | Jellyfin has no setting for it. It keeps a title's original name beside the translated one, as "Original title" in the dialog that Edit metadata opens. |
| Emby | Emby has no setting for it. |
| Radarr | Radarr has no setting for it. |
| Sonarr | Sonarr has no setting for it. |
| Tabularr | The *Use Original Title* setting of a library path or a title. Where none is chosen, the setting of the same name in the *Metadata Providers* section of *Settings → Metadata* decides. |

In Plex, a library's settings open from the library's menu: choose *Manage Library*, then *Edit Library*. The *Advanced* section is the last part of that dialog. A show's or a movie's own settings open when you choose *Edit* from its menu, and they have an *Advanced* section too. Plex's own pages list every setting of the *Advanced* section for [TV libraries](https://support.plex.tv/articles/advanced-setting-plex-tv-series-agent/) and [movie libraries](https://support.plex.tv/articles/advanced-settings-plex-movie-agent/). Radarr's two settings are on its *Settings* pages, as [Radarr's settings guide](https://wiki.servarr.com/radarr/settings) shows: "Movie Info Language" on the UI page, and "Certification Country" on the *Metadata* page.

Plex shows a changed library setting once you choose *Refresh All Metadata* from the library's menu.

In Jellyfin, a library's settings open from the *Libraries* page of the Dashboard: open the library's menu and choose Manage library. A show's or a movie's own settings are in the dialog that opens when you choose Edit metadata from its menu. In Emby, a library's settings open from the *Library* page of the server's settings, and a show's or a movie's own settings are in the dialog that opens when you choose *Edit Metadata* from its menu. Both show a changed setting on a title once you refresh the title's metadata and choose to replace all of it.

## Where Tabularr's settings are

Tabularr's settings come at three levels, and the most specific one wins. A field left on *Use Default* takes the next level's answer.

| Level | Where | Use it for |
|---|---|---|
| Everything | *Metadata Providers* and *Metadata Priority* on {page:Settings.Metadata} | What most of your titles should have |
| A library path | *Metadata* in the path's dialog on {page:Settings.Libraries} | A folder that differs, such as anime or movies in another language. [Metadata of a path](/manual/settings/libraries#metadata-of-a-path) lists the choices |
| A title | *Title Metadata Choices*, under *Edit* in the title's menu in the *Media Table* | One show or movie, or a selection. [Metadata choices](/manual/media-table/metadata-choices) explains the dialog |

A dialog says what a save would change before you save: how many titles, how many requests to TMDB and TVDB, and how many keep a choice of their own.

## Common cases

### The names differ from your media server's
<!-- earlier name: The names differ from Plex's -->

Tabularr takes a title from Sonarr or Radarr first, then from NFO files where a path reads them, then from Plex, Jellyfin, and Emby in that order, unless you changed *Metadata Priority*. To follow your media server instead, choose it as *First Source* for the path, or move it to the top of *Metadata Priority* for everything.

### The episodes have the wrong names

Sonarr names your files in its own order, and each media server finds an episode by the number in the file's name. Tabularr takes the episode Sonarr has the file on, and the number in the file's name only for a file that Sonarr doesn't have. When Tabularr or a media server uses another order, such as TMDB's where Sonarr uses TVDB's, it shows another episode or none.

Set the order that matches the files, because the files are named already. The *Episode Matching* area of {page:ReviewMatches} lists the series whose files are not at the same episode numbers in the order Tabularr uses, and the *Media Server Matching* area lists the series a media server shows with files at the wrong episode. A series' card names the order of TMDB or TVDB that has every file at its number. Click that order's name on the card, and set it in each place:

- *Set in Tabularr* in the card's *Tabularr* panel makes Tabularr number the series by that order, whether it is TMDB's or TVDB's, and Tabularr then fetches the series' episodes again in it. Choose TVDB's *Aired* order for a series whose files Sonarr names, because Sonarr numbers episodes by it. The series' [Metadata choices](/manual/media-table/metadata-choices) then show the order, because *Set in Tabularr* saves it there.
- *Set in Plex…* in the card's panel of a Plex server sets the order in Plex. Plex offers TMDB's orders and still lists TVDB's, which get no new data from TVDB in Plex, and [Plex after TVDB](plex-after-thetvdb.md) explains the choices.
- *Set in Jellyfin…* or *Set in Emby…* in the card's panel of that server sets the order under Display order there, where the server lists it. Where it does not, the panel says why, and when the server reads the series' episodes from the other provider, it says what to change in the library's settings.

{task:79e7bc1a} sets the order of many series at once, in Plex, Jellyfin, or Emby.

*Episode Order* in Tabularr does not change Plex, Jellyfin, or Emby. It says how your files are numbered, so that Tabularr asks TMDB and TVDB for the right episodes. An order the series has of its own comes before a library path's: the order Sonarr keeps for it, then an order set for the show itself in Plex, Jellyfin, or Emby, then the episode order its NFO file names, where the path reads NFO files. Sonarr's order comes first, because Sonarr names the files.

### A folder in another language

1. Open the path on {page:Settings.Libraries} and choose *Edit Metadata*.
2. Set *Language*, such as Japanese.
3. Read *What Changes*. It says how many titles are asked for again and about how long that takes.
4. Choose *Save*.

The titles change as TMDB and TVDB answer. A show neither of them has in that language keeps the name Sonarr or your media server gives it, and so do its episodes. If your media server should match, set its language setting too, which [Which language](#which-language) names for each server.

### Titles as they were released

{setting:metadata.use_original_title} on {page:Settings.Metadata} names every movie and series as it was released, such as `Le Fabuleux Destin d'Amélie Poulain`. For one folder, set *Use Original Title* to *Yes* in the *Metadata* part of the path's dialog on {page:Settings.Libraries} instead. In Plex, the setting is "Use original titles" in the *Advanced* section of a library's settings, and "Use original title" in the *Advanced* section of one show's or movie's own settings.

> [!NOTE]
> {task:ee3206ea}, {task:79c42c09}, and templates use Tabularr's titles. After a change here, the next time one of them runs it can rename files and folders. Its preview shows every new name first.

## What these settings never change

- Which show or movie a folder is. The TVDB, TMDB, and IMDb IDs keep an order of their own.
- Sonarr, Radarr, Plex, Jellyfin, and Emby. Tabularr reads them, and a choice here writes nothing to them.
- Your files. Only a rename you run changes a file's name.
